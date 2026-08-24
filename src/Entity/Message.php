<?php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Message
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne(targetEntity: Conversation::class, inversedBy: 'messages'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private Conversation $conversation;
    #[ORM\Column(length: 16)] private string $role;
    #[ORM\Column(type: 'text')] private string $content;
    #[ORM\Column(type: 'json', nullable: true)] private ?array $sources;
    #[ORM\Column] private \DateTimeImmutable $createdAt;
    public function __construct(Conversation $conversation, string $role, string $content, ?array $sources = null) { $this->conversation = $conversation; $this->role = $role; $this->content = $content; $this->sources = $sources; $this->createdAt = new \DateTimeImmutable(); $conversation->addMessage($this); }
    public function getId(): ?int { return $this->id; }
    public function getRole(): string { return $this->role; }
    public function getContent(): string { return $this->content; }
    public function getSources(): ?array { return $this->sources; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
