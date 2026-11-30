<?php

declare(strict_types=1);

namespace Phan\Tests;

/**
 * Creates and removes temporary directory trees for tests of code that walks directories.
 *
 * Nothing here emits PHP warnings, since Phan's error handler treats every warning as a crash (also with the `@` operator).
 */
trait TemporaryFileTreeTrait
{
    /** @var list<string> the temporary directories created by createTemporaryFileTree() */
    private $temporary_file_trees = [];

    /**
     * Creates a temporary directory containing the given files (and the directories they are in).
     *
     * @param array<string,string> $files maps relative paths (with `/`) to file contents
     * @return string the absolute path of the new directory
     */
    protected function createTemporaryFileTree(array $files): string
    {
        $root = \sys_get_temp_dir() . '/phan_file_tree_' . \getmypid() . '_' . \bin2hex(\random_bytes(4));
        \mkdir($root, 0700, true);
        $this->temporary_file_trees[] = $root;
        foreach ($files as $path => $contents) {
            $full_path = "$root/$path";
            $directory = \dirname($full_path);
            if (!\is_dir($directory)) {
                \mkdir($directory, 0700, true);
            }
            \file_put_contents($full_path, $contents);
        }
        return $root;
    }

    /**
     * Whether the tests run on Windows, where FIFOs, file permissions, symlinks and long paths work differently.
     */
    protected static function isWindows(): bool
    {
        return \DIRECTORY_SEPARATOR === '\\';
    }

    /**
     * Creates a symlink, or marks the test as skipped if that is not possible
     * (e.g. on Windows without the privilege to create symlinks, or for a missing target on Windows).
     */
    protected function createSymlinkOrSkip(string $target, string $link): void
    {
        \set_error_handler(static function (): bool {
            return true;
        });
        try {
            $created = \symlink($target, $link);
        } finally {
            \restore_error_handler();
        }
        if (!$created) {
            \PHPUnit\Framework\Assert::markTestSkipped("Could not create the symlink $link");
        }
    }

    /**
     * Removes the directories created by createTemporaryFileTree() (call this from tearDown())
     */
    protected function removeTemporaryFileTrees(): void
    {
        \set_error_handler(static function (): bool {
            return true;
        });
        try {
            foreach ($this->temporary_file_trees as $root) {
                self::removeTemporaryFileTree($root);
            }
        } finally {
            \restore_error_handler();
        }
        $this->temporary_file_trees = [];
    }

    private static function removeTemporaryFileTree(string $path): void
    {
        if (\is_link($path)) {
            // (On Windows, a symlink to a directory is removed with rmdir())
            if (!\unlink($path)) {
                \rmdir($path);
            }
        } elseif (\is_dir($path)) {
            \chmod($path, 0700);
            foreach (\scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::removeTemporaryFileTree("$path/$entry");
                }
            }
            \rmdir($path);
        } elseif (\file_exists($path) || \filetype($path) !== false) {
            // (Read-only files can't be removed on Windows)
            \chmod($path, 0600);
            \unlink($path);
        }
    }
}
