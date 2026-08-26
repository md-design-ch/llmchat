<?php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One answer being produced by the worker. The row is the single source of truth for a running
 * answer: the browser only reads from it, so closing the tab, switching apps or losing the
 * network never stops generation, and reopening the conversation reattaches to it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'generation')]
#[ORM\Index(name: 'IDX_GENERATION_ACTIVE', columns: ['conversation_id', 'status'])]
class Generation
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const CANCELED = 'canceled';
    public const FAILED = 'failed';

    /** Statuses the worker can still move away from. */
    public const ACTIVE = [self::QUEUED, self::RUNNING];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne(targetEntity: Conversation::class), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private Conversation $conversation;
    #[ORM\Column(length: 16)] private string $status = self::QUEUED;
    #[ORM\Column(type: 'text')] private string $prompt;
    #[ORM\Column(nullable: true)] private ?bool $thinking = null;
    #[ORM\Column(nullable: true)] private ?int $preferredDocumentId = null;
    #[ORM\Column(type: 'text')] private string $statusText = 'Queued…';
    #[ORM\Column(type: 'text')] private string $reasoning = '';
    #[ORM\Column(type: 'text')] private string $content = '';
    #[ORM\Column(type: 'text', nullable: true)] private ?string $error = null;
    #[ORM\Column] private bool $cancelRequested = false;
    /** Bumped when the model restarts its answer, so a reattaching browser discards what it had. */
    #[ORM\Column] private int $revision = 0;
    #[ORM\Column] private \DateTimeImmutable $createdAt;
    #[ORM\Column] private \DateTimeImmutable $updatedAt;

    public function __construct(Conversation $conversation, string $prompt, ?bool $thinking, ?int $preferredDocumentId)
    {
        $this->conversation = $conversation;
        $this->prompt = $prompt;
        $this->thinking = $thinking;
        $this->preferredDocumentId = $preferredDocumentId;
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getConversation(): Conversation { return $this->conversation; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): self { $this->status = $status; return $this->touch(); }
    public function isActive(): bool { return in_array($this->status, self::ACTIVE, true); }
    public function getPrompt(): string { return $this->prompt; }
    public function getThinking(): ?bool { return $this->thinking; }
    public function getPreferredDocumentId(): ?int { return $this->preferredDocumentId; }
    public function getStatusText(): string { return $this->statusText; }
    public function setStatusText(string $text): self { $this->statusText = $text; return $this->touch(); }
    public function getReasoning(): string { return $this->reasoning; }
    public function appendReasoning(string $text): self { $this->reasoning .= $text; return $this; }
    public function getContent(): string { return $this->content; }
    public function appendContent(string $text): self { $this->content .= $text; return $this; }
    public function getError(): ?string { return $this->error; }
    public function setError(?string $error): self { $this->error = $error; return $this->touch(); }
    public function isCancelRequested(): bool { return $this->cancelRequested; }
    public function requestCancel(): self { $this->cancelRequested = true; return $this->touch(); }
    public function getRevision(): int { return $this->revision; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** The model abandoned its first attempt; start the answer over. */
    public function restart(): self
    {
        $this->reasoning = '';
        $this->content = '';
        ++$this->revision;

        return $this->touch();
    }

    public function touch(): self { $this->updatedAt = new \DateTimeImmutable(); return $this; }
}
