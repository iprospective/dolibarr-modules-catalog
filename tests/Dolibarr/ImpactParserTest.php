<?php

namespace App\Tests\Dolibarr;

use App\Dolibarr\CoreElements;
use App\Dolibarr\ImpactParser;
use PHPUnit\Framework\TestCase;

final class ImpactParserTest extends TestCase
{
    private const DESCRIPTOR = <<<'PHP'
        <?php
        class modFooBar extends DolibarrModules
        {
            public function __construct($db)
            {
                $this->rights_class = 'foobar';
                $this->module_parts = array('triggers' => 1, 'tpl' => 1, 'css' => array('/foobar/css/foobar.css'), 'barcode' => 0, 'theme' => 1);
                $this->tabs = array('thirdparty:+foobar:FooTab:foobar@foobar:1:/foobar/tab.php?id=__ID__');
                $this->tabs[] = array('data' => 'invoice:-documents');
                $this->const = array(1 => array('FOOBAR_COLOR', 'chaine', 'red', '', 0), 2 => array('MAIN_USE_ADVANCED_PERMS', 'chaine', '1', '', 0));
                $this->dictionaries = array('langs' => 'foobar@foobar', 'tabname' => array(MAIN_DB_PREFIX.'c_foobar_type'));
                $this->boxes = array(0 => array('file' => 'foobarwidget.php@foobar'));
                $this->cronjobs = array(0 => array('label' => 'Purge', 'jobtype' => 'method', 'method' => 'purge'));
                $r = 0;
                $this->rights[$r][0] = $this->numero + $r;
                $this->rights[$r][1] = 'Read things';
                $this->rights[$r][4] = 'thing';
                $this->rights[$r][5] = 'read';
                $r++;
                $this->rights[$r][0] = $this->numero + $r;
                $this->rights[$r][1] = 'Write things';
                $this->rights[$r][4] = 'thing';
                $this->rights[$r][5] = 'write';
                $r = 0;
                $this->menu[$r++] = array('fk_menu' => '', 'type' => 'top', 'titre' => 'Foo', 'mainmenu' => 'foobar', 'perms' => '1');
                $this->menu[$r++] = array('fk_menu' => 'fk_mainmenu=products', 'type' => 'left', 'titre' => 'FooProducts', 'perms' => '$user->hasRight("foobar", "thing", "read")');
                // $this->menu[$r++] = array('titre' => 'Commented');
                $this->export_label[$r] = 'Things';
            }
        }
        PHP;

    public function testDescriptor(): void
    {
        $d = (new ImpactParser())->descriptor(self::DESCRIPTOR);
        self::assertNotNull($d);
        self::assertSame('foobar', $d['rights_class']);
        self::assertSame(['/foobar/css/foobar.css'], $d['module_parts']['css']);
        self::assertSame(['llx_c_foobar_type'], $d['dictionaries']['tabname']);
        self::assertCount(2, $d['tabs']);
        self::assertSame('invoice:-documents', $d['tabs'][1]['value']['data']);
        self::assertSame(['FOOBAR_COLOR', 'MAIN_USE_ADVANCED_PERMS'], array_map(static fn ($c) => $c['value'][0], $d['const']));
        self::assertCount(2, $d['rights'], 'one right per group of $this->rights[$r][…]');
        self::assertSame('write', $d['rights'][1]['value'][5]);
        self::assertCount(2, $d['menu'], 'the commented menu does not count');
        self::assertSame('fk_mainmenu=products', $d['menu'][1]['value']['fk_menu']);
        self::assertSame('Purge', $d['cronjobs'][0]['value']['label']);
        self::assertSame('Things', $d['export_label'][0]['value']);
        self::assertNull((new ImpactParser())->descriptor('<?php class Foo {}'));
    }

    public function testCode(): void
    {
        $code = <<<'PHP'
            <?php
            $extrafields->addExtraField('foo_color', $langs->trans('Color'), 'varchar', 100, 32, 'societe', 0, 0, '', '');
            class FooThing extends CommonObject { public $element = 'foothing'; public $table_element = 'foobar_thing'; }
            abstract class ModelePDFFoo extends CommonDocGenerator {}
            class FooApi extends DolibarrApi {}
            if ($user->rights->facture->lire && $user->hasRight('foobar', 'thing', 'read')) {}
            $db->query("ALTER TABLE ".MAIN_DB_PREFIX."societe ADD COLUMN foo_color varchar(32)");
            PHP;
        $found = ImpactParser::code('class/foothing.class.php', $code);
        $by = [];
        foreach ($found as $f) {
            $by[$f['kind']][] = $f['name'];
        }
        self::assertSame(['societe.foo_color'], $by['extrafield']);
        self::assertSame(['FooThing'], $by['object']);
        self::assertSame(['FooApi'], $by['api']);
        self::assertArrayNotHasKey('pdf_model', $by, 'an abstract base of its models is not a model');
        self::assertSame(['facture', 'foobar'], $by['right_used']);
        self::assertSame(['societe'], $by['alter']);

        $pdf = ImpactParser::code('core/modules/facture/doc/pdf_foo.modules.php', '<?php class pdf_foo extends ModelePDFFactures {}');
        self::assertSame(['pdf_model', 'pdf_foo', 'facture'], [$pdf[0]['kind'], $pdf[0]['name'], $pdf[0]['element']]);
        self::assertSame('tpl', ImpactParser::code('core/tpl/objectline_view.tpl.php', '<?php ')[0]['kind']);
    }

    public function testSql(): void
    {
        $sql = <<<'SQL'
            -- ALTER TABLE llx_product ADD COLUMN commented int;
            CREATE TABLE llx_foobar_thing (rowid integer);
            ALTER TABLE llx_foobar_thing ADD INDEX idx_foo (rowid);
            ALTER TABLE llx_product ADD COLUMN foo integer;
            INSERT INTO llx_c_foobar_type (code) VALUES ('A');
            SQL;
        $found = ImpactParser::sql($sql);
        self::assertSame([
            ['kind' => 'table', 'name' => 'foobar_thing'],
            ['kind' => 'alter', 'name' => 'foobar_thing', 'op' => 'index'],
            ['kind' => 'alter', 'name' => 'product', 'op' => 'column'],
            ['kind' => 'insert', 'name' => 'c_foobar_type'],
        ], array_map(static fn ($f) => array_diff_key($f, ['line' => 0]), $found));
    }

    public function testCoreElements(): void
    {
        $e = new CoreElements(\dirname(__DIR__, 2).'/config/catalog/core_elements.yaml');
        self::assertSame('thirdparty', $e->resolve('llx_societe_extrafields'));
        self::assertSame('invoice', $e->resolve('facturedet'));
        self::assertSame('supplier_order', $e->context('ordersuppliercard'));
        self::assertNull($e->context('globalcard'));
        self::assertSame('supplier_order', $e->trigger('LINEORDER_SUPPLIER_DELETE'));
        self::assertSame('invoice', $e->trigger('BILL_VALIDATE'));
        self::assertNull($e->resolve('foobar_thing'));
    }
}
