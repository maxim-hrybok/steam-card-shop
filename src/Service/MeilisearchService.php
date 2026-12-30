<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

class MeilisearchService
{
    private const INDEX_NAME = 'products';
    private const TASK_POLL_INTERVAL_US = 100000;
    private const DEFAULT_TASK_TIMEOUT_MS = 15000;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $meilisearchUrl,
        private string $masterKey,
    ) {
        $this->meilisearchUrl = rtrim($meilisearchUrl, '/');
    }

    public function configureIndex(): void
    {
        // Create index if it does not exist yet
        $createTask = $this->request('POST', '/indexes', [
            'uid' => self::INDEX_NAME,
            'primaryKey' => 'id',
        ]);
        $this->waitForTask($this->extractTaskUid($createTask), self::DEFAULT_TASK_TIMEOUT_MS, ['index_already_exists']);

        $settingsTask = $this->request('PATCH', '/indexes/' . self::INDEX_NAME . '/settings', [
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
        $this->waitForTask($this->extractTaskUid($settingsTask));
    }

    public function indexDocuments(array $documents, bool $waitForCompletion = true): void
    {
        if ($documents === []) {
            return;
        }

        $task = $this->request(
            'POST',
            '/indexes/' . self::INDEX_NAME . '/documents?primaryKey=id',
            $documents
        );

        if ($waitForCompletion) {
            $this->waitForTask($this->extractTaskUid($task));
        }
    }

    public function indexProduct(array $document): void
    {
        $this->indexDocuments([$document], true);
    }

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

    // Poll Meilisearch task status until it finishes or exceeds the timeout
    public function waitForTask(
        int $taskUid,
        int $timeoutMs = self::DEFAULT_TASK_TIMEOUT_MS,
        array $allowErrorCodes = [],
    ): array {
        $deadline = microtime(true) + ($timeoutMs / 1000);

        while (true) {
            $task = $this->request('GET', '/tasks/' . $taskUid);
            $status = (string) ($task['status'] ?? '');

            if ($status === 'succeeded') {
                return $task;
            }

            if ($status === 'failed' || $status === 'canceled') {
                $errorCode = (string) ($task['error']['code'] ?? '');
                if ($errorCode !== '' && in_array($errorCode, $allowErrorCodes, true)) {
                    return $task;
                }

                if ($errorCode === '') {
                    $errorCode = 'no_code';
                }
                $errorMessage = (string) ($task['error']['message'] ?? 'Unknown Meilisearch task error');

                throw new \RuntimeException(
                    "Meilisearch task #{$taskUid} ended with status \"{$status}\" ({$errorCode}): {$errorMessage}"
                );
            }

            if (microtime(true) >= $deadline) {
                throw new \RuntimeException(
                    "Timed out waiting for Meilisearch task #{$taskUid} (last status: {$status})."
                );
            }

            usleep(self::TASK_POLL_INTERVAL_US);
        }
    }

    private function extractTaskUid(array $taskResponse): int
    {
        if (!isset($taskResponse['taskUid']) || !is_int($taskResponse['taskUid'])) {
            throw new \RuntimeException('Meilisearch response did not include a valid integer taskUid.');
        }

        return $taskResponse['taskUid'];
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($this->masterKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->masterKey;
        }

        $options = ['headers' => $headers];
        if ($body !== null) {
            $options['json'] = $body;
        }

        $response = $this->httpClient->request($method, $this->meilisearchUrl . $path, $options);
        $statusCode = $response->getStatusCode();
        $data = $response->toArray(false);

        if ($statusCode >= 400) {
            $errorCode = (string) ($data['code'] ?? 'http_error');
            $message = (string) ($data['message'] ?? 'Unexpected Meilisearch HTTP error');

            throw new \RuntimeException(
                "Meilisearch API {$method} {$path} failed with HTTP {$statusCode} ({$errorCode}): {$message}"
            );
        }

        return $data;
    }
}