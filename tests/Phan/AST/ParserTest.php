<?php

declare(strict_types=1);

namespace Phan\Tests\AST;

use ArrayObject;
use Phan\AST\Parser;
use Phan\AST\TolerantASTConverter\ParseException;
use Phan\AST\TolerantASTConverter\ParseResult;
use Phan\CodeBase;
use Phan\Config;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Output\Collector\BufferingCollector;
use Phan\Phan;
use Phan\Tests\TemporaryFileTreeTrait;
use Phan\Tests\TestBase;
use ReflectionProperty;

/**
 * Unit tests of Parser
 */
final class ParserTest extends TestBase
{
    use TemporaryFileTreeTrait;

    /**
     * @throws ParseException
     */
    public function testPolyfillCacheDirectory(): void
    {
        $this->withPolyfillCacheConfig([], /** @throws ParseException */ function (string $root, ReflectionProperty $cache_property): void {
            $cache_directory = "$root/.cache/phan";
            Config::setValue('cache_directory', './.cache/phan');
            $code_base = new CodeBase([], [], [], [], []);
            $context = new Context();
            $source = '<?php echo 42;';

            $uncached = Parser::parseCodePolyfill($code_base, $context, 'test.php', $source, true, null);
            $this->assertDirectoryDoesNotExist($cache_directory);

            Config::setValue('cache_polyfill_asts', true);
            $this->assertEquals($uncached, Parser::parseCodePolyfill($code_base, $context, 'test.php', $source, true, null));
            $files = \glob("$cache_directory/*-ast") ?: [];
            $this->assertCount(1, $files);
            $cache_file = $files[0];

            // A cache miss would rewrite the file and update its modification time.
            $this->assertTrue(\touch($cache_file, \time() - 60));
            $mtime = \filemtime($cache_file);
            $cache_property->setValue(null, null);
            $this->assertEquals($uncached, Parser::parseCodePolyfill($code_base, $context, 'test.php', $source, true, null));
            \clearstatcache(true, $cache_file);
            $this->assertSame($mtime, \filemtime($cache_file));

            $contents = \file_get_contents($cache_file);
            $this->assertIsString($contents);
            $truncated = \substr($contents, 0, \min(100, \strlen($contents) - 1));
            $use_igbinary = \str_ends_with($cache_file, '-ig-ast');
            $wrong_class = new ArrayObject([1]);
            $serialized_wrong_class = $use_igbinary ? \igbinary_serialize($wrong_class) : \serialize($wrong_class);
            $this->assertIsString($serialized_wrong_class);

            // Empty, truncated, and wrong-class entries are cache misses.
            foreach (['', $truncated, $serialized_wrong_class] as $invalid_contents) {
                $this->assertSame(\strlen($invalid_contents), \file_put_contents($cache_file, $invalid_contents));
                $cache_property->setValue(null, null);
                $this->assertEquals($uncached, Parser::parseCodePolyfill($code_base, $context, 'test.php', $source, true, null));
                $rewritten = \file_get_contents($cache_file);
                $this->assertIsString($rewritten);
                $this->assertInstanceOf(ParseResult::class, $use_igbinary ? \igbinary_unserialize($rewritten) : \unserialize($rewritten));
            }

            // An unreadable entry is a cache miss.
            $this->assertTrue(\unlink($cache_file) && \mkdir($cache_file));
            $cache_property->setValue(null, null);
            $this->assertEquals($uncached, Parser::parseCodePolyfill($code_base, $context, 'test.php', $source, true, null));

            // Parsing still works if the folder can't be used because a file has its name.
            $this->assertNotFalse(\file_put_contents("$root/file", ''));
            $cache_property->setValue(null, null);
            Config::setValue('cache_directory', "$root/file");
            $this->assertEquals($uncached, Parser::parseCodePolyfill($code_base, $context, 'test.php', $source, true, null));
        });
    }

    /**
     * @throws ParseException
     */
    public function testPolyfillCacheFailurePreservesTokenizerWarning(): void
    {
        $this->withPolyfillCacheConfig(['cache-file' => ''], /** @throws ParseException */ function (string $root): void {
            $collector_property = new ReflectionProperty(Phan::class, 'issue_collector');
            $old_collector = $collector_property->getValue();
            $collector = new BufferingCollector();
            Phan::setIssueCollector($collector);
            // PHP 8.5 deprecates the converter's chr() call for overflowing escapes.
            \set_error_handler(static fn(): bool => true, \E_DEPRECATED);

            try {
                Config::setValue('cache_directory', "$root/cache-file");
                $code_base = new CodeBase([], [], [], [], []);
                $context = new Context();
                $source = '<?php echo "\777";';

                Parser::parseCodePolyfill($code_base, $context, 'test.php', $source, false, null);
                $uncached = $collector->getCollectedIssues();
                $this->assertCount(1, $uncached);
                $this->assertSame(Issue::SyntaxCompileWarning, $uncached[0]->getIssue()->getType());
                $this->assertStringContainsString('Octal escape sequence overflow', $uncached[0]->getMessage());
                $collector->reset();

                Config::setValue('cache_polyfill_asts', true);
                Parser::parseCodePolyfill($code_base, $context, 'test.php', $source, false, null);
                $this->assertEquals($uncached, $collector->getCollectedIssues());
            } finally {
                \restore_error_handler();
                $collector_property->setValue(null, $old_collector);
                \error_clear_last();
            }
        });
    }

    /**
     * @param array<string,string> $files
     * @param \Closure(string, ReflectionProperty):void $test
     */
    private function withPolyfillCacheConfig(array $files, \Closure $test): void
    {
        $root = $this->createTemporaryFileTree($files);
        $cache_property = new ReflectionProperty(Parser::class, 'cache');
        $old_cache = $cache_property->getValue();
        $old_root = Config::getProjectRootDirectory();
        $old_directory = Config::getValue('cache_directory');
        $old_enabled = Config::getValue('cache_polyfill_asts');

        try {
            $cache_property->setValue(null, null);
            Config::setProjectRootDirectory($root);
            Config::setValue('cache_polyfill_asts', false);
            $test($root, $cache_property);
        } finally {
            $cache_property->setValue(null, $old_cache);
            Config::setProjectRootDirectory($old_root);
            Config::setValue('cache_directory', $old_directory);
            Config::setValue('cache_polyfill_asts', $old_enabled);
            $this->removeTemporaryFileTrees();
        }
    }
}
