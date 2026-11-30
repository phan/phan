<?php

declare(strict_types=1);

namespace Phan\Tests;

/**
 * Creates and removes temporary directory trees for tests of code that walks directories.
 */
trait TemporaryFileTreeTrait
{
    /** @var list<string> the temporary directories created by createTemporaryFileTree() */
    private $temporary_file_trees = [];

    /**
     * Creates a temporary directory containing the given files (and the directories they are in).
     *
     * @param array<string,string> $files maps relative paths to file contents
     * @return string the absolute path of the new directory
     */
    protected function createTemporaryFileTree(array $files): string
    {
        $root = \sys_get_temp_dir() . '/phan_file_tree_' . \getmypid() . '_' . \bin2hex(\random_bytes(4));
        \mkdir($root, 0700, true);
        foreach ($files as $path => $contents) {
            $full_path = "$root/$path";
            $directory = \dirname($full_path);
            if (!\is_dir($directory)) {
                \mkdir($directory, 0700, true);
            }
            \file_put_contents($full_path, $contents);
        }
        $this->temporary_file_trees[] = $root;
        return $root;
    }

    /**
     * Removes the directories created by createTemporaryFileTree() (call this from tearDown())
     */
    protected function removeTemporaryFileTrees(): void
    {
        foreach ($this->temporary_file_trees as $root) {
            self::removeTemporaryFileTree($root);
        }
        $this->temporary_file_trees = [];
    }

    private static function removeTemporaryFileTree(string $path): void
    {
        if (\is_dir($path) && !\is_link($path)) {
            foreach (\scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::removeTemporaryFileTree("$path/$entry");
                }
            }
            \rmdir($path);
        } elseif (\file_exists($path) || \is_link($path)) {
            \unlink($path);
        }
    }
}
