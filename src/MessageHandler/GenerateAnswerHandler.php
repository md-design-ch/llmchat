<?php
declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Generation;
use App\Entity\Message;
use App\Message\GenerateAnswer;
use App\Service\LlamaClient;
use App\Service\RagClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Produces the answer away from the browser's request. Everything the reader needs is written to
 * the generation row as it arrives, so the answer survives a closed tab and the user can stop it
 * from any device by flipping cancel_requested.
 */
#[AsMessageHandler]
final class GenerateAnswerHandler
{
    /** Never write to the row more often than this; a token-per-write would hammer PostgreSQL. */
    private const FLUSH_INTERVAL = 0.2;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RagClient $rag,
        private readonly LlamaClient $llama,
    ) {}

    public function __invoke(GenerateAnswer $message): void
    {
        $generation = $this->entityManager->find(Generation::class, $message->generationId);
        // A retry after a crash must not produce the answer twice, and a run canceled while it
        // was still queued never starts.
        if (!$generation instanceof Generation || $generation->getStatus() !== Generation::QUEUED) {
            return;
        }
        if ($generation->isCancelRequested()) {
            $generation->setStatus(Generation::CANCELED);
            $this->entityManager->flush();

            return;
        }

        $conversation = $generation->getConversation();
        $generation->setStatus(Generation::RUNNING)->setStatusText('Searching your library…');
        $this->entityManager->flush();

        try {
            $previousSources = [];
            $latestAssistantSeen = false;
            $latestAssistantHasSources = false;
            foreach (array_reverse($conversation->getMessages()->toArray()) as $previous) {
                if ($previous->getRole() !== 'assistant') continue;
                $messageSources = $previous->getSources() ?? [];
                if (!$latestAssistantSeen) {
                    $latestAssistantSeen = true;
                    $latestAssistantHasSources = $messageSources !== [];
                }
                if ($messageSources === []) continue;
                $previousSources = $messageSources;
                break;
            }
            $sources = $this->rag->search(
                $generation->getPrompt(),
                (int) $conversation->getOwner()->getId(),
                6,
                $generation->getPreferredDocumentId(),
                $previousSources,
                $conversation->isQuizMode() && $latestAssistantHasSources,
            );
            $generation->setStatusText($this->rag->describeSources($sources));
            $this->entityManager->flush();
            $generation->setStatusText('Reading the passages and drafting an answer…');
            $this->entityManager->flush();

            $history = [];
            foreach (array_slice($conversation->getMessages()->toArray(), -20) as $previous) {
                $history[] = ['role' => $previous->getRole(), 'content' => $previous->getContent()];
            }

            $canceled = $this->consume($generation, $history, $sources);

            $answer = trim($generation->getContent());
            if ($answer !== '') {
                $this->entityManager->persist(new Message($conversation, 'assistant', $answer, $sources));
                $conversation->touch();
            }
            $generation->setStatus($canceled ? Generation::CANCELED : Generation::DONE);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            // The row is the only channel back to the browser, so a failure has to land in it —
            // through DBAL, because a failure inside flush() leaves the entity manager closed.
            $this->entityManager->getConnection()->executeStatement(
                'UPDATE generation SET status = ?, error = ?, updated_at = NOW() WHERE id = ?',
                [Generation::FAILED, 'Model connection failed: '.$e->getMessage(), $message->generationId],
            );
        }
    }

    /**
     * @param array<int, array{role:string,content:string}> $history
     * @param array<int, array<string,mixed>>               $sources
     *
     * @return bool whether the user stopped the answer
     */
    private function consume(Generation $generation, array $history, array $sources): bool
    {
        $stream = $this->llama->stream(
            $history,
            $sources,
            $generation->getThinking(),
            $generation->getConversation()->getMode(),
        );
        $lastFlush = microtime(true);
        $dirty = false;

        foreach ($stream as $event) {
            match ($event['type']) {
                'thinking' => $generation->appendReasoning($event['text']),
                'delta' => $generation->appendContent($event['text']),
                'status' => $generation->setStatusText($event['text']),
                'retry' => $generation->restart(),
                'error' => $generation->setError($event['text']),
                default => null,
            };
            $dirty = true;

            if (microtime(true) - $lastFlush < self::FLUSH_INTERVAL) {
                continue;
            }
            $generation->touch();
            $this->entityManager->flush();
            $lastFlush = microtime(true);
            $dirty = false;

            if ($this->isCancelRequested($generation)) {
                // Returning drops the generator, which closes the llama.cpp connection.
                return true;
            }
        }

        if ($dirty) {
            $generation->touch();
            $this->entityManager->flush();
        }

        return $this->isCancelRequested($generation);
    }

    /** Read past the identity map: the flag is set by a different process. */
    private function isCancelRequested(Generation $generation): bool
    {
        return (bool) $this->entityManager->getConnection()->fetchOne(
            'SELECT cancel_requested FROM generation WHERE id = ?',
            [$generation->getId()],
        );
    }
}
