<?php

declare(strict_types=1);

namespace Phan\Tests;

use const DIRECTORY_SEPARATOR;
use const MULTI_EXPECTED_DIR;
use const MULTI_FILE_DIR;

/**
 * Integration tests that require more than 1 files in a codebase to reproduce
 * (e.g. regression tests for bugs, tests of expected functionality for multiple files, etc)
 *
 * @see self::getTestFiles() for how file groups are represented to test.
 */
class MultiFileTest extends AbstractPhanFileTestBase
{

    /**
     * @suppress PhanUndeclaredConstant
     *
     * The constant MULTI_FILE_DIR is defined in `phpunit.xml`.
     * @return list<array{0:list<string>,1:string}>
     */
    public static function getTestFiles(): array
    {
        return [
            // Issue #157
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '157_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '157_b.php'
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '157.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX
            ],

            // Issue #245
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '245_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '245_b.php'
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '245.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX
            ],

            // Issue #301
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '301_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '301_b.php'
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '301.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX
            ],

            // Issue #321
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '321_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '321_b.php'
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '321.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '321_config.php',
            ],

            // Issue #551
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '551_b.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '551_c.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '551_a.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '551.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX
            ],

            // `@phpstan-import-type` from classes in files that are parsed later
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '5990_consumer.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '5990_provider5990.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '5990_guarded5990.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '5990_tag.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '5990.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX
            ],
            // #699
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '699.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '699.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '699_config.php',
            ],

            // #704
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '704.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '704.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '704_config.php',
            ],

            // #1898
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '1898_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '1898_b.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '1898.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
            ],
            // #3085
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '3085.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '3085.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '3085_config.php',
            ],
            // #3706
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '3706_BagOStuff.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '3706_MediumBagOStuff.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '3706_StorageAwareness.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '3706.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
            ],
            // #4827
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '4827_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '4827_b.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '4827.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
            ],
            // #6001 - Global variable type pollution in incremental analysis
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6001_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6001_b.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6001.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
            ],
            // Statement-level `/** @var T $this */` and `/** @var T $x */` in the global scope of a template are local to that file,
            // in both orders of analysis.
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6065_template.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6065_other.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6065.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
            ],
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6065_other.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6065_template.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6065.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
            ],
            // A literal class_alias() call creates an undeclared class while enable_class_alias_support is false:
            // the issues about that class suggest the setting.
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6080_aliases.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6080_use.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6080.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6080_config.php',
            ],
            // A non-null value assigned to a property declared as nullable does not make reads of it that are analyzed later
            // non-nullable: the same issues in both orders of analysis.
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6134_assign.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6134_read.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6134.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
            ],
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6134_read.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6134_assign.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6134.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
            ],
            // PhanGenericConstructorTypes for a generic class without a constructor is reported at each instantiation,
            // whichever is analyzed first (for a class in the analyzed code and for one in exclude_analysis_directory_list).
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_vendor' . DIRECTORY_SEPARATOR . 'Queue6135.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_generic.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_b.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6135.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_config.php',
            ],
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_b.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_a.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_generic.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_vendor' . DIRECTORY_SEPARATOR . 'Queue6135.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6135.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6135_config.php',
            ],
            // A declared nullable return type stays nullable when types are added to it from return statements.
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6136_returns.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6136_use.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6136.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6136_config.php',
            ],
            [
                [
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6136_use.php',
                    MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6136_returns.php',
                ],
                MULTI_EXPECTED_DIR . DIRECTORY_SEPARATOR . '6136.php' . AbstractPhanFileTestBase::EXPECTED_SUFFIX,
                MULTI_FILE_DIR . DIRECTORY_SEPARATOR . '6136_config.php',
            ],
            // Manually add additional file sets and expected
            // output here.

        ];
    }
}
