<?php

declare(strict_types=1);

namespace Phan\Tests;

use Phan\Analysis;
use Phan\CodeBase;
use Phan\Config;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Library\FileCache;
use Phan\Output\Collector\BufferingCollector;
use Phan\Phan;

/**
 * Tests the class_alias() calls that are recorded while enable_class_alias_support is false,
 * which make the issues about the undeclared aliases suggest that setting.
 *
 * @phan-file-suppress PhanThrowTypeAbsentForCall
 */
final class IgnoredClassAliasTest extends TestBase
{
    use TemporaryFileTreeTrait;

    /** @var string */
    private $dir;

    /** @var int used to give every written file a distinct modification time */
    private $mtime;

    /** @var mixed */
    private $old_enable_class_alias_support;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->createTemporaryFileTree([]);
        $this->mtime = \time() - 1000;
        $this->old_enable_class_alias_support = Config::getValue('enable_class_alias_support');
        Config::setValue('enable_class_alias_support', false);
        Phan::setIssueCollector(new BufferingCollector());
    }

    protected function tearDown(): void
    {
        Config::setValue('enable_class_alias_support', $this->old_enable_class_alias_support);
        $this->removeTemporaryFileTrees();
        parent::tearDown();
    }

    private function writeFile(string $name, string $contents): string
    {
        $path = $this->dir . '/' . $name;
        \file_put_contents($path, $contents);
        \touch($path, $this->mtime);
        $this->mtime += 10;
        // Daemon mode refreshes the cache itself when a file changes.
        FileCache::clear();
        return $path;
    }

    private static function location(CodeBase $code_base, string $alias): ?string
    {
        $location = $code_base->getIgnoredClassAliasLocation(FullyQualifiedClassName::fromFullyQualifiedString($alias));
        return $location !== null ? \basename($location) : null;
    }

    public function testOnlyAliasesOfExistingClassesAreSuggested(): void
    {
        $files = [
            $this->writeFile('classes.php', "<?php\nnamespace NS;\nclass Original {}\n"),
            $this->writeFile('aliases.php', <<<'EOT'
<?php
class_alias('NS\Original', 'Alias1');
class_alias(\NS\Original::class, 'Alias2');
class_alias('ArrayObject', 'InternalAlias');
class_alias('NS\Missing', 'BrokenAlias');
class_alias('Alias1', 'ChainedAlias');
class_alias('CycleA', 'CycleB');
class_alias('CycleB', 'CycleA');
class_alias($name, 'DynamicAlias');
class_alias($object::class, 'DynamicClassAlias');
function not_global_scope(): void {
    class_alias('NS\Original', 'LocalAlias');
}

EOT),
        ];
        $code_base = new CodeBase(['ArrayObject'], [], [], [], []);
        foreach ($files as $file) {
            Analysis::parseFile($code_base, $file);
        }
        $this->assertSame('aliases.php:2', self::location($code_base, '\Alias1'));
        $this->assertSame('aliases.php:3', self::location($code_base, '\alias2'));
        $this->assertSame('aliases.php:4', self::location($code_base, '\InternalAlias'));
        $this->assertSame('aliases.php:6', self::location($code_base, '\ChainedAlias'));
        // With enable_class_alias_support, there is no alias of a class that doesn't exist.
        $this->assertNull(self::location($code_base, '\BrokenAlias'));
        $this->assertNull(self::location($code_base, '\CycleA'));
        $this->assertNull(self::location($code_base, '\DynamicAlias'));
        // `$object::class` is not a class name that is known while parsing
        $this->assertNull(self::location($code_base, '\DynamicClassAlias'));
        $this->assertNull(self::location($code_base, '\LocalAlias'));
        $this->assertNull(self::location($code_base, '\NS\Original'));
    }

    public function testAliasInSeveralFilesInDaemonMode(): void
    {
        $classes = $this->writeFile('classes.php', "<?php\nclass Original5761 {}\n");
        $a = $this->writeFile('a.php', "<?php\nclass_alias('Original5761', 'Alias5761');\n");
        $b = $this->writeFile('b.php', "<?php\n\nclass_alias('Original5761', 'Alias5761');\n");

        $code_base = new CodeBase([], [], [], [], []);
        $code_base->enableUndoTracking();
        $tracker = $code_base->getUndoTracker();
        $this->assertNotNull($tracker);
        $files = [$classes, $a, $b];
        foreach ($files as $file) {
            Analysis::parseFile($code_base, $file);
        }
        $this->assertSame('a.php:2', self::location($code_base, '\Alias5761'));

        // a.php stops declaring the alias: b.php still does.
        $this->writeFile('a.php', "<?php\necho 'nothing';\n");
        foreach ($tracker->updateFileList($code_base, $files, []) as $file) {
            Analysis::parseFile($code_base, $file);
        }
        $this->assertSame('b.php:3', self::location($code_base, '\Alias5761'));

        // b.php is removed from the project: nothing declares the alias.
        $files = [$classes, $a];
        $tracker->updateFileList($code_base, $files, []);
        $this->assertNull(self::location($code_base, '\Alias5761'));

        // a.php declares it again.
        $this->writeFile('a.php', "<?php\nclass_alias('Original5761', 'Alias5761');\n");
        foreach ($tracker->updateFileList($code_base, $files, []) as $file) {
            Analysis::parseFile($code_base, $file);
        }
        $this->assertSame('a.php:2', self::location($code_base, '\Alias5761'));
    }
}
