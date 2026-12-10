<?php


declare(strict_types=1);

namespace Phan;

use ast;
use ast\Node;
use CompileError;
use InvalidArgumentException;
use ParseError;
use Phan\Analysis\AttributeAnalyzer;
use Phan\Analysis\CloneReplay;
use Phan\Analysis\ConditionalCallAnalyzer;
use Phan\Analysis\EmitOnlyChecks;
use Phan\Analysis\MethodDeclarationAnalyzer;
use Phan\Analysis\ReferenceCountsAnalyzer;
use Phan\AST\ASTSimplifier;
use Phan\AST\InlineVarComments;
use Phan\AST\Parser;
use Phan\AST\PhanAnnotationAdder;
use Phan\AST\TolerantASTConverter\ParseException;
use Phan\AST\Visitor\Element;
use Phan\Daemon\Request;
use Phan\Exception\FQSENException;
use Phan\Exception\RecursionDepthException;
use Phan\Internal\InternalStubCacheEntry;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\ClassConstant;
use Phan\Language\Element\Comment;
use Phan\Language\Element\Func;
use Phan\Language\Element\Method;
use Phan\Language\Element\Property;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\Scope\GlobalScope;
use Phan\Library\FileCache;
use Phan\Library\Map;
use Phan\Library\PhaseTimer;
use Phan\Library\StringUtil;
use Phan\Parse\ParseVisitor;
use Phan\Plugin\ConfigPluginSet;
use Throwable;

use function count;
use function spl_object_id;
use function strlen;

use const STDERR;

/**
 * This class is the entry point into the static analyzer.
 */
class Analysis
{
    /**
     * @var array<string,InternalStubCacheEntry>
     */
    private static array $internal_stub_cache = [];

    /** @var int number of times the internal stub cache handled a request */
    private static int $internal_stub_cache_hits = 0;
    /** @var int number of times the internal stub cache missed a request */
    private static int $internal_stub_cache_misses = 0;

    private const SIMPLIFY_FULL = '0';
    private const SIMPLIFY_WITHOUT_TRIMMING = '1';
    private const SIMPLIFY_NOTHING = '2';

    /**
     * Maps files to the xxh128 hash of the contents they had in parseFile() followed by what ASTSimplifier did there:
     * SIMPLIFY_NOTHING (returned the same AST), SIMPLIFY_WITHOUT_TRIMMING (trimmed no array) or SIMPLIFY_FULL.
     * @var array<string,string>
     */
    private static $simplify_state_of_file = [];

    /**
     * This first pass parses code and looks for the subset
     * of issues that can be found without having to have
     * an understanding of the entire code base.
     *
     * @param CodeBase $code_base
     * The CodeBase represents state across the entire
     * code base. This is a mutable object which is
     * populated as we parse files
     *
     * @param string $file_path
     * The full path to a file we'd like to parse
     *
     * @param bool $suppress_parse_errors
     *
     * @param ?string $override_contents
     * If this is not null, this function will act as if $file_path's contents
     * were $override_contents
     *
     * @param bool $is_php_internal_stub
     * If this is true, this function will act as though the parsed constants, functions, and classes are actually part of PHP or it's extension's internals.
     * See autoload_internal_extension_signatures.
     * @param ?Request $request probably a \Phan\Daemon\ParseRequest during language server mode.
     * @throws InvalidArgumentException for invalid stub files
     * @throws FQSENException if cached class members cannot be collected
     */
    public static function parseFile(CodeBase $code_base, string $file_path, bool $suppress_parse_errors = false, ?string $override_contents = null, bool $is_php_internal_stub = false, ?Request $request = null): Context
    {
        $original_file_path = $file_path;
        $code_base->setCurrentParsedFile($file_path);

        // Register undo operation for global variables (will be restored when file changes)
        // This is registered during parse phase when undo tracking is enabled
        if (!$is_php_internal_stub) {
            GlobalScope::registerUndoForFile($file_path);
        }
        if ($is_php_internal_stub) {
            /** @see \Phan\Language\FileRef::isPHPInternal() */
            $file_path = 'internal';
        }
        $context = (new Context())->withFile($file_path);

        // Convert the file to an Abstract Syntax Tree
        // before passing it on to the recursive version
        // of this method

        $real_file_path = Config::projectPath($original_file_path);
        if (\is_string($override_contents)) {
            // TODO: Make $override_contents a persistent entry in FileCache, make Request and language server manage this
            $cache_entry = FileCache::addEntry($real_file_path, $override_contents);
        } else {
            $cache_entry = FileCache::getOrReadEntry($real_file_path);
        }
        $file_contents = $cache_entry->getContents();
        if ($file_contents === '') {
            if ($is_php_internal_stub) {
                throw new InvalidArgumentException("Unexpected empty php file for autoload_internal_extension_signatures: path=" . StringUtil::jsonEncode($original_file_path));
            }
            // php-ast would return null for 0 byte files as an implementation detail.
            // Make Phan consistently emit this warning.
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::EmptyFile,
                0,
                $original_file_path
            );

            return $context;
        }
        $should_cache_stub = $is_php_internal_stub && $override_contents === null && !Config::getValue('dump_ast');
        $cache_key = null;
        $cache_hash = null;
        $pre_parse_snapshot = null;
        if ($should_cache_stub) {
            $cache_key = self::computeInternalStubCacheKey($real_file_path);
            $cache_hash = self::hashStubContents($file_contents);
            $cached_context = self::tryApplyInternalStubCache($code_base, $cache_key, $cache_hash);
            if ($cached_context instanceof Context) {
                return $cached_context;
            }
            $pre_parse_snapshot = self::snapshotCodeBaseState($code_base);
        }

        if (!$is_php_internal_stub) {
            // Record statement-level `/** @var T $x */` doc comments for the analysis phase (php-ast doesn't include them in the AST).
            // Function bodies in files that are excluded from analysis are never analyzed.
            // (The cheapest check is first: most files don't contain any `@var`)
            if (InlineVarComments::mayContainVarTags($file_contents) &&
                    Config::getValue('enable_inline_var_comments') &&
                    Config::getValue('read_type_annotations') &&
                    !Phan::isExcludedAnalysisFile($file_path)) {
                InlineVarComments::recordFile($file_path, $file_contents);
            } else {
                InlineVarComments::forgetFile($file_path);
            }
        }

        // TODO: Figure out why Phan doesn't suggest combining these catches except in language server mode
        try {
            $node = Parser::parseCode($code_base, $context, $request, $file_path, $file_contents, $suppress_parse_errors);
        } catch (ParseError | CompileError | ParseException) {
            return $context;
        }

        if (Config::getValue('dump_ast')) {
            // @phan-file-suppress PhanPluginRemoveDebugEcho
            echo $file_path . "\n"
                . \str_repeat("\u{00AF}", strlen($file_path))
                . "\n";
            Debug::printNode($node);
            return $context;
        }

        if (Config::getValue('simplify_ast')) {
            try {
                // Transform the original AST, and if successful, then analyze the new AST instead of the original
                $trim_count = ASTSimplifier::getTrimCount();
                $simplified_node = ASTSimplifier::applyStatic($node);
                if (!$is_php_internal_stub) {
                    // Remember what simplifying did, so that analyzeFile() can skip the work that changes nothing in the same code
                    $state = $simplified_node === $node ? self::SIMPLIFY_NOTHING : (ASTSimplifier::getTrimCount() === $trim_count ? self::SIMPLIFY_WITHOUT_TRIMMING : self::SIMPLIFY_FULL);
                    self::$simplify_state_of_file[$file_path] = \hash('xxh128', $file_contents, true) . $state;
                }
                // Does not keep another reference to the original AST: the arrays that were trimmed can be freed.
                $node = $simplified_node;
                unset($simplified_node);
            } catch (\Exception $e) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::SyntaxError,  // Not the right kind of error. I don't think it would throw, anyway.
                    $e->getLine(),
                    $e->getMessage()
                );
            }
        }

        $context = self::parseNodeInContext(
            $code_base,
            $context,
            $node
        );
        $code_base->addParsedNamespaceMap($context->getFile(), $context->getNamespace(), $context->getNamespaceId(), $context->getNamespaceMap());
        if ($should_cache_stub && $cache_key !== null && $cache_hash !== null && $pre_parse_snapshot !== null) {
            self::storeInternalStubCacheEntry($cache_key, $cache_hash, $code_base, $context, $pre_parse_snapshot);
        }
        return $context;
    }

    /**
     * Clears any cached parse results for internal stubs. Useful for long-running processes and tests.
     */
    public static function clearInternalStubCache(): void
    {
        self::$internal_stub_cache = [];
        self::$internal_stub_cache_hits = 0;
        self::$internal_stub_cache_misses = 0;
    }

    /**
     * @return array{hits:int,misses:int} statistics about cached internal stub parse usage.
     */
    public static function getInternalStubCacheStats(): array
    {
        return [
            'hits' => self::$internal_stub_cache_hits,
            'misses' => self::$internal_stub_cache_misses,
        ];
    }

    private static function tryApplyInternalStubCache(CodeBase $code_base, string $cache_key, string $hash): ?Context
    {
        $entry = self::$internal_stub_cache[$cache_key] ?? null;
        if (!$entry || !$entry->matchesHash($hash)) {
            return null;
        }
        self::$internal_stub_cache_hits++;
        return $entry->applyToCodeBase($code_base);
    }

    /**
     * @param array<string,array<string,int>> $snapshot
     * @throws FQSENException if collecting class members fails
     */
    private static function storeInternalStubCacheEntry(
        string $cache_key,
        string $hash,
        CodeBase $code_base,
        Context $context,
        array $snapshot
    ): void {
        $classes = self::collectChangedElements($code_base->getUserDefinedClassMap(), $snapshot['classes'] ?? []);
        $functions = self::collectChangedElements($code_base->getFunctionMap(), $snapshot['functions'] ?? []);
        $global_constants = self::collectChangedElements($code_base->getGlobalConstantMap(), $snapshot['global_constants'] ?? []);
        if (!$classes && !$functions && !$global_constants) {
            return;
        }
        $class_members = self::collectClassMembers($code_base, $classes);
        $file_level_suppressions = $code_base->getFileLevelSuppressions($context->getFile());
        self::$internal_stub_cache[$cache_key] = new InternalStubCacheEntry(
            $hash,
            clone($context),
            $classes,
            $functions,
            $global_constants,
            $file_level_suppressions,
            $class_members,
            self::stubHasMandatoryPHPDocParam($functions, $class_members)
        );
        self::$internal_stub_cache_misses++;
    }

    /**
     * Does any cached function or method of a stub document a `@phan-mandatory-param`?
     *
     * Replaying a cached stub does not re-parse doc comments, so this is recorded with the
     * cache entry and restored, keeping CodeBase::sawMandatoryParamAnnotation() accurate for
     * every CodeBase that reuses the entry.
     *
     * @param list<Func> $functions
     * @param array<string,array{methods:list<Method>,properties:list<Property>,constants:list<ClassConstant>}> $class_members
     */
    private static function stubHasMandatoryPHPDocParam(array $functions, array $class_members): bool
    {
        foreach ($functions as $function) {
            if (self::commentHasMandatoryPHPDocParam($function->getComment())) {
                return true;
            }
        }
        foreach ($class_members as $members) {
            foreach ($members['methods'] as $method) {
                if (self::commentHasMandatoryPHPDocParam($method->getComment())) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function commentHasMandatoryPHPDocParam(?Comment $comment): bool
    {
        if (!$comment) {
            return false;
        }
        foreach ($comment->getParameterList() as $parameter) {
            if ($parameter->isMandatoryInPHPDoc()) {
                return true;
            }
        }
        foreach ($comment->getParameterMap() as $parameter) {
            if ($parameter->isMandatoryInPHPDoc()) {
                return true;
            }
        }
        return false;
    }

    private static function normalizeInternalStubPath(string $file_path): string
    {
        $real = \realpath($file_path);
        return $real !== false ? $real : $file_path;
    }

    private static function computeInternalStubCacheKey(string $file_path): string
    {
        $normalized_path = self::normalizeInternalStubPath($file_path);
        $target_version = Config::get_closest_target_php_version_id();
        return $normalized_path . '|' . $target_version;
    }

    private static function hashStubContents(string $contents): string
    {
        return \hash('sha256', $contents);
    }

    /**
     * @return array<string,array<string,int>>
     */
    private static function snapshotCodeBaseState(CodeBase $code_base): array
    {
        return [
            'classes' => self::snapshotMapState($code_base->getUserDefinedClassMap()),
            'functions' => self::snapshotMapState($code_base->getFunctionMap()),
            'global_constants' => self::snapshotMapState($code_base->getGlobalConstantMap()),
        ];
    }

    /**
     * @return array<string,int>
     */
    private static function snapshotMapState(Map $map): array
    {
        $result = [];
        foreach ($map as $fqsen => $element) {
            $result[(string)$fqsen] = spl_object_id($element);
        }
        return $result;
    }

    /**
     * @param array<string,int> $previous
     * @return list<object>
     */
    private static function collectChangedElements(Map $map, array $previous): array
    {
        $result = [];
        foreach ($map as $fqsen => $element) {
            $id = spl_object_id($element);
            $key = (string)$fqsen;
            if (($previous[$key] ?? null) !== $id) {
                $result[] = self::cloneElementForCache($element);
            }
        }
        return $result;
    }

    private static function cloneElementForCache(object $element): object
    {
        return clone $element;
    }

    /**
     * @param list<Clazz> $classes
     * @return array<string,array{methods:list<Method>,properties:list<Property>,constants:list<ClassConstant>}>
     * @throws FQSENException if class names cannot be parsed while collecting members
     */
    private static function collectClassMembers(CodeBase $code_base, array $classes): array
    {
        $result = [];
        foreach ($classes as $class) {
            if (!$class instanceof Clazz) {
                continue;
            }
            $fqsen = $class->getFQSEN();
            $result[(string)$fqsen] = [
                'methods' => self::cloneMethodList($code_base->getMethodMapByFullyQualifiedClassName($fqsen)),
                'properties' => self::clonePropertyList($code_base->getPropertyMapByFullyQualifiedClassName($fqsen)),
                'constants' => self::cloneClassConstantList($code_base->getClassConstantMapByFullyQualifiedClassName($fqsen)),
            ];
        }
        return $result;
    }

    /**
     * @param array<string,Method> $methods
     * @return list<Method>
     */
    private static function cloneMethodList(array $methods): array
    {
        return array_map(static fn (Method $method): Method => clone $method, array_values($methods));
    }

    /**
     * @param array<string,Property> $properties
     * @return list<Property>
     */
    private static function clonePropertyList(array $properties): array
    {
        return array_map(static fn (Property $property): Property => clone $property, array_values($properties));
    }

    /**
     * @param array<string,ClassConstant> $constants
     * @return list<ClassConstant>
     */
    private static function cloneClassConstantList(array $constants): array
    {
        return array_map(static fn (ClassConstant $constant): ClassConstant => clone $constant, array_values($constants));
    }

    /**
     * Parse the given node in the given context populating
     * the code base within the context as a side effect. The
     * returned context is the new context from within the
     * given node.
     *
     *
     * @param CodeBase $code_base
     * The global code base in which we store all
     * state
     *
     * @param Context $context
     * The context in which this node exists
     *
     * @param Node $node
     * A node to parse and scan for errors
     *
     * @return Context
     * The context from within the node is returned
     * @suppress PhanPluginCanUseReturnType
     * NOTE: This is called extremely frequently, so the real signature types were omitted for performance.
     */
    public static function parseNodeInContext(CodeBase $code_base, Context $context, Node $node)
    {
        $kind = $node->kind;
        $context->setLineNumberStart($node->lineno);

        if (isset(ParseVisitor::NO_OP_NODE_KINDS[$kind])) {
            // ParseVisitor's handler for this kind (most nodes) returns $context and does nothing else,
            // so skip creating the visitor. This is equivalent to the default case below.
            if (isset(ParseVisitor::NO_OP_NODE_KINDS_TO_RECORD[$kind])) {
                if ($kind === ast\AST_IF && !$context->isInFunctionLikeScope()) {
                    // Find the declarations in `if (!function_exists('f')) { function f() {} }`
                    ParseVisitor::markGuardedDeclarations($context, $node);
                } elseif (($kind === ast\AST_FOR || $kind === ast\AST_FOREACH || $kind === ast\AST_WHILE || $kind === ast\AST_DO_WHILE) && !$context->isInFunctionLikeScope()) {
                    // Several branches of an `if` in a loop can run.
                    ParseVisitor::markIfStatementsInLoop($node);
                }
                // Record writes to static properties (assignments, `foreach`, `unset()`, etc.; other kinds are ignored)
                ParseVisitor::markStaticPropertyWrites($code_base, $context, $node);
            }
            $child_context = $context;
            foreach ($node->children as $child_node) {
                if (\is_object($child_node)) {
                    $child_context = self::parseNodeInContext($code_base, $child_context, $child_node);
                }
            }
            return $context;
        }

        // Visit the given node populating the code base
        // with anything we learn and get a new context
        // indicating the state of the world within the
        // given node.
        // NOTE: This is called extremely frequently
        // (E.g. on a large number of the analyzed project's vendor dependencies,
        // proportionally to the node count in the files), so code style was sacrificed for performance.
        // Equivalent to (new ParseVisitor(...))($node), which uses ParseVisitor->__invoke
        $inner_context = (new ParseVisitor(
            $code_base,
            $context
        ))->{Element::VISIT_LOOKUP_TABLE[$kind] ?? 'handleMissingNodeKind'}($node);

        // ast\AST_GROUP_USE has ast\AST_USE as a child.
        // We don't want to use block twice in the parse phase.
        // (E.g. `use MyNS\{const A, const B}` would lack the MyNs part if this were to recurse.
        // And ast\AST_DECLARE has AST_CONST_DECL as a child, so don't parse a constant declaration either.
        if ($kind === ast\AST_GROUP_USE) {
            return $inner_context;
        }
        if ($kind === ast\AST_DECLARE) {
            // Check for class declarations, etc. within the statements of a declare directive.
            $child_node = $node->children['stmts'];
            if (\is_object($child_node)) {
                // Step into each child node and get an
                // updated context for the node
                return self::parseNodeInContext($code_base, $inner_context, $child_node);
            }
            return $inner_context;
        }

        // Recurse into each child node
        $child_context = $inner_context;
        foreach ($node->children as $child_node) {
            // Skip any non Node children.
            if (\is_object($child_node)) {
                // Step into each child node and get an
                // updated context for the node
                $child_context = self::parseNodeInContext($code_base, $child_context, $child_node);
            }
        }

        switch ($kind) {
            case ast\AST_CLASS:
            case ast\AST_METHOD:
            case ast\AST_FUNC_DECL:
            case ast\AST_ARROW_FUNC:
            case ast\AST_CLOSURE:
            case ast\AST_PROPERTY_HOOK:
                // For closed context elements (that have an inner scope)
                // return the outer context instead of their inner context
                // after we finish parsing their children.
                return $context;
            case ast\AST_STMT_LIST:
                // Workaround that ensures that the context from namespace blocks gets passed to the caller.
                return $child_context;
            default:
                // Pass the context back up to our parent
                return $inner_context;
        }
    }

    /**
     * Take a pass over all functions verifying various states.
     *
     * @param ?array<string,mixed> $file_filter if non-null, limit analysis to functions and methods declared in this array
     */
    public static function analyzeFunctions(CodeBase $code_base, ?array $file_filter = null): void
    {
        $plugin_set = ConfigPluginSet::instance();
        $has_function_or_method_plugins = $plugin_set->hasAnalyzeFunctionPlugins() || $plugin_set->hasAnalyzeMethodPlugins();
        $show_progress = CLI::shouldShowProgress();
        // Issues in files excluded from analysis are discarded, so by default,
        // the checks that only emit issues about a function or method declared in such a file are skipped.
        // (PHAN_ANALYZE_EXCLUDED_METHODS=1 runs them, PHAN_VERIFY_SKIPPED_CHECKS=1 verifies that skipping them changes nothing)
        $excluded_file_checks = EmitOnlyChecks::modeForExcludedFiles();
        // The cache of Phan::isExcludedAnalysisFile() and the number of user-defined functions and methods
        // for which the emit-only checks were run/skipped or verified are kept in the analyzer.
        EmitOnlyChecks::resetLookedUpTypes();
        $analyzer = new MethodDeclarationAnalyzer(
            $code_base,
            $plugin_set,
            $has_function_or_method_plugins,
            $file_filter,
            $excluded_file_checks
        );

        // Analyze user-defined method declarations.
        // Plugins may also analyze user-defined methods here.
        $i = 0;
        CLI::progress('function', 0.0, null);
        $function_map = $code_base->getFunctionMap();
        foreach ($function_map as $function) {  // iterate, ignoring $fqsen
            if ($show_progress) {
                CLI::progress('function', (++$i) / (count($function_map)), $function);
            }
            if ($function instanceof Func && !$function->isPHPInternal()) {
                // The variance of the templates of a function is checked after all classes were parsed:
                // the variance of the templates of other classes is needed (`Consumer<T>`).
                $function->enforceTemplateVarianceForSignature($code_base, null);
            }
            $analyzer->analyze($function);
        }

        // Analyze user-defined method declarations.
        // Plugins may also analyze user-defined methods here.
        PhaseTimer::begin('analyze_methods');
        $i = 0;
        $method_set = $code_base->getMethodSetWithoutLazyEntries();
        CLI::progress('method', 0.0, null);
        $collect_timings = PhaseTimer::$enabled;
        // Nanoseconds spent on methods, split by declared vs. inherited and by excluded vs. analyzed file (--dump-phase-timings)
        $method_ns = ['declared' => 0, 'inherited' => 0, 'excluded' => 0, 'analyzed' => 0];
        // PHAN_VERIFY_SKIPPED_CHECKS=1 also runs and verifies the walks over overridden methods that can be skipped
        EmitOnlyChecks::beginAnalyzingMethods($excluded_file_checks === EmitOnlyChecks::VERIFY);
        // Replay the declaration analysis of inherited methods that would compute the same as that of their source
        // (PHAN_DISABLE_CLONE_REPLAY=1 disables this, PHAN_VERIFY_SKIPPED_CHECKS=1 verifies it instead).
        // This is disabled when only some files are analyzed (daemon mode), where the source may not be processed.
        $clone_replay = CloneReplay::beginAnalyzingMethods(
            $code_base,
            $file_filter === null && !\getenv('PHAN_DISABLE_CLONE_REPLAY'),
            $excluded_file_checks === EmitOnlyChecks::VERIFY,
            $collect_timings
        );
        // With lazy_inherited_methods, copies of inherited methods created in the class phase or in this loop
        // are processed in the order in which they would have been added (see LazyInheritedMethods).
        $lazy = $code_base->getLazyInherited();
        if ($lazy !== null) {
            $lazy->beginMethodLoop($analyzer, $clone_replay);
        }
        foreach ($method_set as $method) {
            if ($show_progress) {
                // Method analysis can trigger class hydration which adds
                // inherited methods to the end of the set. This recalculation
                // is needed so that the progress bar is accurate.
                CLI::progress('method', (++$i) / (count($method_set)), $method);
            }
            if ($lazy !== null && $lazy->beginLoopMethod($method)) {
                // Already processed (a lazily created copy that comes before a method processed earlier)
                continue;
            }
            if ($method->isPHPInternal()) {
                continue;
            }
            // For an inherited method, this records whether the walks over the methods it overrides
            // that cannot find anything can be skipped while it is processed.
            EmitOnlyChecks::beginAnalyzingMethod($code_base, $method);
            try {
                if ($collect_timings) {
                    $start_ns = \hrtime(true);
                    $analyzer->analyze($method, $clone_replay ? CloneReplay::beginAnalyzingMethod($code_base, $method) : null);
                    $elapsed_ns = \hrtime(true) - $start_ns;
                    $file = $method->getContext()->getFile();
                    $method_ns[$method->getDefiningFQSEN() !== $method->getFQSEN() ? 'inherited' : 'declared'] += $elapsed_ns;
                    $method_ns[($analyzer->is_excluded_file[$file] ??= Phan::isExcludedAnalysisFile($file)) ? 'excluded' : 'analyzed'] += $elapsed_ns;
                } else {
                    $analyzer->analyze($method, $clone_replay ? CloneReplay::beginAnalyzingMethod($code_base, $method) : null);
                }
            } finally {
                EmitOnlyChecks::endAnalyzingMethod();
                if (CloneReplay::$has_pending_method) {
                    CloneReplay::endAnalyzingMethod();
                }
            }
        }
        if ($lazy !== null) {
            $lazy->endMethodLoop();
        }
        if ($collect_timings) {
            self::recordMethodSetStats($code_base, $method_ns, $analyzer->is_excluded_file);
            PhaseTimer::note('functionlikes_checks_run', $analyzer->checks_count[EmitOnlyChecks::RUN]);
            PhaseTimer::note('functionlikes_checks_skipped', $analyzer->checks_count[EmitOnlyChecks::SKIP]);
            PhaseTimer::note('functionlikes_checks_verified', $analyzer->checks_count[EmitOnlyChecks::VERIFY]);
            EmitOnlyChecks::recordAncestorWalkStats();
        }
        CloneReplay::endAnalyzingMethods($code_base);
        EmitOnlyChecks::resetLookedUpTypes();
        EmitOnlyChecks::reportVerificationResults($code_base, $analyzer->checks_count[EmitOnlyChecks::VERIFY]);
    }

    /**
     * Record the number of user-defined classes and methods (for --dump-phase-timings).
     * Inherited methods are clones of the method declared in the ancestor class or trait.
     *
     * @param array<string,int> $method_ns nanoseconds spent analyzing methods, by category
     * @param array<string,bool> &$is_excluded_file cache of Phan::isExcludedAnalysisFile()
     */
    private static function recordMethodSetStats(CodeBase $code_base, array $method_ns, array &$is_excluded_file): void
    {
        $counts = ['declared' => 0, 'inherited_clones' => 0, 'excluded' => 0, 'analyzed' => 0, 'internal' => 0];
        foreach ($code_base->getMethodSetWithoutLazyEntries() as $method) {
            if ($method->isPHPInternal()) {
                $counts['internal']++;
                continue;
            }
            $counts[$method->getDefiningFQSEN() !== $method->getFQSEN() ? 'inherited_clones' : 'declared']++;
            $file = $method->getContext()->getFile();
            $counts[($is_excluded_file[$file] ??= Phan::isExcludedAnalysisFile($file)) ? 'excluded' : 'analyzed']++;
        }
        $user_function_count = 0;
        foreach ($code_base->getFunctionMap() as $function) {
            if (!$function->isPHPInternal()) {
                $user_function_count++;
            }
        }
        PhaseTimer::note('user_classes', count($code_base->getUserDefinedClassMap()));
        PhaseTimer::note('user_functions', $user_function_count);
        foreach ($counts as $key => $count) {
            PhaseTimer::note("methods_$key", $count);
        }
        foreach ($method_ns as $key => $ns) {
            PhaseTimer::note("methods_{$key}_s", \round($ns / 1e9, 6));
        }
    }

    /**
     * Loads extra logic for analyzing function and method calls.
     * @suppress PhanPluginUnknownObjectMethodCall TODO: Fix for ArrayObject<FullyQualifiedMethodName>
     */
    public static function loadMethodPlugins(CodeBase $code_base): void
    {
        $plugin_set = ConfigPluginSet::instance();
        $return_type_overrides = $plugin_set->getReturnTypeOverrides($code_base);
        $return_type_override_fqsen_strings = [];
        foreach ($return_type_overrides as $fqsen_string => $unused_closure) {
            if (str_contains($fqsen_string, '::')) {
                try {
                    $fqsen = FullyQualifiedMethodName::fromFullyQualifiedString($fqsen_string);
                } catch (FQSENException | InvalidArgumentException $e) {
                    // @phan-suppress-next-line PhanPluginRemoveDebugCall
                    \fprintf(STDERR, "getReturnTypeOverrides returned an invalid FQSEN %s: %s\n", $fqsen_string, $e->getMessage());
                    continue;
                }

                // The FQSEN that's actually in the code base is allowed to differ from what the plugin used as an array key.
                // Thus, we use $fqsen->__toString() rather than $fqsen_string.
                $return_type_override_fqsen_strings[$fqsen->__toString()] = true;
            }
        }
        // With lazy_inherited_methods, the closures attached to methods whose copies are still lazy are recorded,
        // and those copies get them when they are created (see LazyInheritedMethods::replayOps()).
        $lazy = $code_base->getLazyInherited();
        $lazy?->beginLoadMethodPlugins($return_type_override_fqsen_strings);
        $passed_lazy_entry = false;

        // A plugin closure for a method also applies to the copies of that method inherited by the descendants of its class.
        // Those are found by walking the descendants (CodeBase::getMethodsInheritedFrom()) rather than by grouping the whole
        // method set by defining FQSEN, which large projects dominate with inherited copies.
        $child_class_index = null;
        foreach ($return_type_overrides as $fqsen_string => $closure) {
            try {
                if (str_contains($fqsen_string, '::')) {
                    $fqsen = FullyQualifiedMethodName::fromFullyQualifiedString($fqsen_string);
                    $class_fqsen = $fqsen->getFullyQualifiedClassName();
                    if (!$code_base->hasLoadedClassWithFQSEN($class_fqsen)) {
                        // An internal class that nothing has loaded yet is configured if and when it gets loaded, instead of
                        // being loaded here. No class has inherited its methods at that point, and the copies made later
                        // (clones, or templates captured by LazyInheritedMethods) have the closure.
                        $code_base->whenInternalClassIsLoaded($class_fqsen, static function (Clazz $unused_class) use ($code_base, $fqsen, $closure): void {
                            if ($code_base->hasMethodWithFQSEN($fqsen)) {
                                $code_base->getMethodByFQSEN($fqsen)->setDependentReturnTypeClosure($closure);
                            }
                        });
                    } else {
                        // This is an override of a method.
                        if ($code_base->hasMethodWithFQSEN($fqsen)) {
                            // The $fqsen_string from a plugin can refer to a method
                            // that is not the original definition.
                            $method = $code_base->getMethodByFQSEN($fqsen);
                            $method->setDependentReturnTypeClosure($closure);

                            $child_class_index ??= $code_base->getDirectChildClassIndex();

                            // 1) The FQSEN that's actually in the code base is allowed to differ from what the plugin used as an array key.
                            //      Thus, we use $fqsen->__toString() rather than $fqsen_string.
                            // 2) The parent method is included in this list, i.e. the parent method is its own defining method.
                            foreach ($code_base->getMethodsInheritedFrom($fqsen, $child_class_index, $passed_lazy_entry) as $child_method) {
                                if ($child_method->getFQSEN() !== $fqsen &&
                                    isset($return_type_override_fqsen_strings[$child_method->getFQSEN()->__toString()])
                                ) {
                                    // An override closure targeting SubClass::foo should take precedence over BaseClass::foo
                                    // even if the definition was BaseClass::foo
                                    continue;
                                }
                                $child_method->setDependentReturnTypeClosure($closure);
                            }
                            if ($passed_lazy_entry && $lazy !== null) {
                                $lazy->recordOp($fqsen, 'return_type', $closure, null);
                            }
                        }
                    }
                } else {
                    // This is an override of a function. An internal function that nothing has loaded yet is configured
                    // if and when it gets loaded, instead of being loaded here: most are never called by the analyzed code.
                    $fqsen = FullyQualifiedFunctionName::fromFullyQualifiedString($fqsen_string);
                    $code_base->whenFunctionIsLoaded($fqsen, static function (Func $function) use ($closure): void {
                        $function->setDependentReturnTypeClosure($closure);
                    });
                }
            } catch (FQSENException | InvalidArgumentException $e) {
                // @phan-suppress-next-line PhanPluginRemoveDebugCall
                \fprintf(STDERR, "getReturnTypeOverrides returned an invalid FQSEN %s: %s\n", $fqsen_string, $e->getMessage());
            }
        }

        // To fix issues such as https://github.com/phan/phan/issues/4090, this (1) always calls addFunctionCallAnalyzer,
        // and (2) automatically loads definitions for methods by calling hasClassWithFQSEN (etc.), so that internal method definitions used by previous plugins can be iterated over by the next plugin being called (e.g. if getMethodSet is called).
        // Internal functions are not loaded here: a plugin that iterates over the loaded functions (e.g. CallableParamPlugin)
        // gets the functions loaded later through handleLazyLoadInternalFunction().
        foreach ($plugin_set->getAnalyzeFunctionCallPluginSet() as $plugin) {
            foreach ($plugin->getAnalyzeFunctionCallClosures($code_base) as $fqsen_string => $closure) {
                try {
                    if (str_contains($fqsen_string, '::')) {
                        // This is an override of a method.
                        [$class, $method_name] = \explode('::', $fqsen_string, 2);
                        $class_fqsen = FullyQualifiedClassName::fromFullyQualifiedString($class);
                        if (!$code_base->hasLoadedClassWithFQSEN($class_fqsen)) {
                            // Configured when loaded, like the return type overrides above.
                            $code_base->whenInternalClassIsLoaded($class_fqsen, static function (Clazz $class) use ($code_base, $method_name, $closure, $plugin): void {
                                if ($class->hasMethodWithName($code_base, $method_name, false)) {
                                    $class->getMethodByName($code_base, $method_name)->addFunctionCallAnalyzer($closure, $plugin);
                                }
                            });
                            continue;
                        }
                        $class = $code_base->getClassByFQSEN($class_fqsen);
                        // Note: This is used because it will create methods such as __construct if they do not exist.
                        if ($class->hasMethodWithName($code_base, $method_name, false)) {
                            $method = $class->getMethodByName($code_base, $method_name);
                            $method->addFunctionCallAnalyzer($closure, $plugin);

                            $child_class_index ??= $code_base->getDirectChildClassIndex();
                            $fqsen = FullyQualifiedMethodName::fromFullyQualifiedString($fqsen_string);

                            foreach ($code_base->getMethodsInheritedFrom($fqsen, $child_class_index, $passed_lazy_entry) as $child_method) {
                                $child_method->addFunctionCallAnalyzer($closure, $plugin);
                            }
                            if ($passed_lazy_entry && $lazy !== null) {
                                $lazy->recordOp($fqsen, 'call', $closure, $plugin);
                            }
                        }
                    } else {
                        // This is a function (configured when loaded, like the return type overrides above).
                        $fqsen = FullyQualifiedFunctionName::fromFullyQualifiedString($fqsen_string);
                        $code_base->whenFunctionIsLoaded($fqsen, static function (Func $function) use ($closure, $plugin): void {
                            $function->addFunctionCallAnalyzer($closure, $plugin);
                        });
                    }
                } catch (FQSENException | InvalidArgumentException $e) {
                    // @phan-suppress-next-line PhanPluginRemoveDebugCall
                    \fprintf(STDERR, "getAnalyzeFunctionCallClosures returned an invalid FQSEN %s: %s\n", $fqsen_string, $e->getMessage());
                }
            }
        }

        // The closures of ConditionalCallCapability plugins are attached like the function call analyzers above.
        // The names they are registered for are recorded here (and not when a closure is attached, since a closure for an
        // internal function is only attached when the function is loaded): conditions only resolve the calls of those names.
        ConditionalCallAnalyzer::reset();
        foreach ($plugin_set->getConditionalCallPluginSet() as $plugin) {
            foreach ($plugin->getConditionalCallClosures($code_base) as $fqsen_string => $closure) {
                try {
                    if (str_contains($fqsen_string, '::')) {
                        // This is a closure for a method.
                        [$class, $method_name] = \explode('::', $fqsen_string, 2);
                        $class_fqsen = FullyQualifiedClassName::fromFullyQualifiedString($class);
                        ConditionalCallAnalyzer::registerMethodName($method_name);
                        if (!$code_base->hasLoadedClassWithFQSEN($class_fqsen)) {
                            // Configured when loaded, like the return type overrides above.
                            $code_base->whenInternalClassIsLoaded($class_fqsen, static function (Clazz $class) use ($code_base, $method_name, $closure, $plugin): void {
                                if ($class->hasMethodWithName($code_base, $method_name, false)) {
                                    $class->getMethodByName($code_base, $method_name)->addConditionalCallClosure($closure, $plugin);
                                }
                            });
                            continue;
                        }
                        $class = $code_base->getClassByFQSEN($class_fqsen);
                        if ($class->hasMethodWithName($code_base, $method_name, false)) {
                            $method = $class->getMethodByName($code_base, $method_name);
                            $method->addConditionalCallClosure($closure, $plugin);

                            $child_class_index ??= $code_base->getDirectChildClassIndex();
                            $fqsen = FullyQualifiedMethodName::fromFullyQualifiedString($fqsen_string);

                            foreach ($code_base->getMethodsInheritedFrom($fqsen, $child_class_index, $passed_lazy_entry) as $child_method) {
                                $child_method->addConditionalCallClosure($closure, $plugin);
                                // A class using a trait can give the copy of a method another name (`use T { isSafe as ok; }`).
                                ConditionalCallAnalyzer::registerMethodName($child_method->getName());
                            }
                            if ($passed_lazy_entry && $lazy !== null) {
                                $lazy->recordOp($fqsen, 'conditional_call', $closure, $plugin);
                            }
                        }
                    } else {
                        // This is a closure for a function (configured when loaded, like the return type overrides above).
                        $fqsen = FullyQualifiedFunctionName::fromFullyQualifiedString($fqsen_string);
                        ConditionalCallAnalyzer::registerFunctionName($fqsen->getName());
                        $code_base->whenFunctionIsLoaded($fqsen, static function (Func $function) use ($closure, $plugin): void {
                            $function->addConditionalCallClosure($closure, $plugin);
                        });
                    }
                } catch (FQSENException | InvalidArgumentException $e) {
                    // @phan-suppress-next-line PhanPluginRemoveDebugCall
                    \fprintf(STDERR, "getConditionalCallClosures returned an invalid FQSEN %s: %s\n", $fqsen_string, $e->getMessage());
                }
            }
        }

        // Register AnalyzeCallableArgumentCapability plugins on all functions/methods with callable params.
        // Unlike AnalyzeFunctionCallCapability, these plugins don't need to enumerate targets — the framework
        // scans all functions/methods for callable-typed parameters automatically.
        $plugin_closures = $plugin_set->getOrCreateCallableArgumentClosures($code_base);
        if ($plugin_closures) {
            foreach ($code_base->getFunctionMap() as $function) {
                $closure = ConfigPluginSet::buildCallableArgumentAnalyzer($function, $plugin_closures);
                if ($closure) {
                    $function->addFunctionCallAnalyzer($closure, $plugin_set);
                }
            }
            // The analyzer only depends on which parameters are callable and on $plugin_closures, so an inherited copy of a
            // method that still has its parameter list (~90 % of the methods of a large project with deep hierarchies) can share
            // the analyzer built for the method it was inherited from; one whose parameter types were specialized by template
            // substitution gets its own. FQSEN objects are memoized for the lifetime of the process, so their ids are stable keys.
            /** @var array<int,?\Closure> $closures_by_defining_fqsen */
            $closures_by_defining_fqsen = [];
            foreach ($code_base->getMethodSetWithoutLazyEntries() as $method) {
                self::attachCallableArgumentAnalyzer($code_base, $method, $plugin_closures, $closures_by_defining_fqsen, $plugin_set);
            }
            $lazy?->setCallableArgumentState($plugin_closures, $closures_by_defining_fqsen, $plugin_set);
        }
        $lazy?->endLoadMethodPlugins();
    }

    /**
     * Add the analyzer of the AnalyzeCallableArgumentCapability plugins to $method, if it has callable parameters
     * (part of loadMethodPlugins()).
     *
     * @param list<\Closure> $plugin_closures the closures of the AnalyzeCallableArgumentCapability plugins
     * @param array<int,?\Closure> &$closures_by_defining_fqsen the analyzers shared by the unspecialized copies
     * of a method, by spl_object_id() of their defining FQSEN
     * @internal (also used for the copies of inherited methods that Analysis\LazyInheritedMethods creates later)
     */
    public static function attachCallableArgumentAnalyzer(
        CodeBase $code_base,
        Method $method,
        array $plugin_closures,
        array &$closures_by_defining_fqsen,
        ConfigPluginSet $plugin_set
    ): void {
        $key = \spl_object_id($method->getDefiningFQSEN());
        if ($code_base->isInheritedCopyWithSameSignature($method)) {
            if (!\array_key_exists($key, $closures_by_defining_fqsen)) {
                $closures_by_defining_fqsen[$key] = ConfigPluginSet::buildCallableArgumentAnalyzer($method, $plugin_closures);
            }
            $closure = $closures_by_defining_fqsen[$key];
        } else {
            $closure = ConfigPluginSet::buildCallableArgumentAnalyzer($method, $plugin_closures);
            if ($method->getDefiningFQSEN() === $method->getFQSEN()) {
                // The analyzer of the defining method is the one its unspecialized copies share.
                // (A specialized copy has the same defining FQSEN but different parameters: it must not be stored there.)
                $closures_by_defining_fqsen[$key] = $closure;
            }
        }
        if ($closure !== null) {
            $method->addFunctionCallAnalyzer($closure, $plugin_set);
        }
    }

    /**
     * Take a pass over all classes/traits/interfaces
     * verifying various states.
     *
     * @param ?array<string,mixed> $path_filter if non-null, limit analysis to classes in this array
     */
    public static function analyzeClasses(CodeBase $code_base, ?array $path_filter = null): void
    {
        CLI::progress('classes', 0.0, null);
        $classes = $code_base->getUserDefinedClassMap();
        if (\is_array($path_filter)) {
            // If a list of files is provided, then limit analysis to classes defined in those files.
            $old_classes = $classes;
            $classes = [];
            foreach ($old_classes as $class) {
                if (isset($path_filter[$class->getContext()->getFile()])) {
                    $classes[] = $class;
                }
            }
        }
        $i = 0;
        foreach ($classes as $class) {
            CLI::progress('classes', $i++ / count($classes), null);
            try {
                $class->analyze($code_base);
            } catch (RecursionDepthException) {
                continue;
            }
            AttributeAnalyzer::analyzeAttributesOfClass(
                $code_base,
                $class
            );
        }
        CLI::progress('classes', 1.0, null);
    }

    /**
     * Take a look at all globally accessible elements and see if
     * we can find any dead code that is never referenced
     */
    public static function analyzeDeadCode(CodeBase $code_base): void
    {
        // Check to see if dead code detection is enabled. Keep
        // in mind that the results here are just a guess and
        // we can't tell with certainty that anything is
        // definitely unreferenced.
        if (!Config::getValue('dead_code_detection')) {
            return;
        }

        ReferenceCountsAnalyzer::analyzeReferenceCounts($code_base);
    }

    /**
     * Once we know what the universe looks like we
     * can scan for more complicated issues.
     *
     * @param CodeBase $code_base
     * The global code base holding all state
     *
     * @param ?Request $request
     * A daemon mode request if in daemon mode. May affect the parser used for $file_path
     *
     * @param ?string $override_contents
     * If this is not null, this function will act as if $file_path's contents
     * were $override_contents
     */
    public static function analyzeFile(
        CodeBase $code_base,
        string $file_path,
        ?Request $request,
        ?string $override_contents = null
    ): Context {
        // Track which file is being analyzed for global variable contribution tracking
        GlobalScope::startAnalyzingFile($file_path);
        BlockAnalysisVisitor::forgetFileLocalGlobalVariables($file_path);

        // Set the file on the context
        $context = (new Context())->withFile($file_path);
        $context->importNamespaceMapFromParsePhase($code_base);

        $code_base->setCurrentAnalyzedFile($file_path);

        // Convert the file to an Abstract Syntax Tree
        // before passing it on to the recursive version
        // of this method
        try {
            $real_file_path = Config::projectPath($file_path);
            if (\is_string($override_contents)) {
                $cache_entry = FileCache::addEntry($real_file_path, $override_contents);
            } else {
                $cache_entry = FileCache::getOrReadEntry($real_file_path);
            }
            $file_contents = $cache_entry->getContents();
            if ($file_contents === '') {
                // php-ast would return null for 0 byte files as an implementation detail.
                // Make Phan consistently emit this warning.
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::EmptyFile,
                    0,
                    $file_path
                );

                GlobalScope::finishAnalyzingFile();
                return $context;
            }
            $node = Parser::parseCode($code_base, $context, $request, $file_path, $file_contents, false);
        } catch (ParseException | ParseError | CompileError) {
            // Issue::SyntaxError was already emitted.
            GlobalScope::finishAnalyzingFile();
            return $context;
        }

        if (Config::getValue('simplify_ast')) {
            try {
                // Transform the original AST, and if successful, then analyze the new AST instead of the original
                // A request of the language server or daemon may parse this file with another parser (e.g. with placeholders for completion),
                // so what the parse phase recorded is only used without one.
                $state = $request === null ? (self::$simplify_state_of_file[$file_path] ?? null) : null;
                $state = $state !== null && \substr($state, 0, 16) === \hash('xxh128', $file_contents, true) ? $state[16] : self::SIMPLIFY_FULL;
                if ($state !== self::SIMPLIFY_NOTHING) {
                    $node = ASTSimplifier::applyStatic($node, $state === self::SIMPLIFY_WITHOUT_TRIMMING);
                }
            } catch (\Exception $e) {
                // Not the right kind of Issue to show to the user. I don't think it would throw, anyway.
                self::emitSyntaxError($code_base, $context, $e);
            }
        }
        PhanAnnotationAdder::applyFull($node);

        ConfigPluginSet::instance()->beforeAnalyzeFile($code_base, $context, $file_contents, $node);

        $context = (new BlockAnalysisVisitor($code_base, $context))($node);
        $context->warnAboutUnusedUseElements($code_base);

        ConfigPluginSet::instance()->afterAnalyzeFile($code_base, $context, $file_contents, $node);

        // Mark the end of this file's analysis for global variable tracking
        GlobalScope::finishAnalyzingFile();

        return $context;
    }

    private static function emitSyntaxError(
        CodeBase $code_base,
        Context $context,
        Throwable $e
    ): void {
        Issue::maybeEmit(
            $code_base,
            $context,
            Issue::SyntaxError,
            $e->getLine(),
            $e->getMessage()
        );
    }
}
