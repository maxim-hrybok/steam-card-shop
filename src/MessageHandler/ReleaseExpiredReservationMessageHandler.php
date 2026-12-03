<?php

namespace App\MessageHandler;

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
            // Lock the order row so expiration and late payment webhook cannot race
            $order = $this->entityManager->find(Order::class, $orderUuid, LockMode::PESSIMISTIC_WRITE);

            if ($order === null) {
                return;
            }

            // Idempotency check: if already PAID, EXPIRED, or REFUNDED, do nothing
            if ($order->getStatus() !== OrderStatus::PENDING_PAYMENT) {
                return;
            }

            // Mark the unpaid order as expired
            $order->setStatus(OrderStatus::EXPIRED);

            // Find all keys reserved for this order and return them to AVAILABLE
            $keys = $this->entityManager->createQuery(
                'SELECT k FROM App\Entity\ActivationKey k
                 JOIN k.orderItem oi
                 WHERE oi.purchaseOrder = :order AND k.status = :status'
            )
                ->setParameter('order', $order)
                ->setParameter('status', ActivationKeyStatus::RESERVED)
                ->getResult();

            $affectedProductIds = [];

            /** @var ActivationKey $key */
            foreach ($keys as $key) {
                $key->setStatus(ActivationKeyStatus::AVAILABLE);
                $key->setReservedUntil(null);
                $key->setOrderItem(null);

                $product = $key->getProduct();
                $product->setAvailableStock($product->getAvailableStock() + 1);
                $affectedProductIds[$product->getId()] = true;
            }

            $this->entityManager->flush();

            // Notify Meilisearch to restore stock counts for affected products
            foreach (array_keys($affectedProductIds) as $productId) {
                $this->messageBus->dispatch(new SyncProductIndexMessage((int) $productId));
            }
        });
    }
}