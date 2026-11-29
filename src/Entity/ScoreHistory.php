<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** The quality score of a module, week by week (RM3975): its evolution. One row per module and week. */
#[ORM\Entity]
#[ORM\Table(name: 'score_history')]
class ScoreHistory
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Module::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Module $module;

    /** Monday of the week */
    #[ORM\Id]
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $week;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $score;
}
