<?php

namespace App\Tests\Editor;

use App\Editor\EditorNames;
use App\Entity\Editor;
use App\Entity\Module;
use App\Repository\EditorRepository;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class EditorsTest extends DatabaseTestCase
{
    public function testNamesAreNormalized(): void
    {
        self::assertSame(EditorNames::key('ATM CONSULTING SERVICES'), EditorNames::key('ATM-Consulting'));
        self::assertSame(EditorNames::key('<b>Inovea Conseil</b>'), EditorNames::key('INOVEA CONSEIL'));
        self::assertSame('Inovea Conseil', EditorNames::clean('<b>Inovea  Conseil</b>'));
        self::assertNull(EditorNames::key('Editor name'));
        self::assertNull(EditorNames::key('MyCompany'));
        self::assertNull(EditorNames::key('https://foo.example'));
        self::assertNotSame(EditorNames::key('Acme'), EditorNames::key('Acme Two'));

        self::assertSame('acme.example', EditorNames::host('https://www.Acme.example/fr/'));
        self::assertSame('acme.fr', EditorNames::host('acme.fr'));
        self::assertNull(EditorNames::host('https://www.dolistore.com/product.php?id=1'));
        self::assertNull(EditorNames::host('https://github.com/acme'));
        self::assertSame('France', EditorNames::countryFromHost('acme.fr'));
        self::assertNull(EditorNames::countryFromHost('acme.com'));
        self::assertSame('easya-solutions', EditorNames::slug('Easya Solutions'));
    }

    public function testHumanValuesWinOverLlmAndAuto(): void
    {
        $e = new Editor('x', 'X');
        self::assertTrue($e->propose('country', 'France', Editor::ORIGIN_AUTO));
        self::assertTrue($e->propose('country', 'Belgique', Editor::ORIGIN_LLM));
        self::assertTrue($e->propose('country', 'Suisse', Editor::ORIGIN_HUMAN));
        self::assertFalse($e->propose('country', 'France', Editor::ORIGIN_LLM));
        self::assertFalse($e->propose('country', 'France', Editor::ORIGIN_AUTO));
        self::assertSame(['Suisse', 'human'], [$e->getCountry(), $e->origin('country')]);
        self::assertFalse($e->propose('summary', '', Editor::ORIGIN_LLM), 'empty values never written');
        $this->expectException(\InvalidArgumentException::class);
        $e->propose('email', 'x@example.invalid', Editor::ORIGIN_LLM);
    }

    public function testBuildGroupsSpellingsAndIsRebuildable(): void
    {
        self::bootKernel();
        $em = $this->resetSchema();
        $make = static function (string $key, ?string $editor, ?string $url = null) use ($em): Module {
            $m = new Module($key, 'mod'.$key, $key);
            $m->setEditorName($editor)->setEditorUrl($url);
            $em->persist($m);

            return $m;
        };
        $make('a1', 'ATM CONSULTING SERVICES', 'https://www.atm.example');
        $make('a2', 'ATM-Consulting');
        $make('a3', 'Atm Consult Group', 'atm.example'); // other name, same website → same editor
        $make('b1', '<b>Bravo SARL</b>', 'https://bravo.fr');
        $make('c1', 'Editor name');
        $core = $make('core1', 'Dolibarr');
        $core->setCore(true);
        $em->flush();

        $app = new Application(self::$kernel);
        $tester = new CommandTester($app->find('app:editors:build'));
        $tester->execute([]);
        self::assertStringContainsString('2 éditeur(s) (2 nouveau(x)) ; 1 module(s) sans éditeur exploitable.', $tester->getDisplay());

        $editors = static::getContainer()->get(EditorRepository::class);
        $em->clear();
        $atm = static::getContainer()->get(ModuleRepository::class)->findOneByKey('a3')->getEditor();
        self::assertSame('https://atm.example', $atm->getWebsite());
        self::assertSame(['ATM CONSULTING SERVICES', 'ATM-Consulting', 'Atm Consult Group'], $atm->getAliases());
        $bravo = $editors->findOneBySlug('bravo-sarl');
        self::assertSame(['Bravo SARL', 'France', 'auto'], [$bravo->getName(), $bravo->getCountry(), $bravo->origin('country')]);

        // a human fixes the name; rebuild keeps it and the slug
        $bravo->propose('name', 'Bravo', Editor::ORIGIN_HUMAN);
        $em->flush();
        $tester->execute([]);
        self::assertStringContainsString('(0 nouveau(x))', $tester->getDisplay());
        $em->clear();
        self::assertSame('Bravo', $editors->findOneBySlug('bravo-sarl')->getName());
        self::assertCount(2, $editors->findAll());
    }

    public function testImportRefusesPersonalContactData(): void
    {
        self::bootKernel();
        $em = $this->resetSchema();
        $em->persist(new Editor('acme', 'Acme'));
        $em->flush();
        $file = tempnam(sys_get_temp_dir(), 'ed');
        file_put_contents($file, json_encode([
            ['slug' => 'acme', 'website' => 'https://www.acme.example/', 'country' => 'France', 'summary' => 'Écrire à jean@acme.example', 'specialties' => ['Stock', 'Appeler le 06 12 34 56 78'], 'languages' => ['français']],
            ['slug' => 'ghost', 'summary' => 'x'],
            ['slug' => 'acme', 'website' => 'https://127.0.0.1'],
        ]));
        $tester = new CommandTester((new Application(self::$kernel))->find('app:editors:import'));
        $tester->execute(['files' => [$file]]);
        unlink($file);
        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/Valeurs refusées.*\s+3/', $tester->getDisplay());
        self::assertMatchesRegularExpression('/Éditeurs inconnus\s+1/', $tester->getDisplay());

        $em->clear();
        $acme = static::getContainer()->get(EditorRepository::class)->findOneBySlug('acme');
        self::assertSame('https://acme.example', $acme->getWebsite());
        self::assertSame(['France', 'llm'], [$acme->getCountry(), $acme->origin('country')]);
        self::assertNull($acme->getSummary(), 'a text with an e-mail address is refused');
        self::assertSame([], $acme->getSpecialties(), 'a list with a phone number is refused whole');
        self::assertSame(['français'], $acme->getLanguages());
    }
}
