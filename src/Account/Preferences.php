<?php

namespace App\Account;

use App\Entity\User;

/**
 * Personal settings of an account (stored in User::$preferences): the panels of the dashboard and
 * the Gravatar picture. Unknown keys are ignored, so that a panel can be added or removed freely.
 */
final class Preferences
{
    /** Dashboard panels, in display order: key => [title, shown by default]. */
    public const PANELS = [
        'gaps' => ['Les plus demandées, sans aucun module', true],
        'widespread' => ['Les capacités les plus répandues', true],
        'quality' => ['Les meilleurs modules (score de qualité)', true],
        'forked' => ['Les modules les plus forkés', true],
        'editors' => ['Éditeurs les plus prolifiques', true],
        'recent' => ['Dernières sorties', true],
        'sources' => ['Où trouver les modules', true],
        'categories' => ['Catégories principales', true],
    ];

    /** @return list<string> the panels shown to this user, in display order */
    public static function panels(?User $user): array
    {
        $chosen = $user?->isShared() ? null : $user?->preference('panels'); // a shared account keeps the defaults

        return array_values(array_filter(array_keys(self::PANELS), static fn (string $k) => \is_array($chosen) ? \in_array($k, $chosen, true) : self::PANELS[$k][1]));
    }

    public static function gravatar(?User $user): bool
    {
        return (bool) ($user?->preference('gravatar', true) ?? true);
    }

    /** @param list<string> $panels */
    public static function save(User $user, array $panels, bool $gravatar): void
    {
        $user->setPreferences([
            ...$user->getPreferences(),
            'panels' => array_values(array_intersect(array_keys(self::PANELS), $panels)),
            'gravatar' => $gravatar,
        ]);
    }
}
