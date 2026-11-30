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

    public function testDescribeCounts(): void
    {
        $this->assertSame('', PHPFileFinder::describeCounts([]));
        $this->assertSame('3 .inc', PHPFileFinder::describeCounts(['inc' => 3]));
        $this->assertSame('3 .inc and 1 .module', PHPFileFinder::describeCounts(['inc' => 3, 'module' => 1]));
        $this->assertSame('549 .inc, 49 .module and 45 .install', PHPFileFinder::describeCounts(['inc' => 549, 'module' => 49, 'install' => 45]));
    }
}
