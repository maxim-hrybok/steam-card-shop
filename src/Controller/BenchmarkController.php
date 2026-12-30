<?php

namespace App\Controller;

use App\Entity\Order;
use App\Service\CheckoutService;
use App\Service\PaymentService;
use App\Service\ReceiptPdfService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

// Load-testing endpoints for Grafana k6 (disabled unless BENCHMARK_ENABLED=1)
class BenchmarkController extends AbstractController
{
    #[Route('/api/benchmark/reserve/{productId}', name: 'app_benchmark_reserve', methods: ['POST'])]
    public function reserveSingleKey(int $productId, CheckoutService $checkoutService): JsonResponse
    {
        $this->denyUnlessBenchmarkEnabled();

        try {
            $result = $checkoutService->reserveCart('k6-race@example.com', [$productId => 1]);

            return $this->json([
                'status' => 'reserved',
                'orderId' => $result['order']->getId()->toRfc4122(),
            ], Response::HTTP_CREATED);
        } catch (\RuntimeException $e) {
            return $this->json([
                'status' => 'out_of_stock',
                'error' => $e->getMessage(),
            ], Response::HTTP_CONFLICT);
        }
    }

    #[Route('/api/benchmark/checkout-compare', name: 'app_benchmark_checkout_compare', methods: ['POST'])]
    public function checkoutCompare(
        Request $request,
        EntityManagerInterface $entityManager,
        CheckoutService $checkoutService,
        PaymentService $paymentService,
        ReceiptPdfService $receiptPdfService,
    ): JsonResponse {
        $this->denyUnlessBenchmarkEnabled();

        $mode = (string) $request->query->get('mode', 'async');
        $smtpDelayMs = (int) $request->query->get('smtp_delay_ms', '2000');
        if ($smtpDelayMs < 0) {
            $smtpDelayMs = 0;
        } elseif ($smtpDelayMs > 5000) {
            $smtpDelayMs = 5000;
        }

        $requestedId = (int) $request->query->get('product_id', '0');
        if ($requestedId > 1) {
            $productId = $requestedId;
        } else {
            $productId = $entityManager->getConnection()->fetchOne(
                'SELECT id FROM products WHERE id > 1 AND is_active = TRUE AND available_stock >= 1 ORDER BY id ASC LIMIT 1'
            );
        }

        if ($productId === false) {
            return $this->json(['error' => 'No benchmark stock left.'], Response::HTTP_CONFLICT);
        }

        try {
            $reserved = $checkoutService->reserveCart('k6-checkout@example.com', [(int) $productId => 1]);
            $order = $reserved['order'];
            $paymentService->confirmPayment($order->getId(), $reserved['rawToken']);

            if ($mode === 'sync') {
                // Simulate blocking PDF rendering and slow SMTP inside the HTTP request
                $managedOrder = $entityManager->find(Order::class, $order->getId());
                if ($managedOrder !== null) {
                    $receiptPdfService->generatePdfBytes($managedOrder);
                }
                if ($smtpDelayMs > 0) {
                    usleep($smtpDelayMs * 1000);
                }
            }

            return $this->json([
                'mode' => $mode,
                'orderId' => $order->getId()->toRfc4122(),
            ], Response::HTTP_CREATED);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    private function denyUnlessBenchmarkEnabled(): void
    {
        $enabled = $_ENV['BENCHMARK_ENABLED'] ?? $_SERVER['BENCHMARK_ENABLED'] ?? '0';
        if ($enabled !== '1' && $enabled !== 'true') {
            throw $this->createNotFoundException();
        }
    }
}