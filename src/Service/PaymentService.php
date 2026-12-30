<?php

namespace App\Service;

use App\Entity\ActivationKey;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Enum\ActivationKeyStatus;
use App\Enum\OrderStatus;
use App\Message\OrderPaidMessage;
use App\Message\SyncProductIndexMessage;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

class PaymentService
{
    private const CONFIRMATION_TTL_SECONDS = 1800; // 30 minutes

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * process payment confirmation from the PSP simulator (also handles duplicate, and late payments).
     */
    public function confirmPayment(Uuid $orderUuid, string $rawAccessToken): string
    {
        return $this->entityManager->wrapInTransaction(
            function () use ($orderUuid, $rawAccessToken): string {
                // Pessimistic row lock prevents race conditions with the 15-minute expiration worker
                $order = $this->entityManager->find(Order::class, $orderUuid, LockMode::PESSIMISTIC_WRITE);
                if ($order === null) {
                    throw new \RuntimeException('Order not found.');
                }

                // 1. Idempotency check: duplicate payment webhook
                if ($order->getStatus() === OrderStatus::PAID) {
                    return 'Order is already paid (duplicate webhook ignored safely).';
                }

                if ($order->getStatus() === OrderStatus::REFUNDED) {
                    return 'This order was already refunded because keys sold out after timeout.';
                }

                $now = new \DateTimeImmutable();

                // 2. Normal flow: (15-minute window)
                if ($order->getStatus() === OrderStatus::PENDING_PAYMENT) {
                    $keys = $this->entityManager->createQuery(
                        'SELECT k FROM App\Entity\ActivationKey k
                         JOIN k.orderItem oi
                         WHERE oi.purchaseOrder = :order AND k.status = :status'
                    )
                        ->setParameter('order', $order)
                        ->setParameter('status', ActivationKeyStatus::RESERVED)
                        ->getResult();

                    /** @var ActivationKey $key */
                    foreach ($keys as $key) {
                        $key->setStatus(ActivationKeyStatus::ALLOCATED);
                        $key->setReservedUntil(null);
                        $key->setAllocatedAt($now);
                    }

                    $order->setStatus(OrderStatus::PAID);
                    $order->setAccessTokenExpiresAt($now->modify('+' . self::CONFIRMATION_TTL_SECONDS . ' seconds'));
                    $this->entityManager->flush();

                    // Dispatch async email + PDF receipt generation inside the same transaction
                    $this->messageBus->dispatch(
                        new OrderPaidMessage($order->getId()->toRfc4122(), $rawAccessToken)
                    );

                    return 'Payment confirmed! Keys allocated and email delivery queued.';
                }

                // 3. Late payment flow: 15-minute reservation already EXPIRED before payment arrived
                if ($order->getStatus() === OrderStatus::EXPIRED) {
                    return $this->handleLatePayment($order, $rawAccessToken, $now);
                }

                throw new \RuntimeException('Unexpected order status.');
            }
        );
    }

    /**
     * try to allocate fresh available keys for an EXPIRED order, or mark the order REFUNDED if out of stock.
     */
    private function handleLatePayment(Order $order, string $rawAccessToken, \DateTimeImmutable $now): string
    {
        $orderItems = $this->entityManager->getRepository(OrderItem::class)->findBy([
            'purchaseOrder' => $order,
        ]);

        $connection = $this->entityManager->getConnection();
        $keyRepo = $this->entityManager->getRepository(ActivationKey::class);
        $replacementPlan = [];

        // check and lock fresh AVAILABLE keys for every item in the expired order
        foreach ($orderItems as $item) {
            $product = $item->getProduct();
            $neededQty = $item->getQuantity();

            $freshKeyIds = $connection->fetchFirstColumn(
                'SELECT id FROM activation_keys
                 WHERE product_id = :pid AND status = :status
                 ORDER BY id ASC
                 LIMIT :qty
                 FOR UPDATE SKIP LOCKED',
                [
                    'pid' => $product->getId(),
                    'status' => ActivationKeyStatus::AVAILABLE->value,
                    'qty' => $neededQty,
                ],
                [
                    'pid' => ParameterType::INTEGER,
                    'status' => ParameterType::STRING,
                    'qty' => ParameterType::INTEGER,
                ]
            );

            // if another buyer took the last keys while expired, initiate automatic refund
            if (count($freshKeyIds) < $neededQty) {
                $order->setStatus(OrderStatus::REFUNDED);
                $this->entityManager->flush();

                return 'Late payment arrived after timeout and keys are sold out — automatic refund initiated (REFUNDED).';
            }

            $replacementPlan[] = [
                'item' => $item,
                'product' => $product,
                'keyIds' => $freshKeyIds,
            ];
        }

        // enough replacement keys found: allocate them directly
        $affectedProductIds = [];
        foreach ($replacementPlan as $entry) {
            $item = $entry['item'];
            $product = $entry['product'];
            $keyIds = $entry['keyIds'];

            foreach ($keyIds as $keyId) {
                /** @var ActivationKey $key */
                $key = $keyRepo->find((int) $keyId);
                $key->setStatus(ActivationKeyStatus::ALLOCATED);
                $key->setReservedUntil(null);
                $key->setAllocatedAt($now);
                $key->setOrderItem($item);
            }

            // atomically decrement stock in PostgreSQL for late-payment replacement keys
            $connection->executeStatement(
                'UPDATE products SET available_stock = GREATEST(available_stock - :qty, 0) WHERE id = :id',
                ['qty' => count($keyIds), 'id' => (int) $product->getId()],
                ['qty' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
            );
            $affectedProductIds[] = (int) $product->getId();
        }

        $order->setStatus(OrderStatus::PAID);
        $order->setAccessTokenExpiresAt($now->modify('+' . self::CONFIRMATION_TTL_SECONDS . ' seconds'));
        $this->entityManager->flush();

        foreach ($affectedProductIds as $productId) {
            $this->messageBus->dispatch(new SyncProductIndexMessage($productId));
        }

        $this->messageBus->dispatch(
            new OrderPaidMessage($order->getId()->toRfc4122(), $rawAccessToken)
        );

        return 'Late payment arrived after timeout, but replacement keys were allocated! Order marked PAID.';
    }
}