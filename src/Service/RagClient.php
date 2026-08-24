<?php
namespace App\Service;

use App\Entity\Document;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class RagClient
{
    public function __construct(private HttpClientInterface $http, private string $ragBaseUrl) {}
    public function search(string $query, int $userId, int $limit = 6): array
    {
        try {
            $response = $this->http->request('POST', rtrim($this->ragBaseUrl, '/').'/search', ['json' => ['query' => $query, 'user_id' => $userId, 'limit' => $limit], 'timeout' => 15]);
            return $response->toArray()['results'] ?? [];
        } catch (\Throwable) { return []; }
    }
    public function ingest(Document $document, string $absolutePath): void
    {
        $response = $this->http->request('POST', rtrim($this->ragBaseUrl, '/').'/ingest', ['body' => ['document_id' => (string) $document->getId(), 'user_id' => (string) $document->getOwner()->getId(), 'title' => $document->getOriginalName(), 'file' => fopen($absolutePath, 'r')], 'timeout' => 600]);
        $response->getContent();
    }
}
