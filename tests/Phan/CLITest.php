<?php

declare(strict_types=1);

namespace Phan\Tests;

use Phan\CLI;
use Phan\Config;
use Phan\Daemon\ExitException;
use Phan\Exception\UsageException;
use Phan\Output\Printer\CSVPrinter;
use Phan\Output\Printer\PlainTextPrinter;
use Phan\Output\Printer\PylintPrinter;
use Phan\Phan;

/**
 * Unit tests of helper methods in the class CLI.
 *
 * TODO: Add more tests
 */
final class CLITest extends TestBase
{
    use TemporaryFileTreeTrait;

    public function setUp(): void
    {
        parent::setUp();
        Config::reset();
    }

    public function tearDown(): void
    {
        parent::tearDown();
        Config::reset();
        $this->removeTemporaryFileTrees();
    }

    /**
     * @dataProvider getFlagSuggestionStringProvider
     */
    public function testGetFlagSuggestionString(string $flag, string $expected_message): void
    {
        $this->assertSame($expected_message, CLI::getFlagSuggestionString($flag));
    }

    /**
     * @return list<array{0:string,1:string}>
     */
    public static function getFlagSuggestionStringProvider(): array
    {
        $wrap_suggestion = static function (string $text): string {
            return " (did you mean $text?)";
        };
        return [
            ['H', $wrap_suggestion('-h')],
            ['he', $wrap_suggestion('-e or -h')],
            ['vv', $wrap_suggestion('-v')],
            ['HELP', $wrap_suggestion('--help')],
            ['ALLOW-POLYFILL-PARSER', $wrap_suggestion('--allow-polyfill-parser')],
            ['allce-polyfill-parser', $wrap_suggestion('--allow-polyfill-parser or --force-polyfill-parser')],
            ['daemonizetcphost', $wrap_suggestion('--daemonize-tcp-host')],
            ['daemonizetcpport', $wrap_suggestion('--daemonize-tcp-port')],
            ['strict-prop-checking', $wrap_suggestion('--strict-param-checking or --strict-property-checking')],
            ['process', $wrap_suggestion('--processes')],
            ['', ''],
            ['invalid-flag', ''],
        ];
    }

    /**
     * @param array<string,mixed> $expected_changed_options
     * @param array<string,mixed> $opts
     * @param array<string,mixed> $extra
     * @throws ExitException
     * @dataProvider setsConfigOptionsProvider
     */
    public function testSetsConfigOptions(array $expected_changed_options, array $opts, array $extra = []): void
    {
        $extensions_to_disable = CLI::extensionsToDisable();
        if (count($extensions_to_disable) > 0) {
            $this->markTestIncomplete('PHP extension(s) has to be disabled in order for this test to run: ' . implode(', ', $extensions_to_disable));
        }

        $opts += ['project-root-directory' => \dirname(__DIR__) . '/misc/config/'];
        $expected_changed_options += [
            '__directory_regex' => '@^(\./)*(src)([/\\\\]|$)@',
            'directory_list' => ['src'],
        ];
        if (!\extension_loaded('pcntl')) {
            $expected_changed_options += ['language_server_use_pcntl_fallback' => true];
        }
        $cli = CLI::fromRawValues($opts, []);
        $changed = [];
        foreach (Config::DEFAULT_CONFIGURATION as $key => $value) {
            $new_value = Config::getValue($key);
            if ($new_value !== $value) {
                $changed[$key] = $new_value;
            }
        }
        \ksort($changed);
        \ksort($expected_changed_options);
        if (!\array_key_exists('color_issue_messages', $expected_changed_options)) {
            unset($changed['color_issue_messages']);
        }
        $this->assertSame($expected_changed_options, $changed);

        $this->assertSame([
            'src' . \DIRECTORY_SEPARATOR . 'a.php',
            'src' . \DIRECTORY_SEPARATOR . 'b.php',
            'src' . \DIRECTORY_SEPARATOR . 'empty.php',
        ], $cli->getFileList());

        $printer_class = $extra['printer_class'] ?? null;
        unset($extra['printer_class']);
        if ($printer_class) {
            $this->assertInstanceOf($printer_class, Phan::$printer);
        }
        $this->assertSame($extra, []);
    }

    /**
     * @return list<array{0:array,1:array,2?:array}>
     */
    public static function setsConfigOptionsProvider(): array
    {
        return [
            [
                [],
                [],
                ['printer_class' => PlainTextPrinter::class],
            ],
            [
                [
                    'strict_method_checking' => true,
                    'strict_object_checking' => true,
                    'strict_param_checking' => true,
                    'strict_property_checking' => true,
                    'strict_return_checking' => true,
                ],
                ['S' => false],
            ],
            [
                [
                    '__exclude_analysis_regex' => '@^(\./)*(src/b\.php|src/a\.php)([/\\\\]|$)@',
                    'exclude_analysis_directory_list' => ['src/b.php','src/a.php'],
                ],
                ['3' => 'src/b.php,src/a.php'],
            ],
            [
                [
                    '__exclude_analysis_regex' => '@^(\./)*(src\@old|\.\./src/other)([/\\\\]|$)@',
                    'exclude_analysis_directory_list' => ['src@old/','./../src/other'],
                ],
                ['3' => 'src@old/,./../src/other'],
            ],
            [
                ['include_analysis_file_list' => ['src/a.php', 'src/b.php']],
                ['I' => ['src/a.php', 'src/a.php', 'src/b.php']],
            ],
            [
                ['processes' => 5, 'quick_mode' => true],
                ['processes' => '5', 'quick' => false],
            ],
            [
                [],
                ['output-mode' => 'pylint'],
                ['printer_class' => PylintPrinter::class],
            ],
            // Affects MinimumSeverityFilter of the ChainedIssueFilter of the IssueCollector
            [
                [],
                ['minimum-severity' => '10'],
                [],
            ],
            [
                [],
                ['output-mode' => 'csv'],
                ['printer_class' => CsvPrinter::class],
            ],
            // --language-server-enable-feature are now no-ops for tested features.
            [
                [],
                [
                    'language-server-enable-go-to-definition' => false,
                    'language-server-enable-hover' => false,
                    'language-server-enable-completion' => false,
                ],
            ],
            [
                [
                    'color_issue_messages' => true,
                ],
                [
                    'color' => false,
                ],
            ],
            [
                [
                    'language_server_config' => [
                        'stdin' => true
                    ],
                    'language_server_enable_completion' => false,
                    'language_server_enable_go_to_definition' => false,
                    'language_server_enable_hover' => false,
                    'language_server_hide_category_of_issues' => true,
                    'plugins' => ['InvokePHPNativeSyntaxCheckPlugin'],
                    'quick_mode' => true,
                    'use_fallback_parser' => true,
                ],
                [
                    'require-config-exists' => false,
                    'language-server-on-stdin' => false,
                    'quick' => false,
                    'language-server-allow-missing-pcntl' => false,
                    'use-fallback-parser' => false,
                    'allow-polyfill-parser' => false,
                    'language-server-disable-go-to-definition' => false,
                    'language-server-disable-hover' => false,
                    'language-server-disable-completion' => false,
                    'language-server-hide-category' => false,
                    'plugin' => 'InvokePHPNativeSyntaxCheckPlugin',
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $opts
     * @dataProvider versionOptProvider
     */
    public function testVersionOpt(array $opts): void
    {
        \ob_start();
        try {
            CLI::fromRawValues($opts, []);
            $this->fail('should throw');
        } catch (ExitException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertSame('', $e->getMessage());
        } finally {
            $stdout = (string)\ob_get_clean();
        }
        $this->assertStringStartsWith(\sprintf("Phan %s" . \PHP_EOL, CLI::PHAN_VERSION), $stdout);
        $this->assertStringContainsString(\PHP_VERSION, $stdout);
    }

    /** @return list<list> */
    public static function versionOptProvider(): array
    {
        return [
            [['version' => false]],
            [['v' => false]],
        ];
    }

    public function testGetPluginSuggestionText(): void
    {
        $this->assertSame(
            ' (Did you mean DuplicateArrayKeyPlugin?)',
            CLI::getPluginSuggestionText('DuplicateArrayKeysPlugin')
        );
        $this->assertSame(
            ' (Did you mean HasPHPDocPlugin?)',
            CLI::getPluginSuggestionText('hasphpdocplugin')
        );
        $this->assertSame(
            '',
            CLI::getPluginSuggestionText('thisisnotsimilartoaplugin')
        );
    }

    /**
     * @throws ExitException
     * @throws UsageException
     */
    public function testNoConfigPositionalArgs(): void
    {
        $extensions_to_disable = CLI::extensionsToDisable();
        if (count($extensions_to_disable) > 0) {
            $this->markTestIncomplete('PHP extension(s) has to be disabled in order for this test to run: ' . implode(', ', $extensions_to_disable));
        }

        $project_root = \dirname(__DIR__) . '/misc/config/';
        $opts = ['n' => false, 'project-root-directory' => $project_root];
        $argv = ['./phan', '-n', 'src/a.php', 'src/b.php'];
        $cli = CLI::fromRawValues($opts, $argv);

        $this->assertSame(['src/a.php', 'src/b.php'], $cli->getFileList());
    }

    /**
     * @throws ExitException
     * @throws UsageException
     */
    public function testNoConfigPositionalArgsDeduplicate(): void
    {
        $extensions_to_disable = CLI::extensionsToDisable();
        if (count($extensions_to_disable) > 0) {
            $this->markTestIncomplete('PHP extension(s) has to be disabled in order for this test to run: ' . implode(', ', $extensions_to_disable));
        }

        $project_root = \dirname(__DIR__) . '/misc/config/';
        $opts = ['n' => false, 'project-root-directory' => $project_root];
        $argv = ['./phan', '-n', 'src/a.php', 'src/a.php'];
        $cli = CLI::fromRawValues($opts, $argv);

        $this->assertSame(['src/a.php'], $cli->getFileList());
    }

    public function testSameVersionAsNEWS(): void
    {
        $news = \file_get_contents(\dirname(__DIR__, 2) . '/NEWS.md');
        $this->assertTrue(\is_string($news));
        $versions = [];
        $lines = \explode("\n", $news);
        foreach ($lines as $i => $line) {
            if (\preg_match('@^-----@', $line)) {
                $version_line = $lines[$i - 1];
                if (\preg_match('@\b(\d+\.\d+\.\d+(-?\w+)?)(.*\(dev\))?@', $version_line, $matches)) {
                    $version = $matches[1] . (!empty($matches[3]) ? '-dev' : '');
                    $versions[] = $version;
                } else {
                    $this->fail("Could not parse version line $version_line");
                }
            }
        }
        $first_version = $versions[0];
        $this->assertSame(CLI::PHAN_VERSION, $first_version, 'expected NEWS.md and CLI::PHAN_VERSION to have the same version');
        foreach ($versions as $i => $version) {
            if ($i === 0) {
                continue;
            }
            $this->assertLessThan(0, \version_compare($version, \str_replace('-dev', '', $versions[$i - 1])), "unexpected order of $version and {$versions[$i - 1]}");
        }
    }

    public function testWarningForDirectoryWithoutFiles(): void
    {
        $root = $this->createTemporaryFileTree([
            'packages/core/src/Core.php' => "<?php\n",
            'packages/core/composer.json' => "{}\n",
            'packages/http/src/Http.php' => "<?php\n",
            'legacy/includes/common.inc' => "<?php\n",
            'legacy/node.module' => "<?php\n",
            'legacy/README.txt' => "<?php\n",
            'assets/app.js' => "\n",
        ]);
        $original_cwd = \getcwd();
        \chdir($root);
        try {
            // A lookahead that does not prevent the regex from matching the directory packages/core/ itself
            Config::setValue('exclude_file_regex', '@packages/[^/]+/(?!src/)@');
            $this->assertSame(
                'The directory "packages" of directory_list yielded no files to parse, although it contains 2 files with an extension of analyzed_file_extensions: ' .
                'exclude_file_regex "@packages/[^/]+/(?!src/)@" matches "packages/core/". ' .
                "(exclude_file_regex is also matched against the paths of directories, with a trailing '/', and excludes everything in a directory that it matches.)",
                CLI::getWarningForDirectoryWithoutFiles('packages')
            );
            $this->assertSame(
                'The directory "legacy" of directory_list yielded no files to parse, although it contains PHP files with other extensions (1 .inc and 1 .module). ' .
                'Add these extensions to analyzed_file_extensions to analyze them.',
                CLI::getWarningForDirectoryWithoutFiles('legacy')
            );
            $this->assertNull(CLI::getWarningForDirectoryWithoutFiles('assets'));
            $this->assertNull(CLI::getWarningForDirectoryWithoutFiles('missing'));

            // The same regex written so that it doesn't match the directories
            Config::setValue('exclude_file_regex', '@packages/[^/]+/(?!src(?:/|$))[^/]+@');
            Config::setValue('analyzed_file_extensions', ['php', 'inc', 'module']);
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $cli = CLI::fromRawValues(['no-config-file' => false, 'directory' => ['packages', 'legacy', 'assets']], []);
            $this->assertSame([
                'packages/core/src/Core.php',
                'packages/http/src/Http.php',
                'legacy/includes/common.inc',
                'legacy/node.module',
            ], \array_map(static fn(string $path): string => \str_replace('\\', '/', $path), $cli->getFileList()));
        } finally {
            if (\is_string($original_cwd)) {
                \chdir($original_cwd);
            }
        }
    }

    /**
     * The diagnostic compares extensions case-sensitively, as the walk of directory_list does, and doesn't block on a FIFO.
     */
    public function testWarningForDirectoryWithoutFilesUsesSpellingOfExtensions(): void
    {
        $root = $this->createTemporaryFileTree([
            'legacy/Legacy.INC' => "<?php\n",
            'legacy/b.txt' => "<?php\n",
        ]);
        if (\function_exists('posix_mkfifo')) {
            $this->assertTrue(\posix_mkfifo("$root/legacy/source.inc", 0600));
        }
        $original_cwd = \getcwd();
        \chdir($root);
        try {
            Config::setValue('analyzed_file_extensions', ['php', 'inc']);
            $this->assertSame(
                'The directory "legacy" of directory_list yielded no files to parse, although it contains PHP files with other extensions (1 .INC). ' .
                'Add these extensions to analyzed_file_extensions to analyze them.',
                CLI::getWarningForDirectoryWithoutFiles('legacy')
            );
        } finally {
            if (\is_string($original_cwd)) {
                \chdir($original_cwd);
            }
        }
    }

    /**
     * The diagnostic visits the directories that the walk of directory_list visits, including those that `phan --init` skips
     * (tests, vendor, dot-directories) and symlinked directories, and only suggests extensions that would make Phan parse files.
     */
    public function testWarningForDirectoryWithoutFilesVisitsWhatTheWalkVisits(): void
    {
        $root = $this->createTemporaryFileTree([
            'src/tests/a.php' => "<?php\n",
            'lib/.hidden/b.php' => "<?php\n",
            'real/pkg/c.php' => "<?php\n",
            'linked/README.txt' => "\n",
            'legacy/a.inc' => "<?php\n",
            'mixed/excluded/a.inc' => "<?php\n",
            'mixed/kept/b.module' => "<?php\n",
        ]);
        $original_cwd = \getcwd();
        \chdir($root);
        try {
            Config::setValue('exclude_file_regex', '@(?:tests/|\.hidden/|pkg/|^legacy/|^mixed/excluded/)@');
            $this->assertSame(
                'The directory "src" of directory_list yielded no files to parse, although it contains 1 file with an extension of analyzed_file_extensions: ' .
                'exclude_file_regex "@(?:tests/|\\\\.hidden/|pkg/|^legacy/|^mixed/excluded/)@" matches "src/tests/". ' .
                "(exclude_file_regex is also matched against the paths of directories, with a trailing '/', and excludes everything in a directory that it matches.)",
                CLI::getWarningForDirectoryWithoutFiles('src')
            );
            $this->assertStringContainsString('matches "lib/.hidden/"', (string)CLI::getWarningForDirectoryWithoutFiles('lib'));
            // Adding 'inc' would not make Phan parse legacy/a.inc
            $this->assertNull(CLI::getWarningForDirectoryWithoutFiles('legacy'));
            $this->assertSame(
                'The directory "mixed" of directory_list yielded no files to parse, although it contains PHP files with other extensions (1 .module). ' .
                'Add these extensions to analyzed_file_extensions to analyze them.',
                CLI::getWarningForDirectoryWithoutFiles('mixed')
            );

            $this->createSymlinkOrSkip("$root/real/pkg", "$root/linked/pkg");
            $this->assertStringContainsString('matches "linked/pkg/"', (string)CLI::getWarningForDirectoryWithoutFiles('linked'));
        } finally {
            if (\is_string($original_cwd)) {
                \chdir($original_cwd);
            }
        }
    }

    /**
     * The paths that the diagnostic matches against exclude_file_regex are built like those of the walk of directory_list
     * (RecursiveDirectoryIterator joins with the directory separator, and isPathMatchedByRegex() normalizes '\' on Windows).
     */
    public function testFindPathMatchedByExcludeFileRegex(): void
    {
        $regex = '@packages/[^/]+/(?!src/)@';
        $parts = ['core', 'src', 'Core.php'];
        $this->assertSame('packages/core/', CLI::findPathMatchedByExcludeFileRegex($regex, 'packages', $parts, '/'));
        $this->assertSame('packages/core/', CLI::findPathMatchedByExcludeFileRegex($regex, 'packages/', $parts, '/'));
        // A leading './' (from the directory_list entries '.' and './packages') is not part of the path that is matched
        $this->assertSame('packages/core/', CLI::findPathMatchedByExcludeFileRegex($regex, './packages', $parts, '/'));
        $this->assertSame('packages/core/', CLI::findPathMatchedByExcludeFileRegex('@^packages/core/@', '.', ['packages', 'core', 'src', 'Core.php'], '/'));
        $this->assertSame('packages/core/', CLI::findPathMatchedByExcludeFileRegex('@^packages/core/@', '.\\', ['packages', 'core', 'src', 'Core.php'], '\\'));
        // ... but a regex written for the old paths (with './') still matches them
        $this->assertSame('./packages/', CLI::findPathMatchedByExcludeFileRegex('@^\./packages/@', '.', ['packages', 'core', 'src', 'Core.php'], '/'));
        $this->assertNull(CLI::findPathMatchedByExcludeFileRegex('@packages/[^/]+/(?!src(?:/|$))[^/]+@', 'packages', $parts, '/'));
        // The directory of directory_list itself is never matched.
        $this->assertNull(CLI::findPathMatchedByExcludeFileRegex('@^packages/$@', 'packages', $parts, '/'));
        // A file is matched without a trailing '/'
        $this->assertSame('src/Foo.php', CLI::findPathMatchedByExcludeFileRegex('@Foo\.php$@', 'src', ['Foo.php'], '/'));

        // Windows: backslashes in the configured directory and the separator are normalized to '/' before matching.
        $this->assertSame('packages/core/', CLI::findPathMatchedByExcludeFileRegex($regex, 'packages', $parts, '\\'));
        $this->assertSame('packages/core/', CLI::findPathMatchedByExcludeFileRegex($regex, 'packages\\', $parts, '\\'));
        $this->assertSame('vendor/foo/bar/tests/', CLI::findPathMatchedByExcludeFileRegex('@^vendor/.*/tests/@', 'vendor\\foo', ['bar', 'tests', 'x.php'], '\\'));
        // On Unix, '\' is an ordinary character of a file name, in the walk as well.
        $this->assertNull(CLI::findPathMatchedByExcludeFileRegex('@^vendor/.*/tests/@', 'vendor\\foo', ['bar', 'tests', 'x.php'], '/'));

        $this->assertSame('a/b\\c', CLI::normalizePathForExcludeFileRegex('a/b\\c', '/'));
        $this->assertSame('a/b/c', CLI::normalizePathForExcludeFileRegex('a\\b\\c', '\\'));
        $this->assertSame(CLI::normalizePathForExcludeFileRegex('a\\b'), \DIRECTORY_SEPARATOR === '\\' ? 'a/b' : 'a\\b');
        $this->assertSame('skip/a.php', CLI::normalizePathForExcludeFileRegex('./skip/a.php', '/'));
        $this->assertSame('skip/a.php', CLI::normalizePathForExcludeFileRegex('././/skip/a.php', '/'));
        $this->assertSame('skip/', CLI::normalizePathForExcludeFileRegex('.\\skip\\', '\\'));
        $this->assertSame('.hidden/a.php', CLI::normalizePathForExcludeFileRegex('./.hidden/a.php', '/'));
        $this->assertSame('../lib/a.php', CLI::normalizePathForExcludeFileRegex('../lib/a.php', '/'));
        $this->assertSame('./', CLI::normalizePathForExcludeFileRegex('./', '/'));
        $this->assertTrue(CLI::isPathMatchedByRegex('@^skip/@', '.' . \DIRECTORY_SEPARATOR . 'skip' . \DIRECTORY_SEPARATOR . 'a.php'));
        $this->assertTrue(CLI::isPathMatchedByRegex('@^\./skip/@', './skip/a.php'));
        $this->assertFalse(CLI::isPathMatchedByRegex('@^src/@', './skip/a.php'));
    }

    /**
     * exclude_file_regex sees the same relative paths when directory_list is ['.'] as with any other directory_list
     * (it used to see './skip/a.php', so that '@^skip/@' excluded nothing).
     */
    public function testExcludeFileRegexWithCurrentDirectoryInDirectoryList(): void
    {
        $root = $this->createTemporaryFileTree([
            '.phan/config.php' => "<?php\nreturn ['directory_list' => ['.', './lib'], 'exclude_file_regex' => '@^(?:skip/|\\.phan/|lib/excluded\\.php$)@'];\n",
            'skip/a.php' => "<?php\n",
            'skip/nested/b.php' => "<?php\n",
            'src/c.php' => "<?php\n",
            'lib/excluded.php' => "<?php\n",
            'lib/kept.php' => "<?php\n",
        ]);
        [$stdout, $stderr] = self::runPhan($root, [], ['--dump-parsed-file-list', '--disable-cache']);
        $this->assertSame(['lib/kept.php', 'src/c.php'], \explode("\n", \trim(\str_replace('\\', '/', $stdout))), $stderr);
    }

    public function testDirectorySymlinkLoopDoesNotHideFiles(): void
    {
        $root = $this->createTemporaryFileTree([
            '.phan/config.php' => "<?php\nreturn ['directory_list' => ['.'], 'exclude_file_regex' => '@^\\\\.phan/@'];\n",
            'foo.php' => "<?php\n",
            'subdir/placeholder' => '',
        ]);
        $this->createSymlinkOrSkip($root, "$root/subdir/loop1");
        $this->createSymlinkOrSkip($root, "$root/subdir/loop2");
        [$stdout, $stderr] = self::runPhan($root, [], ['--dump-parsed-file-list', '--disable-cache']);
        $this->assertSame(['foo.php'], \explode("\n", \trim(\str_replace('\\', '/', $stdout))), $stderr);
    }

    public function testExcludeFileRegexSeesEachPathToSymlinkedDirectory(): void
    {
        $root = $this->createTemporaryFileTree([
            '.phan/config.php' => "<?php\nreturn ['directory_list' => ['tree'], 'exclude_file_regex' => '@^tree/(?:vendor/.*/hidden1\\\\.php|src/hidden2\\\\.php)$@'];\n",
            'tree/vendor/placeholder' => '',
            'tree/src/hidden1.php' => "<?php\n",
            'tree/src/hidden2.php' => "<?php\n",
        ]);
        $this->createSymlinkOrSkip("$root/tree/src", "$root/tree/vendor/pkg");
        [$stdout, $stderr] = self::runPhan($root, [], ['--dump-parsed-file-list', '--disable-cache']);
        $this->assertSame(
            ['tree/src/hidden1.php', 'tree/vendor/pkg/hidden2.php'],
            \explode("\n", \trim(\str_replace('\\', '/', $stdout))),
            $stderr
        );
    }

    public function testDirectoryWithFileUriIsTraversedAndSkipsSymlinkLoop(): void
    {
        $root = $this->createTemporaryFileTree([
            '.phan/config.php' => '',
            'project/src/Foo.php' => "<?php\n",
        ]);
        $url = 'file://' . \str_replace('\\', '/', $root) . '/project';
        \file_put_contents("$root/.phan/config.php", "<?php\nreturn ['directory_list' => [" . \var_export($url, true) . "]];\n");
        $this->createSymlinkOrSkip("$root/project/src", "$root/project/src/loop");
        [$stdout, $stderr] = self::runPhan($root, [], ['--dump-parsed-file-list', '--disable-cache']);
        $this->assertSame(['file://' . \str_replace('\\', '/', $root) . '/project/src/Foo.php'], \explode("\n", \trim(\str_replace('\\', '/', $stdout))), $stderr);
    }

    public function testDirectoryListWithParentSegmentsKeepsDirectories(): void
    {
        $root = $this->createTemporaryFileTree([
            'repo/tools/phan/.phan/config.php' => "<?php\nreturn ['directory_list' => ['..']];\n",
            'repo/tools/phan/stubs/s.php' => "<?php\n",
            'repo/tools/phan/top.php' => "<?php\n",
            'repo/tools/other/o.php' => "<?php\n",
        ]);
        [$stdout, $stderr] = self::runPhan("$root/repo/tools/phan", [], ['--dump-parsed-file-list', '--disable-cache']);
        $this->assertSame(
            ['../other/o.php', '../phan/.phan/config.php', '../phan/stubs/s.php', '../phan/top.php'],
            \explode("\n", \trim(\str_replace('\\', '/', $stdout))),
            $stderr
        );
    }

    public function testSymlinkAboveScannedDirectoryIsTraversed(): void
    {
        $root = $this->createTemporaryFileTree([
            '.phan/config.php' => "<?php\nreturn ['directory_list' => ['src'], 'exclude_file_regex' => '@^src/(?:all/)?\\\\.phan/@'];\n",
            'src/a.php' => "<?php\n",
            'lib/l.php' => "<?php\n",
        ]);
        $this->createSymlinkOrSkip($root, "$root/src/all");
        [$stdout, $stderr] = self::runPhan($root, [], ['--dump-parsed-file-list', '--disable-cache']);
        $this->assertSame(
            ['src/a.php', 'src/all/lib/l.php'],
            \explode("\n", \trim(\str_replace('\\', '/', $stdout))),
            $stderr
        );
    }

    public function testPharDirectoryListIncludesSubdirectories(): void
    {
        if (!\class_exists(\Phar::class)) {
            $this->markTestSkipped('The phar extension is not available');
        }
        $root = $this->createTemporaryFileTree([
            '.phan/config.php' => '',
        ]);
        $phar_path = "$root/archive.phar";
        $create_code = '$p = new Phar($argv[1]); $p->startBuffering(); $p->addFromString("src/Top.php", "<?php\n"); $p->addFromString("src/a/b/Foo.php", "<?php\n"); $p->setStub("<?php __HALT_COMPILER(); ?>"); $p->setSignatureAlgorithm(Phar::SHA256); $p->stopBuffering();';
        $process = \proc_open(
            [\PHP_BINARY, '-d', 'phar.readonly=0', '-r', $create_code, $phar_path],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!\is_resource($process)) {
            $this->fail('Failed to start PHP to create a phar archive');
        }
        $creation_stdout = (string)\stream_get_contents($pipes[1]);
        $creation_stderr = (string)\stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $this->assertSame(0, \proc_close($process), "Failed to create phar archive: $creation_stdout $creation_stderr");

        $url = 'phar://' . \str_replace('\\', '/', $phar_path) . '/src';
        \file_put_contents("$root/.phan/config.php", "<?php\nreturn ['directory_list' => [" . \var_export($url, true) . "]];\n");
        [$stdout, $stderr] = self::runPhan($root, [], ['--dump-parsed-file-list', '--disable-cache']);
        $paths = \explode("\n", \trim(\str_replace('\\', '/', $stdout)));
        $names = \array_map(static fn (string $path): string => \basename($path), $paths);
        \sort($names);
        $this->assertSame(['Foo.php', 'Top.php'], $names, $stderr);
    }

    public function testSymlinkedPackageGraphIsBounded(): void
    {
        $package_count = 8;
        $tree = ['.phan/config.php' => ''];
        for ($i = 1; $i <= $package_count; $i++) {
            $tree["pkgs/p$i/p$i.php"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        for ($i = 1; $i <= $package_count; $i++) {
            \mkdir("$root/pkgs/p$i/deps", 0700, true);
            for ($j = 1; $j <= $package_count; $j++) {
                if ($i !== $j) {
                    $this->createSymlinkOrSkip("$root/pkgs/p$j", "$root/pkgs/p$i/deps/p$j");
                }
            }
        }
        $expected_names = [];
        for ($i = 1; $i <= $package_count; $i++) {
            $expected_names[] = "p$i.php";
        }
        \sort($expected_names);

        foreach ([false, true] as $with_exclude_file_regex) {
            if ($with_exclude_file_regex) {
                \file_put_contents("$root/.phan/config.php", "<?php\nreturn ['directory_list' => ['pkgs'], 'exclude_file_regex' => '@^does-not-match@'];\n");
            } else {
                \file_put_contents("$root/.phan/config.php", "<?php\nreturn ['directory_list' => ['pkgs']];\n");
            }
            [$stdout, $stderr] = self::runPhan($root, [], ['--dump-parsed-file-list', '--disable-cache']);
            $paths = \explode("\n", \trim(\str_replace('\\', '/', $stdout)));
            $names = \array_map(static fn (string $path): string => \basename($path), $paths);
            \sort($names);
            $context = ($with_exclude_file_regex ? 'with exclude_file_regex: ' : 'without exclude_file_regex: ') . $stderr;
            $this->assertSame($expected_names, $names, $context);
            if ($with_exclude_file_regex) {
                $this->assertStringContainsString('Skipping additional traversal of directory', $stderr);
            }
        }
    }

    /**
     * The warnings about unknown config settings go to stderr once per invocation, never to stdout.
     * When Phan restarts itself without a problematic extension (uopz here), only the restarted process prints them.
     */
    public function testUnknownConfigSettingWarningsArePrintedOnce(): void
    {
        $root = $this->createTemporaryFileTree([
            '.phan/config.php' => "<?php\nreturn ['directory_list' => ['src'], 'dead_code_detecton' => true];\n",
            'src/a.php' => "<?php\nfunction f(): int { return 1; }\n",
        ]);
        [$stdout, $stderr] = self::runPhan($root, [], ['--output-mode', 'json']);
        $this->assertSame("[]\n", $stdout);
        $this->assertSame(1, \substr_count($stderr, "Unknown config setting 'dead_code_detecton'"), $stderr);
        $this->assertSame(1, \substr_count($stderr, "skip_unknown_config_settings_warning"), $stderr);

        $extension_dir = (string)\ini_get('extension_dir');
        if (self::isWindows() || \extension_loaded('uopz') || !\is_file("$extension_dir/uopz.so")) {
            $this->markTestSkipped('Forcing Phan to restart needs the uopz extension (which can be loaded, but is not)');
        }
        [$stdout, $stderr] = self::runPhan($root, ['-d', 'opcache.jit=disable', '-d', 'extension=uopz.so'], ['--output-mode', 'json']);
        $this->assertStringContainsString('Phan will restart', $stderr);
        $this->assertSame("[]\n", $stdout);
        $this->assertSame(1, \substr_count($stderr, "Unknown config setting 'dead_code_detecton'"), $stderr);
    }

    /**
     * The output is the same with one and with two analysis processes (src/a.php and src/b.php are analyzed by different workers):
     * PhanGenericConstructorTypes is reported at each instantiation of a generic class of the project without a constructor (not once per process),
     * and an assignment in src/a.php does not hide the nullable read of the property in src/b.php.
     */
    public function testSameIssuesWithOneOrTwoProcesses(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('--processes 2 needs pcntl');
        }
        $root = $this->createTemporaryFileTree([
            '.phan/config.php' => "<?php\nreturn ['directory_list' => ['v', 'src'], 'exclude_analysis_directory_list' => ['v/']];\n",
            'v/q.php' => "<?php\nclass U { public ?string \$p = null; }\n",
            'src/a.php' => "<?php\nfunction check(string \$s): bool { return \$s !== ''; }\n/** @template T */\nclass Q { public function insert(mixed \$v): void {} }\nfunction a(U \$u, string \$s): Q { \$u->p = \$s; return new Q(); }\n",
            'src/b.php' => "<?php\nfunction b(U \$u): Q { check(\$u->p); return new Q(); }\n",
        ]);
        $expected = <<<EOT
src/a.php:5 PhanGenericConstructorTypes Missing template parameter for type T on constructor for generic class \\Q defined at src/a.php:4
src/b.php:2 PhanGenericConstructorTypes Missing template parameter for type T on constructor for generic class \\Q defined at src/a.php:4
src/b.php:2 PhanTypeMismatchArgumentNullable Argument 1 (\$s) is \$u->p of type ?string but \\check() takes string defined at src/a.php:2 (expected type to be non-nullable)

EOT;
        foreach (['1', '2'] as $processes) {
            [$stdout, $stderr] = self::runPhan($root, [], ['--processes', $processes, '--disable-cache']);
            $this->assertSame($expected, $stdout, "--processes $processes: $stderr");
        }
    }

    /**
     * @param list<string> $php_args
     * @param list<string> $phan_args
     * @return array{0:string,1:string} stdout and stderr
     */
    private static function runPhan(string $directory, array $php_args, array $phan_args): array
    {
        $command = \array_merge([\PHP_BINARY], $php_args, [\dirname(__DIR__, 2) . '/phan', '--no-progress-bar'], $phan_args);
        $process = \proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
        if (!\is_resource($process)) {
            throw new \RuntimeException('Failed to start Phan');
        }
        $stdout = (string)\stream_get_contents($pipes[1]);
        $stderr = (string)\stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        \proc_close($process);
        return [\str_replace("\r\n", "\n", $stdout), $stderr];
    }

    // Should pass both on Windows and Unix
    public function testUniqueFileList(): void
    {
        $this->assertSame([], CLI::uniqueFileList([]));
        $this->assertSame(['src/a.php', 'src/b.php'], CLI::uniqueFileList(['src/a.php', 'src' . \DIRECTORY_SEPARATOR . 'a.php', 'src/b.php', 'src//b.php']));
    }

    public function testInternalDocsUpdated(): void
    {
        global $argv;
        $old_argv = $argv;
        $argv = ['./phan'];
        try {
            \ob_start();
            CLI::usage('', null, UsageException::PRINT_EXTENDED);
            $usage_message = \ob_get_clean();
            $expected_file_contents = "```\n$usage_message```\n";
            $actual_cli_help = \file_get_contents(\dirname(__DIR__, 2) . '/internal/CLI-HELP.md');
            $this->assertSame($expected_file_contents, $actual_cli_help, "Expected internal/CLI-HELP.md to be updated with the contents of phan --extended-help");
        } finally {
            $argv = $old_argv;
        }
    }
}
