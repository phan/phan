<?php

declare(strict_types=1);

namespace Phan\Config\Init;

use Phan\Library\Paths;
use Phan\Library\PHPFileFinder;
use Phan\Library\StaticIncludeResolver;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;

/**
 * Decides what `phan --init` puts into `directory_list`, `file_list`, `exclude_file_regex` and `exclude_analysis_directory_list`,
 * by reading composer.json, `vendor/composer/installed.json` and the directory tree of the project (it never runs project code).
 *
 * First-party code (parsed and analyzed):
 *
 * - the `autoload` paths of composer.json (`psr-4`, `psr-0`, `classmap` and `files`), and the files that a file of `autoload.files`
 *   includes with a path known without running it, or the directory of a `glob()` whose files it includes (StaticIncludeResolver),
 * - the `autoload` paths of the packages that are installed from a Composer path repository inside the project (e.g. drupal/core in `core/`),
 * - for a Laravel application, `config/`, `routes/`, `bootstrap/` (without `bootstrap/cache/`), `database/`, `artisan` and `public/index.php`;
 *   for a Symfony application, `config/`, `migrations/`, `public/index.php` and `bin/console`; and the PHP scripts of composer.json's `bin`,
 * - if composer.json has no usable `autoload` paths, or if they cover less than two thirds of the PHP files of the project
 *   (e.g. Moodle, Joomla, Drupal) and it is not a `library`, the top-level directories that have PHP files and the PHP files at the top level
 *   (see discoverTopLevel()).
 *
 * Third-party code (parsed, so that its classes and functions are known, but not analyzed):
 *
 * - the `autoload` paths of the installed packages that the project needs outside of development (the transitive closure of `require`
 *   through installed.json). The packages that only `require-dev` needs (PHPUnit, PHPStan, Rector, ...) are not parsed at all.
 *   Without installed.json, the packages that composer.json requires directly (in `require` and `require-dev`).
 * - directories inside first-party directories that are copies of other projects (see classifyThirdParty()).
 *
 * Tests (not parsed): see findTestDirectories().
 *
 * @internal
 */
final class ProjectScanner
{
    /** Top-level directories that hold generated files, caches or logs, which the discovery of directories doesn't add */
    public const GENERATED_DIRECTORY_NAMES = ['cache', 'log', 'logs', 'storage', 'temp', 'tmp', 'var'];

    /** Top-level directories with documentation, which the discovery of directories doesn't add */
    public const DOCUMENTATION_DIRECTORY_NAMES = ['doc', 'docs'];

    /**
     * Names of directories whose PHP files are mostly translations, templates and other resources (`resources/lang`, `language/en-GB`, ...):
     * they are not counted when deciding whether the autoload paths cover the project, and the discovery of directories doesn't add them.
     */
    public const NON_CODE_DIRECTORY_NAMES = ['i18n', 'lang', 'language', 'languages', 'locale', 'locales', 'resources', 'translations'];

    /** Names of directories of tests (that have files of tests, see ProjectWalker::isTestFileName()) */
    public const TEST_DIRECTORY_NAMES = ['Tests', 'spec', 'test', 'tests'];

    /** Names of directories that hold the copies of other projects */
    public const THIRD_PARTY_DIRECTORY_NAMES = ['3rdparty', 'third-party', 'third_party', 'thirdparty', 'ThirdParty'];

    /** Names (lowercase) of well-known PHP libraries that projects copy into their source trees (lib/tcpdf, libs/Smarty, ...) */
    public const KNOWN_LIBRARY_NAMES = [
        'adodb', 'ckeditor', 'dompdf', 'ezyang', 'fpdf', 'geshi', 'getid3', 'htmlpurifier', 'lessphp', 'mpdf', 'pclzip', 'pear',
        'phpexcel', 'phpmailer', 'phpqrcode', 'phpseclib', 'scssphp', 'simplepie', 'smarty', 'swiftmailer', 'tcpdf', 'tinymce', 'zend',
    ];

    /** Names of directories that hold libraries (lowercase only: `Tools` in a PSR-4 tree is a namespace), in which a directory with a license file and a README is a copy of another project */
    public const LIBRARY_DIRECTORY_NAMES = ['contrib', 'external', 'ext', 'lib', 'libraries', 'libs', 'tools'];

    /** The discovery of directories is used when the autoload paths cover less than this share of the PHP files of the project */
    public const MINIMUM_AUTOLOAD_COVERAGE = 2 / 3;

    /** ... and at least this many PHP files are not covered */
    public const MINIMUM_UNCOVERED_FILES = 50;

    /** The most files that are followed from the files of autoload.files */
    public const MAX_FOLLOWED_FILES = 200;

    /** @var string the absolute project directory, with `/` as the separator */
    private string $root;

    /** @var array<string,string> first-party directories (relative, with `/`, `.` for the project) => where they come from */
    public array $directories = [];

    /** @var array<string,string> first-party files => where they come from */
    public array $files = [];

    /** @var array<string,true> the directories that autoload (not autoload-dev) of the project or a path package maps explicitly */
    private array $autoload_directories = [];

    /** @var array<string,string> directories of autoload-dev (relative) => the autoload-dev section */
    private array $autoload_dev_paths = [];

    /**
     * @var array<string,string> regexes (without delimiters) of exclude_file_regex => a description.
     * (Read through getExcludePatterns(), after the last check of enforceProtectedPaths())
     */
    private array $exclude_patterns = [];

    /** @var array<string,string> third-party directories inside first-party directories (relative, with a trailing `/`) => why */
    public array $third_party = [];

    /** @var list<string> directories of vendor packages (parsed, not analyzed) */
    public array $vendor_directories = [];

    /** @var list<string> files of vendor packages */
    public array $vendor_files = [];

    /** @var ?string the vendor directory (relative, without a trailing `/`), if it exists */
    public ?string $vendor_dir = null;

    /** @var int the number of installed packages whose code is parsed */
    public int $package_count = 0;

    /** @var int of these, the packages required directly by composer.json */
    public int $direct_package_count = 0;

    /** @var list<string> the packages that only require-dev needs, but that the first-party code uses (and are parsed) */
    public array $dev_packages_used = [];

    /** @var int the number of installed packages that are left out because only require-dev needs them */
    public int $dev_package_count = 0;

    /** @var bool whether the packages came from installed.json */
    public bool $used_installed_json = false;

    /** @var list<string> test directories that are excluded (relative), or patterns describing them */
    public array $excluded_tests = [];

    /** @var list<string> lines to print (what was found) */
    public array $messages = [];

    /** @var ?string how the first-party directories were found, if not from composer.json */
    public ?string $discovery = null;

    /** @var array<string,int> other PHP file extensions found in the first-party directories */
    public array $other_extensions = [];

    /** @var int the number of first-party PHP files (not counting tests and third-party code) */
    public int $first_party_file_count = 0;

    /** @var list<string> frameworks that were detected */
    public array $frameworks = [];

    /** @var array<string,string> packages installed from a path repository inside the project => their directory */
    public array $path_packages = [];

    /**
     * @var array<string,array{0:string,1:bool}> packages that Composer installed inside the project outside of the vendor directory, not from
     * a path repository (e.g. by composer/installers: drupal/token in `web/modules/contrib/token`) => [their name, whether the project needs them
     * outside of development]: third-party code
     */
    public array $installed_third_party = [];

    /** @var list<mixed> the autoload sections of the path packages inside the project */
    private array $path_package_autoloads = [];

    /** @var ?array{0:string,1:string} [the name, the "php" requirement] of the first path package inside the project that requires a PHP version */
    public ?array $path_package_php_requirement = null;

    /** @var list<array{0:string,1:string}> [the relative directory of the package, a pattern of exclude-from-classmap] */
    private array $exclude_from_classmap = [];

    /** @var ?ProjectWalker the walk of the project's directories (null before scan()) */
    private ?ProjectWalker $walker = null;

    /**
     * @param string $cwd the project directory
     * @param array<string,mixed> $composer the contents of composer.json ([] if there is none)
     * @param bool $use_composer false for --init-no-composer or a project without composer.json
     * @param list<string> $extra_directories from --init-analyze-dir
     * @param list<string> $extra_files from --init-analyze-file
     */
    public function __construct(
        string $cwd,
        private readonly array $composer,
        private readonly bool $use_composer,
        private readonly array $extra_directories = [],
        private readonly array $extra_files = []
    ) {
        $this->root = InstalledPackages::normalizeAbsolutePath($cwd);
    }

    /**
     * Returns the vendor directory of composer.json (`config.vendor-dir`, by default `vendor`), relative to the project if it is in it.
     *
     * @param array<string,mixed> $composer
     */
    public static function getConfiguredVendorDirectory(array $composer): string
    {
        $vendor_dir = $composer['config']['vendor-dir'] ?? 'vendor';
        if (!is_string($vendor_dir) || \trim($vendor_dir, '/\\.') === '') {
            return 'vendor';
        }
        return $vendor_dir;
    }

    /**
     * Decides everything (see the class comment).
     */
    public function scan(): void
    {
        $installed = null;
        if ($this->use_composer) {
            $vendor_dir = self::getConfiguredVendorDirectory($this->composer);
            $vendor_absolute = InstalledPackages::normalizeAbsolutePath(Paths::isAbsolutePath($vendor_dir) ? $vendor_dir : $this->root . '/' . $vendor_dir);
            if (\is_dir($vendor_absolute)) {
                $this->vendor_absolute = $vendor_absolute;
                // (A vendor directory outside of the project, `config.vendor-dir` `../vendor`, is used as `../vendor`)
                $this->vendor_dir = $this->relativeAllowingOutside($vendor_absolute);
                $installed = InstalledPackages::load($vendor_absolute);
            }
            $this->addAutoload($this->composer['autoload'] ?? null, $this->root, 'autoload');
            $this->addAutoloadDev($this->composer['autoload-dev'] ?? null, $this->root);
            if ($installed) {
                $this->addPathPackages($installed);
            }
            $this->followAutoloadFiles();
            // (Decided before the framework directories and the bin scripts are added)
            $this->has_autoload_paths = count($this->directories) > 0 || count($this->files) > 0;
            $this->addFrameworkDirectories();
            $this->addBinaries();
        } elseif (!$this->use_composer && \is_dir($this->root . '/vendor')) {
            // A vendor directory without composer.json (or with --init-no-composer): code of somebody else.
            $this->third_party['vendor/'] = 'a vendor directory';
        }
        foreach ($this->extra_directories as $dir) {
            $this->directories[self::normalizeRelative($dir)] = '--init-analyze-dir';
        }
        foreach ($this->extra_files as $file) {
            $this->files[self::normalizeRelative($file)] = '--init-analyze-file';
        }

        $skipped = [];
        if ($this->vendor_dir !== null && $this->vendor_dir !== '.') {
            $skipped[$this->vendor_dir] = true;
        } elseif (isset($this->third_party['vendor/'])) {
            // (The files of the packages don't matter for what phan --init decides)
            $skipped['vendor'] = true;
        }
        \sort($this->outside_roots, \SORT_STRING);
        // (The directories of composer.json and --init-analyze-dir are entered even if they are symlinks, as Phan follows them)
        $this->walker = new ProjectWalker($this->root, $skipped, ProjectWalker::MAX_ENTRIES, $this->outside_roots, self::stringKeys($this->directories));
        $this->walker->walk();
        if ($this->walker->reached_limit) {
            $this->messages[] = 'Stopped looking at the files of the project after ' . ProjectWalker::MAX_ENTRIES . ' files and directories';
        }

        $this->classifyThirdParty();
        if (count($this->extra_directories) === 0) {
            $this->discoverDirectoriesIfNeeded();
        }
        // Keep the third-party directories in first-party directories, and those at the top level (which are parsed, not analyzed)
        // (and the packages installed outside of the vendor directory that the project needs, which are parsed like those in it)
        foreach ($this->third_party as $dir => $_) {
            $dir_without_slash = \rtrim($dir, '/');
            $installed_package = $this->installed_third_party[$dir_without_slash] ?? null;
            if ($installed_package !== null ? !$installed_package[1] && !$this->isCovered($dir_without_slash) :
                \str_contains($dir_without_slash, '/') && !$this->isCovered($dir_without_slash)) {
                unset($this->third_party[$dir]);
            }
        }
        if (isset($this->third_party['vendor/'])) {
            // (Without composer.json, or with --init-no-composer: all of vendor/ is parsed, but not its tests)
            $this->exclude_patterns['^vendor/.*/(tests?|Tests)/'] = 'the tests of the packages in vendor/';
        }
        foreach ($this->third_party as $dir => $reason) {
            if ($reason === 'a Composer vendor directory' && \str_contains(\rtrim($dir, '/'), '/')) {
                $this->exclude_patterns['/vendor/.*/(tests?|Tests)/'] = 'the tests of the Composer packages in the vendor directories inside the project\'s directories';
                break;
            }
        }
        $this->addExcludeFromClassmap();
        $this->findTestDirectories();
        $this->excludeTemplates();
        $this->enforceProtectedPaths();
        $this->countFirstPartyFiles();
        if ($installed) {
            $this->prepareGlobalClassSearch($installed);
        }
        // (Also counts the class_alias() calls)
        $this->scanFirstPartyCode();

        if ($this->vendor_dir !== null) {
            $this->addVendorPackages($installed);
        }
        if ($this->use_composer) {
            // The tests of the Composer packages, first (without the vendor directory, the pattern for `vendor/`)
            $this->exclude_patterns = [($this->getVendorTestsPattern() ?? '^vendor/.*/(tests?|Tests)/') => 'the tests of the Composer packages'] +
                $this->exclude_patterns;
        }
        // Every pattern goes through the same check once all of them are known (also those added after the scan of the first-party code)
        $this->enforceProtectedPaths();
    }

    /**
     * @return array<string,string> the regexes (without delimiters) of exclude_file_regex => a description, none of which excludes
     * a directory that autoload maps or --init-analyze-dir requests (see enforceProtectedPaths())
     */
    public function getExcludePatterns(): array
    {
        return $this->exclude_patterns;
    }

    /**
     * @return ?string the path relative to the project, with `/` (`.` for the project itself), or null if it is outside the project
     */
    public function relative(string $absolute): ?string
    {
        $path = InstalledPackages::normalizeAbsolutePath($absolute);
        if ($path === $this->root) {
            return '.';
        }
        $prefix = \rtrim($this->root, '/') . '/';
        if (str_starts_with($path, $prefix)) {
            return \substr($path, \strlen($prefix));
        }
        return null;
    }

    private function absolute(string $relative): string
    {
        if (Paths::isAbsolutePath($relative)) {
            return $relative;
        }
        return $relative === '.' ? $this->root : $this->root . '/' . $relative;
    }

    /**
     * Returns the path relative to the project, also for a path outside of it (`../src`), as Phan resolves the entries of
     * directory_list and file_list against the project. Returns the absolute path if there is no relative path (another drive or share).
     */
    public function relativeAllowingOutside(string $absolute): string
    {
        $relative = $this->relative($absolute);
        if ($relative !== null) {
            return $relative;
        }
        $path = InstalledPackages::normalizeAbsolutePath($absolute);
        $root_parts = \explode('/', \rtrim($this->root, '/'));
        $path_parts = \explode('/', $path);
        $common = 0;
        while ($common < count($root_parts) && $common < count($path_parts) &&
            ($root_parts[$common] === $path_parts[$common] || (\DIRECTORY_SEPARATOR === '\\' && \strcasecmp($root_parts[$common], $path_parts[$common]) === 0))) {
            $common++;
        }
        // (No component in common, or only the empty component before the leading `/` or of `//server`: no relative path)
        if ($common === 0 || ($common === 1 && $root_parts[0] === '') || \str_starts_with($this->root, '//')) {
            return $path;
        }
        return \str_repeat('../', count($root_parts) - $common) . \implode('/', \array_slice($path_parts, $common));
    }

    /** @var bool whether the autoload sections of composer.json (and of path packages) have paths that exist */
    private bool $has_autoload_paths = false;

    /** @var ?string the absolute vendor directory (normalized), if it exists */
    private ?string $vendor_absolute = null;

    /**
     * Returns the path of a file or directory of the vendor directory relative to the project, also when the vendor directory is outside
     * of the project (`../vendor/acme/lib`). Returns null for other paths outside of the project.
     */
    private function vendorRelative(string $absolute): ?string
    {
        $relative = $this->relative($absolute);
        if ($relative !== null || $this->vendor_absolute === null || $this->vendor_dir === null) {
            return $relative;
        }
        $path = InstalledPackages::normalizeAbsolutePath($absolute);
        if ($path === $this->vendor_absolute) {
            return $this->vendor_dir;
        }
        if (self::startsWithPath($path, $this->vendor_absolute . '/')) {
            return $this->vendor_dir . '/' . \substr($path, \strlen($this->vendor_absolute) + 1);
        }
        return null;
    }

    /**
     * Returns true if $path starts with $prefix (case-insensitively on Windows, whose file systems are)
     */
    private static function startsWithPath(string $path, string $prefix): bool
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            return \strncasecmp($path, $prefix, \strlen($prefix)) === 0;
        }
        return str_starts_with($path, $prefix);
    }

    /** @var list<string> autoload directories outside of the project (`../src`), which are walked too */
    private array $outside_roots = [];

    /**
     * Normalizes a relative path given on the command line: `/` as the separator, no leading `./` and no trailing `/`.
     */
    public static function normalizeRelative(string $path): string
    {
        $path = \str_replace('\\', '/', $path);
        $path = (string)\preg_replace('@^(?:\./+)+@', '', $path);
        $path = \rtrim($path, '/');
        return $path === '' ? '.' : $path;
    }

    /**
     * @param mixed $autoload the autoload section of a composer.json
     * @return list<array{0:string,1:string}> [absolute path, section] for the paths of psr-4, psr-0, classmap and files (that may not exist)
     */
    private static function autoloadPaths(mixed $autoload, string $base): array
    {
        if (!is_array($autoload)) {
            return [];
        }
        $result = [];
        foreach (['psr-4', 'psr-0', 'classmap', 'files'] as $section) {
            $entries = $autoload[$section] ?? null;
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $paths) {
                foreach (is_array($paths) ? $paths : [$paths] as $path) {
                    if (!is_string($path) || \str_contains($path, '*')) {
                        continue;
                    }
                    $absolute = Paths::isAbsolutePath($path) ? $path : $base . '/' . $path;
                    $result[] = [InstalledPackages::normalizeAbsolutePath($absolute), $section];
                }
            }
        }
        return $result;
    }

    /**
     * Adds the paths of an autoload section of the project or of a path package inside the project.
     */
    private function addAutoload(mixed $autoload, string $base, string $source): void
    {
        foreach (self::autoloadPaths($autoload, $base) as [$absolute, $section]) {
            $relative = $this->relative($absolute);
            if ($relative === null && $source === 'autoload' && \file_exists($absolute)) {
                // An autoload path of the project outside of its directory (`"App\\": "../src/"` in a monorepo): kept as `../src`
                $relative = $this->relativeAllowingOutside($absolute);
                // (Not a directory that contains the project, such as `..`: the project is walked anyway)
                if (\is_dir($absolute) && !in_array($relative, $this->outside_roots, true) && !\preg_match('@^(?:\.\./)*\.\.$@D', $relative)) {
                    $this->outside_roots[] = $relative;
                }
            }
            if ($relative === null || ($this->vendor_dir !== null && self::isInDirectory($relative, $this->vendor_dir))) {
                continue;
            }
            if (\is_dir($absolute)) {
                $this->directories[$relative] ??= "$source.$section";
                $this->autoload_directories[$relative] = true;
                if ($section === 'psr-4' || $section === 'psr-0') {
                    $this->psr_roots[$relative] = true;
                }
            } elseif (\is_file($absolute)) {
                $this->files[$relative] ??= "$source.$section";
            }
        }
        if (is_array($autoload) && is_array($autoload['exclude-from-classmap'] ?? null)) {
            $base_relative = $this->relative($base);
            foreach ($autoload['exclude-from-classmap'] as $pattern) {
                if (is_string($pattern) && $base_relative !== null) {
                    $this->exclude_from_classmap[] = [$base_relative, $pattern];
                }
            }
        }
    }

    private function addAutoloadDev(mixed $autoload, string $base): void
    {
        foreach (self::autoloadPaths($autoload, $base) as [$absolute, $section]) {
            $relative = $this->relative($absolute);
            if ($relative !== null && $relative !== '.' && \is_dir($absolute)) {
                $this->autoload_dev_paths[$relative] = "autoload-dev.$section";
            }
        }
    }

    /**
     * Adds the packages that are installed from a path repository inside the project but outside of the vendor directory
     * (e.g. drupal/core in `core/`, mautic/core-lib in `app/`): they are a part of the project.
     * The other packages installed there (by composer/installers, e.g. drupal/token in `web/modules/contrib/token`) are third-party code
     * (installed_third_party).
     */
    private function addPathPackages(InstalledPackages $installed): void
    {
        $needed = $installed->computeClosure(is_array($this->composer['require'] ?? null) ? $this->composer['require'] : []);
        foreach ($installed->getNames() as $name) {
            $install_path = $installed->getInstallPath($name);
            $relative = $this->relative($install_path);
            if ($relative === null || $relative === '.' || ($this->vendor_dir !== null && self::isInDirectory($relative, $this->vendor_dir)) ||
                $installed->isMetapackage($name)) {
                continue;
            }
            $package = $installed->getPackage($name);
            if (!self::isFromPathRepository($package, $install_path)) {
                if (\is_dir($install_path)) {
                    $this->installed_third_party[$relative] = [$name, isset($needed[$name])];
                }
                continue;
            }
            if (!isset($needed[$name])) {
                continue;
            }
            $this->addAutoload($package['autoload'] ?? null, $this->absolute($relative), "autoload of $name");
            $this->addAutoloadDev($package['autoload-dev'] ?? null, $this->absolute($relative));
            $this->path_packages[$name] = $relative;
            $this->path_package_autoloads[] = $package['autoload'] ?? null;
            $php = $package['require']['php'] ?? null;
            if (is_string($php) && $this->path_package_php_requirement === null) {
                $this->path_package_php_requirement = [$name, $php];
            }
        }
    }

    /**
     * Returns true if a package was installed from a path repository (`"dist": {"type": "path"}` or `"source": {"type": "path"}`
     * in installed.json, or installed as a symlink), so that it is a part of the project when it is in the project.
     *
     * @param array<string,mixed> $package the entry of installed.json
     */
    private static function isFromPathRepository(array $package, string $install_path): bool
    {
        foreach (['dist', 'source'] as $key) {
            $type = $package[$key]['type'] ?? null;
            if (is_string($type) && \strtolower($type) === 'path') {
                return true;
            }
        }
        return \is_link(\rtrim($install_path, '/'));
    }

    /**
     * Adds the files that the files of autoload.files include (as far as that is known without running them).
     */
    private function followAutoloadFiles(): void
    {
        $queue = [];
        foreach ($this->files as $file => $source) {
            $file = (string)$file;
            if (\str_ends_with($source, '.files')) {
                $queue[] = [$file, 0];
            }
        }
        $visited = [];
        $followed = 0;
        while (count($queue) > 0 && $followed < self::MAX_FOLLOWED_FILES) {
            [$file, $depth] = \array_shift($queue);
            if (isset($visited[$file])) {
                continue;
            }
            $visited[$file] = true;
            $followed++;
            $absolute = $this->absolute($file);
            $node = StaticIncludeResolver::parseFile($absolute, true);
            if (!$node) {
                continue;
            }
            [$included_files, $globs] = StaticIncludeResolver::findIncludes($node, $absolute);
            \sort($included_files, \SORT_STRING);
            foreach ($included_files as $included) {
                $relative = $this->relative($included);
                if ($relative === null || $relative === '.' || ($this->vendor_dir !== null && self::isInDirectory($relative, $this->vendor_dir))) {
                    continue;
                }
                if (!isset($this->files[$relative])) {
                    $this->files[$relative] = "included by $file";
                }
                if ($depth < 3) {
                    $queue[] = [$relative, $depth + 1];
                }
            }
            \sort($globs, \SORT_STRING);
            foreach ($globs as $pattern) {
                $dir = \dirname($pattern);
                if (\str_contains($dir, '*') || \str_contains($dir, '?') || \str_contains($dir, '[') || \str_contains($dir, '{')) {
                    continue;
                }
                $relative = $this->relative($dir);
                if ($relative === null || $relative === '.' || !\is_dir($dir) || ($this->vendor_dir !== null && self::isInDirectory($relative, $this->vendor_dir))) {
                    continue;
                }
                $this->directories[$relative] ??= "glob() in $file";
            }
        }
    }

    /**
     * Returns true if composer.json requires the package in `require`.
     */
    private function requires(string $package): bool
    {
        $require = $this->composer['require'] ?? null;
        if (!is_array($require)) {
            return false;
        }
        foreach ($require as $name => $_) {
            if (\strcasecmp((string)$name, $package) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Adds the directories and files that Laravel and Symfony applications have outside of the composer autoload paths.
     */
    private function addFrameworkDirectories(): void
    {
        if ($this->requires('laravel/framework')) {
            $this->frameworks[] = 'Laravel';
            $directories = ['bootstrap', 'config', 'database', 'routes'];
            $files = ['artisan', 'public/index.php'];
            if (\is_dir($this->root . '/bootstrap/cache')) {
                $this->exclude_patterns['^bootstrap/cache/'] = "Laravel's generated files";
            }
            $framework = 'Laravel';
        } elseif ($this->requires('symfony/framework-bundle')) {
            $this->frameworks[] = 'Symfony';
            $directories = ['config', 'migrations'];
            $files = ['bin/console', 'public/index.php'];
            $framework = 'Symfony';
        } else {
            return;
        }
        foreach ($directories as $dir) {
            $absolute = $this->root . '/' . $dir;
            if (\is_dir($absolute) && self::containsPHPFile($absolute, 3)) {
                $this->directories[$dir] ??= $framework;
            }
        }
        foreach ($files as $file) {
            if (\is_file($this->root . '/' . $file) && \Phan\Config\Initializer::isPHPBinary($file)) {
                $this->files[$file] ??= $framework;
            }
        }
    }

    /**
     * Adds the PHP scripts of composer.json's `bin`.
     */
    private function addBinaries(): void
    {
        $bin = $this->composer['bin'] ?? [];
        foreach (is_array($bin) ? $bin : [$bin] as $path) {
            if (is_string($path) && \is_file($this->root . '/' . $path) && \Phan\Config\Initializer::isPHPBinary($path)) {
                $this->files[self::normalizeRelative($path)] ??= 'bin';
            }
        }
    }

    /**
     * Returns true if the directory has a `.php` file at most $depth levels below it (without following symlinks).
     */
    private static function containsPHPFile(string $dir, int $depth): bool
    {
        $entries = self::scanDirectory($dir);
        $subdirectories = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "$dir/$entry";
            if (\is_dir($path)) {
                if ($entry[0] !== '.' && !\is_link($path)) {
                    $subdirectories[] = $path;
                }
            } elseif (\str_ends_with(\strtolower($entry), '.php')) {
                return true;
            }
        }
        if ($depth > 0) {
            foreach ($subdirectories as $subdirectory) {
                if (self::containsPHPFile($subdirectory, $depth - 1)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Returns the keys of a map as strings: PHP turns keys such as '2025' (a directory named 2025) into ints.
     *
     * @param array<mixed,mixed> $map
     * @return list<string>
     */
    public static function stringKeys(array $map): array
    {
        return \array_map('strval', \array_keys($map));
    }

    /**
     * Returns true if $path is $dir or inside it (both relative, with `/`).
     */
    public static function isInDirectory(string $path, string $dir): bool
    {
        return $dir === '.' || $path === $dir || str_starts_with($path, $dir . '/');
    }

    /**
     * Returns true if the path is in one of the first-party directories or is one of the first-party files.
     */
    private function isCovered(string $path): bool
    {
        if (isset($this->files[$path])) {
            return true;
        }
        foreach ($this->directories as $dir => $_) {
            $dir = (string)$dir;
            if (self::isInDirectory($path, $dir)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if the walked directory is a directory of tests (see findTestDirectories())
     */
    private function isTestDirectory(string $dir): bool
    {
        $name = \basename($dir);
        if ($name === 'tests' || $name === 'Tests') {
            return true;
        }
        return in_array($name, self::TEST_DIRECTORY_NAMES, true) && $this->walker && $this->walker->countTestFiles($dir) > 0;
    }

    /**
     * Uses the top-level directories with PHP files if composer.json has no usable autoload paths,
     * or if those cover less than MINIMUM_AUTOLOAD_COVERAGE of the PHP files of the project.
     */
    private function discoverDirectoriesIfNeeded(): void
    {
        $walker = $this->walker;
        if (!$walker) {
            return;
        }
        $candidates = $this->discoverTopLevel();
        if (!$this->has_autoload_paths) {
            if ($this->use_composer) {
                $this->discovery = 'composer.json has no autoload paths (psr-4, psr-0, classmap or files) that exist';
            } else {
                $this->discovery = 'there is no composer.json';
            }
        } else {
            $total = 0;
            $covered = 0;
            foreach ($candidates['directories'] as $dir) {
                $this->countCoverage($dir, $total, $covered);
            }
            foreach ($candidates['files'] as $file) {
                $total++;
                if ($this->isCovered($file)) {
                    $covered++;
                }
            }
            if ($total - $covered < self::MINIMUM_UNCOVERED_FILES || $covered >= $total * self::MINIMUM_AUTOLOAD_COVERAGE ||
                ($this->composer['type'] ?? null) === 'library') {
                // (The autoload paths of a library are the code that it is made of)
                return;
            }
            $this->discovery = \sprintf('the autoload paths of composer.json have only %s of the %s PHP files of the project', \number_format($covered), \number_format($total));
        }
        foreach ($candidates['directories'] as $dir) {
            $this->directories[$dir] ??= 'discovered';
        }
        foreach ($candidates['files'] as $file) {
            $this->files[$file] ??= 'discovered';
        }
    }

    /**
     * Counts the PHP files below $dir that the generated config would analyze (and how many of them are in first-party directories):
     * not tests (unless autoload maps them), not third-party code, and, outside of the first-party directories, not translations or resources.
     */
    private function countCoverage(string $dir, int &$total, int &$covered, bool $in_covered = false): void
    {
        $walker = $this->walker;
        if (!$walker || $this->isInThirdParty($dir)) {
            return;
        }
        $is_covered = $in_covered || $this->isCovered($dir);
        if (($this->isTestDirectory($dir) && !$this->isProtected($dir)) ||
            (!$is_covered && in_array(\basename($dir), self::NON_CODE_DIRECTORY_NAMES, true))) {
            return;
        }
        $count = ($walker->php_files[$dir] ?? 0) + (int)\array_sum($walker->other_files[$dir] ?? []);
        $total += $count;
        if ($is_covered) {
            $covered += $count;
        }
        $prefix = $dir === '.' || $dir === '' ? '' : $dir . '/';
        foreach ($walker->subdirectories[$dir] ?? [] as $name) {
            $this->countCoverage($prefix . $name, $total, $covered, $is_covered);
        }
    }

    /**
     * The top-level directories that have PHP files outside of tests, and the PHP files at the top level, except for:
     * directories starting with `.`, the vendor directory, `node_modules`, `bower_components`, `vendor-bin`, `build`, directories of tests
     * (isTestDirectory(): `tests` and `Tests`, and `test` and `spec` with files of tests),
     * of generated files (GENERATED_DIRECTORY_NAMES), of documentation (DOCUMENTATION_DIRECTORY_NAMES), and of translations or resources
     * (NON_CODE_DIRECTORY_NAMES: their PHP files are arrays of messages or templates).
     *
     * @return array{directories:list<string>,files:list<string>}
     */
    private function discoverTopLevel(): array
    {
        $walker = $this->walker;
        $directories = [];
        $files = [];
        if (!$walker) {
            return ['directories' => [], 'files' => []];
        }
        foreach ($walker->subdirectories[''] ?? [] as $name) {
            if ($name === 'vendor-bin' || $name === 'build' || in_array($name, self::GENERATED_DIRECTORY_NAMES, true) || in_array($name, self::DOCUMENTATION_DIRECTORY_NAMES, true) ||
                in_array($name, self::NON_CODE_DIRECTORY_NAMES, true) ||
                $this->isTestDirectory($name) || ($this->vendor_dir !== null && self::isInDirectory($name, $this->vendor_dir))) {
                continue;
            }
            $count = $walker->countPHPFiles($name) - $this->countPHPFilesInTests($name);
            if ($count > 0) {
                $directories[] = $name;
            }
        }
        if (($walker->php_files[''] ?? 0) > 0 || isset($walker->other_files[''])) {
            foreach (self::scanDirectory($this->root) as $entry) {
                $lower = \strtolower($entry);
                if ($entry[0] === '.' || !\is_file($this->root . '/' . $entry)) {
                    continue;
                }
                $extension = \pathinfo($lower, \PATHINFO_EXTENSION);
                if (($extension === 'php' && !\preg_match('/\.(?:blade|tpl)\.php$/D', $lower)) ||
                    (in_array($extension, ProjectWalker::OTHER_EXTENSIONS, true) && \Phan\Library\PHPFileFinder::startsWithPHPOpenTag($this->root . '/' . $entry))) {
                    if (!ProjectWalker::isTestFileName($entry)) {
                        $files[] = $entry;
                    }
                }
            }
        }
        return ['directories' => $directories, 'files' => $files];
    }

    /**
     * Counts the PHP files in the directories of tests below $dir
     */
    private function countPHPFilesInTests(string $dir): int
    {
        $walker = $this->walker;
        if (!$walker) {
            return 0;
        }
        if ($this->isTestDirectory($dir)) {
            return $walker->countPHPFiles($dir);
        }
        $count = 0;
        foreach ($walker->subdirectories[$dir] ?? [] as $name) {
            $count += $this->countPHPFilesInTests("$dir/$name");
        }
        return $count;
    }

    /**
     * Finds the directories of the project that hold copies of other projects (the ones in first-party directories and at the top level are kept
     * after the first-party directories are known). They are put in exclude_analysis_directory_list.
     *
     * A directory is third-party code if:
     *
     * - it is a Composer vendor directory (named `vendor` with an `autoload.php` or a `composer` directory),
     *   or its name is one of THIRD_PARTY_DIRECTORY_NAMES (`3rdparty`, `third_party`, ...),
     * - a `thirdpartylibs.xml` (Moodle) lists it,
     * - it is below a top-level directory and has a composer.json with the name of a package of another vendor than the project's
     *   (the vendor of the project's own name, the packages it replaces and its path packages: `drupal/core-utility` is a part of Drupal),
     * - its name is the name of a well-known library (KNOWN_LIBRARY_NAMES, e.g. `tcpdf`, `smarty`, `phpmailer`), it is not a top-level directory,
     *   and it is in a directory of libraries (LIBRARY_DIRECTORY_NAMES, e.g. `lib/` or `tools/`) or has a license file, a README or a composer.json,
     * - or it is in a directory of libraries and has a license file and a README.
     *
     * Directories in tests and fixtures are never classified (they are excluded with the tests).
     */
    private function classifyThirdParty(): void
    {
        $walker = $this->walker;
        if (!$walker) {
            return;
        }
        foreach ($this->installed_third_party as $dir => [$name, $is_needed]) {
            $this->third_party[$dir . '/'] = "the Composer package $name, installed there" . ($is_needed ? '' : ' (only for development)');
        }
        foreach ($walker->order as $dir) {
            if ($dir === '') {
                continue;
            }
            $top = \explode('/', $dir, 2)[0];
            if ($top === 'vendor-bin' || $top === 'build' || in_array($top, self::GENERATED_DIRECTORY_NAMES, true) || in_array($top, self::DOCUMENTATION_DIRECTORY_NAMES, true) ||
                $this->isInThirdParty($dir)) {
                continue;
            }
            $reason = $this->getThirdPartyReason($dir);
            if ($reason !== null && $walker->countPHPFiles($dir) > 0) {
                $this->third_party[$dir . '/'] = $reason;
            }
        }
        // thirdpartylibs.xml (Moodle) lists the locations of the libraries of a component, relative to its directory
        foreach ($walker->markers as $dir => $markers) {
            $dir = (string)$dir;
            if (($markers & ProjectWalker::MARKER_THIRDPARTYLIBS_XML) === 0) {
                continue;
            }
            foreach ($this->readThirdPartyLibsXml($dir) as $location) {
                if (!$this->isInThirdParty($location) && \is_dir($this->absolute($location)) && $walker->countPHPFiles($location) > 0) {
                    $this->third_party[$location . '/'] = 'listed in ' . ($dir === '' ? '' : "$dir/") . 'thirdpartylibs.xml';
                }
            }
        }
        \ksort($this->third_party, \SORT_STRING);
        // Remove the directories inside other third-party directories
        $previous = null;
        foreach (\array_keys($this->third_party) as $dir) {
            if ($previous !== null && str_starts_with($dir, $previous)) {
                unset($this->third_party[$dir]);
                continue;
            }
            $previous = $dir;
        }
    }

    private function isInThirdParty(string $dir): bool
    {
        foreach ($this->third_party as $third_party_dir => $_) {
            if (str_starts_with($dir . '/', $third_party_dir)) {
                return true;
            }
        }
        return false;
    }

    private function getThirdPartyReason(string $dir): ?string
    {
        $walker = $this->walker;
        if (!$walker) {
            return null;
        }
        $parts = \explode('/', $dir);
        $name = \end($parts);
        foreach ($parts as $part) {
            // (Copies of projects in the fixtures of tests are excluded with the tests)
            if (in_array($part, self::TEST_DIRECTORY_NAMES, true) || $part === 'fixtures' || $part === 'Fixtures') {
                return null;
            }
        }
        $markers = $walker->markers[$dir] ?? 0;
        if ($name === 'vendor' && (($markers & ProjectWalker::MARKER_COMPOSER_AUTOLOAD) !== 0 || in_array('composer', $walker->subdirectories[$dir] ?? [], true))) {
            return 'a Composer vendor directory';
        }
        if (in_array($name, self::THIRD_PARTY_DIRECTORY_NAMES, true)) {
            return "named $name";
        }
        if (count($parts) === 1) {
            return null;
        }
        if (($markers & ProjectWalker::MARKER_COMPOSER_JSON) !== 0) {
            $package_name = $this->readPackageName($dir);
            if ($package_name !== null) {
                // A package of the project's own vendor (e.g. a component of a monorepo such as drupal/core-utility) is first-party code
                return $this->isOwnPackageName($package_name) ? null : "the Composer package $package_name";
            }
        }
        $in_library_directory = false;
        foreach (\array_slice($parts, 0, -1) as $part) {
            if (in_array($part, self::LIBRARY_DIRECTORY_NAMES, true)) {
                $in_library_directory = true;
                break;
            }
        }
        $has_project_files = ($markers & (ProjectWalker::MARKER_LICENSE | ProjectWalker::MARKER_README | ProjectWalker::MARKER_COMPOSER_JSON)) !== 0;
        if (in_array(\strtolower($name), self::KNOWN_LIBRARY_NAMES, true) && ($in_library_directory || $has_project_files)) {
            return 'the name of a well-known library';
        }
        if ($in_library_directory && ($markers & ProjectWalker::MARKER_LICENSE) !== 0 && ($markers & ProjectWalker::MARKER_README) !== 0) {
            return 'a license file and a README in a directory of libraries';
        }
        return null;
    }

    /**
     * Returns the `name` of the composer.json in the directory, if it has one.
     */
    private function readPackageName(string $dir): ?string
    {
        $data = self::readJson($this->absolute($dir) . '/composer.json');
        $name = $data['name'] ?? null;
        return is_string($name) && \str_contains($name, '/') ? \strtolower($name) : null;
    }

    /**
     * Returns true if a package name has the vendor prefix of the project (its own `name`, the packages it `replace`s,
     * and the packages installed from path repositories inside the project), e.g. `drupal/core-utility` in Drupal.
     * The prefixes of the packages that Composer installs in the project's directories (drupal/token in `web/modules/contrib/`) count
     * too, for the directories that are not installed packages: they are the project's own (a custom module `drupal/mine` in
     * `web/modules/custom/mine`). The installed packages themselves are third-party code (classifyThirdParty()).
     */
    private function isOwnPackageName(string $package_name): bool
    {
        if ($this->own_vendors === null) {
            $names = self::stringKeys($this->path_packages);
            foreach ($this->installed_third_party as [$name, $_]) {
                $names[] = $name;
            }
            if (is_string($this->composer['name'] ?? null)) {
                $names[] = $this->composer['name'];
            }
            if (is_array($this->composer['replace'] ?? null)) {
                foreach (self::stringKeys($this->composer['replace']) as $replaced) {
                    $names[] = $replaced;
                }
            }
            $vendors = [];
            foreach ($names as $name) {
                $vendors[\strtolower(\explode('/', $name)[0])] = true;
            }
            $this->own_vendors = $vendors;
        }
        return isset($this->own_vendors[\explode('/', $package_name)[0]]);
    }

    /** @var ?array<string,true> the vendor prefixes of the project's own package names */
    private ?array $own_vendors = null;

    /**
     * @return list<string> the existing directories listed in `<location>` elements of `$dir/thirdpartylibs.xml` (relative to the project)
     */
    private function readThirdPartyLibsXml(string $dir): array
    {
        $path = $this->absolute($dir === '' ? '.' : $dir) . '/thirdpartylibs.xml';
        $contents = self::readFile($path);
        if (!is_string($contents) || !\preg_match_all('@<location>\s*([^<]+?)\s*</location>@', $contents, $matches)) {
            return [];
        }
        $result = [];
        foreach ($matches[1] as $location) {
            $location = \trim(\str_replace('\\', '/', \html_entity_decode($location)), '/');
            if ($location === '' || \str_contains($location, '..')) {
                continue;
            }
            $relative = ($dir === '' ? '' : "$dir/") . $location;
            if (\is_dir($this->absolute($relative))) {
                $result[] = $relative;
            }
        }
        return $result;
    }

    /**
     * Finds the directories of tests in the first-party directories, and excludes them with exclude_file_regex:
     *
     * - the directories of `autoload-dev` (of the project and of path packages) that are inside first-party directories,
     * - the directories named `tests` or `Tests`, and the directories named `test` or `spec` that have files of tests
     *   (`*Test.php`, `*TestCase.php`, `*Spec.php`, `*Cest.php`, `*.phpt` or `*.test`) at any depth.
     *
     * A directory that `autoload` (not `autoload-dev`) maps, or a directory with such a directory in it, is never excluded.
     * When all of the directories with one of these names are tests, the regex excludes the name (e.g. `(?:^|/)Tests/`),
     * otherwise it lists the directories.
     */
    private function findTestDirectories(): void
    {
        $walker = $this->walker;
        if (!$walker) {
            return;
        }
        $explicit = [];
        foreach ($this->autoload_dev_paths as $dir => $section) {
            $dir = (string)$dir;
            if ($this->isCovered($dir) && !$this->isProtected($dir) && !$this->isInThirdParty($dir) && $this->looksLikeTests($dir)) {
                $explicit[$dir] = $section;
            }
        }
        $by_name = [];
        $all_qualify = [];
        // A name that is a component of a directory that autoload maps (`shared/Tests/src`) can't be excluded by name
        foreach ($this->getProtectedDirectories() as $protected_dir) {
            foreach (\explode('/', $protected_dir) as $part) {
                if (in_array($part, self::TEST_DIRECTORY_NAMES, true)) {
                    $all_qualify[$part] = false;
                }
            }
        }
        foreach ($walker->order as $dir) {
            $name = \basename($dir);
            if ($dir === '' || !in_array($name, self::TEST_DIRECTORY_NAMES, true)) {
                continue;
            }
            if (!$this->isCovered($dir) || $this->isInThirdParty($dir)) {
                continue;
            }
            $all_qualify[$name] ??= true;
            if (!$this->isTestDirectory($dir) || $this->isProtected($dir)) {
                $all_qualify[$name] = false;
                continue;
            }
            $by_name[$name][] = $dir;
        }
        // Don't list the directories in other excluded directories
        $names = [];
        foreach ($by_name as $name => $dirs) {
            if ($all_qualify[$name] ?? false) {
                $names[] = $name;
            } else {
                foreach ($dirs as $dir) {
                    $explicit[$dir] ??= "named $name, with tests";
                }
            }
        }
        \sort($names, \SORT_STRING);
        $explicit_dirs = self::stringKeys($explicit);
        \sort($explicit_dirs, \SORT_STRING);
        $kept = [];
        foreach ($explicit_dirs as $dir) {
            if (self::matchesTestName($dir, $names) || $this->isExcludedByPatterns($dir . '/')) {
                continue;
            }
            foreach ($kept as $other) {
                if (self::isInDirectory($dir, $other)) {
                    continue 2;
                }
            }
            $kept[] = $dir;
        }
        if (count($names) > 0) {
            $quoted = \array_map(static fn(string $name): string => \preg_quote($name, '@'), $names);
            $this->exclude_patterns['(?:^|/)' . (count($names) === 1 ? $quoted[0] : '(?:' . \implode('|', $quoted) . ')') . '/'] =
                'directories of tests in the project';
            foreach ($names as $name) {
                $this->excluded_tests[] = count($by_name[$name]) . ' ' . (count($by_name[$name]) === 1 ? 'directory' : 'directories') . " named $name";
            }
        }
        if (count($kept) > 0) {
            $quoted = \array_map(static fn(string $dir): string => \preg_quote($dir, '@'), $kept);
            $this->exclude_patterns['^' . (count($kept) === 1 ? $quoted[0] : '(?:' . \implode('|', $quoted) . ')') . '/'] =
                'directories of tests in the project (autoload-dev of composer.json, or named like a directory of tests and with tests)';
            foreach ($kept as $dir) {
                $this->excluded_tests[] = $dir;
            }
        }
    }

    /**
     * Returns true if a directory of autoload-dev is about tests: a component of its path is a name of TEST_DIRECTORY_NAMES or `Fixtures`/`fixtures`,
     * or it has files of tests. (Other directories of autoload-dev, such as migrations or Laravel's model factories, are not excluded:
     * the code of the project can refer to them.)
     */
    private function looksLikeTests(string $dir): bool
    {
        foreach (\explode('/', $dir) as $part) {
            if (in_array($part, self::TEST_DIRECTORY_NAMES, true) || $part === 'Fixtures' || $part === 'fixtures') {
                return true;
            }
        }
        return $this->walker !== null && $this->walker->countTestFiles($dir) > 0;
    }

    /**
     * Returns true if a pattern of exclude_file_regex that was added so far (e.g. from exclude-from-classmap) matches the path
     */
    private function isExcludedByPatterns(string $path): bool
    {
        foreach ($this->exclude_patterns as $pattern => $_) {
            if (\preg_match("@$pattern@", $path) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $names
     */
    private static function matchesTestName(string $dir, array $names): bool
    {
        foreach (\explode('/', $dir) as $part) {
            if (in_array($part, $names, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if a directory or file that autoload (not autoload-dev) maps is $dir or in it, so that $dir must not be excluded.
     */
    private function isProtected(string $dir): bool
    {
        foreach ($this->getProtectedDirectories() as $protected_dir) {
            if (self::isInDirectory($protected_dir, $dir)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return list<string> the directories that exclude_file_regex must never exclude (or contain): the ones that autoload
     * (not autoload-dev) of the project or of a path package maps, and those of --init-analyze-dir
     */
    public function getProtectedDirectories(): array
    {
        $result = self::stringKeys($this->autoload_directories);
        foreach ($this->directories as $dir => $source) {
            $dir = (string)$dir;
            if ($source === '--init-analyze-dir') {
                $result[] = $dir;
            }
        }
        return \array_values(\array_unique(\array_map('strval', $result)));
    }

    /**
     * @return list<string> the files that must be parsed even if exclude_file_regex matches them (Phan doesn't apply it to file_list):
     * the files of autoload (`files` and `classmap`), the files that those include, and those of --init-analyze-file
     */
    public function getProtectedFiles(): array
    {
        $result = [];
        foreach ($this->files as $file => $source) {
            if (str_starts_with($source, 'autoload') || str_starts_with($source, 'included by') || $source === '--init-analyze-file') {
                // (A file named 2025 is an int key)
                $result[] = (string)$file;
            }
        }
        return $result;
    }

    /**
     * Returns true if the regex (without delimiters) of exclude_file_regex doesn't exclude a protected directory or what is in it
     * (checked with the path of the directory and of a file directly in it, which also covers the directories above it).
     */
    public function isSafeExcludePattern(string $pattern): bool
    {
        foreach ($this->getProtectedDirectories() as $dir) {
            $prefix = $dir === '.' ? '' : "$dir/";
            if (($prefix !== '' && \preg_match("@$pattern@", $prefix)) || \preg_match("@$pattern@", $prefix . 'Probe.php')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Drops the patterns of exclude_file_regex that would exclude a protected directory (getProtectedDirectories()),
     * and lists the protected files that a pattern excludes in forced_files, so that they stay in file_list.
     */
    private function enforceProtectedPaths(): void
    {
        $this->forced_files = [];
        foreach ($this->exclude_patterns as $pattern => $description) {
            if (!$this->isSafeExcludePattern((string)$pattern)) {
                unset($this->exclude_patterns[$pattern]);
                $this->messages[] = "Not excluding $description (" . $pattern . '): it would exclude a directory that composer.json\'s autoload maps';
            }
        }
        if (count($this->exclude_patterns) === 0) {
            return;
        }
        $regex = '@' . \implode('|', \array_keys($this->exclude_patterns)) . '@';
        foreach ($this->getProtectedFiles() as $file) {
            $parts = \explode('/', $file);
            $path = '';
            foreach ($parts as $i => $part) {
                $path .= ($i > 0 ? '/' : '') . $part;
                if (\preg_match($regex, $i === count($parts) - 1 ? $path : "$path/")) {
                    $this->forced_files[$file] = true;
                    break;
                }
            }
        }
    }

    /** @var array<string,true> protected files that exclude_file_regex matches: they are kept in file_list even inside first-party directories */
    public array $forced_files = [];

    /**
     * Adds the patterns of `exclude-from-classmap` of the project (and of path packages) to exclude_file_regex,
     * if they are about first-party code and don't exclude a directory that autoload maps.
     */
    private function addExcludeFromClassmap(): void
    {
        foreach ($this->exclude_from_classmap as [$base, $pattern]) {
            $regex = self::convertExcludeFromClassmapPattern($base, $pattern);
            if ($regex === null) {
                continue;
            }
            $literal_prefix = (string)\preg_replace('@[*?].*$@D', '', \trim(\str_replace('\\', '/', $pattern), '/'));
            $literal_prefix = ($base === '.' ? '' : "$base/") . $literal_prefix;
            if ($this->vendor_dir !== null && ($literal_prefix === $this->vendor_dir || str_starts_with($literal_prefix, $this->vendor_dir . '/'))) {
                continue;
            }
            $protected = false;
            foreach ($this->autoload_directories as $dir => $_) {
                $dir = (string)$dir;
                if (\preg_match("@$regex@", $dir . '/')) {
                    $protected = true;
                    break;
                }
            }
            $is_file_pattern = $this->isFilePattern($base, $pattern);
            // (The directories that can have the files of a file pattern: those that the pattern of its directory part matches)
            $directory_part = \dirname('/' . \trim(\str_replace('\\', '/', $pattern), '/'));
            $directory_regex = $is_file_pattern && $directory_part !== '/' ? self::convertExcludeFromClassmapPattern($base, $directory_part) : null;
            if ($directory_regex === null && $is_file_pattern) {
                $directory_regex = $base === '.' ? '^$' : '^' . \preg_quote($base, '@') . '$';
            }
            if ($protected || $this->matchesProductionCodeInPsrRoot($regex, $is_file_pattern, $directory_regex)) {
                // (exclude-from-classmap only affects the classmap: Composer still autoloads the classes of a psr-4 or psr-0 root.
                // Only patterns of tests are applied there, as everywhere else in a psr-4 root.)
                continue;
            }
            $this->exclude_patterns[$regex] ??= 'exclude-from-classmap of composer.json';
        }
    }

    /** Names of directories whose code exclude-from-classmap may exclude in a psr-4 or psr-0 root: tests, fixtures and dependencies */
    private const EXCLUDABLE_IN_PSR_ROOT = ['Test', 'Tests', 'test', 'tests', 'spec', 'Fixtures', 'fixtures', 'node_modules'];

    /**
     * Returns true if the regex matches a walked directory (or a file directly in one) in a psr-4 or psr-0 root of autoload
     * that is not below a directory of tests, fixtures or dependencies (EXCLUDABLE_IN_PSR_ROOT) of that root, and not third-party code.
     */
    private function matchesProductionCodeInPsrRoot(string $regex, bool $file_level = false, ?string $directory_regex = null): bool
    {
        $walker = $this->walker;
        if (!$walker || count($this->psr_roots) === 0) {
            return false;
        }
        $scanned_directories = 0;
        foreach ($walker->order as $dir) {
            $dir = (string)$dir;
            $path = $dir === '' ? '.' : $dir;
            foreach (self::stringKeys($this->psr_roots) as $root) {
                if (!self::isInDirectory($path, $root)) {
                    continue;
                }
                $below_root = $root === '.' ? $path : \substr($path, \strlen($root) + 1);
                // (A copy of another project in the root, such as CodeIgniter's system/ThirdParty/Kint, has its own namespaces)
                $excludable = $this->isInThirdParty($path);
                foreach ($below_root === '' || $below_root === false || $below_root === '.' ? [] : \explode('/', $below_root) as $part) {
                    if (in_array($part, self::EXCLUDABLE_IN_PSR_ROOT, true)) {
                        $excludable = true;
                        break;
                    }
                }
                if ($excludable) {
                    continue;
                }
                $prefix = $dir === '' ? '' : "$dir/";
                if (\preg_match("@$regex@", $prefix . 'Probe.php') || ($prefix !== '' && \preg_match("@$regex@", $prefix))) {
                    return true;
                }
                if ($file_level && (($walker->php_files[$dir] ?? 0) > 0 || isset($walker->other_files[$dir])) &&
                    ($directory_regex === null || \preg_match("@$directory_regex@", $dir === '' ? '' : $dir))) {
                    // A pattern of files (`/src/Legacy.php`, `src/Old*.php`): check the files of the directory
                    // (except files of tests, which --init excludes anyway). Too many directories to read: don't apply the pattern.
                    if (++$scanned_directories > self::MAX_DIRECTORIES_FOR_FILE_PATTERNS) {
                        return true;
                    }
                    foreach (self::scanDirectory($this->absolute($path)) as $entry) {
                        if (!ProjectWalker::isTestFileName($entry) && \preg_match("@$regex@", $prefix . $entry) && \is_file($this->absolute($prefix . $entry))) {
                            return true;
                        }
                    }
                }
            }
        }
        return false;
    }

    /** The most directories whose files are read to check a file pattern of exclude-from-classmap in psr-4/psr-0 roots */
    public const MAX_DIRECTORIES_FOR_FILE_PATTERNS = 5000;

    /**
     * Returns true if a pattern of exclude-from-classmap is about files: its last component has a `.` or a `*` (but is not `**`)
     * and it doesn't end with `/`, or it names an existing file.
     */
    private function isFilePattern(string $base, string $pattern): bool
    {
        $pattern = \str_replace('\\', '/', $pattern);
        if (\str_ends_with($pattern, '/')) {
            return false;
        }
        $last = \basename($pattern);
        if ($last === '**') {
            // (`**/Test/Unit/**`: everything below the directories)
            return false;
        }
        if (\str_contains($last, '.') || \str_contains($last, '*')) {
            return true;
        }
        return \is_file($this->absolute(($base === '.' ? '' : "$base/") . \ltrim($pattern, '/')));
    }

    /** @var array<string,true> the psr-4 and psr-0 directories of autoload (of the project and of path packages) */
    private array $psr_roots = [];

    /**
     * Converts a pattern of composer.json's `exclude-from-classmap` to a regex (without delimiters) for exclude_file_regex,
     * as Composer does: `**` matches anything, `*` anything but `/`, and the pattern matches the path of a directory or of a file
     * relative to the package (`$base`).
     */
    public static function convertExcludeFromClassmapPattern(string $base, string $pattern): ?string
    {
        $pattern = \trim(\str_replace('\\', '/', $pattern), '/');
        if ($pattern === '' || \str_contains($pattern, '..')) {
            return null;
        }
        $pattern = (string)\preg_replace('@/+@', '/', $pattern);
        $pattern = (string)\preg_replace('@^(?:\./)+@', '', $pattern);
        $quoted = \preg_quote($pattern, '@');
        $quoted = \strtr($quoted, ['\\*\\*' => '.+?', '\\*' => '[^/]+?']);
        $prefix = $base === '.' || $base === '' ? '' : \preg_quote($base, '@') . '/';
        return '^' . $prefix . $quoted . '(?:$|/)';
    }

    /**
     * Excludes the PHP templates `*.tpl.php` (Drupal 7, Backdrop, ...) in the first-party directories:
     * they are included with variables that Phan does not know.
     */
    private function excludeTemplates(): void
    {
        $walker = $this->walker;
        if (!$walker) {
            return;
        }
        $count = 0;
        foreach ($walker->template_files as $dir => $n) {
            $dir = (string)$dir;
            if ($this->isCovered($dir === '' ? '.' : $dir) && !$this->isInThirdParty($dir)) {
                $count += $n;
            }
        }
        if ($count > 0) {
            $this->exclude_patterns['\\.tpl\\.php$'] = "PHP templates ($count " . ($count === 1 ? "file" : "files") . "), which are included with variables that Phan does not know";
        }
    }

    /**
     * Counts the first-party PHP files and the PHP files with other extensions (not in tests or third-party code)
     */
    private function countFirstPartyFiles(): void
    {
        $walker = $this->walker;
        if (!$walker) {
            return;
        }
        $regex = count($this->exclude_patterns) > 0 ? '@' . \implode('|', \array_keys($this->exclude_patterns)) . '@' : null;
        $skip = function (string $dir) use ($regex): bool {
            if ($dir === '') {
                return false;
            }
            return $this->isInThirdParty($dir) || ($regex !== null && \preg_match($regex, $dir . '/') > 0) || ($this->vendor_dir !== null && self::isInDirectory($dir, $this->vendor_dir));
        };
        $count = 0;
        $other = [];
        $dirs = self::stringKeys($this->directories);
        \sort($dirs, \SORT_STRING);
        $seen = [];
        foreach ($dirs as $dir) {
            foreach ($seen as $other_dir) {
                if (self::isInDirectory($dir, $other_dir)) {
                    continue 2;
                }
            }
            $seen[] = $dir;
            $walked = $dir === '.' ? '' : $dir;
            foreach ($walker->countOtherExtensions($walked, $skip) as $extension => $n) {
                $other[$extension] = ($other[$extension] ?? 0) + $n;
            }
            $count += $this->countPHPFilesSkipping($walked, $skip);
        }
        $this->first_party_file_count = $count + count($this->getFileList());
        $this->other_extensions = \Phan\Library\PHPFileFinder::sortCounts($other);
    }

    /**
     * @param \Closure(string):bool $skip
     */
    private function countPHPFilesSkipping(string $dir, \Closure $skip): int
    {
        $walker = $this->walker;
        if (!$walker || $skip($dir)) {
            return 0;
        }
        $count = ($walker->php_files[$dir] ?? 0) + (int)\array_sum($walker->other_files[$dir] ?? []);
        $prefix = $dir === '' ? '' : "$dir/";
        foreach ($walker->subdirectories[$dir] ?? [] as $name) {
            $count += $this->countPHPFilesSkipping($prefix . $name, $skip);
        }
        return $count;
    }

    /**
     * The regex (without delimiters) that excludes the directories of tests of vendor packages
     * (`tests`, `test` and `Tests`, but not `Test`, which is often a namespace of helpers used by other code,
     * e.g. `SebastianBergmann\CodeCoverage\Test` or `Symfony\Bundle\FrameworkBundle\Test`)
     */
    public function getVendorTestsPattern(): ?string
    {
        if ($this->vendor_dir === null || $this->vendor_dir === '.') {
            return null;
        }
        return '^' . \preg_quote($this->vendor_dir, '@') . '/.*/(tests?|Tests)/';
    }

    /**
     * Adds the packages that the project needs outside of development (or, without installed.json, the packages that composer.json requires).
     */
    private function addVendorPackages(?InstalledPackages $installed): void
    {
        $vendor_dir = $this->vendor_dir;
        if ($vendor_dir === null) {
            return;
        }
        $tests_regex = '@' . $this->getVendorTestsPattern() . '@';
        $directories = [];
        $files = [];
        $vendor_is_covered = $this->isCovered($vendor_dir);
        $dev_only_dirs = [];
        if ($installed) {
            $this->used_installed_json = true;
            $needed = $installed->computeClosure(is_array($this->composer['require'] ?? null) ? $this->composer['require'] : []);
            $used_dev_packages = $this->findDevPackagesUsedByFirstPartyCode($installed, $needed);
            if (!isset($needed['fakerphp/faker']) && \in_array('fakerphp/faker', $installed->getNames(), true) && $this->isCovered('database/factories') &&
                \is_dir($this->absolute('database/factories'))) {
                // Laravel's model factories use Faker through the framework (`fake()`, `$this->faker`), without naming it
                $used_dev_packages[] = 'fakerphp/faker';
                $used_dev_packages = \array_values(\array_unique($used_dev_packages));
                \sort($used_dev_packages, \SORT_STRING);
            }
            if (count($used_dev_packages) > 0) {
                $this->dev_packages_used = $used_dev_packages;
                foreach ($installed->computeClosure(\array_fill_keys($used_dev_packages, '*')) as $name => $_) {
                    $needed[$name] ??= false;
                }
            }
            foreach ($installed->getNames() as $name) {
                $path = $installed->getInstallPath($name);
                $relative = $this->vendorRelative($path);
                if (!isset($needed[$name])) {
                    if (!$installed->isMetapackage($name) && $relative !== null && self::isInDirectory($relative, $vendor_dir) && \is_dir($path)) {
                        $this->dev_package_count++;
                        $dev_only_dirs[] = $relative;
                    }
                    continue;
                }
                if ($relative === null || !self::isInDirectory($relative, $vendor_dir) || $installed->isMetapackage($name) || !\is_dir($path)) {
                    // A path package (first-party, see addPathPackages()), a metapackage, or a package that is not installed (e.g. replaced).
                    // A package installed elsewhere in the project (installed_third_party) is parsed as third-party code.
                    if ($relative !== null && isset($this->installed_third_party[$relative])) {
                        $this->package_count++;
                        if ($needed[$name]) {
                            $this->direct_package_count++;
                        }
                        if (!isset($this->third_party[$relative . '/'])) {
                            // A require-dev package that the code uses (left out of third_party before it was known to be used)
                            $this->third_party[$relative . '/'] = "the Composer package $name, installed there (of require-dev, used by the code)";
                            \ksort($this->third_party, \SORT_STRING);
                        }
                    }
                    continue;
                }
                $package = $installed->getPackage($name);
                $this->package_count++;
                if ($needed[$name]) {
                    $this->direct_package_count++;
                }
                $paths = !$needed[$name] ? $this->getUsedPartsOfHugePackage($name, $package, $path, $installed, $needed) : null;
                foreach ($paths ?? self::autoloadPaths($package['autoload'] ?? null, $path) as [$absolute, $section]) {
                    $this->addVendorPath($absolute, $tests_regex, $directories, $files, $section === 'files' ? $path : null);
                }
            }
        } else {
            $require = \array_merge(
                is_array($this->composer['require'] ?? null) ? $this->composer['require'] : [],
                is_array($this->composer['require-dev'] ?? null) ? $this->composer['require-dev'] : []
            );
            \ksort($require, \SORT_STRING);
            foreach ($require as $name => $_) {
                $name = (string)$name;
                if (InstalledPackages::isPlatformRequirement($name)) {
                    continue;
                }
                // Composer installs a package in the directory of its lowercase name, however `require` spells it.
                // (The lowercase name first: on a case-insensitive file system the name as written exists too,
                // and the generated config should not depend on the file system.)
                $path = $this->absolute($vendor_dir) . '/' . \strtolower($name);
                if (!\is_dir($path)) {
                    $path = $this->absolute($vendor_dir) . '/' . $name;
                    if (!\is_dir($path)) {
                        continue;
                    }
                }
                $package = self::readJson($path . '/composer.json');
                if ($package === null) {
                    continue;
                }
                $this->package_count++;
                $this->direct_package_count++;
                foreach (self::autoloadPaths($package['autoload'] ?? null, $path) as [$absolute, $section]) {
                    $this->addVendorPath($absolute, $tests_regex, $directories, $files, $section === 'files' ? $path : null);
                }
            }
        }
        if ($vendor_is_covered) {
            // The vendor directory is in a first-party directory (e.g. `libraries/vendor` with `libraries` in directory_list):
            // everything in it is parsed, so exclude what is only needed for development instead of listing packages.
            // (Not a package that contains a directory that --init-analyze-dir requests)
            $dev_only_dirs = \array_values(\array_filter($dev_only_dirs, fn(string $dir): bool => !$this->isProtected($dir)));
            if (count($dev_only_dirs) > 0) {
                \sort($dev_only_dirs, \SORT_STRING);
                $quoted = \array_map(static fn(string $dir): string => \preg_quote(\substr($dir, \strlen($vendor_dir) + 1), '@'), $dev_only_dirs);
                $this->exclude_patterns['^' . \preg_quote($vendor_dir, '@') . '/(?:bin/|' . \implode('/|', $quoted) . '/)'] =
                    'the packages in the vendor directory that only require-dev needs';
            }
            // (Except the files of autoload with an extension that Phan doesn't parse in directories, such as `src/functions.inc`)
            $parsed_extensions = $this->getParsedExtensions();
            $this->vendor_files = \array_values(\array_filter(self::stringKeys($files), static fn(string $file): bool =>
                !in_array(\pathinfo($file, \PATHINFO_EXTENSION), $parsed_extensions, true)));
            \sort($this->vendor_files, \SORT_STRING);
            return;
        }
        if ($installed && \is_file($this->absolute($vendor_dir) . '/composer/InstalledVersions.php')) {
            // Composer 2 makes the class Composer\InstalledVersions available to every project
            $files[$vendor_dir . '/composer/InstalledVersions.php'] = true;
        }
        [$this->vendor_directories, $this->vendor_files] = \Phan\Config\Initializer::filterDirectoryAndFileList(self::stringKeys($directories), self::stringKeys($files), $this->getParsedExtensions());
    }

    /**
     * Finds the packages that only require-dev needs, whose namespaces (`psr-4` and `psr-0` prefixes), classes (of a classmap) or functions
     * (of autoload.files, see readFunctionsOfDevPackages()) the first-party code that is analyzed uses: in a `use` statement or a fully
     * qualified name (e.g. Behat contexts in `src/Sylius/Behat`, which composer.json autoloads).
     * Their code is parsed too, so that their classes are known.
     *
     * @param array<string,bool> $needed the packages needed outside of development
     * @return list<string> the names of the packages (sorted)
     */
    private function findDevPackagesUsedByFirstPartyCode(InstalledPackages $installed, array $needed): array
    {
        $prefixes = [];
        /** @var array<string,list<string>> $underscore_prefixes */
        $underscore_prefixes = [];
        $has_dev_prefix = false;
        foreach ($installed->getNames() as $name) {
            $autoload = $installed->getPackage($name)['autoload'] ?? null;
            if (!is_array($autoload)) {
                continue;
            }
            foreach (['psr-4', 'psr-0'] as $section) {
                $entries = $autoload[$section] ?? null;
                if (!is_array($entries)) {
                    continue;
                }
                foreach ($entries as $prefix => $_) {
                    $prefix = (string)$prefix;
                    if ($section === 'psr-0' && $prefix !== '' && !\str_contains($prefix, '\\') && !isset($needed[$name])) {
                        // A PEAR-style psr-0 prefix (`Less`, `Zend_`): the classes are `Less_Parser`, `Zend_Db`, ...
                        $underscore_prefixes[\strtolower(\rtrim($prefix, '_'))][] = $name;
                    }
                    $prefix = \strtolower(\trim($prefix, '\\'));
                    if ($prefix === '' || !\preg_match('/^[a-z_][a-z0-9_]*(?:\\\\[a-z_][a-z0-9_]*)*$/D', $prefix)) {
                        continue;
                    }
                    // (A namespace of a package that is needed anyway is in the map, so that a shorter prefix of a dev package doesn't apply to it.
                    // Several packages can have the same prefix, e.g. `Illuminate\Support\` of illuminate/collections and illuminate/macroable)
                    $prefixes[$prefix] ??= [];
                    if (!isset($needed[$name])) {
                        $prefixes[$prefix][] = $name;
                        $has_dev_prefix = true;
                    }
                }
            }
        }
        // (Classes of packages with only a classmap, such as tecnickcom/tcpdf, are found through autoload_classmap.php)
        $classmap = $this->readClassmapPackages($installed);
        $has_dev_class = false;
        foreach ($classmap as $package) {
            if (!isset($needed[$package])) {
                $has_dev_class = true;
                break;
            }
        }
        $functions = self::readFunctionsOfDevPackages($installed, $needed);
        if (!$has_dev_prefix && !$has_dev_class && count($underscore_prefixes) === 0 && count($functions) === 0) {
            return [];
        }
        // The namespaces of the project itself (laravel/pint declares `App\` in its autoload)
        foreach (\array_merge([$this->composer['autoload'] ?? null], $this->path_package_autoloads) as $autoload) {
            foreach (['psr-4', 'psr-0'] as $section) {
                $entries = is_array($autoload) ? ($autoload[$section] ?? null) : null;
                foreach (is_array($entries) ? $entries : [] as $prefix => $_) {
                    $prefix = \strtolower(\trim((string)$prefix, '\\'));
                    if ($prefix !== '') {
                        $prefixes[$prefix] = [];
                    }
                }
            }
        }
        [$referenced, $declared] = $this->scanFirstPartyCode();
        $referenced += $this->global_class_names;
        $used = [];
        foreach (\array_diff_key($referenced, $declared) as $name => $_) {
            $name = (string)$name;
            if (isset($functions[$name]) && !self::isInNamespaceWithoutDevPackages($name, $prefixes)) {
                $used[$functions[$name]] = true;
            }
            $package = $classmap[$name] ?? null;
            if ($package !== null) {
                if (!isset($needed[$package])) {
                    $used[$package] = true;
                }
                continue;
            }
            $parts = \explode('\\', $name);
            for ($i = count($parts); $i >= 1; $i--) {
                $prefix = \implode('\\', \array_slice($parts, 0, $i));
                if (isset($prefixes[$prefix])) {
                    foreach ($prefixes[$prefix] as $package) {
                        $used[$package] = true;
                    }
                    break;
                }
            }
            if (count($parts) === 1) {
                foreach ($underscore_prefixes as $prefix => $packages) {
                    $prefix = (string)$prefix;
                    if (\str_starts_with($name, $prefix . '_')) {
                        foreach ($packages as $package) {
                            $used[$package] = true;
                        }
                    }
                }
            }
        }
        $result = \array_map('strval', \array_keys($used));
        \sort($result, \SORT_STRING);
        return $result;
    }

    /**
     * Returns true if the namespace of a function is in the project's own namespace or in one of a package that is needed anyway
     * (the longest psr-4/psr-0 prefix of it maps to no dev package): Filament's `Filament\Support\get_model_label()` is in
     * `packages/support`, which directory_list has, although the dev package filament/support (a symlink in vendor/) declares it too.
     *
     * @param array<string,list<string>> $prefixes
     */
    private static function isInNamespaceWithoutDevPackages(string $function, array $prefixes): bool
    {
        $parts = \explode('\\', $function);
        for ($i = count($parts) - 1; $i >= 1; $i--) {
            $prefix = \implode('\\', \array_slice($parts, 0, $i));
            if (isset($prefixes[$prefix])) {
                return count($prefixes[$prefix]) === 0;
            }
        }
        return false;
    }

    /**
     * Reads the functions and constants that the autoload.files of the packages that only require-dev needs declare (and the files that
     * those include, in the package), textually: a package with only autoload.files (`function format()` in `namespace Acme\Helpers;`)
     * has no namespace prefix, and is used if the code imports or calls them (`use function Acme\Helpers\format;`).
     *
     * @param array<string,bool> $needed
     * @return array<string,string> maps the lowercase fully qualified names of namespaced functions and constants to their packages
     */
    private static function readFunctionsOfDevPackages(InstalledPackages $installed, array $needed): array
    {
        $result = [];
        foreach ($installed->getNames() as $name) {
            $files = $installed->getPackage($name)['autoload']['files'] ?? null;
            if (isset($needed[$name]) || !is_array($files) || count($files) === 0) {
                continue;
            }
            $path = $installed->getInstallPath($name);
            foreach (self::autoloadPaths(['files' => $files], $path) as [$absolute, $_]) {
                foreach (self::findIncludedPackageFiles($absolute, $path) as $file) {
                    $contents = self::readFile($file);
                    // (Only namespaced functions and constants: the code refers to a global function unqualified, which is not searched for)
                    if ($contents === null || !\preg_match('/^\s*namespace\s+([A-Za-z_][\w\\\\]*)\s*[;{]/m', $contents, $namespace_match) ||
                        !\preg_match_all('/^\s*(?:function\s+&?\s*([A-Za-z_]\w*)\s*\(|const\s+([A-Za-z_]\w*)\s*=)/m', $contents, $matches, \PREG_SET_ORDER)) {
                        continue;
                    }
                    $namespace = \strtolower($namespace_match[1]);
                    foreach ($matches as $match) {
                        $declared = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
                        $result["$namespace\\" . \strtolower($declared)] ??= $name;
                    }
                }
            }
        }
        return $result;
    }

    /** @var list<string> regexes of the global class names of the packages that only require-dev needs (see prepareGlobalClassSearch()) */
    private array $global_class_regexes = [];

    /** @var array<string,true> the global class names of these packages that the first-party files without a namespace use (lowercase) */
    private array $global_class_names = [];

    /**
     * Prepares the search for the global class names of the packages that only require-dev needs (classes without a namespace in
     * autoload_classmap.php, such as `TCPDF`, and PEAR-style psr-0 prefixes such as `Less_`) in the first-party files without a namespace,
     * which use them unqualified (`new TCPDF()`). scanFirstPartyCode() searches for these names only, which is much faster than collecting
     * every unqualified class name. (In a namespaced file, an unqualified class name is relative to the namespace unless it is imported,
     * and imports are read anyway.)
     */
    private function prepareGlobalClassSearch(InstalledPackages $installed): void
    {
        $needed = $installed->computeClosure(is_array($this->composer['require'] ?? null) ? $this->composer['require'] : []);
        $alternatives = [];
        foreach ($this->readClassmapPackages($installed) as $class => $package) {
            $class = (string)$class;
            if (!\str_contains($class, '\\') && !isset($needed[$package])) {
                $alternatives[] = \preg_quote($class, '/');
            }
        }
        foreach ($installed->getNames() as $name) {
            $entries = $installed->getPackage($name)['autoload']['psr-0'] ?? null;
            if (isset($needed[$name]) || !is_array($entries)) {
                continue;
            }
            foreach (self::stringKeys($entries) as $prefix) {
                if ($prefix !== '' && !\str_contains($prefix, '\\')) {
                    $alternatives[] = \preg_quote(\rtrim($prefix, '_'), '/') . '_\w+';
                }
            }
        }
        \sort($alternatives, \SORT_STRING);
        foreach (\array_chunk(\array_values(\array_unique($alternatives)), 1000) as $chunk) {
            $this->global_class_regexes[] = '/(?<![\w\\\\$>])(' . \implode('|', $chunk) . ')\b/i';
        }
    }

    /**
     * Reads `<vendor-dir>/composer/autoload_classmap.php` (as text: it is not included) for the packages of classes that are autoloaded
     * through a `classmap` (such as PHPUnit's), which have no namespace prefix in installed.json.
     *
     * @return array<string,string> maps lowercase class names to the names of their packages
     */
    private function readClassmapPackages(InstalledPackages $installed): array
    {
        if ($this->vendor_dir === null) {
            return [];
        }
        $contents = self::readFile($this->absolute($this->vendor_dir) . '/composer/autoload_classmap.php');
        if ($contents === null || !\preg_match_all("@^\\s*'((?:[^'\\\\]|\\\\.)+)' => \\\$vendorDir \\. '/([^/']+/[^/']+)/([^']*)'@m", $contents, $matches, \PREG_SET_ORDER)) {
            return [];
        }
        $packages_by_directory = [];
        foreach ($installed->getNames() as $name) {
            $relative = $this->vendorRelative($installed->getInstallPath($name));
            if ($relative !== null && str_starts_with($relative, $this->vendor_dir . '/')) {
                $packages_by_directory[\substr($relative, \strlen($this->vendor_dir) + 1)] = $name;
            }
        }
        $result = [];
        foreach ($matches as [, $class, $directory, $file]) {
            $package = $packages_by_directory[$directory] ?? null;
            // (Not the stubs of polyfills such as symfony/polyfill-php80/Resources/stubs/Stringable.php: code that names
            // Stringable or ValueError doesn't need the polyfill, which only declares them for older PHP versions)
            if ($package !== null && !\str_contains($file, 'Resources/stubs/')) {
                $result[\strtolower(\str_replace('\\\\', '\\', $class))] = $package;
            }
        }
        return $result;
    }

    /** @var ?array{0:array<string,true>,1:array<string,true>,2:array<string,true>} [the referenced names, the declared classes, the imported names] (lowercase), see scanFirstPartyCode() */
    private ?array $first_party_code = null;

    /** @var int the number of calls of class_alias() with literal class names in the first-party code */
    public int $class_alias_count = 0;

    /**
     * Reads the first-party files that are analyzed once, and collects (lowercase):
     *
     * - the names that they refer to: `use` statements (also of one name, e.g. `use Tracy;`), qualified names (`Tracy\Helpers`, `\Foo\Bar`),
     *   and fully qualified names of global classes (`\TCPDF`),
     * - the classes, interfaces, traits and enums that they declare,
     * - the number of class_alias() calls with literal class names (class_alias_count).
     *
     * This is a textual scan (comments and strings count too), which is good enough to decide which packages are needed.
     *
     * @return array{0:array<string,true>,1:array<string,true>,2:array<string,true>} [the referenced names, the declared classes, the imported names]
     */
    public function scanFirstPartyCode(): array
    {
        if ($this->first_party_code !== null) {
            return $this->first_party_code;
        }
        $referenced = [];
        $declared = [];
        $imported = [];
        $class_alias_count = 0;
        $global_class_regexes = $this->global_class_regexes;
        $global_class_names = [];
        $this->forEachFirstPartyFile(static function (string $path) use (&$referenced, &$declared, &$imported, &$class_alias_count, $global_class_regexes, &$global_class_names): void {
            $contents = self::readFile($path);
            if ($contents === null) {
                return;
            }
            // The classes that the project declares itself (PHPWord has a copy of PclZip, which a dev package also provides)
            if (\preg_match_all('/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_]\w*)/m', $contents, $declarations)) {
                $namespace = \preg_match('/^\s*namespace\s+([A-Za-z_][\w\\\\]*)\s*[;{]/m', $contents, $namespace_match) ? $namespace_match[1] . '\\' : '';
                foreach ($declarations[1] as $class) {
                    $declared[\strtolower($namespace . $class)] = true;
                }
            }
            if (\stripos($contents, 'class_alias') !== false) {
                $class_alias_count += \preg_match_all('/\bclass_alias\s*\(\s*(?:\'[^\']+\'|"[^"$]+"|\\\\?[A-Za-z_][\w\\\\]*::class)\s*,\s*(?:\'[^\']+\'|"[^"$]+"|\\\\?[A-Za-z_][\w\\\\]*::class)/i', $contents);
            }
            [$file_referenced, $file_imported] = self::extractReferencedNames($contents);
            $referenced += $file_referenced;
            $imported += $file_imported;
            if (count($global_class_regexes) > 0 && !\preg_match('/^\s*namespace\s+[A-Za-z_\\\\{]/m', $contents)) {
                foreach ($global_class_regexes as $regex) {
                    if (\preg_match_all($regex, $contents, $matches)) {
                        foreach ($matches[1] as $name) {
                            $global_class_names[\strtolower($name)] = true;
                        }
                    }
                }
            }
        });
        $this->global_class_names = $global_class_names;
        $this->class_alias_count = $class_alias_count;
        return $this->first_party_code = [$referenced, $declared, $imported];
    }

    /**
     * Extracts the names that PHP code refers to, textually (lowercase, without a leading backslash):
     *
     * - the names imported by `use` statements, with groups expanded (`use A\{B, C as D, function E\f}` imports `A\B`, `A\C` and `A\E\f`),
     * - qualified names (`Tracy\Helpers`, `\Foo\Bar`), and for a relative name whose first component is an imported alias
     *   (`use Foo\Bar as Baz; new Baz\Qux()`), also the name it resolves to (`Foo\Bar\Qux`),
     * - fully qualified names of global classes (`\TCPDF`).
     *
     * (The scan of the first-party code looks for the unqualified global class names of packages separately: prepareGlobalClassSearch().
     * In a namespaced file, an unqualified class name is imported, or of the project's own namespace, which is not in a package.)
     *
     * @return array{0:array<string,true>,1:array<string,true>} [all referenced names, the imported names]
     * @internal
     */
    public static function extractReferencedNames(string $contents): array
    {
        $referenced = [];
        $imported = [];
        $aliases = [];
        $namespace = \preg_match('/^\s*namespace\s+([A-Za-z_][\w\\\\]*)\s*[;{]/m', $contents, $namespace_match) ? \strtolower($namespace_match[1]) : '';
        // (Not the `use (...)` of closures. A trait `use` is read as an import too, which does no harm here.)
        if (\preg_match_all('/\buse\s+(?!\()([^;]*);/', $contents, $statements)) {
            foreach ($statements[1] as $statement) {
                foreach (self::parseUseStatement($statement) as [$name, $alias, $is_class]) {
                    $referenced[$name] = true;
                    $imported[$name] = true;
                    if ($is_class) {
                        $aliases[$alias] = $name;
                    }
                }
            }
        }
        if (\str_contains($contents, '\\') && \preg_match_all('/(?<![\w\\\\$])(\\\\?)([A-Za-z_]\w*(?:\\\\\w+)+)|\\\\([A-Z]\w*)\b/', $contents, $matches, \PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (($match[3] ?? '') !== '') {
                    $referenced[\strtolower($match[3])] = true;
                    continue;
                }
                $name = \strtolower($match[2]);
                $referenced[$name] = true;
                if ($match[1] === '') {
                    $parts = \explode('\\', $name, 2);
                    if (isset($aliases[$parts[0]])) {
                        $referenced[$aliases[$parts[0]] . '\\' . $parts[1]] = true;
                    } elseif ($namespace !== '') {
                        // A relative name in a namespace (`Service\Mail\Box` in `namespace Huge;`)
                        $referenced[$namespace . '\\' . $name] = true;
                    }
                }
            }
        }
        return [$referenced, $imported];
    }

    /** Names that are not classes where a class name can be written (types and keywords), lowercase */
    private const NOT_CLASS_NAMES = [
        'array' => true, 'bool' => true, 'callable' => true, 'false' => true, 'float' => true, 'int' => true, 'iterable' => true,
        'mixed' => true, 'never' => true, 'null' => true, 'object' => true, 'parent' => true, 'self' => true, 'static' => true,
        'string' => true, 'true' => true, 'void' => true, 'class' => true, 'function' => true, 'fn' => true, 'new' => true,
    ];

    /**
     * Extracts the class-like names that PHP code refers to, with PHP's tokenizer (lowercase, fully qualified), for the closure of the
     * parts of a huge package. Unlike extractReferencedNames(), this resolves every name like PHP does: a `use` at the top level
     * imports (the names of `imported`), a `use` in the body of a class uses traits (`use SharedTrait;` in `namespace Huge\Service;`
     * is `Huge\Service\SharedTrait`), and closures' `use (...)` refers to nothing. Unqualified and relative names are resolved through
     * the imports and the namespace. Comments are skipped, but doc comments count (Phan reads their types), and so do strings that
     * are fully qualified class names (`'Huge\Service\Gmail'`). Function calls (`foo(`), member names and declared names are skipped.
     * This over-approximates (an unqualified constant is read as a class name too), which only keeps more.
     *
     * @return array{0:array<string,true>,1:array<string,true>} [all referenced names, the imported names]
     * @internal
     */
    public static function extractResolvedNames(string $contents): array
    {
        $referenced = [];
        $imported = [];
        $aliases = [];
        $namespace = '';
        $resolve = static function (string $name) use (&$aliases, &$namespace): string {
            $name = \strtolower($name);
            if ($name[0] === '\\') {
                return \substr($name, 1);
            }
            if (\str_starts_with($name, 'namespace\\')) {
                return \ltrim($namespace . \substr($name, 9), '\\');
            }
            $parts = \explode('\\', $name, 2);
            if (isset($aliases[$parts[0]])) {
                return $aliases[$parts[0]] . (isset($parts[1]) ? '\\' . $parts[1] : '');
            }
            return $namespace === '' ? $name : "$namespace\\$name";
        };
        $tokens = \token_get_all($contents);
        $count = count($tokens);
        $depth = 0;
        // (The depths of the braces of the bodies of the classes, interfaces, traits and enums that are open)
        $class_body_depths = [];
        $class_keyword_seen = false;
        $previous = null;
        $next_significant = static function (int $i) use ($tokens, $count): int|string|null {
            for ($j = $i + 1; $j < $count; $j++) {
                $token = $tokens[$j];
                if (is_string($token)) {
                    return $token;
                }
                if ($token[0] !== \T_WHITESPACE && $token[0] !== \T_COMMENT && $token[0] !== \T_DOC_COMMENT) {
                    return $token[0];
                }
            }
            return null;
        };
        // (The nesting of `[` in an attribute group `#[...]`, 0 outside of one: there, a name before `(` is an attribute, not a function)
        $attribute_brackets = 0;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_string($token)) {
                if ($attribute_brackets > 0 && ($token === '[' || $token === ']')) {
                    $attribute_brackets += $token === '[' ? 1 : -1;
                }
                if ($token === '{') {
                    $depth++;
                    if ($class_keyword_seen) {
                        $class_body_depths[] = $depth;
                        $class_keyword_seen = false;
                    }
                } elseif ($token === '}') {
                    if (count($class_body_depths) > 0 && \end($class_body_depths) === $depth) {
                        \array_pop($class_body_depths);
                    }
                    $depth--;
                } elseif ($token === ';') {
                    // (`class` in `$x instanceof class` can't happen; this ends `abstract class Foo;` typos and enum cases)
                    $class_keyword_seen = false;
                }
                $previous = $token;
                continue;
            }
            [$id, $text] = $token;
            switch ($id) {
                case \T_WHITESPACE:
                case \T_COMMENT:
                    continue 2;
                case \T_ATTRIBUTE:
                    $attribute_brackets = 1;
                    break;
                case \T_DOC_COMMENT:
                    foreach (self::extractDocCommentTypeNames($text) as $name) {
                        $referenced[$resolve($name)] = true;
                    }
                    continue 2;
                case \T_CURLY_OPEN:
                case \T_DOLLAR_OPEN_CURLY_BRACES:
                    $depth++;
                    break;
                case \T_CONSTANT_ENCAPSED_STRING:
                    $value = \str_replace('\\\\', '\\', \substr($text, 1, -1));
                    if (\str_contains($value, '\\') && \preg_match('/^\\\\?[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)+$/D', $value)) {
                        $referenced[\strtolower(\ltrim($value, '\\'))] = true;
                    }
                    break;
                case \T_NAMESPACE:
                    $next = $next_significant($i);
                    if ($next === \T_STRING || $next === \T_NAME_QUALIFIED) {
                        for ($j = $i + 1; $j < $count && (!is_array($tokens[$j]) || ($tokens[$j][0] !== \T_STRING && $tokens[$j][0] !== \T_NAME_QUALIFIED)); $j++) {
                        }
                        $namespace = \strtolower((string)$tokens[$j][1]);
                        $i = $j;
                    } elseif ($next === '{') {
                        $namespace = '';
                    }
                    $aliases = [];
                    break;
                case \T_CLASS:
                case \T_INTERFACE:
                case \T_TRAIT:
                case \T_ENUM:
                    if ($previous !== \T_DOUBLE_COLON) {
                        $class_keyword_seen = true;
                    }
                    break;
                case \T_USE:
                    if ($previous === ')' || (count($class_body_depths) > 0 && \end($class_body_depths) === $depth)) {
                        // The `use (...)` of a closure, or the use of traits, whose names are resolved below like other names
                        break;
                    }
                    $statement = '';
                    for ($j = $i + 1; $j < $count && $tokens[$j] !== ';'; $j++) {
                        $part = $tokens[$j];
                        if (is_string($part)) {
                            $statement .= $part;
                        } else {
                            $statement .= $part[0] === \T_WHITESPACE || $part[0] === \T_COMMENT || $part[0] === \T_DOC_COMMENT ? ' ' : $part[1];
                        }
                    }
                    foreach (self::parseUseStatement($statement) as [$name, $alias, $is_class]) {
                        $referenced[$name] = true;
                        $imported[$name] = true;
                        if ($is_class) {
                            $aliases[$alias] = $name;
                        }
                    }
                    // (The next token is the `;`)
                    $i = $j - 1;
                    break;
                case \T_NAME_FULLY_QUALIFIED:
                case \T_NAME_QUALIFIED:
                case \T_NAME_RELATIVE:
                    if ($id === \T_NAME_QUALIFIED && $previous !== \T_NAMESPACE) {
                        // (Also the name as written, as extractReferencedNames() does)
                        $referenced[\strtolower($text)] = true;
                    }
                    $referenced[$resolve($text)] = true;
                    break;
                case \T_STRING:
                    if (in_array($previous, [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON, \T_FUNCTION, \T_CONST, \T_CLASS, \T_INTERFACE,
                        \T_TRAIT, \T_ENUM, \T_GOTO, \T_AS, \T_INSTEADOF, \T_CASE, '&'], true) ||
                        isset(self::NOT_CLASS_NAMES[\strtolower($text)])) {
                        break;
                    }
                    if ($previous !== \T_NEW && $attribute_brackets === 0 && $next_significant($i) === '(') {
                        // A call of a function
                        break;
                    }
                    $referenced[$resolve($text)] = true;
                    break;
            }
            $previous = $id;
        }
        return [$referenced, $imported];
    }

    /**
     * @return list<string> the class-like names in the types of the tags of a doc comment (`@param`, `@return`, `@var`, `@throws`,
     * `@property`, `@method`, `@mixin`, `@extends`, `@implements`, `@use`, also with a `phan-`, `psalm-` or `phpstan-` prefix), as written
     * (the type is the text up to the first space outside of `<>`, `{}` and `()`, without the description)
     */
    private static function extractDocCommentTypeNames(string $comment): array
    {
        if (!\preg_match_all('/@(?:(?:phan|psalm|phpstan)-)?(?:param|return|var|throws|property(?:-read|-write)?|method|mixin|extends|implements|use|template-extends|template-implements|template-use)\s+(?:static\s+)?((?:[^\s<({]|<[^>\r\n]*>|\{[^}\r\n]*\}|\([^)\r\n]*\))+)/i', $comment, $matches)) {
            return [];
        }
        $result = [];
        foreach ($matches[1] as $type) {
            if (\preg_match_all('/(?<![\w\\\\$-])\\\\?[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*(?![\w\\\\-])/', $type, $names)) {
                foreach ($names[0] as $name) {
                    if (!isset(self::NOT_CLASS_NAMES[\strtolower($name)])) {
                        $result[] = $name;
                    }
                }
            }
        }
        return $result;
    }

    /**
     * Parses the text of a `use` statement (without `use` and `;`).
     *
     * @return list<array{0:string,1:string,2:bool}> [the imported name (lowercase), its alias (lowercase), whether it imports a class or namespace]
     */
    private static function parseUseStatement(string $statement): array
    {
        $statement = \trim($statement);
        $kind_is_class = true;
        if (\preg_match('/^(function|const)\s+/i', $statement, $kind_match)) {
            $kind_is_class = false;
            $statement = \substr($statement, \strlen($kind_match[0]));
        }
        $prefix = '';
        $brace = \strpos($statement, '{');
        if ($brace !== false) {
            $prefix = \trim(\substr($statement, 0, $brace), " \t\r\n\\");
            $end = \strrpos($statement, '}');
            $statement = \substr($statement, $brace + 1, ($end !== false && $end > $brace ? $end : \strlen($statement)) - $brace - 1);
        }
        $result = [];
        foreach (\explode(',', $statement) as $item) {
            if (!\preg_match('/^\s*(?:(function|const)\s+)?\\\\?([A-Za-z_]\w*(?:\\\\\w+)*)(?:\s+as\s+([A-Za-z_]\w*))?\s*$/iD', $item, $item_match)) {
                continue;
            }
            $name = $prefix !== '' ? $prefix . '\\' . $item_match[2] : $item_match[2];
            $name = \strtolower(\ltrim($name, '\\'));
            $alias = ($item_match[3] ?? '') !== '' ? $item_match[3] : \substr((string)\strrchr('\\' . $name, '\\'), 1);
            $result[] = [$name, \strtolower($alias), $kind_is_class && ($item_match[1] ?? '') === ''];
        }
        return $result;
    }

    /** A package that is only required indirectly is "huge" if it has more PHP files than this: only the parts that the project uses are parsed (changed by tests) */
    public static int $huge_package_files = 5000;

    /** @var list<string> descriptions of the huge packages of which only parts are parsed */
    public array $huge_packages = [];

    /**
     * For a package that is only required indirectly and is huge (e.g. google/apiclient-services, with 38,000 files for all of Google's APIs),
     * returns the autoload paths of the parts that the project's code uses: for each psr-4 prefix (e.g. `Google\Service\`), the directory and
     * the file of each next namespace component that the code refers to (`Google\Service\Gmail` → `src/Gmail/` and `src/Gmail.php`),
     * and the `files` of its autoload. Returns null for a package that is not huge (all of its autoload paths are used).
     *
     * @param array<string,mixed> $package the entry of installed.json
     * @param array<string,bool> $needed the packages that are parsed (needed outside of development, or used by the code)
     * @return ?list<array{0:string,1:string}> [absolute path, autoload section]
     */
    private function getUsedPartsOfHugePackage(string $name, array $package, string $path, InstalledPackages $installed, array $needed): ?array
    {
        $autoload = $package['autoload'] ?? null;
        $psr4 = is_array($autoload) && is_array($autoload['psr-4'] ?? null) ? $autoload['psr-4'] : [];
        if (count($psr4) === 0 || isset($autoload['psr-0']) || isset($autoload['classmap'])) {
            // (Only psr-4 namespaces can be split this way)
            return null;
        }
        $count = 0;
        PHPFileFinder::walk([$path], self::$huge_package_files * 3, static function (string $_, string $extension) use (&$count): bool {
            if (\strtolower($extension) === 'php') {
                $count++;
            }
            return $count <= self::$huge_package_files;
        });
        if ($count <= self::$huge_package_files) {
            return null;
        }
        $prefixes = [];
        foreach ($psr4 as $prefix => $_) {
            $prefix = \strtolower(\trim((string)$prefix, '\\'));
            if ($prefix === '') {
                return null;
            }
            $prefixes[] = $prefix;
        }
        // The names that the parsed code refers to: the project's code, and the packages that are parsed and require this one
        // (a method of google/apiclient can return a class of any part of google/apiclient-services)
        [$referenced, , $imported] = $this->scanFirstPartyCode();
        foreach ($installed->getNames() as $other) {
            $require = $installed->getPackage($other)['require'] ?? null;
            if ($other === $name || !isset($needed[$other]) || !is_array($require) || !isset(\array_change_key_case($require)[$name])) {
                continue;
            }
            $other_path = $installed->getInstallPath($other);
            foreach (self::autoloadPaths($installed->getPackage($other)['autoload'] ?? null, $other_path) as [$absolute, $_]) {
                if (!self::addReferencesOfPath($absolute, $referenced, $imported)) {
                    $this->keepWholeHugePackage($name, 'the packages that require it are too large to scan');
                    return null;
                }
            }
        }
        // Its autoload files, and the files that they include, are parsed too (`function make_mail(): Mail` in `namespace Huge\Service;`)
        foreach (self::autoloadPaths(['files' => $autoload['files'] ?? []], $path) as [$absolute, $_]) {
            foreach (self::findIncludedPackageFiles($absolute, $path) as $file) {
                if (!self::addReferencesOfPath($file, $referenced, $imported)) {
                    $this->keepWholeHugePackage($name, 'its autoload files are too large to scan');
                    return null;
                }
            }
        }
        foreach ($imported as $imported_name => $_) {
            $imported_name = (string)$imported_name;
            foreach ($prefixes as $prefix) {
                if ($imported_name === $prefix || \str_starts_with($prefix, $imported_name . '\\')) {
                    // An import of the package's namespace (or of a namespace containing it) doesn't tell which parts are used:
                    // `use Google\Service as S; new S\Gmail()` is not resolved further. Parse all of it.
                    $this->keepWholeHugePackage($name, "a file imports its namespace $imported_name");
                    return null;
                }
            }
        }
        // The parts (the files and directories directly in the psr-4 directories), by their lowercase names
        $parts = [];
        foreach ($psr4 as $directories) {
            foreach (is_array($directories) ? $directories : [$directories] as $directory) {
                if (!is_string($directory)) {
                    continue;
                }
                $base = InstalledPackages::normalizeAbsolutePath($path . '/' . $directory);
                foreach (self::scanDirectory($base) as $entry) {
                    $component = \strtolower((string)(\preg_replace('/\.php$/iD', '', $entry) ?? $entry));
                    $parts[$component][] = "$base/$entry";
                }
            }
        }
        // Keep the parts that a parsed file refers to, including the kept parts themselves (to a fixpoint:
        // a kept part can extend or return a class of another part)
        $kept = [];
        $queue = [];
        $add_references = /** @param array<string,true> $names */ static function (array $names) use ($prefixes, $parts, &$kept, &$queue): void {
            foreach ($names as $referenced_name => $_) {
                $referenced_name = (string)$referenced_name;
                foreach ($prefixes as $prefix) {
                    if (\str_starts_with($referenced_name, $prefix . '\\')) {
                        $component = \explode('\\', \substr($referenced_name, \strlen($prefix) + 1))[0];
                        if (isset($parts[$component]) && !isset($kept[$component])) {
                            $kept[$component] = true;
                            $queue[] = $component;
                        }
                    }
                }
            }
        };
        $add_references($referenced);
        $scanned_files = 0;
        while (count($queue) > 0) {
            $component = \array_pop($queue);
            $part_referenced = [];
            $part_imported = [];
            foreach ($parts[$component] as $part_path) {
                if (!self::addReferencesOfPath($part_path, $part_referenced, $part_imported, $scanned_files)) {
                    $this->keepWholeHugePackage($name, 'the parts that the code uses are too large to scan');
                    return null;
                }
            }
            $add_references($part_referenced);
        }
        $result = [];
        foreach (self::autoloadPaths(['files' => $autoload['files'] ?? []], $path) as $entry) {
            $result[] = $entry;
        }
        $used = [];
        foreach ($kept as $component => $_) {
            foreach ($parts[(string)$component] as $part_path) {
                $result[] = [$part_path, 'psr-4'];
                $used[(string)\preg_replace('/\.php$/iD', '', \basename($part_path))] = true;
            }
        }
        \usort($result, /**
             * @param array{0:string,1:string} $a
             * @param array{0:string,1:string} $b
             */ static fn(array $a, array $b): int => \strcmp($a[0], $b[0]));
        \ksort($used, \SORT_STRING);
        $this->huge_packages[] = "$name (more than " . \number_format(self::$huge_package_files) . ' PHP files): only ' .
            (count($used) > 0 ? 'the parts that the parsed code uses (' . \implode(', ', self::stringKeys($used)) . ')' : 'its autoload files, since the parsed code does not use its namespace');
        return $result;
    }

    /** The most files that are read to find the parts of a huge package that are used */
    public static int $max_huge_package_scanned_files = 20000;

    /**
     * Adds the names that the PHP files of a directory (or a file) refer to.
     *
     * @param array<string,true> $referenced
     * @param array<string,true> $imported
     * @return bool false if $max_huge_package_scanned_files would be exceeded, or the walk of a directory stopped at its limit (an incomplete scan)
     */
    private static function addReferencesOfPath(string $path, array &$referenced, array &$imported, int &$scanned_files = 0): bool
    {
        $files = [];
        if (\is_file($path)) {
            $files[] = $path;
        } elseif (\is_dir($path)) {
            PHPFileFinder::walk([$path], self::$max_huge_package_scanned_files * 2, static function (string $file, string $extension) use (&$files): bool {
                if (\strtolower($extension) === 'php') {
                    $files[] = $file;
                }
                return count($files) <= self::$max_huge_package_scanned_files;
            }, PHPFileFinder::MODE_DIRECTORY_LIST);
            if (PHPFileFinder::reachedLimit()) {
                // (The walk stopped at its limit of directory entries: files that were not seen may refer to other parts)
                return false;
            }
        }
        $scanned_files += count($files);
        if ($scanned_files > self::$max_huge_package_scanned_files) {
            return false;
        }
        foreach ($files as $file) {
            $contents = self::readFile($file);
            if ($contents === null) {
                continue;
            }
            [$file_referenced, $file_imported] = self::extractResolvedNames($contents);
            $referenced += $file_referenced;
            $imported += $file_imported;
        }
        return true;
    }

    /**
     * Returns a file of a package's autoload.files and the files of the package that it includes, recursively (as addVendorPath() follows them).
     *
     * @return list<string> absolute paths
     */
    private static function findIncludedPackageFiles(string $file, string $package_path): array
    {
        $package_prefix = InstalledPackages::normalizeAbsolutePath($package_path) . '/';
        $result = [];
        $queue = [[InstalledPackages::normalizeAbsolutePath($file), 0]];
        while (count($queue) > 0 && count($result) < self::MAX_FOLLOWED_VENDOR_FILES) {
            /** @var string $current */
            [$current, $depth] = \array_shift($queue);
            if (isset($result[$current]) || !\is_file($current)) {
                continue;
            }
            $result[$current] = true;
            $node = $depth < self::MAX_VENDOR_INCLUDE_DEPTH ? StaticIncludeResolver::parseFile($current, true) : null;
            if (!$node) {
                continue;
            }
            foreach (StaticIncludeResolver::findIncludes($node, $current)[0] as $included) {
                $included = InstalledPackages::normalizeAbsolutePath($included);
                if (str_starts_with($included, $package_prefix) && !\str_contains(\substr($included, \strlen($package_prefix) - 1), '/vendor/')) {
                    $queue[] = [$included, $depth + 1];
                }
            }
        }
        return \array_map('strval', \array_keys($result));
    }

    /**
     * Records that all of a huge package is parsed (with a hint that it can be narrowed by hand).
     */
    private function keepWholeHugePackage(string $name, string $reason): void
    {
        $this->huge_packages[] = "$name (more than " . \number_format(self::$huge_package_files) .
            " PHP files): all of it, since $reason (narrow its entries of directory_list by hand to the parts that the code uses)";
    }

    /**
     * Calls $callback with the absolute path of each first-party PHP file that is analyzed
     * (in the first-party directories and files, not in tests, third-party code or what exclude_file_regex excludes).
     *
     * @param \Closure(string):void $callback
     */
    private function forEachFirstPartyFile(\Closure $callback): void
    {
        $walker = $this->walker;
        if (!$walker) {
            return;
        }
        $extensions = \array_merge(['php'], \array_map('strtolower', \array_keys($this->other_extensions)));
        foreach ($walker->order as $dir) {
            if ($dir === '') {
                // The files at the top level: only if a first-party directory covers the project root (classmap ".", psr-4 "",
                // --init-analyze-dir .). The files of file_list are scanned below, once.
                if (!isset($this->directories['.'])) {
                    continue;
                }
                foreach (self::scanDirectory($this->root) as $entry) {
                    if (!isset($this->files[$entry]) && in_array(\strtolower(\pathinfo($entry, \PATHINFO_EXTENSION)), $extensions, true) &&
                        !$this->isExcludedByPatterns($entry) && \is_file($this->root . '/' . $entry)) {
                        $callback($this->root . '/' . $entry);
                    }
                }
                continue;
            }
            if (!$this->isCovered($dir) || $this->isInThirdParty($dir) || $this->isExcludedByPatterns($dir . '/') ||
                ($this->vendor_dir !== null && self::isInDirectory($dir, $this->vendor_dir))) {
                continue;
            }
            if (($walker->php_files[$dir] ?? 0) === 0 && !isset($walker->other_files[$dir])) {
                continue;
            }
            $absolute = $this->absolute($dir);
            foreach (self::scanDirectory($absolute) as $entry) {
                // (Not a file that exclude_file_regex excludes, such as src/FooTest.php of exclude-from-classmap `src/*Test.php`,
                // unless it is kept in file_list)
                if (in_array(\strtolower(\pathinfo($entry, \PATHINFO_EXTENSION)), $extensions, true) && \is_file("$absolute/$entry") &&
                    (!$this->isExcludedByPatterns("$dir/$entry") || isset($this->forced_files["$dir/$entry"]))) {
                    $callback("$absolute/$entry");
                }
            }
        }
        foreach ($this->files as $file => $_) {
            $file = (string)$file;
            // The files that the walk above did not read: at the top level, outside of the first-party directories,
            // and those kept in file_list whose directory exclude_file_regex excludes (forced_files)
            if (!\str_contains($file, '/') || !$this->isCoveredByDirectory($file) ||
                (isset($this->forced_files[$file]) && $this->isExcludedByPatterns(\dirname($file) . '/'))) {
                $callback($this->absolute($file));
            }
        }
    }

    /**
     * Returns true if the path is in one of the first-party directories (not counting the files of file_list)
     */
    private function isCoveredByDirectory(string $path): bool
    {
        foreach ($this->directories as $dir => $_) {
            $dir = (string)$dir;
            if (self::isInDirectory($path, $dir)) {
                return true;
            }
        }
        return false;
    }

    /** The most files that are followed from the `files` of the autoload sections of packages */
    public const MAX_FOLLOWED_VENDOR_FILES = 3000;

    /** @var array<string,true> the files of packages whose includes were followed (absolute, normalized) */
    private array $followed_vendor_paths = [];

    /** How deep the includes of a package's autoload.files are followed (loader.php → bootstrap.php → functions.php is depth 2) */
    public const MAX_VENDOR_INCLUDE_DEPTH = 5;

    /**
     * @param array<string,true> $directories
     * @param array<string,true> $files
     * @param ?string $package_path for a file of `autoload.files`, the directory of its package: the files that it includes in that directory
     * (e.g. thecodingmachine/safe's `generated/json.php`, which requires `generated/8.1/json.php`) are added too
     */
    private function addVendorPath(string $absolute, string $tests_regex, array &$directories, array &$files, ?string $package_path = null, int $depth = 0): void
    {
        $normalized = InstalledPackages::normalizeAbsolutePath($absolute);
        if ($package_path !== null && \is_file($absolute) && !isset($this->followed_vendor_paths[$normalized]) &&
            $depth <= self::MAX_VENDOR_INCLUDE_DEPTH && count($this->followed_vendor_paths) < self::MAX_FOLLOWED_VENDOR_FILES) {
            // (Each file once: this also ends cycles such as loader.php → functions.php → loader.php)
            $this->followed_vendor_paths[$normalized] = true;
            $node = StaticIncludeResolver::parseFile($absolute, true);
            if ($node) {
                $package_prefix = InstalledPackages::normalizeAbsolutePath($package_path) . '/';
                foreach (StaticIncludeResolver::findIncludes($node, $absolute)[0] as $included) {
                    $included = InstalledPackages::normalizeAbsolutePath($included);
                    // (Not into a vendor directory bundled in the package, such as rector/rector's vendor/autoload.php)
                    if (str_starts_with($included, $package_prefix) && !\str_contains(\substr($included, \strlen($package_prefix) - 1), '/vendor/')) {
                        $this->addVendorPath($included, $tests_regex, $directories, $files, $package_path, $depth + 1);
                    }
                }
            }
        }
        $relative = $this->vendorRelative($absolute);
        if ($relative === null || $relative === '.') {
            return;
        }
        if (\is_dir($absolute)) {
            // (Skip a directory that exclude_file_regex excludes, e.g. a package that maps its tests in autoload)
            if (!\preg_match($tests_regex, $relative . '/')) {
                $directories[$relative] = true;
            }
        } elseif (\is_file($absolute)) {
            if (!\preg_match($tests_regex, $relative)) {
                $files[$relative] = true;
            }
        }
    }

    /**
     * @return ?array<mixed,mixed>
     */
    private static function readJson(string $path): ?array
    {
        $contents = self::readFile($path);
        if (!is_string($contents)) {
            return null;
        }
        $data = \json_decode($contents, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Reads a file without emitting warnings (Phan's error handler treats a warning as a crash, also with `@`).
     */
    public static function readFile(string $path): ?string
    {
        if (!\is_file($path)) {
            return null;
        }
        \set_error_handler(static function (): bool {
            return true;
        });
        try {
            $contents = \file_get_contents($path);
        } finally {
            \restore_error_handler();
        }
        return is_string($contents) ? $contents : null;
    }

    /**
     * @return list<string> the sorted entries of a directory other than `.` and `..` (none if it can't be read), without emitting warnings
     */
    public static function scanDirectory(string $dir): array
    {
        \set_error_handler(static function (): bool {
            return true;
        });
        try {
            $entries = \scandir($dir);
        } finally {
            \restore_error_handler();
        }
        if (!is_array($entries)) {
            return [];
        }
        return \array_values(\array_filter($entries, static fn(string $entry): bool => $entry !== '.' && $entry !== '..'));
    }

    /**
     * @return list<string> the first-party directories for directory_list (sorted, without those inside others)
     */
    public function getDirectoryList(): array
    {
        return \Phan\Config\Initializer::filterDirectoryAndFileList(self::stringKeys($this->directories), self::stringKeys($this->files), $this->getParsedExtensions())[0];
    }

    /**
     * @return list<string> the first-party files for file_list (sorted, without those inside first-party directories)
     */
    public function getFileList(): array
    {
        return \Phan\Config\Initializer::filterDirectoryAndFileList(self::stringKeys($this->directories), self::stringKeys($this->files), $this->getParsedExtensions())[1];
    }

    /**
     * @return list<string> the extensions that the generated config's analyzed_file_extensions has: `php` and the other extensions found in
     * the first-party directories (as spelled in the file names)
     */
    public function getParsedExtensions(): array
    {
        return \array_merge(['php'], \array_map('strval', \array_keys($this->other_extensions)));
    }
}
