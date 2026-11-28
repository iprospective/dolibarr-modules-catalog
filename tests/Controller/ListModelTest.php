<?php

namespace App\Tests\Controller;

use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\ModuleContribution;
use App\Entity\Person;
use App\Entity\User;
use App\ListView\ArrayList;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

/** The model of the lists (RM3925): several lists on a page, each with its own sort, filters and page. */
final class ListModelTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->resetSchema();
        $em->persist($acme = new Editor('acme', 'Acme'));
        foreach (['Zeta', 'Alpha', 'Mu'] as $i => $name) {
            $em->persist($m = (new Module('acme'.strtolower($name), 'modAcme'.$name, 'Acme '.$name))->setEditor($acme)->setNumero(104000 + $i));
            $em->persist($p = new Person('Dev '.$name, 'dev'.strtolower($name)));
            $em->persist((new ModuleContribution($p, $m))->record(10 * ($i + 1), null, null));
        }
        $em->persist(new User('u@x.org', 'U'));
        $em->flush();
        $this->client->loginUser($em->getRepository(User::class)->findOneBy(['email' => 'u@x.org']));
    }

    public function testArrayList(): void
    {
        $rows = [['n' => 'Émile', 'c' => 3], ['n' => 'bob', 'c' => 10], ['n' => 'Alice', 'c' => null], ['n' => 'emma', 'c' => 7]];
        $fields = ['n' => static fn ($r) => $r['n'], 'c' => static fn ($r) => $r['c']];
        $l = ArrayList::build(Request::create('/x'), 'people', $rows, $fields, 'n');
        self::assertSame(['Alice', 'bob', 'Émile', 'emma'], array_column($l['pager']->items, 'n'), 'natural, case and accents ignored');
        $l = ArrayList::build(Request::create('/x', 'GET', ['people' => ['sort' => 'c', 'dir' => 'desc']]), 'people', $rows, $fields, 'n');
        self::assertSame(['bob', 'emma', 'Émile', 'Alice'], array_column($l['pager']->items, 'n'), 'empty values last');
        $l = ArrayList::build(Request::create('/x', 'GET', ['people' => ['f' => ['n' => 'em']], 'sort' => 'c']), 'people', $rows, $fields, 'n');
        self::assertSame(['Émile', 'emma'], array_column($l['pager']->items, 'n'), 'filtered, accents ignored; the parameters of another list are ignored');
        $l = ArrayList::build(Request::create('/x', 'GET', ['people' => ['per_page' => '10', 'page' => '9']]), 'people', array_fill(0, 25, ['n' => 'x', 'c' => 1]), $fields, 'n');
        self::assertSame([3, 3, 5], [$l['pager']->page, $l['pager']->pages, \count($l['pager']->items)], 'page clamped to the last');
    }

    public function testSeveralListsOfAPageKeepTheirOwnState(): void
    {
        // the modules sorted by name descending, the contributors filtered: both at once
        $crawler = $this->client->request('GET', '/editors/acme?modules[sort]=name&modules[dir]=desc&contributors[f][name]=alpha');
        self::assertResponseIsSuccessful();
        $modules = $crawler->filter('.list[data-list="editor-modules"] tbody tr td:first-child a')->each(static fn ($a) => $a->text());
        self::assertSame(['Acme Zeta', 'Acme Mu', 'Acme Alpha'], $modules);
        self::assertSame(['Dev Alpha'], $crawler->filter('.list[data-list="editor-contributors"] tbody tr td:first-child a')->each(static fn ($a) => $a->text()));
        // a sort link of one list keeps the state of the other
        $href = $crawler->filter('.list[data-list="editor-contributors"] thead a.sort')->first()->attr('href');
        parse_str((string) parse_url(urldecode($href), PHP_URL_QUERY), $q);
        self::assertSame('desc', $q['modules']['dir']);
        self::assertSame('name', $q['contributors']['sort']);
        self::assertSame('alpha', $q['contributors']['f']['name']);
        // the filter form of a list carries the parameters of the others
        self::assertSelectorExists('form#table-filters-contributors input[type=hidden][name="modules[dir]"][value=desc]');
        self::assertSelectorExists('input[name="contributors[f][name]"][form=table-filters-contributors][value=alpha]');
        // the editor columns are left out of its own page; optional columns are marked
        self::assertSelectorNotExists('.list[data-list="editor-modules"] th:contains("Note éd.")');
        self::assertSelectorExists('.list[data-list="editor-modules"] th[data-optional]');
        // the main list of a page keeps the plain parameters
        $this->client->request('GET', '/modules?sort=numero&dir=desc&f[name]=acme');
        self::assertSelectorTextContains('table[data-columns=modules] tbody tr:first-child', 'Acme Mu');
    }
}
