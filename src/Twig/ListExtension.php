<?php

namespace App\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * URLs and form fields of the lists (templates/_list.html.twig), in the namespace of each list so
 * that several lists of one page keep their own sort, filters and page (see TableState).
 *
 * - list_url(ns, {sort: …, dir: …, page: …}): the current page with these list parameters changed
 *   (the page goes back to 1 unless given);
 * - list_name(ns, 'f', 'editor'): the name of a form field ("f[editor]" or "modules[f][editor]");
 * - list_hidden(ns, ['f', 'page']): hidden fields keeping every other parameter of the page.
 */
final class ListExtension extends AbstractExtension
{
    public function __construct(private readonly RequestStack $requests, private readonly UrlGeneratorInterface $urls)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('list_url', $this->url(...)),
            new TwigFunction('list_name', static fn (?string $ns, string ...$path) => self::name($ns, $path)),
            new TwigFunction('list_hidden', $this->hidden(...), ['is_safe' => ['html']]),
        ];
    }

    /** @param array<string, mixed> $changes */
    public function url(?string $ns, array $changes): string
    {
        $request = $this->requests->getCurrentRequest();
        $query = $request?->query->all() ?? [];
        $list = null === $ns ? $query : (\is_array($query[$ns] ?? null) ? $query[$ns] : []);
        if (!\array_key_exists('page', $changes)) {
            unset($list['page']);
        }
        foreach ($changes as $k => $v) {
            if (null === $v) {
                unset($list[$k]);
            } else {
                $list[$k] = $v;
            }
        }
        if (null === $ns) {
            $query = $list;
        } elseif ([] === $list) {
            unset($query[$ns]);
        } else {
            $query[$ns] = $list;
        }
        $route = (string) $request?->attributes->get('_route');

        return $this->urls->generate($route, [...(array) $request?->attributes->get('_route_params', []), ...$query]);
    }

    /** @param list<string> $path */
    public static function name(?string $ns, array $path): string
    {
        $name = null === $ns ? array_shift($path) : $ns;

        return $name.implode('', array_map(static fn ($p) => '['.$p.']', $path));
    }

    /** @param list<string> $except list parameters left out (they are the fields of the form) */
    public function hidden(?string $ns, array $except): string
    {
        $query = $this->requests->getCurrentRequest()?->query->all() ?? [];
        if (null === $ns) {
            $query = array_diff_key($query, array_flip($except));
        } elseif (\is_array($query[$ns] ?? null)) {
            $query[$ns] = array_diff_key($query[$ns], array_flip($except));
        }
        $out = '';
        $walk = static function (array $values, string $prefix) use (&$walk, &$out): void {
            foreach ($values as $k => $v) {
                $name = '' === $prefix ? (string) $k : $prefix.'['.$k.']';
                if (\is_array($v)) {
                    $walk($v, $name);
                } else {
                    $out .= sprintf('<input type="hidden" name="%s" value="%s">', htmlspecialchars($name, ENT_QUOTES), htmlspecialchars((string) $v, ENT_QUOTES));
                }
            }
        };
        $walk($query, '');

        return $out;
    }
}
