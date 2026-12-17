<?php
namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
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
    #[ORM\Column(length: 120, nullable: true)] private ?string $displayName = null;
    #[ORM\Column(length: 500, nullable: true)] private ?string $bookTitle = null;
    /** The cover bytes live in an unmapped column; they are streamed by CoverController, never hydrated. */
    #[ORM\Column(length: 64, nullable: true)] private ?string $coverMime = null;
    #[ORM\Column] private \DateTimeImmutable $createdAt;
    /** @var Collection<int, Category> */
    #[ORM\ManyToMany(targetEntity: Category::class)]
    #[ORM\JoinTable(name: 'document_category')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    #[ORM\OrderBy(['name' => 'ASC'])]
    private Collection $categories;
    public function __construct(User $owner, string $originalName, string $storedName) { $this->owner = $owner; $this->originalName = $originalName; $this->storedName = $storedName; $this->createdAt = new \DateTimeImmutable(); $this->categories = new ArrayCollection(); }
    public function getId(): ?int { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getOriginalName(): string { return $this->originalName; }
    public function getStoredName(): string { return $this->storedName; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): self { $this->status = $status; return $this; }
    public function getError(): ?string { return $this->error; }
    public function setError(?string $error): self { $this->error = $error; return $this; }
    public function getDisplayName(): ?string { return $this->displayName; }
    public function setDisplayName(?string $displayName): self { $this->displayName = $displayName; return $this; }
    public function getBookTitle(): ?string { return $this->bookTitle; }
    public function setBookTitle(?string $bookTitle): self { $this->bookTitle = $bookTitle; return $this; }
    public function getCoverMime(): ?string { return $this->coverMime; }
    public function hasCover(): bool { return $this->coverMime !== null; }
    /** What to call this book in lists and in chat: the user's name, else the printed title, else the filename. */
    public function getLabel(): string { return $this->displayName ?? $this->bookTitle ?? $this->originalName; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    /** @return Collection<int, Category> */
    public function getCategories(): Collection { return $this->categories; }
    public function hasCategory(Category $category): bool { return $this->categories->contains($category); }
    /** @param iterable<Category> $categories */
    public function setCategories(iterable $categories): self
    {
        $this->categories->clear();
        foreach ($categories as $category) {
            $this->categories->add($category);
        }

        return $this;
    }
}
