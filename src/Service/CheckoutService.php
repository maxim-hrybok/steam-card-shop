<?php

namespace App\Service;

use App\Entity\ActivationKey;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Enum\ActivationKeyStatus;
use App\Enum\OrderStatus;
use App\Message\ReleaseExpiredReservationMessage;
use App\Message\SyncProductIndexMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Doctrine\DBAL\ParameterType;

class CheckoutService
{
    private const RESERVATION_TTL_SECONDS = 900;
    private const ACCESS_TOKEN_TTL_SECONDS = 1800;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * atomically reserve activation keys for all cart items and create a PENDING_PAYMENT order.
     */
    public function reserveCart(string $verifiedEmail, array $cart): array
    {
        if ($cart === []) {
            throw new \RuntimeException('Your shopping cart is empty.');
        }

        // generate random secret token for the signed order URL; store only its SHA-256 hash in DB
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $now = new \DateTimeImmutable();
        $reservedUntil = $now->modify('+' . self::RESERVATION_TTL_SECONDS . ' seconds');
        $tokenExpiresAt = $now->modify('+' . self::ACCESS_TOKEN_TTL_SECONDS . ' seconds');

        // run DB updates and Messenger outbox inserts inside a single PostgreSQL transaction
        $order = $this->entityManager->wrapInTransaction(
            function () use ($verifiedEmail, $cart, $tokenHash, $now, $reservedUntil, $tokenExpiresAt): Order {
                $order = new Order();
                $order->setCustomerEmail($verifiedEmail);
                $order->setStatus(OrderStatus::PENDING_PAYMENT);
                $order->setTotalCents(0);
                $order->setAccessTokenHash($tokenHash);
                $order->setAccessTokenExpiresAt($tokenExpiresAt);
                $order->setCreatedAt($now);

                $this->entityManager->persist($order);

                $totalCents = 0;
                $connection = $this->entityManager->getConnection();
                $keyRepo = $this->entityManager->getRepository(ActivationKey::class);
                $affectedProductIds = [];

                foreach ($cart as $productId => $quantity) {
                    $productId = (int) $productId;
                    $quantity = (int) $quantity;
                    if ($quantity <= 0) {
                        continue;
                    }

                    $product = $this->entityManager->find(Product::class, $productId);
                    if ($product === null || !$product->isActive()) {
                        throw new \RuntimeException("Product #{$productId} is no longer available.");
                    }

                    // lock exact number of AVAILABLE keys using partial index idx_keys_avail
                    $lockedKeyIds = $connection->fetchFirstColumn(
                        'SELECT id FROM activation_keys
                         WHERE product_id = :pid AND status = :status
                         ORDER BY id ASC
                         LIMIT :qty
                         FOR UPDATE SKIP LOCKED',
                        [
                            'pid' => $productId,
                            'status' => ActivationKeyStatus::AVAILABLE->value,
                            'qty' => $quantity,
                        ],
                        [
                            'pid' => ParameterType::INTEGER,
                            'status' => ParameterType::STRING,
                            'qty' => ParameterType::INTEGER,
                        ]
                    );

                    if (count($lockedKeyIds) < $quantity) {
                        $title = $product->getTitle();
                        $available = count($lockedKeyIds);
                        throw new \RuntimeException(
                            "Not enough available keys for \"{$title}\" (requested {$quantity}, available {$available})."
                        );
                    }

                    $orderItem = new OrderItem();
                    $orderItem->setPurchaseOrder($order);
                    $orderItem->setProduct($product);
                    $orderItem->setQuantity($quantity);
                    $orderItem->setUnitPriceCents($product->getPriceCents());
                    $this->entityManager->persist($orderItem);

                    // transition each locked key from AVAILABLE to RESERVED
                    foreach ($lockedKeyIds as $keyId) {
                        /** @var ActivationKey $key */
                        $key = $keyRepo->find((int) $keyId);
                        $key->setStatus(ActivationKeyStatus::RESERVED);
                        $key->setReservedUntil($reservedUntil);
                        $key->setOrderItem($orderItem);
                    }

                    // atomically decrement stock (prevent lost updates under concurrency)
                    $connection->executeStatement(
                        'UPDATE products SET available_stock = GREATEST(available_stock - :qty, 0) WHERE id = :id',
                        ['qty' => $quantity, 'id' => $productId],
                        ['qty' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
                    );
                    $totalCents += $product->getPriceCents() * $quantity;
                    $affectedProductIds[] = $productId;
                }

                $order->setTotalCents($totalCents);

                // flush to generate the Order UUID before dispatching messages
                $this->entityManager->flush();

                // dispatch index updates and 15-minute delayed expiration inside the same transaction
                foreach ($affectedProductIds as $productId) {
                    $this->messageBus->dispatch(new SyncProductIndexMessage($productId));
                }

                $orderIdString = $order->getId()->toRfc4122();
                $this->messageBus->dispatch(
                    new Envelope(
                        new ReleaseExpiredReservationMessage($orderIdString),
                        [new DelayStamp(self::RESERVATION_TTL_SECONDS * 1000)]
                    )
                );

                return $order;
            }
        );

        return [
            'order' => $order,
            'rawToken' => $rawToken,
        ];
    }
}