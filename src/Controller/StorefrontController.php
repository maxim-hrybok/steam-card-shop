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
            $safeCategory = str_replace('"', '', $category);
            $filters[] = 'category_slug = "' . $safeCategory . '"';
        }
        if ($platform !== '') {
            $safePlatform = str_replace('"', '', $platform);
            $filters[] = 'platform = "' . $safePlatform . '"';
        }
        if ($inStock) {
            $filters[] = 'in_stock = true';
        }
        if ($maxPrice !== null && $maxPrice !== '' && is_numeric($maxPrice)) {
            $formattedPrice = number_format((float) $maxPrice, 2, '.', '');
            $filters[] = 'price <= ' . $formattedPrice;
        }

        $allowedSorts = ['price:asc', 'price:desc', 'created_at:desc'];
        $safeSort = null;
        if (in_array($sort, $allowedSorts, true)) {
            $safeSort = $sort;
        }

        $result = $meilisearch->search($query, $filters, $safeSort, 24);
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

    #[Route('/api/search-sql', name: 'app_api_search_sql', methods: ['GET'])]
    public function searchSqlBaseline(Request $request, ProductRepository $productRepository): JsonResponse
    {
        $startTime = microtime(true);

        $query = trim((string) $request->query->get('q', ''));
        $category = trim((string) $request->query->get('category', ''));
        $platform = trim((string) $request->query->get('platform', ''));
        $inStock = $request->query->getBoolean('in_stock', false);
        $maxPriceRaw = $request->query->get('max_price');
        $sort = trim((string) $request->query->get('sort', ''));

        $maxPrice = null;
        if ($maxPriceRaw !== null && $maxPriceRaw !== '' && is_numeric($maxPriceRaw)) {
            $maxPrice = (float) $maxPriceRaw;
        }

        $result = $productRepository->searchBySqlLike(
            $query,
            $category,
            $platform,
            $inStock,
            $maxPrice,
            $sort,
            24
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