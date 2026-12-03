<?php

namespace App\Repository;

use App\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Product>
 */
class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }

    /**
     * Baseline relational search using SQL ILIKE '%keyword%' for Chapter 4 benchmarking.
     *
     * @return array{hits: list<array<string, mixed>>, totalHits: int}
     */
    public function searchBySqlLike(
        string $query = '',
        string $category = '',
        string $platform = '',
        bool $inStock = false,
        ?float $maxPrice = null,
        string $sort = '',
        int $limit = 24,
    ): array {
        $where = ['p.is_active = TRUE'];
        $params = [];

        if ($query !== '') {
            $where[] = '(p.title ILIKE :pattern OR p.description ILIKE :pattern OR p.platform ILIKE :pattern)';
            $params['pattern'] = '%' . $query . '%';
        }
        if ($category !== '') {
            $where[] = 'c.slug = :category';
            $params['category'] = $category;
        }
        if ($platform !== '') {
            $where[] = 'p.platform = :platform';
            $params['platform'] = $platform;
        }
        if ($inStock) {
            $where[] = 'p.available_stock > 0';
        }
        if ($maxPrice !== null) {
            $where[] = 'p.price_cents <= :maxPriceCents';
            $params['maxPriceCents'] = (int) round($maxPrice * 100);
        }

        $orderBy = match ($sort) {
            'price:asc' => 'p.price_cents ASC',
            'price:desc' => 'p.price_cents DESC',
            default => 'p.id ASC',
        };

        $whereSql = implode(' AND ', $where);
        $connection = $this->getEntityManager()->getConnection();

        $totalHits = (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM products p JOIN categories c ON c.id = p.category_id WHERE {$whereSql}",
            $params
        );

        $rows = $connection->fetchAllAssociative(
            "SELECT p.id, p.slug, p.title, p.description, p.platform, p.price_cents, p.available_stock,
                    c.slug AS category_slug, c.name AS category_name
             FROM products p
             JOIN categories c ON c.id = p.category_id
             WHERE {$whereSql}
             ORDER BY {$orderBy}
             LIMIT {$limit}",
            $params
        );

        $hits = [];
        foreach ($rows as $row) {
            $stock = (int) $row['available_stock'];
            $priceCents = (int) $row['price_cents'];
            $hits[] = [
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
            ];
        }

        return [
            'hits' => $hits,
            'totalHits' => $totalHits,
        ];
    }
}