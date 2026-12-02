<?php

namespace App\MessageHandler;

use App\Enum\ActivationKeyStatus;
use App\Message\SyncProductIndexMessage;
use App\Repository\ProductRepository;
use App\Service\MeilisearchService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class SyncProductIndexMessageHandler
{
    public function __construct(
        private ProductRepository $productRepository,
        private EntityManagerInterface $entityManager,
        private MeilisearchService $meilisearchService,
    ) {
    }

    public function __invoke(SyncProductIndexMessage $message): void
    {
        $productId = $message->getProductId();
        $product = $this->productRepository->find($productId);

        if ($product === null) {
            return;
        }

        // Count real AVAILABLE keys in PostgreSQL instead of doing "-1" so retries stay idempotent
        $connection = $this->entityManager->getConnection();
        $realStock = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM activation_keys WHERE product_id = :id AND status = :status',
            [
                'id' => $productId,
                'status' => ActivationKeyStatus::AVAILABLE->value,
            ]
        );

        // Keep cached available_stock column in products table in sync with reality
        if ($product->getAvailableStock() !== $realStock) {
            $product->setAvailableStock($realStock);
            $this->entityManager->flush();
        }

        // Overwrite the entire product document in Meilisearch
        $category = $product->getCategory();
        $this->meilisearchService->indexProduct([
            'id' => $product->getId(),
            'slug' => $product->getSlug(),
            'title' => $product->getTitle(),
            'description' => $product->getDescription(),
            'platform' => $product->getPlatform(),
            'category_slug' => $category->getSlug(),
            'category_name' => $category->getName(),
            'price_cents' => $product->getPriceCents(),
            'price' => round($product->getPriceCents() / 100, 2),
            'available_stock' => $realStock,
            'in_stock' => $realStock > 0,
            'created_at' => $product->getCreatedAt()->getTimestamp(),
        ]);
    }
}