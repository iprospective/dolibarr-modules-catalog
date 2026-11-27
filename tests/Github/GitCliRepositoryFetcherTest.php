<?php

namespace App\Tests\Github;

use App\Github\GitCliRepositoryFetcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class GitCliRepositoryFetcherTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        $this->repo = sys_get_temp_dir().'/dmc-repo-'.bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $files = [
            'core/modules/modRootModule.class.php' => '<?php class modRootModule extends DolibarrModules {}',
            'docs/features.yml' => "features:\n  - id: root.a\n",
            'htdocs/main.inc.php' => '<?php',
            'htdocs/core/modules/modFacture.class.php' => '<?php class modFacture {}',
            'htdocs/custom/other/core/modules/modOther.class.php' => '<?php class modOther extends DolibarrModules {}',
            'vendor/lib/core/modules/modVendored.class.php' => '<?php',
            'core/modules/README.md' => 'x',
        ];
        foreach ($files as $path => $content) {
            $fs->dumpFile($this->repo.'/'.$path, $content);
        }
        foreach ([['init', '-q', '-b', 'main'], ['add', '-A'], ['-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'init']] as $args) {
            (new Process(['git', ...$args], $this->repo))->mustRun();
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->repo);
    }

    public function testListsModuleDescriptorsOnly(): void
    {
        $found = (new GitCliRepositoryFetcher())->fetchDescriptors('file://'.$this->repo);
        $byPath = array_column($found, null, 'path');

        self::assertSame(['core/modules/modRootModule.class.php', 'htdocs/custom/other/core/modules/modOther.class.php'], array_keys($byPath), 'core copy and vendor skipped');
        self::assertStringContainsString('class modRootModule', $byPath['core/modules/modRootModule.class.php']['descriptor']);
        self::assertStringContainsString('root.a', (string) $byPath['core/modules/modRootModule.class.php']['manifest']);
        self::assertNull($byPath['htdocs/custom/other/core/modules/modOther.class.php']['manifest']);
    }

    public function testUnreachableRepositoryThrows(): void
    {
        $this->expectException(\Symfony\Component\Process\Exception\ProcessFailedException::class);
        (new GitCliRepositoryFetcher())->fetchDescriptors('file:///nonexistent/repo-'.bin2hex(random_bytes(3)));
    }
}
