<?php

namespace App\Quality;

use App\Entity\Module;
use App\Entity\StatusDecision;
use App\Enum\SourceType;

/**
 * The lifecycle of a module (RM3941): the decision of an administrator when there is one, else
 * computed from its last sign of life, its declared compatibility, its archived repositories and
 * what its descriptions announce ("no longer maintained"…).
 *
 * "Integrated into the core" and "replaced by" are never set automatically (a description saying
 * "not available in Dolibarr core" must not end a module): they are only SUGGESTED to the
 * administrators (suggestions()).
 */
final class LifecycleResolver
{
    public function __construct(private readonly QualityScorer $scorer)
    {
    }

    /**
     * Sets the lifecycle and the last activity of a module.
     *
     * @param ?StatusDecision $decision the decision on this module, if any
     * @param ?Module         $successor the module named by the decision (replaced by…)
     */
    public function apply(Module $module, ?StatusDecision $decision = null, ?Module $successor = null, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable();
        $life = $this->scorer->lastActivity($module, $now);
        $module->setLastActivityAt($life['last']?->setTime(0, 0));
        if (null !== $decision) {
            $module->setLifecycle($decision->getValue(), $decision->getNote() ?? 'décision d\'un administrateur', true, Activity::REPLACED === $decision->getValue() ? $successor : null);

            return $decision->getValue();
        }
        [$status, $reason] = $this->compute($module, $life, $now);
        $module->setLifecycle($status, $reason);

        return $status;
    }

    /**
     * @param array{last: ?\DateTimeImmutable, archived: bool, repos: int} $life
     *
     * @return array{string, string}
     */
    public function compute(Module $module, array $life, \DateTimeImmutable $now): array
    {
        if ($life['archived']) {
            return [Activity::ABANDONED, 'dépôt archivé par son auteur'];
        }
        foreach ($this->texts($module) as $text) {
            if (Activity::announcesAbandon($text)) {
                return [Activity::ABANDONED, 'abandon annoncé dans sa description'];
            }
        }
        if (null === $life['last']) {
            return [Activity::UNKNOWN, 'aucune date connue'];
        }
        $months = Activity::months($life['last'], $now);
        $since = 'dernière activité : '.$life['last']->format('Y-m-d');
        if ($months < (int) \App\Account\AppSettings::value('module_active_months')) {
            return [Activity::ACTIVE, $since];
        }
        // past the active time, the versions of Dolibarr it supports decide (RM4006): within the last
        // 3 versions it is stable, past them asleep, past the last 6 abandoned
        $best = $this->scorer->bestSupported($module);
        $gap = null !== $best ? $this->scorer->currentMajor() - $best : null;
        if (null !== $gap) {
            $dormant = (int) \App\Account\AppSettings::value('module_dormant_versions');
            $abandoned = (int) \App\Account\AppSettings::value('module_abandoned_versions');

            return match (true) {
                $gap < $dormant => [Activity::STABLE, $since.', compatible avec Dolibarr '.$best],
                $gap < $abandoned => [Activity::DORMANT, $since.', compatible au mieux avec Dolibarr '.$best.' (au-delà des '.$dormant.' dernières versions)'],
                default => [Activity::ABANDONED, $since.', compatible au mieux avec Dolibarr '.$best.' (au-delà des '.$abandoned.' dernières versions)'],
            };
        }
        // compatibility unknown: the time without activity decides
        $abandon = (int) \App\Account\AppSettings::value('module_abandoned_months');

        return $months < $abandon
            ? [Activity::DORMANT, $since.', compatibilité non déclarée']
            : [Activity::ABANDONED, $since.' (plus de '.$abandon.' mois, compatibilité non déclarée)'];
    }

    /**
     * What an administrator may want to check: "integrated into the core" announced by a
     * description, newer modules of the same editor with the same subject.
     *
     * @return list<string>
     */
    public function hints(Module $module): array
    {
        $hints = [];
        foreach ($this->texts($module) as $text) {
            if (Activity::announcesCore($text)) {
                $hints[] = 'Sa description parle d\'une intégration au cœur de Dolibarr : « '.mb_strimwidth(trim(strip_tags($text)), 0, 160, '…').' »';
                break;
            }
        }

        return $hints;
    }

    /** @return list<string> descriptions of the module and of its own repositories */
    private function texts(Module $module): array
    {
        $texts = [(string) $module->getDescription()];
        foreach ($module->getSources() as $s) {
            if ($s->isFork()) {
                continue;
            }
            $p = $s->getPayload();
            foreach (['repo_description', 'summary'] as $k) {
                if (\is_string($p[$k] ?? null)) {
                    $texts[] = $p[$k];
                }
            }
            if (SourceType::Github === $s->getType() && \in_array('deprecated', (array) ($p['topics'] ?? []), true)) {
                $texts[] = 'deprecated';
            }
        }

        return array_values(array_filter($texts, static fn ($t) => '' !== trim($t)));
    }
}
