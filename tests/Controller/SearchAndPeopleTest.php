<?php

namespace App\Tests\Controller;

use App\Entity\CoreProposal;
use App\Entity\Coverage;
use App\Entity\Editor;
use App\Entity\Feature;
use App\Entity\FeatureCoreLink;
use App\Entity\Module;
use App\Entity\ModuleContribution;
use App\Entity\Person;
use App\Entity\User;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Github\GitHistoryReader;
use App\Tests\DatabaseTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class SearchAndPeopleTest extends DatabaseTestCase
{
    public function testWhoWorkedOnSortFiltersAndPeople(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();

        $editor = (new Editor('acme', 'Acme'))->setGithubOwners(['acme-org']);
        $editor->propose('website', 'https://acme.example', Editor::ORIGIN_AUTO);
        $em->persist($editor);
        $class = (new Feature('g.dark_theme', 'Thème sombre'))->setOrigin(Feature::ORIGIN_GROUPED);
        $sms = (new Feature('g.sms', 'Envoi de SMS'))->setOrigin(Feature::ORIGIN_GROUPED);
        $gap = (new Feature('r.900.kanban', 'Kanban projets'))->setOrigin(Feature::ORIGIN_REQUESTED);
        foreach ([$class, $sms, $gap] as $f) {
            $em->persist($f);
        }
        $modules = [];
        foreach (['alpha' => [true, true], 'beta' => [true, false]] as $key => [$dark, $hasSms]) {
            $m = (new Module($key, '', ucfirst($key)))->setEditor($editor)->setEditorName('Acme')->setPriceEur('alpha' === $key ? 50.0 : 0.0);
            $em->persist($m);
            $modules[$key] = $m;
            foreach (array_filter(['dark' => $dark, 'sms' => $hasSms]) as $what => $_) {
                $member = (new Feature('x.'.$key.'.'.$what, $what))->setOrigin(Feature::ORIGIN_EXTRACTED)->setSourceModule($m)->setCanonical('dark' === $what ? $class : $sms);
                $em->persist($member);
                $c = new Coverage($m, $member, CoverageDegree::Complete, CoverageOrigin::Llm);
                $m->addCoverage($c);
                $em->persist($c);
            }
        }
        $issue = (new CoreProposal('Dolibarr/dolibarr', 900))->setKind(CoreProposal::KIND_ISSUE)->setTitle('Kanban for projects')->setState('open')->setAuthorLogin('jdoe')->setThumbsUp(5)->setUrl('https://github.example/900');
        $merged = (new CoreProposal('Dolibarr/dolibarr', 901))->setKind(CoreProposal::KIND_PR)->setTitle('NEW dark theme')->setState(CoreProposal::STATE_MERGED)->setAuthorLogin('jdoe')->setUrl('https://github.example/901');
        $em->persist($issue);
        $em->persist($merged);
        $em->persist(new FeatureCoreLink($gap, $issue, CoverageOrigin::Llm));
        $em->persist(new FeatureCoreLink($class, $merged, CoverageOrigin::Llm));
        $jdoe = new Person('John Doe', 'jdoe');
        $ann = new Person('Ann Dev');
        $em->persist($jdoe);
        $em->persist($ann);
        $em->persist((new ModuleContribution($ann, $modules['alpha']))->record(12, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2025-06-01')));
        $user = new User('u@acme.example', 'U');
        $em->persist($user);
        $em->flush();
        $em->getRepository(Feature::class)->refreshCounts(); // as app:quality:compute does after a collection
        $client->loginUser($user);

        // home figures
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kanban projets'); // most demanded without module

        // "who worked on": two features, any / all
        $crawler = $client->request('GET', '/who?q=sombre');
        self::assertSelectorTextContains('dialog#suggestions', '+ ajouter', 'suggestions are shown in a modal');
        $add = $crawler->filter('dialog#suggestions a.add')->first()->attr('href');
        self::assertStringNotContainsString('q=', $add, 'adding a feature clears the search (the modal goes away)');
        self::assertStringEndsWith('#resultats', $add, 'and jumps to the results');
        $client->request('GET', $add);
        self::assertSelectorNotExists('dialog#suggestions');
        self::assertSelectorExists('#resultats');
        self::assertInputValueSame('q', '');
        $client->request('GET', '/who?features[]=g.dark_theme&features[]=g.sms&mode=any');
        self::assertResponseIsSuccessful();
        $body = $client->getCrawler()->filter('body')->text();
        self::assertStringContainsString('Modules (2)', $body);
        self::assertStringContainsString('Éditeurs (1)', $body);
        self::assertStringContainsString('Ann Dev', $body, 'committer of a matching module');
        self::assertStringContainsString('John Doe', $body, 'author of a matching merged PR');
        self::assertStringContainsString('PR mergée', $body);
        self::assertSelectorExists('.list[data-list="who-modules"]');
        // each list of the results is filtered on its own, the selection is kept
        $client->request('GET', '/who?features[]=g.dark_theme&features[]=g.sms&mode=any&modules[f][module]=alpha');
        self::assertSelectorTextContains('.list[data-list="who-modules"] .count', '1 module(s)');
        self::assertStringContainsString('Ann Dev', $client->getCrawler()->filter('.list[data-list="who-people"]')->text());
        $client->request('GET', '/who?features[]=g.dark_theme&features[]=g.sms&mode=all');
        self::assertStringContainsString('Modules (1)', $client->getCrawler()->filter('body')->text(), 'only alpha has both');
        // a member picked stands for its class
        $client->request('GET', '/who?features[]=x.beta.dark');
        self::assertStringContainsString('Modules (2)', $client->getCrawler()->filter('body')->text());
        $client->request('GET', '/who?features[]=g.dark_theme&format=csv');
        self::assertResponseHeaderSame('content-type', 'text/csv; charset=utf-8');
        self::assertStringContainsString('éditeur;Acme;https://acme.example;https://github.com/acme-org', (string) $client->getResponse()->getContent());

        // not implemented features
        $client->request('GET', '/features?f[implemented]=no&f[class]=not_member');
        $body = $client->getCrawler()->filter('table')->text();
        self::assertStringContainsString('Kanban projets', $body);
        self::assertStringNotContainsString('Thème sombre', $body);

        // sorting and column filters
        $client->request('GET', '/modules?scope=all&sort=price&dir=desc');
        self::assertSame('Alpha', $client->getCrawler()->filter('table tbody tr td a')->first()->text());
        $client->request('GET', '/modules?scope=all&sort=price&dir=asc');
        self::assertSame('Beta', $client->getCrawler()->filter('table tbody tr td a')->first()->text());
        $client->request('GET', '/modules?scope=all&f[price]=paid');
        self::assertSelectorTextContains('.count', '1 module(s)');
        $client->request('GET', '/modules?scope=all&sort=nonsense');
        self::assertResponseIsSuccessful('unknown sort column falls back to the default');

        // people
        $client->request('GET', '/people?f[role]=committer');
        self::assertSelectorTextContains('.count', '1 contributeur(s)');
        $client->request('GET', '/people/'.$jdoe->getId());
        self::assertSelectorTextContains('body', 'NEW dark theme');
        self::assertSelectorExists('.list[data-list="person-contributions"]');
        self::assertSelectorExists('.list[data-list="person-core"]');
        $client->request('GET', '/people/'.$jdoe->getId().'?core[f][title]=nothing-like-this');
        self::assertSelectorTextNotContains('.list[data-list="person-core"] tbody', 'NEW dark theme');
        $client->request('GET', '/editors/acme');
        self::assertSelectorTextContains('body', 'Ann Dev'); // contributors of the editor
    }

    public function testGitHistoryReaderIdentitiesAndAddresses(): void
    {
        $dir = sys_get_temp_dir().'/hist-'.bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->mkdir($dir.'/modA');
        $git = static fn (array $args, array $env = []) => (new Process(['git', ...$args], $dir, $env))->mustRun();
        $git(['init', '-q', '-b', 'main']);
        $commit = static function (string $file, string $name, string $email, string $date) use ($fs, $dir, $git) {
            $fs->appendToFile($dir.'/'.$file, 'x');
            $git(['add', '-A']);
            $git(['-c', 'user.name='.$name, '-c', 'user.email='.$email, 'commit', '-qm', 'c'], ['GIT_AUTHOR_DATE' => $date.'T10:00:00', 'GIT_COMMITTER_DATE' => $date.'T10:00:00']);
        };
        $commit('modA/a', 'Jane', '123+janedev@users.noreply.github.com', '2024-01-02');
        $commit('modA/b', 'Jane', '123+janedev@users.noreply.github.com', '2024-03-04');
        $commit('modA/c', 'Bob', 'bob@private.example', '2024-02-01');
        $commit('other', 'Carol', 'carol@private.example', '2024-02-01');
        $commit('modA/d', 'dependabot[bot]', 'bot@example.invalid', '2024-02-01');
        try {
            $authors = (new GitHistoryReader())->authors($dir, ['modA', '']);
            $byName = array_column($authors['modA'], null, 'name');
            $names = array_keys($byName);
            sort($names);
            self::assertSame(['Bob', 'Jane'], $names, 'bots ignored, Carol did not touch modA');
            self::assertSame(['janedev', 2, '2024-01-02', '2024-03-04'], [$byName['Jane']['login'], $byName['Jane']['commits'], $byName['Jane']['first'], $byName['Jane']['last']]);
            self::assertNull($byName['Bob']['login']);
            // the addresses that signed (RM4009), month by month
            self::assertSame(['bob@private.example' => ['commits' => 1, 'first' => '2024-02-01', 'last' => '2024-02-01', 'months' => ['2024-02' => 1]]], $byName['Bob']['emails']);
            self::assertSame(['123+janedev@users.noreply.github.com'], array_keys($byName['Jane']['emails']), 'a noreply address names the account: kept too');
            self::assertCount(3, $authors['']);
        } finally {
            $fs->remove($dir);
        }
    }
}
