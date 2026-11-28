<?php

namespace App\Account;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The sign-up captcha: the Dolibear, the bear of the catalogue, among honey pots and fish drawn at
 * random places; the visitor counts one kind of them. The answer stays in the session (server side),
 * valid for one attempt only. Complements the honeypot field and the rate limit: no third-party
 * service, nothing sent outside.
 */
final class DolibearCaptcha
{
    private const KEY = 'dolibear_captcha';

    /** kind => [question, drawing] */
    private const KINDS = [
        'miel' => 'Combien de pots de miel le Dolibear a-t-il trouvés ?',
        'poisson' => 'Combien de poissons le Dolibear a-t-il pêchés ?',
    ];

    private const QUIPS = [
        'Le Dolibear compte sur toi (lui, il ne sait compter que jusqu\'à 404).',
        'Indice : le Dolibear ne se compte pas lui-même.',
        'Le Dolibear vérifie que tu n\'es pas un robot. Lui non plus n\'en est pas un, promis.',
        'Le Dolibear range son stock : aide-le à faire l\'inventaire.',
    ];

    /** @return array{svg: string, question: string, quip: string} a new drawing; the expected answer goes in the session */
    public function generate(SessionInterface $session): array
    {
        $kinds = array_keys(self::KINDS);
        $asked = $kinds[random_int(0, 1)];
        $count = ['miel' => random_int(1, 6), 'poisson' => random_int(1, 6)];
        $session->set(self::KEY, $count[$asked]); // the session lives on the server

        return ['svg' => $this->draw($count), 'question' => self::KINDS[$asked], 'quip' => self::QUIPS[random_int(0, \count(self::QUIPS) - 1)]];
    }

    /** One attempt per drawing: the answer is forgotten whatever the result. */
    public function verify(SessionInterface $session, string $answer): bool
    {
        $expected = $session->get(self::KEY);
        $session->remove(self::KEY);

        return \is_int($expected) && ctype_digit(trim($answer)) && (int) trim($answer) === $expected;
    }

    /** @param array{miel: int, poisson: int} $count */
    private function draw(array $count): string
    {
        // free places around the bear (the middle of the picture is his), shuffled
        $slots = [];
        foreach ([[40, 40], [110, 30], [290, 30], [360, 45], [30, 115], [370, 120], [35, 190], [105, 200], [300, 200], [365, 195], [175, 215], [235, 218]] as [$x, $y]) {
            $slots[] = [$x + random_int(-8, 8), $y + random_int(-6, 6)];
        }
        shuffle($slots);
        $items = '';
        foreach (['miel' => 'pot', 'poisson' => 'fish'] as $kind => $symbol) {
            for ($i = 0; $i < $count[$kind]; ++$i) {
                [$x, $y] = array_pop($slots);
                $items .= sprintf('<use href="#%s" transform="translate(%d %d) rotate(%d) scale(%.2f)"/>', $symbol, $x, $y, random_int(-25, 25), random_int(85, 115) / 100);
            }
        }
        $hat = 0 === random_int(0, 2) ? '<path d="M180 52 L200 8 L220 52 Z" fill="#e0457b"/><circle cx="200" cy="8" r="6" fill="#ffd23f"/>' : '';
        $wink = 0 === random_int(0, 3);
        $eyes = $wink ? '<circle cx="186" cy="90" r="6" fill="#2b1d12"/><path d="M207 90 q7 -6 14 0" stroke="#2b1d12" stroke-width="4" fill="none" stroke-linecap="round"/>'
            : '<circle cx="186" cy="90" r="6" fill="#2b1d12"/><circle cx="214" cy="90" r="6" fill="#2b1d12"/><circle cx="188" cy="88" r="2" fill="#fff"/><circle cx="216" cy="88" r="2" fill="#fff"/>';

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 250" width="400" height="250" role="img" aria-label="Le Dolibear et ses trouvailles">'
            .'<defs>'
            .'<g id="pot"><rect x="-13" y="-10" width="26" height="24" rx="7" fill="#f2b632" stroke="#a8740f" stroke-width="2"/><rect x="-15" y="-15" width="30" height="7" rx="3" fill="#b5651d"/><rect x="-8" y="-3" width="16" height="9" rx="2" fill="#fff8e1"/><path d="M-6 0 h12 M-6 3 h8" stroke="#a8740f" stroke-width="1.5"/></g>'
            .'<g id="fish"><path d="M-16 0 q14 -14 28 0 q-14 14 -28 0 Z" fill="#5b8fc7" stroke="#2f5f8f" stroke-width="2"/><path d="M12 0 l10 -9 v18 Z" fill="#5b8fc7" stroke="#2f5f8f" stroke-width="2"/><circle cx="-8" cy="-2" r="2" fill="#13314f"/></g>'
            .'</defs>'
            .'<rect width="400" height="250" rx="14" fill="#f4f7fb"/>'
            .'<path d="M0 235 q100 -18 200 0 t200 0 v15 H0 Z" fill="#dce7d2"/>'
            // the Dolibear: body, Dolibarr-blue scarf with its "D", head, ears, muzzle
            .'<ellipse cx="200" cy="185" rx="58" ry="50" fill="#8a5a3b"/><ellipse cx="200" cy="195" rx="34" ry="30" fill="#c79a74"/>'
            .'<path d="M160 140 q40 22 80 0 l-4 14 q-36 18 -72 0 Z" fill="#263c5c"/><circle cx="222" cy="157" r="11" fill="#fff"/><text x="222" y="162" font-family="sans-serif" font-size="14" font-weight="700" text-anchor="middle" fill="#263c5c">D</text>'
            .'<circle cx="160" cy="62" r="17" fill="#8a5a3b"/><circle cx="240" cy="62" r="17" fill="#8a5a3b"/><circle cx="160" cy="62" r="8" fill="#c79a74"/><circle cx="240" cy="62" r="8" fill="#c79a74"/>'
            .'<circle cx="200" cy="98" r="48" fill="#8a5a3b"/>'.$hat
            .'<ellipse cx="200" cy="114" rx="22" ry="16" fill="#e0c3a3"/><ellipse cx="200" cy="106" rx="8" ry="5" fill="#2b1d12"/><path d="M190 118 q10 9 20 0" stroke="#2b1d12" stroke-width="3" fill="none" stroke-linecap="round"/>'
            .$eyes
            .'<circle cx="172" cy="108" r="6" fill="#e58f8f" opacity=".45"/><circle cx="228" cy="108" r="6" fill="#e58f8f" opacity=".45"/>'
            .$items
            .'</svg>';
    }
}
