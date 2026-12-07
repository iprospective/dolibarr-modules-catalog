<?php

namespace App\Tests\Controller;

use App\Entity\Module;
use App\Entity\ModuleSource;
use App\Entity\SourceCode;
use App\Entity\User;
use App\Enum\SourceType;
use App\Tests\DatabaseTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** The code of a module, browsed from our mirror (RM4065): members only, files escaped, zip of its directory. */
final class ModuleCodeTest extends DatabaseTestCase
{
    public function testBrowseReadAndDownload(): void
    {
        $fs = new Filesystem();
        $tmp = sys_get_temp_dir().'/dmc-code-'.bin2hex(random_bytes(4));
        $_SERVER['CODE_DIR'] = $_ENV['CODE_DIR'] = $tmp.'/mirror';
        try {
            // a repository with two modules; the mirror of the module « alpha » is its directory
            $work = $tmp.'/work';
            $fs->mkdir([$work.'/alpha/core/modules', $work.'/beta']);
            file_put_contents($work.'/alpha/core/modules/modAlpha.class.php', "<?php // <script>alert(1)</script>\n");
            file_put_contents($work.'/alpha/logo.png', "\x89PNG\0\0binary");
            file_put_contents($work.'/beta/secret.txt', 'other module');
            $git = static fn (array $args, string $cwd) => (new Process(['git', ...$args], $cwd, ['GIT_AUTHOR_NAME' => 'A', 'GIT_AUTHOR_EMAIL' => 'a@example.org', 'GIT_COMMITTER_NAME' => 'A', 'GIT_COMMITTER_EMAIL' => 'a@example.org']))->mustRun();
            $git(['init', '-q'], $work);
            $git(['add', '.'], $work);
            $git(['commit', '-q', '-m', 'init'], $work);
            $fs->mkdir($tmp.'/mirror/github.com/acme');
            $git(['clone', '-q', '--bare', $work, $tmp.'/mirror/github.com/acme/mods.git'], $tmp);
            $commit = trim((new Process(['git', 'rev-parse', 'HEAD'], $work))->mustRun()->getOutput());

            $client = static::createClient();
            $em = $this->resetSchema();
            $module = new Module('alpha', '', 'Alpha');
            $source = new ModuleSource($module, SourceType::Github, 'https://github.com/acme/mods#alpha/core/modules/modAlpha.class.php');
            $em->persist($module);
            $em->persist($source);
            $code = new SourceCode($source, 'https://github.com/acme/mods', 'alpha');
            $code->record($commit, new \DateTimeImmutable(), 2, 40, null, 'https://github.com/acme/mods', 'alpha');
            $em->persist($code);
            $user = new User('u@acme.example', 'U');
            $em->persist($user);
            $em->flush();

            $client->request('GET', '/modules/alpha/code');
            self::assertResponseRedirects(); // members only

            $client->loginUser($user);
            $client->request('GET', '/modules/alpha');
            self::assertSelectorExists('a[href="/modules/alpha/code"]');
            $client->request('GET', '/modules/alpha/code');
            self::assertResponseIsSuccessful();
            $html = (string) $client->getResponse()->getContent();
            self::assertStringContainsString('core/modules/modAlpha.class.php', $html);
            self::assertStringNotContainsString('secret.txt', $html); // the other module is not there

            $client->request('GET', '/modules/alpha/code/'.$code->getId().'/fichier', ['f' => 'core/modules/modAlpha.class.php']);
            self::assertResponseIsSuccessful();
            $html = (string) $client->getResponse()->getContent();
            self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
            self::assertStringNotContainsString('<script>alert(1)', $html);

            $client->request('GET', '/modules/alpha/code/'.$code->getId().'/fichier', ['f' => 'logo.png']);
            self::assertStringContainsString('fichier binaire', (string) $client->getResponse()->getContent());
            $client->request('GET', '/modules/alpha/code/'.$code->getId().'/fichier', ['f' => 'logo.png', 'brut' => 1]);
            self::assertSame('application/octet-stream', $client->getResponse()->headers->get('Content-Type'));
            $client->request('GET', '/modules/alpha/code/'.$code->getId().'/fichier', ['f' => '../beta/secret.txt']);
            self::assertResponseStatusCodeSame(404);

            $client->request('GET', '/modules/alpha/code/'.$code->getId().'/archive');
            self::assertResponseIsSuccessful();
            file_put_contents($tmp.'/got.zip', $client->getInternalResponse()->getContent()); // the file itself is gone once sent
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($tmp.'/got.zip'));
            self::assertSame("<?php // <script>alert(1)</script>\n", $zip->getFromName('alpha/core/modules/modAlpha.class.php'));
            self::assertSame("\x89PNG\0\0binary", $zip->getFromName('alpha/logo.png'));
            self::assertSame(2, $zip->numFiles);
            $zip->close();
        } finally {
            unset($_SERVER['CODE_DIR'], $_ENV['CODE_DIR']);
            $fs->remove($tmp);
        }
    }
}
