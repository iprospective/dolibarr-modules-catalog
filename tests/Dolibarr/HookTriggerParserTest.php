<?php

namespace App\Tests\Dolibarr;

use App\Dolibarr\HookCatalog;
use App\Dolibarr\HookTriggerParser;
use PHPUnit\Framework\TestCase;

/** RM3985: hooks and triggers read in the code of a module (fictitious code). */
final class HookTriggerParserTest extends TestCase
{
    public function testHooksKeepsRealMethodsOnly(): void
    {
        $php = <<<'PHP'
<?php
class ActionsAcme
{
    public function __construct($db) { $this->db = $db; }
    /** a real hook */
    public function doActions($parameters, &$object, &$action, $hookmanager)
    {
        if ($action == 'acme_do') { $object->fetch(1); }
        return 0;
    }
    public function formObjectOptions(array $parameters, &$object, &$action, $hookmanager)
    {
        $this->resprints = '<tr><td>Acme</td></tr>';
        return 0;
    }
    // untouched module builder template
    public function printOverviewDetail($parameters, &$object, &$action, $hookmanager)
    {
        if (in_array($parameters['currentcontext'], array('somecontext1', 'somecontext2'))) { }
        return 0;
    }
    public function beforePDFCreation($parameters, &$object, &$action)
    {
        $ret = 0;
        return 0;
    }
    // a helper, not a hook
    private function total($lines) { return array_sum($lines); }
    // public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager) { print 'x'; }
}
PHP;
        self::assertSame(['doActions', 'formObjectOptions'], HookTriggerParser::hooks($php));
    }

    public function testTriggers(): void
    {
        $map = new HookCatalog(__DIR__.'/../../config/catalog/hooks.yaml');
        $php = <<<'PHP'
<?php
class InterfaceAcmeTriggers extends DolibarrTriggers
{
    public function getName() { return 'Acme'; }
    public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
    {
        switch ($action) {
            case 'ORDER_VALIDATE':
            case "BILL_PAYED":
                return $this->sync($object);
            // case 'PROPAL_CREATE':
        }
        if ($action === 'COMPANY_MODIFY' || 'CONTACT_DELETE' == $action) { $this->sync($object); return 1; }
        if (in_array($action, array('SHIPPING_VALIDATE', 'SHIPPING_CLOSED'))) { return $this->sync($object); }
        $methodName = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', strtolower($action)))));
        return method_exists($this, $methodName) ? $this->$methodName($action, $object) : 0;
    }
    public function productCreate($action, $object) { return $this->sync($object); }
    public function sync($object) { return 1; }
    public function userLogin($action, $object) { return 0; }
}
PHP;
        self::assertSame(['BILL_PAYED', 'COMPANY_MODIFY', 'CONTACT_DELETE', 'ORDER_VALIDATE', 'PRODUCT_CREATE', 'SHIPPING_CLOSED', 'SHIPPING_VALIDATE'], HookTriggerParser::triggers($php, $map->isTrigger(...)));
    }

    public function testCatalog(): void
    {
        $map = new HookCatalog(__DIR__.'/../../config/catalog/hooks.yaml');
        self::assertSame(['object' => 'commande client', 'action' => 'validation', 'domain' => 'ventes/commandes'], $map->trigger('ORDER_VALIDATE'));
        self::assertSame('commande fournisseur', $map->trigger('ORDER_SUPPLIER_VALIDATE')['object'], 'the longest object first');
        self::assertNull($map->trigger('STOCK_MOVEMENT')['action']);
        self::assertNull($map->trigger('ACME_SOMETHING_DONE'));
        self::assertSame('actions ajoutées sur les fiches', $map->hook('doActions')['label']);
        self::assertNull($map->hook('someHook')['label']);
    }

    public function testHookContexts(): void
    {
        $php = <<<'PHP'
<?php
class ActionsAcme
{
    public function doActions($parameters, &$object, &$action, $hookmanager)
    {
        if (in_array($parameters['currentcontext'], array('invoicecard', 'ordercard'))) {
            $object->fetch_thirdparty();
        }
        return 0;
    }

    public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
    {
        $contexts = explode(':', $parameters['context']);
        if (in_array('productcard', $contexts)) {
            print '<tr><td>Acme</td></tr>';
        }
        return 0;
    }
}
PHP;
        $hooks = HookTriggerParser::hookMethods($php);
        self::assertSame(['invoicecard', 'ordercard'], $hooks['doActions']['contexts']);
        self::assertSame(['productcard'], $hooks['formObjectOptions']['contexts']);
        self::assertSame(4, $hooks['doActions']['line']);
    }

    public function testTemplateBranchesThatOnlyLogDoNotCount(): void
    {
        $map = new HookCatalog(__DIR__.'/../../config/catalog/hooks.yaml');
        $php = <<<'PHP'
<?php
class InterfaceOldTriggers
{
    public function runTrigger($action, $object, $user, $langs, $conf)
    {
        if ($action == 'USER_CREATE') {
            dol_syslog("Trigger '".$this->name."' for action '$action' launched by ".__FILE__.". id=".$object->id);
        } elseif ($action == 'PROPAL_MODIFY') {
            dol_syslog("Trigger for action '$action'");
        } elseif ($action == 'ORDER_VALIDATE') {
            dol_syslog("Trigger for action '$action'");
            $this->notify($object);
        } elseif (in_array($action, array('BILL_CREATE', 'BILL_MODIFY'))) {
            $object->fetch_lines();
        }
        switch ($action) {
            case 'CONTACT_CREATE':
            case 'CONTACT_MODIFY':
                $this->sync($object);
                break;
            case 'PRODUCT_DELETE':
                dol_syslog('nothing');
                break;
            default:
                dol_syslog('other');
        }
        return 0;
    }
}
PHP;
        self::assertSame(['BILL_CREATE', 'BILL_MODIFY', 'CONTACT_CREATE', 'CONTACT_MODIFY', 'ORDER_VALIDATE'], HookTriggerParser::triggers($php, $map->isTrigger(...)));
    }
}
