<?php

declare(strict_types=1);

namespace Phan\Tests\Library;

use Phan\Library\PHPFileFinder;
use Phan\Tests\TestBase;
use Phan\Tests\TemporaryFileTreeTrait;

/**
 * Unit tests of PHPFileFinder, which `phan --init` uses to find PHP files with extensions other than .php
 */
final class PHPFileFinderTest extends TestBase
{
    use TemporaryFileTreeTrait;

    /** @var string|false the working directory before the test */
    private $original_cwd = false;

    public function setUp(): void
    {
        parent::setUp();
        $this->original_cwd = \getcwd();
    }

    public function tearDown(): void
    {
        if (\is_string($this->original_cwd)) {
            \chdir($this->original_cwd);
        }
        $this->removeTemporaryFileTrees();
        parent::tearDown();
    }

    public function testCountPHPFilesByExtension(): void
    {
        $root = $this->createTemporaryFileTree([
            'index.php' => "<?php\n",
            'includes/bootstrap.inc' => "<?php\nfunction f() {}\n",
            'includes/common.inc' => "<?PHP\n",
            'includes/data.inc' => "plain text, not PHP\n",
            'includes/html.inc' => "<html><?php echo 1; ?></html>\n",
            'modules/node/node.module' => "<?php\n",
            'modules/node/node.install' => "#!/usr/bin/env php\n<?php\n",
            'modules/node/node.tpl.php' => "<?php\n",
            'modules/node/tests/node.test' => "<?php\n",
            'modules/node/tests/helper.inc' => "<?php\n",
            'vendor/lib/lib.inc' => "<?php\n",
            '.hidden/x.inc' => "<?php\n",
            'themes/x.theme' => "<?php ",
            'README' => "<?php\n",
        ]);
        \chdir($root);
        $this->assertSame(
            ['inc' => 2, 'install' => 1, 'module' => 1, 'theme' => 1],
            PHPFileFinder::countPHPFilesByExtension(['.'])
        );
        $this->assertFalse(PHPFileFinder::reachedLimit());
        $this->assertSame(['install' => 1, 'module' => 1], PHPFileFinder::countPHPFilesByExtension(['modules']));
        $this->assertSame([], PHPFileFinder::countPHPFilesByExtension(['missing_directory']));
        $this->assertSame(['inc' => 2], PHPFileFinder::countPHPFilesByExtension([$root . '/includes'], ['inc']));
    }

    public function testWalkStopsAtLimit(): void
    {
        $files = [];
        for ($i = 0; $i < 20; $i++) {
            $files["dir/file$i.inc"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($files);
        $counts = PHPFileFinder::countPHPFilesByExtension([$root], PHPFileFinder::OTHER_PHP_SOURCE_EXTENSIONS, 10);
        $this->assertTrue(PHPFileFinder::reachedLimit());
        $this->assertSame(['inc' => 9], $counts);
    }

    /**
     * Extensions are matched case-insensitively, but counted and returned as spelled in the file names,
     * since Phan compares analyzed_file_extensions with the extensions of files case-sensitively.
     */
    public function testCountsSpellingsOfExtensionsSeparately(): void
    {
        $root = $this->createTemporaryFileTree([
            'src/a.inc' => "<?php\n",
            'src/b.inc' => "<?php\n",
            'src/Legacy.INC' => "<?php\n",
            'src/Node.Module' => "<?php\n",
        ]);
        $this->assertSame(['inc' => 2, 'INC' => 1, 'Module' => 1], PHPFileFinder::countPHPFilesByExtension([$root]));
    }

    /**
     * FIFOs, broken symlinks and unreadable files are skipped without being opened (opening a FIFO would block).
     */
    public function testSkipsFilesThatAreNotReadableRegularFiles(): void
    {
        $root = $this->createTemporaryFileTree([
            'src/a.inc' => "<?php\n",
            'src/target.inc' => "<?php\n",
            'src/unreadable.inc' => "<?php\n",
        ]);
        if (\function_exists('posix_mkfifo')) {
            $this->assertTrue(\posix_mkfifo("$root/src/fifo.inc", 0600));
        }
        \symlink("$root/src/missing.inc", "$root/src/broken.inc");
        \symlink("$root/src/target.inc", "$root/src/link.inc");
        \chmod("$root/src/unreadable.inc", 0);
        $expected = \is_readable("$root/src/unreadable.inc") ? 4 : 3;  // (when the tests run as root)
        $paths = [];
        PHPFileFinder::walk([$root], 1000, static function (string $path) use (&$paths): bool {
            $paths[] = \basename($path);
            return true;
        });
        \chmod("$root/src/unreadable.inc", 0600);
        $this->assertSame(['a.inc', 'link.inc', 'target.inc'], \array_values(\array_diff($paths, ['unreadable.inc'])));
        $this->assertCount($expected, $paths);
        // (unreadable.inc is readable again)
        $this->assertSame(['inc' => 4], PHPFileFinder::countPHPFilesByExtension([$root]));
    }

    /**
     * Symlinked directories are not followed, so a symlink loop terminates; deep trees don't recurse.
     */
    public function testSymlinkLoopsAndDeepTrees(): void
    {
        $deep = \str_repeat('d/', 300) . 'deep.inc';
        $root = $this->createTemporaryFileTree([
            'src/a.inc' => "<?php\n",
            $deep => "<?php\n",
        ]);
        \symlink($root, "$root/src/loop");
        \symlink("$root/src", "$root/src/self");
        \symlink('..', "$root/src/parent");
        $paths = [];
        PHPFileFinder::walk([$root], 100000, /** @param list<string> $relative_parts */ static function (string $unused_path, string $unused_extension, array $relative_parts) use (&$paths): bool {
            $paths[] = \implode('/', $relative_parts);
            return true;
        });
        $this->assertFalse(PHPFileFinder::reachedLimit());
        $this->assertSame([$deep, 'src/a.inc'], $paths);
    }

    /**
     * The entry budget is applied while a directory is read, so one huge directory is not read completely.
     */
    public function testBudgetAppliesWithinOneDirectory(): void
    {
        $files = [];
        for ($i = 0; $i < 5000; $i++) {
            $files["big/file$i.inc"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($files + ['small/a.inc' => "<?php\n"]);
        $count = 0;
        PHPFileFinder::walk([$root], 100, static function () use (&$count): bool {
            $count++;
            return true;
        });
        $this->assertTrue(PHPFileFinder::reachedLimit());
        // 'big' and 'small' are the first 2 entries; 98 entries of big/ are read, and small/ is not visited.
        $this->assertSame(98, $count);
        $this->assertSame(['inc' => 98], PHPFileFinder::countPHPFilesByExtension([$root], ['inc'], 100));
        $this->assertSame(['inc' => 5001], PHPFileFinder::countPHPFilesByExtension([$root], ['inc'], 10000));
        $this->assertFalse(PHPFileFinder::reachedLimit());
    }

    public function testDescribeCounts(): void
    {
        $this->assertSame('', PHPFileFinder::describeCounts([]));
        $this->assertSame('3 .inc', PHPFileFinder::describeCounts(['inc' => 3]));
        $this->assertSame('3 .inc and 1 .module', PHPFileFinder::describeCounts(['inc' => 3, 'module' => 1]));
        $this->assertSame('549 .inc, 49 .module and 45 .install', PHPFileFinder::describeCounts(['inc' => 549, 'module' => 49, 'install' => 45]));
        $this->assertSame('1 .inc PHP file', PHPFileFinder::describePHPFileCounts(['inc' => 1]));
        $this->assertSame('2 .inc PHP files', PHPFileFinder::describePHPFileCounts(['inc' => 2]));
        $this->assertSame('1 .inc and 1 .INC PHP files', PHPFileFinder::describePHPFileCounts(['inc' => 1, 'INC' => 1]));
    }
}
