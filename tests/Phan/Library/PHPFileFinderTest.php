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
     * A FIFO is skipped without being opened (opening it would block).
     */
    public function testSkipsFIFOs(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available (e.g. on Windows)');
        }
        $root = $this->createTemporaryFileTree(['src/a.inc' => "<?php\n"]);
        $this->assertTrue(\posix_mkfifo("$root/src/fifo.inc", 0600));
        $this->assertSame(['a.inc'], self::walkBasenames($root));
        $this->assertSame(['inc' => 1], PHPFileFinder::countPHPFilesByExtension([$root]));
        $this->assertFalse(PHPFileFinder::startsWithPHPOpenTag("$root/src/fifo.inc"));
    }

    /**
     * A broken symlink is skipped, and a symlink to a file is like the file.
     */
    public function testSymlinksToFiles(): void
    {
        $root = $this->createTemporaryFileTree([
            'src/a.inc' => "<?php\n",
            'src/target.inc' => "<?php\n",
        ]);
        $this->createSymlinkOrSkip("$root/src/target.inc", "$root/src/link.inc");
        // (On Windows, a symlink to a missing target may not be possible: this part is then skipped)
        $this->createSymlinkOrSkip("$root/src/missing.inc", "$root/src/broken.inc");
        $this->assertSame(['a.inc', 'link.inc', 'target.inc'], self::walkBasenames($root));
        $this->assertSame(['inc' => 3], PHPFileFinder::countPHPFilesByExtension([$root]));
    }

    /**
     * A file without read permission is skipped quietly.
     */
    public function testSkipsUnreadableFiles(): void
    {
        if (self::isWindows()) {
            $this->markTestSkipped('chmod() does not make a file unreadable on Windows');
        }
        $root = $this->createTemporaryFileTree([
            'src/a.inc' => "<?php\n",
            'src/unreadable.inc' => "<?php\n",
        ]);
        \chmod("$root/src/unreadable.inc", 0);
        if (\is_readable("$root/src/unreadable.inc")) {
            $this->markTestSkipped('The tests run as a user who can read any file (e.g. root)');
        }
        $this->assertSame(['a.inc'], self::walkBasenames($root));
        $this->assertSame(['inc' => 1], PHPFileFinder::countPHPFilesByExtension([$root]));
        $this->assertFalse(PHPFileFinder::startsWithPHPOpenTag("$root/src/unreadable.inc"));
    }

    /**
     * A directory without read permission is skipped quietly.
     */
    public function testSkipsUnreadableDirectories(): void
    {
        if (self::isWindows()) {
            $this->markTestSkipped('chmod() does not make a directory unreadable on Windows');
        }
        $root = $this->createTemporaryFileTree([
            'src/a.inc' => "<?php\n",
            'src/private/b.inc' => "<?php\n",
        ]);
        \chmod("$root/src/private", 0);
        if (\is_readable("$root/src/private")) {
            $this->markTestSkipped('The tests run as a user who can read any directory (e.g. root)');
        }
        $this->assertSame(['a.inc'], self::walkBasenames($root));
        $this->assertSame(['a.inc'], self::walkBasenames($root, PHPFileFinder::MODE_DIRECTORY_LIST));
    }

    /**
     * Symlinked directories are not followed for --init, so a symlink loop terminates there.
     * The walk for directory_list follows them (as Phan does), and the entry budget ends the loop.
     */
    public function testSymlinkLoops(): void
    {
        $root = $this->createTemporaryFileTree(['src/a.inc' => "<?php\n"]);
        $this->createSymlinkOrSkip($root, "$root/src/loop");
        $this->createSymlinkOrSkip("$root/src", "$root/src/self");
        $this->createSymlinkOrSkip('..', "$root/src/parent");
        $this->assertSame(['src/a.inc'], self::walkRelativePaths($root));
        $this->assertFalse(PHPFileFinder::reachedLimit());

        $paths = self::walkRelativePaths($root, PHPFileFinder::MODE_DIRECTORY_LIST, 1000);
        $this->assertTrue(PHPFileFinder::reachedLimit());
        $this->assertContains('src/a.inc', $paths);
        $this->assertContains('src/loop/src/a.inc', $paths);
    }

    /**
     * Deep trees are walked without recursion.
     */
    public function testDeepTree(): void
    {
        // (Windows has a limit of 260 characters for paths)
        $deep = \str_repeat('d/', self::isWindows() ? 50 : 300) . 'deep.inc';
        $root = $this->createTemporaryFileTree([
            'src/a.inc' => "<?php\n",
            $deep => "<?php\n",
        ]);
        $this->assertSame([$deep, 'src/a.inc'], self::walkRelativePaths($root));
        $this->assertSame(['inc' => 2], PHPFileFinder::countPHPFilesByExtension([$root]));
    }

    /**
     * The walk for directory_list visits the directories that --init skips (tests, vendor, dot-directories).
     */
    public function testModes(): void
    {
        $root = $this->createTemporaryFileTree([
            'src/a.inc' => "<?php\n",
            'src/tests/b.inc' => "<?php\n",
            'src/vendor/c.inc' => "<?php\n",
            'src/.hidden/d.inc' => "<?php\n",
        ]);
        $this->assertSame(['src/a.inc'], self::walkRelativePaths($root));
        $this->assertSame(['src/a.inc', 'src/.hidden/d.inc', 'src/tests/b.inc', 'src/vendor/c.inc'], self::walkRelativePaths($root, PHPFileFinder::MODE_DIRECTORY_LIST));
    }

    /**
     * @return list<string>
     */
    private static function walkBasenames(string $root, int $mode = PHPFileFinder::MODE_INIT): array
    {
        return \array_map('basename', self::walkRelativePaths($root, $mode));
    }

    /**
     * @return list<string> the paths of the files passed to the callback, relative to $root, with `/`
     */
    private static function walkRelativePaths(string $root, int $mode = PHPFileFinder::MODE_INIT, int $max_entries = 100000): array
    {
        $paths = [];
        PHPFileFinder::walk(
            [$root],
            $max_entries,
            /** @param list<string> $relative_parts */
            static function (string $unused_path, string $unused_extension, array $relative_parts) use (&$paths): bool {
                $paths[] = \implode('/', $relative_parts);
                return true;
            },
            $mode
        );
        return $paths;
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
