<?php

namespace App\Controller;

use App\EventSubscriber\NoIndexSubscriber;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** /robots.txt and /sitemap.xml: only the pages NoIndexSubscriber lets the engines index. */
final class RobotsController extends AbstractController
{
    #[Route('/robots.txt', name: 'robots', methods: ['GET'])]
    public function robots(): Response
    {
        $lines = ['User-agent: *'];
        foreach ($this->pages(UrlGeneratorInterface::ABSOLUTE_PATH) as $path) {
            $lines[] = 'Allow: '.$path.'$';
        }
        $lines[] = 'Disallow: /';
        $lines[] = '';
        $lines[] = 'Sitemap: '.$this->generateUrl('sitemap', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return new Response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    #[Route('/sitemap.xml', name: 'sitemap', methods: ['GET'])]
    public function sitemap(): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($this->pages(UrlGeneratorInterface::ABSOLUTE_URL) as $url) {
            $xml .= '  <url><loc>'.htmlspecialchars($url, ENT_XML1).'</loc></url>'."\n";
        }

        return new Response($xml.'</urlset>'."\n", 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /** @return list<string> */
    private function pages(int $type): array
    {
        $out = [];
        foreach (NoIndexSubscriber::INDEXABLE as $route => $docs) {
            foreach (null === $docs ? [[]] : array_map(static fn ($d) => ['doc' => $d], $docs) as $params) {
                $out[] = $this->generateUrl($route, $params, $type);
            }
        }

        return $out;
    }
}
