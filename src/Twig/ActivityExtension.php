<?php

namespace App\Twig;

use App\Quality\Activity;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Badges of the activity statuses (RM3941): lifecycle of a module, activity of an editor or a contributor. */
final class ActivityExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('lifecycle_badge', fn (?string $s, ?string $why = null) => $this->badge(Activity::MODULE, $s, $why), ['is_safe' => ['html']]),
            new TwigFunction('activity_badge', fn (?string $s, ?string $why = null) => $this->badge(Activity::ACTOR, $s, $why), ['is_safe' => ['html']]),
            new TwigFunction('source_compat', static fn (array $payload) => \App\Quality\Compatibility::ofSource($payload)),
            new TwigFunction('source_updated', static fn (array $payload) => \App\Quality\Compatibility::sourceUpdatedAt($payload)),
            new TwigFunction('lifecycle_choices', static fn () => array_intersect_key(array_map(static fn ($d) => $d[0], Activity::MODULE), array_flip(Activity::MODULE_DECIDABLE))),
            new TwigFunction('activity_choices', static fn () => array_intersect_key(array_map(static fn ($d) => $d[0], Activity::ACTOR), array_flip(Activity::ACTOR_DECIDABLE))),
            new TwigFunction('lifecycle_all', static fn () => array_map(static fn ($d) => ['label' => $d[0], 'tone' => $d[1], 'why' => $d[2]], Activity::MODULE)),
            new TwigFunction('activity_all', static fn () => array_map(static fn ($d) => ['label' => $d[0], 'tone' => $d[1], 'why' => $d[2]], Activity::ACTOR)),
            new TwigFunction('volume_points', static fn (int $n) => round(\App\Quality\ReputationScorer::volumePoints($n), 1)),
            new TwigFunction('volume_max', static fn () => \App\Quality\ReputationScorer::volumeMax()),
            new TwigFunction('score_class', static fn (?int $s) => null === $s ? '' : 'score-'.($s >= 75 ? 'a' : ($s >= 50 ? 'b' : ($s >= 25 ? 'c' : 'd')))),
        ];
    }

    /** @param array<string, array{0: string, 1: string, 2: string}> $defs */
    private function badge(array $defs, ?string $status, ?string $why): string
    {
        if (null === $status || !isset($defs[$status])) {
            return '';
        }
        [$label, $tone, $meaning] = $defs[$status];
        $title = $meaning.(null !== $why && '' !== $why ? ' — '.$why : '');

        return sprintf('<span class="status status-%s" title="%s">%s</span>', $tone, htmlspecialchars($title, ENT_QUOTES), htmlspecialchars($label));
    }
}
