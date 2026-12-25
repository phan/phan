<?php

declare(strict_types=1);

namespace Phan\Tests\Output\Collector;

use Phan\Issue;
use Phan\IssueInstance;
use Phan\Output\Collector\BufferingCollector;
use Phan\Tests\TestBase;

/**
 * Tests of how BufferingCollector sorts and deduplicates `IssueInstance`s
 */
final class BufferingCollectorTest extends TestBase
{
    private const PLUGIN_TEMPLATE = 'Saw {CODE} of type {TYPE:nodedup} 100%% of the time, expected {TYPE}';

    /**
     * @param list<IssueInstance> $issues
     * @return list<string>
     */
    private static function collect(array $issues): array
    {
        $collector = new BufferingCollector();
        foreach ($issues as $issue) {
            $collector->collectIssue($issue);
        }
        return \array_map(static function (IssueInstance $issue): string {
            return $issue->getFile() . ':' . $issue->getLine() . ' ' . $issue->getMessage();
        }, $collector->getCollectedIssues());
    }

    /**
     * @param string $code the argument expression
     * @param string $type the inferred type of $code
     */
    private static function argumentIssue(string $code, string $type, string $expected_type = 'string', int $line = 7): IssueInstance
    {
        return new IssueInstance(
            Issue::fromType(Issue::TypeMismatchArgumentInternal),
            'a.php',
            $line,
            [1, 'string', $code, $type, '\strlen()', $expected_type]
        );
    }

    /**
     * @param list<string|int> $template_parameters
     */
    private static function pluginIssue(string $template, array $template_parameters): IssueInstance
    {
        $issue = new Issue('PhanPluginExample', Issue::CATEGORY_PLUGIN, Issue::SEVERITY_NORMAL, $template, Issue::REMEDIATION_B, Issue::TYPE_ID_UNKNOWN);
        return new IssueInstance($issue, 'a.php', 7, $template_parameters);
    }

    public function testKeepsShortestMessageOfDuplicates(): void
    {
        $issues = [
            self::argumentIssue('$this->p', 'array<string,int>|array<string,string>'),
            self::argumentIssue('$this->p', 'array{a:1}'),
            self::argumentIssue('$this->p', 'array{b:1}'),
        ];
        $expected = ['a.php:7 Argument 1 ($string) is $this->p of type array{a:1} but \strlen() takes string'];
        $this->assertSame($expected, self::collect($issues));
        $this->assertSame($expected, self::collect(\array_reverse($issues)), 'should not depend on the order of the issues');
    }

    public function testKeepsDifferentIssues(): void
    {
        $issues = [
            self::argumentIssue('$b', 'array', 'string', 10),
            self::argumentIssue('$b', 'array'),
            self::argumentIssue('$a', 'array{a:1}'),
            self::argumentIssue('$b', 'array', 'int'),
        ];
        $this->assertSame([
            'a.php:7 Argument 1 ($string) is $a of type array{a:1} but \strlen() takes string',
            'a.php:7 Argument 1 ($string) is $b of type array but \strlen() takes int',
            'a.php:7 Argument 1 ($string) is $b of type array but \strlen() takes string',
            'a.php:10 Argument 1 ($string) is $b of type array but \strlen() takes string',
        ], self::collect($issues));
    }

    public function testPluginTemplate(): void
    {
        $issue = self::pluginIssue(self::PLUGIN_TEMPLATE, ['$x', 'array', 'int']);
        $this->assertSame('Saw {CODE} of type {TYPE} 100%% of the time, expected {TYPE}', $issue->getIssue()->getTemplateRaw());
        $this->assertSame('Saw %s of type %s 100%% of the time, expected %s', $issue->getIssue()->getTemplate());
        $this->assertSame('Saw %s of type %s 100%% of the time, expected %s', Issue::templateToFormatString(self::PLUGIN_TEMPLATE));
        $this->assertSame('Saw $x of type array 100% of the time, expected int', $issue->getMessage());

        $this->assertSame([
            'a.php:7 Saw $x of type array 100% of the time, expected int',
            'a.php:7 Saw $x of type array 100% of the time, expected string',
        ], self::collect([
            $issue,
            self::pluginIssue(self::PLUGIN_TEMPLATE, ['$x', 'array{a:1}', 'int']),
            self::pluginIssue(self::PLUGIN_TEMPLATE, ['$x', 'array', 'string']),
        ]));
    }

    public function testTypesAreNotIgnoredByDefault(): void
    {
        $this->assertCount(2, self::collect([
            self::pluginIssue('Saw {CODE} of type {TYPE}', ['$x', 'array']),
            self::pluginIssue('Saw {CODE} of type {TYPE}', ['$x', 'array{a:1}']),
        ]));
    }
}
