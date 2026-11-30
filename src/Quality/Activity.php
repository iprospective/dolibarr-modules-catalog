<?php

namespace App\Quality;

/**
 * The activity statuses (RM3941): the lifecycle of a module, the activity of an editor or of a
 * contributor. Computed from the last sign of life, unless an administrator decided (a decision is
 * kept by key in StatusDecision and survives the reloads of the catalogue).
 *
 * The end of a module is not always a failure: a module integrated into the core of Dolibarr, or
 * replaced by a better one (of the same editor or of a competitor), ended WELL — its editor and its
 * contributors are not penalised for it (see ReputationScorer).
 */
final class Activity
{
    // module lifecycle
    public const ACTIVE = 'active';
    public const STABLE = 'stable';
    public const DORMANT = 'dormant';
    public const ABANDONED = 'abandoned';
    public const REPLACED = 'replaced';
    public const CORE = 'core';
    public const WITHDRAWN = 'withdrawn';
    public const UNKNOWN = 'unknown';

    // editor / contributor activity (ACTIVE, UNKNOWN shared)
    public const SLOWING = 'slowing';
    public const STOPPED = 'stopped';

    /** @var array<string, array{0: string, 1: string, 2: string}> status => [label, css tone, explanation] */
    public const MODULE = [
        self::ACTIVE => ['Actif', 'ok', 'signe de vie depuis moins d\'un an'],
        self::STABLE => ['Stable', 'ok', 'pas de changement récent, mais compatible avec l\'une des 3 dernières versions de Dolibarr'],
        self::DORMANT => ['En sommeil', 'warn', 'pas de changement récent, compatible au mieux avec une version au-delà des 3 dernières (ou compatibilité inconnue, depuis moins de 3 ans)'],
        self::ABANDONED => ['Abandonné', 'bad', 'pas de changement récent et compatible au mieux avec une version au-delà des 6 dernières (ou rien depuis plus de 3 ans, compatibilité inconnue), dépôt archivé ou abandon annoncé, sans successeur connu'],
        self::REPLACED => ['Remplacé', 'info', 'un autre module (du même éditeur ou d\'un concurrent) fait le travail, mieux'],
        self::CORE => ['Intégré au cœur', 'info', 'la fonctionnalité fait désormais partie de Dolibarr'],
        self::WITHDRAWN => ['Retiré', 'muted', 'retiré par son éditeur'],
        self::UNKNOWN => ['Inconnu', 'muted', 'aucune date connue'],
    ];

    /** @var array<string, array{0: string, 1: string, 2: string}> */
    public const ACTOR = [
        self::ACTIVE => ['Actif', 'ok', 'signe de vie depuis moins d\'un an'],
        self::SLOWING => ['Peu actif', 'warn', 'dernier signe de vie il y a 1 à 3 ans'],
        self::STOPPED => ['Arrêté', 'muted', 'plus rien depuis plus de 3 ans, ou arrêt connu'],
        self::UNKNOWN => ['Inconnu', 'muted', 'aucune date connue'],
    ];

    /** Lifecycles that end a module without discredit for its authors. */
    public const GOOD_ENDS = [self::REPLACED, self::CORE];

    /** Lifecycles an administrator may set (the others are computed). */
    public const MODULE_DECIDABLE = [self::ACTIVE, self::STABLE, self::ABANDONED, self::REPLACED, self::CORE, self::WITHDRAWN];
    public const ACTOR_DECIDABLE = [self::ACTIVE, self::STOPPED];

    /** Phrases of a description announcing the end of a module. */
    private const ABANDON_PATTERN = '/(\bno longer (maintained|supported|developed)|not maintained anymore|unmaintained|(this|the) (module|project|repo|repository|plugin) is (now )?(deprecated|obsolete|abandoned|archived|dead)|^\s*\[?(deprecated|obsolete)\]?\b|(n\'est|ne sera) plus (maintenu|supporté|développé)|plus maintenu|(ce|le) (module|projet|dépôt) est (désormais )?(obsolète|abandonné))/iu';
    private const CORE_PATTERN = '/\b((now )?(integrated|included|merged|available) (in|into) (the )?(dolibarr )?(core|standard)|(intégré|inclus|disponible) (dans|au) (le )?(cœur|coeur|standard)( de dolibarr)?|natively in dolibarr|nativement dans dolibarr)\b/iu';

    public static function moduleLabel(?string $status): string
    {
        return self::MODULE[$status ?? self::UNKNOWN][0] ?? (string) $status;
    }

    public static function actorLabel(?string $status): string
    {
        return self::ACTOR[$status ?? self::UNKNOWN][0] ?? (string) $status;
    }

    public static function announcesAbandon(?string $text): bool
    {
        return null !== $text && 1 === preg_match(self::ABANDON_PATTERN, $text);
    }

    public static function announcesCore(?string $text): bool
    {
        return null !== $text && 1 === preg_match(self::CORE_PATTERN, $text)
            && 1 !== preg_match('/\b(not|pas|non|missing|absent|manque)\b[^.]{0,40}(core|cœur|coeur|standard)/iu', $text);
    }

    public static function months(\DateTimeInterface $from, \DateTimeInterface $now): float
    {
        return ($now->getTimestamp() - $from->getTimestamp()) / (30.4 * 86400);
    }

    /** Activity of an editor or a contributor from its last sign of life. */
    public static function actor(?\DateTimeInterface $last, \DateTimeInterface $now): string
    {
        if (null === $last) {
            return self::UNKNOWN;
        }
        $m = self::months($last, $now);

        return $m < (int) \App\Account\AppSettings::value('actor_active_months') ? self::ACTIVE : ($m < (int) \App\Account\AppSettings::value('actor_stopped_months') ? self::SLOWING : self::STOPPED);
    }
}
