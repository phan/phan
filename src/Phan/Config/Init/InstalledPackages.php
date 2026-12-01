<?php

declare(strict_types=1);

namespace Phan\Config\Init;

use Phan\Library\Paths;

use function is_array;
use function is_string;

/**
 * The Composer packages of a project, read from `<vendor-dir>/composer/installed.json` (Composer 1 and 2 formats), for `phan --init`.
 *
 * The packages that the project needs outside of development are the transitive closure of the `require` section of the project's
 * composer.json through the `require` sections of the installed packages. A required name can be satisfied by the package with that name,
 * or by the packages that `replace` or `provide` it. The other installed packages are only reachable from `require-dev`.
 *
 * @internal
 */
final class InstalledPackages
{
    /**
     * @param array<string,array<string,mixed>> $packages maps lowercase package names to their entries in installed.json
     * @param array<string,list<string>> $providers maps lowercase names to the lowercase names of the installed packages
     * that have, replace or provide them
     * @param string $vendor_path the absolute path of the vendor directory
     */
    private function __construct(
        private readonly array $packages,
        private readonly array $providers,
        private readonly string $vendor_path
    ) {
    }

    /**
     * Reads `composer/installed.json` of the vendor directory. Returns null if it is missing or can't be parsed.
     *
     * @param string $vendor_path the absolute path of the vendor directory
     */
    public static function load(string $vendor_path): ?self
    {
        $path = $vendor_path . '/composer/installed.json';
        if (!\is_file($path) || !\is_readable($path)) {
            return null;
        }
        $contents = \file_get_contents($path);
        if (!is_string($contents)) {
            return null;
        }
        $data = \json_decode($contents, true);
        if (!is_array($data)) {
            return null;
        }
        // (Composer 2 has the list in 'packages', Composer 1 is the list)
        $list = $data['packages'] ?? $data;
        if (!is_array($list)) {
            return null;
        }
        $packages = [];
        $providers = [];
        foreach ($list as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null) || $package['name'] === '') {
                continue;
            }
            // (The names of Composer packages are not case-sensitive)
            $name = \strtolower($package['name']);
            $packages[$name] = $package;
            $providers[$name][] = $name;
            foreach (['replace', 'provide'] as $key) {
                $provided = $package[$key] ?? null;
                if (!is_array($provided)) {
                    continue;
                }
                foreach ($provided as $provided_name => $_) {
                    $providers[\strtolower((string)$provided_name)][] = $name;
                }
            }
        }
        if (\count($packages) === 0) {
            return null;
        }
        \ksort($packages, \SORT_STRING);
        return new self($packages, $providers, $vendor_path);
    }

    /**
     * Returns true for the names of requirements that are not packages: `php`, `ext-*`, `lib-*`, `composer-plugin-api`, ...
     */
    public static function isPlatformRequirement(string $name): bool
    {
        return !\str_contains($name, '/');
    }

    /**
     * Computes the installed packages that the requirements need, transitively.
     *
     * @param array<mixed,mixed> $requirements the `require` section of composer.json (name => constraint)
     * @return array<string,bool> maps the lowercase names of the needed installed packages (sorted) to true if a requirement names them directly
     * (or a package that they replace or provide)
     */
    public function computeClosure(array $requirements): array
    {
        $result = [];
        $queue = [];
        foreach ($requirements as $requirement => $_) {
            foreach ($this->providers[\strtolower((string)$requirement)] ?? [] as $name) {
                if (!isset($result[$name])) {
                    $result[$name] = true;
                    $queue[] = $name;
                }
            }
        }
        while (\count($queue) > 0) {
            $name = \array_pop($queue);
            $require = $this->packages[$name]['require'] ?? null;
            if (!is_array($require)) {
                continue;
            }
            foreach ($require as $requirement => $_) {
                $requirement = \strtolower((string)$requirement);
                if (self::isPlatformRequirement($requirement)) {
                    continue;
                }
                foreach ($this->providers[$requirement] ?? [] as $provider) {
                    if (!isset($result[$provider])) {
                        $result[$provider] = false;
                        $queue[] = $provider;
                    }
                }
            }
        }
        \ksort($result, \SORT_STRING);
        return $result;
    }

    /**
     * @return list<string> the lowercase names of all installed packages, sorted
     */
    public function getNames(): array
    {
        // (A name such as '2025' would be an int key)
        return \array_map('strval', \array_keys($this->packages));
    }

    /**
     * @return array<string,mixed> the entry of the package in installed.json
     */
    public function getPackage(string $name): array
    {
        return $this->packages[$name] ?? [];
    }

    /**
     * Returns the absolute directory where the package is installed: `install-path` (Composer 2, relative to `vendor/composer`)
     * or `<vendor-dir>/<name>`. The directory may not exist (e.g. for a metapackage).
     */
    public function getInstallPath(string $name): string
    {
        $install_path = $this->packages[$name]['install-path'] ?? null;
        if (is_string($install_path) && $install_path !== '') {
            $path = Paths::isAbsolutePath($install_path) ? $install_path : $this->vendor_path . '/composer/' . $install_path;
            return self::normalizeAbsolutePath($path);
        }
        return $this->vendor_path . '/' . $name;
    }

    /**
     * Returns true if the package has no files of its own (a `metapackage`, e.g. roave/security-advisories)
     */
    public function isMetapackage(string $name): bool
    {
        return ($this->packages[$name]['type'] ?? null) === 'metapackage';
    }

    /**
     * Removes `.` and `..` components (without resolving symbolic links) and uses `/` as the separator.
     * The prefixes of Windows paths are kept: a drive as it is spelled (`C:/`, `c:/`), a UNC share (`//server/share/`),
     * a long path (`//?/C:/`). A drive-relative path (`C:a`) is only converted to `/`.
     */
    public static function normalizeAbsolutePath(string $path): string
    {
        $path = \str_replace('\\', '/', $path);
        $prefix = '';
        $is_unc = false;
        if (\preg_match('@^//[?.]/@', $path, $matches)) {
            // Windows long path or device path (`\\?\C:\...`, `\\?\UNC\server\share\...`)
            $prefix = $matches[0];
            $path = \substr($path, 4);
        }
        if (\preg_match('@^[A-Za-z]:/+@', $path, $matches)) {
            // A drive (`C:\`, `c:/`), as it is spelled
            $prefix .= \rtrim($matches[0], '/') . '/';
            $path = \substr($path, \strlen($matches[0]));
        } elseif ($prefix === '' && \preg_match('@^//+([^/]+)(?:/+([^/]+))?/*@', $path, $matches)) {
            // A UNC path (`\\server\share\...`): `..` doesn't go above the share
            $prefix = '//' . $matches[1] . '/' . (isset($matches[2]) ? $matches[2] . '/' : '');
            $is_unc = true;
            $path = \substr($path, \strlen($matches[0]));
        } elseif ($prefix === '' && \preg_match('@^/+@', $path, $matches)) {
            $prefix = '/';
            $path = \substr($path, \strlen($matches[0]));
        }
        $parts = [];
        foreach (\explode('/', $path) as $part) {
            if ($part === '..') {
                if (\count($parts) > 0 && \end($parts) !== '..') {
                    \array_pop($parts);
                } elseif ($prefix === '') {
                    $parts[] = '..';
                }
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }
        $result = $prefix . \implode('/', $parts);
        // (No trailing slash, except for a root such as `/` or `C:/`: `//server/share`)
        return $is_unc && $result === $prefix ? \rtrim($result, '/') : $result;
    }
}
