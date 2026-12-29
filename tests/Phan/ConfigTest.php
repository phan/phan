<?php

declare(strict_types=1);

namespace Phan\Tests;

use Phan\Config;

/**
 * Unit tests of Phan's analysis creating the expected element representations on snippets of code.
 */
final class ConfigTest extends TestBase
{
    public function testDefaultsValid(): void
    {
        $this->assertSame([], Config::getConfigErrors(Config::DEFAULT_CONFIGURATION), 'default configuration should be valid');
    }

    public function testCacheDirectoryType(): void
    {
        $this->assertSame([], Config::getConfigErrors(['cache_directory' => null]));
        $this->assertSame([], Config::getConfigErrors(['cache_directory' => '.cache/phan']));
        $this->assertSame(
            ["Invalid config value for 'cache_directory': Expected a string, but got type 'integer'"],
            Config::getConfigErrors(['cache_directory' => 42])
        );
    }

    public function testWarnsInvalid(): void
    {
        $config = \array_merge(
            Config::DEFAULT_CONFIGURATION,
            [
                'plugins' => 'SomePlugin',
                'target_php_version' => ['8.4'],
                'file_list' => [2],
            ]
        );
        $expected_errors = [
            "Invalid config value for 'file_list': Expected a list of strings: index 0 is type 'integer'",
            "Invalid config value for 'plugins': Expected a list of strings, but got type 'string'",
            "Invalid config value for 'target_php_version': Expected a scalar, but got type 'array'",
        ];
        $this->assertSame($expected_errors, Config::getConfigErrors($config), 'Should warn for invalid settings');
    }

    public function testUnknownConfigSettingWarnings(): void
    {
        $config = [
            'directory_list' => ['src'],
            'backward_compatibility_checks' => false,
            'dead_code_detecton' => true,
            'progress_bar_sample_rate' => 0.1,
            'plugin' => [],
            'totally_custom_setting' => 1,
            '__analyze_twice' => false,
            'plugin_config' => ['custom_plugin_setting' => 1],
            0 => 'value with an integer key',
        ];
        $this->assertSame([
            "Unknown config setting 'backward_compatibility_checks' in config.php: removed in Phan 6 (there is no separate backward compatibility check any more), it has no effect",
            "Unknown config setting 'dead_code_detecton' in config.php (did you mean 'dead_code_detection'?): it has no effect",
            "Unknown config setting 'progress_bar_sample_rate' in config.php: removed in Phan 1.0 (replaced by 'progress_bar_sample_interval', in seconds), it has no effect",
            "Unknown config setting 'plugin' in config.php (did you mean 'plugin_config' or 'plugins'?): it has no effect",
            "Unknown config setting 'totally_custom_setting' in config.php: it has no effect",
            "Unknown config setting '0' in config.php: it has no effect",
        ], Config::getUnknownConfigSettingWarnings($config, 'config.php'));

        $config['skip_unknown_config_settings_warning'] = true;
        $this->assertSame([], Config::getUnknownConfigSettingWarnings($config, 'config.php'));
        $this->assertSame([], Config::getUnknownConfigSettingWarnings(Config::DEFAULT_CONFIGURATION, 'config.php'));
    }

    public function testExplainedConfigSettingsAreUnknown(): void
    {
        foreach (Config::UNKNOWN_CONFIG_SETTING_EXPLANATIONS as $name => $_) {
            $this->assertArrayNotHasKey($name, Config::DEFAULT_CONFIGURATION);
        }
    }

    /**
     * Phan's own config and the configs used by the tests must not have settings that Phan does not know.
     */
    public function testRepositoryConfigsHaveNoUnknownSettings(): void
    {
        $root = \dirname(__DIR__, 2);
        $config_files = \array_merge(
            [$root . '/.phan/config.php'],
            \glob($root . '/tests/*/config.php') ?: [],
            \glob($root . '/tests/*/.phan/config.php') ?: [],
            \glob($root . '/tests/*/*/.phan/config.php') ?: [],
            \glob($root . '/tests/.phan_for_test/config.php') ?: [],
            \glob($root . '/tests/multi_files/src/*_config.php') ?: []
        );
        $this->assertGreaterThan(20, count($config_files));
        $this->assertNotEmpty($config_files);
        // Some of the test configs read $_SERVER['HOME'], which is not set on Windows.
        $had_home = \array_key_exists('HOME', $_SERVER);
        if (!$had_home) {
            $_SERVER['HOME'] = \sys_get_temp_dir();
        }
        try {
            foreach ($config_files as $config_file) {
                $config = require($config_file);
                if (!\is_array($config)) {
                    continue;
                }
                $this->assertSame([], Config::getUnknownConfigSettingWarnings($config, $config_file));
            }
        } finally {
            if (!$had_home) {
                unset($_SERVER['HOME']);
            }
        }
    }

    /**
     * @dataProvider warnsEnableCompletionProvider
     */
    public function testWarnsEnableCompletion(mixed $value, string ...$expected_errors): void
    {
        $config = ['language_server_enable_completion' => $value];
        $this->assertSame($expected_errors, Config::getConfigErrors($config));
    }


    /**
     * @return list<list>
     */
    public static function warnsEnableCompletionProvider(): array
    {
        return [
            [false],
            [true],
            [Config::COMPLETION_VSCODE],
            [[], "Invalid config value for 'language_server_enable_completion': Expected a scalar, but got type 'array'"],
        ];
    }

    public function testWarnsInvalidProcessFileAssignment(): void
    {
        $this->assertSame([], Config::getConfigErrors(['internal_access_scope' => 'namespace']));
        $this->assertSame([], Config::getConfigErrors(['internal_access_scope' => 'package']));
        $this->assertSame(
            ["Invalid config value for 'internal_access_scope': Expected 'namespace' or 'package', but got 'project'"],
            Config::getConfigErrors(['internal_access_scope' => 'project'])
        );
        $this->assertSame([], Config::getConfigErrors(['internal_access_ignored_directory_list' => ['vendor/phpunit/phpunit/']]));
        $this->assertSame(
            ["Invalid config value for 'internal_access_ignored_directory_list': Expected a list of strings, but got type 'string'"],
            Config::getConfigErrors(['internal_access_ignored_directory_list' => 'vendor/phpunit/phpunit/'])
        );
        $this->assertSame([], Config::getConfigErrors(['process_file_assignment' => 'hierarchy']));
        $this->assertSame([], Config::getConfigErrors(['process_file_assignment' => 'balanced']));
        $this->assertSame(
            ["Invalid config value for 'process_file_assignment': Expected 'hierarchy' or 'balanced', but got 'balance'"],
            Config::getConfigErrors(['process_file_assignment' => 'balance'])
        );
        $this->assertSame(
            ["Invalid config value for 'process_file_assignment': Expected 'hierarchy' or 'balanced', but got type 'boolean'"],
            Config::getConfigErrors(['process_file_assignment' => true])
        );
    }

    public function testScalarImplicitPartial(): void
    {
        Config::setValue('scalar_implicit_partial', ['null' => ['int', 'string', 'false'], 'int' => ['string', 'null']]);
        $this->assertSame([
            'null' => ['int', 'string', 'false'],
            'int' => ['string', 'null', 'non-falsy-string'],
            'non-zero-int' => ['string', 'non-falsy-string'],
        ], Config::getValue('scalar_implicit_partial'), 'should add implied allowed casts');
        Config::setValue('scalar_implicit_partial', []);
        $this->assertSame([], Config::getValue('scalar_implicit_partial'));
    }
}
