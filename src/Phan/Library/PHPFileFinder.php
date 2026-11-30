<?php

declare(strict_types=1);

namespace Phan\Library;

use Closure;

use function closedir;
use function count;
use function fclose;
use function fopen;
use function fread;
use function is_dir;
use function is_link;
use function opendir;
use function readdir;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

/**
 * Cheaply walks directory trees to find PHP files, for `phan --init` and for the warnings
 * about directories of `directory_list` in which Phan found no files to parse.
 *
 * Directories of version control systems, of dependencies and of tests, and directories whose names start with `.`, are skipped,
 * symlinked directories are not followed, and the walk stops after a fixed number of directory entries.
 */
final class PHPFileFinder
{
    /**
     * Extensions other than `.php` that projects use for PHP source code that should be analyzed:
     * Drupal 7 and Backdrop (`.inc`, `.module`, `.install`, `.profile`, `.theme`, `.engine`), Roundcube (`.inc`), etc.
     *
     * Templates (`.phtml`, `.tpl.php`) and tests (`.test`) are deliberately not in this list.
     */
    public const OTHER_PHP_SOURCE_EXTENSIONS = ['inc', 'module', 'install', 'profile', 'theme', 'engine'];

    /** Names of directories that are not walked (in addition to names starting with `.`) */
    public const SKIPPED_DIRECTORY_NAMES = [
        'CVS' => true,
        'vendor' => true,
        'node_modules' => true,
        'bower_components' => true,
        'test' => true,
        'tests' => true,
        'Test' => true,
        'Tests' => true,
        'fixtures' => true,
        'Fixtures' => true,
    ];

    /** The maximum number of directory entries (files and directories) to look at in one walk */
    public const DEFAULT_MAX_ENTRIES = 100000;

    /** @var bool whether the last walk stopped because it saw DEFAULT_MAX_ENTRIES entries */
    private static $reached_limit = false;

    /**
     * Returns true if the walk done by the last call stopped before seeing all of the files.
     */
    public static function reachedLimit(): bool
    {
        return self::$reached_limit;
    }

    /**
     * Counts the files with one of the given extensions (case-insensitive) that start with `<?php` (after an optional `#!` line).
     *
     * @param list<string> $directories the directories to walk
     * @param list<string> $extensions lowercase extensions, without the `.`
     * @return array<string,int> maps each extension that was found to the number of PHP files with it, from the most common to the least common
     */
    public static function countPHPFilesByExtension(array $directories, array $extensions = self::OTHER_PHP_SOURCE_EXTENSIONS, int $max_entries = self::DEFAULT_MAX_ENTRIES): array
    {
        $extension_set = [];
        foreach ($extensions as $extension) {
            $extension_set[strtolower($extension)] = true;
        }
        $counts = [];
        self::walk($directories, $max_entries, static function (string $path, string $extension) use ($extension_set, &$counts): bool {
            if (isset($extension_set[$extension]) && self::startsWithPHPOpenTag($path)) {
                $counts[$extension] = ($counts[$extension] ?? 0) + 1;
            }
            return true;
        });
        \uksort($counts, static function (string $a, string $b) use ($counts): int {
            return ($counts[$b] <=> $counts[$a]) ?: \strcmp($a, $b);
        });
        return $counts;
    }

    /**
     * Calls $callback for each file, with its path and its lowercase extension, until the callback returns false.
     *
     * @param list<string> $directories
     * @param Closure(string,string):bool $callback
     */
    public static function walk(array $directories, int $max_entries, Closure $callback): void
    {
        self::$reached_limit = false;
        $remaining = $max_entries;
        $stack = \array_reverse($directories);
        while (count($stack) > 0) {
            $directory = \array_pop($stack);
            if (!is_dir($directory) || !\is_readable($directory)) {
                continue;
            }
            $handle = @opendir($directory);
            if (!$handle) {
                continue;
            }
            $entries = [];
            while (($entry = readdir($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    $entries[] = $entry;
                }
            }
            closedir($handle);
            \sort($entries);
            $subdirectories = [];
            $prefix = \rtrim($directory, '/\\') . '/';
            if ($prefix === './') {
                $prefix = '';
            }
            foreach ($entries as $entry) {
                if (--$remaining < 0) {
                    self::$reached_limit = true;
                    return;
                }
                $path = $prefix . $entry;
                if (is_dir($path)) {
                    if ($entry[0] !== '.' && !isset(self::SKIPPED_DIRECTORY_NAMES[$entry]) && !is_link($path)) {
                        $subdirectories[] = $path;
                    }
                    continue;
                }
                $dot = strrpos($entry, '.');
                if ($dot === false || $dot === 0) {
                    continue;
                }
                if (!$callback($path, strtolower(substr($entry, $dot + 1)))) {
                    return;
                }
            }
            foreach (\array_reverse($subdirectories) as $subdirectory) {
                $stack[] = $subdirectory;
            }
        }
    }

    /**
     * Returns true if the file starts with `<?php` (after an optional `#!` line, as in a script).
     */
    public static function startsWithPHPOpenTag(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return false;
        }
        $contents = fread($handle, 512);
        fclose($handle);
        if (!\is_string($contents)) {
            return false;
        }
        if (\str_starts_with($contents, '#!')) {
            $newline = strpos($contents, "\n");
            if ($newline === false) {
                return false;
            }
            $contents = substr($contents, $newline + 1);
        }
        return \preg_match('/^<\?php(?:\s|$)/iD', $contents) > 0;
    }

    /**
     * Formats counts such as `['inc' => 549, 'module' => 49]` as "549 .inc and 49 .module".
     *
     * @param array<string,int> $counts
     */
    public static function describeCounts(array $counts): string
    {
        $parts = [];
        foreach ($counts as $extension => $count) {
            $parts[] = "$count .$extension";
        }
        if (count($parts) <= 1) {
            return \implode('', $parts);
        }
        $last = \array_pop($parts);
        return \implode(', ', $parts) . " and $last";
    }
}
