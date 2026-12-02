<?php

declare(strict_types=1);

namespace Phan\Tests;

/**
 * Tests of what Phan does for functions of a PHP extension that is not loaded in the PHP that runs Phan,
 * where Phan only has its signature map (and no reflection).
 *
 * Each file in `tests/misc/unloaded_extension_files/src` names the extension with a line
 * `// Requires that the PHP extension NAME is not loaded`, and is skipped if that extension is loaded.
 */
final class UnloadedExtensionTest extends AbstractPhanFileTestBase
{
    /**
     * This reads all files in `tests/misc/unloaded_extension_files/src`, runs
     * the analyzer on each and compares the output
     * to the files' counterpart in
     * `tests/misc/unloaded_extension_files/expected`
     *
     * @param string[] $test_file_list
     * @param string $expected_file_path
     *
     * @dataProvider getTestFiles
     */
    public function testFiles(array $test_file_list, string $expected_file_path, ?string $config_file_path = null): void
    {
        foreach ($test_file_list as $test_file) {
            $contents = (string)\file_get_contents($test_file);
            if (\preg_match_all('@^// Requires that the PHP extension (\w+) is not loaded\b@m', $contents, $matches) === 0) {
                $this->fail("$test_file does not say which PHP extension must not be loaded");
            }
            foreach ($matches[1] as $extension) {
                if (\extension_loaded($extension)) {
                    $this->markTestSkipped("The PHP extension $extension is loaded");
                }
            }
        }
        parent::testFiles($test_file_list, $expected_file_path, $config_file_path);
    }

    /**
     * @suppress PhanUndeclaredConstant
     */
    public static function getTestFiles(): array
    {
        return self::scanSourceFilesDir(\UNLOADED_EXTENSION_TEST_FILE_DIR, \UNLOADED_EXTENSION_EXPECTED_DIR);
    }
}
