<?php
namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

class LlamaClient
{
    public function __construct(private HttpClientInterface $http, private string $llamaBaseUrl, private string $llamaModel, private string $systemPrompt) {}
    /** @param array<int, array{role:string,content:string}> $history @param array<int, array<string,mixed>> $sources */
    public function stream(array $history, array $sources): \Generator
    {
        $context = '';
        foreach ($sources as $i => $source) {
            $context .= sprintf("\n[%d] %s, page %s (%s)\n%s\n", $i + 1, $source['title'] ?? 'Document', $source['page'] ?? '?', $source['kind'] ?? 'text', $source['content'] ?? '');
        }
        $messages = [['role' => 'system', 'content' => $this->systemPrompt.($context ? "\n\nRetrieved book context:\n".$context : '')], ...$history];
        $response = $this->http->request('POST', rtrim($this->llamaBaseUrl, '/').'/v1/chat/completions', [
            'json' => ['model' => $this->llamaModel, 'messages' => $messages, 'stream' => true, 'temperature' => 0.2],
            'buffer' => false, 'timeout' => 600,
        ]);
        $buffer = '';
        foreach ($this->http->stream($response) as $chunk) {
            if ($chunk->isTimeout()) continue;
            $buffer .= $chunk->getContent();
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos)); $buffer = substr($buffer, $pos + 1);
                if (!str_starts_with($line, 'data:')) continue;
                $data = trim(substr($line, 5));
                if ($data === '[DONE]') return;
                $json = json_decode($data, true);
                $text = $json['choices'][0]['delta']['content'] ?? '';
                if (is_string($text) && $text !== '') yield $text;
            }
        }
    }
}
