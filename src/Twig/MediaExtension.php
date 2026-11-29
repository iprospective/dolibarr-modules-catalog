<?php

namespace App\Twig;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** media_url(file): the URL of an image of the media store; initials(name): the letters shown without one (RM3958). */
final class MediaExtension extends AbstractExtension
{
    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('media_url', fn (?string $file) => null === $file || '' === $file ? null : $this->urls->generate('media', ['file' => $file])),
            new TwigFunction('initials', static function (?string $name): string {
                $words = array_values(array_filter(preg_split('/[\s\-_.]+/u', trim((string) $name)) ?: [], static fn ($w) => '' !== $w && preg_match('/\p{L}|\d/u', $w)));

                return mb_strtoupper(mb_substr($words[0] ?? '?', 0, 1).(isset($words[1]) ? mb_substr($words[1], 0, 1) : ''));
            }),
        ];
    }
}
