<?php

namespace App\Tests\Dolibarr;

use App\Dolibarr\DescriptorParser;
use PHPUnit\Framework\TestCase;

final class DescriptorParserTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../fixtures/workspace';

    public function testReadsLiteralDescriptorFields(): void
    {
        $data = (new DescriptorParser())->parseFile(self::FIXTURES.'/custom/acmebase/core/modules/modAcmeBase.class.php');

        self::assertNotNull($data);
        self::assertSame('modAcmeBase', $data->className);
        self::assertSame('AcmeBase', $data->name, 'dynamic name falls back to the class name without "mod"');
        self::assertSame(990001, $data->numero);
        self::assertSame('Acme', $data->family);
        self::assertSame('AcmeBaseDescription', $data->description);
        self::assertSame('Acme Example', $data->editorName);
        self::assertSame('https://acme.example', $data->editorUrl);
        self::assertSame('1.0.0', $data->version);
        self::assertSame([], $data->depends);
        self::assertSame(['modAcmeStock'], $data->requiredBy);
        self::assertSame('16.0', $data->dolibarrMin, 'negative minor means "any" → 0');
        self::assertSame('7.4', $data->phpMin);
        self::assertSame(2, $data->rightsCount, 'rights[$r][1] counted once per label');
        self::assertSame(1, $data->moduleParts['triggers']);
        self::assertSame(['thirdpartycard', 'productcard'], $data->moduleParts['hooks']['data']);
    }

    public function testDynamicValuesAreIgnoredAndConcatIsEvaluated(): void
    {
        $data = (new DescriptorParser())->parseFile(self::FIXTURES.'/custom/acmestock/core/modules/modAcmeStock.class.php');

        self::assertNotNull($data);
        self::assertNull($data->description, '$langs->trans() is not evaluable');
        self::assertSame('Acme Example', $data->editorName, 'literal concatenation is evaluated');
        self::assertSame('development', $data->version);
        self::assertSame(['modAcmeBase', 'modProduct', 'modStock', 'modExpedition'], $data->depends, 'conditional and alternative depends are flattened');
        self::assertSame(['modOldStock'], $data->conflictWith);
        self::assertSame(3, $data->rightsCount, 'literal indexes counted once each, even inside a condition');
        self::assertNull($data->dolibarrMin);
    }

    public function testWindows1252DescriptorIsConvertedToUtf8(): void
    {
        // an old descriptor saved in Windows-1252: "Gestion des clés" with é = 0xE9
        $code = "<?php class modCles extends DolibarrModules { function __construct(\$db) { \$this->description = 'Gestion des cl\xE9s'; \$this->editor_name = 'Soci\xE9t\xE9'; } }";
        self::assertFalse(mb_check_encoding($code, 'UTF-8'));
        $data = (new DescriptorParser())->parseCode($code);
        self::assertSame('Gestion des clés', $data->description);
        self::assertSame('Société', $data->editorName);
        $source = new \App\Entity\ModuleSource(new \App\Entity\Module('cles', 'modCles', 'Cles'), \App\Enum\SourceType::Github, 'https://github.example/a/b');
        $source->record(['raw' => "caf\xE9"]);   // a payload never breaks on a badly encoded string
        self::assertSame('café', $source->getPayload()['raw']);
    }

    public function testDescriptorIsNeverExecuted(): void
    {
        $code = <<<'PHP'
            <?php
            file_put_contents('/tmp/should-not-exist-'.getmypid(), 'x');
            class modEvil extends DolibarrModules {
                public function __construct($db) { exit(1); $this->version = '6.6.6'; }
            }
            PHP;
        $data = (new DescriptorParser())->parseCode($code);

        self::assertNotNull($data);
        self::assertSame('6.6.6', $data->version);
        self::assertFileDoesNotExist('/tmp/should-not-exist-'.getmypid());
    }

    public function testOutOfRangeNumeroIsIgnored(): void
    {
        $parser = new DescriptorParser();
        $code = static fn (string $n) => '<?php class modX extends DolibarrModules { function __construct($db) { $this->numero = '.$n.'; } }';
        self::assertNull($parser->parseCode($code('4851894615'))->numero, 'would overflow the database column');
        self::assertNull($parser->parseCode($code('0'))->numero);
        self::assertNull($parser->parseCode($code('-5'))->numero);
        self::assertSame(500000, $parser->parseCode($code("'500000'"))->numero);
    }

    public function testSyntaxErrorAndNonModuleReturnNull(): void
    {
        $parser = new DescriptorParser();
        self::assertNull($parser->parseFile(self::FIXTURES.'/custom/broken/core/modules/modBroken.class.php'));
        self::assertNull($parser->parseCode('<?php class NotAModule {}'));
    }
}
