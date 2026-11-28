<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Activity status and score of an editor or a contributor (RM3941), computed by
 * app:quality:compute (App\Quality\ReputationScorer) from their modules; an administrator may
 * decide the activity (StatusDecision).
 */
trait ActorStatusTrait
{
    /** App\Quality\Activity::ACTOR: active, slowing, stopped, unknown. Null = not computed yet. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $activity = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $activityReason = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $activityDecided = false;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastActivityAt = null;

    /** 0-100, from the quality of its modules (and the reviews of an editor); null = no module scored. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $qualityScore = null;

    /** Number of modules the score is built on (its confidence). */
    #[ORM\Column(options: ['default' => 0])]
    private int $scoredModules = 0;

    public function getActivity(): ?string { return $this->activity; }
    public function getActivityReason(): ?string { return $this->activityReason; }
    public function isActivityDecided(): bool { return $this->activityDecided; }
    public function getLastActivityAt(): ?\DateTimeImmutable { return $this->lastActivityAt; }
    public function getQualityScore(): ?int { return $this->qualityScore; }
    public function getScoredModules(): int { return $this->scoredModules; }

    public function setActivity(string $status, ?string $reason, bool $decided, ?\DateTimeImmutable $last): static
    {
        $this->activity = $status;
        $this->activityReason = null !== $reason ? mb_substr($reason, 0, 500) : null;
        $this->activityDecided = $decided;
        $this->lastActivityAt = $last;

        return $this;
    }

    public function setQuality(?int $score, int $modules): static
    {
        $this->qualityScore = $score;
        $this->scoredModules = $modules;

        return $this;
    }
}
