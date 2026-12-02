<?php

declare(strict_types=1);

namespace Phan\Config\Init;

use Phan\Library\Paths;
use Phan\Library\PHPFileFinder;

use function count;
use function strrpos;
use function substr;

/**
 * Walks the directory tree of a project once for `phan --init`, and records for each directory what `phan --init` needs to know:
 * how many PHP files it has (by extension), whether it has files of tests, and the files that mark the copy of another project
 * (`composer.json`, a license file, `thirdpartylibs.xml`, ...).
 *
 * Directories whose names start with `.`, `node_modules` and `bower_components`, symlinked directories and the directories passed as
 * skipped are not entered. A symlinked directory that is a configured root (an autoload directory, which Phan follows), or that contains
 * one, is entered once: not if it leads to a directory that is walked anyway (in the project, or another root), or to one containing the
 * project. The walk stops after MAX_ENTRIES directory entries.
 * Nothing here emits PHP warnings (Phan's error handler treats a warning as a crash).
 *
 * @internal
 */
final class ProjectWalker
{
    /** The most directory entries (files and directories) that one walk reads */
    public const MAX_ENTRIES = 400000;

    /** Names of directories that are never entered */
    public const SKIPPED_DIRECTORY_NAMES = [
        'node_modules' => true,
        'bower_components' => true,
        'CVS' => true,
    ];

    /** Extensions (lowercase) other than `.php` that are counted, if the file starts with `<?php` */
    public const OTHER_EXTENSIONS = ['inc', 'module', 'install', 'profile', 'theme', 'engine', 'phtml'];

    public const MARKER_COMPOSER_JSON = 1;
    public const MARKER_LICENSE = 2;
    public const MARKER_README = 4;
    public const MARKER_COMPOSER_AUTOLOAD = 8;
    public const MARKER_THIRDPARTYLIBS_XML = 16;

    /** @var array<string,int> maps directories (relative, with `/`, '' for the root) to the number of `.php` files directly in them (not templates such as `*.blade.php`) */
    public array $php_files = [];

    /** @var array<string,array<string,int>> maps directories to the numbers of PHP files with other extensions directly in them (spelled as in the file names) */
    public array $other_files = [];

    /** @var array<string,int> maps directories to the number of PHP templates (`*.tpl.php`, as in Drupal 7 and Backdrop) directly in them */
    public array $template_files = [];

    /** @var array<string,int> maps directories to the number of files of tests directly in them (`*Test.php`, `*Spec.php`, `*.phpt`, `*.test`, ...) */
    public array $test_files = [];

    /** @var array<string,int> maps directories to the MARKER_* bits of the files directly in them */
    public array $markers = [];

    /** @var array<string,list<string>> maps directories to the names of their subdirectories that were walked */
    public array $subdirectories = [];

    /** @var list<string> the directories in the order of the walk (a directory before its subdirectories) */
    public array $order = [];

    /** @var bool whether the walk stopped at MAX_ENTRIES */
    public bool $reached_limit = false;

    /** @var array<string,array{0:int,1:int}>|null subtree totals of [PHP files (all extensions), test files], computed lazily */
    private ?array $totals = null;

    /**
     * @param string $root the absolute directory of the project
     * @param array<string,true> $skipped relative directories (with `/`) that are not entered (e.g. the vendor directory)
     * @param list<string> $outside_roots directories outside of the project that are walked too, as relative paths (`../src`)
     * or absolute paths (when there is no relative path, e.g. on another drive): their walked paths start with these
     * @param list<string> $configured_roots the relative directories that the configuration lists (e.g. autoload directories):
     * these and the directories that contain them are entered even if they are symlinks
     */
    public function __construct(
        private readonly string $root,
        private readonly array $skipped,
        private readonly int $max_entries = self::MAX_ENTRIES,
        private readonly array $outside_roots = [],
        array $configured_roots = []
    ) {
        foreach ($configured_roots as $configured_root) {
            $parts = \explode('/', $configured_root);
            for ($i = 1; $i <= count($parts); $i++) {
                $this->followed_links[\implode('/', \array_slice($parts, 0, $i))] = true;
            }
        }
    }

    /** @var array<string,true> the relative paths that are entered even if they are symlinks (the configured roots and their parents) */
    private array $followed_links = [];

    /** @var ?string the real path of the project (with a trailing `/`) */
    private ?string $real_root = null;

    /** @var list<string> the real paths of the outside roots and the symlinks that were entered (with a trailing `/`) */
    private array $walked_real_paths = [];

    /**
     * Returns true if the symlinked directory is to be entered: it is a configured root (or contains one), and its target
     * is neither in a directory that is walked anyway (in the project, or in another root or followed symlink) nor a directory
     * that contains the project.
     */
    private function shouldFollowLink(string $relative, string $absolute): bool
    {
        if (!isset($this->followed_links[$relative])) {
            return false;
        }
        $target = self::realPath($absolute);
        if ($target === null || $this->real_root === null || \str_starts_with($this->real_root, $target)) {
            return false;
        }
        if (\str_starts_with($target, $this->real_root) && $this->isWalkedPath(\substr($target, \strlen($this->real_root)))) {
            return false;
        }
        foreach ($this->walked_real_paths as $walked) {
            if (\str_starts_with($target, $walked) || \str_starts_with($walked, $target)) {
                return false;
            }
        }
        $this->walked_real_paths[] = $target;
        return true;
    }

    /**
     * Returns true if the walk enters a directory of the project without symlinks (relative, with a trailing `/`): none of its
     * components starts with `.`, is skipped by name or is a skipped directory.
     */
    private function isWalkedPath(string $relative): bool
    {
        $path = '';
        foreach (\explode('/', \rtrim($relative, '/')) as $part) {
            $path = $path === '' ? $part : "$path/$part";
            if ($part === '' || $part[0] === '.' || isset(self::SKIPPED_DIRECTORY_NAMES[$part]) || isset($this->skipped[$path])) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return ?string the real path with `/` and a trailing `/`, or null if it can't be resolved
     */
    private static function realPath(string $path): ?string
    {
        $real = \realpath($path);
        return $real === false ? null : \rtrim(\str_replace('\\', '/', $real), '/') . '/';
    }

    /**
     * Walks the project.
     */
    public function walk(): void
    {
        $remaining = $this->max_entries;
        $this->real_root = self::realPath($this->root);
        foreach ($this->outside_roots as $walked_root) {
            $real = self::realPath(Paths::isAbsolutePath($walked_root) ? $walked_root : $this->root . '/' . $walked_root);
            if ($real !== null) {
                $this->walked_real_paths[] = $real;
            }
        }
        // (The project first, then the directories outside of it)
        /** @var list<string> $stack */
        $stack = \array_merge(\array_reverse($this->outside_roots), ['']);
        while (count($stack) > 0) {
            $relative = (string)\array_pop($stack);
            $this->order[] = $relative;
            $absolute = $relative === '' ? $this->root : (Paths::isAbsolutePath($relative) ? $relative : $this->root . '/' . $relative);
            $entries = self::readDirectory($absolute, $remaining, $this->reached_limit);
            \sort($entries, \SORT_STRING);
            $prefix = $relative === '' ? '' : $relative . '/';
            $subdirectories = [];
            $php = 0;
            $tests = 0;
            $markers = 0;
            foreach ($entries as $entry) {
                $path = $absolute . '/' . $entry;
                if (\is_dir($path)) {
                    if ($entry[0] === '.' || isset(self::SKIPPED_DIRECTORY_NAMES[$entry]) || isset($this->skipped[$prefix . $entry]) ||
                        (\is_link($path) && !$this->shouldFollowLink($prefix . $entry, $path))) {
                        continue;
                    }
                    $subdirectories[] = $entry;
                    continue;
                }
                $markers |= self::markerForFile($entry);
                $dot = strrpos($entry, '.');
                if ($dot === false || $dot === 0) {
                    continue;
                }
                $extension = substr($entry, $dot + 1);
                $lower = \strtolower($extension);
                if (self::isTestFileName($entry)) {
                    $tests++;
                }
                if ($lower === 'php') {
                    if (\preg_match('/\.tpl\.php$/iD', $entry)) {
                        $this->template_files[$relative] = ($this->template_files[$relative] ?? 0) + 1;
                    } elseif (!\preg_match('/\.blade\.php$/iD', $entry)) {
                        $php++;
                    }
                } elseif (\in_array($lower, self::OTHER_EXTENSIONS, true) && \is_file($path) && PHPFileFinder::startsWithPHPOpenTag($path)) {
                    $this->other_files[$relative][$extension] = ($this->other_files[$relative][$extension] ?? 0) + 1;
                }
            }
            if ($php > 0) {
                $this->php_files[$relative] = $php;
            }
            if ($tests > 0) {
                $this->test_files[$relative] = $tests;
            }
            if ($markers > 0) {
                $this->markers[$relative] = $markers;
            }
            if ($subdirectories) {
                $this->subdirectories[$relative] = $subdirectories;
            }
            if ($this->reached_limit) {
                break;
            }
            foreach (\array_reverse($subdirectories) as $subdirectory) {
                $stack[] = $prefix . $subdirectory;
            }
        }
    }

    /**
     * Returns true for the name of a file of tests: `FooTest.php`, `FooTestCase.php`, `FooSpec.php` (phpspec), `FooCest.php` (Codeception),
     * `foo.phpt` and `foo.test` (Drupal 7 and Backdrop's SimpleTest).
     */
    public static function isTestFileName(string $name): bool
    {
        return \preg_match('/(?:Test|TestCase|Spec|Cest)\.php$|\.(?:phpt|test)$/D', $name) > 0;
    }

    private static function markerForFile(string $name): int
    {
        $lower = \strtolower($name);
        if ($lower === 'composer.json') {
            return self::MARKER_COMPOSER_JSON;
        }
        if ($lower === 'thirdpartylibs.xml') {
            return self::MARKER_THIRDPARTYLIBS_XML;
        }
        if ($lower === 'autoload.php') {
            return self::MARKER_COMPOSER_AUTOLOAD;
        }
        if (\preg_match('/^(?:licen[cs]e|copying|mit-license)(?:[._-].*)?$/D', $lower)) {
            return self::MARKER_LICENSE;
        }
        if (\preg_match('/^readme(?:\..*)?$/D', $lower)) {
            return self::MARKER_README;
        }
        return 0;
    }

    /**
     * @return list<string> the names of the entries of the directory (other than `.` and `..`)
     */
    private static function readDirectory(string $directory, int &$remaining, bool &$reached_limit): array
    {
        \set_error_handler(static function (): bool {
            return true;
        });
        try {
            $handle = \opendir($directory);
            if (!$handle) {
                return [];
            }
            $entries = [];
            while (($entry = \readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if ($remaining <= 0) {
                    $reached_limit = true;
                    break;
                }
                $remaining--;
                $entries[] = (string)$entry;
            }
            \closedir($handle);
            return $entries;
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @return array<string,array{0:int,1:int}> maps each walked directory to the totals of [PHP files of any counted extension, test files] in it and below it
     */
    private function getTotals(): array
    {
        if ($this->totals !== null) {
            return $this->totals;
        }
        $totals = [];
        foreach (\array_reverse($this->order) as $dir) {
            $php = ($this->php_files[$dir] ?? 0) + \array_sum($this->other_files[$dir] ?? []);
            $tests = $this->test_files[$dir] ?? 0;
            $prefix = $dir === '' ? '' : $dir . '/';
            foreach ($this->subdirectories[$dir] ?? [] as $name) {
                [$sub_php, $sub_tests] = $totals[$prefix . $name] ?? [0, 0];
                $php += $sub_php;
                $tests += $sub_tests;
            }
            $totals[$dir] = [$php, $tests];
        }
        return $this->totals = $totals;
    }

    /**
     * Returns the number of PHP files (`.php` and the other counted extensions) in the directory and below it.
     */
    public function countPHPFiles(string $dir): int
    {
        return $this->getTotals()[$dir][0] ?? 0;
    }

    /**
     * Returns the number of test files in the directory and below it.
     */
    public function countTestFiles(string $dir): int
    {
        return $this->getTotals()[$dir][1] ?? 0;
    }

    /**
     * Returns true if the directory was walked.
     */
    public function hasDirectory(string $dir): bool
    {
        return isset($this->getTotals()[$dir]);
    }

    /**
     * @return array<string,int> the counts of PHP files with the other extensions in the directory and below it, skipping the directories for which $skip returns true
     * @param \Closure(string):bool $skip
     */
    public function countOtherExtensions(string $dir, \Closure $skip): array
    {
        $counts = [];
        $stack = [$dir];
        while (count($stack) > 0) {
            $current = \array_pop($stack);
            if ($skip($current)) {
                continue;
            }
            foreach ($this->other_files[$current] ?? [] as $extension => $count) {
                $counts[$extension] = ($counts[$extension] ?? 0) + $count;
            }
            $prefix = $current === '' ? '' : $current . '/';
            foreach ($this->subdirectories[$current] ?? [] as $name) {
                $stack[] = $prefix . $name;
            }
        }
        return $counts;
    }
}
