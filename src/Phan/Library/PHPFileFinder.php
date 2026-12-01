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
use function restore_error_handler;
use function set_error_handler;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

/**
 * Cheaply walks directory trees to find PHP files, for `phan --init` and for the warnings
 * about directories of `directory_list` in which Phan found no files to parse.
 *
 * There are two modes:
 *
 * - For `phan --init` (MODE_INIT), directories of version control systems, of dependencies and of tests,
 *   and directories whose names start with `.`, are skipped, and symlinked directories are not followed.
 * - For checking a directory of `directory_list` (MODE_DIRECTORY_LIST), the same directories are visited as by the walk of
 *   `CLI::directoryNameToFileList()` (which follows symlinks and skips nothing but what `exclude_file_regex` matches).
 *
 * In both modes, the walk stops after a fixed number of directory entries (which also ends symlink loops),
 * and only readable regular files (or symlinks to them) are passed to the callback.
 * Nothing here emits PHP warnings (Phan's error handler treats a warning as a crash).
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

    /** Names of directories that are not walked for `phan --init` (in addition to names starting with `.`) */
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

    /** Skip dependencies, tests, VCS and dot-directories, and don't follow symlinked directories (for `phan --init`) */
    public const MODE_INIT = 0;
    /** Visit the directories that the walk of `directory_list` visits */
    public const MODE_DIRECTORY_LIST = 1;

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
     * Counts the files with one of the given extensions (compared case-insensitively) that start with `<?php` (after an optional `#!` line).
     *
     * @param list<string> $directories the directories to walk
     * @param list<string> $extensions extensions without the `.`
     * @param int $mode MODE_INIT or MODE_DIRECTORY_LIST
     * @return array<string,int> maps each extension that was found, spelled as in the file names (e.g. `inc` and `INC` are counted separately),
     * to the number of PHP files with it, from the most common to the least common
     */
    public static function countPHPFilesByExtension(array $directories, array $extensions = self::OTHER_PHP_SOURCE_EXTENSIONS, int $max_entries = self::DEFAULT_MAX_ENTRIES, int $mode = self::MODE_INIT): array
    {
        $extension_set = [];
        foreach ($extensions as $extension) {
            $extension_set[strtolower($extension)] = true;
        }
        $counts = [];
        self::walk($directories, $max_entries, static function (string $path, string $extension) use ($extension_set, &$counts): bool {
            if (isset($extension_set[strtolower($extension)]) && self::startsWithPHPOpenTag($path)) {
                $counts[$extension] = ($counts[$extension] ?? 0) + 1;
            }
            return true;
        }, $mode);
        return self::sortCounts($counts);
    }

    /**
     * @param array<string,int> $counts
     * @return array<string,int> $counts from the most common to the least common (and by name)
     */
    public static function sortCounts(array $counts): array
    {
        \uksort($counts, static function (string $a, string $b) use ($counts): int {
            return ($counts[$b] <=> $counts[$a]) ?: \strcmp($a, $b);
        });
        return $counts;
    }

    /**
     * Calls $callback for each readable regular file (or symlink to one) with an extension, until the callback returns false.
     * The callback is passed the path of the file (the directory as given joined with `/`), its extension as spelled in the file name,
     * and its path relative to the directory of $directories that contains it, as a list of path components.
     *
     * At most $max_entries directory entries are read in all, also within one directory (reachedLimit() is then true and the result is partial).
     * The entries of each directory are visited in sorted order.
     *
     * @param list<string> $directories
     * @param Closure(string,string,list<string>):bool $callback
     * @param int $mode MODE_INIT or MODE_DIRECTORY_LIST
     */
    public static function walk(array $directories, int $max_entries, Closure $callback, int $mode = self::MODE_INIT): void
    {
        self::$reached_limit = false;
        $remaining = $max_entries;
        /** @var list<array{0:string,1:list<string>}> $stack */
        $stack = [];
        foreach (\array_reverse($directories) as $directory) {
            $stack[] = [$directory, []];
        }
        while (count($stack) > 0) {
            [$directory, $relative_parts] = \array_pop($stack);
            $entries = self::readDirectory($directory, $remaining);
            if ($entries === null) {
                continue;
            }
            \sort($entries, \SORT_STRING);
            $subdirectories = [];
            $prefix = \rtrim($directory, '/\\') . '/';
            if ($prefix === './') {
                $prefix = '';
            }
            foreach ($entries as $entry) {
                $path = $prefix . $entry;
                if (is_dir($path)) {
                    if ($mode === self::MODE_DIRECTORY_LIST || ($entry[0] !== '.' && !isset(self::SKIPPED_DIRECTORY_NAMES[$entry]) && !is_link($path))) {
                        $subdirectories[] = [$path, \array_merge($relative_parts, [$entry])];
                    }
                    continue;
                }
                $dot = strrpos($entry, '.');
                if ($dot === false || $dot === 0) {
                    continue;
                }
                // Skip FIFOs, sockets, devices, broken symlinks and unreadable files: reading them could block or fail.
                if (!\is_file($path) || !\is_readable($path)) {
                    continue;
                }
                if (!$callback($path, substr($entry, $dot + 1), \array_merge($relative_parts, [$entry]))) {
                    return;
                }
            }
            if (self::$reached_limit) {
                return;
            }
            foreach (\array_reverse($subdirectories) as $subdirectory) {
                $stack[] = $subdirectory;
            }
        }
    }

    /**
     * Reads the names of at most $remaining entries of a directory (other than `.` and `..`), without emitting warnings.
     * Sets reached_limit if there were more.
     *
     * @return ?list<string> null if the directory can't be read
     */
    private static function readDirectory(string $directory, int &$remaining): ?array
    {
        if (!is_dir($directory)) {
            return null;
        }
        // is_readable() is not reliable for directories on all platforms (e.g. ACLs on Windows), so ignore the warnings of opendir() instead.
        // (The @-operator is not enough: Phan's error handler treats every warning as a crash.)
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $handle = opendir($directory);
            if (!$handle) {
                return null;
            }
            $entries = [];
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if ($remaining <= 0) {
                    // Don't read the rest of a huge directory.
                    self::$reached_limit = true;
                    break;
                }
                $remaining--;
                $entries[] = (string)$entry;
            }
            closedir($handle);
            return $entries;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Returns true if the file starts with `<?php` (after an optional `#!` line, as in a script).
     */
    public static function startsWithPHPOpenTag(string $path): bool
    {
        if (!\is_file($path)) {
            // Don't open a FIFO, which would block.
            return false;
        }
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $handle = fopen($path, 'rb');
            if (!$handle) {
                return false;
            }
            $contents = fread($handle, 512);
            fclose($handle);
        } finally {
            restore_error_handler();
        }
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

    /**
     * Formats counts such as `['inc' => 549, 'module' => 49]` as "549 .inc and 49 .module PHP files" (or "1 .inc PHP file").
     *
     * @param array<string,int> $counts
     */
    public static function describePHPFileCounts(array $counts): string
    {
        return self::describeCounts($counts) . (\array_sum($counts) === 1 ? ' PHP file' : ' PHP files');
    }
}
