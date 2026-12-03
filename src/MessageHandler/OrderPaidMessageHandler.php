<?php

namespace App\MessageHandler;

use App\Entity\ActivationKey;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Enum\ActivationKeyStatus;
use App\Enum\OrderStatus;
use App\Message\OrderPaidMessage;
use App\Service\KeyCryptoService;
use App\Service\ReceiptPdfService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final class OrderPaidMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private KeyCryptoService $keyCryptoService,
        private ReceiptPdfService $receiptPdfService,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(OrderPaidMessage $message): void
    {
        $orderUuid = Uuid::fromString($message->getOrderId());
        $order = $this->entityManager->find(Order::class, $orderUuid);

        if ($order === null || $order->getStatus() !== OrderStatus::PAID) {
            return;
        }

        // Load all order items and decrypt their ALLOCATED activation keys in memory
        $orderItems = $this->entityManager->getRepository(OrderItem::class)->findBy([
            'purchaseOrder' => $order,
        ]);

        $keyRepo = $this->entityManager->getRepository(ActivationKey::class);
        $keyLines = [];

        foreach ($orderItems as $item) {
            $keys = $keyRepo->findBy([
                'orderItem' => $item,
                'status' => ActivationKeyStatus::ALLOCATED,
            ]);

            foreach ($keys as $key) {
                $plaintextKey = $this->keyCryptoService->decrypt(
                    $this->readBytea($key->getKeyCiphertext()),
                    $this->readBytea($key->getEncryptionIv()),
                    $this->readBytea($key->getAuthTag()),
                );

                $keyLines[] = sprintf(
                    '- %s (%s): %s',
                    $item->getProduct()->getTitle(),
                    $item->getProduct()->getPlatform(),
                    $plaintextKey
                );
            }
        }

        // Generate PDF receipt attachment
        $pdfBytes = $this->receiptPdfService->generatePdfBytes($order);

        // Build the 30-minute confirmation link (localhost:8080 for local Docker setup)
        $relativePath = $this->urlGenerator->generate('app_order_confirmation', [
            'id' => $order->getId()->toRfc4122(),
            'token' => $message->getRawAccessToken(),
        ]);
        $confirmationUrl = 'http://localhost:8080' . $relativePath;

        $bodyText = implode("\n", [
            'Thank you for your purchase at Steam Card Shop!',
            '',
            'Order ID: ' . $order->getId()->toRfc4122(),
            'Total Paid: $' . number_format($order->getTotalCents() / 100, 2, '.', ''),
            '',
            'Your Steam Activation Key(s):',
            implode("\n", $keyLines),
            '',
            'View your order confirmation online (valid for 30 minutes):',
            $confirmationUrl,
            '',
            'Your official PDF receipt is attached to this email.',
        ]);

        $email = (new Email())
            ->from('orders@steamcardshop.local')
            ->to($order->getCustomerEmail())
            ->subject('Your Steam Activation Keys — Order #' . substr($order->getId()->toRfc4122(), 0, 8))
            ->text($bodyText)
            ->attach($pdfBytes, 'receipt-' . substr($order->getId()->toRfc4122(), 0, 8) . '.pdf', 'application/pdf');

        $this->mailer->send($email);
    }

    /**
     * PostgreSQL BYTEA columns are returned as PHP stream resources by Doctrine DBAL.
     */
    private function readBytea(mixed $value): string
    {
        return is_resource($value) ? (string) stream_get_contents($value) : (string) $value;
    }
}