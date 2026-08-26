<?php
declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Document;
use App\Message\IngestDocument;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final readonly class IngestFailureSubscriber
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    #[AsEventListener]
    public function onWorkerMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof IngestDocument) {
            return;
        }

        $document = $this->entityManager->find(Document::class, $message->documentId);
        if (!$document instanceof Document) {
            return;
        }

        $document->setStatus('failed')->setError(mb_substr($event->getThrowable()->getMessage(), 0, 2000));
        $this->entityManager->flush();
    }
}
