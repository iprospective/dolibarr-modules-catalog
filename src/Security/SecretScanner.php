<?php

namespace App\Security;

/**
 * Finds credentials in lines of text (one line at a time, as read from a diff).
 *
 * Purpose: list secrets that module publishers leaked in their public repositories, so that
 * they can be warned and rotate them. A found value is NEVER used or tested, and never leaves
 * this class in clear: callers get a masked excerpt and a fingerprint (to deduplicate).
 *
 * Rules: well-known provider formats (precise), Dolibarr configuration variables (a conf.php
 * committed by mistake), private keys, credentials in URLs, and generic "password = '…'"
 * assignments filtered on entropy and placeholders (noisier, marked "medium").
 */
final class SecretScanner
{
    /** rule => [regex (group 1 = the secret), label, confidence] */
    private const RULES = [
        'aws-access-key' => ['/\b((?:AKIA|ASIA)[0-9A-Z]{16})\b/', 'Clé d\'accès AWS', 'high'],
        'github-token' => ['/\b((?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{36,})\b/', 'Jeton GitHub', 'high'],
        'github-pat' => ['/\b(github_pat_[A-Za-z0-9_]{60,})\b/', 'Jeton GitHub (fine-grained)', 'high'],
        'gitlab-token' => ['/\b(glpat-[A-Za-z0-9_\-]{20,})\b/', 'Jeton GitLab', 'high'],
        'stripe-live-key' => ['/\b((?:sk|rk)_live_[0-9A-Za-z]{20,})\b/', 'Clé secrète Stripe (live)', 'high'],
        'stripe-test-key' => ['/\b((?:sk|rk)_test_[0-9A-Za-z]{20,})\b/', 'Clé secrète Stripe (test)', 'medium'],
        'google-api-key' => ['/\b(AIza[0-9A-Za-z_\-]{35})\b/', 'Clé d\'API Google', 'high'],
        'slack-token' => ['/\b(xox[abposr]-[0-9A-Za-z\-]{10,})\b/', 'Jeton Slack', 'high'],
        'slack-webhook' => ['#(https://hooks\.slack\.com/services/T[0-9A-Z]+/B[0-9A-Z]+/[0-9A-Za-z]{20,})#', 'Webhook Slack', 'high'],
        'sendgrid-key' => ['/\b(SG\.[0-9A-Za-z_\-]{22}\.[0-9A-Za-z_\-]{43})\b/', 'Clé SendGrid', 'high'],
        'mailgun-key' => ['/\b(key-[0-9a-f]{32})\b/', 'Clé Mailgun', 'medium'],
        'twilio-key' => ['/\b(SK[0-9a-f]{32})\b/', 'Clé Twilio', 'medium'],
        'openai-key' => ['/\b(sk-(?:proj-)?[A-Za-z0-9_\-]{20,}T3BlbkFJ[A-Za-z0-9_\-]{20,})\b/', 'Clé OpenAI', 'high'],
        'anthropic-key' => ['/\b(sk-ant-[A-Za-z0-9_\-]{30,})\b/', 'Clé Anthropic', 'high'],
        'private-key' => ['/(-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP |ENCRYPTED )?PRIVATE KEY(?: BLOCK)?-----)/', 'Clé privée', 'high'],
        'dolibarr-db-pass' => ['/\$dolibarr_main_db_pass\s*=\s*[\'"]([^\'"]{4,})[\'"]/', 'Mot de passe de base Dolibarr (conf.php)', 'high'],
        'dolibarr-unique-id' => ['/\$dolibarr_main_instance_unique_id\s*=\s*[\'"]([0-9a-f]{16,})[\'"]/', 'Clé unique d\'instance Dolibarr (conf.php)', 'high'],
        'url-credentials' => ['#\b[a-z][a-z0-9+.\-]{1,15}://[^/\s:@\'"]{1,64}:([^/\s:@\'"]{4,64})@[a-z0-9.\-]+#i', 'Identifiants dans une URL', 'medium'],
        'generic-password' => ['/(?:pass(?:word|wd)?|pwd|secret|api[_\-]?key|apikey|access[_\-]?token|auth[_\-]?token|client[_\-]?secret|private[_\-]?key)[\'"]?\s*(?:=>|=|:)\s*[\'"]([^\'"\s]{8,128})[\'"]/i', 'Mot de passe ou clé en clair', 'medium'],
    ];

    /** Values that are obviously not real secrets. */
    private const PLACEHOLDER = '/^(?:x+|\*+|\.+|-+|0+|1234.*|test.*|demo.*|example.*|sample.*|dummy.*|fake.*|changeme.*|change_?me.*|your.*|my.*|mot.?de.?passe.*|password.*|passwd.*|secret.*|token.*|null|none|undefined|true|false|admin|root|dolibarr|todo|tbd|placeholder.*|replace.*|insert.*|enter.*|put.*|<.*>|\{.*\}|\[.*\]|%.*%|\$.*)$/i';

    /** Paths that are not the publisher's own code, or describe secrets without holding any. */
    private const SKIPPED_PATHS = '#(^|/)(vendor|node_modules|bower_components|includes|langs?|i18n|locales?|\.git)/|\.(min\.js|map|lock|po|mo|svg|png|jpe?g|gif|ico|pdf|zip|gz|woff2?|ttf|eot)$#i';

    /**
     * @return list<array{rule: string, label: string, confidence: string, masked: string, length: int, fingerprint: string, value: string}>
     *         `value` is the clear secret: for the caller's in-memory checks only, never to be written.
     */
    public function scanLine(string $path, string $line): array
    {
        if ('' === trim($line) || strlen($line) > 4000 || preg_match(self::SKIPPED_PATHS, $path)) {
            return [];
        }
        $found = [];
        $seen = [];
        foreach (self::RULES as $rule => [$regex, $label, $confidence]) {
            if (!preg_match_all($regex, $line, $m)) {
                continue;
            }
            foreach ($m[1] as $value) {
                if (isset($seen[$value]) || !$this->plausible($rule, $value, $line)) {
                    continue;
                }
                $seen[$value] = true; // the first, most precise rule wins
                $found[] = [
                    'rule' => $rule,
                    'label' => $label,
                    'confidence' => $this->confidence($rule, $confidence, $path, $value),
                    'masked' => self::mask($value),
                    'length' => mb_strlen($value),
                    'fingerprint' => self::fingerprint($value),
                    'value' => $value,
                ];
            }
        }

        return $found;
    }

    public function skipsPath(string $path): bool
    {
        return 1 === preg_match(self::SKIPPED_PATHS, $path);
    }

    /** "sk_live_abcdef…" → "sk_l…ef" : enough to recognise it, not to use it. */
    public static function mask(string $value): string
    {
        if (str_starts_with($value, '-----BEGIN')) {
            return $value; // the header of a key is not secret; the key itself is never kept
        }
        $n = mb_strlen($value);
        if ($n <= 8) {
            return mb_substr($value, 0, 1).str_repeat('•', 3);
        }

        return mb_substr($value, 0, 4).'…'.mb_substr($value, -2);
    }

    public static function fingerprint(string $value): string
    {
        return substr(hash('sha256', $value), 0, 16);
    }

    /** Shannon entropy in bits per character. */
    public static function entropy(string $s): float
    {
        $len = strlen($s);
        if (0 === $len) {
            return 0.0;
        }
        $h = 0.0;
        foreach (count_chars($s, 1) as $count) {
            $p = $count / $len;
            $h -= $p * log($p, 2);
        }

        return $h;
    }

    /** Sample files and Dolibarr-looking default passwords are probably not live secrets. */
    private function confidence(string $rule, string $confidence, string $path, string $value): string
    {
        if ('high' !== $confidence) {
            return $confidence;
        }
        if (preg_match('/\.(example|sample|dist|default|tpl|template)$|(^|\/)(docs?|examples?|samples?|tests?)\//i', $path)) {
            return 'medium';
        }
        if ('dolibarr-db-pass' === $rule && preg_match('/^(doli|pass|test|demo|admin|root)/i', $value)) {
            return 'medium';
        }

        return $confidence;
    }

    private function plausible(string $rule, string $value, string $line): bool
    {
        if (preg_match(self::PLACEHOLDER, $value)) {
            return false;
        }
        if (preg_match('/EXAMPLE|xxxx|\.\.\.|<|>|\*\*\*/i', $value)) {
            return false; // documented examples (AWS "…EXAMPLE"), templates
        }

        return match ($rule) {
            // generic assignments: real secrets look random; code (variables, calls, translations) does not
            'generic-password' => self::entropy($value) >= 3.0
                && preg_match('/[A-Za-z]/', $value) && preg_match('/[0-9]|[^A-Za-z0-9]/', $value)
                && !preg_match('/^[A-Za-z]+(?:[_.\-][A-Za-z]+)*$/', $value)
                && !preg_match('/^[a-z_]+$|^[A-Z_]+$|[()$]|->|::|^https?:/', $value)
                && !preg_match('/\b(?:getenv|env|\$conf->global|\$langs->trans|getDolGlobal|GETPOST|placeholder|type\s*=|label|lang)\b/i', $line),
            'url-credentials' => !preg_match('/^(?:pass(word)?|pwd|secret|\*+)$/i', $value) && self::entropy($value) >= 2.5,
            'dolibarr-db-pass' => !preg_match('/^(?:\$|<|%)/', $value),
            default => true,
        };
    }
}
