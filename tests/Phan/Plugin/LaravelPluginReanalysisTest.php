<?php

declare(strict_types=1);

namespace Phan\Tests\Plugin;

use Phan\Analysis;
use Phan\CodeBase;
use Phan\Config;
use Phan\Language\Context;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedGlobalStructuralElement;
use Phan\Language\Type;
use Phan\Library\FileCache;
use Phan\Output\Collector\BufferingCollector;
use Phan\Phan;
use Phan\Plugin\ConfigPluginSet;
use Phan\PluginV3;
use Phan\Tests\TemporaryFileTreeTrait;
use Phan\Tests\TestBase;

/**
 * Tests that LaravelPlugin reads the project again for each analysis (as in the daemon and the language server,
 * which analyze several times in one process when pcntl is not used), and that the class aliases it registered
 * are skipped without issues when they are no longer valid.
 */
final class LaravelPluginReanalysisTest extends TestBase
{
    use TemporaryFileTreeTrait;

    /** @var ?PluginV3 the plugin (its file can only be loaded once) */
    private static $plugin_instance = null;

    /** @var string the project root directory before the test */
    private $original_project_root = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->original_project_root = Config::getProjectRootDirectory();
        Config::reset();
        ConfigPluginSet::reset();
        Phan::setIssueCollector(new BufferingCollector());
    }

    public function tearDown(): void
    {
        $this->removeTemporaryFileTrees();
        Config::reset();
        Config::setProjectRootDirectory($this->original_project_root);
        ConfigPluginSet::reset();
        Type::clearAllMemoizations();
        FullyQualifiedGlobalStructuralElement::clearPreferredNameMap();
        FileCache::clear();
        parent::tearDown();
    }

    private static function getPluginClass(): string
    {
        if (!self::$plugin_instance) {
            $plugin = require \dirname(__DIR__, 3) . '/.phan/plugins/LaravelPlugin.php';
            self::assertInstanceOf(PluginV3::class, $plugin);
            self::$plugin_instance = $plugin;
        }
        return \get_class(self::$plugin_instance);
    }

    private static function authConfig(string $model): string
    {
        return "<?php\nreturn [\n    'defaults' => ['guard' => 'web'],\n    'guards' => ['web' => ['driver' => 'session', 'provider' => 'users']],\n" .
            "    'providers' => ['users' => ['driver' => 'eloquent', 'model' => $model::class]],\n];\n";
    }

    private static function model(string $name): string
    {
        return "<?php\nnamespace App\\Models;\nclass $name extends \\Illuminate\\Database\\Eloquent\\Model implements \\Illuminate\\Contracts\\Auth\\Authenticatable\n" .
            "{\n    public function getAuthIdentifier()\n    {\n        return 1;\n    }\n}\n";
    }

    /**
     * @throws \Phan\Exception\FQSENException (not thrown for these names)
     */
    public function testReadsTheProjectAgainForEachAnalysis(): void
    {
        $root = $this->createTemporaryFileTree([
            'bootstrap/app.php' => "<?php\nreturn Illuminate\\Foundation\\Application::configure(basePath: dirname(__DIR__))->create();\n",
            'config/auth.php' => self::authConfig('\\App\\Models\\User'),
            'app/Models/User.php' => self::model('User'),
            'app/Models/Admin.php' => self::model('Admin'),
        ]);
        Config::setProjectRootDirectory($root);
        $framework = \dirname(__DIR__, 2) . '/laravel_plugin_test/framework/src';
        $files = [
            "$framework/Illuminate/Support/Facades/Facade.php",
            "$framework/Illuminate/Support/Facades/Auth.php",
            "$framework/Illuminate/Support/Collection.php",
            "$framework/Illuminate/Foundation/Application.php",
            "$framework/Illuminate/Contracts/Auth/Authenticatable.php",
            "$framework/Illuminate/Database/Eloquent/Model.php",
            "$root/app/Models/User.php",
            "$root/app/Models/Admin.php",
        ];
        $code_base = new CodeBase([], [], [], [], []);
        foreach ($files as $file) {
            Analysis::parseFile($code_base, $file);
        }
        $code_base->setShouldHydrateRequestedElements(true);

        $plugin_class = self::getPluginClass();
        $plugin = new $plugin_class();
        $plugin->beforeAnalyze($code_base);
        $user_method = $code_base->getClassByFQSEN(FullyQualifiedClassName::fromFullyQualifiedString('\Illuminate\Support\Facades\Auth'))
            ->getMethodByName($code_base, 'user');
        $user_type = static function () use ($plugin, $code_base, $user_method): string {
            $closure = $plugin->getReturnTypeOverrides($code_base)['\Illuminate\Support\Facades\Auth::user'] ?? null;
            self::assertNotNull($closure);
            self::assertInstanceOf(FunctionInterface::class, $user_method);
            return (string)$closure($code_base, new Context(), $user_method, []);
        };
        // The first analysis uses what beforeAnalyze() read
        $this->assertSame('?\App\Models\User', $user_type());

        // The next analysis reads config/auth.php again
        \file_put_contents("$root/config/auth.php", self::authConfig('\\App\\Models\\Admin'));
        $this->assertSame('?\App\Models\Admin', $user_type());

        // A model that is not known (anymore): as declared
        \file_put_contents("$root/config/auth.php", self::authConfig('\\App\\Models\\Removed'));
        $this->assertSame('\Illuminate\Contracts\Auth\Authenticatable|null', $user_type());
    }

    /**
     * An alias registered by a plugin is not created, without issues, if its class no longer exists or its name is now a declared class.
     * @throws \Phan\Exception\FQSENException (not thrown for these names)
     */
    public function testPluginAliasesThatAreNoLongerValid(): void
    {
        $root = $this->createTemporaryFileTree([
            'a.php' => "<?php\nclass LaravelPluginAliasTarget {}\nclass LaravelPluginDeclared {}\n",
        ]);
        Config::setProjectRootDirectory($root);
        $code_base = new CodeBase([], [], [], [], []);
        Analysis::parseFile($code_base, "$root/a.php");
        $context = (new Context())->withFile('config/app.php');
        $target = FullyQualifiedClassName::fromFullyQualifiedString('\LaravelPluginAliasTarget');
        $code_base->addClassAliasFromPlugin($target, FullyQualifiedClassName::fromFullyQualifiedString('\LaravelPluginValidAlias'), $context, 0);
        $code_base->addClassAliasFromPlugin($target, FullyQualifiedClassName::fromFullyQualifiedString('\LaravelPluginDeclared'), $context, 0);
        $code_base->addClassAliasFromPlugin(
            FullyQualifiedClassName::fromFullyQualifiedString('\LaravelPluginRemovedTarget'),
            FullyQualifiedClassName::fromFullyQualifiedString('\LaravelPluginStaleAlias'),
            $context,
            0
        );
        $this->assertTrue($code_base->hasPluginClassAliases());
        $code_base->resolveClassAliases();

        $this->assertTrue($code_base->hasClassWithFQSEN(FullyQualifiedClassName::fromFullyQualifiedString('\LaravelPluginValidAlias')));
        $this->assertFalse($code_base->hasClassWithFQSEN(FullyQualifiedClassName::fromFullyQualifiedString('\LaravelPluginStaleAlias')));
        $declared = $code_base->getClassByFQSENWithoutHydrating(FullyQualifiedClassName::fromFullyQualifiedString('\LaravelPluginDeclared'));
        $this->assertSame('\LaravelPluginDeclared', (string)$declared->getFQSEN());
        $collector = Phan::getIssueCollector();
        $this->assertInstanceOf(BufferingCollector::class, $collector);
        $this->assertSame([], $collector->getCollectedIssues());
    }
}
