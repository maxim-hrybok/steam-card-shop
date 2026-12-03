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
    // 15 minutes reservation TTL (NFR-04)
    private const RESERVATION_TTL_SECONDS = 900;

    // 30 minutes signed confirmation URL lifetime (NFR-04)
    private const ACCESS_TOKEN_TTL_SECONDS = 1800;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Atomically reserve activation keys for all cart items and create a PENDING_PAYMENT order.
     *
     * @param array<int, int> $cart Map of [productId => quantity]
     * @return array{order: Order, rawToken: string}
     */
    public function reserveCart(string $verifiedEmail, array $cart): array
    {
        if ($cart === []) {
            throw new \RuntimeException('Your shopping cart is empty.');
        }

        // Generate a random secret token for the signed order URL; store only its SHA-256 hash in DB
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $now = new \DateTimeImmutable();
        $reservedUntil = $now->modify('+' . self::RESERVATION_TTL_SECONDS . ' seconds');
        $tokenExpiresAt = $now->modify('+' . self::ACCESS_TOKEN_TTL_SECONDS . ' seconds');

        // Run DB updates and Messenger outbox inserts inside a single PostgreSQL transaction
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

                    // Lock exact number of AVAILABLE keys using our partial index idx_keys_avail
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
                        throw new \RuntimeException(sprintf(
                            'Not enough available keys for "%s" (requested %d, available %d).',
                            $product->getTitle(),
                            $quantity,
                            count($lockedKeyIds)
                        ));
                    }

                    $orderItem = new OrderItem();
                    $orderItem->setPurchaseOrder($order);
                    $orderItem->setProduct($product);
                    $orderItem->setQuantity($quantity);
                    $orderItem->setUnitPriceCents($product->getPriceCents());
                    $this->entityManager->persist($orderItem);

                    // Transition each locked key from AVAILABLE -> RESERVED
                    foreach ($lockedKeyIds as $keyId) {
                        /** @var ActivationKey $key */
                        $key = $keyRepo->find((int) $keyId);
                        $key->setStatus(ActivationKeyStatus::RESERVED);
                        $key->setReservedUntil($reservedUntil);
                        $key->setOrderItem($orderItem);
                    }

                    $product->setAvailableStock($product->getAvailableStock() - $quantity);
                    $totalCents += $product->getPriceCents() * $quantity;
                    $affectedProductIds[] = $productId;
                }

                $order->setTotalCents($totalCents);

                // Flush to generate the Order UUID before dispatching messages
                $this->entityManager->flush();

                // Dispatch index updates and 15-minute delayed expiration inside the same transaction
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