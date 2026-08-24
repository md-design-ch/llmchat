<?php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Document
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne(targetEntity: User::class), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private User $owner;
    #[ORM\Column(length: 255)] private string $originalName;
    #[ORM\Column(length: 255)] private string $storedName;
    #[ORM\Column(length: 32)] private string $status = 'queued';
    #[ORM\Column(type: 'text', nullable: true)] private ?string $error = null;
    #[ORM\Column] private \DateTimeImmutable $createdAt;
    public function __construct(User $owner, string $originalName, string $storedName) { $this->owner = $owner; $this->originalName = $originalName; $this->storedName = $storedName; $this->createdAt = new \DateTimeImmutable(); }
    public function getId(): ?int { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getOriginalName(): string { return $this->originalName; }
    public function getStoredName(): string { return $this->storedName; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): self { $this->status = $status; return $this; }
    public function getError(): ?string { return $this->error; }
    public function setError(?string $error): self { $this->error = $error; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
