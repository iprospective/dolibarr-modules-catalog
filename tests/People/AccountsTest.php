<?php

namespace App\Tests\People;

use App\Entity\CoreProposal;
use App\Entity\Module;
use App\Entity\ModuleContribution;
use App\Entity\Person;
use App\Entity\User;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;

/** RM3976: a person groups its accounts — what GitHub ties, what an administrator decides. */
final class AccountsTest extends DatabaseTestCase
{
    private KernelBrowser $client;
    private const ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $em = $this->resetSchema();
        $em->persist($jdupont = new Person('jdupont', 'jdupont'));
        $em->persist($name = new Person('Jean Dupont'));       // a commit name GitHub ties to jdupont
        $em->persist($other = new Person('jd-other'));             // a commit name GitHub does not tie
        $em->persist($m1 = new Module('stock', 'modStock', 'Stock'));
        $em->persist($m2 = new Module('crm', 'modCrm', 'CRM'));
        $em->persist((new ModuleContribution($name, $m1))->record(40, new \DateTimeImmutable('-1 year'), new \DateTimeImmutable('-1 month')));
        $em->persist((new ModuleContribution($other, $m2))->record(10, new \DateTimeImmutable('-3 years'), new \DateTimeImmutable('-2 years')));
        $name->setLinked('jdupont', new \DateTimeImmutable());
        $em->persist((new CoreProposal('Dolibarr/dolibarr', 1))->setKind(CoreProposal::KIND_PR)->setTitle('Fix')->setState(CoreProposal::STATE_MERGED)->setAuthorLogin('jdupont')->setUrl('https://github.example/1'));
        $admin = (new User('admin@x.org', 'admin'))->setRoles(['ROLE_ADMIN'])->setPassword('x');
        $em->persist($admin);
        $em->flush();
    }

    private function id(string $name): int
    {
        return (int) static::getContainer()->get('doctrine.dbal.default_connection')->fetchOne('SELECT id FROM person WHERE name = ?', [$name]);
    }

    private function compute(): void
    {
        (new CommandTester((new Application(self::$kernel))->find('app:quality:compute')))->execute([]);
    }

    public function testAPersonGroupsItsAccounts(): void
    {
        $this->compute();
        $db = static::getContainer()->get('doctrine.dbal.default_connection');
        self::assertSame($this->id('jdupont'), (int) $db->fetchOne('SELECT owner_id FROM person WHERE id = ?', [$this->id('Jean Dupont')]), 'GitHub ties the commit name');
        self::assertNull($db->fetchOne('SELECT owner_id FROM person WHERE id = ?', [$this->id('jd-other')]), 'never a likeness of names');
        self::assertSame(1, (int) $db->fetchOne('SELECT scored_modules FROM person WHERE id = ?', [$this->id('jdupont')]), 'the commits of its accounts count');
        self::assertNull($db->fetchOne('SELECT quality_score FROM person WHERE id = ?', [$this->id('Jean Dupont')]));

        $this->client->request('GET', '/people/'.$this->id('Jean Dupont'));
        self::assertResponseRedirects('/people/'.$this->id('jdupont'), 301);
        $this->client->request('GET', '/people/'.$this->id('jdupont'));
        self::assertSelectorTextContains('#comptes h2', 'Comptes (2)');
        self::assertSelectorTextContains('#comptes', 'GitHub relie ses commits à @jdupont');
        $this->client->request('GET', '/people');
        self::assertSelectorTextNotContains('main', 'Jean Dupont', 'the list shows people, not accounts');

        // an administrator ties what GitHub does not, and unties what he wants
        $this->client->loginUser(static::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => 'admin@x.org']));
        $crawler = $this->client->request('GET', '/people/'.$this->id('jd-other'));
        $token = $crawler->filter('#comptes form.admin input[name=_token]')->attr('value');
        $this->client->request('POST', '/admin/people/'.$this->id('jd-other').'/rattacher', ['_token' => $token, 'owner' => '@jdupont'], [], self::ORIGIN);
        self::assertResponseRedirects('/people/'.$this->id('jdupont').'#comptes');
        self::assertSame(2, (int) $db->fetchOne('SELECT scored_modules FROM person WHERE id = ?', [$this->id('jdupont')]));
        $this->client->request('POST', '/admin/people/'.$this->id('jdupont').'/rattacher', ['_token' => $token, 'detach' => $this->id('Jean Dupont')], [], self::ORIGIN);
        self::assertNull($db->fetchOne('SELECT owner_id FROM person WHERE id = ?', [$this->id('Jean Dupont')]), 'the decision wins over GitHub');
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM person_link'), 'every decision kept');
    }
}
