<?php

declare(strict_types=1);

namespace Phan\Tests\AST;

use Phan\Analysis;
use Phan\CodeBase;
use Phan\IssueInstance;
use Phan\Output\Collector\BufferingCollector;
use Phan\Phan;
use Phan\Tests\TestBase;

/**
 * Tests that the daemon and the language server, which analyze a file again after it was edited,
 * don't keep what a statement-level `(at)var` annotation did in an earlier version of the file.
 *
 * @phan-file-suppress PhanThrowTypeAbsentForCall
 */
final class InlineVarCommentsReanalysisTest extends TestBase
{
    /**
     * @return list<string> the issues of analyzing a.php (with $a_contents) and then b.php
     */
    private static function analyze(CodeBase $code_base, string $a_contents, string $b_contents): array
    {
        $collector = new BufferingCollector();
        Phan::setIssueCollector($collector);
        $a = 'inline_var_reanalysis_a.php';
        $b = 'inline_var_reanalysis_b.php';
        Analysis::parseFile($code_base, $a, false, $a_contents);
        Analysis::parseFile($code_base, $b, false, $b_contents);
        Analysis::analyzeFile($code_base, $a, null, $a_contents);
        Analysis::analyzeFile($code_base, $b, null, $b_contents);
        return \array_map(static fn(IssueInstance $issue): string => $issue->getFile() . ':' . $issue->getLine() . ' ' . $issue->getIssue()->getType(), $collector->getCollectedIssues());
    }

    public function testAnnotationRemovedFromFile(): void
    {
        $code_base = new CodeBase([], [], [], [], []);
        $b_contents = "<?php\necho \$v6065;\n";
        // The annotated variable is local to a.php, also after an assignment in a branch
        $a1 = self::analyze($code_base, "<?php\n/** @var string \$v6065 */\necho \$v6065;\nif (rand()) { \$v6065 = 'x'; }\n", $b_contents);
        // After the annotation is removed, the assignment is shared with b.php as usual.
        // (An assignment in both branches of an `if` is folded into the global scope after the `if`)
        $a2 = self::analyze($code_base, "<?php\nif (rand()) { \$v6065 = 'x'; } else { \$v6065 = 'y'; }\n", $b_contents);
        $this->assertSame([['inline_var_reanalysis_b.php:2 PhanUndeclaredGlobalVariable'], []], [$a1, $a2]);
    }
}
