<?php

declare(strict_types=1);

namespace Phan\Tests\Plugin;

use ast\Node;
use LaravelPlugin\StaticEvaluator;
use LaravelPlugin\UnresolvedValue;
use Phan\Tests\TestBase;

require_once \dirname(__DIR__, 3) . '/.phan/plugins/LaravelPlugin/StaticEvaluator.php';

/**
 * Tests of the static evaluator that LaravelPlugin uses to read configuration files without running them.
 */
final class LaravelPluginStaticEvaluatorTest extends TestBase
{
    /**
     * Evaluates the expression returned by $code.
     *
     * @param ?array<mixed> $default_aliases
     */
    private static function evaluateReturn(string $code, ?array $default_aliases = null): mixed
    {
        $root = StaticEvaluator::parseCode($code);
        self::assertInstanceOf(Node::class, $root);
        $found = StaticEvaluator::findReturnedExpression($root, $default_aliases);
        self::assertNotNull($found);
        return $found[0]->evaluate($found[1]);
    }

    public function testLiterals(): void
    {
        $this->assertSame(
            ['a' => 'x', 'b' => 1, 'c' => 1.5, 'd' => true, 'e' => false, 'f' => null, 'g' => -2, 0 => 'list'],
            self::evaluateReturn("<?php return ['a' => 'x', 'b' => 1, 'c' => 1.5, 'd' => true, 'e' => FALSE, 'f' => null, 'g' => -2, 'list'];")
        );
    }

    public function testNestedArrays(): void
    {
        $this->assertSame(
            ['defaults' => ['guard' => 'web'], 'guards' => ['web' => ['driver' => 'session', 'provider' => 'users']], 'old' => [1, 2]],
            self::evaluateReturn("<?php return ['defaults' => ['guard' => 'web'], 'guards' => ['web' => ['driver' => 'session', 'provider' => 'users']], 'old' => array(1, 2)];")
        );
    }

    public function testClassNames(): void
    {
        $code = <<<'EOT'
<?php
namespace App\Config;

use App\Models\User;
use Illuminate\Support\Facades as F;
use App\{Admin as Boss, Things\Thing};
use function App\helper;

return [
    'imported' => User::class,
    'aliased' => F\DB::class,
    'group' => Boss::class,
    'group2' => Thing::class,
    'relative' => Models\Post::class,
    'qualified' => \Fully\Qualified::class,
    'namespace' => namespace\Local::class,
    'unqualified' => Other::class,
    'helper' => helper::class,
    'self' => self::class,
];
EOT;
        $value = self::evaluateReturn($code);
        $this->assertIsArray($value);
        $this->assertSame('App\Models\User', $value['imported']);
        $this->assertSame('Illuminate\Support\Facades\DB', $value['aliased']);
        $this->assertSame('App\Admin', $value['group']);
        $this->assertSame('App\Things\Thing', $value['group2']);
        $this->assertSame('App\Config\Models\Post', $value['relative']);
        $this->assertSame('Fully\Qualified', $value['qualified']);
        $this->assertSame('App\Config\Local', $value['namespace']);
        $this->assertSame('App\Config\Other', $value['unqualified']);
        // `use function` does not import a class
        $this->assertSame('App\Config\helper', $value['helper']);
        // Not in a class
        $this->assertSame(UnresolvedValue::instance(), $value['self']);
    }

    public function testClassNamesWithoutNamespace(): void
    {
        $this->assertSame(
            ['App\Models\User', 'Illuminate\Support\Facades\App', 'Illuminate\Support\Facades\Auth'],
            self::evaluateReturn("<?php\nuse Illuminate\Support\Facades\Auth;\nreturn [App\Models\User::class, Illuminate\Support\Facades\App::class, Auth::class];")
        );
    }

    public function testEnv(): void
    {
        $value = self::evaluateReturn(
            "<?php\nuse App\Models\User;\nreturn ['model' => env('AUTH_MODEL', User::class), 'guard' => \\env('AUTH_GUARD', 'web'), 'none' => env('X'), 'nested' => env('A', env('B', 'b')), 'named' => env('A', default: 'a')];"
        );
        $this->assertIsArray($value);
        $this->assertSame('App\Models\User', $value['model']);
        $this->assertSame('web', $value['guard']);
        // Without a default, env() is null unless the variable is set: unknown (the environment is never read)
        $this->assertSame(UnresolvedValue::instance(), $value['none']);
        $this->assertSame('b', $value['nested']);
        $this->assertSame(UnresolvedValue::instance(), $value['named']);
    }

    public function testUnresolved(): void
    {
        $code = <<<'EOT'
<?php
return [
    'concat' => base_path() . '/x',
    'ternary' => $debug ? 'a' : 'b',
    'call' => storage_path('logs'),
    'static_call' => Foo::bar(),
    'const' => PHP_EOL,
    'class_const' => Foo::BAR,
    'variable' => $x,
    'known' => 'still known',
];
EOT;
        $value = self::evaluateReturn($code);
        $this->assertIsArray($value);
        foreach (['concat', 'ternary', 'call', 'static_call', 'const', 'class_const', 'variable'] as $key) {
            $this->assertSame(UnresolvedValue::instance(), $value[$key], $key);
        }
        $this->assertSame('still known', $value['known']);
        // An array with a key that is not known, or with a spread, is unknown as a whole
        $this->assertSame(UnresolvedValue::instance(), self::evaluateReturn("<?php return [FOO => 'x', 'a' => 'b'];"));
        $this->assertSame(UnresolvedValue::instance(), self::evaluateReturn("<?php return ['a' => 'b', ...\$other];"));
        $this->assertSame(UnresolvedValue::instance(), self::evaluateReturn("<?php return require 'other.php';"));
    }

    public function testDefaultAliasesChain(): void
    {
        $defaults = ['App' => 'Illuminate\Support\Facades\App', 'DB' => 'Illuminate\Support\Facades\DB'];
        $code = <<<'EOT'
<?php
use Illuminate\Support\Facades\Facade;
use App\Facades\Example;

return [
    'merged' => Facade::defaultAliases()->merge([
        'Example' => Example::class,
        'DB' => App\Database::class,
    ])->toArray(),
    'plain' => Facade::defaultAliases()->toArray(),
    'fq' => \Illuminate\Support\Facades\Facade::defaultAliases()->merge([])->toArray(),
    'other_method' => Facade::defaultAliases()->except(['DB'])->toArray(),
    'other_class' => Other::defaultAliases()->toArray(),
];
EOT;
        $value = self::evaluateReturn($code, $defaults);
        $this->assertIsArray($value);
        $this->assertSame(
            ['App' => 'Illuminate\Support\Facades\App', 'DB' => 'App\Database', 'Example' => 'App\Facades\Example'],
            $value['merged']
        );
        $this->assertSame($defaults, $value['plain']);
        $this->assertSame($defaults, $value['fq']);
        $this->assertSame(UnresolvedValue::instance(), $value['other_method']);
        $this->assertSame(UnresolvedValue::instance(), $value['other_class']);

        // Without the default aliases (e.g. Facade.php could not be read), the chain is unknown
        $value = self::evaluateReturn($code);
        $this->assertIsArray($value);
        $this->assertSame(UnresolvedValue::instance(), $value['merged']);
    }

    public function testFindMethodStatements(): void
    {
        $code = <<<'EOT'
<?php
namespace Illuminate\Foundation;

use Illuminate\Contracts\Container\Container;

class Application
{
    public function registerCoreContainerAliases()
    {
        foreach ([
            'app' => [self::class, Container::class],
            'cache' => [\Illuminate\Cache\CacheManager::class],
        ] as $key => $aliases) {
        }
    }
}
EOT;
        $root = StaticEvaluator::parseCode($code);
        $this->assertInstanceOf(Node::class, $root);
        $found = StaticEvaluator::findMethodStatements($root, 'Illuminate\Foundation\Application', 'registerCoreContainerAliases');
        $this->assertNotNull($found);
        [$evaluator, $stmts] = $found;
        $foreach = $stmts->children[0];
        $this->assertInstanceOf(Node::class, $foreach);
        $this->assertSame(
            ['app' => ['Illuminate\Foundation\Application', 'Illuminate\Contracts\Container\Container'], 'cache' => ['Illuminate\Cache\CacheManager']],
            $evaluator->evaluate($foreach->children['expr'])
        );
        $this->assertNull(StaticEvaluator::findMethodStatements($root, 'Illuminate\Foundation\Application', 'missing'));
        $this->assertNull(StaticEvaluator::findMethodStatements($root, 'Other\Application', 'registerCoreContainerAliases'));
    }

    public function testUnparsable(): void
    {
        $this->assertNull(StaticEvaluator::parseCode("<?php return [;"));
        $this->assertNull(StaticEvaluator::parseFile(__DIR__ . '/does-not-exist.php'));
        $root = StaticEvaluator::parseCode("<?php echo 'no return';");
        $this->assertInstanceOf(Node::class, $root);
        $this->assertNull(StaticEvaluator::findReturnedExpression($root));
    }
}
