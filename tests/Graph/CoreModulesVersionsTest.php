<?php

namespace App\Tests\Graph;

use App\Command\CoreModulesIndexCommand;
use App\Dolibarr\DescriptorParser;
use PHPUnit\Framework\TestCase;

/** The modules of the core version by version (RM4204): « required by » becomes « depends on » from the other side. */
final class CoreModulesVersionsTest extends TestCase
{
    private static function descriptor(string $class, string $body): string
    {
        return '<?php class '.$class.' extends DolibarrModules { public function __construct($db) { $this->numero = 1; $this->family = "crm"; $this->name = "'.substr($class, 3).'"; '.$body.' } }';
    }

    public function testDependenciesOfOneVersion(): void
    {
        $modules = CoreModulesIndexCommand::versionModules(new DescriptorParser(), [
            'a' => self::descriptor('modPropale', '$this->depends = array("modSociete"); $this->requiredby = array("modMargin");'),
            'b' => self::descriptor('modSociete', ''),
            'c' => self::descriptor('modMargin', '$this->conflictwith = array("modGone");'),
        ]);

        self::assertSame(['margin', 'propale', 'societe'], array_keys($modules));
        self::assertSame(['societe'], $modules['propale']['depends']);
        self::assertSame(['propale'], $modules['margin']['depends'], 'required by Propale: Margin depends on it');
        self::assertSame([], $modules['margin']['conflicts'], 'a module absent from the version is no arrow');
        self::assertSame('crm', $modules['societe']['family']);
    }
}
