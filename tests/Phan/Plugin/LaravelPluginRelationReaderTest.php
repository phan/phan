<?php

declare(strict_types=1);

namespace Phan\Tests\Plugin;

use ast;
use ast\Node;
use LaravelPlugin\RelationReader;
use LaravelPlugin\StaticEvaluator;
use LaravelPlugin\UnresolvedValue;
use Phan\Tests\TestBase;

require_once \dirname(__DIR__, 3) . '/.phan/plugins/LaravelPlugin/StaticEvaluator.php';
require_once \dirname(__DIR__, 3) . '/.phan/plugins/LaravelPlugin/RelationReader.php';

/**
 * Tests of the reader of relation methods that LaravelPlugin uses for the relation properties of Eloquent models,
 * and of StaticEvaluator::findPropertyDefault(), which it uses for `$passthru` and `$builder`.
 */
final class LaravelPluginRelationReaderTest extends TestBase
{
    /**
     * Returns [method name, arguments, is chained] for the relation call found in the body of the method `rel()` of `App\M`.
     *
     * @return ?array{0:string,1:list<mixed>,2:bool}
     */
    private static function read(string $body): ?array
    {
        $code = "<?php\nnamespace App;\nuse App\\Models\\Post;\nclass M {\n    public function rel() {\n$body\n    }\n}\n";
        $root = StaticEvaluator::parseCode($code);
        self::assertInstanceOf(Node::class, $root);
        $found = StaticEvaluator::findMethodStatements($root, 'App\M', 'rel');
        self::assertNotNull($found);
        [$evaluator, $stmts] = $found;
        $result = RelationReader::findRelationCall($stmts);
        if ($result === null) {
            return null;
        }
        [$call, $is_chained, $chained_calls] = $result;
        self::assertSame($is_chained, (bool)$chained_calls);
        self::assertSame(ast\AST_METHOD_CALL, $call->kind);
        $args = [];
        foreach ($call->children['args']->children as $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                $arg = $arg->children['expr'];
            }
            $value = $evaluator->evaluate($arg);
            self::assertNotInstanceOf(UnresolvedValue::class, $value);
            $args[] = $value;
        }
        return [(string)$call->children['method'], $args, $is_chained];
    }

    public function testRelationCalls(): void
    {
        $this->assertSame(['hasMany', ['App\Models\Post', 'author_id'], false], self::read('return $this->hasMany(Post::class, \'author_id\');'));
        $this->assertSame(['belongsTo', ['App\Team'], false], self::read('return $this->belongsTo(Team::class);'));
        $this->assertSame(['morphTo', [], false], self::read('return $this->morphTo();'));
        $this->assertSame(['hasOne', ['App\M', null, -1, ['x' => [1, 2.5]]], false], self::read('return $this->hasOne(self::class, null, -1, ["x" => [1, 2.5]]);'));
        $this->assertSame(['belongsTo', ['App\Team', 'team_id'], false], self::read('return $this->belongsTo(Team::class, foreignKey: "team_id");'));
        $this->assertSame(['hasMany', ['App\Models\Post'], true], self::read('return $this->hasMany(Post::class)->latest()->where("a", $x);'));
    }

    public function testChainedCalls(): void
    {
        $root = StaticEvaluator::parseCode("<?php\nclass M {\n    public function rel() {\n        return \$this->belongsTo(Team::class)->getRelated()->owner();\n    }\n}\n");
        self::assertInstanceOf(Node::class, $root);
        $found = StaticEvaluator::findMethodStatements($root, 'M', 'rel');
        self::assertNotNull($found);
        $result = RelationReader::findRelationCall($found[1]);
        self::assertNotNull($result);
        [$call, $is_chained, $chained_calls] = $result;
        $this->assertSame('belongsTo', $call->children['method']);
        $this->assertTrue($is_chained);
        // The calls that follow, the first one first
        $this->assertSame(['getRelated', 'owner'], \array_map(static fn (Node $node): string => (string)$node->children['method'], $chained_calls));
    }

    public function testUnreadableBodies(): void
    {
        // Not a literal argument
        $this->assertNull(self::read('return $this->hasMany($this->related);'));
        $this->assertNull(self::read('return $this->hasMany(static::class);'));
        $this->assertNull(self::read('return $this->hasMany(...$args);'));
        $this->assertNull(self::read('return $this->hasMany(SOME_CONSTANT);'));
        $this->assertNull(self::read('return $this->hasMany("App\\\\" . $name);'));
        // Not a call on $this, or more than one statement, or no return
        $this->assertNull(self::read('return $other->hasMany(Post::class);'));
        $this->assertNull(self::read('$x = 1; return $this->hasMany(Post::class);'));
        $this->assertNull(self::read('if ($x) { return $this->hasMany(Post::class); } return $this->hasOne(Post::class);'));
        $this->assertNull(self::read('$this->hasMany(Post::class);'));
        $this->assertNull(self::read('return $this->hasMany(...);'));
        $this->assertNull(self::read('return $this->{$name}(Post::class);'));
        $this->assertNull(self::read('return Post::query();'));
    }

    public function testIsLiteral(): void
    {
        $root = StaticEvaluator::parseCode('<?php [1, -2.5, "s", null, TRUE, false, A::class, ["k" => [1]]]; [$x]; [...$y]; [CONSTANT]; [static::class]; [$o::class]; [f()];');
        self::assertInstanceOf(Node::class, $root);
        $results = [];
        foreach ($root->children as $stmt) {
            self::assertInstanceOf(Node::class, $stmt);
            $results[] = RelationReader::isLiteral($stmt);
        }
        $this->assertSame([true, false, false, false, false, false, false], $results);
    }

    public function testFindPropertyDefault(): void
    {
        $code = <<<'EOT'
<?php
namespace App\Models;
use App\Builders\PostBuilder;
class Other { protected static string $builder = Wrong::class; }
class Post extends Model
{
    public $x = 1, $passthru = ['count', 'exists'];
    protected static string $builder = PostBuilder::class;
    protected $computed = PREFIX . 'x';
}
EOT;
        $root = StaticEvaluator::parseCode($code);
        self::assertInstanceOf(Node::class, $root);
        $this->assertSame('App\Builders\PostBuilder', StaticEvaluator::findPropertyDefault($root, 'App\Models\Post', 'builder'));
        $this->assertSame(['count', 'exists'], StaticEvaluator::findPropertyDefault($root, 'App\Models\Post', 'passthru'));
        $this->assertSame('App\Models\Wrong', StaticEvaluator::findPropertyDefault($root, 'App\Models\Other', 'builder'));
        $this->assertInstanceOf(UnresolvedValue::class, StaticEvaluator::findPropertyDefault($root, 'App\Models\Post', 'computed'));
        $this->assertInstanceOf(UnresolvedValue::class, StaticEvaluator::findPropertyDefault($root, 'App\Models\Post', 'missing'));
        $this->assertInstanceOf(UnresolvedValue::class, StaticEvaluator::findPropertyDefault($root, 'App\Models\Missing', 'builder'));
    }
}
