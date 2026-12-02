<?php

declare(strict_types=1);

namespace Phan\Tests\Library;

use Phan\Library\StaticIncludeResolver;
use Phan\Tests\TemporaryFileTreeTrait;
use Phan\Tests\TestBase;

/**
 * Tests of finding the files that a PHP file includes with paths that are known without running it.
 */
final class StaticIncludeResolverTest extends TestBase
{
    use TemporaryFileTreeTrait;

    public function tearDown(): void
    {
        $this->removeTemporaryFileTrees();
        parent::tearDown();
    }

    public function testResolvePathExpression(): void
    {
        $file = '/project/bootstrap/app.php';
        $cases = [
            "__DIR__ . '/helpers.php'" => '/project/bootstrap/helpers.php',
            "__FILE__" => $file,
            "dirname(__FILE__) . '/x.php'" => '/project/bootstrap/x.php',
            "dirname(__DIR__) . '/src/x.php'" => '/project/src/x.php',
            "\\dirname(__FILE__, 2) . '/x.php'" => '/project/x.php',
            "__DIR__ . DIRECTORY_SEPARATOR . 'x.php'" => '/project/bootstrap/x.php',
            "__DIR__ . \\DIRECTORY_SEPARATOR . 'a' . '/b.php'" => '/project/bootstrap/a/b.php',
            "'relative.php'" => 'relative.php',
            '$file' => null,
            "__DIR__ . \$name" => null,
            "dirname(__DIR__, \$levels)" => null,
            "getenv('X') . '/x.php'" => null,
            "PHP_EOL" => null,
        ];
        foreach ($cases as $expression => $expected) {
            $node = StaticIncludeResolver::parseCodePreferringAST("<?php $expression;");
            $this->assertNotNull($node, $expression);
            // @phan-suppress-next-line PhanPartialTypeMismatchArgument
            $this->assertSame($expected, StaticIncludeResolver::resolvePathExpression($node->children[0], $file), $expression);
        }
    }

    public function testFindIncludes(): void
    {
        $root = $this->createTemporaryFileTree([
            'bootstrap/includeHelpers.php' => "<?php\nforeach (glob(__DIR__ . '/helpers/*.php') as \$file) {\n    require \$file;\n}\nrequire_once __DIR__ . '/constants.php';\ninclude 'local.php';\nrequire __DIR__ . '/missing.php';\nfunction load() { include_once dirname(__DIR__) . '/src/lazy.php'; }\neval('1;');\n",
            'bootstrap/constants.php' => "<?php\n",
            'bootstrap/local.php' => "<?php\n",
            'src/lazy.php' => "<?php\n",
            'static_only.php' => "<?php\n\$files = glob(__DIR__ . '/x/*.php');\nrequire __DIR__ . '/bootstrap/constants.php';\n",
        ]);
        $file = "$root/bootstrap/includeHelpers.php";
        $normalized_root = \str_replace('\\', '/', $root);
        $node = StaticIncludeResolver::parseFile($file, true);
        $this->assertNotNull($node);
        [$files, $globs] = StaticIncludeResolver::findIncludes($node, $file);
        \sort($files);
        $this->assertSame(["$normalized_root/bootstrap/constants.php", "$normalized_root/bootstrap/local.php", "$normalized_root/src/lazy.php"], \array_map(static fn(string $path): string => \str_replace('\\', '/', $path), $files));
        $this->assertSame(["$normalized_root/bootstrap/helpers/*.php"], \array_map(static fn(string $path): string => \str_replace('\\', '/', $path), $globs));

        // A glob() whose files are not included (no include with an unknown path) is not reported
        $other = "$root/static_only.php";
        $other_node = StaticIncludeResolver::parseFile($other, true);
        $this->assertNotNull($other_node);
        [$files, $globs] = StaticIncludeResolver::findIncludes($other_node, $other);
        $this->assertCount(1, $files);
        $this->assertSame([], $globs);

        $this->assertNull(StaticIncludeResolver::parseFile("$root/missing.php"));
        $this->assertNull(StaticIncludeResolver::parseCodePreferringAST('<?php function ('));
    }
}
