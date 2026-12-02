<?php

namespace App\Controller;

use App\Service\MeilisearchService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class StorefrontController extends AbstractController
{
    #[Route('/', name: 'app_storefront', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('storefront/index.html.twig');
    }

    /**
     * Fast full-text search endpoint powered by Meilisearch
     */
    #[Route('/api/search', name: 'app_api_search', methods: ['GET'])]
    public function searchMeilisearch(Request $request, MeilisearchService $meilisearch): JsonResponse
    {
        $startTime = microtime(true);

        $query = trim((string) $request->query->get('q', ''));
        $category = trim((string) $request->query->get('category', ''));
        $platform = trim((string) $request->query->get('platform', ''));
        $inStock = $request->query->getBoolean('in_stock', false);
        $maxPrice = $request->query->get('max_price');
        $sort = trim((string) $request->query->get('sort', ''));

        // Build Meilisearch filter list safely
        $filters = [];
        if ($category !== '') {
            $safeCategory = str_replace('"', '', $category);
            $filters[] = sprintf('category_slug = "%s"', $safeCategory);
        }
        if ($platform !== '') {
            $safePlatform = str_replace('"', '', $platform);
            $filters[] = sprintf('platform = "%s"', $safePlatform);
        }
        if ($inStock) {
            $filters[] = 'in_stock = true';
        }
        if ($maxPrice !== null && $maxPrice !== '' && is_numeric($maxPrice)) {
            $filters[] = sprintf('price <= %.2f', (float) $maxPrice);
        }

        // Allow only whitelisted sort options
        $allowedSorts = ['price:asc', 'price:desc', 'created_at:desc'];
        $safeSort = in_array($sort, $allowedSorts, true) ? $sort : null;

        $result = $meilisearch->search($query, $filters, $safeSort, limit: 24);
        $elapsedMs = round((microtime(true) - $startTime) * 1000, 2);

        return $this->json([
            'engine' => 'meilisearch',
            'query' => $query,
            'hits' => $result['hits'] ?? [],
            'totalHits' => $result['estimatedTotalHits'] ?? 0,
            'facets' => $result['facetDistribution'] ?? [],
            'engineTimeMs' => $result['processingTimeMs'] ?? 0,
            'totalTimeMs' => $elapsedMs,
        ]);
    }

    /**
     * Baseline relational search using SQL ILIKE '%keyword%' for Chapter 4 benchmarking.
     */
    #[Route('/api/search-sql', name: 'app_api_search_sql', methods: ['GET'])]
    public function searchSqlBaseline(Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        $startTime = microtime(true);

        $query = trim((string) $request->query->get('q', ''));
        $category = trim((string) $request->query->get('category', ''));
        $platform = trim((string) $request->query->get('platform', ''));
        $inStock = $request->query->getBoolean('in_stock', false);
        $maxPrice = $request->query->get('max_price');
        $sort = trim((string) $request->query->get('sort', ''));

        $where = ['p.is_active = TRUE'];
        $params = [];

        // Leading-wildcard LIKE forces a sequential scan on PostgreSQL (baseline for NFR-01)
        if ($query !== '') {
            $where[] = '(p.title ILIKE :pattern OR p.description ILIKE :pattern OR p.platform ILIKE :pattern)'; // ILIKE is case-insensitive in PostgreSQL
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
        if ($maxPrice !== null && $maxPrice !== '' && is_numeric($maxPrice)) {
            $where[] = 'p.price_cents <= :maxPriceCents';
            $params['maxPriceCents'] = (int) round(((float) $maxPrice) * 100);
        }

        $orderBy = match ($sort) {
            'price:asc' => 'p.price_cents ASC',
            'price:desc' => 'p.price_cents DESC',
            default => 'p.id ASC',
        };

        $whereSql = implode(' AND ', $where);
        $connection = $entityManager->getConnection();

        // Count total matching rows
        $totalHits = (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM products p JOIN categories c ON c.id = p.category_id WHERE {$whereSql}",
            $params
        );

        // Fetch first 24 products
        $rows = $connection->fetchAllAssociative(
            "SELECT p.id, p.slug, p.title, p.description, p.platform, p.price_cents, p.available_stock,
                    c.slug AS category_slug, c.name AS category_name
             FROM products p
             JOIN categories c ON c.id = p.category_id
             WHERE {$whereSql}
             ORDER BY {$orderBy}
             LIMIT 24",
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

        $elapsedMs = round((microtime(true) - $startTime) * 1000, 2);

        return $this->json([
            'engine' => 'sql_like',
            'query' => $query,
            'hits' => $hits,
            'totalHits' => $totalHits,
            'facets' => [],
            'engineTimeMs' => $elapsedMs,
            'totalTimeMs' => $elapsedMs,
        ]);
    }
}