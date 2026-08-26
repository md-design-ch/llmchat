<?php
declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Document;
use App\Message\IngestDocument;
use App\Service\RagClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class IngestDocumentHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RagClient $rag,
        private string $uploadDir,
    ) {}

    public function __invoke(IngestDocument $message): void
    {
        $document = $this->entityManager->find(Document::class, $message->documentId);
        if (!$document instanceof Document) {
            return;
        }

        $path = rtrim($this->uploadDir, '/').'/'.$document->getStoredName();
        if (!is_file($path)) {
            $document->setStatus('failed')->setError('The uploaded PDF is missing from storage.');
            $this->entityManager->flush();
            throw new UnrecoverableMessageHandlingException('The uploaded PDF is missing from storage.');
        }

        $document->setStatus('processing')->setError(null);
        $this->entityManager->flush();

        try {
            $this->rag->ingest($document, $path);
            $document->setStatus('ready')->setError(null);
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            $this->entityManager->clear();
            $currentDocument = $this->entityManager->find(Document::class, $message->documentId);
            if (!$currentDocument instanceof Document) {
                return;
            }
            $currentDocument->setError(mb_substr($exception->getMessage(), 0, 2000));
            $this->entityManager->flush();
            throw $exception;
        }
    }
}
