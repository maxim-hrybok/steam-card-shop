<?php

namespace App\MessageHandler;

use Doctrine\DBAL\ParameterType;
use App\Entity\ActivationKey;
use App\Entity\Order;
use App\Enum\ActivationKeyStatus;
use App\Enum\OrderStatus;
use App\Message\ReleaseExpiredReservationMessage;
use App\Message\SyncProductIndexMessage;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final class ReleaseExpiredReservationMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(ReleaseExpiredReservationMessage $message): void
    {
        $orderUuid = Uuid::fromString($message->getOrderId());

        $this->entityManager->wrapInTransaction(function () use ($orderUuid): void {
            // lock the order row so expiration and late payment webhook cannot race
            $order = $this->entityManager->find(Order::class, $orderUuid, LockMode::PESSIMISTIC_WRITE);

            if ($order === null) {
                return;
            }

            // idempotency check: if already PAID, EXPIRED, or REFUNDED, do nothing
            if ($order->getStatus() !== OrderStatus::PENDING_PAYMENT) {
                return;
            }

            // mark the unpaid order as expired
            $order->setStatus(OrderStatus::EXPIRED);

            // find keys reserved for this order and return them to AVAILABLE
            $keys = $this->entityManager->createQuery(
                'SELECT k FROM App\Entity\ActivationKey k
                 JOIN k.orderItem oi
                 WHERE oi.purchaseOrder = :order AND k.status = :status'
            )
                ->setParameter('order', $order)
                ->setParameter('status', ActivationKeyStatus::RESERVED)
                ->getResult();

            $restoredCounts = [];

            /** @var ActivationKey $key */
            foreach ($keys as $key) {
                $key->setStatus(ActivationKeyStatus::AVAILABLE);
                $key->setReservedUntil(null);
                $key->setOrderItem(null);

                $productId = (int) $key->getProduct()->getId();
                $restoredCounts[$productId] = ($restoredCounts[$productId] ?? 0) + 1;
            }

            $this->entityManager->flush();

            // atomically restore stock
            $connection = $this->entityManager->getConnection();
            foreach ($restoredCounts as $productId => $restoredQty) {
                $connection->executeStatement(
                    'UPDATE products SET available_stock = available_stock + :qty WHERE id = :id',
                    ['qty' => $restoredQty, 'id' => $productId],
                    ['qty' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
                );

                $this->messageBus->dispatch(new SyncProductIndexMessage($productId));
            }
        });
    }
}