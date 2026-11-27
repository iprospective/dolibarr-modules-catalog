<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A human verdict on a pair of catalogue entries suspected to be the same module. Kept by
 * module KEY (not id): a "distinct" verdict survives re-crawls and is never proposed again; a
 * "same" verdict records a merge that was done (the absorbed key no longer exists).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['key_a', 'key_b'])]
class DuplicateDecision
{
    public const SAME = 'same';
    public const DISTINCT = 'distinct';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** the two module keys, sorted: one row per pair whatever the order */
    #[ORM\Column(length: 191)]
    private string $keyA;

    #[ORM\Column(length: 191)]
    private string $keyB;

    #[ORM\Column(length: 16)]
    private string $verdict;

    /** names at decision time (a merged key disappears from the catalogue) */
    #[ORM\Column(length: 255)]
    private string $label;

    #[ORM\Column(length: 180)]
    private string $decidedBy;

    #[ORM\Column]
    private \DateTimeImmutable $decidedAt;

    public function __construct(string $keyA, string $keyB, string $verdict, string $label, string $decidedBy)
    {
        [$this->keyA, $this->keyB] = self::pair($keyA, $keyB);
        if (!in_array($verdict, [self::SAME, self::DISTINCT], true)) {
            throw new \InvalidArgumentException('Verdict inconnu : '.$verdict);
        }
        $this->verdict = $verdict;
        $this->label = mb_substr($label, 0, 255);
        $this->decidedBy = $decidedBy;
        $this->decidedAt = new \DateTimeImmutable();
    }

    /** @return array{string, string} */
    public static function pair(string $a, string $b): array
    {
        return strcmp($a, $b) <= 0 ? [$a, $b] : [$b, $a];
    }

    public static function pairKey(string $a, string $b): string
    {
        return implode('|', self::pair($a, $b));
    }

    public function getId(): ?int { return $this->id; }
    public function getKeyA(): string { return $this->keyA; }
    public function getKeyB(): string { return $this->keyB; }
    public function getVerdict(): string { return $this->verdict; }
    public function getLabel(): string { return $this->label; }
    public function getDecidedBy(): string { return $this->decidedBy; }
    public function getDecidedAt(): \DateTimeImmutable { return $this->decidedAt; }
}
