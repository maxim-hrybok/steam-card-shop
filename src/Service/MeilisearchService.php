<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

class MeilisearchService
{
    private const INDEX_NAME = 'products';

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $meilisearchUrl,
        private string $masterKey,
    ) {
        $this->meilisearchUrl = rtrim($meilisearchUrl, '/');
    }

    /**
     * Create the products index and apply settings from Table 2.5 (ranking rules, facets, typo tolerance).
     */
    public function configureIndex(): void
    {
        // Ensure index exists with "id" as the primary key
        $this->request('POST', '/indexes', [
            'uid' => self::INDEX_NAME,
            'primaryKey' => 'id',
        ]);

        // Apply search, filter, sort, ranking, and typo settings
        $this->request('PATCH', '/indexes/' . self::INDEX_NAME . '/settings', [
            'searchableAttributes' => ['title', 'platform', 'category_name', 'description'],
            'filterableAttributes' => ['category_slug', 'platform', 'price', 'in_stock'],
            'sortableAttributes' => ['price', 'created_at', 'title'],
            'rankingRules' => ['words', 'typo', 'proximity', 'attribute', 'sort', 'exactness'],
            'typoTolerance' => [
                'enabled' => true,
                'minWordSizeForTypos' => [
                    'oneTypo' => 5,
                    'twoTypos' => 9,
                ],
            ],
        ]);
    }

    /**
     * Insert or overwrite a batch of product documents in Meilisearch.
     *
     * @param list<array<string, mixed>> $documents
     */
    public function indexDocuments(array $documents): void
    {
        if ($documents === []) {
            return;
        }

        $this->request('POST', '/indexes/' . self::INDEX_NAME . '/documents?primaryKey=id', $documents);
    }

    /**
     * Insert or overwrite a single product document (idempotent update).
     *
     * @param array<string, mixed> $document
     */
    public function indexProduct(array $document): void
    {
        $this->indexDocuments([$document]);
    }

    /**
     * Run a full-text search query with optional filters, sorting, and facet counts.
     *
     * @param list<string> $filters
     * @return array<string, mixed>
     */
    public function search(
        string $query = '',
        array $filters = [],
        ?string $sort = null,
        int $limit = 24,
        int $offset = 0,
    ): array {
        $payload = [
            'q' => $query,
            'limit' => $limit,
            'offset' => $offset,
            'facets' => ['category_slug', 'platform', 'in_stock'],
        ];

        if ($filters !== []) {
            $payload['filter'] = $filters;
        }

        if ($sort !== null && $sort !== '') {
            $payload['sort'] = [$sort];
        }

        return $this->request('POST', '/indexes/' . self::INDEX_NAME . '/search', $payload);
    }

    /**
     * Send an authenticated JSON request to the Meilisearch REST API.
     *
     * @param array<string, mixed>|list<array<string, mixed>> $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $body): array
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($this->masterKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->masterKey;
        }

        $response = $this->httpClient->request($method, $this->meilisearchUrl . $path, [
            'headers' => $headers,
            'json' => $body,
        ]);

        return $response->toArray(false);
    }
}