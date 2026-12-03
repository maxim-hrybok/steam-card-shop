<?php

namespace App\Controller;

use App\Repository\ProductRepository;
use App\Service\MeilisearchService;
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
     * Fast full-text search endpoint powered by Meilisearch (NFR-01).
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

        $filters = [];
        if ($category !== '') {
            $filters[] = sprintf('category_slug = "%s"', str_replace('"', '', $category));
        }
        if ($platform !== '') {
            $filters[] = sprintf('platform = "%s"', str_replace('"', '', $platform));
        }
        if ($inStock) {
            $filters[] = 'in_stock = true';
        }
        if ($maxPrice !== null && $maxPrice !== '' && is_numeric($maxPrice)) {
            $filters[] = sprintf('price <= %.2f', (float) $maxPrice);
        }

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
     * Baseline relational search delegating SQL query execution to ProductRepository.
     */
    #[Route('/api/search-sql', name: 'app_api_search_sql', methods: ['GET'])]
    public function searchSqlBaseline(Request $request, ProductRepository $productRepository): JsonResponse
    {
        $startTime = microtime(true);

        $query = trim((string) $request->query->get('q', ''));
        $category = trim((string) $request->query->get('category', ''));
        $platform = trim((string) $request->query->get('platform', ''));
        $inStock = $request->query->getBoolean('in_stock', false);
        $maxPriceRaw = $request->query->get('max_price');
        $maxPrice = ($maxPriceRaw !== null && $maxPriceRaw !== '' && is_numeric($maxPriceRaw))
            ? (float) $maxPriceRaw
            : null;
        $sort = trim((string) $request->query->get('sort', ''));

        $result = $productRepository->searchBySqlLike(
            $query,
            $category,
            $platform,
            $inStock,
            $maxPrice,
            $sort,
            limit: 24
        );
        $elapsedMs = round((microtime(true) - $startTime) * 1000, 2);

        return $this->json([
            'engine' => 'sql_like',
            'query' => $query,
            'hits' => $result['hits'],
            'totalHits' => $result['totalHits'],
            'facets' => [],
            'engineTimeMs' => $elapsedMs,
            'totalTimeMs' => $elapsedMs,
        ]);
    }
}