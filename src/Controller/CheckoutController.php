<?php

namespace App\Controller;

use App\Entity\ActivationKey;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Enum\ActivationKeyStatus;
use App\Enum\OrderStatus;
use App\Message\ReleaseExpiredReservationMessage;
use App\MessageHandler\ReleaseExpiredReservationMessageHandler;
use App\Service\CheckoutService;
use App\Service\KeyCryptoService;
use App\Service\PaymentService;
use App\Service\ReceiptPdfService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

use App\Exception\LinkExpiredException;

class CheckoutController extends AbstractController
{
    #[Route('/checkout/reserve', name: 'app_checkout_reserve', methods: ['POST'])]
    public function reserve(Request $request, CheckoutService $checkoutService): Response
    {
        $session = $request->getSession();
        $otpData = $session->get('checkout_otp');
        $cart = $session->get('shopping_cart', []);

        if (!is_array($otpData) || empty($otpData['verified'])) {
            $this->addFlash('error', 'Please verify your email address before proceeding to payment.');

            return $this->redirectToRoute('app_cart');
        }

        try {
            $result = $checkoutService->reserveCart((string) $otpData['email'], $cart);
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_cart');
        }

        $session->remove('shopping_cart');
        $session->remove('checkout_otp');

        /** @var Order $order */
        $order = $result['order'];

        return $this->redirectToRoute('app_payment_page', [
            'id' => $order->getId()->toRfc4122(),
            'token' => $result['rawToken'],
        ]);
    }

    #[Route('/payment/{id}', name: 'app_payment_page', methods: ['GET'])]
    public function paymentPage(string $id, Request $request, EntityManagerInterface $entityManager): Response
    {
        $rawToken = (string) $request->query->get('token', '');
        $order = $this->loadAuthorizedOrder($id, $rawToken, $entityManager, checkExpiry: false);

        return $this->render('checkout/index.html.twig', [
            'order' => $order,
            'rawToken' => $rawToken,
        ]);
    }

    /**
     * Simulate PSP payment confirmation webhook.
     */
    #[Route('/payment/{id}/simulate-pay', name: 'app_payment_simulate_pay', methods: ['POST'])]
    public function simulatePay(
        string $id,
        Request $request,
        EntityManagerInterface $entityManager,
        PaymentService $paymentService,
    ): Response {
        $rawToken = (string) $request->request->get('token', '');
        $order = $this->loadAuthorizedOrder($id, $rawToken, $entityManager, checkExpiry: false);

        try {
            $outcomeMessage = $paymentService->confirmPayment($order->getId(), $rawToken);
            $this->addFlash('success', $outcomeMessage);
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        // Reload order to check final status after transaction
        $entityManager->clear();
        $updatedOrder = $entityManager->find(Order::class, $order->getId());

        if ($updatedOrder !== null && $updatedOrder->getStatus() === OrderStatus::PAID) {
            return $this->redirectToRoute('app_order_confirmation', [
                'id' => $id,
                'token' => $rawToken,
            ]);
        }

        return $this->redirectToRoute('app_payment_page', [
            'id' => $id,
            'token' => $rawToken,
        ]);
    }

    /**
     * Demo helper: immediately trigger the 15-minute expiration handler without waiting 15 minutes.
     */
    #[Route('/payment/{id}/simulate-expire', name: 'app_payment_simulate_expire', methods: ['POST'])]
    public function simulateExpire(
        string $id,
        Request $request,
        EntityManagerInterface $entityManager,
        ReleaseExpiredReservationMessageHandler $expirationHandler,
    ): Response {
        $rawToken = (string) $request->request->get('token', '');
        $order = $this->loadAuthorizedOrder($id, $rawToken, $entityManager, checkExpiry: false);

        ($expirationHandler)(new ReleaseExpiredReservationMessage($order->getId()->toRfc4122()));
        $this->addFlash('info', '15-minute timeout simulated: reserved keys were returned to AVAILABLE stock.');

        return $this->redirectToRoute('app_payment_page', [
            'id' => $id,
            'token' => $rawToken,
        ]);
    }

    /**
     * 30-minute signed confirmation page displaying decrypted activation keys 
     */
    #[Route('/order/{id}/confirmation', name: 'app_order_confirmation', methods: ['GET'])]
    public function confirmation(
        string $id,
        Request $request,
        EntityManagerInterface $entityManager,
        KeyCryptoService $keyCryptoService,
    ): Response {
        $rawToken = (string) $request->query->get('token', '');

        try {
            $order = $this->loadAuthorizedOrder($id, $rawToken, $entityManager, checkExpiry: true);
        } catch (LinkExpiredException) {
            return $this->render(
                'checkout/expired.html.twig',
                [],
                new Response('', Response::HTTP_FORBIDDEN)
            );
        }
        
        if ($order->getStatus() !== OrderStatus::PAID) {
            return $this->redirectToRoute('app_payment_page', [
                'id' => $id,
                'token' => $rawToken,
            ]);
        }

        $orderItems = $this->getOrderItems($order, $entityManager);
        $keyRepo = $entityManager->getRepository(ActivationKey::class);
        $deliveredItems = [];

        foreach ($orderItems as $item) {
            $keys = $keyRepo->findBy([
                'orderItem' => $item,
                'status' => ActivationKeyStatus::ALLOCATED,
            ]);

            $plaintextKeys = [];
            foreach ($keys as $key) {
                $ciphertext = $key->getKeyCiphertext();
                $iv = $key->getEncryptionIv();
                $tag = $key->getAuthTag();

                $plaintextKeys[] = $keyCryptoService->decrypt(
                    is_resource($ciphertext) ? (string) stream_get_contents($ciphertext) : (string) $ciphertext,
                    is_resource($iv) ? (string) stream_get_contents($iv) : (string) $iv,
                    is_resource($tag) ? (string) stream_get_contents($tag) : (string) $tag,
                );
            }

            $deliveredItems[] = [
                'product' => $item->getProduct(),
                'quantity' => $item->getQuantity(),
                'unitPriceCents' => $item->getUnitPriceCents(),
                'keys' => $plaintextKeys,
            ];
        }

        return $this->render('checkout/confirmation.html.twig', [
            'order' => $order,
            'rawToken' => $rawToken,
            'deliveredItems' => $deliveredItems,
        ]);
    }

    /**
     * Download PDF receipt using the signed order token
     */
    #[Route('/order/{id}/receipt.pdf', name: 'app_order_receipt_pdf', methods: ['GET'])]
    public function downloadReceipt(
        string $id,
        Request $request,
        EntityManagerInterface $entityManager,
        ReceiptPdfService $receiptPdfService,
    ): Response {
        $rawToken = (string) $request->query->get('token', '');

        try {
            $order = $this->loadAuthorizedOrder($id, $rawToken, $entityManager, checkExpiry: true);
        } catch (LinkExpiredException) {
            return $this->render(
                'checkout/expired.html.twig',
                [],
                new Response('', Response::HTTP_FORBIDDEN)
            );
        }

        if ($order->getStatus() !== OrderStatus::PAID) {
            throw new AccessDeniedHttpException('Receipt is available only for paid orders.');
        }

        $pdfBytes = $receiptPdfService->generatePdfBytes($order);
        $filename = 'receipt-' . substr($order->getId()->toRfc4122(), 0, 8) . '.pdf';

        return new Response($pdfBytes, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    private function loadAuthorizedOrder(
        string $id,
        string $rawToken,
        EntityManagerInterface $entityManager,
        bool $checkExpiry,
    ): Order {
        try {
            $orderUuid = Uuid::fromString($id);
        } catch (\InvalidArgumentException) {
            throw $this->createNotFoundException('Invalid order ID.');
        }

        $order = $entityManager->find(Order::class, $orderUuid);
        if ($order === null || $rawToken === '' || !hash_equals($order->getAccessTokenHash(), hash('sha256', $rawToken))) {
            throw new AccessDeniedHttpException('Invalid order access token.');
        }

        if ($checkExpiry && new \DateTimeImmutable() > $order->getAccessTokenExpiresAt()) {
            throw new LinkExpiredException('This confirmation link has expired (30-minute limit).');
        }

        return $order;
    }

    /**
     * @return list<OrderItem>
     */
    private function getOrderItems(Order $order, EntityManagerInterface $entityManager): array
    {
        return $entityManager->getRepository(OrderItem::class)->findBy([
            'purchaseOrder' => $order,
        ]);
    }
}