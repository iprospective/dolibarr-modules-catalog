<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    /** Signed up, the e-mail link not clicked yet. */
    public const STATUS_UNVERIFIED = 'unverified';
    /** E-mail confirmed, waiting for an administrator. */
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    /** Refused or deactivated by an administrator. */
    public const STATUS_DISABLED = 'disabled';

    /** Groups, from the most limited (where new accounts arrive by default) to the administrators. */
    public const GROUPS = [
        'ROLE_USER' => 'Inscrits (lecture)',
        'ROLE_MEMBER' => 'Membres',
        'ROLE_ADMIN' => 'Administrateurs',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    private string $email;

    #[ORM\Column(length: 100)]
    private string $displayName;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 16, options: ['default' => 'active'])]
    private string $status = self::STATUS_ACTIVE;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    /** Signed up on the site (null = created by an administrator, bin/console app:user:create). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $registeredAt = null;

    /**
     * A shared account (e.g. the DevCamp access, dolibarr@iprospective.fr): whoever is logged in
     * with it changes neither its settings nor its password (set with bin/console app:user:create --shared).
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $shared = false;

    /** Personal settings (account page): dashboard panels, Gravatar… — see App\Account\Preferences. */
    #[ORM\Column(type: Types::JSON, options: ['default' => '{}'])]
    private array $preferences = [];

    public function __construct(string $email, string $displayName)
    {
        $this->email = mb_strtolower($email);
        $this->displayName = $displayName;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): string { return $this->email; }
    public function getDisplayName(): string { return $this->displayName; }
    public function setDisplayName(string $n): static { $this->displayName = $n; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isShared(): bool { return $this->shared; }
    public function setShared(bool $v): static { $this->shared = $v; return $this; }

    /** Can change its password with a link sent by e-mail (not a shared account; administrators: CLI only). */
    public function canResetPasswordByEmail(): bool
    {
        return !$this->shared && !$this->isAdmin() && self::STATUS_ACTIVE === $this->status;
    }

    public function getStatus(): string { return $this->status; }
    public function setStatus(string $s): static { $this->status = $s; return $this; }
    public function isActive(): bool { return self::STATUS_ACTIVE === $this->status; }
    public function getEmailVerifiedAt(): ?\DateTimeImmutable { return $this->emailVerifiedAt; }
    public function markEmailVerified(): static { $this->emailVerifiedAt = new \DateTimeImmutable(); return $this; }
    public function getRegisteredAt(): ?\DateTimeImmutable { return $this->registeredAt; }
    public function markRegistered(): static { $this->registeredAt = new \DateTimeImmutable(); return $this; }

    /** The highest group of the account (GROUPS). */
    public function getGroup(): string
    {
        return $this->isAdmin() ? 'ROLE_ADMIN' : (\in_array('ROLE_MEMBER', $this->roles, true) ? 'ROLE_MEMBER' : 'ROLE_USER');
    }

    public function setGroup(string $group): static
    {
        return $this->setRoles(\array_key_exists($group, self::GROUPS) && 'ROLE_USER' !== $group ? [$group] : []);
    }

    public function getPreferences(): array { return $this->preferences; }
    public function setPreferences(array $p): static { $this->preferences = $p; return $this; }
    public function preference(string $key, mixed $default = null): mixed { return $this->preferences[$key] ?? $default; }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, 'ROLE_USER']));
    }

    /** @param list<string> $roles */
    public function setRoles(array $roles): static
    {
        $this->roles = array_values(array_diff($roles, ['ROLE_USER']));

        return $this;
    }

    public function isAdmin(): bool
    {
        return in_array('ROLE_ADMIN', $this->roles, true);
    }

    public function getPassword(): string { return $this->password; }
    public function setPassword(string $hash): static { $this->password = $hash; return $this; }
    public function hasPassword(): bool { return '' !== $this->password; }

    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);

        return $data;
    }

    /**
     * Compared with the account reloaded at each request: a password change, a deactivation or a
     * group change logs the open sessions out.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->getUserIdentifier() === $this->getUserIdentifier()
            && $user->getStatus() === $this->status
            && $user->getRoles() === $this->getRoles()
            // $this is the account kept in the session, whose password is only a crc32c (__serialize)
            && (hash_equals($this->password, $user->getPassword()) || hash_equals($this->password, hash('crc32c', $user->getPassword())));
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}
