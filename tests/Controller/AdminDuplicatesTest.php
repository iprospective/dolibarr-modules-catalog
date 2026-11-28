<?php

namespace App\Tests\Controller;

use App\Entity\DuplicateDecision;
use App\Entity\Module;
use App\Entity\User;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class AdminDuplicatesTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetSchema();
        $em = static::getContainer()->get('doctrine')->getManager();
        $module = static function (string $key, string $class, string $name, ?string $editor) use ($em) {
            $em->persist($m = (new Module($key, $class, $name))->setEditorName($editor));

            return $m;
        };
        // same editor, close names AND close descriptions (as measured on the real data): a candidate
        $propagate = $module('propagatedocument', 'modPropagateDocument', 'PropagateDocument', 'Scopen');
        $propagaDoc = $module('dolistore-875', '', 'PropagaDoc', 'SCOPEN');
        $em->persist(new \App\Entity\ModuleSimilarity($propagaDoc, $propagate, 0.31, ['propagate']));
        // same title, another editor: a candidate too
        $module('supplierreturn', 'modSupplierReturn', 'supplierreturn', 'Nicolas Testori');
        $module('dolistore-2699', '', 'Supplier Return', 'OPG');
        // a sure merge (one listing per Dolibarr version, same editor)
        $module('dolistore-261', '', 'UltimateQRcode 20.0', 'ATOO.NET');
        $module('dolistore-2401', '', 'UltimateQrcode 21.0.0', 'ATOO.NET');
        $em->persist((new User('admin@acme.example', 'Admin'))->setRoles(['ROLE_ADMIN']));
        $em->persist(new User('user@acme.example', 'User'));
        $em->flush();
    }

    private function login(string $email): void
    {
        $this->client->loginUser(static::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => $email]));
    }

    private function decide(string $a, string $b, string $verdict): void
    {
        $crawler = $this->client->request('GET', '/admin/doublons');
        $form = $crawler->filter('form.dup-actions')->reduce(static fn ($f) => $a === $f->filter('input[name=a]')->attr('value') && $b === $f->filter('input[name=b]')->attr('value'))->first();
        self::assertCount(1, $form, "pair $a / $b proposed");
        $this->client->request('POST', '/admin/doublons/decision', [
            '_token' => $form->filter('input[name=_token]')->attr('value'), 'a' => $a, 'b' => $b, 'verdict' => $verdict,
        ], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
        $this->client->followRedirect();
    }

    public function testReservedToAdministrators(): void
    {
        $this->login('user@acme.example');
        $this->client->request('GET', '/admin/doublons');
        self::assertResponseStatusCodeSame(403);
    }

    public function testPairsAreShownSideBySideAndTheVerdictIsApplied(): void
    {
        $this->login('admin@acme.example');
        $this->client->request('GET', '/admin/doublons');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'PropagaDoc');
        self::assertSelectorTextContains('body', 'Supplier Return');
        self::assertSelectorTextContains('body', '1 fusion(s) sûre(s)');
        self::assertSelectorExists('header a[href$="/admin/doublons"]');

        // distinct: remembered, never proposed again
        [$a, $b] = DuplicateDecision::pair('supplierreturn', 'dolistore-2699');
        $this->decide($a, $b, 'distinct');
        self::assertSelectorTextContains('.flash-success', 'modules distincts');
        self::assertSelectorTextNotContains('main', 'OPG');
        $modules = static::getContainer()->get(ModuleRepository::class);
        self::assertNotNull($modules->findOneByKey('dolistore-2699'));

        // same: merged at once, the store listing into the module known by its code
        $crawler = $this->client->request('GET', '/admin/doublons');
        $form = $crawler->filter('form.dup-actions')->reduce(static fn ($f) => str_contains($f->filter('input[name=a]')->attr('value').$f->filter('input[name=b]')->attr('value'), 'dolistore-875'))->first();
        $this->decide($form->filter('input[name=a]')->attr('value'), $form->filter('input[name=b]')->attr('value'), 'same');
        self::assertSelectorTextContains('.flash-success', 'fusionné dans « PropagateDocument »');
        static::getContainer()->get('doctrine')->getManager()->clear();
        self::assertNull($modules->findOneByKey('dolistore-875'));
        self::assertNotNull($modules->findOneByKey('propagatedocument'));
        self::assertSelectorTextContains('table', 'modules distincts');
        self::assertSelectorTextContains('table', 'même module (fusionné)');
        $this->client->request('GET', '/admin/doublons?decisions[f][verdict]=distinct');
        self::assertSelectorTextContains('.list[data-list="duplicate-decisions"] tbody', 'modules distincts');
        self::assertSelectorTextNotContains('.list[data-list="duplicate-decisions"] tbody', 'même module (fusionné)');

        // the sure merges, in one click
        $crawler = $this->client->request('GET', '/admin/doublons');
        $this->client->request('POST', '/admin/doublons/surs', ['_token' => $crawler->filter('form[action$="/surs"] input[name=_token]')->attr('value')], [], ['HTTP_ORIGIN' => 'http://localhost']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', '1 fusion(s) sûre(s) appliquée(s)');
        static::getContainer()->get('doctrine')->getManager()->clear();
        self::assertNull($modules->findOneByKey('dolistore-2401'));
    }

    public function testAForgedRequestIsRefused(): void
    {
        $this->login('admin@acme.example');
        $this->client->request('POST', '/admin/doublons/decision', ['_token' => 'forged', 'a' => 'propagatedocument', 'b' => 'dolistore-875', 'verdict' => 'same'], [], ['HTTP_ORIGIN' => 'https://evil.example']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-warning', 'Formulaire expiré');
        self::assertNotNull(static::getContainer()->get(ModuleRepository::class)->findOneByKey('dolistore-875'));
    }
}
