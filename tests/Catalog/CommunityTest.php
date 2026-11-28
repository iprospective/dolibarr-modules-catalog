<?php

namespace App\Tests\Catalog;

use App\Community\ModuleIdParser;
use App\Community\PartnerParser;
use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\ModuleIdRange;
use App\Entity\Partner;
use App\Entity\User;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;

/** RM3942: Preferred Partners, reserved module numbers, sources of the tool. */
final class CommunityTest extends DatabaseTestCase
{
    private KernelBrowser $client;
    private const DIR = __DIR__.'/../fixtures/community/';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $em = $this->resetSchema();
        $em->persist($acme = (new Editor('acme', 'ACME Consulting'))->setAliases(['Acme']));
        $acme->propose('website', 'https://acme.example', Editor::ORIGIN_AUTO);
        $em->persist($dupont = new Editor('dupont-informatique', 'Dupont Informatique'));
        $em->persist((new Module('acmeinvoice', 'modAcmeInvoice', 'Acme Invoice'))->setEditor($acme)->setNumero(104010));
        $em->persist((new Module('dupontfoo', 'modDupontFoo', 'Dupont Foo'))->setEditor($dupont)->setNumero(104011)); // in Acme's range
        $em->persist((new Module('nowhere', 'modNowhere', 'Nowhere'))->setNumero(300000));
        $em->persist((new Module('common', 'modCommon', 'Common'))->setNumero(500010));
        $em->persist((new Module('twin', 'modTwin', 'Twin'))->setEditor($dupont)->setNumero(500010));
        $u = new User('u@x.org', 'U');
        $em->persist($u);
        $em->flush();
    }

    private function collect(): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:collect:community'));
        $tester->execute(['--partners-file' => self::DIR.'partners.html', '--ids-file' => self::DIR.'ids.wiki']);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    public function testParsers(): void
    {
        $partners = (new PartnerParser())->parse((string) file_get_contents(self::DIR.'partners.html'));
        self::assertCount(2, $partners);
        self::assertSame(['name' => 'Acme Consulting', 'country' => 'Belgium', 'website' => 'https://www.acme.example/', 'page' => 'https://www.dolibarr.org/partner.php?partnerid=1&pid=2', 'services' => ['hébergement SaaS', 'développement spécifique', 'formation']], $partners[0]);
        self::assertStringNotContainsString('hello@', json_encode($partners), 'no e-mail address is kept');
        self::assertStringNotContainsString('Paix', json_encode($partners, JSON_UNESCAPED_UNICODE), 'no street address');

        $ranges = (new ModuleIdParser())->parse((string) file_get_contents(self::DIR.'ids.wiki'));
        self::assertCount(5, $ranges);
        self::assertSame([104000, 104999, 'Acme Consulting', 'https://www.acme.example', 'Belgium', false], [$ranges[0]['start'], $ranges[0]['end'], $ranges[0]['owner'], $ranges[0]['url'], $ranges[0]['country'], $ranges[0]['free']]);
        self::assertSame(['Dupont Informatique', 'http://dupont.example', 'France'], [$ranges[1]['owner'], $ranges[1]['url'], $ranges[1]['country']]);
        self::assertTrue($ranges[2]['free']);
        self::assertSame('Someone Else', $ranges[3]['owner']);
        self::assertStringNotContainsString('@someone', json_encode($ranges), 'no e-mail address, not even in the raw line');
        self::assertSame('Studio', $ranges[4]['owner']);
    }

    public function testCollectLinksTheEditorsAndThePagesShowIt(): void
    {
        $display = $this->collect();
        self::assertMatchesRegularExpression('/Partenaires privilégiés\s+2\s+2/', $display);
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $acme = $em->getRepository(Editor::class)->findOneBy(['slug' => 'acme']);
        self::assertTrue($acme->isPreferredPartner(), 'linked by its website');
        self::assertTrue($em->getRepository(Editor::class)->findOneBy(['slug' => 'dupont-informatique'])->isPreferredPartner(), 'linked by the name in brackets');
        self::assertSame($acme, $em->getRepository(ModuleIdRange::class)->findOneBy(['start' => 104000])->getEditor());

        // collected again: replaced, not duplicated
        $this->collect();
        self::assertSame(2, $em->getRepository(Partner::class)->count([]));

        $this->client->loginUser($em->getRepository(User::class)->findOneBy(['email' => 'u@x.org']));
        $this->client->request('GET', '/modules/acmeinvoice');
        self::assertSelectorTextContains('dl.facts', 'plage réservée par Acme Consulting');
        $this->client->request('GET', '/modules/dupontfoo');
        self::assertSelectorTextContains('dl.facts', 'pas par son éditeur');
        $this->client->request('GET', '/modules/nowhere');
        self::assertSelectorTextContains('dl.facts', 'non réservé');
        $this->client->request('GET', '/modules/common');
        self::assertSelectorTextContains('dl.facts', 'plage commune');
        $this->client->request('GET', '/editors/acme');
        self::assertSelectorTextContains('h1', 'Partenaire privilégié Dolibarr');
        self::assertSelectorTextContains('dl.facts', '104000 – 104999');
        $this->client->request('GET', '/editors?f[partner]=yes');
        self::assertSelectorTextContains('table tbody', 'ACME Consulting');

        $this->client->request('GET', '/partenaires');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Dupont Informatique');
        self::assertSelectorTextContains('.breadcrumb', 'Communauté');
        $this->client->request('GET', '/numeros');
        self::assertSelectorTextContains('table', 'Acme Consulting');
        // the tool of the page being shown is highlighted, not the others
        self::assertSelectorExists('.page-tools a.active[aria-current="page"][href="/numeros"]');
        self::assertSelectorNotExists('.page-tools a.active[href="/partenaires"]');
        self::assertSelectorExists('.page-tools a.active[href="/numeros"]', 'still with a search');
        self::assertSelectorTextContains('.list[data-list="shared-numbers"] table', '500010');
        self::assertSelectorExists('.list[data-list="ranges"] th a.sort', 'the ranges can be sorted');
        $this->client->request('GET', '/numeros?f[owner]=dupont&shared[sort]=numero');
        self::assertSelectorTextContains('.list[data-list="ranges"] tbody', 'Dupont');
        self::assertSelectorTextNotContains('.list[data-list="ranges"] tbody', 'Acme Consulting');
        self::assertSelectorTextContains('.list[data-list="shared-numbers"] tbody', '500010', 'the other list is not filtered');
        $this->client->request('GET', '/partenaires?f[country]=France');
        self::assertSelectorTextContains('.list[data-list="partners"] tbody', 'Dupont');
        self::assertSelectorTextNotContains('.list[data-list="partners"] tbody', 'Acme Consulting');
        $this->client->request('GET', '/numeros?q=104500');
        self::assertSelectorExists('.page-tools a.active[href="/numeros"]', 'a link without parameters matches the page whatever its filters');
        self::assertSelectorTextNotContains('table', 'Dupont');
        $this->client->request('GET', '/forges');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Framagit');
        self::assertSelectorTextContains('table', 'GitHub');
        $this->client->request('GET', '/sources');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('main a[href*="wiki.dolibarr.org/index.php/List_of_modules_id"]');
        self::assertSelectorTextContains('main', 'Framagit');
    }

    public function testAPageThatChangedItsLayoutDoesNotEmptyTheLists(): void
    {
        $this->collect();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:collect:community'));
        $empty = sys_get_temp_dir().'/empty-'.bin2hex(random_bytes(3)).'.html';
        file_put_contents($empty, '<html></html>');
        self::assertSame(1, $tester->execute(['--partners-file' => $empty, '--ids-file' => self::DIR.'ids.wiki']));
        unlink($empty);
        self::assertSame(2, static::getContainer()->get('doctrine')->getManager()->getRepository(Partner::class)->count([]));
    }
}
