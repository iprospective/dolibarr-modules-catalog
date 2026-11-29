<?php

namespace App\EventSubscriber;

use App\Account\AppSettings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Minified HTML (RM3955): runs of blanks become one space (one blank is kept between tags, so that
 * inline elements keep their spacing), HTML comments go; the content of pre, textarea, script and
 * style is left untouched. Before the page cache, which keeps the minified page.
 */
final class HtmlMinifySubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', 0]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if (!$event->isMainRequest() || !AppSettings::value('html_minify') || !str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')) {
            return;
        }
        $html = $response->getContent();
        if (false === $html || '' === $html) {
            return;
        }
        $response->setContent(self::minify($html));
    }

    public static function minify(string $html): string
    {
        // set the untouchable blocks aside
        $kept = [];
        $html = preg_replace_callback('#<(pre|textarea|script|style)\b[^>]*>.*?</\1>#si', static function (array $m) use (&$kept) {
            $kept[] = $m[0];

            return "\x1A".(\count($kept) - 1)."\x1A";
        }, $html) ?? $html;
        $html = preg_replace('/<!--(?!\[if).*?-->/s', '', $html) ?? $html;   // comments (not conditional ones)
        $html = preg_replace('/\s+/u', ' ', $html) ?? $html;                  // blanks, newlines, indentation
        $html = preg_replace('/ ?(<\/?(?:html|head|body|meta|link|title|header|main|nav|section|div|table|thead|tbody|tr|th|td|ul|ol|li|dl|dt|dd|p|h[1-6]|form|fieldset|legend|label|select|option|details|summary|dialog|article|aside|footer|br|hr)\b[^>]*>) ?/i', '$1', $html) ?? $html; // no blank around block tags

        return trim(preg_replace_callback("/\x1A(\\d+)\x1A/", static fn (array $m) => $kept[(int) $m[1]], $html) ?? $html);
    }
}
