<?php

namespace App\Tests\Controller;

use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\Module;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Tests\DatabaseTestCase;

/** Modules searched by several features (RM3994), each one widened to its class of equivalent formulations. */
final class ModuleFeatureSearchTest extends DatabaseTestCase
{
    public function testSearchByClassesOfFeatures(): void
    {
        $client = static::createClient();
        $this->resetSchema();
        $em = static::getContainer()->get('doctrine')->getManager();

        $sign = (new Feature('g.signature', 'Signature électronique'))->setOrigin(Feature::ORIGIN_GROUPED);
        $sms = (new Feature('g.sms', 'Envoi de SMS'))->setOrigin(Feature::ORIGIN_GROUPED);
        $em->persist($sign);
        $em->persist($sms);
        // alpha: signature (in its own words) + SMS; beta: signature only; gamma: SMS announced only
        $plan = ['alpha' => [['signer', $sign, CoverageDegree::Complete], ['sms', $sms, CoverageDegree::Partial]], 'beta' => [['esign', $sign, CoverageDegree::Complete]], 'gamma' => [['texto', $sms, CoverageDegree::Announced]]];
        foreach ($plan as $key => $features) {
            $m = new Module($key, '', ucfirst($key).'Module');
            $em->persist($m);
            foreach ($features as [$what, $class, $degree]) {
                $member = (new Feature('x.'.$key.'.'.$what, $what))->setOrigin(Feature::ORIGIN_EXTRACTED)->setSourceModule($m)->setCanonical($class);
                $em->persist($member);
                $em->persist(new Coverage($m, $member, $degree, CoverageOrigin::Llm));
            }
        }
        $em->flush();

        $names = static fn ($crawler) => $crawler->filter('table[data-columns="modules"] tbody a[href^="/modules/"]')->each(static fn ($a) => $a->text());

        // one formulation stands for its class: beta's own wording finds alpha too
        $crawler = $client->request('GET', '/modules?feat[]=x.beta.esign');
        self::assertResponseIsSuccessful();
        self::assertSame(['AlphaModule', 'BetaModule'], array_values(array_unique($names($crawler))));
        self::assertSelectorTextContains('.feature-chip', 'Signature électronique');
        self::assertSelectorTextContains('.feature-chip', '+ 2 formulations équivalentes');

        // all of them (an announced feature is not implemented) / at least one
        $crawler = $client->request('GET', '/modules?feat[]=g.signature&feat[]=g.sms');
        self::assertSame(['AlphaModule'], array_values(array_unique($names($crawler))));
        $crawler = $client->request('GET', '/modules?feat[]=g.signature&feat[]=g.sms&match=any');
        self::assertSame(['AlphaModule', 'BetaModule'], array_values(array_unique($names($crawler))));

        // suggestions: by a member's wording, without accents
        $client->request('GET', '/features/suggest?q=electronique');
        self::assertSame('g.signature', json_decode((string) $client->getResponse()->getContent(), true)[0]['ref']);
        $client->request('GET', '/features/suggest?q=texto');
        $found = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame(['g.sms', 2, 1], [$found[0]['ref'], $found[0]['members'], $found[0]['modules']]);

        // typed without picking (no JavaScript): the best class is added
        $client->request('GET', '/modules?feat[]=g.signature&feat_q=sms');
        self::assertResponseRedirects();
        self::assertStringContainsString('feat%5B1%5D=g.sms', (string) $client->getResponse()->headers->get('Location'));
    }
}
