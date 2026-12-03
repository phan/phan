<?php

declare(strict_types=1);

namespace Phan\Tests\Analysis;

use Closure;
use Phan\Analysis;
use Phan\BlockAnalysisVisitor;
use Phan\IssueInstance;
use Phan\Language\Element\Method;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Output\Collector\BufferingCollector;
use Phan\Output\IssueCollectorInterface;
use Phan\Phan;
use Phan\Tests\CodeBaseAwareTestBase;
use ReflectionProperty;
use RuntimeException;

/**
 * Tests of Analyzable::analyzeWithPluginRecursionLimit(), for plugins that analyze a method on demand
 * with their own limit of the depth of recursion.
 *
 * @phan-file-suppress PhanThrowTypeAbsentForCall
 */
final class AnalyzeWithPluginRecursionLimitTest extends CodeBaseAwareTestBase
{
    private const FILE = 'analyze_with_plugin_recursion_limit_test.php';

    private const CODE = <<<'EOT'
<?php
namespace AnalyzeWithPluginRecursionLimitTest;

class C {
    /** @param int[] $x */
    public function m(array $x) {
        '@phan-debug-var $x';
    }
}

class Child extends C {
}
EOT;

    private const DEBUG_X = 'PhanDebugAnnotation @phan-debug-var requested for variable $x - it has union type int[](real=array)';

    /** @var list<string> the issues emitted while analyzing the body of the method, as "Phan's recursion depth: type message" */
    private array $issues = [];

    /** @var ?Closure(IssueInstance):void called for each issue after it is recorded */
    private ?Closure $on_issue = null;

    /** @var Method the method whose body is analyzed */
    private Method $method;

    public function setUp(): void
    {
        parent::setUp();
        Phan::setIssueCollector(new BufferingCollector());
        Analysis::parseFile($this->code_base, self::FILE, false, self::CODE);
        $this->code_base->setShouldHydrateRequestedElements(true);
        Analysis::analyzeClasses($this->code_base);
        Analysis::analyzeFunctions($this->code_base);
        $this->method = $this->code_base->getMethodByFQSEN(FullyQualifiedMethodName::fromFullyQualifiedString('\AnalyzeWithPluginRecursionLimitTest\C::m'));
        $this->issues = [];
        $this->on_issue = null;
        Phan::setIssueCollector($this->createRecordingCollector());
    }

    public function tearDown(): void
    {
        self::setPhanRecursionDepth(0);
        (new ReflectionProperty(BlockAnalysisVisitor::class, 'skip_method_nodes'))->setValue(null, null);
        Phan::setIssueCollector(new BufferingCollector());
        parent::tearDown();
    }

    private function createRecordingCollector(): IssueCollectorInterface
    {
        $test = $this;
        return new class ($test) implements IssueCollectorInterface {
            public function __construct(private readonly AnalyzeWithPluginRecursionLimitTest $test)
            {
            }

            public function collectIssue(IssueInstance $issue): void
            {
                $this->test->recordIssue($issue);
            }

            public function getCollectedIssues(): array
            {
                return [];
            }

            /** @param list<string> $files @unused-param */
            public function removeIssuesForFiles(array $files): void
            {
            }

            public function reset(): void
            {
            }
        };
    }

    /**
     * Records an issue emitted while analyzing the body of the method (called by the collector)
     */
    public function recordIssue(IssueInstance $issue): void
    {
        $this->issues[] = $this->method->getRecursionDepth() . ': ' . $issue->getIssue()->getType() . ' ' . $issue->getMessage();
        if ($this->on_issue) {
            ($this->on_issue)($issue);
        }
    }

    /** Sets Phan's own depth of recursion of the analysis of methods (Analyzable::$recursion_depth of Method) */
    private static function setPhanRecursionDepth(int $depth): void
    {
        (new ReflectionProperty(Method::class, 'recursion_depth'))->setValue(null, $depth);
    }

    private function analyzeWithPluginRecursionLimit(int $max_depth): void
    {
        $this->method->analyzeWithPluginRecursionLimit($this->method->getContext(), $this->code_base, $max_depth);
    }

    public function testAnalyzesWhenPhanIsAtItsMaximumDepth(): void
    {
        $max = Method::getMaxRecursionDepth();
        self::setPhanRecursionDepth($max);
        $this->method->analyze($this->method->getContext(), $this->code_base);
        $this->assertSame([], $this->issues, 'analyze() stops at the maximum depth');

        $scope = $this->method->getInternalScope();
        $this->analyzeWithPluginRecursionLimit(1);
        // The body is analyzed at the depth that Phan was at, with the declared types of the parameters
        $this->assertSame(["$max: " . self::DEBUG_X], $this->issues);
        $this->assertSame($max, $this->method->getRecursionDepth());
        $this->assertSame($scope, $this->method->getInternalScope());
    }

    public function testInheritedMethodHasDeclaredParameterTypes(): void
    {
        $child_method = $this->code_base->getMethodByFQSEN(FullyQualifiedMethodName::fromFullyQualifiedString('\AnalyzeWithPluginRecursionLimitTest\Child::m'));
        $this->assertNotSame($this->method, $child_method);
        $max = Method::getMaxRecursionDepth();
        self::setPhanRecursionDepth($max);
        $scopes = [$this->method->getInternalScope(), $child_method->getInternalScope()];
        $child_method->analyzeWithPluginRecursionLimit($child_method->getContext(), $this->code_base, 1);
        $this->assertSame(["$max: " . self::DEBUG_X], $this->issues);
        $this->assertSame($scopes, [$this->method->getInternalScope(), $child_method->getInternalScope()]);
    }

    public function testMethodNodeMarkedAsAlreadyAnalyzed(): void
    {
        $node = $this->method->getNode();
        $this->assertNotNull($node);
        BlockAnalysisVisitor::markMethodNodeAsAlreadyAnalyzed($node);
        $this->analyzeWithPluginRecursionLimit(1);
        $this->assertSame(['0: ' . self::DEBUG_X], $this->issues, 'The body is analyzed although the node is marked');
        $skip_method_nodes = (new ReflectionProperty(BlockAnalysisVisitor::class, 'skip_method_nodes'))->getValue();
        $this->assertInstanceOf(\WeakMap::class, $skip_method_nodes);
        $this->assertTrue($skip_method_nodes->offsetExists($node), 'The mark is left for the next analysis by Phan');
    }

    public function testPluginLimitStopsRecursion(): void
    {
        // Each analysis of the body analyzes it again, as a plugin that analyzes the callees of a recursive function would
        $this->on_issue = function (): void {
            $this->analyzeWithPluginRecursionLimit(3);
        };
        $this->analyzeWithPluginRecursionLimit(3);
        $this->assertSame(\array_fill(0, 3, '0: ' . self::DEBUG_X), $this->issues);
        $this->assertSame(0, $this->method->getRecursionDepth());

        $this->on_issue = null;
        $this->issues = [];
        $this->analyzeWithPluginRecursionLimit(0);
        $this->assertSame([], $this->issues, 'A limit of 0 never analyzes');
    }

    public function testDepthsAreRestoredWhenTheAnalysisThrows(): void
    {
        foreach ([0, Method::getMaxRecursionDepth()] as $phan_depth) {
            self::setPhanRecursionDepth($phan_depth);
            $this->issues = [];
            $this->on_issue = function (): void {
                if (\count($this->issues) >= 2) {
                    throw new RuntimeException('thrown from the analysis');
                }
                $this->analyzeWithPluginRecursionLimit(2);
            };
            try {
                $this->analyzeWithPluginRecursionLimit(2);
                $this->fail('Expected an exception');
            } catch (RuntimeException $e) {
                $this->assertSame('thrown from the analysis', $e->getMessage());
            }
            $this->assertCount(2, $this->issues);
            $this->assertSame($phan_depth, $this->method->getRecursionDepth(), "Phan's depth is unchanged");

            // The depth of the plugin was restored: the full limit is available again
            $this->issues = [];
            $this->on_issue = function (): void {
                $this->analyzeWithPluginRecursionLimit(2);
            };
            $this->analyzeWithPluginRecursionLimit(2);
            $this->assertCount(2, $this->issues);
        }
    }
}
