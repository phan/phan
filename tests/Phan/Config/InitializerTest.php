<?php

declare(strict_types=1);

namespace Phan\Tests\Config;

use Phan\Config;
use Phan\Config\Initializer;
use Phan\Daemon\ExitException;
use Phan\Tests\TemporaryFileTreeTrait;
use Phan\Tests\TestBase;

/**
 * Unit tests of Phan's analysis creating the expected element representations on snippets of code.
 */
final class InitializerTest extends TestBase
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

    /**
     * A project without composer.json whose PHP code is in .inc/.module/.install files (as in Drupal 7 and Backdrop)
     */
    public function testNonComposerProjectWithOtherPHPExtensions(): void
    {
        $root = $this->createTemporaryFileTree([
            'index.php' => "<?php\nrequire 'includes/bootstrap.inc';\n",
            'includes/bootstrap.inc' => "<?php\nfunction bootstrap() {}\n",
            'includes/common.inc' => "<?php\nfunction common() {}\n",
            'modules/node/node.module' => "<?php\nfunction node_menu() {}\n",
            'modules/node/node.install' => "<?php\nfunction node_install() {}\n",
            'modules/node/node.tpl.php' => "<div><?php print \$title; ?></div>\n",
            'modules/node/tests/node.test' => "<?php\nclass NodeTest {}\n",
            'modules/node/tests/fixture.inc' => "<?php\n",
            'misc/notes.inc' => "not PHP\n",
        ]);
        \chdir($root);
        $this->assertSame(['inc' => 2, 'install' => 1, 'module' => 1], Initializer::detectOtherPHPFileExtensions(['.']));
        $this->assertSame(['inc' => 2], Initializer::detectOtherPHPFileExtensions(['includes', 'vendor/foo/bar']));
        \ob_start();
        try {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $settings_object = Initializer::createPhanSettingsForComposerSettings([], null, []);
        } finally {
            $output = (string)\ob_get_clean();
        }
        // (Not counting the files in tests)
        $this->assertStringContainsString("Found 2 .inc, 1 .install and 1 .module PHP files; adding these extensions to analyzed_file_extensions\n", $output);
        $settings = $settings_object->settings;
        $this->assertSame(['includes', 'modules'], $settings['directory_list']);
        $this->assertSame(['index.php'], $settings['file_list']);
        $this->assertSame('@(?:^|/)tests/|\.tpl\.php$@', $settings['exclude_file_regex']);
        $this->assertSame(['php', 'inc', 'install', 'module'], $settings['analyzed_file_extensions']);
        $this->assertArrayHasKey('minimum_target_php_version', $settings);
        $this->assertNull($settings['minimum_target_php_version']);
        $this->assertSame([], Config::getConfigErrors($settings));
        $this->assertSame([], Config::getUnknownConfigSettingWarnings($settings, 'config.php'));

        $contents = Initializer::generatePhanConfigFileContents($settings_object);
        $this->assertStringContainsString("// Added by 'phan --init', which found PHP files with these extensions in directory_list (2 .inc, 1 .install and 1 .module)\n", $contents);
        $this->assertStringContainsString("    'analyzed_file_extensions' => [\n        'php',\n        'inc',\n        'install',\n        'module',\n    ],\n", $contents);
        $this->assertStringContainsString("// TODO: Set this to the oldest PHP version that this project supports", $contents);
        $this->assertStringContainsString("// TODO: Add the directories of third party code that is copied into the project", $contents);
        // The generated file must be valid PHP that returns the settings.
        $config_path = "$root/generated_config.php";
        \file_put_contents($config_path, $contents);
        $this->assertSame($settings, require($config_path));
    }

    /**
     * Nothing changes for a project whose PHP files all end in .php
     */
    public function testProjectWithOnlyPHPExtension(): void
    {
        $root = $this->createTemporaryFileTree([
            'src/Foo.php' => "<?php\nclass Foo {}\n",
            'src/view.html' => "<?php echo 1;\n",
            'vendor/legacy/lib/lib.inc' => "<?php\n",
        ]);
        \chdir($root);
        \ob_start();
        try {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $settings = Initializer::createPhanSettingsForComposerSettings(
                ['autoload' => ['psr-4' => ['Foo\\' => 'src/']]],
                "$root/vendor",
                ['init-analyze-dir' => 'vendor/legacy']
            )->settings;
        } finally {
            $output = (string)\ob_get_clean();
        }
        $this->assertStringNotContainsString('analyzed_file_extensions', $output);
        $this->assertSame(['php'], $settings['analyzed_file_extensions']);
        $this->assertArrayNotHasKey('minimum_target_php_version', $settings);
    }

    /**
     * Phan compares analyzed_file_extensions with the extensions of files case-sensitively, so --init uses the spellings of the file names.
     */
    public function testUppercaseExtensions(): void
    {
        $root = $this->createTemporaryFileTree([
            'src/a.php' => "<?php\n",
            'src/Legacy.INC' => "<?php\nfunction legacy() {}\n",
        ]);
        \chdir($root);
        \ob_start();
        try {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $settings = Initializer::createPhanSettingsForComposerSettings([], null, [])->settings;
        } finally {
            $output = (string)\ob_get_clean();
        }
        $this->assertStringContainsString("Found 1 .INC PHP file; adding this extension to analyzed_file_extensions\n", $output);
        $this->assertSame(['php', 'INC'], $settings['analyzed_file_extensions']);
    }

    /**
     * A project that requires laravel/framework gets LaravelPlugin at every --init-level, and one that only requires it in require-dev does not.
     */
    public function testLaravelApplicationGetsLaravelPlugin(): void
    {
        $root = $this->createTemporaryFileTree([
            'app/Models/User.php' => "<?php\nnamespace App\\Models;\nclass User {}\n",
            'vendor/laravel/framework/composer.json' => "{}\n",
        ]);
        \chdir($root);
        $composer_settings = [
            'require' => ['php' => '^8.2', 'laravel/framework' => '^12.0'],
            'autoload' => ['psr-4' => ['App\\' => 'app/']],
        ];
        for ($init_level = 1; $init_level <= 5; $init_level++) {
            \ob_start();
            try {
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall
                $settings = Initializer::createPhanSettingsForComposerSettings($composer_settings, "$root/vendor", ['init-level' => $init_level])->settings;
            } finally {
                $output = (string)\ob_get_clean();
            }
            $this->assertContains('LaravelPlugin', $settings['plugins'], "--init-level $init_level");
            $this->assertStringContainsString("Found laravel/framework in the \"require\" section of composer.json; adding LaravelPlugin to plugins\n", $output);
            $this->assertSame([], Config::getConfigErrors($settings), "--init-level $init_level");
        }

        $this->assertTrue(Initializer::isLaravelApplication(['require' => ['Laravel/Framework' => '^12.0']]));
        $this->assertFalse(Initializer::isLaravelApplication(['require' => ['illuminate/support' => '^12.0'], 'require-dev' => ['laravel/framework' => '^12.0']]));
        $this->assertFalse(Initializer::isLaravelApplication([]));
        \ob_start();
        try {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $settings = Initializer::createPhanSettingsForComposerSettings(
                ['require-dev' => ['laravel/framework' => '^12.0'], 'autoload' => ['psr-4' => ['App\\' => 'app/']]],
                "$root/vendor",
                []
            )->settings;
        } finally {
            $output = (string)\ob_get_clean();
        }
        $this->assertNotContains('LaravelPlugin', $settings['plugins']);
        $this->assertStringNotContainsString('LaravelPlugin', $output);
    }

    public function testInitRefusesToOverwriteConfig(): void
    {
        $root = $this->createTemporaryFileTree(['.phan/config.php' => "<?php return [];\n"]);
        \chdir($root);
        try {
            Initializer::initPhanConfig([]);
            $this->fail('Expected an ExitException');
        } catch (ExitException $e) {
            $this->assertSame(1, $e->getCode());
            // (Initializer uses getcwd(), which uses the directory separator of the platform)
            $this->assertStringContainsString("phan --init refuses to run: The Phan config already exists at '" . \getcwd() . "/.phan/config.php'\n", $e->getMessage());
            $this->assertStringContainsString("(Pass --init-overwrite to overwrite that file", $e->getMessage());
        }
        $this->assertSame("<?php return [];\n", \file_get_contents("$root/.phan/config.php"));
    }

    public function testInitializesValid(): void
    {
        $root = $this->createTemporaryFileTree(['src/a.php' => "<?php\n"]);
        \chdir($root);
        for ($init_level = 1; $init_level <= 5; $init_level++) {
            \ob_start();
            try {
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall
                $settings = Initializer::createPhanSettingsForComposerSettings(
                    [],
                    null,
                    [
                        'init-level' => $init_level,
                        'init-analyze-dir' => '.',
                    ]
                )->settings;
            } finally {
                \ob_end_clean();
            }

            $this->assertSame([], Config::getConfigErrors($settings), "configuration overrides for --init-level $init_level should be valid");
            $this->assertSame(['.'], $settings['directory_list']);
        }
    }

    /**
     * The settings of the --init-level presets (other than the directories and the PHP versions) are unchanged.
     */
    public function testInitLevelPresets(): void
    {
        $root = $this->createTemporaryFileTree(['src/a.php' => "<?php\n"]);
        \chdir($root);
        $expected_plugins = [
            1 => ['AlwaysReturnPlugin', 'DollarDollarPlugin', 'DuplicateArrayKeyPlugin', 'DuplicateExpressionPlugin', 'PregRegexCheckerPlugin', 'PrintfCheckerPlugin', 'SleepCheckerPlugin', 'UnreachableCodePlugin', 'UseReturnValuePlugin', 'EmptyStatementListPlugin', 'StrictComparisonPlugin', 'LoopVariableReusePlugin'],
            2 => ['AlwaysReturnPlugin', 'DollarDollarPlugin', 'DuplicateArrayKeyPlugin', 'DuplicateExpressionPlugin', 'PregRegexCheckerPlugin', 'PrintfCheckerPlugin', 'SleepCheckerPlugin', 'UnreachableCodePlugin', 'UseReturnValuePlugin', 'EmptyStatementListPlugin'],
            3 => ['AlwaysReturnPlugin', 'PregRegexCheckerPlugin', 'UnreachableCodePlugin'],
            4 => ['AlwaysReturnPlugin', 'PregRegexCheckerPlugin', 'UnreachableCodePlugin'],
            5 => [],
        ];
        foreach ($expected_plugins as $init_level => $plugins) {
            \ob_start();
            try {
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall
                $settings = Initializer::createPhanSettingsForComposerSettings([], null, ['init-level' => $init_level])->settings;
            } finally {
                \ob_end_clean();
            }
            $this->assertSame($plugins, $settings['plugins'], "--init-level $init_level");
            $this->assertSame($init_level >= 4, $settings['null_casts_as_any_type'], "--init-level $init_level");
            $this->assertSame($init_level === 1, $settings['strict_param_checking'], "--init-level $init_level");
            $this->assertSame($init_level >= 5, $settings['quick_mode'], "--init-level $init_level");
            $this->assertSame(1, $settings['processes']);
        }
    }

    /**
     * @param ?string $expected_version
     * @dataProvider determineTargetPHPVersionProvider
     */
    public function testDetermineTargetPHPVersion(?string $expected_version, string $php_string): void
    {
        $actual = Initializer::determineTargetPHPVersion(['require' => ['php' => $php_string]])[0];
        $this->assertSame($expected_version, $actual);
    }

    /**
     * Phan determines the minimum version based on https://getcomposer.org/doc/articles/versions.md
     * @return list<list>
     */
    public static function determineTargetPHPVersionProvider(): array
    {
        return [
            [null, 'nonsense'],
            ['8.1', '^8.1.14'],
            ['8.2', '~8.2.0'],
            ['8.2', '>= 8.2.0 < 8.4'],
            ['8.1', '>= 8.1.1 < 8.3'],
            ['8.3', '^8.3.0'],
            ['8.4', '^8.4.0'],
            ['8.4', '>= 8.4.0 < 8.6'],
            ['8.5', '~8.5.0'],
            ['8.6', '^8.6.0'],
            ['8.6', '>=8.6'],
        ];
    }

    /**
     * @param list<string> $expected_dirs
     * @param list<string> $expected_files
     * @param list<string> $dirs
     * @param list<string> $files
     * @dataProvider filterDirectoryAndFileListProvider
     */
    public function testFilterDirectoryAndFileList(array $expected_dirs, array $expected_files, array $dirs, array $files): void
    {
        $this->assertSame([$expected_dirs, $expected_files], Initializer::filterDirectoryAndFileList($dirs, $files));
    }

    /**
     * @return list<list<list<string>>>
     */
    public static function filterDirectoryAndFileListProvider(): array
    {
        return [
            [
                [],
                [],
                [],
                [],
            ],
            [
                ['vendor/a/b/c', 'vendor/x/y/src'],
                ['vendor/d/e/f/src/x.php', 'vendor/g/h/i.php'],
                ['vendor/a/b/c', 'vendor/x/y/src'],
                ['vendor/d/e/f/src/x.php', 'vendor/g/h/i.php'],
            ],
            [
                ['vendor/foo/bar'],
                [],
                ['vendor/foo/bar', 'vendor/foo/bar/baz'],
                []
            ],
            [
                ['vendor/foo/bar'],
                ['vendor/other/file/loader.php'],
                ['vendor/foo/bar', 'vendor/foo/bar/baz'],
                ['vendor/foo/bar/some/loader.php', 'vendor/other/file/loader.php']
            ],
            [
                ['.', '../Base', 'C:\dir'],
                ['/var/www/unrelated.php'],
                ['vendor/foo/bar', '.', '../Base', 'C:\dir'],
                ['lib/init.php', '/var/www/unrelated.php', 'C:\dir\some_file.php']
            ],
        ];
    }
}
