<?php
declare(strict_types=1);

namespace App\Command;

use App\Entity\Document;
use App\Message\IngestDocument;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:retry-document', description: 'Queue a failed document for background ingestion again')]
final class RetryDocumentCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $bus,
        private readonly string $uploadDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'Document ID');
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Also re-ingest a document that is already ready, e.g. to backfill figures after a pipeline change');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $document = $this->entityManager->find(Document::class, (int) $input->getArgument('id'));
        if (!$document instanceof Document) {
            $output->writeln('<error>Document not found.</error>');
            return Command::FAILURE;
        }
        $retryable = ['failed', 'queued'];
        if ($input->getOption('force')) {
            $retryable[] = 'ready';
        }
        if (!in_array($document->getStatus(), $retryable, true)) {
            $output->writeln('<error>Only failed or queued documents can be retried. Pass --force to re-ingest a ready document.</error>');
            return Command::FAILURE;
        }
        if (!is_file(rtrim($this->uploadDir, '/').'/'.$document->getStoredName())) {
            $output->writeln('<error>The stored PDF is missing.</error>');
            return Command::FAILURE;
        }

        $document->setStatus('queued')->setError(null);
        $this->entityManager->flush();
        $this->bus->dispatch(new IngestDocument((int) $document->getId()));
        $output->writeln(sprintf('<info>Document %d queued.</info>', $document->getId()));

        return Command::SUCCESS;
    }
}
