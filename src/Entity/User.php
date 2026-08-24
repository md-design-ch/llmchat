<?php
namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\Column(length: 80, unique: true)] private string $username;
    #[ORM\Column] private string $password;
    #[ORM\Column(type: 'json')] private array $roles = [];
    /** @var Collection<int, Conversation> */
    #[ORM\OneToMany(mappedBy: 'owner', targetEntity: Conversation::class, orphanRemoval: true)] private Collection $conversations;
    public function __construct(string $username = '') { $this->username = $username; $this->conversations = new ArrayCollection(); }
    public function getId(): ?int { return $this->id; }
    public function getUserIdentifier(): string { return $this->username; }
    public function getUsername(): string { return $this->username; }
    public function setUsername(string $username): self { $this->username = trim($username); return $this; }
    public function getPassword(): string { return $this->password; }
    public function setPassword(string $password): self { $this->password = $password; return $this; }
    public function getRoles(): array { return array_values(array_unique([...$this->roles, 'ROLE_USER'])); }
    public function setRoles(array $roles): self { $this->roles = $roles; return $this; }
    public function eraseCredentials(): void {}
}
