<?php

declare(strict_types=1);

namespace Phan\Config;

use ast\Node;
use Closure;
use CompileError;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\VersionParser;
use ParseError;
use Phan\AST\Parser;
use Phan\AST\TolerantASTConverter\ParseException;
use Phan\CLI;
use Phan\CodeBase;
use Phan\Config;
use Phan\Daemon\ExitException;
use Phan\Exception\UsageException;
use Phan\Issue;
use Phan\Config\Init\ProjectScanner;
use Phan\Language\Context;
use Phan\Library\Paths;
use Phan\Library\PHPFileFinder;
use Phan\Library\StringUtil;

use function count;
use function is_array;
use function is_int;
use function is_null;
use function is_string;

use const EXIT_FAILURE;
use const FILTER_VALIDATE_INT;

/**
 * This class is used by 'phan --init' to generate a phan config for a composer project.
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 * @phan-file-suppress PhanPluginRemoveDebugEcho, PhanPluginRemoveDebugCall
 */
class Initializer
{
    /**
     * @param array{init-overwrite?:mixed,init-no-composer?:mixed,init-level?:(int|string)} $opts
     * Returns
     * @throws UsageException with a process exit code for `phan --init`
     * @throws ExitException if the config file already exists
     */
    public static function initPhanConfig(array $opts): void
    {
        Config::setValue('use_polyfill_parser', true);
        $cwd = \getcwd();
        if ($cwd === false) {
            throw new UsageException("Unable to determine current working directory", EXIT_FAILURE, UsageException::PRINT_INIT_ONLY);
        }

        $config_path = "$cwd/.phan/config.php";
        if (!isset($opts['init-overwrite'])) {
            if (\file_exists($config_path)) {
                throw new ExitException(
                    CLI::colorizeHelpSectionIfSupported('ERROR: ') . "phan --init refuses to run: The Phan config already exists at '$config_path'\n" .
                    "(Pass --init-overwrite to overwrite that file, or see 'phan --help' for the other --init options)\n",
                    EXIT_FAILURE
                );
            }
        }
        // Auto-detect project type: check for composer.json
        $composer_json_path = "$cwd/composer.json";
        $has_composer = \file_exists($composer_json_path);
        $composer_settings = [];
        if ($has_composer) {
            $contents = ProjectScanner::readFile($composer_json_path);
            $decoded = is_string($contents) ? \json_decode($contents, true) : null;
            if (is_array($decoded)) {
                $composer_settings = $decoded;
            } elseif (!isset($opts['init-no-composer'])) {
                if (!is_string($contents)) {
                    throw new UsageException("phan --init failed to read contents of $composer_json_path", EXIT_FAILURE, UsageException::PRINT_INIT_ONLY);
                }
                throw new UsageException("Failed to load '$composer_json_path' (" . \json_last_error_msg() . "). Pass --init-no-composer to create a configuration without it", EXIT_FAILURE, UsageException::PRINT_INIT_ONLY);
            }
        }

        if (isset($opts['init-no-composer']) || !$has_composer) {
            // No-composer mode: either explicitly requested or auto-detected.
            // (composer.json is still read for the PHP versions of "require": {"php": ...})
            if (!$has_composer && !isset($opts['init-no-composer'])) {
                echo "No composer.json found - creating a configuration for a project without Composer.\n";
            }
            $vendor_path = null;
        } else {
            $vendor_dir = ProjectScanner::getConfiguredVendorDirectory($composer_settings);
            $vendor_path = Paths::isAbsolutePath($vendor_dir) ? $vendor_dir : "$cwd/$vendor_dir";
            if (!\is_dir($vendor_path)) {
                echo CLI::colorizeHelpSectionIfSupported("WARNING: ") . "Did not find the vendor directory '$vendor_dir': run 'composer install' first, so that Phan can parse the code of the dependencies. Continuing without them.\n";
            }
        }
        $phan_settings = self::createPhanSettingsForComposerSettings($composer_settings, $vendor_path, $opts);

        $phan_dir = \dirname($config_path);
        if (!\file_exists($phan_dir)) {
            if (!\mkdir($phan_dir)) {
                throw new UsageException("Failed to create directory '$phan_dir'", EXIT_FAILURE, UsageException::PRINT_INIT_ONLY, true);
            }
        }

        $settings_file_contents = self::generatePhanConfigFileContents($phan_settings);
        \file_put_contents($config_path, $settings_file_contents);
        echo "Successfully initialized '$config_path'\n";
        foreach ($phan_settings->summary_lines as $line) {
            echo $line, "\n";
        }
    }

    /**
     * @return array<string,string[]> maps a config name to a list of comment lines about that config
     */
    public static function computeCommentNameDocumentationMap(): array
    {
        // Hackish way of extracting comment lines from Config::DEFAULT_CONFIGURATION
        // @phan-suppress-next-line PhanPossiblyFalseTypeArgumentInternal
        $config_file_lines = \explode("\n", \file_get_contents(\dirname(__DIR__) . '/Config.php'));
        $prev_lines = [];
        $result = [];
        foreach ($config_file_lines as $line) {
            if (\preg_match("/^        (['\"])([a-z0-9A-Z_]+)\\1\s*=>/", $line, $matches)) {
                $config_name = $matches[2];
                if (count($prev_lines) > 0) {
                    $result[$config_name] = $prev_lines;
                }
                $prev_lines = [];
                continue;
            }
            if (\preg_match('@^\s*//@', $line)) {
                $prev_lines[] = \trim($line);
            } else {
                $prev_lines = [];
            }
        }
        return $result;
    }

    /**
     * Returns indented PHP comment lines to use for the comment on $setting_name.
     * Returns the empty string if nothing could be generated.
     */
    public static function generateCommentForSetting(string $setting_name): string
    {
        static $comment_source = null;
        if (is_null($comment_source)) {
            $comment_source = self::computeCommentNameDocumentationMap();
        }
        $lines = $comment_source[$setting_name] ?? null;
        if ($lines === null) {
            return '';
        }
        return \implode('', \array_map(static function (string $line): string {
            return "    $line\n";
        }, $lines));
    }

    /**
     * @param string $setting_name
     * @param string|int|float|bool|array|null $setting_value
     * @param list<string> $additional_comment_lines
     */
    public static function generateEntrySnippetForSetting(string $setting_name, array|bool|float|int|null|string $setting_value, array $additional_comment_lines): string
    {
        $source = self::generateCommentForSetting($setting_name);
        foreach ($additional_comment_lines as $line) {
            $source .= "    // $line\n";
        }
        $source .= '    ';
        $source .= \var_representation($setting_name) . ' => ';
        if (is_array($setting_value)) {
            if (count($setting_value) > 0) {
                $source .= "[\n";
                // Check if this is an associative array
                $is_associative = false;
                foreach ($setting_value as $key => $_) {
                    if (!is_int($key)) {
                        $is_associative = true;
                        break;
                    }
                }

                if ($is_associative) {
                    // Handle associative array
                    foreach ($setting_value as $key => $element) {
                        $source .= '        ' . StringUtil::varExportPretty($key) . ' => ';
                        // Special handling for stub configuration with ternary expressions
                        if (($key === 'spl' || $key === 'standard') && is_string($element) && str_contains($element, 'PHP_VERSION_ID')) {
                            // This is a ternary expression - output as raw PHP code
                            $source .= $element . ",\n";
                        } else {
                            $source .= StringUtil::varExportPretty($element) . ",\n";
                        }
                    }
                } else {
                    // Handle simple list array
                    foreach ($setting_value as $element) {
                        if ($setting_name === 'include_paths' && $element === Config::getProjectRootDirectory()) {
                            // The project root of the analysis, not of 'phan --init'
                            $source .= "        \\Phan\\Config::getProjectRootDirectory(),\n";
                            continue;
                        }
                        $source .= '        ' . StringUtil::varExportPretty($element) . ",\n";
                    }
                }
                $source .= "    ],\n";
            } else {
                $source .= "[],\n";
            }
        } else {
            $encoded_value = StringUtil::varExportPretty($setting_value);
            if ($setting_name === 'minimum_severity') {
                switch ($setting_value) {
                    case Issue::SEVERITY_LOW:
                        $encoded_value = 'Issue::SEVERITY_LOW';
                        break;
                    case Issue::SEVERITY_NORMAL:
                        $encoded_value = 'Issue::SEVERITY_NORMAL';
                        break;
                    case Issue::SEVERITY_CRITICAL:
                        $encoded_value = 'Issue::SEVERITY_CRITICAL';
                        break;
                }
            }

            $source .= "$encoded_value,\n";
        }
        return $source;
    }

    /**
     * Returns a string containing the full source to use for the generated `.phan/config.php`
     */
    public static function generatePhanConfigFileContents(InitializedSettings $settings_object): string
    {
        $phan_settings = $settings_object->settings;
        $init_level = $settings_object->init_level;
        $comment_lines = $settings_object->comment_lines;

        $source = <<<EOT
<?php

use Phan\Issue;

/**
 * This configuration file was automatically generated by 'phan --init --init-level=$init_level'
 *
 * TODOs (added by 'phan --init'):
 *
 * - Go through this file and verify that there are no missing/unnecessary files/directories.
 *   (phan --init lists the Composer packages that the project needs outside of development, and leaves out tests:
 *   see the comments on 'directory_list' and 'exclude_file_regex')
 * - Look at 'plugins' and add or remove plugins if appropriate (see https://github.com/phan/phan/tree/v6/.phan/plugins#plugins)
 * - Add global suppressions for pre-existing issues to suppress_issue_types (https://github.com/phan/phan/wiki/Tutorial-for-Analyzing-a-Large-Sloppy-Code-Base)
 *   - Consider setting up a baseline if there are a large number of pre-existing issues (see `phan --extended-help`)
 *
 * This configuration will be read and overlaid on top of the
 * default configuration. Command line arguments will be applied
 * after this file is read.
 *
 * @see https://github.com/phan/phan/wiki/Phan-Config-Settings for all configurable options
 * @see https://github.com/phan/phan/tree/v6/src/Phan/Config.php
 *
 * A Note About Paths
 * ==================
 *
 * Files referenced from this file should be defined as
 *
 * ```
 *   Config::projectPath('relative_path/to/file')
 * ```
 *
 * where the relative path is relative to the root of the
 * project which is defined as either the working directory
 * of the phan executable or a path passed in via the CLI
 * '-d' flag.
 */
return [

EOT;
        foreach ($phan_settings as $setting_name => $setting_value) {
            $source .= "\n";
            $parts = $settings_object->exclude_file_regex_parts;
            if ($setting_name === 'exclude_file_regex' && count($parts) >= 2 && $setting_value === '@' . \implode('|', $parts) . '@') {
                // One alternative of the regex per line
                $source .= self::generateCommentForSetting($setting_name);
                foreach ($comment_lines[$setting_name] ?? [] as $line) {
                    $source .= "    // $line\n";
                }
                $source .= "    'exclude_file_regex' => '@'\n";
                foreach ($parts as $i => $part) {
                    $source .= '        . ' . StringUtil::varExportPretty(($i > 0 ? '|' : '') . $part) . "\n";
                }
                $source .= "        . '@',\n";
                continue;
            }
            $source .= self::generateEntrySnippetForSetting($setting_name, $setting_value, $comment_lines[$setting_name] ?? []);
        }
        $source .= "];\n";
        return $source;
    }

    public const LEVEL_MAP = [
        'strict'  => 1,
        'strong'  => 2,
        'average' => 3,
        'normal'  => 3,
        'weak'    => 4,
        'weakest' => 5,
    ];

    /**
     * @param array<string,mixed> $composer_settings (can be empty for --init-no-composer)
     * @param ?string $vendor_path (can be null for --init-no-composer)
     * @param array{init-analyze-file?:string,init-overwrite?:mixed,init-no-composer?:mixed,init-level?:(int|string)} $opts parsed from getopt
     * @throws UsageException if provided settings are invalid
     * @internal
     */
    public static function createPhanSettingsForComposerSettings(array $composer_settings, ?string $vendor_path, array $opts): InitializedSettings
    {
        $level = $opts['init-level'] ?? 3;
        $level = self::LEVEL_MAP[\strtolower((string)$level)] ?? $level;
        if (\filter_var($level, FILTER_VALIDATE_INT) === false) {
            throw new UsageException("Invalid --init-level=$level", EXIT_FAILURE, UsageException::PRINT_INIT_ONLY);
        }
        $level = \max(1, \min(5, (int)$level));
        $is_strongest_level = $level === 1;
        $is_strong_or_weaker_level = $level >= 2;
        $is_average_level = $level >= 3;
        $is_weak_level    = $level >= 4;
        $is_weakest_level = $level >= 5;

        $cwd = \getcwd();
        if (!\is_string($cwd)) {
            throw new UsageException("Failed to get current working directory", EXIT_FAILURE, UsageException::PRINT_INIT_ONLY);
        }
        $extra_directories = [];
        foreach (self::getArrayOption($opts, 'init-analyze-dir') as $extra_dir) {
            if (!\is_dir("$cwd/$extra_dir")) {
                throw new UsageException("phan --init-analyze-dir was given a missing/invalid relative directory '$extra_dir'", EXIT_FAILURE, UsageException::PRINT_INIT_ONLY);
            }
            $extra_directories[] = $extra_dir;
        }
        $extra_files = [];
        foreach (self::getArrayOption($opts, 'init-analyze-file') as $extra_file) {
            if (!\is_file("$cwd/$extra_file")) {
                throw new UsageException("phan --init-analyze-file was given a missing/invalid relative file '$extra_file'", EXIT_FAILURE, UsageException::PRINT_INIT_ONLY);
            }
            $extra_files[] = $extra_file;
        }
        $use_composer = $vendor_path !== null;
        $scanner = new ProjectScanner($cwd, $composer_settings, $use_composer, $extra_directories, $extra_files);
        $scanner->scan();

        $minimum_severity = $is_weak_level ? Issue::SEVERITY_NORMAL : Issue::SEVERITY_LOW;
        if ($is_weakest_level) {
            $plugins = [];
        } elseif ($is_average_level) {
            $plugins = [
                'AlwaysReturnPlugin',
                'PregRegexCheckerPlugin',
                'UnreachableCodePlugin',
            ];
        } else {
            $plugins = [
                'AlwaysReturnPlugin',
                'DollarDollarPlugin',
                'DuplicateArrayKeyPlugin',
                'DuplicateExpressionPlugin',
                'PregRegexCheckerPlugin',
                'PrintfCheckerPlugin',
                'SleepCheckerPlugin',
                'UnreachableCodePlugin',
                'UseReturnValuePlugin',
                'EmptyStatementListPlugin',
            ];
        }
        if ($is_strongest_level) {
            $plugins[] = 'StrictComparisonPlugin';
            $plugins[] = 'LoopVariableReusePlugin';
        }
        $comments = [];
        $summary = [];
        $is_laravel = self::isLaravelApplication($composer_settings);
        if ($is_laravel) {
            // (At every level: the plugin only teaches Phan about Laravel's conventions)
            $plugins[] = 'LaravelPlugin';
            echo "Found laravel/framework in the \"require\" section of composer.json; adding LaravelPlugin to plugins\n";
            $comments['plugins'] = [
                'LaravelPlugin teaches Phan the conventions of Laravel (facade aliases, auth(), container keys):',
                'see https://github.com/phan/phan/tree/v6/.phan/plugins#laravelplugin',
            ];
        } elseif (\in_array('Symfony', $scanner->frameworks, true)) {
            $comments['plugins'] = [
                'For a Symfony application, see https://github.com/phan/phan/tree/v6/.phan/plugins for the plugins that are available',
            ];
        }

        $version_settings = $composer_settings;
        if (!is_string($composer_settings['require']['php'] ?? null) && $scanner->path_package_php_requirement !== null) {
            // E.g. Drupal: the project's composer.json requires drupal/core (in core/), which requires the PHP version
            $version_settings = ['require' => ['php' => $scanner->path_package_php_requirement[1]]];
        }
        [$target_php_version, $minimum_target_php_version, $version_comments] = self::determinePHPVersionRange($version_settings);
        if ($version_settings !== $composer_settings && $scanner->path_package_php_requirement !== null) {
            $package_name = $scanner->path_package_php_requirement[0];
            foreach ($version_comments as $key => $lines) {
                $version_comments[$key] = \array_map(static fn(string $line): string => \str_replace('composer.json requirement', "the requirement of $package_name", $line), $lines);
            }
        }
        $comments['target_php_version'] = $version_comments['target_php_version'];
        $phan_settings = [
            'target_php_version'       => $target_php_version,
        ];
        if ($minimum_target_php_version !== null) {
            $phan_settings['minimum_target_php_version'] = $minimum_target_php_version;
            $comments['minimum_target_php_version'] = $version_comments['minimum_target_php_version'];
        } elseif ($vendor_path === null) {
            // Without the "php" requirement of composer.json, there is nothing to infer the oldest supported PHP version from.
            $phan_settings['minimum_target_php_version'] = null;
            $comments['minimum_target_php_version'] = [
                "TODO: Set this to the oldest PHP version that this project supports (e.g. '8.1'), or leave as null and remove this comment",
            ];
        }

        // exclude_file_regex: the tests of vendor packages, the project's tests, and what composer.json and the framework exclude
        $exclude_patterns = [];
        $exclude_comments = [];
        // (Never one that excludes a directory that autoload maps or that --init-analyze-dir requests: see ProjectScanner::getExcludePatterns())
        foreach ($scanner->getExcludePatterns() as $pattern => $description) {
            $exclude_patterns[] = $pattern;
            $exclude_comments[] = "- `$pattern`: $description";
        }
        $has_test_exclusions = count($scanner->excluded_tests) > 0;
        if ($has_test_exclusions) {
            $exclude_comments[] = 'To analyze the tests too, remove their part of this regex.';
        }
        $exclude_file_regex = count($exclude_patterns) > 0 ? '@' . \implode('|', $exclude_patterns) . '@' : null;
        if (count($exclude_comments) > 0) {
            \array_unshift($exclude_comments, "Added by 'phan --init':");
            $comments['exclude_file_regex'] = $exclude_comments;
        }

        $exclude_analysis_directory_list = [];
        if ($scanner->vendor_dir !== null || $vendor_path !== null) {
            $exclude_analysis_directory_list[] = ($scanner->vendor_dir ?? ProjectScanner::normalizeRelative(ProjectScanner::getConfiguredVendorDirectory($composer_settings))) . '/';
        }
        foreach ($scanner->third_party as $dir => $_) {
            $exclude_analysis_directory_list[] = $dir;
        }
        $exclude_analysis_directory_list[] = '.phan/';
        $exclude_analysis_directory_list = \array_values(\array_unique($exclude_analysis_directory_list));
        if (count($scanner->third_party) > 0) {
            $comments['exclude_analysis_directory_list'] = ["Added by 'phan --init': the directories of copies of other projects in the project's directories:"];
            foreach ($scanner->third_party as $dir => $reason) {
                $comments['exclude_analysis_directory_list'][] = "- $dir: $reason";
            }
        }

        // (At every level, like LaravelPlugin: this is about PHPUnit's conventions, not about the strictness of the analysis)
        $phpunit_directory = $scanner->package_directories['phpunit/phpunit'] ?? null;
        if ($phpunit_directory !== null) {
            $phpunit_directory .= '/';
            echo "Found phpunit/phpunit; adding $phpunit_directory to internal_access_ignored_directory_list\n";
            $comments['internal_access_ignored_directory_list'] = [
                "Added by 'phan --init' because phpunit/phpunit is installed.",
                "Without this entry, Phan reports the uses of PHPUnit's `@internal` methods in tests.",
            ];
        }

        // More than one process needs pcntl: Phan stops with an error without it (always on Windows)
        $use_processes = $scanner->first_party_file_count >= self::MANY_FILES && (self::$pcntl_available ?? \extension_loaded('pcntl'));
        $phan_settings += [
            'allow_missing_properties' => $is_weak_level,
            'null_casts_as_any_type'   => $is_weak_level,
            'null_casts_as_array'      => $is_average_level,
            'array_casts_as_null'      => $is_average_level,
            'scalar_implicit_cast'     => $is_weak_level,
            'scalar_array_key_cast'    => $is_average_level,
            // TODO: Migrate to a smaller subset scalar_implicit_partial as analysis gets stricter?
            'scalar_implicit_partial'  => [],
            'strict_method_checking'   => !$is_average_level,
            // strict param/return checking has a lot of false positives. Limit it to the strongest analysis level.
            'strict_object_checking' => $is_strongest_level,
            'strict_param_checking'    => $is_strongest_level,
            'strict_property_checking' => $is_strongest_level,
            'strict_return_checking'   => $is_strongest_level,
            'ignore_undeclared_variables_in_global_scope' => $is_average_level,
            'ignore_undeclared_functions_with_known_signatures' => $is_strong_or_weaker_level,
            'check_docblock_signature_return_type_match' => !$is_average_level,
            'phpdoc_type_mapping' => [],
            'dead_code_detection' => false,  // this is slow
            'unused_variable_detection' => !$is_average_level,
            'redundant_condition_detection' => !$is_average_level,
            'assume_real_types_for_internal_functions' => !$is_average_level,
            'quick_mode' => $is_weakest_level,
            'globals_type_map' => [],
            'minimum_severity' => $minimum_severity,
            'suppress_issue_types' => [],
            'exclude_file_regex' => $exclude_file_regex,
            'exclude_file_list' => [],
            'exclude_analysis_directory_list' => $exclude_analysis_directory_list,
            ...($phpunit_directory !== null ? ['internal_access_ignored_directory_list' => [$phpunit_directory]] : []),
            'enable_include_path_checks' => !$is_weak_level,
            // ('.' is the directory of the including file; the generated config refers to the project root with Config::getProjectRootDirectory())
            ...($is_weak_level ? [] : ['include_paths' => ['.', Config::getProjectRootDirectory()]]),
            'enable_class_alias_support' => $scanner->class_alias_count > 0,
            'processes' => $use_processes ? 4 : 1,
            'analyzed_file_extensions' => ['php'],
            'plugins' => $plugins,
        ];
        if (!$is_weak_level) {
            $comments['include_paths'] = [
                "Added by 'phan --init': a relative path in require/include is also looked up in the project root,",
                "since PHP looks it up in the working directory of the script, which is usually the project root.",
            ];
        }
        if ($scanner->class_alias_count > 0) {
            $comments['enable_class_alias_support'] = [
                "Set by 'phan --init': the project calls class_alias() with literal class names ({$scanner->class_alias_count} " . ($scanner->class_alias_count === 1 ? 'call' : 'calls') . ')',
            ];
            echo "Found {$scanner->class_alias_count} class_alias() " . ($scanner->class_alias_count === 1 ? 'call' : 'calls') . " with literal class names; setting enable_class_alias_support\n";
        }
        if ($use_processes) {
            $comments['processes'] = [
                "Set by 'phan --init' for a project with " . self::MANY_FILES . ' or more PHP files. Each process uses as much memory as the analysis of the whole project',
                'needs at most; lower this on a machine with few cores or little memory.',
                'More than 1 process needs the pcntl extension (not available on Windows): without it, Phan stops with an error, so use 1 there.',
            ];
        } elseif ($scanner->first_party_file_count >= self::MANY_FILES) {
            $comments['processes'] = [
                "phan --init found " . self::MANY_FILES . ' or more PHP files, but the pcntl extension that Phan needs to fork is not loaded:',
                'with pcntl (not available on Windows), more processes (e.g. 4) analyze faster.',
            ];
        }
        if ($vendor_path === null && !isset($comments['exclude_file_regex'])) {
            $comments['exclude_file_regex'] = [
                'TODO: Exclude what should not be parsed at all, such as templates, tests and examples',
                "(e.g. '@\\.tpl\\.php$|(?:^|/)tests?/@', which excludes the directories named test and tests with everything in them)",
            ];
        }
        if ($vendor_path === null && count($scanner->third_party) === 0) {
            $comments['exclude_analysis_directory_list'] = [
                'TODO: Add the directories of third party code that is copied into the project:',
                'it is parsed, so that its classes and functions are known, but issues in it are not reported',
            ];
        }

        $first_party_files = $scanner->getFileList();
        // (A discovered top-level directory of third-party code, such as `3rdparty/`, is parsed, but it is not first-party code)
        $first_party_directories = \array_values(\array_filter(
            $scanner->getDirectoryList(),
            static fn(string $dir): bool => !isset($scanner->third_party[$dir . '/'])
        ));
        // A copy of another project that is not in a first-party directory (e.g. `vendor/` without composer.json) is parsed too.
        $third_party_directories = [];
        foreach ($scanner->third_party as $dir => $_) {
            $dir = \rtrim($dir, '/');
            $covered = false;
            foreach ($first_party_directories as $first_party_dir) {
                if (ProjectScanner::isInDirectory($dir, $first_party_dir)) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $third_party_directories[] = $dir;
            }
        }
        if (count($first_party_directories) === 0 && count($first_party_files) === 0) {
            echo CLI::colorizeHelpSectionIfSupported("WARNING: ") . "Found no PHP files of the project to analyze (outside of tests and third-party code). " .
                "Using the current directory: add the directories of your code to directory_list in .phan/config.php, or pass --init-analyze-dir\n";
            $first_party_directories = ['.'];
        }
        [$directory_list, $file_list] = self::filterDirectoryAndFileList(
            \array_merge($first_party_directories, $third_party_directories, $scanner->vendor_directories),
            \array_merge($first_party_files, $scanner->vendor_files),
            $scanner->getParsedExtensions()
        );
        // Files that autoload loads although exclude_file_regex matches them (e.g. autoload.files in an exclude-from-classmap directory):
        // Phan doesn't apply exclude_file_regex to file_list
        foreach ($scanner->forced_files as $file => $_) {
            $file_list[] = (string)$file;
        }
        $file_list = \array_values(\array_unique($file_list));
        \sort($file_list, \SORT_STRING);
        $phan_settings['directory_list'] = $directory_list;
        $phan_settings['file_list'] = $file_list;
        $directory_comments = [];
        if ($scanner->discovery !== null) {
            $directory_comments[] = "phan --init used the top-level directories with PHP files ({$scanner->discovery}).";
            $directory_comments[] = 'Remove what is not a part of the project, and add the directories of third-party code to exclude_analysis_directory_list.';
        }
        if ($scanner->vendor_dir !== null && $scanner->used_installed_json) {
            $directory_comments[] = "The directories of the {$scanner->package_count} installed Composer packages (from {$scanner->vendor_dir}/composer/installed.json, also those of require-dev) are parsed,";
            $directory_comments[] = "but not analyzed (see exclude_analysis_directory_list).";
            foreach ($scanner->huge_packages as $description) {
                $directory_comments[] = "Parsed in part: $description";
            }
        }
        if (count($directory_comments) > 0) {
            $comments['directory_list'] = $directory_comments;
        }

        if (count($scanner->other_extensions) > 0) {
            $extension_counts = $scanner->other_extensions;
            $description = PHPFileFinder::describeCounts($extension_counts);
            $extension_list = \array_map('strval', \array_keys($extension_counts));
            echo 'Found ' . PHPFileFinder::describePHPFileCounts($extension_counts) . '; adding ' .
                (count($extension_list) === 1 ? 'this extension' : 'these extensions') . " to analyzed_file_extensions\n";
            // Phan compares the extensions of files with analyzed_file_extensions case-sensitively, so use the spellings of the file names.
            $phan_settings['analyzed_file_extensions'] = \array_merge(['php'], $extension_list);
            $comments['analyzed_file_extensions'] = [
                "Added by 'phan --init', which found PHP files with these extensions in directory_list ($description)",
                '(not counting directories of tests, vendor directories, third-party code and directories starting with a dot)',
            ];
        }

        // What was found, printed before the summary
        if ($scanner->discovery !== null) {
            echo 'Using the top-level directories with PHP files, because ' . $scanner->discovery . ' (' .
                self::describeList(\array_merge($first_party_directories, $first_party_files), 12) . ")\n";
        }
        if (count($scanner->third_party) > 0) {
            $parts = [];
            foreach ($scanner->third_party as $dir => $reason) {
                $parts[] = "$dir ($reason)";
            }
            echo 'Treating these directories as third-party code, which is parsed but not analyzed (edit exclude_analysis_directory_list if this is wrong): ' .
                self::describeList($parts, 10) . "\n";
        }
        foreach ($scanner->messages as $message) {
            echo $message, "\n";
        }

        $summary[] = 'Summary:';
        $summary[] = \sprintf(
            '- First-party code (analyzed): %s and %s with %s PHP %s%s',
            self::pluralize(count($first_party_directories), 'directory', 'directories'),
            self::pluralize(count($first_party_files), 'file', 'files'),
            \number_format($scanner->first_party_file_count),
            $scanner->first_party_file_count === 1 ? 'file' : 'files',
            $scanner->discovery !== null ? ' (discovered: ' . $scanner->discovery . ')' : ''
        );
        if ($scanner->vendor_dir !== null) {
            if ($scanner->used_installed_json) {
                $summary[] = \sprintf(
                    '- Composer packages (parsed, not analyzed): %d (%d required directly by "require", %d others, also of require-dev)',
                    $scanner->package_count,
                    $scanner->direct_package_count,
                    $scanner->package_count - $scanner->direct_package_count
                );
            } else {
                $summary[] = \sprintf('- Composer packages (parsed, not analyzed): the %d packages that composer.json requires (%s/composer/installed.json was not found)', $scanner->package_count, $scanner->vendor_dir);
            }
        }
        foreach ($scanner->huge_packages as $description) {
            $summary[] = "- Parsed in part: $description";
        }
        if (count($scanner->excluded_tests) > 0) {
            $summary[] = '- Excluded as tests: ' . self::describeList($scanner->excluded_tests, 6) . ' (see exclude_file_regex to include them)';
        }
        if (count($scanner->third_party) > 0) {
            $summary[] = '- Third-party code (parsed, not analyzed): ' . self::describeList(\array_keys($scanner->third_party), 6);
        }
        if ($phpunit_directory !== null) {
            $summary[] = "- @internal not enforced: $phpunit_directory (phpunit/phpunit, see internal_access_ignored_directory_list)";
        }
        $summary[] = '- Plugins: ' . (count($plugins) > 0 ? \implode(', ', $plugins) : 'none') . ($is_laravel ? ' (LaravelPlugin because laravel/framework is required)' : '');
        $summary[] = '- PHP versions: ' . ($target_php_version === null
            ? 'target_php_version is not set (there is no requirement for "php" in composer.json): set it in .phan/config.php'
            : ($minimum_target_php_version !== null ? "minimum_target_php_version $minimum_target_php_version, " : '') . "target_php_version $target_php_version");
        $summary[] = 'Next: run ' . self::getPhanCommand() . ' in this directory (see https://github.com/phan/phan/wiki/Tutorial-for-Analyzing-a-Large-Sloppy-Code-Base to deal with the first results)';

        return new InitializedSettings($phan_settings, $comments, $level, $summary, $exclude_patterns);
    }

    /** The number of PHP files of the project from which phan --init sets 'processes' to 4 (if pcntl is loaded) */
    public const MANY_FILES = 1000;

    /** @var ?bool whether the pcntl extension is available (null: whether it is loaded; set by tests) */
    public static ?bool $pcntl_available = null;

    /**
     * @param list<string> $items
     */
    private static function describeList(array $items, int $max): string
    {
        if (count($items) <= $max) {
            return \implode(', ', $items);
        }
        return \implode(', ', \array_slice($items, 0, $max)) . ' and ' . (count($items) - $max) . ' more';
    }

    private static function pluralize(int $count, string $singular, string $plural): string
    {
        return \number_format($count) . ' ' . ($count === 1 ? $singular : $plural);
    }

    /**
     * Returns the command that ran phan --init (e.g. `vendor/bin/phan` or `phan`), for the hint about the next command
     */
    private static function getPhanCommand(): string
    {
        $argv0 = $_SERVER['argv'][0] ?? null;
        if (!is_string($argv0) || $argv0 === '' || \str_contains(\basename($argv0), 'phpunit')) {
            return "'phan'";
        }
        if (\preg_match('@(?:^|[/\\\\])phan(?:\.phar)?$@D', $argv0) && !\str_contains($argv0, ' ')) {
            return "'$argv0'";
        }
        return "'phan'";
    }

    /**
     * Returns true if composer.json requires laravel/framework (in "require": a package that only requires it in "require-dev",
     * e.g. to test its integration with Laravel, is not a Laravel application).
     *
     * @param array<string,mixed> $composer_settings the contents of composer.json
     * @internal
     */
    public static function isLaravelApplication(array $composer_settings): bool
    {
        $require = $composer_settings['require'] ?? null;
        if (!is_array($require)) {
            return false;
        }
        foreach ($require as $package => $_) {
            // (Composer package names are not case-sensitive)
            if (\strtolower((string)$package) === 'laravel/framework') {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string,mixed> $composer_settings parsed from composer.json
     * @return array{0:?string,1:list<string>}
     */
    public static function determineTargetPHPVersion(array $composer_settings): array
    {
        $php_version_constraint = $composer_settings['require']['php'] ?? null;
        if (!$php_version_constraint || !is_string($php_version_constraint)) {
            return [null, ['TODO: Choose a target_php_version for this project, or leave as null and remove this comment']];
        }
        try {
            $version_constraint = self::parseConstraintsForRange($php_version_constraint);
        } catch (\UnexpectedValueException) {
            return [null, ['TODO: Choose a target_php_version for this project, or leave as null and remove this comment']];
        }

        if ($version_constraint->matches(self::parseConstraintsForRange('<8.2-dev'))) {
            $version_guess = '8.1';
        } elseif ($version_constraint->matches(self::parseConstraintsForRange('<8.3-dev'))) {
            $version_guess = '8.2';
        } elseif ($version_constraint->matches(self::parseConstraintsForRange('<8.4-dev'))) {
            $version_guess = '8.3';
        } elseif ($version_constraint->matches(self::parseConstraintsForRange('<8.5-dev'))) {
            $version_guess = '8.4';
        } elseif ($version_constraint->matches(self::parseConstraintsForRange('<8.6-dev'))) {
            $version_guess = '8.5';
        } elseif ($version_constraint->matches(self::parseConstraintsForRange('>=8.6-dev'))) {
            $version_guess = '8.6';
        } else {
            return [null, ['TODO: Choose a target_php_version for this project, or leave as null and remove this comment']];
        }
        return [$version_guess, ['Automatically inferred from composer.json requirement for "php" of ' . \json_encode($php_version_constraint)]];
    }

    /** The PHP versions that phan --init chooses minimum_target_php_version from */
    private const KNOWN_PHP_VERSIONS = ['5.6', '7.0', '7.1', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6'];

    /** The oldest value of target_php_version that phan --init generates (Phan 6 analyzes code as PHP 8.1 or newer) */
    private const OLDEST_TARGET_PHP_VERSION = '8.1';

    /** The newest value of target_php_version that Phan supports */
    private const NEWEST_TARGET_PHP_VERSION = '8.6';

    /**
     * Determines target_php_version and minimum_target_php_version from the "php" requirement of composer.json:
     *
     * - minimum_target_php_version is the oldest minor version that the requirement allows,
     * - target_php_version is the newest minor version that it allows, but not newer than the PHP version running Phan
     *   (and not older than the minimum, or than 8.1).
     *
     * Without a requirement (or with one that can't be parsed), both are null.
     *
     * @param array<string,mixed> $composer_settings parsed from composer.json
     * @param ?string $running_version the minor version of PHP that runs Phan (for tests)
     * @return array{0:?string,1:?string,2:array{target_php_version:list<string>,minimum_target_php_version:list<string>}}
     */
    public static function determinePHPVersionRange(array $composer_settings, ?string $running_version = null): array
    {
        $todo = ['TODO: Choose a target_php_version for this project, or leave as null and remove this comment'];
        $php_version_constraint = $composer_settings['require']['php'] ?? null;
        if (!$php_version_constraint || !is_string($php_version_constraint)) {
            return [null, null, ['target_php_version' => $todo, 'minimum_target_php_version' => []]];
        }
        try {
            $constraint = self::parseConstraintsForRange($php_version_constraint);
            $allowed = [];
            foreach (self::KNOWN_PHP_VERSIONS as $version) {
                if ($constraint->matches(self::parseConstraintsForRange(">=$version.0-dev <=$version.99999"))) {
                    $allowed[] = $version;
                }
            }
        } catch (\UnexpectedValueException) {
            return [null, null, ['target_php_version' => $todo, 'minimum_target_php_version' => []]];
        }
        if (count($allowed) === 0) {
            return [null, null, ['target_php_version' => $todo, 'minimum_target_php_version' => []]];
        }
        $running_version ??= \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;
        if (\version_compare($running_version, self::NEWEST_TARGET_PHP_VERSION, '>')) {
            $running_version = self::NEWEST_TARGET_PHP_VERSION;
        }
        $minimum = $allowed[0];
        $target = $minimum;
        foreach ($allowed as $version) {
            if (\version_compare($version, $running_version, '<=')) {
                $target = $version;
            }
        }
        if (\version_compare($target, self::OLDEST_TARGET_PHP_VERSION, '<')) {
            $target = self::OLDEST_TARGET_PHP_VERSION;
        }
        $requirement = \json_encode($php_version_constraint, \JSON_UNESCAPED_SLASHES);
        $target_comment = "Automatically inferred from composer.json requirement for \"php\" of $requirement: the newest version it allows, up to the PHP version that ran 'phan --init' ($running_version)";
        return [$target, $minimum, [
            'target_php_version' => [$target_comment],
            'minimum_target_php_version' => ["Automatically inferred from composer.json requirement for \"php\" of $requirement: the oldest version it allows"],
        ]];
    }

    private static function parseConstraintsForRange(string $constraints): ConstraintInterface
    {
        return (new VersionParser())->parseConstraints($constraints);
    }

    /**
     * Sort and return the unique directories and files to be added to the Phan config.
     * (don't return directories/files within other directories)
     *
     * @param list<string> $directory_list
     * @param list<string> $file_list
     * @param ?list<string> $parsed_extensions if set, the extensions of the files that Phan parses in directories (analyzed_file_extensions):
     * a file with another extension (`functions.inc`) is kept in file_list, where Phan parses it whatever its extension
     * @return list<list<string>> [$directory_list, $file_list]
     */
    public static function filterDirectoryAndFileList(array $directory_list, array $file_list, ?array $parsed_extensions = null): array
    {
        \sort($directory_list, \SORT_STRING);
        \sort($file_list, \SORT_STRING);
        if (count($directory_list) > 0) {
            $filter = self::createNotInDirectoryFilter($directory_list);
            $directory_list = \array_filter($directory_list, $filter);
            // (Phan compares extensions case-sensitively)
            $file_list = \array_filter($file_list, static fn(string $file): bool => $filter($file) ||
                ($parsed_extensions !== null && !\in_array(\pathinfo($file, \PATHINFO_EXTENSION), $parsed_extensions, true)));
        }
        return [
            \array_values(\array_unique($directory_list)),
            \array_values(\array_unique($file_list))
        ];
    }

    /**
     * @param string[] $directory_list
     * @return Closure(string):bool a closure that returns true if the passed in file is not within any folders in $directory_list
     */
    private static function createNotInDirectoryFilter(array $directory_list): Closure
    {
        $parts = \array_map(static function (string $path): string {
            if ($path === '.') {
                // Probably unnecessary to try to handle absolute paths and ../ in composer libraries.
                return '((?!(/|\.\.[/\\\\]|\w:\\\\)).*)';
            }
            return \preg_quote($path, '@');
        }, $directory_list);
        $prefix_filter = '@^(' . \implode('|', $parts) . ')[\\\\/]@';
        return static function (string $path) use ($prefix_filter): bool {
            return !\preg_match($prefix_filter, $path);
        };
    }

    /**
     * @param array<string,mixed> $opts
     * @return list<string>
     */
    private static function getArrayOption(array $opts, string $key): array
    {
        $values = $opts[$key] ?? [];
        if (is_string($values)) {
            return [$values];
        }
        return is_array($values) ? $values : [];
    }

    /**
     * Counts the PHP files (files starting with `<?php`) with the extensions of PHPFileFinder::OTHER_PHP_SOURCE_EXTENSIONS
     * (e.g. `.inc` and `.module` in Drupal 7 and Backdrop) in the directories that `phan --init` is about to add to `directory_list`.
     * Composer dependencies in vendor/ are not looked at.
     *
     * @param list<string> $directory_list relative to the current working directory
     * @return array<string,int> maps extensions to the number of PHP files with them, from the most common to the least common
     * @internal
     */
    public static function detectOtherPHPFileExtensions(array $directory_list): array
    {
        $directories = [];
        foreach ($directory_list as $directory) {
            $normalized = \str_replace('\\', '/', $directory);
            if ($normalized === 'vendor' || \str_starts_with($normalized, 'vendor/')) {
                continue;
            }
            $directories[] = $directory;
        }
        if (count($directories) === 0) {
            return [];
        }
        $counts = PHPFileFinder::countPHPFilesByExtension($directories);
        if (PHPFileFinder::reachedLimit()) {
            echo "Stopped looking for PHP files with extensions other than .php after " . PHPFileFinder::DEFAULT_MAX_ENTRIES . " files and directories\n";
        }
        return $counts;
    }

    /**
     * Returns true if there is at least one statement that is parseable and not an inline HTML echo statement.
     *
     * This indicates that $relative_path points to a PHP binary file that should be analyzed.
     */
    public static function isPHPBinary(string $relative_path): bool
    {
        $cwd = \getcwd();
        $absolute_path = "$cwd/$relative_path";
        if (!\file_exists($absolute_path)) {
            \printf("Failed to find '%s', continuing\n", $absolute_path);
            return false;
        }
        $contents = \file_get_contents($absolute_path);
        if (!is_string($contents)) {
            \printf("Failed to read '%s', continuing\n", $absolute_path);
            return false;
        }
        try {
            // PHP binaries can have many forms, may begin with #/usr/bin/env php.
            // We assume that if it's parsable and contains at least one PHP executable line, it's valid.
            $ast = Parser::parseCode(
                new CodeBase([], [], [], [], []),
                new Context(),
                null,
                $relative_path,
                $contents,
                true
            );
            $child_nodes = $ast->children;
            if (count($child_nodes) !== 1) {
                return true;
            }
            $node = $child_nodes[0];
            if (!$node instanceof Node) {
                // e.g. <?php 'literal';
                return true;
            }
            return $node->kind !== \ast\AST_ECHO || !is_string($node->children['expr']);
        } catch (ParseError | CompileError | ParseException) {
            return false;
        }
    }
}
