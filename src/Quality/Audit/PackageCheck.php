<?php

namespace App\Quality\Audit;

/**
 * What the files of a module tell beyond its PHP (RM4135): the keys of its language files, the tables
 * its SQL creates, the libraries it ships with their version. Pure reading of text.
 */
final class PackageCheck
{
    /** a JavaScript library shipped as a file named after its version: « jquery-3.4.1.min.js » */
    private const JS_LIB = '#(?:^|/)(jquery|jquery-ui|bootstrap|moment|chart|select2|datatables|tinymce|ckeditor|handlebars|lodash|underscore|vue|angular|dompurify)[.-]v?(\d+\.\d+(?:\.\d+)?)(?:[.-]min)?\.js$#i';

    /** test methods of the files the ModuleBuilder generates (test/phpunit/MyObjectTest.php, functional/MyModuleFunctionalTest.php) */
    private const BUILDER_TESTS = ['testsomething', 'testenabledevelopermode', 'testmoduleenabled', 'testconfigurationpage', 'testaboutpage', 'testaboutpagerendersmarkdownreadme', 'testboxdeclared', 'testtriggerdeclared', 'testtriggerenabled'];

    /**
     * What a file of tests holds: null when no test method, 'skeleton' when only the methods the
     * ModuleBuilder generates (testSomething, test<Object>Create/Delete, the functional ones), 'real' otherwise.
     */
    public static function testKind(string $content): ?string
    {
        if (!preg_match_all('/function\s+(test\w+)\s*\(/i', $content, $m)) {
            return null;
        }
        $builder = str_contains($content, 'testSomething') || str_contains($content, 'testEnableDeveloperMode');
        foreach ($m[1] as $name) {
            $name = strtolower($name);
            if (!$builder || (!\in_array($name, self::BUILDER_TESTS, true) && !preg_match('/^test\w+(create|delete)$/', $name))) {
                return 'real';
            }
        }

        return 'skeleton';
    }

    /** @return list<string> the keys of a .lang file (« Key=Value » lines) */
    public static function langKeys(string $content): array
    {
        $keys = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (preg_match('/^\s*([^#=\s][^=]*?)\s*=/', $line, $m)) {
                $keys[] = $m[1];
            }
        }

        return $keys;
    }

    /** @return list<array{table: string, line: int}> the tables a SQL file creates without the llx_ prefix */
    public static function tablesWithoutPrefix(string $sql): array
    {
        $out = [];
        if (preg_match_all('/create\s+table\s+(?:if\s+not\s+exists\s+)?[`"]?([a-z0-9_]+)/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$table, $pos]) {
                if (!str_starts_with(strtolower($table), 'llx_')) {
                    $out[] = ['table' => $table, 'line' => substr_count($sql, "\n", 0, $pos) + 1];
                }
            }
        }

        return $out;
    }

    /**
     * The libraries it ships, with their version: the packages fixed by a composer.lock, the JavaScript
     * libraries whose file name carries the version.
     *
     * @param list<string> $paths relative to the directory of the module
     *
     * @return list<array{ecosystem: string, name: string, version: string, file: string}>
     */
    public static function libraries(array $paths, ?string $composerLock, string $lockPath = 'composer.lock'): array
    {
        $out = [];
        if (null !== $composerLock && \is_array($lock = json_decode($composerLock, true))) {
            foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $p) {
                if (isset($p['name'], $p['version']) && \is_string($p['name']) && \is_string($p['version'])) {
                    $out[] = ['ecosystem' => 'Packagist', 'name' => $p['name'], 'version' => ltrim($p['version'], 'v'), 'file' => $lockPath];
                }
            }
        }
        foreach ($paths as $path) {
            if (preg_match(self::JS_LIB, $path, $m)) {
                $name = strtolower($m[1]);
                $out[] = ['ecosystem' => 'npm', 'name' => ['chart' => 'chart.js', 'datatables' => 'datatables.net'][$name] ?? $name, 'version' => $m[2], 'file' => $path];
            }
        }

        return $out;
    }
}
