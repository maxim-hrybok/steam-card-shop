<?php

namespace App\Command;

use App\Entity\ActivationKey;
use App\Entity\Category;
use App\Entity\Product;
use App\Enum\ActivationKeyStatus;
use App\Repository\CategoryRepository;
use App\Service\KeyCryptoService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:seed-catalog',
    description: 'Fill the database with test categories, products, and encrypted keys'
)]
class SeedCatalogCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CategoryRepository $categoryRepository,
        private KeyCryptoService $keyCryptoService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('products', null, InputOption::VALUE_OPTIONAL, 'How many products to create', 10000)
            ->addOption('fresh', null, InputOption::VALUE_NONE, 'Delete old data before seeding');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $totalProducts = (int) $input->getOption('products');
        $isFresh = (bool) $input->getOption('fresh');
        $connection = $this->entityManager->getConnection();

        // Clear old data if --fresh flag was passed, otherwise stop if products already exist
        if ($isFresh) {
            $output->writeln('Clearing old tables...');
            $connection->executeStatement(
                'TRUNCATE TABLE activation_keys, order_items, orders, products, categories RESTART IDENTITY CASCADE'
            );
        } else {
            $existingCount = (int) $connection->fetchOne('SELECT COUNT(*) FROM products');
            if ($existingCount > 0) {
                $output->writeln("Database already has {$existingCount} products. Use --fresh to reset it.");

                return Command::FAILURE;
            }
        }

        $now = new \DateTimeImmutable();

        // 1. Create base categories
        $categoryList = [
            'action' => 'Action',
            'rpg' => 'RPG',
            'strategy' => 'Strategy',
            'indie' => 'Indie',
            'wallet-cards' => 'Steam Wallet Cards',
        ];

        $categories = [];
        foreach ($categoryList as $slug => $name) {
            $category = new Category();
            $category->setSlug($slug);
            $category->setName($name);
            $category->setCreatedAt($now);

            $this->entityManager->persist($category);
            $categories[] = $category;
        }
        $this->entityManager->flush();

        // 2. Create one specific product with 20 keys for concurrency testing 
        $benchmarkProduct = new Product();
        $benchmarkProduct->setCategory($categories[1]); // RPG
        $benchmarkProduct->setTitle('Cyberpunk 2077 Steam Key');
        $benchmarkProduct->setSlug('cyberpunk-2077-steam-key');
        $benchmarkProduct->setDescription('Digital Steam key for Cyberpunk 2077. Instant delivery after payment.');
        $benchmarkProduct->setPlatform('Steam');
        $benchmarkProduct->setPriceCents(2999);
        $benchmarkProduct->setAvailableStock(20);
        $benchmarkProduct->setIsActive(true);
        $benchmarkProduct->setCreatedAt($now);

        $this->entityManager->persist($benchmarkProduct);
        $this->createKeysForProduct($benchmarkProduct, 20, $now);
        $this->entityManager->flush();

        // 3. Create the rest of the catalog
        $gameNames = [
            'Steam Gift Card', 'The Witcher 3', 'S.T.A.L.K.E.R. 2', 'Elden Ring',
            'Counter-Strike 2', 'Half-Life Alyx', 'Baldur\'s Gate 3', 'Red Dead Redemption 2',
            'Hollow Knight', 'Hades', 'DOOM Eternal', 'Frostpunk',
            'Civilization VI', 'Disco Elysium', 'Metro Exodus', 'Dark Souls III',
        ];
        $editions = ['Standard Edition', 'Deluxe Edition', 'Ultimate Edition', 'Gold Edition', 'DLC Pack'];
        $platforms = ['Steam', 'Steam Global', 'GOG', 'Epic Games'];

        $batchSize = 500;
        $output->writeln("Generating {$totalProducts} products...");

        for ($i = 2; $i <= $totalProducts; $i++) {
            $category = $categories[$i % count($categories)];
            $gameName = $gameNames[$i % count($gameNames)];
            $edition = $editions[$i % count($editions)];
            $platform = $platforms[$i % count($platforms)];

            // Make every 20th product out of stock (0 keys) to test the "available " filter
            $stock = ($i % 20 === 0) ? 0 : 2;
            $priceCents = (random_int(5, 60) * 100) - 1; // Example: 1999 = $19.99

            $product = new Product();
            $product->setCategory($category);
            $product->setTitle("{$gameName} {$edition} #{$i}");
            $product->setSlug("product-{$i}");
            $product->setDescription("Instant digital activation key for {$gameName} ({$platform}).");
            $product->setPlatform($platform);
            $product->setPriceCents($priceCents);
            $product->setAvailableStock($stock);
            $product->setIsActive(true);
            $product->setCreatedAt($now);

            $this->entityManager->persist($product);
            $this->createKeysForProduct($product, $stock, $now);

            // Save to DB every 500 products and free PHP memory
            if ($i % $batchSize === 0) {
                $this->entityManager->flush();
                $this->entityManager->clear();

                // Reload categories after clear() because Doctrine stops tracking old objects
                $categories = $this->categoryRepository->findAll();

                $output->writeln("Saved {$i} / {$totalProducts} products...");
            }
        }

        // Save any remaining products from the last incomplete batch
        $this->entityManager->flush();
        $this->entityManager->clear();

        $output->writeln('Done! Catalog seeding finished.');

        return Command::SUCCESS;
    }

    private function createKeysForProduct(Product $product, int $count, \DateTimeImmutable $createdAt): void
    {
        for ($k = 0; $k < $count; $k++) {
            // Generate a unique fake Steam key like A1B2C-D3E4F-12345-67890
            $rawHex = strtoupper(bin2hex(random_bytes(10)));
            $fakeKey = implode('-', str_split($rawHex, 5));

            // Encrypt the key using AES-256-GCM before saving to PostgreSQL
            $encrypted = $this->keyCryptoService->encrypt($fakeKey);

            $key = new ActivationKey();
            $key->setProduct($product);
            $key->setKeyHash($encrypted->keyHash);
            $key->setKeyCiphertext($encrypted->keyCiphertext);
            $key->setEncryptionIv($encrypted->encryptionIv);
            $key->setAuthTag($encrypted->authTag);
            $key->setKeyMask($encrypted->keyMask);
            $key->setStatus(ActivationKeyStatus::AVAILABLE);
            $key->setCreatedAt($createdAt);

            $this->entityManager->persist($key);
        }
    }
}