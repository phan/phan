<?php

declare(strict_types=1);

namespace LaravelPlugin;

use ast;
use ast\Node;
use Phan\CodeBase;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Library\Paths;
use Phan\Phan;

/**
 * What LaravelPlugin knows about a Laravel project, read statically (see ProjectReader).
 */
final class ProjectFacts
{
    /**
     * @param array<string,string> $aliases the global class aliases of the application: alias => class (fully qualified, without a leading backslash)
     * @param array<string,string> $container_bindings well-known keys of the service container => the class bound to that key
     *        (empty if the application may bind other classes to them)
     * @param array<string,true> $core_container_keys the core keys of the service container (even if their classes are not known),
     *        which are never class names
     * @param ?string $default_guard the name of the default authentication guard, if known
     * @param array<string,?string> $guard_models the name of each authentication guard => the class of its user model, or null if that is not known
     * @param list<string> $notes what was read and what was skipped (printed with PHAN_DEBUG_LARAVEL_PLUGIN=1)
     */
    public function __construct(
        public readonly array $aliases,
        public readonly array $container_bindings,
        public readonly array $core_container_keys,
        public readonly ?string $default_guard,
        public readonly array $guard_models,
        public readonly array $notes
    ) {
    }
}

/**
 * Reads the facts that LaravelPlugin needs from the files of a Laravel project, without running any of them:
 *
 * - the default facade aliases from `Illuminate\Support\Facades\Facade::defaultAliases()` of the installed framework,
 * - `'aliases'` from `config/app.php` (or the framework's base `config/app.php` if the application's has none, as in Laravel 11+),
 * - `extra.laravel.aliases` of the installed packages (`vendor/composer/installed.json`), except for the packages in
 *   `extra.laravel.dont-discover`,
 * - the container keys from `Illuminate\Foundation\Application::registerCoreContainerAliases()`,
 * - the authentication guards and the models of their user providers from `config/auth.php` (merged with the framework's base
 *   `config/auth.php` as Laravel 11+ does).
 *
 * Each file is read at most once. A file that is missing, unparsable or shaped differently gives no facts; this never throws.
 */
final class ProjectReader
{
    public const FACADE_CLASS = 'Illuminate\Support\Facades\Facade';
    public const APPLICATION_CLASS = 'Illuminate\Foundation\Application';
    public const COLLECTION_CLASS = 'Illuminate\Support\Collection';

    /** @var list<string> */
    private array $notes = [];

    /** @var array<string,array<mixed>|UnresolvedValue|null> the evaluated configuration files, by path (see readConfigFile()) */
    private array $config_cache = [];

    /** @var ?string the root directory of the laravel/framework package, if found */
    private ?string $framework_root = null;

    /**
     * @var bool true if the framework's base configuration files (Laravel 11+) are merged into the application's configuration
     * (and used for the files it does not have): bootstrap/app.php does not call dontMergeFrameworkConfiguration(), and the
     * application does not extend the container
     */
    private bool $uses_base_config = false;

    public function __construct(
        private readonly CodeBase $code_base,
        private readonly string $project_root
    ) {
    }

    /**
     * Returns null if the code base does not have the classes of the Laravel framework.
     */
    public function read(): ?ProjectFacts
    {
        $facade_file = $this->getClassFile(self::FACADE_CLASS);
        $application_file = $this->getClassFile(self::APPLICATION_CLASS);
        if ($facade_file === null && $application_file === null) {
            return null;
        }
        $this->framework_root = self::findFrameworkRoot($facade_file, 'Support', 'Facades') ?? self::findFrameworkRoot($application_file, 'Foundation');

        $custom_container_class = $this->findCustomContainerClass();
        if ($custom_container_class !== null) {
            $this->note("the application extends the container ($custom_container_class): not using the framework's container keys or base configuration");
        } else {
            $this->uses_base_config = $this->mergesFrameworkConfiguration();
        }

        $default_aliases = $facade_file !== null ? $this->readDefaultAliases($facade_file) : null;
        $aliases = \array_merge(
            $this->readApplicationAliases($default_aliases),
            $this->readPackageAliases()
        );
        // An application that extends the container may bind other classes to the core keys
        $core_bindings = $application_file !== null ? $this->readContainerBindings($application_file) : [];
        $core_container_keys = \array_fill_keys(\array_keys($core_bindings), true);
        $container_bindings = $custom_container_class === null ? $core_bindings : [];
        [$default_guard, $guard_models] = $this->readAuthGuards();
        return new ProjectFacts($aliases, $container_bindings, $core_container_keys, $default_guard, $guard_models, $this->notes);
    }

    /**
     * Returns the name of a class of the analyzed code (not in a directory excluded from the analysis, such as vendor/)
     * that extends Illuminate\Foundation\Application or Illuminate\Container\Container, or null.
     * Such an application may bind its own classes to the core container keys, and may load its configuration in its own way.
     */
    private function findCustomContainerClass(): ?string
    {
        $container_classes = ['illuminate\\foundation\\application' => true, 'illuminate\\container\\container' => true];
        foreach ($this->code_base->getUserDefinedClassMap() as $class) {
            $current = $class;
            for ($depth = 0; $depth < 20 && $current->hasParentType(); $depth++) {
                $parent_fqsen = $current->getParentClassFQSEN();
                if (isset($container_classes[\strtolower(\ltrim($parent_fqsen->__toString(), '\\'))])) {
                    if (Phan::isExcludedAnalysisFile($class->getFileRef()->getFile())) {
                        break;
                    }
                    return \ltrim($class->getFQSEN()->__toString(), '\\');
                }
                if (!$this->code_base->hasClassWithFQSEN($parent_fqsen)) {
                    break;
                }
                $current = $this->code_base->getClassByFQSENWithoutHydrating($parent_fqsen);
            }
        }
        return null;
    }

    /**
     * Returns true if bootstrap/app.php (which creates the application) does not call dontMergeFrameworkConfiguration():
     * Laravel 11+ (LoadConfiguration) merges the framework's base configuration for any bootstrap unless that is called.
     * A missing or unparsable bootstrap/app.php gives false (the application may load its configuration in its own way).
     */
    private function mergesFrameworkConfiguration(): bool
    {
        $root = StaticEvaluator::parseFile($this->project_root . \DIRECTORY_SEPARATOR . 'bootstrap' . \DIRECTORY_SEPARATOR . 'app.php');
        if ($root === null) {
            $this->note("no bootstrap/app.php that can be parsed: not using the framework's base configuration");
            return false;
        }
        if (StaticEvaluator::containsMethodCall($root, 'dontMergeFrameworkConfiguration')) {
            $this->note("bootstrap/app.php calls dontMergeFrameworkConfiguration(): not using the framework's base configuration");
            return false;
        }
        return true;
    }

    private function note(string $note): void
    {
        $this->notes[] = $note;
    }

    /**
     * @return ?string the absolute path of the file declaring $class_name in the code base
     */
    private function getClassFile(string $class_name): ?string
    {
        try {
            $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($class_name);
            if (!$this->code_base->hasClassWithFQSEN($fqsen)) {
                return null;
            }
            $class = $this->code_base->getClassByFQSENWithoutHydrating($fqsen);
            if ($class->isPHPInternal()) {
                return null;
            }
            return Paths::toAbsolutePath($this->project_root, $class->getFileRef()->getFile());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param ?string $file e.g. `<framework>/src/Illuminate/Support/Facades/Facade.php`
     * @param string ...$subdirectories the directories between `src/Illuminate` and the file
     * @return ?string the root directory of laravel/framework, if $file is in it
     */
    private static function findFrameworkRoot(?string $file, string ...$subdirectories): ?string
    {
        if ($file === null) {
            return null;
        }
        $dir = \dirname($file);
        foreach (\array_reverse($subdirectories) as $subdirectory) {
            if (\basename($dir) !== $subdirectory) {
                return null;
            }
            $dir = \dirname($dir);
        }
        if (\basename($dir) !== 'Illuminate' || \basename(\dirname($dir)) !== 'src') {
            return null;
        }
        return \dirname($dir, 2);
    }

    /**
     * Reads `return new Collection([...])` (or `return collect([...])`, Laravel 10) in `Facade::defaultAliases()`.
     *
     * @return ?array<mixed>
     */
    private function readDefaultAliases(string $facade_file): ?array
    {
        $root = StaticEvaluator::parseFile($facade_file);
        if (!$root) {
            $this->note("could not parse $facade_file");
            return null;
        }
        $method = StaticEvaluator::findMethodStatements($root, self::FACADE_CLASS, 'defaultAliases');
        if (!$method) {
            // Before Laravel 9
            $this->note("no defaultAliases() in $facade_file");
            return null;
        }
        [$evaluator, $stmts] = $method;
        foreach ($stmts->children as $stmt) {
            if (!($stmt instanceof Node) || $stmt->kind !== ast\AST_RETURN) {
                continue;
            }
            $expr = $stmt->children['expr'];
            $array_node = null;
            if ($expr instanceof Node && $expr->kind === ast\AST_NEW) {
                $class = $expr->children['class'];
                if ($class instanceof Node && $class->kind === ast\AST_NAME &&
                    \strcasecmp($evaluator->resolveClassName($class) ?? '', self::COLLECTION_CLASS) === 0) {
                    $array_node = $expr->children['args']->children[0] ?? null;
                }
            } elseif ($expr instanceof Node && $expr->kind === ast\AST_CALL) {
                $name = $expr->children['expr'];
                if ($name instanceof Node && $name->kind === ast\AST_NAME && \strcasecmp(\ltrim((string)$name->children['name'], '\\'), 'collect') === 0) {
                    $array_node = $expr->children['args']->children[0] ?? null;
                }
            }
            if ($array_node instanceof Node && $array_node->kind === ast\AST_ARRAY) {
                $value = $evaluator->evaluate($array_node);
                if (\is_array($value)) {
                    return $value;
                }
            }
            break;
        }
        $this->note("unexpected shape of defaultAliases() in $facade_file");
        return null;
    }

    /**
     * @param ?array<mixed> $default_aliases
     * @return array<string,string>
     */
    private function readApplicationAliases(?array $default_aliases): array
    {
        $app_config = $this->readConfigFile($this->project_root . \DIRECTORY_SEPARATOR . 'config' . \DIRECTORY_SEPARATOR . 'app.php', $default_aliases);
        if ($app_config instanceof UnresolvedValue) {
            // config/app.php exists, but what it returns is not known: whether it keeps, replaces or extends the default aliases
            // is exactly what is not known, so neither its aliases nor the defaults are used.
            $this->note('no aliases from config/app.php or the defaults: what config/app.php returns cannot be read statically');
            return [];
        }
        if ($app_config !== null && \array_key_exists('aliases', $app_config)) {
            $aliases = $app_config['aliases'];
            $source = 'config/app.php';
        } else {
            // Laravel 11+ merges the framework's config/app.php into the application's, and it has
            // 'aliases' => Facade::defaultAliases()->merge([])->toArray()
            $base_config = $this->readBaseConfigFile('app', $default_aliases);
            $aliases = \is_array($base_config) ? ($base_config['aliases'] ?? null) : null;
            $source = 'the base config/app.php of laravel/framework';
            if (!$this->uses_base_config) {
                $source = ($app_config === null ? 'config/app.php (missing)' : "config/app.php (no 'aliases')") .
                    ' or the base configuration (not used for this application)';
            }
        }
        if (!\is_array($aliases)) {
            $this->note("no aliases from $source");
            return [];
        }
        $result = self::filterClassMap($aliases);
        $this->note(\count($result) . " aliases from $source");
        return $result;
    }

    /**
     * @param array<mixed> $map
     * @return array<string,string> the entries with a string key and a non-empty string value
     */
    private static function filterClassMap(array $map): array
    {
        $result = [];
        foreach ($map as $key => $value) {
            if (\is_string($key) && $key !== '' && \is_string($value) && $value !== '') {
                $result[\ltrim($key, '\\')] = \ltrim($value, '\\');
            }
        }
        return $result;
    }

    /**
     * Reads `extra.laravel.aliases` of the installed packages, as Illuminate\Foundation\PackageManifest::build() does.
     *
     * @return array<string,string>
     */
    private function readPackageAliases(): array
    {
        $composer = self::readJson($this->project_root . \DIRECTORY_SEPARATOR . 'composer.json') ?? [];
        $vendor_dir = $composer['config']['vendor-dir'] ?? 'vendor';
        if (!\is_string($vendor_dir) || $vendor_dir === '') {
            $vendor_dir = 'vendor';
        }
        $vendor_path = Paths::toAbsolutePath($this->project_root, $vendor_dir);
        $installed = self::readJson($vendor_path . \DIRECTORY_SEPARATOR . 'composer' . \DIRECTORY_SEPARATOR . 'installed.json');
        if ($installed === null) {
            return [];
        }
        $ignore = $composer['extra']['laravel']['dont-discover'] ?? [];
        if (!\is_array($ignore)) {
            $ignore = [];
        }
        if (\in_array('*', $ignore, true)) {
            $this->note("package discovery is disabled ('dont-discover' => ['*'])");
            return [];
        }
        // (Composer 2 has the list in 'packages', Composer 1 is the list)
        $packages = $installed['packages'] ?? $installed;
        if (!\is_array($packages)) {
            return [];
        }
        $package_aliases = [];
        foreach ($packages as $package) {
            if (!\is_array($package) || !\is_string($package['name'] ?? null)) {
                continue;
            }
            $laravel = $package['extra']['laravel'] ?? null;
            if (!\is_array($laravel)) {
                continue;
            }
            // A package can also ask for other packages not to be discovered
            $package_ignore = $laravel['dont-discover'] ?? [];
            if (\is_array($package_ignore)) {
                $ignore = \array_merge($ignore, $package_ignore);
            }
            $aliases = $laravel['aliases'] ?? null;
            if (\is_array($aliases)) {
                $package_aliases[$package['name']] = self::filterClassMap($aliases);
            }
        }
        $result = [];
        foreach ($package_aliases as $name => $aliases) {
            if (\in_array($name, $ignore, true)) {
                $this->note("skipped the aliases of $name ('dont-discover')");
                continue;
            }
            $result = \array_merge($result, $aliases);
        }
        if ($result) {
            $this->note(\count($result) . ' aliases from installed packages');
        }
        return $result;
    }

    /**
     * Reads the literal array in `Application::registerCoreContainerAliases()`:
     * `foreach (['key' => [Concrete::class, Contract::class, ...], ...] as $key => $aliases)`
     * (or, before Laravel 5.4, `$aliases = [...]; foreach ($aliases as $key => $aliases)`).
     *
     * @return array<string,string> the key => the first class in its list (the concrete class)
     */
    private function readContainerBindings(string $application_file): array
    {
        $root = StaticEvaluator::parseFile($application_file);
        $method = $root ? StaticEvaluator::findMethodStatements($root, self::APPLICATION_CLASS, 'registerCoreContainerAliases') : null;
        if (!$method) {
            $this->note("no registerCoreContainerAliases() in $application_file");
            return [];
        }
        [$evaluator, $stmts] = $method;
        $assignments = [];
        $value = null;
        foreach ($stmts->children as $stmt) {
            if (!($stmt instanceof Node)) {
                continue;
            }
            if ($stmt->kind === ast\AST_ASSIGN) {
                $var_name = $stmt->children['var']->children['name'] ?? null;
                if (\is_string($var_name)) {
                    $assignments[$var_name] = $stmt->children['expr'];
                }
            } elseif ($stmt->kind === ast\AST_FOREACH) {
                $expr = $stmt->children['expr'];
                if ($expr instanceof Node && $expr->kind === ast\AST_VAR && \is_string($expr->children['name'])) {
                    $expr = $assignments[$expr->children['name']] ?? null;
                }
                if ($expr instanceof Node && $expr->kind === ast\AST_ARRAY) {
                    $value = $evaluator->evaluate($expr);
                }
                break;
            }
        }
        if (!\is_array($value)) {
            $this->note("unexpected shape of registerCoreContainerAliases() in $application_file");
            return [];
        }
        $result = [];
        foreach ($value as $key => $classes) {
            if (\is_string($key) && \is_array($classes) && \is_string($classes[0] ?? null) && $classes[0] !== '') {
                $result[$key] = \ltrim($classes[0], '\\');
            }
        }
        $this->note(\count($result) . ' container keys from registerCoreContainerAliases()');
        return $result;
    }

    /**
     * @return array{0:?string,1:array<string,?string>} the default guard, and the user model of each guard
     */
    private function readAuthGuards(): array
    {
        $config = $this->readConfigFile($this->project_root . \DIRECTORY_SEPARATOR . 'config' . \DIRECTORY_SEPARATOR . 'auth.php');
        if ($config instanceof UnresolvedValue) {
            // The file exists, but what it returns is not known: the framework's base configuration would be a guess
            $this->note('no guards: what config/auth.php returns cannot be read statically');
            return [null, []];
        }
        $base = $this->readBaseConfigFile('auth');
        if (!\is_array($base)) {
            $base = null;
        }
        if ($base !== null) {
            // Laravel 11+ (LoadConfiguration::loadConfigurationFile()): array_merge() of the base configuration and the application's,
            // and again for 'guards', 'providers' and 'passwords'.
            if ($config === null) {
                $config = $base;
            } else {
                $merged = \array_merge($base, $config);
                foreach (['guards', 'providers'] as $option) {
                    if (\is_array($base[$option] ?? null) && \is_array($config[$option] ?? null)) {
                        $merged[$option] = \array_merge($base[$option], $config[$option]);
                    }
                }
                $config = $merged;
            }
        }
        if ($config === null) {
            $this->note($this->uses_base_config ? 'no config/auth.php' : 'no config/auth.php, and the base configuration is not used for this application');
            return [null, []];
        }
        $defaults = $config['defaults'] ?? null;
        $default_guard = \is_array($defaults) ? ($defaults['guard'] ?? null) : null;
        if (!\is_string($default_guard)) {
            $default_guard = null;
        }
        $guards = $config['guards'] ?? null;
        $providers = $config['providers'] ?? null;
        $guard_models = [];
        if (\is_array($guards)) {
            foreach ($guards as $name => $guard) {
                if (!\is_string($name)) {
                    continue;
                }
                $provider_name = \is_array($guard) ? ($guard['provider'] ?? null) : null;
                $provider = (\is_string($provider_name) && \is_array($providers)) ? ($providers[$provider_name] ?? null) : null;
                $model = \is_array($provider) ? ($provider['model'] ?? null) : null;
                $guard_models[$name] = \is_string($model) && $model !== '' ? \ltrim($model, '\\') : null;
            }
        }
        $this->note('default guard ' . \var_export($default_guard, true) . ', guard models ' . \json_encode($guard_models));
        return [$default_guard, $guard_models];
    }

    /**
     * Evaluates the array that a configuration file of the framework (`laravel/framework/config/<name>.php`, Laravel 11+) returns.
     *
     * @param ?array<mixed> $default_aliases
     * @return array<mixed>|UnresolvedValue|null see readConfigFile()
     */
    private function readBaseConfigFile(string $name, ?array $default_aliases = null): array|UnresolvedValue|null
    {
        if ($this->framework_root === null || !$this->uses_base_config) {
            return null;
        }
        return $this->readConfigFile($this->framework_root . \DIRECTORY_SEPARATOR . 'config' . \DIRECTORY_SEPARATOR . $name . '.php', $default_aliases);
    }

    /**
     * Evaluates the array that a configuration file returns.
     *
     * @param ?array<mixed> $default_aliases
     * @return array<mixed>|UnresolvedValue|null null if the file does not exist, UnresolvedValue if it exists but does not return
     * an array that can be read statically (an element of the array may still be UnresolvedValue)
     */
    private function readConfigFile(string $path, ?array $default_aliases = null): array|UnresolvedValue|null
    {
        if (\array_key_exists($path, $this->config_cache)) {
            return $this->config_cache[$path];
        }
        $value = StaticEvaluator::evaluateFile($path, $this->project_root, $default_aliases);
        if ($value !== null && !\is_array($value)) {
            $value = UnresolvedValue::instance();
        }
        return $this->config_cache[$path] = $value;
    }

    /**
     * @return ?array<mixed>
     */
    private static function readJson(string $path): ?array
    {
        if (!\is_file($path) || !\is_readable($path)) {
            return null;
        }
        $contents = @\file_get_contents($path);
        if (!\is_string($contents)) {
            return null;
        }
        $data = \json_decode($contents, true);
        return \is_array($data) ? $data : null;
    }
}
