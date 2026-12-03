<?php

declare(strict_types=1);

namespace Phan\Tests\Config;

use Phan\Config;
use Phan\Phan;
use Phan\Tests\TemporaryFileTreeTrait;
use Phan\Tests\TestBase;

/**
 * Tests that a bundled stub (internal/stubs) is not loaded for an extension that `included_extension_subset` leaves out,
 * while a stub that the user configured in `autoload_internal_extension_signatures` is still loaded.
 */
final class BundledStubExtensionSubsetTest extends TestBase
{
    use TemporaryFileTreeTrait;

    public function tearDown(): void
    {
        parent::tearDown();
        $this->removeTemporaryFileTrees();
    }

    public function testIsBundledStubExcludedByExtensionSubset(): void
    {
        $bundled_stubs = Config::getDefaultInternalStubConfiguration()['autoload_internal_extension_signatures'];
        $bundled_path = $bundled_stubs['tidy'];
        $subset = ['core' => true, 'standard' => true, 'spl' => true];
        // The subset leaves out the extension of a bundled stub
        $this->assertTrue(Phan::isBundledStubExcludedByExtensionSubset('tidy', $bundled_path, $subset, $bundled_stubs));
        // Another bundled file for the same extension (e.g. chosen for a different target_php_version)
        $this->assertTrue(Phan::isBundledStubExcludedByExtensionSubset('tidy', \dirname($bundled_path) . '/tidy_other.phan_php', $subset, $bundled_stubs));
        // The subset includes the extension (case-insensitively, like the normalized subset)
        $this->assertFalse(Phan::isBundledStubExcludedByExtensionSubset('Tidy', $bundled_path, $subset + ['tidy' => true], $bundled_stubs));
        // No subset (the default)
        $this->assertFalse(Phan::isBundledStubExcludedByExtensionSubset('tidy', $bundled_path, null, $bundled_stubs));
        // A stub that the user configured for the extension
        $this->assertFalse(Phan::isBundledStubExcludedByExtensionSubset('tidy', '.phan/stubs/tidy.phan_php', $subset, $bundled_stubs));
        // A stub that the user configured for an extension without a bundled stub
        $this->assertFalse(Phan::isBundledStubExcludedByExtensionSubset('xdebug', \dirname($bundled_path) . '/xdebug.phan_php', $subset, $bundled_stubs));
    }

    /**
     * End to end, for the bundled igbinary stub (igbinary is not loaded in the PHP builds the tests run on;
     * a loaded extension never uses its bundled stub).
     */
    public function testBundledStubOfExtensionOutsideSubsetIsNotLoaded(): void
    {
        if (\extension_loaded('igbinary')) {
            $this->markTestSkipped('The PHP extension igbinary is loaded');
        }
        $stub = (string)\file_get_contents(Config::getDefaultInternalStubConfiguration()['autoload_internal_extension_signatures']['igbinary']);
        $root = $this->createTemporaryFileTree([
            'src/a.php' => "<?php\n\$x = array_map('igbinary_serialize', [1]);\n",
            '.phan/stubs/igbinary.phan_php' => $stub,
        ]);
        $undeclared = "src/a.php:2 PhanUndeclaredFunctionInCallable Call to undeclared function igbinary_serialize in callable\n";
        $cases = [
            'not in subset' => ["'included_extension_subset' => ['core']", $undeclared],
            'in subset' => ["'included_extension_subset' => ['core', 'igbinary']", ''],
            'no subset' => ["", ''],
            'user stub, not in subset' => ["'included_extension_subset' => ['core'], 'autoload_internal_extension_signatures' => ['igbinary' => '.phan/stubs/igbinary.phan_php']", ''],
        ];
        foreach ($cases as $description => [$config, $expected]) {
            \file_put_contents("$root/.phan/config.php", "<?php\nreturn ['directory_list' => ['src'], $config];\n");
            [$stdout, $stderr] = self::runPhan($root);
            $this->assertSame($expected, $stdout, "$description: $stderr");
        }
    }

    /**
     * A direct call of a function of an extension that the subset leaves out is reported
     * (Phan still has its signature), unless it is guarded by function_exists().
     */
    public function testDirectCallOfFunctionOutsideSubsetIsReported(): void
    {
        if (!\extension_loaded('curl')) {
            $this->markTestSkipped('The PHP extension curl is not loaded');
        }
        $root = $this->createTemporaryFileTree([
            'src/a.php' => "<?php\n\$c = curl_init();\nif (function_exists('curl_version')) { echo count(curl_version()); }\nexit(0);\n",
            '.phan/config.php' => '',
        ]);
        // (runPhan() replaces the backslash of the function name as well)
        $undeclared = "src/a.php:2 PhanUndeclaredFunction Call to undeclared function /curl_init()\n";
        $cases = [
            'not in subset' => ["'included_extension_subset' => ['core', 'standard', 'spl']", $undeclared],
            'in subset' => ["'included_extension_subset' => ['core', 'standard', 'spl', 'curl']", ''],
            'no subset' => ["", ''],
        ];
        foreach ($cases as $description => [$config, $expected]) {
            \file_put_contents("$root/.phan/config.php", "<?php\nreturn ['directory_list' => ['src'], $config];\n");
            [$stdout, $stderr] = self::runPhan($root);
            $this->assertSame($expected, $stdout, "$description: $stderr");
        }
    }

    /**
     * A call of a function of an extension that the subset leaves out is not reported when it is guarded by
     * extension_loaded() with any literal name, in the positions where function_exists() guards it.
     * A call of a function that Phan has no signature for is still reported.
     */
    public function testCallGuardedByExtensionLoadedIsNotReported(): void
    {
        if (!\extension_loaded('curl')) {
            $this->markTestSkipped('The PHP extension curl is not loaded');
        }
        $root = $this->createTemporaryFileTree([
            'src/a.php' => <<<'EOT'
<?php
function f1() { if (extension_loaded('curl')) { curl_init(); } }
function f2() { return extension_loaded('curl') && curl_init(); }
function f3() { return extension_loaded('curl') ? curl_init() : null; }
function f4() { if (!extension_loaded('curl')) { throw new RuntimeException('no curl'); } curl_init(); }
function f5($x) { if ($x || !extension_loaded('curl')) { return; } curl_init(); }
function f6() { if (extension_loaded('gd')) { curl_init(); } }
function r1() { curl_init(); }
function r2() { if (extension_loaded('curl')) { no_such_function_xyz(); } }
function r3(string $name) { if (extension_loaded($name)) { curl_init(); } }
function r4() { if (extension_loaded('curl')) { return function () { return curl_init(); }; } return null; }
function r5() { if (extension_loaded('curl')) { echo 1; } else { curl_init(); } }

EOT,
            '.phan/config.php' => '',
        ]);
        // (runPhan() replaces the backslash of the function name as well)
        $undeclared = "src/a.php:8 PhanUndeclaredFunction Call to undeclared function /curl_init()\n" .
            "src/a.php:9 PhanUndeclaredFunction Call to undeclared function /no_such_function_xyz()\n" .
            "src/a.php:10 PhanUndeclaredFunction Call to undeclared function /curl_init()\n" .
            "src/a.php:11 PhanUndeclaredFunction Call to undeclared function /curl_init()\n" .
            "src/a.php:12 PhanUndeclaredFunction Call to undeclared function /curl_init()\n";
        $cases = [
            'not in subset' => ["'included_extension_subset' => ['core', 'standard', 'spl']", $undeclared],
            'no subset' => ["", "src/a.php:9 PhanUndeclaredFunction Call to undeclared function /no_such_function_xyz()\n"],
        ];
        foreach ($cases as $description => [$config, $expected]) {
            \file_put_contents("$root/.phan/config.php", "<?php\nreturn ['directory_list' => ['src'], $config];\n");
            [$stdout, $stderr] = self::runPhan($root);
            $this->assertSame($expected, $stdout, "$description: $stderr");
        }
    }

    /**
     * @return array{0:string,1:string} stdout (with "\n" line endings) and stderr
     */
    private static function runPhan(string $directory): array
    {
        $command = [\PHP_BINARY, \dirname(__DIR__, 3) . '/phan', '--no-progress-bar', '--disable-cache'];
        $process = \proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
        if (!\is_resource($process)) {
            throw new \RuntimeException('Failed to start Phan');
        }
        $stdout = (string)\stream_get_contents($pipes[1]);
        $stderr = (string)\stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        \proc_close($process);
        $lines = \preg_split('/\R/', $stdout) ?: [];
        // Windows prints the path with a backslash
        return [\str_replace('\\', '/', \implode("\n", $lines)), $stderr];
    }
}
