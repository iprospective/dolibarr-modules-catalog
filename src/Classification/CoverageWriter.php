<?php

namespace App\Classification;

use App\Entity\Coverage;
use App\Entity\Module;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the result of a classification (whoever produced it: API call,
 * sub-agent, opencode session) as coverages of origin "llm": never above a
 * human assertion or a module's own features.yml.
 */
final class CoverageWriter
{
    public const MIN_TEXT_LENGTH = 60;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** Text sent to the model: public data only (name, category, store / repository descriptions). */
    public static function moduleText(Module $module): string
    {
        $parts = ['Name: '.$module->getName()];
        if (null !== $module->getCategory()) {
            $parts[] = 'Store category: '.$module->getCategory();
        }
        // a descriptor description is often a translation key ("MyModuleDescription"): useless to the model
        $isText = static fn (mixed $v) => is_string($v) && str_contains(trim($v), ' ');
        if ($isText($module->getDescription())) {
            $parts[] = 'Summary: '.$module->getDescription();
        }
        foreach ($module->getSources() as $source) {
            $payload = $source->getPayload();
            if ($isText($payload['description'] ?? null) && $payload['description'] !== $module->getDescription()) {
                $parts[] = 'Description: '.mb_substr($payload['description'], 0, 4000);
                break;
            }
        }
        // README and changelog of its repository (RM3947): what a short description does not say
        if (null !== $module->getReadme() && '' !== $readme = self::plainText($module->getReadme())) {
            $parts[] = 'README: '.mb_substr($readme, 0, 3000);
        }
        if (null !== $module->getChangelog() && '' !== $changelog = self::plainText($module->getChangelog())) {
            $parts[] = 'Changelog (latest first, as written): '.mb_substr($changelog, 0, 1200);
        }

        return implode("\n", $parts);
    }

    /** Markdown (or text) reduced to its words: no code, HTML, images, badges, URLs nor table rules. */
    public static function plainText(string $markdown): string
    {
        $t = preg_replace('/```.*?(```|$)/s', ' ', $markdown);
        $t = preg_replace('/<!--.*?-->/s', ' ', $t);
        $t = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $t);                 // images, badges
        $t = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $t);                // links: their text
        $t = preg_replace('/<[^>]+>/', ' ', $t);
        $t = preg_replace('#https?://\S+#', ' ', $t);
        $t = preg_replace('/^\s*[|:\- ]{3,}\s*$/m', ' ', $t);                    // table rules
        $t = preg_replace('/^#+\s*|[*_`|>]+/m', ' ', $t);
        $t = preg_replace('/[ \t]+/', ' ', $t);
        $t = preg_replace('/\n\s*\n+/', "\n", $t);

        return trim($t);
    }

    public static function hasLlmCoverage(Module $module): bool
    {
        foreach ($module->getCoverages() as $coverage) {
            if (CoverageOrigin::Llm === $coverage->getOrigin()) {
                return true;
            }
        }

        return false;
    }

    /** @return int coverages written */
    public function apply(Module $module, array $features, array $featureByRef, float $minConfidence, string $evidence = 'llm'): int
    {
        $existing = [];
        foreach ($module->getCoverages() as $coverage) {
            $existing[$coverage->getFeature()->getRef()] = $coverage;
        }
        $written = 0;
        $kept = [];
        foreach ($features as $item) {
            if ($item['confidence'] < $minConfidence) {
                continue;
            }
            $kept[$item['ref']] = true;
            $coverage = $existing[$item['ref']] ?? null;
            if (null !== $coverage && CoverageOrigin::Llm !== $coverage->getOrigin()) {
                continue; // features.yml or a human already said it
            }
            if (null === $coverage) {
                $coverage = new Coverage($module, $featureByRef[$item['ref']], CoverageDegree::from($item['degree']), CoverageOrigin::Llm);
                $module->addCoverage($coverage);
                $this->em->persist($coverage);
            }
            $coverage->setDegree(CoverageDegree::from($item['degree']))->setConfidence($item['confidence'])->setEvidence($evidence);
            ++$written;
        }
        // a previous LLM guess the model no longer makes is dropped
        foreach ($existing as $ref => $coverage) {
            if (CoverageOrigin::Llm === $coverage->getOrigin() && !$coverage->isValidated() && !isset($kept[$ref])) {
                $module->getCoverages()->removeElement($coverage);
            }
        }

        return $written;
    }
}
