<?php

namespace App\Tests\Security;

use App\Command\SecurityScanSecretsCommand;
use App\Security\GitSecretScanner;
use App\Security\SecretScanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Fake credentials only, built by concatenation so that no string of this file looks like a
 * real secret to a scanner.
 */
final class SecretScannerTest extends TestCase
{
    private static function stripeLive(): string { return 'sk_'.'live_'.'4eC39HqLyjWDarjtT1zdp7dcQx'; }
    private static function dbPass(): string { return 'Zq9'.'!vT4mP#2wLx'; }

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir().'/dmc-secret-test-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tmp);
    }

    public function testProviderFormatsAndDolibarrConf(): void
    {
        $s = new SecretScanner();
        $rules = static fn (array $found) => array_column($found, 'rule');

        self::assertSame(['stripe-live-key'], $rules($s->scanLine('class/pay.php', '$key = "'.self::stripeLive().'";')));
        self::assertSame(['dolibarr-db-pass'], $rules($s->scanLine('conf/conf.php', '$dolibarr_main_db_pass=\''.self::dbPass().'\';')));
        self::assertSame(['private-key'], $rules($s->scanLine('deploy/id_rsa', '-----BEGIN '.'RSA PRIVATE KEY-----')));
        self::assertSame(['aws-access-key'], $rules($s->scanLine('s3.php', "define('S3_KEY', '".'AKIA'.'Q3EGRTNWZ6JX4LKP'."');")));
        self::assertSame(['url-credentials'], $rules($s->scanLine('sync.php', '$dsn = "ftp://deploy:'.'Hq8vR2xLp@files.acme.example/in";')));
        self::assertSame(['generic-password'], $rules($s->scanLine('lib/api.php', '$apiKey = "'.'f3K9qLm2Xz7Vb1Nw'.'";')));
    }

    public function testPlaceholdersCodeAndThirdPartyFilesAreIgnored(): void
    {
        $s = new SecretScanner();
        foreach ([
            ['conf/conf.php.example', '$dolibarr_main_db_pass=\'changeme\';'],
            ['conf/conf.php', '$dolibarr_main_db_pass=\'\';'],
            ['lib/api.php', '$password = "password123";'],
            ['lib/api.php', '$token = "xxxxxxxxxxxxxxxx";'],
            ['stripe/admin/stripe.php', "print '<input placeholder=\"".'sk_'.'live_'."xxxxxxxxxxxxxxxxxxxxxxxx\">';"],
            ['lib/api.php', '$apiKey = "your_api_key_here";'],
            ['lib/api.php', "\$secret = getDolGlobalString('MYMODULE_SECRET');"],
            ['lib/api.php', '$pass = $conf->global->MYMODULE_PASS;'],
            ['lib/api.php', "'password' => \$langs->trans('Password'),"],
            ['README.md', 'Set `AWS_KEY` to '.'AKIA'.'IOSFODNN7EXAMPLE'],
            ['vendor/acme/sdk/Client.php', '$key = "'.self::stripeLive().'";'],
            ['langs/fr_FR/mymodule.lang', 'ApiKey=Clé'.'Secrète123456'],
            ['core/class/extrafields.class.php', "'password' => 'ExtrafieldPassword',"],   // a translation key
            ['htdocs/includes/restler/lang/ca.js', 'password: "Contra'.'senya1"'],         // bundled third-party library
        ] as [$path, $line]) {
            self::assertSame([], $s->scanLine($path, $line), "$path: $line");
        }
    }

    public function testMaskIsUtf8SafeAndSamplesAreDowngraded(): void
    {
        $s = new SecretScanner();
        $f = $s->scanLine('conf/conf.php', '$dolibarr_main_db_pass=\''.'Mötdé'.'pàsse9é\';')[0];
        self::assertTrue(mb_check_encoding($f['masked'], 'UTF-8'));
        self::assertNotFalse(json_encode($f));
        self::assertSame('high', $f['confidence']);
        self::assertSame('medium', $s->scanLine('conf/conf.php.example', '$dolibarr_main_db_pass=\''.self::dbPass().'\';')[0]['confidence']);
        self::assertSame('medium', $s->scanLine('conf/conf.php', '$dolibarr_main_db_pass=\'dolibarr'.'pass2020\';')[0]['confidence']);
    }

    public function testNothingIsReturnedInClearButTheInMemoryValue(): void
    {
        $f = (new SecretScanner())->scanLine('a.php', '$k="'.self::stripeLive().'";')[0];
        self::assertSame('sk_l…Qx', $f['masked']);
        self::assertSame(SecretScanner::fingerprint(self::stripeLive()), $f['fingerprint']);
        self::assertStringNotContainsString(substr(self::stripeLive(), 8, 10), $f['masked']);
    }

    public function testWholeHistoryIsReadAndFindingsDoNotLeakTheValues(): void
    {
        // a module repository: a conf.php committed then removed (still in the history),
        // a live key still present, and a harmless example
        $repo = $this->tmp.'/repo';
        mkdir($repo);
        $git = static function (array $args) use ($repo): void {
            (new Process(['git', '-c', 'user.name=Test', '-c', 'user.email=test@acme.example', ...$args], $repo))->mustRun();
        };
        $git(['init', '-q', '-b', 'main']);
        file_put_contents($repo.'/conf.php', "<?php\n\$dolibarr_main_db_host='localhost';\n\$dolibarr_main_db_pass='".self::dbPass()."';\n");
        file_put_contents($repo.'/README.md', "Configure \$dolibarr_main_db_pass='changeme'\n");
        $git(['add', '.']);
        $git(['commit', '-q', '-m', 'first']);
        unlink($repo.'/conf.php');
        mkdir($repo.'/class');
        file_put_contents($repo.'/class/pay.class.php', "<?php\n// payments\n\$key = '".self::stripeLive()."';\n");
        $git(['add', '-A']);
        $git(['commit', '-q', '-m', 'remove conf, add payments']);
        // the same key copied into a second file: one more URL for the same secret
        file_put_contents($repo.'/class/keys.php', "<?php\nreturn ['stripe' => '".self::stripeLive()."'];\n");
        $git(['add', '-A']);
        $git(['commit', '-q', '-m', 'keys']);

        $findings = (new GitSecretScanner())->scan('file://'.$repo);
        $byRule = array_column($findings, null, 'rule');
        self::assertCount(2, $findings);
        self::assertSame('conf.php', $byRule['dolibarr-db-pass']['path']);
        self::assertSame(3, $byRule['dolibarr-db-pass']['line']);
        self::assertFalse($byRule['dolibarr-db-pass']['inHead'], 'removed, but still in the history');
        self::assertNotNull($byRule['dolibarr-db-pass']['removedCommit'], 'the commit that removed it');
        self::assertNotEmpty($byRule['dolibarr-db-pass']['authorDate']);
        self::assertNull($byRule['stripe-live-key']['removedCommit'], 'still published');
        self::assertSame('class/pay.class.php', $byRule['stripe-live-key']['path']);
        self::assertTrue($byRule['stripe-live-key']['inHead']);
        self::assertArrayNotHasKey('value', $byRule['stripe-live-key']);

        // the command: report per editor, no value in clear in any file, private permissions
        $app = new Application();
        $app->addCommand(new SecurityScanSecretsCommand($this->createStub(\Doctrine\ORM\EntityManagerInterface::class)));
        $tester = new CommandTester($app->find('app:security:scan-secrets'));
        $tester->execute(['output' => $this->tmp.'/out', '--run' => 'test', '--url' => ['file://'.$repo]]);
        $tester->assertCommandIsSuccessful();
        $dir = $this->tmp.'/out/test';
        self::assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4));
        foreach (['findings.jsonl', 'scanned.jsonl', 'report.md', 'editors.csv'] as $file) {
            self::assertFileExists($dir.'/'.$file);
            $content = file_get_contents($dir.'/'.$file);
            self::assertStringNotContainsString(self::stripeLive(), $content, $file);
            self::assertStringNotContainsString(self::dbPass(), $content, $file);
        }
        self::assertStringContainsString('Mot de passe de base Dolibarr', file_get_contents($dir.'/report.md'));
        // several lines per secret, one per URL: the header (masked value, state), each place it was
        // added (URL of the line in the commit, date), and the commit that removed it
        $report = file_get_contents($dir.'/report.md');
        self::assertSame(2, preg_match_all('/^- `/m', $report));
        self::assertMatchesRegularExpression('#^- `high` Mot de passe de base Dolibarr \(conf\.php\) — `Zq9!…Lx` \(14 car\.\) — retiré de la version actuelle#mu', $report);
        self::assertMatchesRegularExpression('#^  - file://\S+/blob/[0-9a-f]{40}/conf\.php\#L3 — ajouté le \d{4}-\d\d-\d\d$#m', $report);
        self::assertMatchesRegularExpression('#^  - retiré le \d{4}-\d\d-\d\d — file://\S+/commit/[0-9a-f]{40}$#m', $report);
        self::assertMatchesRegularExpression('#^- `high` Clé secrète Stripe \(live\) — `sk_l…Qx` \(34 car\.\) — \*\*encore en ligne\*\* — exposé depuis le \d{4}-\d\d-\d\d \(\d+ jours?\)$#mu', $report);
        self::assertMatchesRegularExpression('#^  - file://\S+/blob/[0-9a-f]{40}/class/pay\.class\.php\#L3 — ajouté le#m', $report);
        self::assertMatchesRegularExpression('#^  - file://\S+/blob/[0-9a-f]{40}/class/keys\.php\#L2 — ajouté le#m', $report);

        // the report can be rebuilt from the findings, without reading the repositories again
        unlink($dir.'/report.md');
        $tester->execute(['output' => $this->tmp.'/out', '--run' => 'test', '--report-only' => true]);
        self::assertSame($report, file_get_contents($dir.'/report.md'));

        // a baseline (values shipped by Dolibarr itself) removes them from another run
        $tester->execute(['output' => $this->tmp.'/out', '--run' => 'base', '--url' => ['file://'.$repo], '--make-baseline' => $this->tmp.'/baseline.txt']);
        self::assertCount(2, file($this->tmp.'/baseline.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)); // one per secret, not per place
        self::assertStringNotContainsString(self::dbPass(), file_get_contents($this->tmp.'/baseline.txt'));
        $tester->execute(['output' => $this->tmp.'/out', '--run' => 'filtered', '--url' => ['file://'.$repo], '--baseline' => $this->tmp.'/baseline.txt']);
        self::assertFileDoesNotExist($this->tmp.'/out/filtered/findings.jsonl');
        self::assertStringContainsString('"baseline":2', file_get_contents($this->tmp.'/out/filtered/scanned.jsonl'));

        // resuming the same run reads nothing again
        $tester->execute(['output' => $this->tmp.'/out', '--run' => 'test', '--url' => ['file://'.$repo]]);
        self::assertStringContainsString('1 déjà lus, 0 à lire', $tester->getDisplay());
    }

    public function testExposureSpanFromTheFirstPublicationToTheRemovalOrToday(): void
    {
        $removed = ['inHead' => false, 'removedDate' => '2023-01-05T10:00:00+01:00', 'locations' => [['date' => '2022-03-01T09:00:00+01:00', 'path' => 'a.php', 'line' => 1, 'commit' => 'c1'], ['date' => '2021-11-20T09:00:00+01:00', 'path' => 'b.php', 'line' => 2, 'commit' => 'c2']]];
        self::assertSame('exposé du 2021-11-20 au 2023-01-05 (13 mois)', \App\Command\SecurityScanSecretsCommand::exposure($removed));
        $online = ['inHead' => true, 'removedDate' => null, 'date' => '2020-01-01T00:00:00+00:00'];
        self::assertSame('exposé depuis le 2020-01-01 (6 ans)', \App\Command\SecurityScanSecretsCommand::exposure($online, new \DateTimeImmutable('2026-12-17')));
        $lines = \App\Command\SecurityScanSecretsCommand::block($removed + ['confidence' => 'high', 'label' => 'Clé', 'masked' => 'ab***', 'length' => 32, 'web' => 'https://github.com/o/r', 'path' => 'x', 'line' => 1, 'commit' => 'c', 'date' => '2021-11-20', 'removedCommit' => 'd']);
        self::assertStringContainsString('exposé du 2021-11-20 au 2023-01-05', $lines[0]);
    }
}
