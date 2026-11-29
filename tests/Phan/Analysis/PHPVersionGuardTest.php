<?php

declare(strict_types=1);

namespace Phan\Tests\Analysis;

use ast;
use ast\Node;
use Phan\Analysis\PHPVersionGuard;
use Phan\Config;
use Phan\Language\Context;
use Phan\Tests\CodeBaseAwareTestBase;

/**
 * Unit tests of PHPVersionGuard for target ranges that the tests of tests/files (8.1 only) do not cover
 */
final class PHPVersionGuardTest extends CodeBaseAwareTestBase
{
    public function tearDown(): void
    {
        Config::reset();
        parent::tearDown();
    }

    private function evaluate(string $minimum, string $target, string $condition): ?bool
    {
        Config::setValue('target_php_version', $target);
        Config::setValue('minimum_target_php_version', $minimum);
        $node = ast\parse_code('<?php ' . $condition . ';', Config::AST_VERSION);
        $expr = $node->children[0];
        $this->assertInstanceOf(Node::class, $expr);
        return PHPVersionGuard::evaluate($this->code_base, new Context(), $expr);
    }

    /**
     * @dataProvider evaluateProvider
     */
    public function testEvaluate(?bool $expected, string $minimum, string $target, string $condition): void
    {
        $this->assertSame($expected, $this->evaluate($minimum, $target, $condition), $condition);
    }

    /**
     * @return list<array{0:?bool,1:string,2:string,3:string}>
     */
    public static function evaluateProvider(): array
    {
        return [
            // PHP_MINOR_VERSION and PHP_MAJOR_VERSION with odd values
            [true, '8.1', '8.1', 'PHP_MINOR_VERSION === 1'],
            [true, '8.1', '8.1', 'PHP_MINOR_VERSION >= 1'],
            [false, '8.1', '8.1', 'PHP_MINOR_VERSION !== 1'],
            [null, '8.1', '8.5', 'PHP_MINOR_VERSION === 3'],
            [null, '8.1', '8.5', 'PHP_MINOR_VERSION !== 3'],
            [false, '8.1', '8.5', 'PHP_MINOR_VERSION === 6'],
            [null, '8.1', '8.6', 'PHP_MINOR_VERSION === 3'],
            [true, '8.1', '8.4', 'PHP_MAJOR_VERSION === 8'],
            [false, '8.1', '8.4', 'PHP_MAJOR_VERSION === 9'],
            [null, '8.1', '8.6', 'PHP_MAJOR_VERSION === 9'],
            [null, '8.1', '8.6', 'PHP_MAJOR_VERSION >= 9'],
            [true, '8.1', '8.6', 'PHP_MAJOR_VERSION >= 8'],
            // Ranges
            [null, '8.1', '8.4', 'PHP_VERSION_ID < 80300'],
            [false, '8.3', '8.4', 'PHP_VERSION_ID < 80300'],
            [true, '8.1', '8.4', 'PHP_VERSION_ID < 80500'],
            [null, '8.1', '8.6', 'PHP_VERSION_ID < 90000'],
            [false, '8.1', '8.4', 'PHP_VERSION_ID === 80500'],
            [null, '8.1', '8.4', 'PHP_VERSION_ID === 80312'],
            // Integers that cannot be doubled
            [null, '8.1', '8.4', 'PHP_VERSION_ID < 9223372036854775807'],
            [null, '8.1', '8.4', 'PHP_MAJOR_VERSION < 9223372036854775807'],
            [null, '8.1', '8.4', 'PHP_VERSION_ID > -9223372036854775807'],
            // version_compare()
            [false, '8.1', '8.4', "-1 === version_compare(PHP_VERSION, '8')"],
            [false, '8.1', '8.4', "version_compare(PHP_VERSION, '8.1', '<')"],
            [null, '8.1', '8.4', "version_compare(PHP_VERSION, '8.1.0', '<=')"],
            [true, '8.1', '8.4', "version_compare(PHP_VERSION, '8.1', '>=')"],
            [false, '8.1', '8.4', "version_compare(PHP_VERSION, '8.1', '==')"],
            [null, '8.1', '8.4', "version_compare(PHP_VERSION, '8.1.0-dev', '<')"],
            // A prerelease of the minimum version ('8.6.0-dev', '8.6.0RC1') is below '8.6.0' and above '8.6' and '8.5.99'
            [null, '8.6', '8.6', "version_compare(PHP_VERSION, '8.6.0', '<')"],
            [null, '8.6', '8.6', "version_compare(PHP_VERSION, '8.6.0', '>=')"],
            [null, '8.6', '8.6', "version_compare('8.6.0', PHP_VERSION, '>')"],
            [false, '8.6', '8.6', "version_compare(PHP_VERSION, '8.6', '<')"],
            [false, '8.6', '8.6', "version_compare(PHP_VERSION, '8.5.99', '<=')"],
            [true, '8.6', '8.6', "version_compare(PHP_VERSION, '8.5.99', '>')"],
            [null, '8.1', '8.4', "version_compare(PHP_VERSION, '8.1.0', '<')"],
            [false, '8.1', '8.4', "version_compare(PHP_VERSION, '8.0.0', '<')"],
            [false, '8.1', '8.4', "version_compare(PHP_VERSION, '8.0.99') < 0"],
            [false, '8.6', '8.6', 'PHP_VERSION_ID < 80600'],
            // Not the global constants or function
            [null, '8.1', '8.4', 'namespace\PHP_VERSION_ID < 80000'],
            [null, '8.1', '8.4', "namespace\\version_compare(PHP_VERSION, '8.0', '<')"],
            [false, '8.1', '8.4', '\PHP_VERSION_ID < 80000 and true'],
            [true, '8.1', '8.4', 'PHP_VERSION_ID >= 80000 or $x'],
        ];
    }
}
