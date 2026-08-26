<?php
namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'conversation')]
class Conversation
{
    public const MODE_STUDY = 'study';
    public const MODE_QUIZ = 'quiz';
    public const MODES = [self::MODE_STUDY, self::MODE_QUIZ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'conversations'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private User $owner;
    #[ORM\Column(length: 160)] private string $title = 'New conversation';
    #[ORM\Column(length: 16)] private string $mode = self::MODE_STUDY;
    #[ORM\Column] private \DateTimeImmutable $createdAt;
    #[ORM\Column] private \DateTimeImmutable $updatedAt;
    /** @var Collection<int, Message> */
    #[ORM\OneToMany(mappedBy: 'conversation', targetEntity: Message::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'ASC'])] private Collection $messages;
    public function __construct(User $owner) { $this->owner = $owner; $this->createdAt = $this->updatedAt = new \DateTimeImmutable(); $this->messages = new ArrayCollection(); }
    public function getId(): ?int { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): self { $this->title = mb_substr(trim($title), 0, 160); return $this; }
    public function getMode(): string { return $this->mode; }
    public function isQuizMode(): bool { return $this->mode === self::MODE_QUIZ; }
    public function setMode(string $mode): self
    {
        if (!in_array($mode, self::MODES, true)) throw new \InvalidArgumentException('Unknown conversation mode.');
        $this->mode = $mode;

        return $this;
    }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }
    /** @return Collection<int, Message> */ public function getMessages(): Collection { return $this->messages; }
    public function addMessage(Message $message): void { if (!$this->messages->contains($message)) $this->messages->add($message); }
}
