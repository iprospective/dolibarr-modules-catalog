<?php

namespace App\Catalog;

use App\Entity\Module;
use App\Enum\SourceType;

/**
 * Spots the test and template modules — not real modules: copies of the ModuleBuilder template
 * ("myModule"), module skeletons, "Test" modules. Cautious on purpose (a false positive hides a
 * real module): a template class name alone is not enough, the description must also be the
 * ModuleBuilder default or speak of a test; or else every source of the module is a template.
 */
final class TestModuleDetector
{
    /** Class names of the ModuleBuilder template and of the usual test / tutorial modules. */
    private const TEMPLATE_CLASS = '/^mod(my_?module|my_?object|my_?first_?module|test|test_?\d+|test_?module|module_?test|demo|demo_?module|example|exemple|example_?module|skeleton|template|module_?template|hello_?world|hello|foo|bar|sample|essai)$/i';

    /** Paths and repository names of templates and skeletons. */
    private const TEMPLATE_SOURCE = '~(^|[/#])modulebuilder/template/|github\.com/[^/#]+/[^/#]*(module[-_]?(template|skeleton|boilerplate|default)|(template|skeleton|boilerplate)[-_]?module|dolibarr[-_]?(module[-_]?)?(template|skeleton|boilerplate))[^/#]*(#|$)~i';

    /** The ModuleBuilder default descriptions ("MyModuleDescription", "Description of module X"). */
    private const DEFAULT_DESCRIPTION = '/^\s*(\w+Description|Description of module \w+|Module \w+ description|)\s*$/i';

    private const TEST_WORDS = '/\b(test(s|ing)?|essais?|exemple|example|d[ée]mo(nstration)?|tuto(rial|riel)?|skeleton|squelette|template|mod[eè]le de module|boilerplate|hello world)\b/iu';

    /** @return string|null the rule that matched ("template-source", "template-name"), null = a real module */
    public function detect(Module $module): ?string
    {
        if ($module->isCore()) {
            return null;
        }
        $refs = [];
        foreach ($module->getSources() as $source) {
            if (\in_array($source->getType(), [SourceType::Github, SourceType::Forge, SourceType::Local, SourceType::Git], true)) {
                $refs[] = $source->getReference();
            } else {
                return null; // sold or listed on a store: a real product
            }
        }
        if ([] !== $refs && [] === array_filter($refs, static fn (string $r) => 1 !== preg_match(self::TEMPLATE_SOURCE, $r))) {
            return 'template-source';
        }

        return $this->byName($module);
    }

    private function byName(Module $module): ?string
    {
        if (1 !== preg_match(self::TEMPLATE_CLASS, $module->getClassName())) {
            return null;
        }
        $description = trim(strip_tags((string) $module->getDescription()));
        if (1 === preg_match(self::DEFAULT_DESCRIPTION, $description) || 1 === preg_match(self::TEST_WORDS, $description)) {
            return 'template-name';
        }

        return null;
    }
}
