<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\ActivationKey;
use App\Entity\Category;
use App\Entity\Order;
use App\Entity\Product;
use App\Enum\ActivationKeyStatus;
use App\Enum\OrderStatus;
use App\Message\ReleaseExpiredReservationMessage;
use App\MessageHandler\ReleaseExpiredReservationMessageHandler;
use App\Service\CheckoutService;
use App\Service\KeyCryptoService;
use App\Service\PaymentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PaymentFlowTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private CheckoutService $checkoutService;
    private PaymentService $paymentService;
    private ReleaseExpiredReservationMessageHandler $expirationHandler;
    private KeyCryptoService $crypto;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->checkoutService = $container->get(CheckoutService::class);
        $this->paymentService = $container->get(PaymentService::class);
        $this->expirationHandler = $container->get(ReleaseExpiredReservationMessageHandler::class);
        $this->crypto = $container->get(KeyCryptoService::class);

        // never truncate the main development database
        $dbName = (string) $this->em->getConnection()->getDatabase();
        if (!str_contains($dbName, 'test')) {   
            $this->fail("Refusing to truncate non-test database: {$dbName}");
        }

        $this->em->getConnection()->executeStatement(
            'TRUNCATE TABLE activation_keys, order_items, orders, products, categories, messenger_messages RESTART IDENTITY CASCADE'
        );
    }

    public function testConfirmPaymentIsIdempotentOnDuplicateWebhook(): void
    {
        $product = $this->createProductWithKeys(stock: 2);
        $result = $this->checkoutService->reserveCart('buyer@example.com', [$product->getId() => 1]);
        $order = $result['order'];
        $this->em->clear();

        $firstMsg = $this->paymentService->confirmPayment($order->getId(), $result['rawToken']);
        $this->em->clear();
        $secondMsg = $this->paymentService->confirmPayment($order->getId(), $result['rawToken']);
        $this->em->clear();

        $reloadedOrder = $this->em->find(Order::class, $order->getId());
        $allocatedCount = (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM activation_keys WHERE status = 'ALLOCATED'"
        );

        $this->assertSame(OrderStatus::PAID, $reloadedOrder->getStatus());
        $this->assertSame(1, $allocatedCount);
        $this->assertStringContainsString('Payment confirmed', $firstMsg);
        $this->assertStringContainsString('already paid', $secondMsg);
    }

    public function testExpirationHandlerDoesNotReleasePaidOrder(): void
    {
        $product = $this->createProductWithKeys(stock: 2);
        $result = $this->checkoutService->reserveCart('buyer@example.com', [$product->getId() => 1]);
        $order = $result['order'];
        $this->em->clear();

        $this->paymentService->confirmPayment($order->getId(), $result['rawToken']);
        $this->em->clear();

        // simulate late 15-minute expiration message arriving after payment succeeded
        ($this->expirationHandler)(new ReleaseExpiredReservationMessage($order->getId()->toRfc4122()));
        $this->em->clear();

        $reloadedOrder = $this->em->find(Order::class, $order->getId());
        $reloadedProduct = $this->em->find(Product::class, $product->getId());

        $this->assertSame(OrderStatus::PAID, $reloadedOrder->getStatus());
        $this->assertSame(1, $reloadedProduct->getAvailableStock());
    }

    public function testLatePaymentRefundsOrderWhenKeysSoldOut(): void
    {
        $product = $this->createProductWithKeys(stock: 2);

        // first buyer reserves 2 keys, then lets the reservation expire
        $order1 = $this->checkoutService->reserveCart('late@example.com', [$product->getId() => 2]);
        $this->em->clear();
        ($this->expirationHandler)(new ReleaseExpiredReservationMessage($order1['order']->getId()->toRfc4122()));
        $this->em->clear();

        // second buyer takes the released keys and pays before the late webhook arrives
        $order2 = $this->checkoutService->reserveCart('fast@example.com', [$product->getId() => 2]);
        $this->em->clear();
        $this->paymentService->confirmPayment($order2['order']->getId(), $order2['rawToken']);
        $this->em->clear();

        // late webhook arrives for order1 — zero keys left, must transition to REFUNDED
        $outcome = $this->paymentService->confirmPayment($order1['order']->getId(), $order1['rawToken']);
        $this->em->clear();

        $reloadedOrder1 = $this->em->find(Order::class, $order1['order']->getId());
        $reloadedProduct = $this->em->find(Product::class, $product->getId());

        $this->assertSame(OrderStatus::REFUNDED, $reloadedOrder1->getStatus());
        $this->assertSame(0, $reloadedProduct->getAvailableStock());
        $this->assertStringContainsString('REFUNDED', $outcome);
    }
    
    public function testLatePaymentAllocatesFreshKeysWithoutOverlap(): void
    {
        $product = $this->createProductWithKeys(stock: 3);

        // first buyer reserves 2 keys, then lets the reservation expire
        $order1 = $this->checkoutService->reserveCart('late@example.com', [$product->getId() => 2]);
        $this->em->clear();
        ($this->expirationHandler)(new ReleaseExpiredReservationMessage($order1['order']->getId()->toRfc4122()));
        $this->em->clear();

        // second buyer takes 1 of the 3 available keys and completes payment
        $order2 = $this->checkoutService->reserveCart('fast@example.com', [$product->getId() => 1]);
        $this->em->clear();
        $this->paymentService->confirmPayment($order2['order']->getId(), $order2['rawToken']);
        $this->em->clear();

        // late webhook arrives for order1 — 2 fresh keys remain, so order1 must become PAID
        $outcome = $this->paymentService->confirmPayment($order1['order']->getId(), $order1['rawToken']);
        $this->em->clear();

        $reloadedOrder1 = $this->em->find(Order::class, $order1['order']->getId());
        $reloadedProduct = $this->em->find(Product::class, $product->getId());

        $conn = $this->em->getConnection();
        $order1KeyIds = $conn->fetchFirstColumn(
            'SELECT k.id FROM activation_keys k
             JOIN order_items oi ON oi.id = k.order_item_id
             WHERE oi.order_id = :oid',
            ['oid' => $order1['order']->getId()->toRfc4122()]
        );
        $order2KeyIds = $conn->fetchFirstColumn(
            'SELECT k.id FROM activation_keys k
             JOIN order_items oi ON oi.id = k.order_item_id
             WHERE oi.order_id = :oid',
            ['oid' => $order2['order']->getId()->toRfc4122()]
        );

        $this->assertSame(OrderStatus::PAID, $reloadedOrder1->getStatus());
        $this->assertSame(0, $reloadedProduct->getAvailableStock());
        $this->assertCount(2, $order1KeyIds);
        $this->assertCount(1, $order2KeyIds);
        $this->assertSame([], array_intersect($order1KeyIds, $order2KeyIds));
        $this->assertStringContainsString('replacement keys were allocated', $outcome);
    }

    private function createProductWithKeys(int $stock): Product
    {
        $now = new \DateTimeImmutable();

        $category = (new Category())
            ->setName('RPG')
            ->setSlug('rpg-' . bin2hex(random_bytes(3)))
            ->setCreatedAt($now);
        $this->em->persist($category);

        $product = (new Product())
            ->setCategory($category)
            ->setTitle('Test Game')
            ->setSlug('test-game-' . bin2hex(random_bytes(3)))
            ->setDescription('Integration test product')
            ->setPlatform('Steam')
            ->setPriceCents(1999)
            ->setAvailableStock($stock)
            ->setIsActive(true)
            ->setCreatedAt($now);
        $this->em->persist($product);

        for ($i = 0; $i < $stock; $i++) {
            $rawKey = 'TEST-' . strtoupper(bin2hex(random_bytes(4)));
            $encrypted = $this->crypto->encrypt($rawKey);

            $key = (new ActivationKey())
                ->setProduct($product)
                ->setKeyHash($encrypted->keyHash)
                ->setKeyCiphertext($encrypted->keyCiphertext)
                ->setEncryptionIv($encrypted->encryptionIv)
                ->setAuthTag($encrypted->authTag)
                ->setKeyMask($encrypted->keyMask)
                ->setStatus(ActivationKeyStatus::AVAILABLE)
                ->setCreatedAt($now);
            $this->em->persist($key);
        }

        $this->em->flush();

        return $product;
    }
}