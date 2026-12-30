<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\ActivationKey;
use App\Entity\Category;
use App\Entity\Product;
use App\Enum\ActivationKeyStatus;
use App\Message\SyncProductIndexMessage;
use App\MessageHandler\SyncProductIndexMessageHandler;
use App\Repository\ProductRepository;
use App\Service\KeyCryptoService;
use App\Service\MeilisearchService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SyncProductIndexIdempotencyTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ProductRepository $productRepository;
    private KeyCryptoService $crypto;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->productRepository = $container->get(ProductRepository::class);
        $this->crypto = $container->get(KeyCryptoService::class);

        $dbName = (string) $this->em->getConnection()->getDatabase();
        if (!str_contains($dbName, 'test')) {
            $this->fail("Refusing to truncate non-test database: {$dbName}");
        }

        $this->em->getConnection()->executeStatement(
            'TRUNCATE TABLE activation_keys, order_items, orders, products, categories, messenger_messages RESTART IDENTITY CASCADE'
        );
    }

    public function testRepeatedSyncEventConvergesToRealDatabaseStock(): void
    {
        $now = new \DateTimeImmutable();

        $category = (new Category())
            ->setName('Action')
            ->setSlug('action-' . bin2hex(random_bytes(3)))
            ->setCreatedAt($now);
        $this->em->persist($category);

        // intentionally set wrong cached stock (99) while only 2 AVAILABLE keys exist in DB
        $product = (new Product())
            ->setCategory($category)
            ->setTitle('Idempotency Test Game')
            ->setSlug('idempotency-game-' . bin2hex(random_bytes(3)))
            ->setDescription('Test product for repeated SyncProductIndexMessage handling')
            ->setPlatform('Steam')
            ->setPriceCents(2999)
            ->setAvailableStock(99)
            ->setIsActive(true)
            ->setCreatedAt($now);
        $this->em->persist($product);

        for ($i = 0; $i < 2; $i++) {
            $encrypted = $this->crypto->encrypt('SYNC-' . strtoupper(bin2hex(random_bytes(4))));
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
        $productId = (int) $product->getId();
        $this->em->clear();

        // mock Meilisearch to verify the exact payload sent on every retry
        $meilisearchMock = $this->createMock(MeilisearchService::class);
        $meilisearchMock->expects($this->exactly(3))
            ->method('indexProduct')
            ->with($this->callback(function (array $doc) use ($productId): bool {
                return $doc['id'] === $productId
                    && $doc['available_stock'] === 2
                    && $doc['in_stock'] === true;
            }));

        $handler = new SyncProductIndexMessageHandler(
            $this->productRepository,
            $this->em,
            $meilisearchMock
        );

        // deliver the exact same message 3 times (simulating at-least-once retries)
        $message = new SyncProductIndexMessage($productId);
        ($handler)($message);
        ($handler)($message);
        ($handler)($message);

        $this->em->clear();
        $reloadedProduct = $this->em->find(Product::class, $productId);
        $this->assertSame(2, $reloadedProduct->getAvailableStock());
    }
}