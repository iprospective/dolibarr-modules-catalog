<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One element of the quality score of a module (RM3975): a criterion, its points on the DEFAULT scale
 * of the criterion (QualityScorer::CRITERIA) and why. The score is their sum, brought to the weights
 * of the configuration: a change of weights is a new sum (ScoreRecalculator), nothing is read again.
 * Computed in each database from its own data (reviews, private figures): never in a batch.
 */
#[ORM\Entity]
#[ORM\Table(name: 'score_item')]
class ScoreItem
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Module::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Module $module;

    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $criterion;

    /** points on the default scale of the criterion (0 … its default weight) */
    #[ORM\Column]
    private float $raw = 0;

    #[ORM\Column(length: 500)]
    private string $why = '';

    /** false: the signal is missing, a neutral value stands for it */
    #[ORM\Column]
    private bool $known = true;

    #[ORM\Column]
    private \DateTimeImmutable $computedAt;
}
