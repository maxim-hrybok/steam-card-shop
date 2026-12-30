<?php

namespace App\Command;

use App\Service\MeilisearchService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:meilisearch-reindex',
    description: 'Configure the Meilisearch index and upload all active products from PostgreSQL'
)]
class MeilisearchReindexCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MeilisearchService $meilisearchService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('1. Configuring Meilisearch index settings...');
        $this->meilisearchService->configureIndex();

        $connection = $this->entityManager->getConnection();
        $batchSize = 1000;
        $offset = 0;
        $totalIndexed = 0;

        $output->writeln('2. Exporting active products in batches of 1000...');

        while (true) {
            // Read product + category rows directly via SQL for fast bulk indexing
            $rows = $connection->fetchAllAssociative(
                'SELECT p.id, p.slug, p.title, p.description, p.platform,
                        p.price_cents, p.available_stock, p.created_at,
                        c.slug AS category_slug, c.name AS category_name
                 FROM products p
                 JOIN categories c ON c.id = p.category_id
                 WHERE p.is_active = TRUE
                 ORDER BY p.id ASC
                 LIMIT :limit OFFSET :offset',
                ['limit' => $batchSize, 'offset' => $offset]
            );

            if ($rows === []) {
                break;
            }

            $documents = [];
            foreach ($rows as $row) {
                $stock = (int) $row['available_stock'];
                $priceCents = (int) $row['price_cents'];

                $documents[] = [
                    'id' => (int) $row['id'],
                    'slug' => $row['slug'],
                    'title' => $row['title'],
                    'description' => $row['description'],
                    'platform' => $row['platform'],
                    'category_slug' => $row['category_slug'],
                    'category_name' => $row['category_name'],
                    'price_cents' => $priceCents,
                    'price' => round($priceCents / 100, 2),
                    'available_stock' => $stock,
                    'in_stock' => $stock > 0,
                    'created_at' => (new \DateTimeImmutable($row['created_at']))->getTimestamp(),
                ];
            }

            $this->meilisearchService->indexDocuments($documents);

            $totalIndexed += count($documents);
            $offset += $batchSize;
            $output->writeln("Uploaded {$totalIndexed} products to Meilisearch...");
        }

        $output->writeln("Done! Sent {$totalIndexed} products to Meilisearch.");

        return Command::SUCCESS;
    }
}