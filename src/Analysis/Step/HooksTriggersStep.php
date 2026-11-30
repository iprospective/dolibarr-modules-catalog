<?php

namespace App\Analysis\Step;

use App\Analysis\AnalysisReport;
use App\Analysis\AnalysisStep;
use App\Analysis\ModuleSubject;
use App\Dolibarr\HookCatalog;
use App\Dolibarr\HookTriggerParser;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The hooks a module implements (methods of class/actions_*.class.php, with the contexts they test)
 * and the triggers of Dolibarr it reacts to (core/triggers/interface_*.class.php) — RM3985. The
 * untouched methods of the module builder template, the branches that only log and the trigger files
 * of the core found in a full copy of Dolibarr do not count.
 */
#[AsTaggedItem(priority: 100)]
final class HooksTriggersStep implements AnalysisStep
{
    public function __construct(private readonly HookCatalog $catalog)
    {
    }

    public function analyse(ModuleSubject $subject, AnalysisReport $report): void
    {
        foreach ($subject->phpFiles('#^class/actions_[^/]+\.class\.php$#i') as $f) {
            foreach (HookTriggerParser::hookMethods($subject->read($f['url'], $f['path'])) as $method => $h) {
                $report->hooks[$method] ??= ['contexts' => $h['contexts'], 'evidence' => $subject->link($f['url'], $f['path'], $h['line'])];
            }
        }
        foreach ($subject->phpFiles('#^core/triggers/interface_[^/]+\.class\.php$#i') as $f) {
            if ($this->catalog->isCoreTriggerFile($f['path'])) {
                continue; // a full copy of Dolibarr: the triggers of the core
            }
            foreach (HookTriggerParser::triggers($subject->read($f['url'], $f['path']), $this->catalog->isTrigger(...)) as $code) {
                if ($this->catalog->isTrigger($code)) { // the events of Dolibarr, not a module's own codes
                    $report->triggers[$code] ??= $subject->link($f['url'], $f['path']);
                }
            }
        }
        ksort($report->hooks);
        ksort($report->triggers);
    }
}
