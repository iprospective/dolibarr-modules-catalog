<?php

namespace App\Tests\Analysis;

use App\Analysis\AnalysisPipeline;
use App\Analysis\Sink\CodeQualitySink;
use App\Analysis\Sink\FeatureLinksSink;
use App\Analysis\Sink\HooksTriggersSink;
use App\Analysis\Step\HooksTriggersStep;
use App\Analysis\Step\PracticesStep;
use App\Docs\RawStore;
use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\Module;
use App\Entity\ModuleSource;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Enum\SourceType;
use App\Tests\DatabaseTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The analysis pipeline (RM3985, RM3986): repositories in a raw store, the modules read, hooks and
 * triggers in their tables, the good practices checked, the classes of features linked to the
 * triggers their modules use far more than the others.
 */
final class AnalysisPipelineTest extends DatabaseTestCase
{
    private const ACTIONS = <<<'PHP'
<?php
class ActionsAcme
{
    public function doActions($parameters, &$object, &$action, $hookmanager)
    {
        if (in_array($parameters['currentcontext'], array('invoicecard'))) {
            $object->fetch_thirdparty();
        }
    }
}
PHP;

    private const TRIGGERS = <<<'PHP'
<?php
class InterfaceAcmeTriggers
{
    public function runTrigger($action, $object, $user, $langs, $conf)
    {
        if ($action == 'BILL_VALIDATE') {
            $this->sendMail($object);
        }
        return 0;
    }
}
PHP;

    private const PAGE = <<<'PHP'
<?php
require '../../main.inc.php';
$id = $_GET['id'];
$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture WHERE ref = '".$ref."'";
print '<form method="POST" action="card.php">';
// var_dump($id); in a comment: not counted
print $langs->trans('Hello');
PHP;

    public function testPipeline(): void
    {
        static::bootKernel();
        $this->resetSchema();
        $em = static::getContainer()->get('doctrine')->getManager();
        $root = sys_get_temp_dir().'/dmc-analysis-'.bin2hex(random_bytes(4));
        $store = new RawStore($root, '/unused');

        $invoicing = (new Feature('g.invoicing', 'Facturation'))->setOrigin(Feature::ORIGIN_GROUPED);
        $em->persist($invoicing);
        // 4 modules invoicing and reacting to BILL_VALIDATE, 6 others that do neither
        foreach (range(1, 10) as $i) {
            $m = new Module('acme'.$i, 'modAcme'.$i, 'Acme '.$i);
            $url = 'https://github.com/acme/acme'.$i;
            $m->addSource(new ModuleSource($m, SourceType::Github, $url.'#core/modules/modAcme'.$i.'.class.php'));
            $em->persist($m);
            $files = ['core/modules/modAcme'.$i.'.class.php' => '<?php class modAcme {}', 'card.php' => self::PAGE];
            if ($i <= 4) {
                $files += ['class/actions_acme.class.php' => self::ACTIONS, 'core/triggers/interface_99_modAcme_AcmeTriggers.class.php' => self::TRIGGERS];
                $em->persist(new Coverage($m, $invoicing, CoverageDegree::Complete, CoverageOrigin::Auto));
            }
            $store->save($url, 'abc123', $files);
        }
        $em->flush();

        $c = static::getContainer();
        $pipeline = new AnalysisPipeline($store, [$c->get(HooksTriggersStep::class), $c->get(PracticesStep::class)], [$c->get(HooksTriggersSink::class), $c->get(CodeQualitySink::class), $c->get(FeatureLinksSink::class)]);
        foreach ($em->getRepository(Module::class)->findAll() as $m) {
            self::assertNotNull($pipeline->run($m));
        }
        $figures = $pipeline->finish();
        self::assertSame(4, $figures['avec des hooks']);

        $db = $em->getConnection();
        self::assertSame(['doActions', '["invoicecard"]'], array_values($db->fetchAssociative("SELECT h.method, mh.contexts::text FROM module_hook mh JOIN dolibarr_hook h ON h.id = mh.hook_id JOIN module m ON m.id = mh.module_id WHERE m.module_key = 'acme1'")));
        self::assertSame(['BILL_VALIDATE', 'facture client', 'validation'], array_values($db->fetchAssociative('SELECT code, object, action FROM dolibarr_trigger')));
        self::assertStringContainsString('/blob/abc123/class/actions_acme.class.php#L4', (string) $db->fetchOne('SELECT evidence FROM module_hook LIMIT 1'));

        // good practices: the page reads $_GET, puts a raw value in SQL, posts a form without token,
        // checks no rights; the hook returns nothing; the trigger returns an integer
        $analysis = json_decode((string) $db->fetchOne("SELECT code_analysis FROM module WHERE module_key = 'acme1'"), true);
        foreach (['superglobals', 'sql_escape', 'csrf', 'rights', 'hooks_return', 'langs'] as $rule) {
            self::assertSame(1, $analysis['checks'][$rule]['ko'], $rule);
        }
        foreach (['triggers_return', 'debug', 'dangerous'] as $rule) {
            self::assertSame(0, $analysis['checks'][$rule]['ko'], $rule);
        }
        self::assertStringContainsString('card.php#L3', $analysis['checks']['superglobals']['samples'][0]);
        self::assertSame(30, $analysis['score']); // met: triggers (2), debug (1), dangerous (3) of 20

        // the class « Facturation » goes with BILL_VALIDATE: 4 modules of 4, 2.5 times as often as all
        // the modules (10 analysed, 4 use it) — below the threshold of 3: no link; with 12 modules, a link
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM feature_trigger'));
        foreach (range(11, 12) as $i) {
            $m = new Module('acme'.$i, 'modAcme'.$i, 'Acme '.$i);
            $m->addSource(new ModuleSource($m, SourceType::Github, 'https://github.com/acme/acme'.$i.'#core/modules/modAcme'.$i.'.class.php'));
            $em->persist($m);
            $store->save('https://github.com/acme/acme'.$i, 'abc123', ['card.php' => self::PAGE]);
            $em->flush();
            $pipeline->run($m);
        }
        $pipeline->finish();
        self::assertSame(['4', '3'], array_map('strval', array_values($db->fetchAssociative('SELECT modules, lift FROM feature_trigger'))));

        (new Filesystem())->remove($root);
    }
}
