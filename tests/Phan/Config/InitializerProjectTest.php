<?php

declare(strict_types=1);

namespace Phan\Tests\Config;

use Phan\Config;
use Phan\Config\Init\InstalledPackages;
use Phan\Config\Init\ProjectScanner;
use Phan\Config\Init\ProjectWalker;
use Phan\Config\Initializer;
use Phan\Tests\TemporaryFileTreeTrait;
use Phan\Tests\TestBase;

/**
 * Tests of `phan --init` on small project trees: what it puts in directory_list, file_list, exclude_file_regex and
 * exclude_analysis_directory_list for Composer projects (autoload, installed.json, tests, frameworks) and for projects without
 * usable autoload information.
 *
 * The trees are created in a temporary directory (so `vendor/` directories are not git-ignored fixtures), and use `/` in paths.
 */
final class InitializerProjectTest extends TestBase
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
     * Runs `phan --init` in the directory and returns [the settings of the generated config, what it printed, the generated file].
     *
     * @param array<string,mixed> $opts
     * @return array{0:array<string,mixed>,1:string,2:string}
     */
    private function runInit(string $root, array $opts = []): array
    {
        \chdir($root);
        \ob_start();
        try {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            Initializer::initPhanConfig($opts + ['init-overwrite' => false]);
        } finally {
            $output = (string)\ob_get_clean();
        }
        $contents = (string)\file_get_contents("$root/.phan/config.php");
        $settings = require("$root/.phan/config.php");
        $this->assertIsArray($settings);
        $this->assertSame([], Config::getConfigErrors($settings));
        $this->assertSame([], Config::getUnknownConfigSettingWarnings($settings, 'config.php'));
        return [$settings, \str_replace("\r\n", "\n", $output), $contents];
    }

    private static function json(mixed $data): string
    {
        return (string)\json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * autoload.files is added, with the files that it requires and the directories whose files it requires through glob() (Coolify).
     */
    public function testAutoloadFilesAreFollowed(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json([
                'require' => ['php' => '^8.2'],
                'autoload' => [
                    'psr-4' => ['App\\' => 'app/'],
                    'classmap' => ['legacy/Old.php'],
                    'files' => ['bootstrap/includeHelpers.php', 'src/functions.php'],
                ],
            ]),
            'app/Models/User.php' => "<?php\nnamespace App\\Models;\nclass User {}\n",
            'legacy/Old.php' => "<?php\nclass Old {}\n",
            'bootstrap/includeHelpers.php' => "<?php\n\$files = glob(__DIR__ . '/helpers/*.php');\nforeach (\$files as \$file) {\n    require \$file;\n}\nrequire_once dirname(__FILE__) . DIRECTORY_SEPARATOR . 'constants.php';\nrequire __DIR__ . '/missing.php';\n",
            'bootstrap/helpers/shared.php' => "<?php\nfunction shared_helper() {}\n",
            'bootstrap/helpers/more.php' => "<?php\nfunction more_helper() {}\n",
            'bootstrap/constants.php' => "<?php\nconst APP_CONSTANT = 1;\nrequire __DIR__ . '/../src/nested.php';\n",
            'src/functions.php' => "<?php\nfunction f() {}\n",
            'src/nested.php' => "<?php\nfunction nested() {}\n",
            'vendor/composer/installed.json' => self::json(['packages' => [], 'dev' => true, 'dev-package-names' => []]),
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['app', 'bootstrap/helpers'], $settings['directory_list']);
        $this->assertSame(['bootstrap/constants.php', 'bootstrap/includeHelpers.php', 'legacy/Old.php', 'src/functions.php', 'src/nested.php'], $settings['file_list']);
        $this->assertStringNotContainsString('WARNING', $output);
        $this->assertStringContainsString("- First-party code (analyzed): 2 directories and 5 files", $output);
    }

    /**
     * @return array<string,mixed> an installed.json (Composer 2) with the given packages
     * @param list<array<string,mixed>> $packages
     */
    private static function installedJson(array $packages): array
    {
        return ['packages' => $packages, 'dev' => true, 'dev-package-names' => []];
    }

    /**
     * @return array<string,string> a tree with packages required directly and indirectly, dev-only packages, a package that replaces a required one,
     * a metapackage, a package whose autoload maps its tests, a package whose autoload paths don't exist, and a provided virtual package.
     */
    private static function createPackagesTree(string $vendor_dir, bool $composer1 = false): array
    {
        $packages = [
            ['name' => 'acme/direct', 'require' => ['php' => '>=8.1', 'acme/indirect' => '^1.0', 'psr/log-implementation' => '*'], 'autoload' => ['psr-4' => ['Acme\\Direct\\' => 'src/']]],
            ['name' => 'acme/indirect', 'require' => ['ext-json' => '*'], 'autoload' => ['psr-4' => ['Acme\\Indirect\\' => ['src/', 'lib/']], 'files' => ['functions.php']]],
            ['name' => 'acme/logger', 'provide' => ['psr/log-implementation' => '1.0'], 'autoload' => ['classmap' => ['Logger.php']]],
            ['name' => 'acme/bundle', 'replace' => ['acme/grid' => 'self.version'], 'autoload' => ['psr-4' => ['Acme\\Bundle\\' => '']]],
            ['name' => 'roave/security-advisories', 'type' => 'metapackage'],
            ['name' => 'pragmarx/google2fa-laravel', 'autoload' => ['psr-4' => ['PragmaRX\\Google2FALaravel\\' => 'src/', 'PragmaRX\\Google2FALaravel\\Tests\\' => 'tests/']]],
            ['name' => 'laravel/pint', 'autoload' => ['psr-4' => ['App\\' => 'app/', 'Database\\Seeders\\' => 'database/seeders/']]],
            ['name' => 'phpunit/phpunit', 'require' => ['acme/indirect' => '^1.0', 'sebastian/diff' => '*'], 'autoload' => ['classmap' => ['src/']]],
            ['name' => 'sebastian/diff', 'autoload' => ['classmap' => ['src/']]],
        ];
        if (!$composer1) {
            foreach ($packages as &$package) {
                $package['install-path'] = '../' . $package['name'];
            }
            unset($package);
        }
        $tree = [
            'composer.json' => self::json([
                'name' => 'me/app',
                'require' => [
                    'php' => '^8.2',
                    'ext-mbstring' => '*',
                    'Acme/Direct' => '^1.0',
                    'acme/grid' => '^1.0',
                    'roave/security-advisories' => 'dev-latest',
                    'pragmarx/google2fa-laravel' => '^2.0',
                    'laravel/pint' => '^1.0',
                ],
                'require-dev' => ['phpunit/phpunit' => '^10'],
                'autoload' => ['psr-4' => ['Me\\' => 'src/']],
                'config' => $vendor_dir === 'vendor' ? [] : ['vendor-dir' => $vendor_dir],
            ]),
            'src/App.php' => "<?php\nnamespace Me;\nclass App {}\n",
            "$vendor_dir/composer/installed.json" => self::json($composer1 ? $packages : self::installedJson($packages)),
            "$vendor_dir/acme/direct/src/Direct.php" => "<?php\n",
            "$vendor_dir/acme/indirect/src/Indirect.php" => "<?php\n",
            "$vendor_dir/acme/indirect/lib/Lib.php" => "<?php\n",
            "$vendor_dir/acme/indirect/functions.php" => "<?php\n",
            "$vendor_dir/acme/logger/Logger.php" => "<?php\n",
            "$vendor_dir/acme/bundle/Bundle.php" => "<?php\n",
            "$vendor_dir/pragmarx/google2fa-laravel/src/Google2FA.php" => "<?php\n",
            "$vendor_dir/pragmarx/google2fa-laravel/tests/Google2FATest.php" => "<?php\n",
            "$vendor_dir/laravel/pint/builds/pint" => "phar\n",
            "$vendor_dir/phpunit/phpunit/src/TestCase.php" => "<?php\n",
            "$vendor_dir/sebastian/diff/src/Diff.php" => "<?php\n",
        ];
        return $tree;
    }

    /**
     * The packages are those of installed.json, also of require-dev (the direct ones are counted through `require`).
     * Replaced packages, metapackages, packages that map their tests in autoload and autoload paths that don't exist give no warnings.
     */
    public function testTransitivePackagesFromInstalledJson(): void
    {
        $root = $this->createTemporaryFileTree(self::createPackagesTree('vendor'));
        [$settings, $output] = $this->runInit($root);
        $this->assertSame([
            'src',
            'vendor/acme/bundle',
            'vendor/acme/direct/src',
            'vendor/acme/indirect/lib',
            'vendor/acme/indirect/src',
            'vendor/phpunit/phpunit/src',
            'vendor/pragmarx/google2fa-laravel/src',
            'vendor/sebastian/diff/src',
        ], $settings['directory_list']);
        $this->assertSame(['vendor/acme/indirect/functions.php', 'vendor/acme/logger/Logger.php'], $settings['file_list']);
        $this->assertSame(['vendor/', '.phan/'], $settings['exclude_analysis_directory_list']);
        $this->assertSame('@^vendor/.*/(tests?|Tests)/@', $settings['exclude_file_regex']);
        $this->assertStringNotContainsString('WARNING', $output);
        $this->assertStringNotContainsString('does not exist', $output);
        $this->assertStringContainsString('- Composer packages (parsed, not analyzed): 8 (4 required directly by "require", 4 others, also of require-dev)', $output);
        $this->assertSame('8.2', $settings['minimum_target_php_version']);
    }

    /**
     * The same with installed.json in the format of Composer 1 (a list, no install-path) in a custom vendor-dir.
     */
    public function testTransitivePackagesComposer1CustomVendorDir(): void
    {
        $root = $this->createTemporaryFileTree(self::createPackagesTree('deps', true));
        [$settings, $output] = $this->runInit($root);
        $this->assertSame([
            'deps/acme/bundle',
            'deps/acme/direct/src',
            'deps/acme/indirect/lib',
            'deps/acme/indirect/src',
            'deps/phpunit/phpunit/src',
            'deps/pragmarx/google2fa-laravel/src',
            'deps/sebastian/diff/src',
            'src',
        ], $settings['directory_list']);
        $this->assertSame(['deps/', '.phan/'], $settings['exclude_analysis_directory_list']);
        $this->assertSame('@^deps/.*/(tests?|Tests)/@', $settings['exclude_file_regex']);
        $this->assertStringNotContainsString('WARNING', $output);
    }

    /**
     * Without installed.json, the packages that composer.json requires directly are used (as before), without warnings for missing ones.
     */
    public function testDirectPackagesWithoutInstalledJson(): void
    {
        $tree = self::createPackagesTree('vendor');
        unset($tree['vendor/composer/installed.json']);
        $tree['vendor/acme/direct/composer.json'] = self::json(['autoload' => ['psr-4' => ['Acme\\Direct\\' => 'src/']]]);
        $tree['vendor/phpunit/phpunit/composer.json'] = self::json(['autoload' => ['classmap' => ['src/']]]);
        $tree['vendor/laravel/pint/composer.json'] = self::json(['autoload' => ['psr-4' => ['App\\' => 'app/']]]);
        $root = $this->createTemporaryFileTree($tree);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['src', 'vendor/acme/direct/src', 'vendor/phpunit/phpunit/src'], $settings['directory_list']);
        $this->assertStringNotContainsString('WARNING', $output);
        $this->assertStringContainsString('installed.json was not found', $output);
    }

    /**
     * When phpunit/phpunit is parsed, its directory is put in internal_access_ignored_directory_list at every level, spelled like the
     * paths of its files in directory_list (`../vendor/...` for a vendor directory outside of the project). Otherwise the setting is not generated.
     *
     * @dataProvider phpunitDirectoryProvider
     * @param array<string,string> $tree
     * @param string $project the directory of the project in the tree
     * @param array<string,mixed> $opts
     * @param ?string $expected the entry, or null if there is none
     */
    public function testPHPUnitDirectoryIsInternalAccessIgnored(array $tree, string $project, array $opts, ?string $expected): void
    {
        $root = $this->createTemporaryFileTree($tree);
        $root = $project === '' ? $root : "$root/$project";
        for ($level = 1; $level <= 5; $level++) {
            [$settings, $output, $contents] = $this->runInit($root, $opts + ['init-level' => $level]);
            if ($expected === null) {
                $this->assertArrayNotHasKey('internal_access_ignored_directory_list', $settings, "--init-level $level");
                $this->assertStringNotContainsString('internal_access_ignored_directory_list', $contents . $output, "--init-level $level");
                continue;
            }
            $this->assertSame([$expected], $settings['internal_access_ignored_directory_list'], "--init-level $level");
            $keys = \array_keys($settings);
            $this->assertSame('internal_access_ignored_directory_list', $keys[(int)\array_search('exclude_analysis_directory_list', $keys, true) + 1]);
            $this->assertStringContainsString(
                "    // Added by 'phan --init' because phpunit/phpunit is installed.\n" .
                "    // Without this entry, Phan reports the uses of PHPUnit's `@internal` methods in tests.\n" .
                "    'internal_access_ignored_directory_list' => [\n        '$expected',\n    ],\n",
                $contents
            );
            $this->assertStringContainsString("Found phpunit/phpunit; adding $expected to internal_access_ignored_directory_list\n", $output);
            $this->assertStringContainsString("- @internal not enforced: $expected (phpunit/phpunit, see internal_access_ignored_directory_list)\n", $output);
        }
    }

    /**
     * @return array<string,array{0:array<string,string>,1:string,2:array<string,mixed>,3:?string}>
     */
    public static function phpunitDirectoryProvider(): array
    {
        $without_installed_json = self::createPackagesTree('vendor');
        unset($without_installed_json['vendor/composer/installed.json']);
        // (Composer package names are not case-sensitive)
        $without_installed_json['composer.json'] = \str_replace('"phpunit/phpunit"', '"PHPUnit/PHPUnit"', $without_installed_json['composer.json']);
        $without_installed_json['vendor/phpunit/phpunit/composer.json'] = self::json(['autoload' => ['classmap' => ['src/']]]);
        $outside = [
            'app/composer.json' => self::json(['require-dev' => ['phpunit/phpunit' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']], 'config' => ['vendor-dir' => '../vendor']]),
            'app/src/App.php' => "<?php\nnamespace App;\nclass App {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'phpunit/phpunit', 'install-path' => '../phpunit/phpunit', 'autoload' => ['classmap' => ['src/']]],
            ])),
            'vendor/phpunit/phpunit/src/TestCase.php' => "<?php\n",
        ];
        $missing = self::createPackagesTree('vendor');
        unset($missing['vendor/phpunit/phpunit/src/TestCase.php']);
        $not_installed = [
            'composer.json' => self::json(['require' => ['acme/lib' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\nnamespace App;\nclass App {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'acme/lib', 'install-path' => '../acme/lib', 'autoload' => ['psr-4' => ['Acme\\Lib\\' => 'src/']]],
            ])),
            'vendor/acme/lib/src/L.php' => "<?php\n",
        ];
        return [
            'installed.json' => [self::createPackagesTree('vendor'), '', [], 'vendor/phpunit/phpunit/'],
            'installed.json of Composer 1 in a custom vendor-dir' => [self::createPackagesTree('deps', true), '', [], 'deps/phpunit/phpunit/'],
            'without installed.json' => [$without_installed_json, '', [], 'vendor/phpunit/phpunit/'],
            'vendor-dir outside of the project' => [$outside, 'app', [], '../vendor/phpunit/phpunit/'],
            'in installed.json, but not in the vendor directory' => [$missing, '', [], null],
            'not installed' => [$not_installed, '', [], null],
            '--init-no-composer' => [self::createPackagesTree('vendor'), '', ['init-no-composer' => false], null],
        ];
    }

    public function testComputeClosure(): void
    {
        $root = $this->createTemporaryFileTree(self::createPackagesTree('vendor'));
        $installed = InstalledPackages::load("$root/vendor");
        $this->assertNotNull($installed);
        $this->assertSame([
            'acme/bundle' => true,
            'acme/direct' => true,
            'acme/indirect' => false,
            'acme/logger' => false,
            'laravel/pint' => true,
            'pragmarx/google2fa-laravel' => true,
            'roave/security-advisories' => true,
        ], $installed->computeClosure(['php' => '^8.2', 'acme/direct' => '*', 'acme/grid' => '*', 'roave/security-advisories' => '*', 'pragmarx/google2fa-laravel' => '*', 'laravel/pint' => '*', 'not/installed' => '*']));
        $this->assertTrue($installed->isMetapackage('roave/security-advisories'));
        $this->assertNull(InstalledPackages::load("$root/missing"));
        $this->assertSame('/a/c', InstalledPackages::normalizeAbsolutePath('/a/b/../c/./'));
        $this->assertSame('C:/a/c', InstalledPackages::normalizeAbsolutePath('C:\\a\\b\\..\\c'));
    }

    /**
     * Of a huge package that is only required indirectly (google/apiclient-services), only the parts of its namespace that the code uses
     * are parsed. A project that calls class_alias() with literal class names gets enable_class_alias_support.
     */
    public function testHugeIndirectPackageAndClassAliases(): void
    {
        $tree = [
            'composer.json' => self::json(['require' => ['google/apiclient' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/Mail.php' => "<?php\nnamespace App;\nuse Google\\Service\\Gmail;\nclass Mail { public function f(Gmail\\Message \$m): \\Google\\Client { return new \\Google\\Client(); } }\n",
            'src/aliases.php' => "<?php\nclass_alias(\\App\\Mail::class, 'OldMail');\nclass_alias('App\\\\Mail', 'OtherMail');\nclass_alias(\$dynamic, 'X');\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'google/apiclient', 'install-path' => '../google/apiclient', 'require' => ['google/apiclient-services' => '*'], 'autoload' => ['psr-4' => ['Google\\' => 'src/']]],
                ['name' => 'google/apiclient-services', 'install-path' => '../google/apiclient-services', 'autoload' => ['psr-4' => ['Google\\Service\\' => 'src'], 'files' => ['autoload.php']]],
            ])),
            'vendor/google/apiclient/src/Client.php' => "<?php\n",
            'vendor/google/apiclient-services/autoload.php' => "<?php\n",
            'vendor/google/apiclient-services/src/Gmail.php' => "<?php\n",
            'vendor/google/apiclient-services/src/Gmail/Message.php' => "<?php\n",
        ];
        for ($i = 0; $i < 12; $i++) {
            $tree["vendor/google/apiclient-services/src/Service$i.php"] = "<?php\n";
            $tree["vendor/google/apiclient-services/src/Service$i/Model.php"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        $old = ProjectScanner::$huge_package_files;
        ProjectScanner::$huge_package_files = 10;
        try {
            [$settings, $output, $contents] = $this->runInit($root);
        } finally {
            ProjectScanner::$huge_package_files = $old;
        }
        $this->assertSame(['src', 'vendor/google/apiclient-services/src/Gmail', 'vendor/google/apiclient/src'], $settings['directory_list']);
        $this->assertSame(['vendor/google/apiclient-services/autoload.php', 'vendor/google/apiclient-services/src/Gmail.php'], $settings['file_list']);
        $this->assertStringContainsString('- Parsed in part: google/apiclient-services (more than 10 PHP files): only the parts that the parsed code uses (Gmail)', $output);
        $this->assertTrue($settings['enable_class_alias_support']);
        $this->assertStringContainsString("Found 2 class_alias() calls with literal class names; setting enable_class_alias_support\n", $output);
        $this->assertStringContainsString('the project calls class_alias() with literal class names (2 calls)', $contents);
    }

    /**
     * Tests of the project are excluded: autoload-dev directories inside the source roots, directories named tests/Tests,
     * and directories named test/spec with files of tests; a directory that autoload maps is never excluded.
     */
    public function testFirstPartyTestsAreExcluded(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json([
                'autoload' => [
                    'psr-4' => ['Sulu\\' => 'src/Sulu/', 'Pkg\\' => 'packages/pkg/src', 'Shared\\Tests\\' => 'shared/tests/src'],
                    'exclude-from-classmap' => ['src/Sulu/Bundle/*/Fixtures/', 'vendor/acme/lib/src/Local/'],
                ],
                'autoload-dev' => ['psr-4' => ['Sulu\\Migrations\\' => 'src/Sulu/Migrations', 'App\\' => 'tests/', 'Pkg\\Fixtures\\' => 'packages/pkg/src/Fixtures']],
            ]),
            'src/Sulu/Bundle/AdminBundle/Admin.php' => "<?php\n",
            'src/Sulu/Bundle/AdminBundle/Tests/Unit/AdminTest.php' => "<?php\n",
            'src/Sulu/Bundle/AdminBundle/Fixtures/data.php' => "<?php\n",
            'src/Sulu/Component/Content/Tests/ContentTest.php' => "<?php\n",
            'src/Sulu/Component/Content/test/README.php' => "<?php\n",
            'src/Sulu/Component/Content/spec/ContentSpec.php' => "<?php\n",
            'src/Sulu/Migrations/Version1.php' => "<?php\n",
            'packages/pkg/src/Pkg.php' => "<?php\n",
            'packages/pkg/src/Fixtures/Helper.php' => "<?php\n",
            'shared/tests/src/Shared.php' => "<?php\n",
            'tests/AppTest.php' => "<?php\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([])),
        ]);
        [$settings, $output, $contents] = $this->runInit($root);
        $this->assertSame(['packages/pkg/src', 'shared/tests/src', 'src/Sulu'], $settings['directory_list']);
        $regex = $settings['exclude_file_regex'];
        $this->assertSame(
            '@^vendor/.*/(tests?|Tests)/|^src/Sulu/Bundle/[^/]+?/Fixtures(?:$|/)|(?:^|/)(?:Tests|spec)/|^packages/pkg/src/Fixtures/@',
            $regex
        );
        // One alternative per line in the generated file
        $this->assertStringContainsString("    'exclude_file_regex' => '@'\n        . '^vendor/.*/(tests?|Tests)/'\n        . '|^src/Sulu/Bundle/[^/]+?/Fixtures(?:\$|/)'\n", $contents);
        $this->assertStringContainsString('To analyze the tests too', $contents);
        foreach ([
            'src/Sulu/Bundle/AdminBundle/Tests/Unit/AdminTest.php' => true,
            'src/Sulu/Bundle/AdminBundle/Fixtures/data.php' => true,
            'src/Sulu/Component/Content/Tests/ContentTest.php' => true,
            'src/Sulu/Component/Content/spec/ContentSpec.php' => true,
            'packages/pkg/src/Fixtures/Helper.php' => true,
            // (test/ has no files of tests, and migrations are not tests)
            'src/Sulu/Component/Content/test/README.php' => false,
            'src/Sulu/Migrations/Version1.php' => false,
            'src/Sulu/Bundle/AdminBundle/Admin.php' => false,
            // (mapped by autoload)
            'shared/tests/src/Shared.php' => false,
        ] as $path => $excluded) {
            // @phan-suppress-next-line PhanPluginPregRegexDollarAllowsNewline (the generated regex)
            $this->assertSame($excluded, \preg_match($regex, $path) > 0, $path);
        }
        $this->assertStringContainsString('- Excluded as tests: 2 directories named Tests, 1 directory named spec, packages/pkg/src/Fixtures (see exclude_file_regex to include them)', $output);
    }

    public function testConvertExcludeFromClassmapPattern(): void
    {
        $this->assertSame('^.+?/dev/.+?(?:$|/)', ProjectScanner::convertExcludeFromClassmapPattern('.', '**/dev/**'));
        $this->assertSame('^tests(?:$|/)', ProjectScanner::convertExcludeFromClassmapPattern('.', 'tests/'));
        $this->assertSame('^core/lib/[^/]+?/Tests(?:$|/)', ProjectScanner::convertExcludeFromClassmapPattern('core', '/lib/*/Tests/'));
        $this->assertNull(ProjectScanner::convertExcludeFromClassmapPattern('.', '../outside'));
    }

    /**
     * A Laravel application gets config/, routes/, bootstrap/ (without bootstrap/cache), database/, artisan and public/index.php.
     */
    public function testLaravelDirectories(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json([
                'require' => ['php' => '^8.2', 'laravel/framework' => '^12.0'],
                'autoload' => ['psr-4' => ['App\\' => 'app/', 'Database\\Factories\\' => 'database/factories/']],
                'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
                'require-dev' => ['fakerphp/faker' => '^1.23'],
            ]),
            'app/Models/User.php' => "<?php\n",
            'bootstrap/app.php' => "<?php\nreturn 1;\n",
            'bootstrap/cache/packages.php' => "<?php\nreturn [];\n",
            'config/app.php' => "<?php\nreturn [];\n",
            'routes/web.php' => "<?php\n",
            'database/migrations/2024_01_01_000000_create_users.php' => "<?php\n",
            'database/factories/UserFactory.php' => "<?php\n",
            'resources/views/welcome.blade.php' => "<div></div>\n",
            'resources/lang/en/messages.php' => "<?php\nreturn [];\n",
            'public/index.php' => "<?php\nrequire __DIR__ . '/../vendor/autoload.php';\n",
            'artisan' => "#!/usr/bin/env php\n<?php\n\$status = 0;\nexit(\$status);\n",
            'tests/Feature/ExampleTest.php' => "<?php\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'laravel/framework', 'install-path' => '../laravel/framework', 'autoload' => ['psr-4' => ['Illuminate\\' => 'src/Illuminate/']]],
                ['name' => 'fakerphp/faker', 'install-path' => '../fakerphp/faker', 'autoload' => ['psr-4' => ['Faker\\' => 'src/Faker/']]],
            ])),
            'vendor/laravel/framework/src/Illuminate/Foundation/Application.php' => "<?php\n",
            'vendor/fakerphp/faker/src/Faker/Generator.php' => "<?php\n",
        ]);
        [$settings, $output, $contents] = $this->runInit($root);
        // (Faker is in require-dev: the packages of require-dev are parsed too)
        $this->assertSame(['app', 'bootstrap', 'config', 'database', 'routes', 'vendor/fakerphp/faker/src/Faker', 'vendor/laravel/framework/src/Illuminate'], $settings['directory_list']);
        $this->assertSame(['artisan', 'public/index.php'], $settings['file_list']);
        $this->assertSame('@^vendor/.*/(tests?|Tests)/|^bootstrap/cache/@', $settings['exclude_file_regex']);
        $this->assertContains('LaravelPlugin', $settings['plugins']);
        $this->assertStringContainsString('(LaravelPlugin because laravel/framework is required)', $output);
        $this->assertStringContainsString('.phan/plugins#laravelplugin', $contents);
        $this->assertStringNotContainsString('Using the top-level directories', $output);
    }

    /**
     * A Symfony application gets config/ (PHP files), migrations/, public/index.php and bin/console.
     */
    public function testSymfonyDirectories(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json([
                'require' => ['php' => '>=8.2', 'symfony/framework-bundle' => '^7.0'],
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
            ]),
            'src/Kernel.php' => "<?php\n",
            'config/bundles.php' => "<?php\nreturn [];\n",
            'config/packages/framework.yaml' => "framework: ~\n",
            'migrations/Version1.php' => "<?php\n",
            'public/index.php' => "<?php\n",
            'bin/console' => "#!/usr/bin/env php\n<?php\nrequire dirname(__DIR__) . '/vendor/autoload_runtime.php';\n",
            'templates/base.html.twig' => "\n",
            'var/cache/dev/Container.php' => "<?php\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([])),
        ]);
        [$settings] = $this->runInit($root);
        $this->assertSame(['config', 'migrations', 'src'], $settings['directory_list']);
        $this->assertSame(['bin/console', 'public/index.php'], $settings['file_list']);
    }

    /**
     * composer.json without autoload (FreshRSS, QloApps): the top-level directories with PHP files are used, third-party code is detected,
     * the target versions come from require.php, and .phtml templates are detected.
     */
    public function testComposerJsonWithoutAutoload(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['name' => 'freshrss/freshrss', 'require' => ['php' => '>=8.2 <8.6'], 'require-dev' => ['phpunit/phpunit' => '^10']]),
            'index.php' => "<?php\nrequire __DIR__ . '/constants.php';\n",
            'constants.php' => "<?php\nconst FRESHRSS_VERSION = '1';\n",
            'app/Controllers/indexController.php' => "<?php\n",
            'app/views/index/index.phtml' => "<?php echo 1; ?>\n",
            'app/views/index/about.phtml' => "<?php echo 2; ?>\n",
            'lib/Minz/Request.php' => "<?php\n",
            'lib/simplepie/library/SimplePie.php' => "<?php\n",
            'lib/marienfressinaud/lib_opml/composer.json' => self::json(['name' => 'marienfressinaud/lib_opml']),
            'lib/marienfressinaud/lib_opml/src/LibOpml.php' => "<?php\n",
            'lib/Own/composer.json' => self::json(['name' => 'freshrss/own']),
            'lib/Own/Own.php' => "<?php\n",
            'lib/phpgt/cssxpath/LICENSE' => "MIT\n",
            'lib/phpgt/cssxpath/README.md' => "#\n",
            'lib/phpgt/cssxpath/src/Translator.php' => "<?php\n",
            'app/Models/Tools/Smarty/Integration.php' => "<?php\n",
            'p/api/greader.php' => "<?php\n",
            'cli/do-install.php' => "<?php\n",
            'tests/app/Models/FeedTest.php' => "<?php\n",
            'docs/example.php' => "<?php\n",
            'data/cache/compiled.php' => "<?php\n",
            'vendor/composer/installed.json' => self::json(['packages' => [
                ['name' => 'phpunit/phpunit', 'install-path' => '../phpunit/phpunit', 'autoload' => ['classmap' => ['src/']]],
            ], 'dev' => true, 'dev-package-names' => ['phpunit/phpunit']]),
            'vendor/phpunit/phpunit/src/TestCase.php' => "<?php\n",
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['app', 'cli', 'data', 'lib', 'p', 'vendor/phpunit/phpunit/src'], $settings['directory_list']);
        $this->assertSame(['constants.php', 'index.php'], $settings['file_list']);
        $this->assertSame(['vendor/', 'lib/marienfressinaud/lib_opml/', 'lib/phpgt/cssxpath/', 'lib/simplepie/', '.phan/'], $settings['exclude_analysis_directory_list']);
        $this->assertSame(['php', 'phtml'], $settings['analyzed_file_extensions']);
        // (The newest allowed version, up to the version of PHP running the test)
        $this->assertSame(self::expectedTarget('8.2', '8.5'), $settings['target_php_version']);
        $this->assertSame('8.2', $settings['minimum_target_php_version']);
        $this->assertStringContainsString('Using the top-level directories with PHP files, because composer.json has no autoload paths', $output);
        $this->assertStringContainsString('lib/simplepie/ (the name of a well-known library)', $output);
        $this->assertStringContainsString('lib/marienfressinaud/lib_opml/ (the Composer package marienfressinaud/lib_opml)', $output);
        $this->assertStringContainsString('lib/phpgt/cssxpath/ (a license file and a README in a directory of libraries)', $output);
        $this->assertStringContainsString('- Composer packages (parsed, not analyzed): 1 (0 required directly by "require", 1 others, also of require-dev)', $output);
        $this->assertStringNotContainsString('WARNING', $output);
    }

    /**
     * Without composer.json (Backdrop, QloApps with --init-no-composer): the top-level directories, the extensions of Drupal-style files,
     * a bundled vendor/ and 3rdparty/ directory as third-party code, templates excluded, and a warning-free run.
     */
    public function testProjectWithoutComposer(): void
    {
        $root = $this->createTemporaryFileTree([
            'index.php' => "<?php\nrequire 'core/includes/bootstrap.inc';\n",
            'settings.php' => "<?php\n",
            'core/includes/bootstrap.inc' => "<?php\nfunction bootstrap() {}\n",
            'core/modules/node/node.module' => "<?php\nfunction node_menu() {}\n",
            'core/modules/node/node.tpl.php' => "<div><?php print \$title; ?></div>\n",
            'core/modules/node/tests/node.test' => "<?php\nclass NodeTest {}\n",
            'core/modules/ckeditor/ckeditor.module' => "<?php\n",
            '3rdparty/lib/Lib.php' => "<?php\n",
            'vendor/autoload.php' => "<?php\n",
            'vendor/acme/lib/src/Lib.php' => "<?php\n",
            'tests/bootstrap.php' => "<?php\n",
            'build/make.php' => "<?php\n",
        ]);
        [$settings, $output, $contents] = $this->runInit($root);
        $this->assertSame(['3rdparty', 'core', 'vendor'], $settings['directory_list']);
        $this->assertSame(['index.php', 'settings.php'], $settings['file_list']);
        $this->assertSame(['3rdparty/', 'vendor/', '.phan/'], $settings['exclude_analysis_directory_list']);
        $this->assertSame('@^vendor/.*/(tests?|Tests)/|(?:^|/)tests/|\.tpl\.php$@', $settings['exclude_file_regex']);
        $this->assertSame(['php', 'module', 'inc'], $settings['analyzed_file_extensions']);
        $this->assertNull($settings['target_php_version']);
        $this->assertNull($settings['minimum_target_php_version']);
        $this->assertStringContainsString("No composer.json found - creating a configuration for a project without Composer.\n", $output);
        $this->assertStringContainsString('Using the top-level directories with PHP files, because there is no composer.json (core, index.php, settings.php)', $output);
        $this->assertStringContainsString('// TODO: Set this to the oldest PHP version', $contents);
        $this->assertStringNotContainsString('WARNING', $output);
    }

    /**
     * With enable_include_path_checks, include_paths has the project root as well as the directory of the including file,
     * so a path relative to the project root (the working directory of the script) is found, and a missing file is still reported.
     */
    public function testIncludePathsHaveTheProjectRoot(): void
    {
        $root = $this->createTemporaryFileTree([
            'index.php' => "<?php\nrequire 'includes/html/page.php';\n",
            'includes/common.php' => "<?php\nfunction common() {}\n",
            'includes/html/page.php' => "<?php\nrequire 'includes/common.php';\nrequire 'page_helper.php';\nrequire 'includes/missing.php';\n",
            'includes/html/page_helper.php' => "<?php\n",
        ]);
        [$settings, , $contents] = $this->runInit($root, ['init-level' => 3]);
        $this->assertTrue($settings['enable_include_path_checks']);
        $this->assertSame(['.', Config::getProjectRootDirectory()], $settings['include_paths']);
        $this->assertStringContainsString("    'include_paths' => [\n        '.',\n        \\Phan\\Config::getProjectRootDirectory(),\n    ],\n", $contents);

        $command = [\PHP_BINARY, \dirname(__DIR__, 3) . '/phan', '--no-progress-bar', '--disable-cache'];
        $process = \proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        $this->assertIsResource($process);
        $stdout = \str_replace(['\\', "\r\n"], ['/', "\n"], (string)\stream_get_contents($pipes[1]));
        $stderr = (string)\stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        \proc_close($process);
        $this->assertSame("includes/html/page.php:4 PhanMissingRequireFile Missing required file \"includes/missing.php\"\n", $stdout, $stderr);

        // The weak levels do not check includes
        $this->assertArrayNotHasKey('include_paths', $this->runInit($root, ['init-level' => 4, 'init-overwrite' => true])[0]);
    }

    /**
     * --init-no-composer still reads the "php" requirement of composer.json for the target versions.
     */
    public function testInitNoComposerReadsPHPVersion(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['require' => ['php' => '>=8.2 <8.4']]),
            'classes/Cart.php' => "<?php\n",
        ]);
        [$settings] = $this->runInit($root, ['init-no-composer' => false]);
        $this->assertSame(self::expectedTarget('8.2', '8.3'), $settings['target_php_version']);
        $this->assertSame('8.2', $settings['minimum_target_php_version']);
        $this->assertSame(['classes'], $settings['directory_list']);
        $this->assertSame(['.phan/'], $settings['exclude_analysis_directory_list']);
    }

    /**
     * Returns the target_php_version that --init generates for a requirement allowing $oldest to $newest, on the PHP version running the test
     */
    private static function expectedTarget(string $oldest, string $newest): string
    {
        $running = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;
        if (\version_compare($running, $newest, '>=')) {
            return $newest;
        }
        return \version_compare($running, $oldest, '<') ? $oldest : $running;
    }

    /**
     * A project without any PHP files gets the current directory and a warning.
     */
    public function testNoPHPFilesWarns(): void
    {
        $root = $this->createTemporaryFileTree(['README.md' => "#\n"]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['.'], $settings['directory_list']);
        $this->assertStringContainsString('WARNING: Found no PHP files of the project to analyze', $output);
    }

    /**
     * When the autoload paths cover a small part of the project (Moodle, Joomla, Drupal), the top-level directories are added.
     * A vendor directory inside a first-party directory is parsed through it (all of its packages), without the tests of the packages.
     */
    public function testPartialAutoloadAddsTopLevelDirectories(): void
    {
        $tree = [
            'composer.json' => self::json([
                'type' => 'project',
                'autoload' => ['psr-4' => ['Joomla\\CMS\\' => 'libraries/src/']],
                'config' => ['vendor-dir' => 'libraries/vendor'],
                'require' => ['acme/lib' => '*'],
                'require-dev' => ['phpunit/phpunit' => '*'],
            ]),
            'libraries/src/Factory.php' => "<?php\n",
            'libraries/vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'acme/lib', 'install-path' => '../acme/lib', 'autoload' => ['psr-4' => ['Acme\\' => 'src/']]],
                ['name' => 'phpunit/phpunit', 'install-path' => '../phpunit/phpunit', 'autoload' => ['classmap' => ['src/']]],
            ])),
            'libraries/vendor/acme/lib/src/Lib.php' => "<?php\n",
            'libraries/vendor/phpunit/phpunit/src/TestCase.php' => "<?php\n",
            'language/en-GB/localise.php' => "<?php\n",
        ];
        for ($i = 0; $i < 60; $i++) {
            $tree["administrator/components/com_$i/src/Controller.php"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['administrator', 'libraries'], $settings['directory_list']);
        $this->assertSame(['libraries/vendor/', '.phan/'], $settings['exclude_analysis_directory_list']);
        $this->assertSame(['libraries/vendor/phpunit/phpunit/'], $settings['internal_access_ignored_directory_list']);
        $this->assertSame('@^libraries/vendor/.*/(tests?|Tests)/@', $settings['exclude_file_regex']);
        $this->assertStringContainsString('because the autoload paths of composer.json have only 1 of the 61 PHP files of the project', $output);
    }

    /**
     * A small application whose autoload paths miss its pages and entry points (YOURLS: `includes/` is autoloaded, `admin/`, `user/`
     * and `yourls-*.php` are not) gets them too; with most of its files autoloaded, it does not.
     *
     * @param list<string> $expected_dirs
     * @param list<string> $expected_files
     * @dataProvider smallApplicationProvider
     */
    public function testSmallApplicationWithPartialAutoload(int $autoloaded, array $expected_dirs, array $expected_files, string $expected_output): void
    {
        $tree = [
            'composer.json' => self::json([
                'type' => 'project',
                'autoload' => ['classmap' => ['includes/']],
                'config' => ['vendor-dir' => 'includes/vendor'],
            ]),
            'includes/vendor/composer/installed.json' => self::json(['packages' => [], 'dev' => true, 'dev-package-names' => []]),
            'yourls-api.php' => "<?php\n",
            'yourls-go.php' => "<?php\n",
            'yourls-loader.php' => "<?php\n",
            'yourls-infos.php' => "<?php\n",
        ];
        for ($i = 0; $i < $autoloaded; $i++) {
            $tree["includes/functions-$i.php"] = "<?php\n";
        }
        for ($i = 0; $i < 6; $i++) {
            $tree["admin/page-$i.php"] = "<?php\n";
            $tree["user/config-$i.php"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame($expected_dirs, $settings['directory_list'], $output);
        $this->assertSame($expected_files, $settings['file_list'], $output);
        $this->assertSame(['includes/vendor/', '.phan/'], $settings['exclude_analysis_directory_list'], $output);
        if ($expected_output !== '') {
            $this->assertStringContainsString($expected_output, $output);
        } else {
            $this->assertStringNotContainsString('Using the top-level directories', $output);
        }
    }

    /**
     * @return array<string,array{0:int,1:list<string>,2:list<string>,3:string}>
     */
    public static function smallApplicationProvider(): array
    {
        return [
            '16 of 32 autoloaded' => [
                16,
                ['admin', 'includes', 'user'],
                ['yourls-api.php', 'yourls-go.php', 'yourls-infos.php', 'yourls-loader.php'],
                'because the autoload paths of composer.json have only 16 of the 32 PHP files of the project',
            ],
            '100 of 116 autoloaded' => [100, ['includes'], [], ''],
        ];
    }

    /**
     * A large application whose autoload paths cover most of its files (its newer classes) but leave out hundreds of include-style
     * pages and libraries that they require gets its top-level directories too; with fewer files left out, it does not.
     *
     * @param list<string> $expected_dirs
     * @dataProvider manyUncoveredFilesProvider
     */
    public function testManyUncoveredFilesAddTopLevelDirectories(int $pages, array $expected_dirs, string $expected_output): void
    {
        $tree = [
            'composer.json' => self::json(['type' => 'project', 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'library/sql.inc.php' => "<?php\nfunction sqlStatement(string \$sql) {}\n",
        ];
        for ($i = 0; $i < 1200; $i++) {
            $tree["src/C$i.php"] = "<?php\nnamespace App;\nclass C$i {}\n";
        }
        for ($i = 0; $i < $pages; $i++) {
            $tree["interface/page-$i.php"] = "<?php\nrequire_once __DIR__ . '/../library/sql.inc.php';\nsqlStatement('SELECT 1');\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame($expected_dirs, $settings['directory_list'], $output);
        if ($expected_output !== '') {
            $this->assertStringContainsString($expected_output, $output);
        } else {
            $this->assertStringNotContainsString('Using the top-level directories', $output);
        }
    }

    /**
     * @return array<string,array{0:int,1:list<string>,2:string}>
     */
    public static function manyUncoveredFilesProvider(): array
    {
        return [
            '521 of 1,721 left out' => [
                520,
                ['interface', 'library', 'src'],
                'because the autoload paths of composer.json have only 1,200 of the 1,721 PHP files of the project',
            ],
            '401 of 1,601 left out' => [400, ['src'], ''],
        ];
    }

    /**
     * @dataProvider determinePHPVersionRangeProvider
     */
    public function testDeterminePHPVersionRange(?string $expected_target, ?string $expected_minimum, string $constraint, string $running): void
    {
        [$target, $minimum] = Initializer::determinePHPVersionRange(['require' => ['php' => $constraint]], $running);
        $this->assertSame([$expected_target, $expected_minimum], [$target, $minimum]);
    }

    /**
     * @return list<array{0:?string,1:?string,2:string,3:string}>
     */
    public static function determinePHPVersionRangeProvider(): array
    {
        return [
            ['8.5', '8.2', '^8.2', '8.5'],
            ['8.6', '8.2', '^8.2', '8.7'],
            ['8.3', '8.2', '>=8.2 <8.4', '8.6'],
            ['8.5', '8.2', '~8.2.0 || ~8.3.0 || ~8.4.0 || ~8.5.0', '8.6'],
            ['8.4', '7.4', '^7.4 || ^8.0', '8.4'],
            ['8.1', '7.2', '>=7.2 <8.0', '8.4'],
            ['8.4', '8.4', '^8.4', '8.2'],
            [null, null, 'nonsense', '8.4'],
        ];
    }

    /**
     * The generated config does not depend on the order of composer.json or of the directory entries, and running --init twice gives the same file.
     */
    public function testDeterministic(): void
    {
        $tree = self::createPackagesTree('vendor');
        $root = $this->createTemporaryFileTree($tree);
        [, , $first] = $this->runInit($root);
        [, , $second] = $this->runInit($root, ['init-overwrite' => true]);
        $this->assertSame($first, $second);

        // The same project with the sections of composer.json and installed.json in another order
        $composer = \json_decode($tree['composer.json'], true);
        $composer['require'] = \array_reverse($composer['require'], true);
        $installed = \json_decode($tree['vendor/composer/installed.json'], true);
        $installed['packages'] = \array_reverse($installed['packages']);
        $tree['composer.json'] = self::json($composer);
        $tree['vendor/composer/installed.json'] = self::json($installed);
        $other_root = $this->createTemporaryFileTree($tree);
        [, , $third] = $this->runInit($other_root);
        $this->assertSame($first, $third);
    }

    /**
     * When a first-party directory covers the project root (`classmap: ["."]`, psr-4 to `""`, --init-analyze-dir .),
     * the PHP files at the top level are scanned for the class_alias() calls they use, and the whole vendor directory is parsed through it.
     *
     * @dataProvider rootCoveredProvider
     * @param array<string,mixed> $autoload
     * @param array<string,mixed> $opts
     */
    public function testRootLevelFilesAreScannedWhenTheRootIsCovered(array $autoload, array $opts): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['require-dev' => ['behat/behat' => '*', 'phpunit/phpunit' => '*'], 'autoload' => $autoload]),
            'bootstrap.php' => <<<'PHP'
                <?php
                use Behat\Behat\Context\Context;
                class_alias('Old', 'New');
                class FeatureContext implements Context {}
                PHP,
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'behat/behat', 'install-path' => '../behat/behat', 'autoload' => ['psr-4' => ['Behat\\Behat\\' => 'src/']]],
                ['name' => 'phpunit/phpunit', 'install-path' => '../phpunit/phpunit', 'autoload' => ['psr-4' => ['PHPUnit\\' => 'src/']]],
            ])),
            'vendor/behat/behat/src/Context/Context.php' => "<?php\n",
            'vendor/phpunit/phpunit/src/TestCase.php' => "<?php\n",
        ]);
        [$settings, $output] = $this->runInit($root, $opts);
        $this->assertTrue($settings['enable_class_alias_support'], $output);
        $paths = ['vendor/behat/behat/src/Context/Context.php', 'vendor/phpunit/phpunit/src/TestCase.php'];
        $this->assertSame($paths, self::parsedAmong($settings, $paths), $output);
        // The file is scanned once: the class_alias() call is counted once
        $this->assertStringContainsString("Found 1 class_alias() call with literal class names", $output);
    }

    /**
     * The parts of a huge indirect package that the code uses are read from grouped imports (also with aliases, `use function`/`use const`
     * groups) and qualified names through a namespace alias. An import of the package's namespace itself (or of a namespace containing it)
     * keeps the whole package, since the components that the code uses can't be determined from it.
     *
     * @dataProvider hugePackageImportsProvider
     * @param list<string> $expected_dirs the directories of the huge package that are parsed
     */
    public function testHugePackageImports(string $code, array $expected_dirs): void
    {
        $tree = [
            'composer.json' => self::json(['require' => ['huge/client' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/Mail.php' => $code,
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'huge/client', 'install-path' => '../huge/client', 'require' => ['huge/services' => '*'], 'autoload' => ['psr-4' => ['Huge\\' => 'src/']]],
                ['name' => 'huge/services', 'install-path' => '../huge/services', 'autoload' => ['psr-4' => ['Huge\\Service\\' => 'src']]],
            ])),
            'vendor/huge/client/src/Client.php' => "<?php\n",
        ];
        foreach (['Gmail', 'Calendar', 'Drive', 'Mail', 'Other1', 'Other2', 'Other3', 'Other4', 'Other5', 'Other6'] as $service) {
            $tree["vendor/huge/services/src/$service.php"] = "<?php\n";
            $tree["vendor/huge/services/src/$service/Model.php"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        $old = ProjectScanner::$huge_package_files;
        ProjectScanner::$huge_package_files = 10;
        try {
            [$settings, $output] = $this->runInit($root);
        } finally {
            ProjectScanner::$huge_package_files = $old;
        }
        $huge_dirs = \array_values(\array_filter($settings['directory_list'], static fn(string $dir): bool => \str_starts_with($dir, 'vendor/huge/services/')));
        $this->assertSame($expected_dirs, $huge_dirs, $output);
    }

    /**
     * @return array<string,array{0:string,1:list<string>}>
     */
    public static function hugePackageImportsProvider(): array
    {
        return [
            'grouped import' => [
                "<?php\nnamespace App;\nuse Google\\Other;\nuse Huge\\Service\\{Gmail, Calendar as Cal};\nclass Mail { public function f(Gmail\\Message \$m, Cal \$c) {} }\n",
                ['vendor/huge/services/src/Calendar', 'vendor/huge/services/src/Gmail'],
            ],
            'grouped import with leading backslash and sub-namespaces' => [
                "<?php\nnamespace App;\nuse \\Huge\\Service\\{Drive\\Files, Gmail\\Message};\n",
                ['vendor/huge/services/src/Drive', 'vendor/huge/services/src/Gmail'],
            ],
            'grouped function and const imports' => [
                "<?php\nnamespace App;\nuse function Huge\\Service\\Gmail\\{send, receive};\nuse const Huge\\Service\\{Drive\\LIMIT};\n",
                ['vendor/huge/services/src/Drive', 'vendor/huge/services/src/Gmail'],
            ],
            'mixed group' => [
                "<?php\nnamespace App;\nuse Huge\\Service\\{Gmail, function Drive\\upload, const Calendar\\MAX};\n",
                ['vendor/huge/services/src/Calendar', 'vendor/huge/services/src/Drive', 'vendor/huge/services/src/Gmail'],
            ],
            'several imports in one statement' => [
                "<?php\nnamespace App;\nuse Huge\\Service\\Gmail, Huge\\Service\\Drive as D;\n",
                ['vendor/huge/services/src/Drive', 'vendor/huge/services/src/Gmail'],
            ],
            'namespace alias: the whole package' => [
                "<?php\nnamespace App;\nuse Huge\\Service as Services;\nclass Mail { public function f() { return new Services\\Mail(); } }\n",
                ['vendor/huge/services/src'],
            ],
            'import of a parent namespace: the whole package' => [
                "<?php\nnamespace App;\nuse Huge;\nclass Mail { public function f() { return new Huge\\Service\\Mail(); } }\n",
                ['vendor/huge/services/src'],
            ],
            'not used' => [
                "<?php\nnamespace App;\nclass Mail {}\n",
                [],
            ],
        ];
    }

    /**
     * Returns the files that the generated config parses (directory_list without what exclude_file_regex excludes, and file_list)
     * among the given paths. exclude_file_regex is matched against the files and their directories, as Phan does.
     *
     * @param array<string,mixed> $settings
     * @param list<string> $paths
     * @return list<string>
     */
    private static function parsedAmong(array $settings, array $paths): array
    {
        $regex = $settings['exclude_file_regex'] ?? null;
        $result = [];
        foreach ($paths as $path) {
            if (\in_array($path, $settings['file_list'], true)) {
                $result[] = $path;
                continue;
            }
            foreach ($settings['directory_list'] as $dir) {
                if (($dir !== '.' && !\str_starts_with($path, "$dir/")) ||
                    !\in_array(\pathinfo($path, \PATHINFO_EXTENSION), $settings['analyzed_file_extensions'] ?? ['php'], true)) {
                    continue;
                }
                // The directories below the directory_list entry, then the file
                $relative = $dir === '.' ? $path : \substr($path, \strlen($dir) + 1);
                $parts = \explode('/', $relative);
                $candidate = $dir === '.' ? '' : $dir;
                $excluded = false;
                foreach ($parts as $i => $part) {
                    $candidate = ($candidate === '' ? '' : "$candidate/") . $part;
                    if (\is_string($regex) && \preg_match($regex, $i === \count($parts) - 1 ? $candidate : "$candidate/")) {
                        $excluded = true;
                        break;
                    }
                }
                if (!$excluded) {
                    $result[] = $path;
                    break;
                }
            }
        }
        return $result;
    }

    /**
     * A directory named like tests that non-dev autoload maps (or that contains such a path) makes the name-based regex unusable:
     * the actual test directories are listed instead.
     */
    public function testNameBasedTestRegexDoesNotExcludeAutoloadedDirectories(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['autoload' => ['psr-4' => ['App\\' => 'src/', 'Shared\\' => 'shared/Tests/src/']]]),
            'src/App.php' => "<?php\n",
            'src/Tests/AppTest.php' => "<?php\n",
            'src/Module/Tests/ModuleTest.php' => "<?php\n",
            'shared/Tests/src/Helper.php' => "<?php\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([])),
        ]);
        [$settings] = $this->runInit($root);
        $this->assertSame(
            ['src/App.php', 'shared/Tests/src/Helper.php'],
            self::parsedAmong($settings, ['src/App.php', 'shared/Tests/src/Helper.php', 'src/Tests/AppTest.php', 'src/Module/Tests/ModuleTest.php'])
        );
    }

    /**
     * exclude-from-classmap does not exclude a file that autoload.files loads (nor what that file includes): Composer still loads it.
     */
    public function testExcludeFromClassmapKeepsAutoloadedFiles(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['autoload' => [
                'classmap' => ['src/'],
                'files' => ['src/Fixtures/functions.php'],
                'exclude-from-classmap' => ['src/Fixtures/'],
            ]]),
            'src/App.php' => "<?php\n",
            'src/Fixtures/functions.php' => "<?php\nrequire_once __DIR__ . '/more.php';\nfunction generated() {}\n",
            'src/Fixtures/more.php' => "<?php\nfunction more() {}\n",
            'src/Fixtures/Unused.php' => "<?php\nclass Unused {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([])),
        ]);
        [$settings] = $this->runInit($root);
        $this->assertSame(
            ['src/App.php', 'src/Fixtures/functions.php', 'src/Fixtures/more.php'],
            self::parsedAmong($settings, ['src/App.php', 'src/Fixtures/functions.php', 'src/Fixtures/more.php', 'src/Fixtures/Unused.php'])
        );
    }

    /**
     * exclude-from-classmap only affects Composer's classmap (in a psr-4 root, Composer still autoloads the classes), so only the patterns
     * that name a directory of tests, fixtures or dependencies are applied.
     */
    public function testExcludeFromClassmapInPsr4Root(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['autoload' => [
                'psr-4' => ['App\\' => 'src/'],
                'exclude-from-classmap' => ['src/Legacy/', 'src/Module/Tests/', 'src/ThirdParty/'],
            ]]),
            'src/App.php' => "<?php\n",
            // (A bundled copy of another project, with its own namespace: excluded as composer.json says)
            'src/ThirdParty/Kint/Kint.php' => "<?php\nnamespace Kint;\nclass Kint {}\n",
            'src/Legacy/Old.php' => "<?php\n",
            'src/Module/Tests/Helper.php' => "<?php\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([])),
        ]);
        [$settings] = $this->runInit($root);
        $this->assertSame(
            ['src/App.php', 'src/Legacy/Old.php'],
            self::parsedAmong($settings, ['src/App.php', 'src/Legacy/Old.php', 'src/Module/Tests/Helper.php', 'src/ThirdParty/Kint/Kint.php'])
        );
    }

    /**
     * Patterns of exclude-from-classmap that name files are not applied (`/src/Legacy.php`, `src/Old*.php`, `src/*Test.php`, also in a
     * directory of dependencies): such a file may be autoloaded through psr-4 anyway.
     */
    public function testFileLevelExcludeFromClassmapInPsr4Root(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['autoload' => [
                'psr-4' => ['App\\' => 'src/'],
                'exclude-from-classmap' => ['/src/Legacy.php', 'src/Old*.php', 'src/*Test.php', 'src/ThirdParty/Kint/Kint.php'],
            ]]),
            'src/App.php' => "<?php\n",
            'src/Legacy.php' => "<?php\nnamespace App;\nclass Legacy {}\n",
            'src/OldThing.php' => "<?php\nnamespace App;\nclass OldThing {}\n",
            'src/AppTest.php' => "<?php\n",
            'src/ThirdParty/Kint/Kint.php' => "<?php\nnamespace Kint;\nclass Kint {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([])),
        ]);
        [$settings] = $this->runInit($root);
        $paths = ['src/App.php', 'src/Legacy.php', 'src/OldThing.php', 'src/AppTest.php', 'src/ThirdParty/Kint/Kint.php'];
        $this->assertSame($paths, self::parsedAmong($settings, $paths));
    }

    /**
     * No pattern that --init generates excludes a directory or file that non-dev autoload maps (or a file that autoload.files includes):
     * test-directory names, path lists, exclude-from-classmap, templates, bootstrap/cache and the tests of nested vendor directories.
     */
    public function testExcludeFileRegexNeverExcludesAutoloadedPaths(): void
    {
        $tree = [
            'composer.json' => self::json([
                'require' => ['laravel/framework' => '*'],
                'autoload' => [
                    'psr-4' => [
                        'App\\' => 'app/',
                        'Support\\' => 'tests/Support/',
                        'Spec\\' => 'lib/spec/src/',
                        'Cache\\' => 'bootstrap/cache/classes/',
                        'Bundled\\' => 'modules/m/vendor/acme/lib/tests/',
                    ],
                    'classmap' => ['templates/', 'lib/Fixtures/Legacy.php'],
                    'files' => ['app/Tests/helpers.php', 'views/page.tpl.php'],
                    'exclude-from-classmap' => ['**/Tests/', 'templates/', 'lib/Fixtures/'],
                ],
                'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'app/Tests/', 'Unit\\' => 'tests/Unit/']],
            ]),
            'app/Probe.php' => "<?php\n",
            'app/Tests/helpers.php' => "<?php\n",
            'app/Tests/AppTest.php' => "<?php\n",
            'tests/Support/Probe.php' => "<?php\n",
            'tests/Unit/UnitTest.php' => "<?php\n",
            'lib/spec/src/Probe.php' => "<?php\n",
            'lib/spec/LibSpec.php' => "<?php\n",
            'lib/Fixtures/Legacy.php' => "<?php\n",
            'bootstrap/app.php' => "<?php\n",
            'bootstrap/cache/packages.php' => "<?php\nreturn [];\n",
            'bootstrap/cache/classes/Probe.php' => "<?php\n",
            'templates/Probe.php' => "<?php\n",
            'views/page.tpl.php' => "<?php\n",
            'views/other.tpl.php' => "<?php\n",
            'modules/m/m.php' => "<?php\n",
            'modules/m/vendor/autoload.php' => "<?php\n",
            'modules/m/vendor/composer/installed.json' => "{}\n",
            'modules/m/vendor/acme/lib/tests/Probe.php' => "<?php\n",
            'modules/m/vendor/acme/other/tests/OtherTest.php' => "<?php\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([])),
        ];
        $root = $this->createTemporaryFileTree($tree);
        [$settings, $output] = $this->runInit($root);
        $protected = [
            'app/Probe.php', 'app/Tests/helpers.php', 'tests/Support/Probe.php', 'lib/spec/src/Probe.php', 'lib/Fixtures/Legacy.php',
            'bootstrap/cache/classes/Probe.php', 'templates/Probe.php', 'views/page.tpl.php', 'modules/m/vendor/acme/lib/tests/Probe.php',
        ];
        $this->assertSame($protected, self::parsedAmong($settings, $protected), $output);
        // ... while the tests are still excluded. (A pattern that can't be narrowed is dropped: bootstrap/cache/ is mapped here.)
        $this->assertSame([], self::parsedAmong($settings, ['app/Tests/AppTest.php', 'tests/Unit/UnitTest.php', 'lib/spec/LibSpec.php']), $output);
        $this->assertStringContainsString("Not excluding Laravel's generated files (^bootstrap/cache/): it would exclude a directory that composer.json's autoload maps", $output);
        $this->assertSame(['app/Tests/helpers.php', 'lib/Fixtures/Legacy.php', 'views/page.tpl.php'], $settings['file_list']);
    }

    /**
     * Paths are normalized to `/` without `.` and `..`, keeping the prefixes of Windows paths (drives, UNC shares, long paths).
     *
     * @dataProvider normalizeAbsolutePathProvider
     */
    public function testNormalizeAbsolutePath(string $expected, string $path): void
    {
        $this->assertSame($expected, InstalledPackages::normalizeAbsolutePath($path));
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function normalizeAbsolutePathProvider(): array
    {
        return [
            'unix' => ['/a/c', '/a/b/../c/./'],
            'unix root' => ['/', '/'],
            'unix .. above the root' => ['/a', '/../a'],
            'repeated slashes' => ['/a/b', '/a//b///'],
            'drive with backslashes' => ['C:/a/c', 'C:\\a\\b\\..\\c'],
            'drive with slashes' => ['C:/a/b', 'C:/a/b'],
            'lowercase drive' => ['c:/a', 'c:\\a\\'],
            'drive root' => ['C:/', 'C:\\'],
            '.. above a drive root' => ['C:/a', 'C:\\..\\a'],
            'drive-relative path (unchanged)' => ['C:a/b', 'C:a\\b'],
            'UNC' => ['//server/share/project', '\\\\server\\share\\project'],
            'UNC with a trailing separator' => ['//server/share/project', '\\\\server\\share\\project\\'],
            '.. in a UNC path' => ['//server/share/b', '\\\\server\\share\\a\\..\\b'],
            '.. above a UNC share' => ['//server/share/x', '\\\\server\\share\\..\\..\\x'],
            'UNC with slashes' => ['//server/share/project', '//server/share/project'],
            'UNC share' => ['//server/share', '\\\\server\\share\\'],
            'long path drive root' => ['//?/C:/', '\\\\?\\C:\\'],
            'long path' => ['//?/C:/a/c', '\\\\?\\C:\\a\\b\\..\\c'],
            'long UNC path' => ['//?/UNC/server/share/a', '\\\\?\\UNC\\server\\share\\a'],
            'relative' => ['a/c', 'a/b/../c'],
            'relative ..' => ['../a', '../a'],
        ];
    }

    /**
     * @return array<string,array{0:array<string,mixed>,1:array<string,mixed>}>
     */
    public static function rootCoveredProvider(): array
    {
        return [
            'classmap .' => [['classmap' => ['.']], []],
            'psr-4 ""' => [['psr-4' => ['App\\' => '']], []],
            'psr-4 "."' => [['psr-4' => ['App\\' => '.']], []],
            '--init-analyze-dir .' => [[], ['init-analyze-dir' => '.']],
            // (The root file is also listed in autoload.files: scanned once)
            'classmap . and files' => [['classmap' => ['.'], 'files' => ['bootstrap.php']], []],
        ];
    }

    /**
     * The files that a package's autoload.files include are followed recursively inside the package (loader.php → bootstrap.php →
     * functions.php), without looping on cycles and without leaving the package.
     */
    public function testVendorFilesAreFollowedRecursively(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['require' => ['acme/fns' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'acme/fns', 'install-path' => '../acme/fns', 'autoload' => ['files' => ['loader.php']]],
            ])),
            'vendor/acme/fns/loader.php' => "<?php\nrequire_once __DIR__ . '/lib/bootstrap.php';\nrequire_once __DIR__ . '/vendor/autoload.php';\n",
            'vendor/acme/fns/vendor/autoload.php' => "<?php\n",
            'vendor/acme/fns/lib/bootstrap.php' => "<?php\nrequire_once __DIR__ . '/functions.php';\nrequire_once __DIR__ . '/../../other/x.php';\n",
            'vendor/acme/fns/lib/functions.php' => "<?php\nrequire_once __DIR__ . '/../loader.php';\nfunction acme() {}\n",
            'vendor/acme/other/x.php' => "<?php\n",
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame([
            'vendor/acme/fns/lib/bootstrap.php',
            'vendor/acme/fns/lib/functions.php',
            'vendor/acme/fns/loader.php',
        ], $settings['file_list'], $output);
    }

    /**
     * A file that is kept in file_list although its directory is excluded (autoload.files in an exclude-from-classmap directory)
     * is scanned for the class_alias() calls it uses, once.
     */
    public function testForcedFilesAreScanned(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json([
                'autoload' => ['classmap' => ['src/'], 'files' => ['src/Fixtures/functions.php'], 'exclude-from-classmap' => ['src/Fixtures/']],
            ]),
            'src/App.php' => "<?php\n",
            'src/Fixtures/functions.php' => "<?php\nclass_alias('App\\\\App', 'OldApp');\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([])),
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['src/Fixtures/functions.php'], $settings['file_list'], $output);
        $this->assertTrue($settings['enable_class_alias_support']);
        $this->assertStringContainsString('Found 1 class_alias() call', $output);
    }

    /**
     * Pruning a huge package keeps every part that a parsed file refers to: the project's code, the packages that require the
     * huge package (a client method that returns a class of an unused-looking part), and the kept parts themselves, to a fixpoint
     * (a kept part that extends a class of another part). Namespace-relative names in namespaced files count.
     */
    public function testHugePackagePruningIsClosedUnderReferences(): void
    {
        $tree = [
            'composer.json' => self::json(['require' => ['huge/client' => '*', 'other/lib' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/Mail.php' => "<?php\nnamespace App;\nuse Huge\\Service\\Gmail\\Message;\nclass Mail { public function f() { return (new \\Huge\\Client())->list(); } }\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'huge/client', 'install-path' => '../huge/client', 'require' => ['huge/services' => '*'], 'autoload' => ['psr-4' => ['Huge\\' => 'src/']]],
                ['name' => 'huge/services', 'install-path' => '../huge/services', 'autoload' => ['psr-4' => ['Huge\\Service\\' => 'src']]],
                ['name' => 'other/lib', 'install-path' => '../other/lib', 'autoload' => ['psr-4' => ['Other\\' => 'src/']]],
            ])),
            // The client returns a class of Drive, and refers to Mail with a namespace-relative name
            'vendor/huge/client/src/Client.php' => "<?php\nnamespace Huge;\nclass Client {\n    public function list(): \\Huge\\Service\\Drive\\Result { return new Service\\Mail\\Box(); }\n}\n",
            // A package that does not require huge/services: its references don't count
            'vendor/other/lib/src/O.php' => "<?php\nnamespace Other;\nclass O { public function f(): \\Huge\\Service\\Other1\\X {} }\n",
        ];
        foreach (['Gmail', 'Calendar', 'Drive', 'Mail', 'Other1', 'Other2', 'Other3', 'Other4', 'Other5', 'Other6'] as $service) {
            $tree["vendor/huge/services/src/$service.php"] = "<?php\n";
            $tree["vendor/huge/services/src/$service/Model.php"] = "<?php\n";
        }
        // A kept part extends a class of another part
        $tree['vendor/huge/services/src/Gmail/Message.php'] = "<?php\nnamespace Huge\\Service\\Gmail;\nclass Message extends \\Huge\\Service\\Calendar\\Base {}\n";
        $root = $this->createTemporaryFileTree($tree);
        $old = ProjectScanner::$huge_package_files;
        ProjectScanner::$huge_package_files = 10;
        try {
            [$settings, $output] = $this->runInit($root);
        } finally {
            ProjectScanner::$huge_package_files = $old;
        }
        $huge_dirs = \array_values(\array_filter($settings['directory_list'], static fn(string $dir): bool => \str_starts_with($dir, 'vendor/huge/services/')));
        $this->assertSame([
            'vendor/huge/services/src/Calendar',
            'vendor/huge/services/src/Drive',
            'vendor/huge/services/src/Gmail',
            'vendor/huge/services/src/Mail',
        ], $huge_dirs, $output);
    }

    /**
     * The closure of the kept parts of a huge package resolves unqualified class names in namespaced files: `class Mail extends Base`
     * in `namespace Huge\Service;` keeps Base.php, and `extends Thing` with `use Huge\Service\Drive\Thing;` keeps Drive.
     */
    public function testHugePackagePruningResolvesUnqualifiedNames(): void
    {
        $tree = [
            'composer.json' => self::json(['require' => ['huge/client' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\nnamespace App;\nuse Huge\\Service\\Mail;\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'huge/client', 'install-path' => '../huge/client', 'require' => ['huge/services' => '*'], 'autoload' => ['psr-4' => ['Huge\\' => 'src/']]],
                ['name' => 'huge/services', 'install-path' => '../huge/services', 'autoload' => ['psr-4' => ['Huge\\Service\\' => 'src']]],
            ])),
            'vendor/huge/client/src/Client.php' => "<?php\nnamespace Huge;\nclass Client {}\n",
            'vendor/huge/services/src/Mail.php' => "<?php\nnamespace Huge\\Service;\nclass Mail extends Base {}\n",
            'vendor/huge/services/src/Base.php' => "<?php\nnamespace Huge\\Service;\nuse Huge\\Service\\Drive\\Thing;\nabstract class Base extends Thing {}\n",
        ];
        foreach (['Drive', 'Other1', 'Other2', 'Other3', 'Other4', 'Other5', 'Other6'] as $service) {
            $tree["vendor/huge/services/src/$service.php"] = "<?php\n";
            $tree["vendor/huge/services/src/$service/Thing.php"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        $old = ProjectScanner::$huge_package_files;
        ProjectScanner::$huge_package_files = 10;
        try {
            [$settings, $output] = $this->runInit($root);
        } finally {
            ProjectScanner::$huge_package_files = $old;
        }
        $huge = \array_values(\array_filter(\array_merge($settings['directory_list'], $settings['file_list']), static fn(string $path): bool => \str_starts_with($path, 'vendor/huge/services/')));
        \sort($huge);
        $this->assertSame([
            'vendor/huge/services/src/Base.php',
            'vendor/huge/services/src/Drive',
            'vendor/huge/services/src/Drive.php',
            'vendor/huge/services/src/Mail.php',
        ], $huge, $output);
    }

    /**
     * Runs `phan --init` with a small threshold for huge packages, and returns the sorted entries of directory_list and file_list
     * in vendor/huge/services/, and the output.
     *
     * @param array<string,string> $tree
     * @return array{0:list<string>,1:string}
     */
    private function runInitWithHugePackage(array $tree): array
    {
        $root = $this->createTemporaryFileTree($tree);
        $old = ProjectScanner::$huge_package_files;
        ProjectScanner::$huge_package_files = 10;
        try {
            [$settings, $output] = $this->runInit($root);
        } finally {
            ProjectScanner::$huge_package_files = $old;
        }
        $huge = \array_values(\array_filter(\array_merge($settings['directory_list'], $settings['file_list']), static fn(string $path): bool => \str_starts_with($path, 'vendor/huge/services/')));
        \sort($huge);
        return [$huge, $output];
    }

    /**
     * The autoload.files of a huge package (and the files that they include) are parsed, so the parts that they refer to are kept:
     * `functions.php` declares `make_mail(): Mail` in `namespace Huge\Service;` and includes `more.php`, which uses Calendar.
     */
    public function testHugePackagePruningFollowsItsAutoloadFiles(): void
    {
        $tree = [
            'composer.json' => self::json(['require' => ['huge/client' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\nnamespace App;\nclass App {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'huge/client', 'install-path' => '../huge/client', 'require' => ['huge/services' => '*'], 'autoload' => ['psr-4' => ['Huge\\' => 'src/']]],
                ['name' => 'huge/services', 'install-path' => '../huge/services', 'autoload' => ['psr-4' => ['Huge\\Service\\' => 'src'], 'files' => ['functions.php']]],
            ])),
            'vendor/huge/client/src/Client.php' => "<?php\nnamespace Huge;\nclass Client {}\n",
            'vendor/huge/services/functions.php' => "<?php\nnamespace Huge\\Service;\nrequire_once __DIR__ . '/lib/more.php';\nfunction make_mail(): Mail { return new Mail(); }\n",
            'vendor/huge/services/lib/more.php' => "<?php\nnamespace Huge\\Service;\nfunction calendar(): Calendar\\Event {}\n",
        ];
        foreach (['Mail', 'Calendar', 'Other1', 'Other2', 'Other3', 'Other4', 'Other5', 'Other6'] as $service) {
            $tree["vendor/huge/services/src/$service.php"] = "<?php\n";
            $tree["vendor/huge/services/src/$service/Thing.php"] = "<?php\n";
        }
        [$huge, $output] = $this->runInitWithHugePackage($tree);
        $this->assertSame([
            'vendor/huge/services/functions.php',
            'vendor/huge/services/lib/more.php',
            'vendor/huge/services/src/Calendar',
            'vendor/huge/services/src/Calendar.php',
            'vendor/huge/services/src/Mail',
            'vendor/huge/services/src/Mail.php',
        ], $huge, $output);
    }

    /**
     * In the closure of the kept parts of a huge package, a `use` inside a class body uses a trait (resolved against the namespace
     * and the imports), it doesn't import a name. Closures' `use (...)` and comments refer to nothing; doc comments (which Phan reads)
     * resolve like code, and a string is a fully qualified name (`'Other5\Thing'` is not in `Huge\Service`). The attributes of a group
     * with arguments (`#[Metadata(), Other6\Flag([1, 2]), Marker]`) are class names, not calls of functions.
     */
    public function testHugePackagePruningKeepsUsedTraits(): void
    {
        $tree = [
            'composer.json' => self::json(['require' => ['huge/client' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\nnamespace App;\nuse Huge\\Service\\Mail;\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'huge/client', 'install-path' => '../huge/client', 'require' => ['huge/services' => '*'], 'autoload' => ['psr-4' => ['Huge\\' => 'src/']]],
                ['name' => 'huge/services', 'install-path' => '../huge/services', 'autoload' => ['psr-4' => ['Huge\\Service\\' => 'src']]],
            ])),
            'vendor/huge/client/src/Client.php' => "<?php\nnamespace Huge;\nclass Client {}\n",
            'vendor/huge/services/src/Mail.php' => <<<'PHP'
                <?php
                namespace Huge\Service;
                use Huge\Service\Drive as D;
                // Other1\Thing is mentioned in a comment
                #[Metadata(), Other6\Flag([1, 2]), Marker]
                class Mail {
                    use SharedTrait;
                    use D\Sync;
                    public function f() { $x = 1; return function () use ($x) { return $x; }; }
                    /** @return Other3\Thing|Calendar the doc comments count, Phan reads them */
                    public function g() { return ['Huge\Service\Other4\Thing', 'Other5\Thing']; }
                }
                PHP,
        ];
        foreach (['SharedTrait', 'Drive', 'Calendar', 'Metadata', 'Marker', 'Other1', 'Other2', 'Other3', 'Other4', 'Other5', 'Other6'] as $service) {
            $tree["vendor/huge/services/src/$service.php"] = "<?php\n";
            $tree["vendor/huge/services/src/$service/Thing.php"] = "<?php\n";
        }
        [$huge, $output] = $this->runInitWithHugePackage($tree);
        $this->assertSame([
            'vendor/huge/services/src/Calendar',
            'vendor/huge/services/src/Calendar.php',
            'vendor/huge/services/src/Drive',
            'vendor/huge/services/src/Drive.php',
            'vendor/huge/services/src/Mail.php',
            'vendor/huge/services/src/Marker',
            'vendor/huge/services/src/Marker.php',
            'vendor/huge/services/src/Metadata',
            'vendor/huge/services/src/Metadata.php',
            'vendor/huge/services/src/Other3',
            'vendor/huge/services/src/Other3.php',
            'vendor/huge/services/src/Other4',
            'vendor/huge/services/src/Other4.php',
            'vendor/huge/services/src/Other6',
            'vendor/huge/services/src/Other6.php',
            'vendor/huge/services/src/SharedTrait',
            'vendor/huge/services/src/SharedTrait.php',
        ], $huge, $output);
    }

    /**
     * If the walk of a package that requires a huge package stops at its limit of directory entries before it has collected all of its
     * PHP files (many other files come first), the scan is incomplete: all of the huge package is parsed.
     */
    public function testHugePackagePruningKeepsAllAfterAnIncompleteWalk(): void
    {
        $tree = [
            'composer.json' => self::json(['require' => ['huge/client' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\nnamespace App;\nclass App {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'huge/client', 'install-path' => '../huge/client', 'require' => ['huge/services' => '*'], 'autoload' => ['psr-4' => ['Huge\\' => 'src/']]],
                ['name' => 'huge/services', 'install-path' => '../huge/services', 'autoload' => ['psr-4' => ['Huge\\Service\\' => 'src']]],
            ])),
            'vendor/huge/client/src/Z.php' => "<?php\nnamespace Huge;\nclass Z { public function f(): Service\\Mail {} }\n",
        ];
        for ($i = 10; $i < 40; $i++) {
            $tree["vendor/huge/client/src/a$i.txt"] = "x\n";
        }
        foreach (['Mail', 'Other1', 'Other2', 'Other3', 'Other4', 'Other5', 'Other6'] as $service) {
            $tree["vendor/huge/services/src/$service.php"] = "<?php\n";
            $tree["vendor/huge/services/src/$service/Thing.php"] = "<?php\n";
        }
        $old = ProjectScanner::$max_huge_package_scanned_files;
        ProjectScanner::$max_huge_package_scanned_files = 10;
        try {
            [$huge, $output] = $this->runInitWithHugePackage($tree);
        } finally {
            ProjectScanner::$max_huge_package_scanned_files = $old;
        }
        $this->assertSame(['vendor/huge/services/src'], $huge, $output);
    }

    /**
     * The discovery of top-level directories uses the same rule for tests as everywhere: `tests`/`Tests` are tests by name,
     * `test` and `spec` only when they have files of tests (`spec/OpenApi.php` is production code).
     */
    public function testDiscoveryKeepsTestAndSpecWithoutTests(): void
    {
        $root = $this->createTemporaryFileTree([
            'index.php' => "<?php\n",
            'spec/OpenApi.php' => "<?php\nclass OpenApi {}\n",
            'test/Harness.php' => "<?php\nclass Harness {}\n",
            'tests/Helper.php' => "<?php\n",
            'lib/spec/FooSpec.php' => "<?php\n",
            'lib/Foo.php' => "<?php\n",
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['lib', 'spec', 'test'], $settings['directory_list'], $output);
        $this->assertSame([], self::parsedAmong($settings, ['lib/spec/FooSpec.php', 'tests/Helper.php']));
    }

    /**
     * The coverage of the autoload paths counts only what the config analyzes: tests and third-party code under an autoload root
     * don't count as covered production code.
     */
    public function testCoverageCountsOnlyAnalyzedCode(): void
    {
        $tree = [
            'composer.json' => self::json(['type' => 'project', 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\n",
            'src/lib/vendor/autoload.php' => "<?php\n",
        ];
        for ($i = 0; $i < 200; $i++) {
            $tree["src/tests/T{$i}Test.php"] = "<?php\n";
            $tree["src/lib/vendor/acme/x/F$i.php"] = "<?php\n";
        }
        for ($i = 0; $i < 60; $i++) {
            $tree["legacy/L$i.php"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['legacy', 'src'], $settings['directory_list'], $output);
        $this->assertStringContainsString('because the autoload paths of composer.json have only 1 of the 61 PHP files of the project', $output);
    }

    /**
     * Whether composer.json has usable autoload paths is decided from its autoload sections alone: a `bin` script (or a framework
     * directory) does not stop the discovery of the project's directories.
     */
    public function testNoAutoloadWithBinStillDiscovers(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['bin' => ['bin/tool']]),
            'bin/tool' => "#!/usr/bin/env php\n<?php\nrequire __DIR__ . '/../src/Tool.php';\n",
            'src/Tool.php' => "<?php\nclass Tool {}\n",
            'src/Other.php' => "<?php\nclass Other {}\n",
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['src'], $settings['directory_list'], $output);
        $this->assertSame(['bin/tool'], $settings['file_list']);
        $this->assertStringContainsString('because composer.json has no autoload paths', $output);
    }

    /**
     * Autoload roots outside the project directory (`"App\\": "../src/"`, as in a monorepo) are kept as relative `../` paths,
     * walked for tests, and the exclusion patterns match them as Phan sees them.
     */
    public function testAutoloadRootsOutsideTheProject(): void
    {
        $root = $this->createTemporaryFileTree([
            'app/composer.json' => self::json([
                'require-dev' => ['acme/dev' => '*', 'acme/unused' => '*'],
                'autoload' => ['psr-4' => ['App\\' => '../src/', 'Local\\' => 'lib/'], 'files' => ['../shared/helpers.php']],
            ]),
            'app/lib/Local.php' => "<?php\n",
            'src/App.php' => "<?php\nnamespace App;\nuse Acme\\Dev\\Tool;\nclass App {}\n",
            'src/Tests/AppTest.php' => "<?php\n",
            'shared/helpers.php' => "<?php\nfunction helper() {}\n",
            'app/vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'acme/dev', 'install-path' => '../acme/dev', 'autoload' => ['psr-4' => ['Acme\\Dev\\' => 'src/']]],
                ['name' => 'acme/unused', 'install-path' => '../acme/unused', 'autoload' => ['psr-4' => ['Acme\\Unused\\' => 'src/']]],
            ])),
            'app/vendor/acme/dev/src/Tool.php' => "<?php\n",
            'app/vendor/acme/unused/src/X.php' => "<?php\n",
        ]);
        [$settings, $output] = $this->runInit("$root/app");
        $this->assertSame(['../src', 'lib', 'vendor/acme/dev/src', 'vendor/acme/unused/src'], $settings['directory_list'], $output);
        $this->assertSame(['../shared/helpers.php'], $settings['file_list']);
        $this->assertSame(['../src/App.php', 'lib/Local.php'], self::parsedAmong($settings, ['../src/App.php', '../src/Tests/AppTest.php', 'lib/Local.php']));
        $this->assertStringContainsString('First-party code (analyzed): 2 directories and 1 file with 3 PHP files', $output);
    }

    /**
     * A project with many PHP files gets 4 processes only if the pcntl extension (needed to fork) is loaded; the comment says that
     * processes needs pcntl.
     *
     * @dataProvider processesProvider
     */
    public function testProcessesNeedPcntl(bool $pcntl, int $expected, string $expected_comment): void
    {
        $tree = ['composer.json' => self::json(['autoload' => ['classmap' => ['src/']]])];
        for ($i = 0; $i < Initializer::MANY_FILES; $i++) {
            $tree["src/f$i.php"] = "<?php\n";
        }
        $root = $this->createTemporaryFileTree($tree);
        $old = Initializer::$pcntl_available;
        Initializer::$pcntl_available = $pcntl;
        try {
            [$settings, , $contents] = $this->runInit($root);
        } finally {
            Initializer::$pcntl_available = $old;
        }
        $this->assertSame($expected, $settings['processes']);
        $this->assertStringContainsString($expected_comment, $contents);
    }

    /**
     * @return array<string,array{0:bool,1:int,2:string}>
     */
    public static function processesProvider(): array
    {
        return [
            'pcntl' => [true, 4, 'More than 1 process needs the pcntl extension'],
            'no pcntl (e.g. Windows)' => [false, 1, 'but the pcntl extension that Phan needs to fork is not loaded'],
        ];
    }

    /**
     * Generates a small random project (deterministic for a seed): directories with numeric and test-like names, nested tests,
     * autoload psr-4/classmap/files/exclude-from-classmap (directory and file patterns)/autoload-dev, vendor packages of require and
     * require-dev (one loads a `.inc` file), sometimes a vendor directory outside of the project (`../vendor`), a classmap root with an
     * excluded directory of fixtures, a huge indirect package whose kept parts extend an unqualified sibling, use a trait and an attribute
     * and are used by its autoload.files, a vendor directory requested with --init-analyze-dir, packages installed outside of the vendor
     * directory (from a path repository, by composer/installers, of require-dev), and `classmap: ["."]` (which covers the vendor directory).
     *
     * @return array{tree:array<string,string>,project:string,opts:array<string,mixed>,parsed:list<string>,not_parsed:list<string>,tests:list<string>,not_analyzed:list<string>,analyzed:list<string>}
     * the tree (relative to the temporary directory), the project directory in it ('' or 'p'), the options of --init, and paths relative
     * to the project: the files that must be parsed (what autoload maps or loads, the packages, ...), those that must not, the test files,
     * and directories that must be excluded from analysis, or not
     */
    private static function generateTree(int $seed): array
    {
        \mt_srand($seed);
        $pick = /** @param list<string> $list */ static fn(array $list): string => $list[\mt_rand(0, \count($list) - 1)];
        $names = ['src', 'lib', 'app', '2025', '0', '007', 'spec', 'test', 'legacy', 'Module'];
        $external_vendor = \mt_rand(0, 3) === 0;
        $vendor = $external_vendor ? '../vendor' : 'vendor';
        $files = [];
        $dirs = [];
        for ($i = \mt_rand(2, 4); $i > 0; $i--) {
            $dir = $pick($names);
            if (\in_array($dir, $dirs, true)) {
                continue;
            }
            $dirs[] = $dir;
            $files["$dir/A$i.php"] = "<?php\nclass A{$i}_$seed {}\n";
            if (\mt_rand(0, 1)) {
                $files["$dir/" . $pick(['Sub', '1', 'Fixtures']) . "/B$i.php"] = "<?php\n";
            }
            if (\mt_rand(0, 1)) {
                $files["$dir/" . $pick(['Tests', 'tests', 'Module/Tests']) . "/C{$i}Test.php"] = "<?php\n";
            }
        }
        $parsed = [];
        $not_parsed = [];
        $autoload = [];
        $autoload_dirs = \array_slice($dirs, 0, \mt_rand(1, \count($dirs)));
        foreach ($autoload_dirs as $i => $dir) {
            $autoload['psr-4']["N$i\\"] = "$dir/";
        }
        if (\mt_rand(0, 2) === 0) {
            // A mapped directory below a directory named like tests
            $files['shared/Tests/src/S.php'] = "<?php\n";
            $autoload['psr-4']['Shared\\'] = 'shared/Tests/src/';
        }
        if (\mt_rand(0, 1)) {
            $files['helpers/functions.php'] = "<?php\nrequire_once __DIR__ . '/more.php';\n";
            $files['helpers/more.php'] = "<?php\n";
            $autoload['files'] = ['helpers/functions.php'];
            $parsed[] = 'helpers/functions.php';
            $parsed[] = 'helpers/more.php';
        }
        if (\mt_rand(0, 1)) {
            // Directory and file patterns, also of files in a psr-4 root (which Composer still autoloads)
            $autoload['exclude-from-classmap'][] = $pick(['**/Tests/', $dirs[0] . '/Sub/', 'helpers/', $dirs[0] . '/A*.php', '/' . $dirs[0] . '/A1.php']);
        }
        if (\mt_rand(0, 1)) {
            // A classmap root with an excluded directory of fixtures, and an excluded file pattern (which is not applied)
            $files['cm/Real.php'] = "<?php\nclass CmReal {}\n";
            $files['cm/Fixtures/X.php'] = "<?php\nclass CmFixture {}\n";
            $files['cm/XTest.php'] = "<?php\nclass XTest {}\n";
            $autoload['classmap'] = ['cm/'];
            $autoload['exclude-from-classmap'][] = 'cm/Fixtures/';
            $autoload['exclude-from-classmap'][] = 'cm/*Test.php';
            $parsed[] = 'cm/Real.php';
            $parsed[] = 'cm/XTest.php';
            $not_parsed[] = 'cm/Fixtures/X.php';
        }
        $not_analyzed = [];
        $analyzed = [];
        $classmap_root = !$external_vendor && \mt_rand(0, 4) === 0;
        if ($classmap_root) {
            // Covers the vendor directory: all of it is parsed
            $autoload['classmap'] = \array_merge($autoload['classmap'] ?? [], ['.']);
        }
        $require = ['acme/lib' => '*'];
        $require_dev = ['acme/dev' => '*'];
        // (acme/lib also loads a file with an extension that Phan doesn't parse in directories)
        $packages = [
            ['name' => 'acme/lib', 'install-path' => '../acme/lib', 'autoload' => ['psr-4' => ['Acme\\Lib\\' => 'src/'], 'files' => ['src/functions.inc']]],
            ['name' => 'acme/dev', 'install-path' => '../acme/dev', 'autoload' => ['psr-4' => ['Acme\\Dev\\' => 'src/']]],
        ];
        $files["$vendor/acme/lib/src/functions.inc"] = "<?php\nfunction acme_lib() {}\n";
        $parsed[] = "$vendor/acme/lib/src/functions.inc";
        if (!$external_vendor && \mt_rand(0, 1)) {
            // Packages installed in the project outside of vendor/: from a path repository (first-party), by composer/installers
            // (third-party: parsed, not analyzed), also of require-dev
            $require['acme/local'] = '*';
            $require['acme/module'] = '*';
            $require_dev['acme/devmod'] = '*';
            $packages[] = ['name' => 'acme/local', 'install-path' => '../../packages/local', 'dist' => ['type' => 'path', 'url' => 'packages/local'],
                'autoload' => ['psr-4' => ['Acme\\Local\\' => 'src/']]];
            $packages[] = ['name' => 'acme/module', 'install-path' => '../../modules/contrib/module', 'dist' => ['type' => 'zip']];
            $packages[] = ['name' => 'acme/devmod', 'install-path' => '../../modules/contrib/devmod', 'dist' => ['type' => 'zip']];
            $files['packages/local/src/Local.php'] = "<?php\n";
            $files['modules/contrib/module/composer.json'] = self::json(['name' => 'acme/module']);
            $files['modules/contrib/module/src/Module.php'] = "<?php\n";
            $files['modules/contrib/devmod/composer.json'] = self::json(['name' => 'acme/devmod']);
            $files['modules/contrib/devmod/src/DevMod.php'] = "<?php\n";
            $parsed[] = 'packages/local/src/Local.php';
            $parsed[] = 'modules/contrib/module/src/Module.php';
            $parsed[] = 'modules/contrib/devmod/src/DevMod.php';
            $analyzed[] = 'packages/local/src';
            $not_analyzed[] = 'modules/contrib/module';
            $not_analyzed[] = 'modules/contrib/devmod';
        }
        $files["$vendor/acme/lib/src/L.php"] = "<?php\n";
        $files["$vendor/acme/lib/tests/LTest.php"] = "<?php\n";
        $files["$vendor/acme/dev/src/D.php"] = "<?php\n";
        $parsed[] = "$vendor/acme/lib/src/L.php";
        $parsed[] = "$vendor/acme/dev/src/D.php";
        if (\mt_rand(0, 1)) {
            // A huge package required indirectly: the part that the code uses, and the sibling that the part extends, are parsed
            $require['acme/client'] = '*';
            $packages[] = ['name' => 'acme/client', 'install-path' => '../acme/client', 'require' => ['acme/huge' => '*'], 'autoload' => ['psr-4' => ['Acme\\Client\\' => 'src/']]];
            $packages[] = ['name' => 'acme/huge', 'install-path' => '../acme/huge', 'autoload' => ['psr-4' => ['Huge\\Service\\' => 'src'], 'files' => ['functions.php']]];
            $files["$vendor/acme/client/src/Client.php"] = "<?php\n";
            $files[$autoload_dirs[0] . '/UsesHuge.php'] = "<?php\nnamespace N0;\nuse Huge\\Service\\Mail;\nclass UsesHuge {}\n";
            // A kept part extends an unqualified sibling and uses a trait; the autoload files (and a file they include) use other parts
            $files["$vendor/acme/huge/src/Mail.php"] = "<?php\nnamespace Huge\\Service;\n#[Meta()]\nclass Mail extends Base {\n    use Shared;\n}\n";
            $files["$vendor/acme/huge/src/Meta.php"] = "<?php\n";
            $files["$vendor/acme/huge/src/Base.php"] = "<?php\nnamespace Huge\\Service;\nabstract class Base {}\n";
            $files["$vendor/acme/huge/src/Shared.php"] = "<?php\nnamespace Huge\\Service;\ntrait Shared {}\n";
            $files["$vendor/acme/huge/functions.php"] = "<?php\nnamespace Huge\\Service;\nrequire_once __DIR__ . '/lib/more.php';\nfunction make(): Gmail { return new Gmail(); }\n";
            $files["$vendor/acme/huge/lib/more.php"] = "<?php\nnamespace Huge\\Service;\nfunction cal(): Calendar\\Event {}\n";
            $files["$vendor/acme/huge/src/Gmail.php"] = "<?php\n";
            $files["$vendor/acme/huge/src/Calendar/Event.php"] = "<?php\n";
            for ($i = 1; $i <= 10; $i++) {
                $files["$vendor/acme/huge/src/P$i.php"] = "<?php\n";
            }
            foreach (['src/Mail.php', 'src/Meta.php', 'src/Base.php', 'src/Shared.php', 'functions.php', 'lib/more.php', 'src/Gmail.php', 'src/Calendar/Event.php'] as $huge_file) {
                $parsed[] = "$vendor/acme/huge/$huge_file";
            }
            if (!$classmap_root) {
                // (With classmap ".", all of the vendor directory is parsed)
                $not_parsed[] = "$vendor/acme/huge/src/P1.php";
            }
        }
        $composer = ['autoload' => $autoload, 'require' => $require, 'require-dev' => $require_dev];
        if ($external_vendor) {
            $composer['config'] = ['vendor-dir' => '../vendor'];
        }
        if (\mt_rand(0, 1)) {
            $composer['autoload-dev'] = ['psr-4' => ['T\\' => $dirs[0] . '/Tests/']];
        }
        $files['composer.json'] = self::json($composer);
        $files["$vendor/composer/installed.json"] = self::json(self::installedJson($packages));
        $opts = [];
        if (\mt_rand(0, 4) === 0) {
            // A tests directory of a package, requested explicitly
            $opts['init-analyze-dir'] = "$vendor/acme/lib/tests";
            $parsed[] = "$vendor/acme/lib/tests/LTest.php";
        } else {
            $not_parsed[] = "$vendor/acme/lib/tests/LTest.php";
        }
        // The files that non-dev psr-4 maps (except the test directories below a mapped root, which --init excludes by design)
        foreach ($files as $path => $_) {
            $path = (string)$path;
            foreach ($autoload['psr-4'] as $dir) {
                if (\str_starts_with($path, $dir) && \str_ends_with($path, '.php') && !ProjectWalker::isTestFileName(\basename($path)) &&
                    !\preg_match('@(?:^|/)(?:Tests|tests)/@', \substr($path, \strlen($dir)))) {
                    $parsed[] = $path;
                }
            }
        }
        $tests = \array_values(\array_filter(\array_map('strval', \array_keys($files)), static fn(string $path): bool =>
            !\str_contains($path, 'vendor/') && ProjectWalker::isTestFileName(\basename($path)) && \str_contains($path, 'ests/')));
        $project = $external_vendor ? 'p' : '';
        $tree = [];
        foreach ($files as $path => $contents) {
            $path = (string)$path;
            $tree[\str_starts_with($path, '../') ? \substr($path, 3) : ($project === '' ? $path : "$project/$path")] = $contents;
        }
        $parsed = \array_values(\array_unique($parsed));
        \sort($parsed, \SORT_STRING);
        return ['tree' => $tree, 'project' => $project, 'opts' => $opts, 'parsed' => $parsed, 'not_parsed' => $not_parsed, 'tests' => $tests,
            'not_analyzed' => $not_analyzed, 'analyzed' => $analyzed];
    }

    /**
     * Invariants of the generated config, over generated projects (see generateTree()):
     *
     * - every PHP file that non-dev autoload maps or loads is parsed (except the test directories below a mapped root), and so are the
     *   installed packages, the used part of a huge package and what it uses, and a directory requested with --init-analyze-dir,
     * - the test files in tests/Tests directories (not mapped) are not parsed, nor the unused parts of a huge package, the tests of
     *   packages and a directory of fixtures that exclude-from-classmap excludes,
     * - every directory of directory_list has a PHP file that is parsed (no entry is wholly excluded by exclude_file_regex),
     * - every entry of file_list exists, and every third-party directory is inside a directory of directory_list,
     * - the packages installed by composer/installers are excluded from analysis, and those from path repositories are not,
     * - generating the config twice gives the same file,
     * - the config is valid (runInit() checks it), and names such as `0`, `007` and `2025` don't crash anything.
     *
     * @dataProvider generatedTreeProvider
     */
    public function testInvariantsOnGeneratedTrees(int $seed): void
    {
        $generated = self::generateTree($seed);
        $tree = $generated['tree'];
        $temporary = $this->createTemporaryFileTree($tree);
        $root = $generated['project'] === '' ? $temporary : "$temporary/{$generated['project']}";
        $old = ProjectScanner::$huge_package_files;
        ProjectScanner::$huge_package_files = 10;
        try {
            [$settings, $output, $first] = $this->runInit($root, $generated['opts']);
            [, , $second] = $this->runInit($root, $generated['opts'] + ['init-overwrite' => true]);
        } finally {
            ProjectScanner::$huge_package_files = $old;
        }
        // The PHP files, relative to the project
        $all_php = [];
        foreach ($tree as $path => $_) {
            $path = (string)$path;
            if (!\str_ends_with($path, '.php') && !\str_ends_with($path, '.inc')) {
                continue;
            }
            if ($generated['project'] === '') {
                $all_php[] = $path;
            } else {
                $all_php[] = \str_starts_with($path, $generated['project'] . '/') ? \substr($path, \strlen($generated['project']) + 1) : "../$path";
            }
        }

        $parsed = self::parsedAmong($settings, $all_php);
        $context = "seed $seed\n" . \json_encode($generated, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n$output";
        $this->assertSame([], \array_values(\array_diff($generated['parsed'], $parsed)), "not parsed: $context");
        $this->assertSame([], \array_values(\array_intersect($generated['not_parsed'], $parsed)), "parsed although it shouldn't be: $context");
        $this->assertSame([], \array_values(\array_intersect($generated['tests'], $parsed)), "tests that are parsed: $context");
        foreach ($settings['directory_list'] as $dir) {
            $in_dir = \array_filter($all_php, static fn(string $path): bool => $dir === '.' || \str_starts_with($path, "$dir/"));
            $this->assertNotSame([], \array_intersect($in_dir, $parsed), "directory_list entry $dir is wholly excluded: $context");
        }
        foreach ($settings['file_list'] as $file) {
            $this->assertFileExists("$root/$file", $context);
        }
        foreach ($settings['exclude_analysis_directory_list'] as $excluded) {
            $excluded = \rtrim($excluded, '/');
            if ($excluded === '.phan' || $excluded === 'vendor' || $excluded === '../vendor') {
                continue;
            }
            $covered = \array_filter($settings['directory_list'], static fn(string $dir): bool => $dir === '.' || $excluded === $dir || \str_starts_with($excluded, "$dir/"));
            $this->assertNotSame([], $covered, "third-party directory $excluded is not parsed: $context");
        }
        foreach ($generated['not_analyzed'] as $dir) {
            $this->assertContains("$dir/", $settings['exclude_analysis_directory_list'], "not excluded from analysis: $context");
        }
        foreach ($generated['analyzed'] as $dir) {
            foreach ($settings['exclude_analysis_directory_list'] as $excluded) {
                $this->assertFalse(\str_starts_with("$dir/", $excluded), "$dir is excluded from analysis by $excluded: $context");
            }
        }
        $this->assertSame($first, $second, $context);
    }

    /**
     * @return array<string,array{0:int}>
     */
    public static function generatedTreeProvider(): array
    {
        $result = [];
        for ($seed = 1; $seed <= 60; $seed++) {
            $result["seed $seed"] = [$seed];
        }
        return $result;
    }

    /**
     * Directory, file and package names that are numeric strings ('2025', '1') become int keys of PHP arrays;
     * --init must not crash or lose them.
     */
    public function testNumericNames(): void
    {
        // Without composer.json: discovered top-level directories
        $root = $this->createTemporaryFileTree([
            '2025/report.php' => "<?php\nfunction report() {}\n",
            '1/a.php' => "<?php\n",
            '1/tests/ATest.php' => "<?php\n",
            '007/b.php' => "<?php\n",
            '42.php' => "<?php\n",
        ]);
        [$settings] = $this->runInit($root);
        $this->assertSame(['007', '1', '2025'], $settings['directory_list']);
        $this->assertSame(['42.php'], $settings['file_list']);

        // With composer.json: autoload directories, a classmap file and a bin script with numeric names, and a package named '2025'
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json([
                'require' => ['2025' => '*', '9/9' => '*'],
                'require-dev' => ['dev/tool' => '*'],
                'autoload' => ['psr-4' => ['App\\' => '2025/'], 'classmap' => ['3'], 'files' => ['2025/helpers.php']],
                'autoload-dev' => ['psr-4' => ['Tests\\' => '2025/tests/']],
                'bin' => ['7'],
            ]),
            '2025/App.php' => "<?php\nnamespace App;\nuse Dev\\Tool\\X;\nclass App {}\n",
            '2025/helpers.php' => "<?php\nrequire __DIR__ . '/1.php';\n",
            '2025/1.php' => "<?php\n",
            '2025/tests/AppTest.php' => "<?php\n",
            '2025/0/tpl.tpl.php' => "<?php\n",
            '3' => "<?php\nclass Three {}\n",
            '7' => "#!/usr/bin/env php\n<?php\necho 7;\nexit(0);\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => '2025', 'install-path' => '../2025', 'autoload' => ['psr-4' => ['N\\' => 'src/']]],
                ['name' => '9/9', 'install-path' => '../9/9', 'autoload' => ['psr-4' => ['Nine\\' => '1/']]],
                ['name' => 'dev/tool', 'install-path' => '../dev/tool', 'autoload' => ['psr-4' => ['Dev\\Tool\\' => '0/']]],
            ])),
            'vendor/2025/src/N.php' => "<?php\n",
            'vendor/9/9/1/Nine.php' => "<?php\n",
            'vendor/dev/tool/0/X.php' => "<?php\n",
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['2025', 'vendor/2025/src', 'vendor/9/9/1', 'vendor/dev/tool/0'], $settings['directory_list'], $output);
        $this->assertSame(['3', '7'], $settings['file_list']);
        $this->assertSame([], self::parsedAmong($settings, ['2025/tests/AppTest.php', '2025/0/tpl.tpl.php']));
    }

    /**
     * A vendor directory outside of the project (`config.vendor-dir` `../vendor`) is used: its packages are listed as `../vendor/...`,
     * excluded from analysis, and their tests are excluded.
     */
    public function testVendorDirectoryOutsideTheProject(): void
    {
        $root = $this->createTemporaryFileTree([
            'app/composer.json' => self::json([
                'require' => ['acme/lib' => '*'],
                'require-dev' => ['acme/dev' => '*'],
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
                'config' => ['vendor-dir' => '../vendor'],
            ]),
            'app/src/App.php' => "<?php\nnamespace App;\nclass App {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'acme/lib', 'install-path' => '../acme/lib', 'autoload' => ['psr-4' => ['Acme\\Lib\\' => 'src/'], 'files' => ['functions.php']]],
                ['name' => 'acme/dev', 'install-path' => '../acme/dev', 'autoload' => ['psr-4' => ['Acme\\Dev\\' => 'src/']]],
            ])),
            'vendor/composer/InstalledVersions.php' => "<?php\nnamespace Composer;\nclass InstalledVersions {}\n",
            'vendor/acme/lib/src/L.php' => "<?php\n",
            'vendor/acme/lib/src/tests/LTest.php' => "<?php\n",
            'vendor/acme/lib/functions.php' => "<?php\n",
            'vendor/acme/dev/src/D.php' => "<?php\n",
        ]);
        [$settings, $output] = $this->runInit("$root/app");
        $this->assertSame(['../vendor/acme/dev/src', '../vendor/acme/lib/src', 'src'], $settings['directory_list'], $output);
        $this->assertSame(['../vendor/acme/lib/functions.php', '../vendor/composer/InstalledVersions.php'], $settings['file_list']);
        $this->assertSame(['../vendor/', '.phan/'], $settings['exclude_analysis_directory_list']);
        $this->assertSame(
            ['../vendor/acme/lib/src/L.php'],
            self::parsedAmong($settings, ['../vendor/acme/lib/src/L.php', '../vendor/acme/lib/src/tests/LTest.php'])
        );
    }

    /**
     * Composer's vendor/composer/ClassLoader.php (Composer\Autoload\ClassLoader, which vendor/autoload.php returns) is parsed like
     * InstalledVersions.php when it exists, and the other files of vendor/composer are not.
     *
     * @dataProvider composerClassFilesProvider
     * @param list<string> $composer_files the files in vendor/composer besides installed.json
     * @param list<string> $expected_file_list
     */
    public function testComposerClassFilesAreParsed(array $composer_files, array $expected_file_list): void
    {
        $tree = [
            'composer.json' => self::json(['require' => ['acme/lib' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\nnamespace App;\nclass App {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'acme/lib', 'install-path' => '../acme/lib', 'autoload' => ['psr-4' => ['Acme\\Lib\\' => 'src/']]],
            ])),
            'vendor/acme/lib/src/L.php' => "<?php\n",
        ];
        foreach ($composer_files as $file) {
            $tree["vendor/composer/$file"] = "<?php\n";
        }
        [$settings, $output] = $this->runInit($this->createTemporaryFileTree($tree));
        $this->assertSame($expected_file_list, $settings['file_list'], $output);
        $this->assertSame(['vendor/', '.phan/'], $settings['exclude_analysis_directory_list']);
    }

    /** @return array<string,array{0:list<string>,1:list<string>}> */
    public static function composerClassFilesProvider(): array
    {
        $other_files = ['autoload_real.php', 'autoload_static.php', 'platform_check.php'];
        return [
            'ClassLoader.php and InstalledVersions.php' => [
                \array_merge(['ClassLoader.php', 'InstalledVersions.php'], $other_files),
                ['vendor/composer/ClassLoader.php', 'vendor/composer/InstalledVersions.php'],
            ],
            'only InstalledVersions.php' => [\array_merge(['InstalledVersions.php'], $other_files), ['vendor/composer/InstalledVersions.php']],
            'only ClassLoader.php' => [\array_merge(['ClassLoader.php'], $other_files), ['vendor/composer/ClassLoader.php']],
            'neither' => [$other_files, []],
        ];
    }

    /**
     * A directory that --init-analyze-dir requests is never excluded, also when it is the tests directory of a package
     * (the vendor tests pattern is dropped, not replaced by the same pattern).
     *
     * @dataProvider requestedVendorTestsProvider
     * @param array<string,string> $extra_tree
     */
    public function testRequestedVendorTestsDirectoryIsNotExcluded(array $extra_tree): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['require' => ['acme/lib' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\n",
            'vendor/acme/lib/tests/LibTest.php' => "<?php\n",
            'vendor/acme/lib/src/Lib.php' => "<?php\n",
        ] + $extra_tree);
        [$settings, $output] = $this->runInit($root, ['init-analyze-dir' => 'vendor/acme/lib/tests']);
        $this->assertSame(['vendor/acme/lib/tests/LibTest.php'], self::parsedAmong($settings, ['vendor/acme/lib/tests/LibTest.php']), $output);
    }

    /**
     * @return array<string,array{0:array<string,string>}>
     */
    public static function requestedVendorTestsProvider(): array
    {
        return [
            'with installed.json' => [[
                'vendor/composer/installed.json' => self::json(self::installedJson([
                    ['name' => 'acme/lib', 'install-path' => '../acme/lib', 'autoload' => ['psr-4' => ['Acme\\' => 'src/']]],
                ])),
            ]],
            'without installed.json' => [['vendor/acme/lib/composer.json' => self::json(['autoload' => ['psr-4' => ['Acme\\' => 'src/']]])]],
        ];
    }

    /**
     * A package that is installed in the project outside of the vendor directory is first-party code only if it comes from a path
     * repository (dist or source type `path`, or a symlink). A package that composer/installers puts elsewhere (drupal/token in
     * `web/modules/contrib/token`) is third-party code: parsed, not analyzed, and its vendor prefix is not the project's own
     * (`web/modules/custom/mine`, named drupal/mine, stays first-party). A dev-only one (drupal/devel) is handled the same way.
     *
     * @param array<string,string> $opts
     * @param list<string> $expected_dirs
     * @param list<string> $expected_excluded
     * @dataProvider customInstallPathsProvider
     */
    public function testCustomInstallPathsAreThirdParty(array $opts, array $expected_dirs, array $expected_excluded): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json([
                'name' => 'me/site',
                'require' => ['me/module' => '*', 'drupal/token' => '*', 'composer/installers' => '*'],
                'require-dev' => ['drupal/devel' => '*'],
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
            ]),
            'src/App.php' => "<?php\nnamespace App;\nclass App {}\n",
            'packages/module/composer.json' => self::json(['name' => 'me/module']),
            'packages/module/src/M.php' => "<?php\nnamespace Me\\Module;\nclass M {}\n",
            'web/index.php' => "<?php\n",
            'web/modules/contrib/token/composer.json' => self::json(['name' => 'drupal/token']),
            'web/modules/contrib/token/src/Token.php' => "<?php\nnamespace Drupal\\token;\nclass Token {}\n",
            'web/modules/contrib/devel/composer.json' => self::json(['name' => 'drupal/devel']),
            'web/modules/contrib/devel/src/Devel.php' => "<?php\nnamespace Drupal\\devel;\nclass Devel {}\n",
            'web/modules/custom/mine/composer.json' => self::json(['name' => 'drupal/mine']),
            'web/modules/custom/mine/src/Mine.php' => "<?php\nnamespace Drupal\\mine;\nclass Mine {}\n",
            'vendor/composer/installed.json' => self::json(['packages' => [
                ['name' => 'me/module', 'install-path' => '../../packages/module', 'dist' => ['type' => 'path', 'url' => 'packages/module'],
                    'autoload' => ['psr-4' => ['Me\\Module\\' => 'src/']]],
                ['name' => 'drupal/token', 'type' => 'drupal-module', 'install-path' => '../../web/modules/contrib/token', 'dist' => ['type' => 'zip']],
                ['name' => 'drupal/devel', 'type' => 'drupal-module', 'install-path' => '../../web/modules/contrib/devel', 'dist' => ['type' => 'zip']],
                ['name' => 'composer/installers', 'install-path' => './installers', 'autoload' => ['psr-4' => ['Composer\\Installers\\' => 'src/']]],
            ], 'dev' => true, 'dev-package-names' => ['drupal/devel']]),
            'vendor/composer/installers/src/Installer.php' => "<?php\n",
        ]);
        [$settings, $output] = $this->runInit($root, $opts);
        $this->assertSame($expected_dirs, $settings['directory_list'], $output);
        $this->assertSame($expected_excluded, $settings['exclude_analysis_directory_list'], $output);
    }

    /**
     * An autoload file with an extension that Phan doesn't parse in directories (`src/functions.inc` of a package that maps `src/`)
     * stays in file_list, where Phan parses it whatever its extension. (A first-party `.inc` file adds `inc` to analyzed_file_extensions.)
     */
    public function testAutoloadFilesWithOtherExtensionsStayInFileList(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['require' => ['acme/lib' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\nnamespace App;\nclass App {}\n",
            'vendor/composer/installed.json' => self::json(self::installedJson([
                ['name' => 'acme/lib', 'install-path' => '../acme/lib', 'autoload' => ['psr-4' => ['Acme\\' => 'src/'], 'files' => ['src/functions.inc', 'src/more.php']]],
            ])),
            'vendor/acme/lib/src/Lib.php' => "<?php\n",
            'vendor/acme/lib/src/functions.inc' => "<?php\nfunction acme() {}\n",
            'vendor/acme/lib/src/more.php' => "<?php\nfunction more() {}\n",
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['src', 'vendor/acme/lib/src'], $settings['directory_list'], $output);
        $this->assertSame(['vendor/acme/lib/src/functions.inc'], $settings['file_list'], $output);
        $this->assertSame(['php'], $settings['analyzed_file_extensions'], $output);
    }

    /**
     * A require-dev package installed outside of vendor/ (`plugins/acme-dev`) is parsed and excluded from analysis.
     */
    public function testUsedDevPackageWithCustomInstallPath(): void
    {
        $root = $this->createTemporaryFileTree([
            'composer.json' => self::json(['require-dev' => ['acme/dev' => '*'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
            'src/App.php' => "<?php\nnamespace App;\nuse Acme\\Dev\\Tool;\nclass App {}\n",
            'plugins/acme-dev/src/Tool.php' => "<?php\nnamespace Acme\\Dev;\nclass Tool {}\n",
            'vendor/composer/installed.json' => self::json(['packages' => [
                ['name' => 'acme/dev', 'install-path' => '../../plugins/acme-dev', 'dist' => ['type' => 'zip'], 'autoload' => ['psr-4' => ['Acme\\Dev\\' => 'src/']]],
            ], 'dev' => true, 'dev-package-names' => ['acme/dev']]),
        ]);
        [$settings, $output] = $this->runInit($root);
        $this->assertSame(['plugins/acme-dev', 'src'], $settings['directory_list'], $output);
        $this->assertSame(['vendor/', 'plugins/acme-dev/', '.phan/'], $settings['exclude_analysis_directory_list'], $output);
    }

    /**
     * @return array<string,array{0:array<string,string>,1:list<string>,2:list<string>}>
     */
    public static function customInstallPathsProvider(): array
    {
        return [
            'web is not analyzed' => [
                [],
                ['packages/module/src', 'src', 'vendor/composer/installers/src', 'web/modules/contrib/devel', 'web/modules/contrib/token'],
                ['vendor/', 'web/modules/contrib/devel/', 'web/modules/contrib/token/', '.phan/'],
            ],
            'web is analyzed' => [
                ['init-analyze-dir' => 'web'],
                ['packages/module/src', 'src', 'vendor/composer/installers/src', 'web'],
                ['vendor/', 'web/modules/contrib/devel/', 'web/modules/contrib/token/', '.phan/'],
            ],
        ];
    }
}
