<?php

declare(strict_types=1);

namespace Phan\Tests\Plugin;

use ast\Node;
use LaravelPlugin\StaticEvaluator;
use LaravelPlugin\UnresolvedValue;
use Phan\Tests\TemporaryFileTreeTrait;
use Phan\Tests\TestBase;

require_once \dirname(__DIR__, 3) . '/.phan/plugins/LaravelPlugin/StaticEvaluator.php';

/**
 * Tests of the static evaluator that LaravelPlugin uses to read configuration files without running them.
 */
final class LaravelPluginStaticEvaluatorTest extends TestBase
{
    use TemporaryFileTreeTrait;

    public function tearDown(): void
    {
        $this->removeTemporaryFileTrees();
        parent::tearDown();
    }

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
    'forget' => Facade::defaultAliases()->merge(['Example' => Example::class])->forget(['DB', 'Missing'])->toArray(),
    'forget_one' => Facade::defaultAliases()->forget('DB')->toArray(),
    'except' => Facade::defaultAliases()->except('DB', 'Missing')->toArray(),
    'only' => Facade::defaultAliases()->only(['DB'])->toArray(),
    'unknown_key' => Facade::defaultAliases()->forget([$key])->toArray(),
    'env_key' => Facade::defaultAliases()->forget(env('REMOVED_ALIAS', 'DB'))->toArray(),
    'env_key_in_list' => Facade::defaultAliases()->except(['App', env('REMOVED_ALIAS', 'DB')])->toArray(),
    'other_method' => Facade::defaultAliases()->reject('is_null')->toArray(),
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
        $this->assertSame(['App' => 'Illuminate\Support\Facades\App', 'Example' => 'App\Facades\Example'], $value['forget']);
        $this->assertSame(['App' => 'Illuminate\Support\Facades\App'], $value['forget_one']);
        $this->assertSame(['App' => 'Illuminate\Support\Facades\App'], $value['except']);
        $this->assertSame(\array_intersect_key($defaults, ['DB' => true]), $value['only']);
        $this->assertSame(UnresolvedValue::instance(), $value['unknown_key']);
        // The default of env() is not the key at runtime
        $this->assertSame(UnresolvedValue::instance(), $value['env_key']);
        $this->assertSame(UnresolvedValue::instance(), $value['env_key_in_list']);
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

    /**
     * A file that is missing (null) is distinguished from a file whose value is not known (UnresolvedValue),
     * and `return require __DIR__ . '/x.php';` is followed (statically) inside the allowed root.
     */
    public function testEvaluateFile(): void
    {
        $root = $this->createTemporaryFileTree([
            'project/config/literal.php' => "<?php\nreturn ['guard' => env('AUTH_GUARD', 'web'), 'unknown' => env('X')];\n",
            'project/config/call.php' => "<?php\nreturn App\\Config::load('auth');\n",
            'project/config/no_return.php' => "<?php\n\$x = 1;\n",
            'project/config/unparsable.php' => "<?php\nreturn [;\n",
            'project/config/string.php' => "<?php\nreturn 'x';\n",
            'project/config/require.php' => "<?php\nreturn require __DIR__ . '/nested/inner.php';\n",
            'project/config/nested/inner.php' => "<?php\nreturn require_once __DIR__ . '/../literal.php';\n",
            'project/config/require_missing.php' => "<?php\nreturn require __DIR__ . '/missing.php';\n",
            'project/config/require_dynamic.php' => "<?php\nreturn require dirname(__DIR__) . '/config/literal.php';\n",
            'project/config/require_outside.php' => "<?php\nreturn require __DIR__ . '/../../outside.php';\n",
            'project/config/cycle_a.php' => "<?php\nreturn require __DIR__ . '/cycle_b.php';\n",
            'project/config/cycle_b.php' => "<?php\nreturn include __DIR__ . '/cycle_a.php';\n",
            'outside.php' => "<?php\nreturn ['outside' => true];\n",
        ]);
        $project = "$root/project";
        $config = "$project/config";
        $unresolved = UnresolvedValue::instance();

        $this->assertNull(StaticEvaluator::evaluateFile("$config/does_not_exist.php", $project));
        $this->assertSame(['guard' => 'web', 'unknown' => $unresolved], StaticEvaluator::evaluateFile("$config/literal.php", $project));
        $this->assertSame($unresolved, StaticEvaluator::evaluateFile("$config/call.php", $project));
        $this->assertSame($unresolved, StaticEvaluator::evaluateFile("$config/no_return.php", $project));
        $this->assertSame($unresolved, StaticEvaluator::evaluateFile("$config/unparsable.php", $project));
        $this->assertSame('x', StaticEvaluator::evaluateFile("$config/string.php", $project));
        // Followed (two levels)
        $this->assertSame(['guard' => 'web', 'unknown' => $unresolved], StaticEvaluator::evaluateFile("$config/require.php", $project));
        // The file exists, but the value it returns is not known
        $this->assertSame($unresolved, StaticEvaluator::evaluateFile("$config/require_missing.php", $project));
        $this->assertSame($unresolved, StaticEvaluator::evaluateFile("$config/require_dynamic.php", $project));
        $this->assertSame($unresolved, StaticEvaluator::evaluateFile("$config/require_outside.php", $project));
        $this->assertSame($unresolved, StaticEvaluator::evaluateFile("$config/cycle_a.php", $project));
        // (With the outer directory as the allowed root, the file outside the project is read)
        $this->assertSame(['outside' => true], StaticEvaluator::evaluateFile("$config/require_outside.php", $root));
    }

    /**
     * The standard Laravel 11+ bootstrap is recognized by a call of Illuminate\Foundation\Application::configure(), not by text.
     */
    public function testContainsStaticCall(): void
    {
        $cases = [
            "<?php\nuse Illuminate\\Foundation\\Application;\nreturn Application::configure(basePath: dirname(__DIR__))->create();\n" => true,
            "<?php\n\$app = \\Illuminate\\Foundation\\Application::configure(dirname(__DIR__))->withRouting()->create();\nreturn \$app;\n" => true,
            "<?php\n// return Application::configure(basePath: dirname(__DIR__))\nreturn new \\App\\Application(__DIR__);\n" => false,
            "<?php\nuse App\\Application;\nreturn Application::configure(__DIR__)->create();\n" => false,
            "<?php\n\$app = new Illuminate\\Foundation\\Application(dirname(__DIR__));\nreturn \$app;\n" => false,
        ];
        foreach ($cases as $code => $expected) {
            $root = StaticEvaluator::parseCode($code);
            $this->assertInstanceOf(Node::class, $root);
            $this->assertSame($expected, StaticEvaluator::containsStaticCall($root, 'Illuminate\Foundation\Application', 'configure'), $code);
        }
    }

    /**
     * A bootstrap/app.php that turns off the framework's base configuration is recognized by a call of dontMergeFrameworkConfiguration().
     */
    public function testContainsMethodCall(): void
    {
        $cases = [
            "<?php\n\$app = new Illuminate\\Foundation\\Application(dirname(__DIR__));\n\$app->dontMergeFrameworkConfiguration();\nreturn \$app;\n" => true,
            "<?php\nreturn Illuminate\\Foundation\\Application::configure(dirname(__DIR__))->create()?->dontMergeFrameworkConfiguration();\n" => true,
            "<?php\n// \$app->dontMergeFrameworkConfiguration();\n\$app = new Illuminate\\Foundation\\Application(dirname(__DIR__));\nreturn \$app;\n" => false,
            "<?php\nuse Illuminate\\Foundation\\Application;\nreturn Application::configure(basePath: dirname(__DIR__))->create();\n" => false,
        ];
        foreach ($cases as $code => $expected) {
            $root = StaticEvaluator::parseCode($code);
            $this->assertInstanceOf(Node::class, $root);
            $this->assertSame($expected, StaticEvaluator::containsMethodCall($root, 'dontMergeFrameworkConfiguration'), $code);
        }
    }

    /**
     * Only a file with a single `return` (not counting those of the functions, closures and classes it declares) has a known value.
     */
    public function testOnlyOneReturn(): void
    {
        $unknown = [
            "<?php\nif (file_exists(__DIR__ . '/custom.php')) {\n    return require __DIR__ . '/custom.php';\n}\nreturn ['a' => 1];\n",
            "<?php\nif (\$x) { return ['a' => 1]; } else { return ['a' => 2]; }\n",
            "<?php\ntry {\n    return ['a' => 1];\n} catch (Exception \$e) {\n}\nreturn ['a' => 2];\n",
            "<?php\nforeach (\$list as \$x) { return [\$x]; }\nreturn [];\n",
            "<?php\nreturn ['a' => 1];\nreturn ['a' => 2];\n",
        ];
        foreach ($unknown as $code) {
            $root = StaticEvaluator::parseCode($code);
            $this->assertInstanceOf(Node::class, $root);
            $this->assertNull(StaticEvaluator::findReturnedExpression($root), $code);
        }
        // The returns of closures, functions and classes are in other scopes
        $this->assertSame(['a' => 1], self::evaluateReturn("<?php\n\$f = function () { return 2; };\nfunction g() { return 3; }\nclass C { function m() { return 4; } }\n\$h = fn() => 5;\nreturn ['a' => 1];\n"));
        // A variable that the file changes is not evaluated
        $this->assertSame(UnresolvedValue::instance(), self::evaluateReturn("<?php\n\$config = ['a' => 1];\n\$config['a'] = 2;\nreturn \$config;\n"));
        $this->assertSame(['a' => UnresolvedValue::instance()], self::evaluateReturn("<?php\nextract(['x' => 2]);\nreturn ['a' => \$x];\n"));
    }
}
