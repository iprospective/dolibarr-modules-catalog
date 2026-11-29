<?php

namespace App\Entity;

use App\Repository\PersonRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Someone who worked on Dolibarr modules or on the core: a GitHub login and/or
 * the name shown on commits. PUBLIC data only — no e-mail address is ever
 * stored (a commit e-mail is only used, then dropped, to recognise the
 * GitHub "noreply" address that gives the login).
 */
#[ORM\Entity(repositoryClass: PersonRepository::class)]
#[ORM\Index(columns: ['name_key'])]
class Person
{
    use ActorStatusTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100, unique: true, nullable: true)]
    private ?string $login = null;

    /** GitHub avatar kept in the media store (RM3958) */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $avatar = null;

    #[ORM\Column(length: 255)]
    private string $name;

    /** normalized name, to merge the same person seen with and without login */
    #[ORM\Column(length: 255)]
    private string $nameKey;

    public function __construct(string $name, ?string $login = null)
    {
        $this->setName($name);
        $this->login = null !== $login ? mb_strtolower($login) : null;
    }

    public static function key(string $name): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower(trim($name)));

        return (string) preg_replace('/[^a-z0-9]+/', '', false !== $ascii ? $ascii : $name);
    }

    public function getId(): ?int { return $this->id; }
    public function getLogin(): ?string { return $this->login; }
    public function getAvatar(): ?string { return $this->avatar; }
    public function setAvatar(?string $file): static { $this->avatar = $file; return $this; }
    public function setLogin(?string $l): static { $this->login = null !== $l ? mb_strtolower($l) : null; return $this; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): static { $this->name = mb_substr(trim($n), 0, 255); $this->nameKey = self::key($n); return $this; }
    public function getNameKey(): string { return $this->nameKey; }
    public function getGithubUrl(): ?string { return null !== $this->login ? 'https://github.com/'.$this->login : null; }
    public function getLabel(): string { return null !== $this->login && self::key($this->login) !== $this->nameKey ? $this->name.' (@'.$this->login.')' : $this->name; }
}
