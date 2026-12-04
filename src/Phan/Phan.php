<?php

declare(strict_types=1);

namespace Phan;

use AssertionError;
use Closure;
use Exception;
use InvalidArgumentException;
use Phan\Analysis\ConvergenceWorklist;
use Phan\Analysis\CorrelatedDefinedness;
use Phan\Analysis\EmitOnlyChecks;
use Phan\Analysis\LazyInheritedMethods;
use Phan\Analysis\LazyInheritedMethodsEligibility;
use Phan\AST\TolerantASTConverter\Shim;
use Phan\Daemon\Request;
use Phan\ForkPool\Writer;
use Phan\Language\Element\Comment\TypeAliasImporter;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Type;
use Phan\LanguageServer\LanguageServer;
use Phan\LanguageServer\Logger as LanguageServerLogger;
use Phan\Library\FileCache;
use Phan\Library\PhaseTimer;
use Phan\Library\StringUtil;
use Phan\Output\BufferedPrinterInterface;
use Phan\Output\Collector\NullCollector;
use Phan\Output\Collector\BufferingCollector;
use Phan\Output\IgnoredFilesFilterInterface;
use Phan\Output\IssueCollectorInterface;
use Phan\Output\IssuePrinterInterface;
use Phan\Plugin\ConfigPluginSet;

use function array_combine;
use function array_filter;
use function array_flip;
use function array_merge;
use function array_values;
use function count;
use function file_put_contents;
use function fprintf;
use function fwrite;
use function getmypid;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function json_encode;
use function memory_get_peak_usage;
use function memory_get_usage;
use function preg_match;
use function realpath;
use function sort;
use function sprintf;
use function str_replace;
use function var_representation;

use const EXIT_FAILURE;
use const EXIT_SUCCESS;
use const JSON_PRETTY_PRINT;
use const PHP_DEBUG;
use const SORT_STRING;
use const STDERR;

/**
 * This executes the parse, method/function, then the analysis phases.
 *
 * This is the entry point of Phan's implementation.
 * Implementations such as `./phan` or the code climate integration call into this.
 *
 * @see self::analyzeFileList()
 */
class Phan implements IgnoredFilesFilterInterface
{
    /** @var IssuePrinterInterface[] used to print formatted issues. */
    public static $printers = [];

    /** @var IssueCollectorInterface used to gather issues to be printed (or used) once analysis is finished */
    private static $issue_collector;

    /**
     * @return IssueCollectorInterface used to gather issues to be printed (or used) once analysis is finished
     */
    public static function getIssueCollector(): IssueCollectorInterface
    {
        return self::$issue_collector;
    }

    /**
     * Set the IssueCollectorInterface used to gather issues to be printed (or used) once analysis is finished
     */
    public static function setIssueCollector(
        IssueCollectorInterface $issue_collector
    ): void {
        self::$issue_collector = $issue_collector;
    }

    /**
     * Take an array of serialized issues, unserialize them and then add
     * them to the issue collector.
     *
     * @param list<IssueInstance> $issues
     */
    private static function collectSerializedResults(array $issues): void
    {
        $collector = self::getIssueCollector();
        foreach ($issues as $issue) {
            $collector->collectIssue($issue);
        }
    }

    /**
     * Run analyze-twice with dependency-ordered pass 2 and optional convergence loop.
     *
     * @param list<string> $file_list
     * @param Closure(int, string, int): void $analysis_worker
     */
    private static function analyzeMultiplePasses(
        CodeBase $code_base,
        array $file_list,
        int $file_count,
        Closure $analysis_worker
    ): void {
        $analyze_until_convergence = Config::getValue('__analyze_until_convergence');

        // Enable reference tracking for dependency graph reordering.
        // Done here (not in CLI) so it's only active in single-process mode.
        Config::setValue('force_tracking_references', true);

        // Pass 1 is a type-gathering pass: suppress issue collection.
        $real_collector = self::getIssueCollector();
        self::setIssueCollector(new NullCollector());

        // Build the element index before pass 1.
        // Reference lists are populated during analysis and used
        // by reorderForPass2() to build the dependency graph.
        $convergence_worklist = new ConvergenceWorklist(
            $code_base,
            $analyze_until_convergence ? Config::getValue('convergence_max_iterations') : 0
        );
        $convergence_worklist->buildIndex();

        // Pass 1: type gathering
        try {
            foreach ($file_list as $i => $file_path) {
                $analysis_worker($i, $file_path, $file_count);
            }
        } finally {
            // Restore the real issue collector for pass 2
            self::setIssueCollector($real_collector);
        }

        // Analyze the bodies of functions and methods with the types of the arguments again in pass 2:
        // what pass 1 found there was discarded with the issues of pass 1.
        foreach ($code_base->getFunctionMap() as $function) {
            $function->clearCheckedParameterListHashes();
        }
        foreach ($code_base->getMethodSetWithoutLazyEntries() as $method) {
            $method->clearCheckedParameterListHashes();
        }

        // Reorder files for pass 2: producers before consumers
        $pass2_file_list = $convergence_worklist->reorderForPass2($file_list);
        $pass2_file_count = count($pass2_file_list);

        // Snapshot types after pass 1 for convergence detection (only needed for convergence loop)
        if ($analyze_until_convergence) {
            $convergence_worklist->snapshotTypes();
        }

        // Pass 2: full analysis with reordered files
        CLI::resetLongProgressState();
        CLI::progress('analyze', 0.0, null, 0, $pass2_file_count);
        foreach ($pass2_file_list as $i => $file_path) {
            $analysis_worker($i, $file_path, $pass2_file_count);
        }

        // Run worklist-based convergence passes after pass 2
        if ($analyze_until_convergence) {
            [$extra_passes, $converged] = $convergence_worklist->run($analysis_worker);
            if ($extra_passes > 0) {
                CLI::printToStderr($converged
                    ? "Convergence reached after $extra_passes additional targeted pass(es)\n"
                    : "Gave up after $extra_passes targeted pass(es) without reaching convergence\n"
                );
            }
        }
    }

    /**
     * A list of classes to preload, before forking analysis workers with pcntl.
     * This was based on Phan's self-analysis with Phan's own settings.
     * Other projects may have a few more classes to preload.
     *
     * Note that interfaces and traits would require calling interface_exists() or trait_exists() instead.
     */
    private const DAEMON_PRELOAD_CLASSES = [
        \Phan\Analysis\AbstractMethodAnalyzer::class,
        \Phan\Analysis\ArgumentType::class,
        \Phan\Analysis\AssignmentVisitor::class,
        \Phan\Analysis\AssignOperatorAnalysisVisitor::class,
        \Phan\Analysis\BlockExitStatusChecker::class,
        \Phan\Analysis\ClassInheritanceAnalyzer::class,
        \Phan\Analysis\CompositionAnalyzer::class,
        \Phan\Analysis\ConditionVisitor::class,
        \Phan\Analysis\ConditionVisitor\ComparisonCondition::class,
        \Phan\Analysis\ConditionVisitor\IdenticalCondition::class,
        \Phan\Analysis\ConditionVisitor\NotIdenticalCondition::class,
        \Phan\Analysis\ContextMergeVisitor::class,
        \Phan\Analysis\DuplicateClassAnalyzer::class,
        \Phan\Analysis\DuplicateFunctionAnalyzer::class,
        \Phan\Analysis\FallbackMethodTypesVisitor::class,
        \Phan\Analysis\LoopConditionVisitor::class,
        \Phan\Analysis\NegatedConditionVisitor::class,
        \Phan\Analysis\ParameterTypesAnalyzer::class,
        \Phan\Analysis\ParentConstructorCalledAnalyzer::class,
        \Phan\Analysis\PostOrderAnalysisVisitor::class,
        \Phan\Analysis\PreOrderAnalysisVisitor::class,
        \Phan\Analysis\PropertyTypesAnalyzer::class,
        \Phan\Analysis\ReachabilityChecker::class,
        \Phan\Analysis\RedundantCondition::class,
        \Phan\Analysis\RegexAnalyzer::class,
        \Phan\Analysis\ThrowsTypesAnalyzer::class,
        \Phan\AST\ASTHasher::class,
        \Phan\AST\ASTReverter::class,
        \Phan\AST\FallbackUnionTypeVisitor::class,
        \Phan\AST\InferPureVisitor::class,
        \Phan\AST\InferValue::class,
        \Phan\AST\ScopeImpactCheckingVisitor::class,
        \Phan\BlockAnalysisVisitor::class,
        \Phan\Daemon\ParseRequest::class,
        \Phan\Daemon\Request::class,
        \Phan\Daemon\Transport\StreamResponder::class,
        \Phan\Exception\NodeException::class,
        \Phan\Language\Element\MarkupDescription::class,
        \Phan\Language\Scope\BranchScope::class,
        \Phan\Language\Type\NonEmptyAssociativeArrayType::class,
        \Phan\Language\Type\NonEmptyGenericArrayType::class,
        \Phan\Library\Hasher\Sequential::class,
        \Phan\Library\RegexKeyExtractor::class,
        \Phan\Ordering::class,
        \Phan\Output\Printer\CapturingJSONPrinter::class,
        \Phan\Output\Printer\FilteringPrinter::class,
        \Phan\Output\Printer\JSONPrinter::class,
        \Phan\Plugin\Internal\RedundantConditionLoopCheck::class,
        \Phan\Plugin\Internal\UseReturnValuePlugin\RedundantReturnVisitor::class,
        \Phan\Plugin\Internal\VariableTracker\VariableGraph::class,
        \Phan\Plugin\Internal\VariableTracker\VariableTrackerVisitor::class,
        \Phan\Plugin\Internal\VariableTracker\VariableTrackingBranchScope::class,
        \Phan\Plugin\Internal\VariableTracker\VariableTrackingLoopScope::class,
        \Phan\Plugin\Internal\VariableTracker\VariableTrackingScope::class,
        \Phan\PluginV3\StopParamAnalysisException::class,
        \Phan\Suggestion::class,
        \Symfony\Component\Console\Output\BufferedOutput::class,
    ];

    /**
     * Parse and analyze the given set of files and emit any issues
     * found to STDOUT.
     *
     * @param CodeBase $code_base
     * A code base needs to be passed in because we require
     * it to be initialized before any classes or files are
     * loaded.
     *
     * @param Closure():(list<string>) $file_path_lister
     * Returns a list of files to scan
     *
     * @return bool
     * We emit messages to the configured printers and return
     * true if issues were found.
     *
     * @see \Phan\CodeBase
     *
     * @throws Exception if analysis fails unrecoverably or in an unexpected way
     *
     * @suppress PhanPluginRemoveDebugAny
     */
    public static function analyzeFileList(
        CodeBase $code_base,
        Closure $file_path_lister
    ): bool {
        if (Config::getValue('dump_parsed_file_list') === true) {
            // If --dump-parsed-file-list is provided,
            // print the files in the order they would be parsed.
            $file_path_list = $file_path_lister();
            echo \implode("\n", $file_path_list) . (count($file_path_list) > 0 ? "\n" : "");
            exit(EXIT_SUCCESS);
        }
        if (Config::getValue('dump_parsed_file_list') === CLI::DUMP_ANALYZED) {
            $file_path_list = array_filter($file_path_lister(), static function (string $file_path): bool {
                return !self::isExcludedAnalysisFile($file_path);
            });
            echo \implode("\n", $file_path_list) . (count($file_path_list) > 0 ? "\n" : "");
            exit(EXIT_SUCCESS);
        }
        // The cycle collector stays disabled (Bootstrap.php) in daemon mode and the language server as well.
        // It used to be re-enabled here because the fallback without pcntl creates reference cycles when it
        // clones the CodeBase for a restore point, but that fallback collects them itself with
        // gc_collect_cycles() once per request (Daemon::runWithoutPcntl(),
        // LanguageServer::finishAnalyzingURIsWithoutPcntl()), which works with automatic collection off,
        // and the forked analysis processes exit after one request. With automatic collection on, every
        // run walked the millions of possible roots the parse phase leaves behind to free a few thousand
        // cycles: on a local benchmark the daemon took 56 s instead of 24 s to start listening and 26 s
        // instead of 6.7 s per request, at the same peak memory.

        PhaseTimer::begin('stubs');
        Shim::load();
        FileCache::setMaxCacheSize(FileCache::MINIMUM_CACHE_SIZE);
        self::checkForSlowPHPOptions();
        Config::warnIfInvalid();
        if (Config::getValue('processes') !== 1) {
            if (!\extension_loaded('pcntl')) {
                throw new AssertionError('The pcntl extension must be loaded in order for Phan to be able to fork.');
            }
        }
        self::loadConfiguredPHPExtensionStubs($code_base);
        $is_daemon_request = Config::getValue('daemonize_socket') || Config::getValue('daemonize_tcp');
        $language_server_config = Config::getValue('language_server_config');
        $is_undoable_request = is_array($language_server_config) || $is_daemon_request;
        if ($is_daemon_request) {
            $code_base->eagerlyLoadAllSignatures();
        }
        if ($is_undoable_request) {
            self::checkForOptionsConflictingWithServerModes();
            $code_base->enableUndoTracking();
        }

        $file_path_list = $file_path_lister();
        // (To find the file of a class that type aliases are imported from: `@phpstan-import-type Name from ClassName`)
        $code_base->setFilePathListForTypeAliases($file_path_list);
        TypeAliasImporter::reset();

        // === INCREMENTAL ANALYSIS: Integration Point 1 - Load manifest and determine files to analyze ===
        $incremental_manifest = null;
        $incremental_files_to_analyze = null; // null means analyze all files
        if (Library\IncrementalAnalysis\Config::isEnabled()) {
            \fwrite(STDERR, "WARNING: Incremental analysis is experimental and may miss issues.\n");
            \fwrite(STDERR, "WARNING: Only class/interface/trait dependencies are tracked. Function calls and other\n");
            \fwrite(STDERR, "         dependencies may not trigger re-analysis. Re-run without -i for full analysis.\n");
            // Create manifest object for saving after analysis
            $incremental_manifest = new Library\IncrementalAnalysis\Manifest(
                Library\IncrementalAnalysis\Config::getManifestPath(),
                Library\IncrementalAnalysis\Config::getConfigHash(),
                Library\IncrementalAnalysis\Config::getPhanVersion(),
                Library\IncrementalAnalysis\Config::getPhpVersion(),
                Library\IncrementalAnalysis\Config::getAstVersion()
            );

            // Only try to load and filter if not forcing full analysis
            if (!Library\IncrementalAnalysis\Config::isForceFull()) {
                if ($incremental_manifest->load()) {
                    // Manifest loaded successfully - detect changes
                    $detector = new Library\IncrementalAnalysis\ChangeDetector($incremental_manifest);
                    $stats = $detector->detectChanges($file_path_list);

                    if (Library\IncrementalAnalysis\Config::isDebugEnabled()) {
                        \fwrite(STDERR, \sprintf(
                            "Incremental mode: %d changed, %d new, %d deleted, %d had issues → %d to analyze (%.1f%% saved)\n",
                            $stats['changed'],
                            $stats['new'],
                            $stats['deleted'],
                            $stats['had_issues'],
                            $stats['to_analyze'],
                            (1 - $stats['to_analyze'] / max(1, \count($file_path_list))) * 100
                        ));
                    }

                    // Get filtered list of files to analyze (changed + dependents + had_issues)
                    // But keep parsing all files to maintain full CodeBase state
                    $incremental_files_to_analyze = \array_flip($detector->getFilesToAnalyze());
                } else {
                    // First run or invalid manifest - full analysis
                    if (Library\IncrementalAnalysis\Config::isDebugEnabled()) {
                        \fwrite(STDERR, "Incremental mode: No valid manifest, performing full analysis\n");
                    }
                }
            }
        }
        // === END INCREMENTAL ANALYSIS ===

        $file_count = count($file_path_list);
        PhaseTimer::note('parsed_files', $file_count);
        if ($file_count === 0) {
            fprintf(STDERR, "Phan did not parse any files in the project %s - This may be an issue with the Phan config or CLI options.\n", StringUtil::jsonEncode(Config::getProjectRootDirectory()));
        }

        // Check if incremental analysis means no files need analysis
        if ($incremental_files_to_analyze !== null && count($incremental_files_to_analyze) === 0) {
            \fwrite(STDERR, "No files need analysis (incremental analysis found no changes since last run)\n");
            return false; // No issues found
        }

        // We'll construct a set of files that we'll
        // want to run an analysis on
        $analyze_file_path_list = [];

        if (Config::getValue('consistent_hashing_file_order')) {
            // Parse the files in lexicographic order.
            // If there are duplicate class/function definitions,
            // this ensures they are added to the maps in the same order.
            sort($file_path_list, SORT_STRING);
        }

        // This first pass parses code and populates the
        // global state we'll need for doing a second
        // analysis after.
        PhaseTimer::begin('parse');
        CLI::progress('parse', 0.0, null, 0, $file_count);
        $code_base->setCurrentParsedFile(null);

        // === INCREMENTAL ANALYSIS: Integration Point 2 - Start dependency tracking ===
        if ($incremental_manifest !== null) {
            Library\IncrementalAnalysis\DependencyTracker::reset();
        }
        // === END INCREMENTAL ANALYSIS ===

        foreach ($file_path_list as $i => $file_path) {
            $file_path = (string)$file_path;

            $code_base->setCurrentParsedFile($file_path);
            CLI::progress('parse', ($i + 1) / $file_count, $file_path, $i + 1, $file_count);

            // Kick out anything we read from the former version
            // of this file
            $code_base->flushDependenciesForFile($file_path);

            // If the file is gone, no need to continue
            // (realpath() returns false for paths that don't exist.
            // For a non-empty local path, file_exists() gives the same answer without resolving each component of the path.)
            if (($file_path === '' || str_contains($file_path, '://')) ? realpath($file_path) === false : !\file_exists($file_path)) {
                CLI::printWarningToStderr("Could not find file '$file_path'\n");
                continue;
            }
            try {
                // === INCREMENTAL ANALYSIS: Integration Point 2 - Track dependencies for this file ===
                if ($incremental_manifest !== null) {
                    Library\IncrementalAnalysis\DependencyTracker::startFile($file_path);
                }
                // === END INCREMENTAL ANALYSIS ===

                // Parse the file
                if (PhaseTimer::$enabled) {
                    $parse_start_ns = \hrtime(true);
                    Analysis::parseFile($code_base, $file_path);
                    PhaseTimer::recordFile(PhaseTimer::FILE_PARSE, $file_path, \hrtime(true) - $parse_start_ns);
                } else {
                    Analysis::parseFile($code_base, $file_path);
                }

                // === INCREMENTAL ANALYSIS: Integration Point 2 - Update manifest with file metadata ===
                if ($incremental_manifest !== null) {
                    $metadata = Library\IncrementalAnalysis\FileHasher::getFileMetadata($file_path);
                    $dependencies = Library\IncrementalAnalysis\DependencyTracker::getDependencies($file_path);
                    $incremental_manifest->updateFile(
                        $file_path,
                        $metadata['hash'],
                        $metadata['size'],
                        $metadata['mtime'],
                        $dependencies
                    );
                    Library\IncrementalAnalysis\DependencyTracker::endFile();
                }
                // === END INCREMENTAL ANALYSIS ===

                // Save this to the set of files to analyze
                // In incremental mode, only analyze files in the filtered set
                if ($incremental_files_to_analyze === null || isset($incremental_files_to_analyze[$file_path])) {
                    $analyze_file_path_list[] = $file_path;
                }
            } catch (\AssertionError $assertion_error) {
                CLI::printErrorToStderr("While parsing $file_path...\n");
                fwrite(STDERR, "$assertion_error\n");
                exit(EXIT_FAILURE);
            } catch (\Throwable $throwable) {
                // Catch miscellaneous errors such as $throwable and print their stack traces.
                CLI::printWarningToStderr("While parsing $file_path, caught: " . $throwable . "\n");
                $code_base->recordUnparsableFile($file_path);
            }
        }
        $code_base->setCurrentParsedFile(null);
        PhaseTimer::begin('before_analyze');
        ConfigPluginSet::instance()->beforeAnalyze($code_base);
        if ($is_undoable_request) {
            $code_base->setExpectChangesToFileContents();
        }

        // Don't continue on to analysis if the user has
        // chosen to just dump the AST
        if (Config::getValue('dump_ast')) {
            exit(EXIT_SUCCESS);
        }

        if (is_string(Config::getValue('dump_signatures_file'))) {
            exit(self::dumpSignaturesToFile($code_base, Config::getValue('dump_signatures_file')));
        }

        $temporary_file_mapping = [];

        $request = null;
        Type::clearAllMemoizations();
        CorrelatedDefinedness::reset();
        if ($is_undoable_request) {
            if (!$code_base->isUndoTrackingEnabled()) {
                throw new AssertionError("Expected undo tracking to be enabled");
            }
            if ($is_daemon_request) {
                // Preload classes before forking daemon or language server worker processes with pcntl.
                //
                // Technically, this is only useful if pcntl is installed,
                // but always doing this is easier to reason about.
                if (is_array($language_server_config)) {
                    throw new AssertionError('cannot use language server config for daemon mode');
                }
                self::preloadBeforeForkingAnalysisWorkers($code_base);
                // Garbage collecting cycles doesn't help or hurt much here. Thought it would change something..
                // TODO: check for conflicts with other config options -
                //    incompatible with dump_ast, dump_signatures_file, output-file, etc.
                //    incompatible with dead_code_detection

                // This will fork and fall through every time a request to re-analyze the file set comes in.
                // TODO: The daemon should be periodically restarted?
                $request = Daemon::run($code_base, $file_path_lister);
                if (!$request) {
                    // TODO: Add a way to cleanly shut down.
                    fwrite(STDERR, "Finished serving requests, exiting\n");
                    exit(2);
                }
            } else {
                if (!is_array($language_server_config)) {
                    throw new AssertionError("Language server config must be an array");
                }
                LanguageServerLogger::logInfo(sprintf("Starting accepting connections on the language server (pid=%s)", getmypid() ?: 'unknown'));
                $request = LanguageServer::run($code_base, $file_path_lister, $language_server_config);
                if (!$request) {
                    // TODO: Add a way to cleanly shut down.
                    fwrite(STDERR, "Finished serving requests, exiting\n");
                    exit(2);
                }
                LanguageServerLogger::logInfo(sprintf("language server (pid=%s) accepted connection", getmypid() ?: 'unknown'));
            }
            self::addPrinter($request->getPrinter());

            // This is the list of all of the parsed files
            // (Also includes files which don't declare classes/functions/constants)
            $analyze_file_path_list = $request->filterFilesToAnalyze($code_base->getParsedFilePathList());
            if (count($analyze_file_path_list) === 0) {
                $request->respondWithNoFilesToAnalyze();  // respond and exit.
                exit(0);  // This is normal (E.g. .txt files, files outside of analysis list, etc)
            }

            // Do this before we stop tracking undo operations.
            $temporary_file_mapping = $request->getTemporaryFileMapping();

            // Stop tracking undo operations, now that the parse phase is done.
            $code_base->disableUndoTracking();
        }

        return self::finishAnalyzingRemainingStatements($code_base, $request, $analyze_file_path_list, $temporary_file_mapping, $incremental_manifest);
    }

    private static function preloadBeforeForkingAnalysisWorkers(CodeBase $code_base): void
    {
        if (Config::getValue('language_server_use_pcntl_fallback')) {
            return;
        }
        // Preloading classes takes around 8 milliseconds
        foreach (self::DAEMON_PRELOAD_CLASSES as $preload_class) {
            if (!\class_exists($preload_class)) {
                throw new AssertionError("Failed to preload $preload_class before starting daemon mode");
            }
        }
        // ensureScopeInitialized takes around 40 milliseconds for Phan self-analysis
        $preload_function_state = static function (FunctionInterface $function_or_method) use (
            $code_base
        ): void {
            if ($function_or_method->isPHPInternal()) {
                return;
            }
            // Phan always has to call this, to add default values to types of parameters.
            // This is slow, which is why this is done before calling pcntl_fork(), not after.
            // If pcntl was unavailable, ensureScopeInitialized would not be undone
            // See https://github.com/phan/phan/issues/3771
            $function_or_method->ensureScopeInitialized($code_base);
        };
        $function_map = $code_base->getFunctionMap();
        foreach ($function_map as $function) {  // iterate, ignoring $fqsen
            $preload_function_state($function);
        }
        $method_set = $code_base->getMethodSet();
        foreach ($method_set as $method) {  // iterate, ignoring $fqsen
            $preload_function_state($method);
        }
    }

    private static function checkForOptionsConflictingWithServerModes(): void
    {
        if (Config::isIssueFixingPluginEnabled()) {
            // @phan-suppress-next-line PhanPluginRemoveDebugCall
            fwrite(STDERR, "Cannot use --automatic-fix in daemon mode or with the language server\n");
            exit(EXIT_FAILURE);
        }
    }

    /**
     * Finish analyzing any files that need to be analyzed.
     * (for full analysis, or a limited number of files for daemon mode, etc.)
     *
     * @param CodeBase $code_base
     * A code base needs to be passed in because we require
     * it to be initialized before any classes or files are
     * loaded.
     *
     * @param ?Request $request
     * @param list<string> $analyze_file_path_list
     * @param array<string,string> $temporary_file_mapping
     *
     * @throws Exception if analysis failed catastrophically
     */
    public static function finishAnalyzingRemainingStatements(
        CodeBase $code_base,
        ?Request $request,
        array $analyze_file_path_list,
        array $temporary_file_mapping,
        ?Library\IncrementalAnalysis\Manifest $incremental_manifest = null
    ): bool {
        ConfigPluginSet::instance()->beginAnalyzePhase();
        try{
            // With parsing complete, we need to tell the code base to
            // start hydrating any requested elements on their way out.
            // Hydration expands class types, imports parent methods,
            // properties, etc., and does stuff like that.
            //
            // This is an optimization that saves us a significant
            // amount of time on very large code bases. Instead of
            // hydrating all classes, we only hydrate the things we
            // actually need. When running as multiple processes this
            // lets us only need to do hydrate a subset of classes.
            PhaseTimer::begin('class_aliases');
            // TODO: consider filtering if Config::getValue('include_analysis_file_list') is set
            // most of what needs considering is that Analysis::analyzeClasses() and Analysis:analyzeFunctions() have side effects
            // these side effects don't matter in daemon mode, but they do matter with this other form of incremental analysis
            // other parts of these analysis steps could be skipped, which would reduce the overall execution time
            $path_filter = isset($request) ? array_flip($analyze_file_path_list) : null;
            // Decide whether the copies of inherited methods are created lazily (lazy_inherited_methods):
            // lazy entries can be created from here until the end of Analysis::analyzeClasses()
            LazyInheritedMethods::activate($code_base, $request, $path_filter, $incremental_manifest !== null);
            $code_base->setShouldHydrateRequestedElements(true);
            // Inherited method copies could be created lazily from here until the end of Analysis::analyzeClasses()
            LazyInheritedMethodsEligibility::setCreationWindowOpen(true);

            // This is only needed when `pcntl` *isn't* used.
            // This object (if non-null) removes the temporary plugins added to implement "Go To Definition", etc.
            $raii = ConfigPluginSet::instance()->addTemporaryAnalysisPlugin($code_base, $request);


            // Tie class aliases together with the source class
            // (also the aliases that plugins register, e.g. LaravelPlugin's facade aliases)
            if (Config::getValue('enable_class_alias_support') || $code_base->hasPluginClassAliases()) {
                $code_base->resolveClassAliases();
            }

            // Take a pass over all classes verifying
            // various states now that we have the whole
            // state in memory
            PhaseTimer::begin('analyze_classes');
            Analysis::analyzeClasses($code_base, $path_filter);
            LazyInheritedMethodsEligibility::setCreationWindowOpen(false);
            $code_base->getLazyInherited()?->closeCreationWindow();

            // Take a pass over all functions verifying
            // various states now that we have the whole
            // state in memory
            // (Analysis::analyzeFunctions() starts the 'analyze_methods' phase after analyzing global functions.)
            PhaseTimer::begin('analyze_functions');
            Analysis::analyzeFunctions($code_base, $path_filter);

            if (Config::getValue('dump_matching_functions')) {
                exit(EXIT_SUCCESS);
            }

            PhaseTimer::begin('load_method_plugins');
            Analysis::loadMethodPlugins($code_base);

            PhaseTimer::begin('before_analyze_phase');
            ConfigPluginSet::instance()->beforeAnalyzePhase($code_base);
            // PHAN_DUMP_METHOD_STATE_DIGEST=<path> (debugging aid for skipping the emit-only checks of excluded files)
            EmitOnlyChecks::maybeDumpStateDigest($code_base);

            PhaseTimer::begin('ordering');

            // Filter out any files that are to be excluded from
            // analysis
            $analyze_file_path_list = array_values(array_filter(
                $analyze_file_path_list,
                static function (string $file_path): bool {
                    return !self::isExcludedAnalysisFile($file_path);
                }
            ));
            if ($request instanceof Request && count($analyze_file_path_list) === 0) {
                $request->respondWithNoFilesToAnalyze();
                exit(0);
            }

            // Get the count of all files we're going to analyze
            $file_count = count($analyze_file_path_list);
            PhaseTimer::note('analyzed_files', $file_count);

            // Prevent an ugly failure if we have no files to
            // analyze.
            if (0 === $file_count) {
                return false;
            }

            // Get a map from process_id to the set of files that
            // the given process should analyze in a stable order
            $process_file_list_map =
                (new Ordering($code_base))->orderForProcessCount(
                    Config::getValue('processes'),
                    $analyze_file_path_list
                );
            if (PhaseTimer::$enabled) {
                self::recordOrderingStats($code_base, $process_file_list_map);
            }

            /**
             * This worker takes a file and analyzes it
             */
            $analysis_worker = static function (int $i, string $file_path, int $file_count) use ($code_base, $temporary_file_mapping, $request): void {
                CLI::progress('analyze', ($i + 1) / $file_count, $file_path, $i + 1, $file_count);
                if (PhaseTimer::$enabled) {
                    $analyze_start_ns = \hrtime(true);
                    Analysis::analyzeFile($code_base, $file_path, $request, $temporary_file_mapping[$file_path] ?? null);
                    PhaseTimer::recordFile(PhaseTimer::FILE_ANALYZE, $file_path, \hrtime(true) - $analyze_start_ns);
                    return;
                }
                Analysis::analyzeFile($code_base, $file_path, $request, $temporary_file_mapping[$file_path] ?? null);
            };

            // Determine how many processes we're running on. This may be
            // less than the provided number if the files are bunched up
            // excessively.
            $process_count = count($process_file_list_map);

            if (!($process_count > 0 && $process_count <= Config::getValue('processes'))) {
                throw new AssertionError(
                    "The process count must be between 1 and the given number of processes. After mapping files to cores, $process_count process were set to be used."
                );
            }

            $did_fork_pool_have_error = false;

            CLI::progress('analyze', 0.0, null, 0, $file_count);
            $analyze_twice = Config::getValue('__analyze_twice');
            // Check to see if we're running as multiple processes
            // or not
            if ($process_count > 1) {
                if ($analyze_twice) {
                    CLI::printWarningToStderr("cannot run analysis phase twice when using --processes N\n");
                }
                if (Config::getValue('__analyze_until_convergence')) {
                    CLI::printWarningToStderr("cannot use --analyze-until-convergence when using --processes N\n");
                }
                // Run analysis one file at a time, splitting the set of
                // files up among a given number of child processes.
                PhaseTimer::begin('fork');
                $pool = new ForkPool(
                    $process_file_list_map,
                    static function (): void {
                        // Remove any issues that were collected prior to forking
                        // to prevent duplicate issues in the output.
                        self::getIssueCollector()->reset();
                    },
                    $analysis_worker,
                    /**
                     * @return list<IssueInstance> the list of collected issues from calls to collectIssue()
                     */
                    static function () use ($code_base): array {
                        // This closure is run once, after running analysis_worker on each input.
                        // If there are any plugins defining finalizeProcess(), run those.
                        $lazy = $code_base->getLazyInherited();
                        $lazy?->beginFinalize();
                        ConfigPluginSet::instance()->finalizeProcess($code_base);
                        if ($lazy !== null) {
                            $lazy->endAnalysisPhase();
                            $lazy->recordNotes();
                            if ($lazy->verify) {
                                // Violations of PHAN_LAZY_INHERIT_VERIFY=1 are printed when found; the parent prints the summary
                                // and exits with an error if any process found one.
                                Writer::emitCounts([LazyInheritedMethods::NOTE_PREFIX . 'verify_violations' => $lazy->getViolationCount()]);
                            }
                        }

                        // Return the collected issues to be serialized.
                        return self::getIssueCollector()->getCollectedIssues();
                    }
                );

                // Wait for all tasks to complete and collect the results.
                PhaseTimer::begin('analyze_wait');
                $issues = $pool->wait();
                PhaseTimer::begin('collect_results');
                self::collectSerializedResults($issues);
                $code_base->getLazyInherited()?->addWorkerViolations($pool->getWorkerCount(LazyInheritedMethods::NOTE_PREFIX . 'verify_violations'));
                $did_fork_pool_have_error = $pool->didHaveError();
            } else {
                // Get the task data from the 0th processor
                $analyze_file_path_list = array_values($process_file_list_map)[0];

                PhaseTimer::begin('analyze');
                if ($analyze_twice) {
                    self::analyzeMultiplePasses($code_base, $analyze_file_path_list, $file_count, $analysis_worker);
                } else {
                    // Single pass: analyze all files normally
                    foreach ($analyze_file_path_list as $i => $file_path) {
                        $analysis_worker($i, $file_path, $file_count);
                    }
                }

                // Scan through all globally accessible elements
                // in the code base and emit errors for dead
                // code.
                PhaseTimer::begin('dead_code');
                Analysis::analyzeDeadCode($code_base);

                // If there are any plugins defining finalizeProcess(), run those.
                PhaseTimer::begin('finalize');
                $code_base->getLazyInherited()?->beginFinalize();
                ConfigPluginSet::instance()->finalizeProcess($code_base);
                $code_base->getLazyInherited()?->endAnalysisPhase();
            }
            $code_base->getLazyInherited()?->recordNotes();

            // Get a count of the number of issues that were found
            PhaseTimer::begin('display');
            $issue_count = count((self::$issue_collector)->getCollectedIssues());
            PhaseTimer::note('issues', $issue_count);
            $is_issue_found =
                0 !== $issue_count;

            // Indicate that --progress-bar or --debug has finished, if needed.
            CLI::endProgressBar();

            // === INCREMENTAL ANALYSIS: Integration Point 3a - Collect issues before display ===
            $issues_by_file = [];
            if ($incremental_manifest !== null) {
                // Group issues by file path BEFORE display() which may flush them
                foreach ((self::$issue_collector)->getCollectedIssues() as $issue) {
                    $file_path = $issue->getFile();
                    if (!isset($issues_by_file[$file_path])) {
                        $issues_by_file[$file_path] = 0;
                    }
                    $issues_by_file[$file_path]++;
                }
            }
            // === END INCREMENTAL ANALYSIS ===

            // Collect all issues, blocking
            self::display();

            if ($code_base->getLazyInherited()?->reportVerifyResults()) {
                // PHAN_LAZY_INHERIT_VERIFY=1 found violations
                exit(EXIT_FAILURE);
            }

            // === INCREMENTAL ANALYSIS: Integration Point 3b - Save manifest ===
            if ($incremental_manifest !== null) {
                // Mark files that were analyzed with whether they have issues
                // Only update files that were actually analyzed - preserve has_issues for others
                $analyzed_files = \array_flip($analyze_file_path_list);
                foreach ($incremental_manifest->getAllFiles() as $file_path) {
                    // Only update has_issues flag for files that were analyzed this run
                    if (isset($analyzed_files[$file_path])) {
                        $has_issues = isset($issues_by_file[$file_path]);
                        $incremental_manifest->markFileHasIssues($file_path, $has_issues);
                    }
                }

                $incremental_manifest->buildReverseDependencies();
                $incremental_manifest->save();

                if (Library\IncrementalAnalysis\Config::isDebugEnabled()) {
                    $stats = $incremental_manifest->getStats();
                    // @phan-suppress-next-line PhanPluginRemoveDebugCall - intentional debug output
                    \fwrite(STDERR, \sprintf(
                        "Incremental manifest saved: %d files, %d dependencies\n",
                        $stats['file_count'],
                        $stats['total_dependencies']
                    ));
                }
            }
            // === END INCREMENTAL ANALYSIS ===

            if (Config::getValue('print_memory_usage_summary')) {
                self::printMemoryUsageSummary();
            }
        } catch (Exception $e) {
            if ($request instanceof Request) {
                // Give people using the language server client/daemon a somewhat useful response.
                $request->sendJSONResponse([
                    "status" => Request::STATUS_ERROR_UNKNOWN,
                    "issue_count" => 1,
                    "issues" => 'Failed to analyze files: Uncaught exception: ' . (string)$e,
                ]);
                $request->exit(EXIT_SUCCESS);
            }
            throw $e;
        } finally {
            ConfigPluginSet::instance()->endAnalyzePhase();
        }

        if ($request instanceof Request) {
            $request->respondWithIssues($issue_count);
            $request->exit(EXIT_SUCCESS);
        }

        if ($did_fork_pool_have_error) {
            // Make fork pool errors (e.g. due to memory limits) easy to detect when running CI jobs.
            return true;
        }

        return $is_issue_found;
    }

    /**
     * @param CodeBase $code_base
     * A code base needs to be passed in because we require
     * it to be initialized before any classes or files are
     * loaded.
     *
     * @param string[] $file_path_list
     * A set of files to expand with the set of dependencies
     * on those files.
     *
     * @return list<string>
     * Get an expanded list of files and dependencies for
     * the given file list
     *
     * TODO: This is no longer referenced, was removed while sqlite3 was temporarily removed.
     *       It would help in daemon mode if this was re-enabled
     * @suppress PhanUnreferencedPublicMethod potentially useful but currently unused
     */
    public static function expandedFileList(
        CodeBase $code_base,
        array $file_path_list
    ): array {

        $file_count = count($file_path_list);

        // We'll construct a set of files that we'll
        // want to run an analysis on
        $dependency_file_path_list = [];

        CLI::progress('dependencies', 0.0, null);  // trigger UI update of 0%
        foreach ($file_path_list as $i => $file_path) {
            CLI::progress('dependencies', ($i + 1) / $file_count, $file_path);

            // Add the file itself to the list
            $dependency_file_path_list[] = $file_path;

            // Add any files that depend on this file
            $dependency_file_path_list = array_merge(
                $dependency_file_path_list,
                $code_base->dependencyListForFile($file_path)
            );
        }

        return array_values(array_combine($dependency_file_path_list, $dependency_file_path_list));
    }

    /**
     * @var array<string,bool> caches the results of isExcludedAnalysisFile() for the config values below
     */
    private static $is_excluded_analysis_file_cache = [];

    /**
     * @var mixed the value of 'include_analysis_file_list' that $is_excluded_analysis_file_cache was computed for
     */
    private static $is_excluded_analysis_file_cache_include_list = [];

    /**
     * @var mixed the value of '__exclude_analysis_regex' that $is_excluded_analysis_file_cache was computed for
     */
    private static $is_excluded_analysis_file_cache_regex = null;

    /**
     * @return bool
     * True if this file is a member of a third party directory as
     * configured via the CLI flag '-3 [paths]'.
     */
    public static function isExcludedAnalysisFile(
        string $file_path
    ): bool {
        $include_analysis_file_list = Config::getValue('include_analysis_file_list');
        $exclude_analysis_regex = Config::getValue('__exclude_analysis_regex');
        if ($include_analysis_file_list !== self::$is_excluded_analysis_file_cache_include_list
            || $exclude_analysis_regex !== self::$is_excluded_analysis_file_cache_regex) {
            // The settings changed (e.g. in unit tests or in daemon mode), so discard the cached results.
            self::$is_excluded_analysis_file_cache = [];
            self::$is_excluded_analysis_file_cache_include_list = $include_analysis_file_list;
            self::$is_excluded_analysis_file_cache_regex = $exclude_analysis_regex;
        }
        return self::$is_excluded_analysis_file_cache[$file_path]
            ??= self::computeIsExcludedAnalysisFile($file_path, $include_analysis_file_list, $exclude_analysis_regex);
    }

    /**
     * @param mixed $include_analysis_file_list the value of Config::getValue('include_analysis_file_list')
     * @param mixed $exclude_analysis_regex the value of Config::getValue('__exclude_analysis_regex')
     */
    private static function computeIsExcludedAnalysisFile(
        string $file_path,
        mixed $include_analysis_file_list,
        mixed $exclude_analysis_regex
    ): bool {
        if ($include_analysis_file_list) {
            return !in_array($file_path, $include_analysis_file_list, true);
        }

        $file_path = str_replace('\\', '/', $file_path);
        if ($exclude_analysis_regex) {
            if (preg_match($exclude_analysis_regex, $file_path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Emit all collected issues
     */
    private static function display(): void
    {
        $collector = self::$issue_collector;

        foreach( self::$printers as $printer ) {

            foreach ($collector->getCollectedIssues() as $issue) {
                $printer->print($issue);
            }

            if ($printer instanceof BufferedPrinterInterface) {
                $printer->flush();
            }
        }

        if ($collector instanceof BufferingCollector) {
            $collector->flush();
        }
    }

    /**
     * Save json encoded function&method signature to a map.
     * @return int - Exit code for process
     */
    private static function dumpSignaturesToFile(CodeBase $code_base, string $filename): int
    {
        $encoded_signatures = json_encode($code_base->exportFunctionAndMethodSet(), JSON_PRETTY_PRINT);
        if (!file_put_contents($filename, $encoded_signatures)) {
            // @phan-suppress-next-line PhanPluginRemoveDebugCall
            fprintf(STDERR, "Could not save contents to path '%s'\n", $filename);
            return EXIT_FAILURE;
        }
        return EXIT_SUCCESS;
    }

    /**
     * Record how Ordering distributed the files among analysis processes (for --dump-phase-timings).
     * Workers are numbered in the same way as ForkPool (in the iteration order of $process_file_list_map).
     *
     * @param array<int,list<string>> $process_file_list_map
     */
    private static function recordOrderingStats(CodeBase $code_base, array $process_file_list_map): void
    {
        $file_info = [];
        foreach (array_values($process_file_list_map) as $process_id => $file_list) {
            $bytes = 0;
            foreach ($file_list as $file_path) {
                $size = \is_file($file_path) ? \filesize($file_path) : false;
                $size = \is_int($size) ? $size : 0;
                $file_info[$file_path] = [$process_id, $size];
                $bytes += $size;
            }
            PhaseTimer::note("ordering_worker{$process_id}_files", count($file_list));
            PhaseTimer::note("ordering_worker{$process_id}_bytes", $bytes);
        }
        PhaseTimer::note('ordering_assignment', Config::getValue('randomize_file_order') ? 'random' : (string)Config::getValue('process_file_assignment'));
        if (Config::getValue('randomize_file_order')) {
            // Ordering does not group files by class hierarchy in this mode,
            // and computing the hierarchy roots of other classes could hydrate them.
            return;
        }
        // Group files the same way as the default assignment of Ordering::orderForProcessCount(): by the root of the class hierarchy
        // of the first class declared in each file. Ordering has already resolved these roots.
        // (With process_file_assignment = 'balanced', the files of one root may be spread over several workers.
        // The reported worker is the worker of the first file of the root that was seen.)
        $remaining = $file_info;
        $buckets = [];
        foreach ($code_base->getUserDefinedClassMap() as $class) {
            $file_path = $class->getContext()->getFile();
            if (!isset($remaining[$file_path])) {
                continue;
            }
            [$process_id, $size] = $remaining[$file_path];
            unset($remaining[$file_path]);
            $root = (string)$class->getHierarchyRootFQSEN($code_base);
            $bucket = $buckets[$root] ?? ['files' => 0, 'bytes' => 0, 'worker' => $process_id];
            $bucket['files']++;
            $bucket['bytes'] += $size;
            $buckets[$root] = $bucket;
        }
        \uasort(
            $buckets,
            /**
             * Sort by descending file count
             * @param array{files:int,bytes:int,worker:int} $a
             * @param array{files:int,bytes:int,worker:int} $b
             */
            static function (array $a, array $b): int {
                return $b['files'] <=> $a['files'];
            }
        );
        PhaseTimer::note('ordering_buckets', count($buckets));
        PhaseTimer::note('ordering_classless_files', count($remaining));
        $rank = 0;
        foreach ($buckets as $root => $bucket) {
            if (++$rank > 10) {
                break;
            }
            PhaseTimer::note("ordering_bucket{$rank}_root", (string)$root);
            PhaseTimer::note("ordering_bucket{$rank}_files", $bucket['files']);
            PhaseTimer::note("ordering_bucket{$rank}_bytes", $bucket['bytes']);
            PhaseTimer::note("ordering_bucket{$rank}_worker", (int)$bucket['worker']);
        }
    }

    private static function printMemoryUsageSummary(): void
    {
        $memory = memory_get_usage() / 1024 / 1024;
        $peak   = memory_get_peak_usage() / 1024 / 1024;
        // @phan-suppress-next-line PhanPluginRemoveDebugCall
        fwrite(STDERR, sprintf("Memory usage after analysis completed: %.02dMB/%.02dMB\n", $memory, $peak));
    }

    /**
     * Set the printer to use for emitting issues. Erase any other printers
     * previously set.
     */
    public static function setPrinter(
        IssuePrinterInterface $printer
    ): void {
        self::setPrinters([$printer]);
    }

    /**
     * Set the printers to use for emitting issues.
     * @param IssuePrinterInterface[] $printers
     */
    public static function setPrinters(
        array $printers
    ): void {
        self::$printers = $printers;
    }

    /**
     * Add a printer
     */
    public static function addPrinter(
        IssuePrinterInterface $printer
    ): void {
        self::$printers[] = $printer;
    }

    /**
     * @return bool True if filename is ignored during analysis
     */
    public function isFilenameIgnored(string $filename): bool
    {
        return self::isExcludedAnalysisFile($filename);
    }

    /**
     * Logs slow php options to stdout
     */
    private static function checkForSlowPHPOptions(): void
    {
        static $did_check = false;
        if ($did_check) {
            // Only perform this check once (e.g. in unit tests
            return;
        }
        $did_check = true;
        if (Config::getValue('skip_slow_php_options_warning')) {
            return;
        }
        $warned = false;
        // Unless debugging Phan itself, these two configurations are unnecessarily adding slowness.
        if (PHP_DEBUG) {
            CLI::printHelpSection("WARNING: Phan is around twice as slow when php is compiled with --enable-debug (That option is only needed when debugging Phan itself).\n", false, true);
            $warned = true;
        }
        // We warn about Xdebug in src/codebase.php, so skip that check here.
        if ($warned) {
            // @phan-suppress-next-line PhanPluginRemoveDebugCall
            fwrite(STDERR, "(The above warning(s) about slow PHP settings can be disabled by setting 'skip_slow_php_options_warning' to true in .phan/config.php)\n");
        }
    }

    /**
     * Loads configured stubs for internal PHP extensions.
     *
     * Bundled stubs are ALWAYS loaded (even in -n mode) to ensure template type support.
     * User configs are merged with defaults via Config::setValue().
     *
     * @throws InvalidArgumentException if the stubs or stub config is invalid
     * @throws \Phan\Exception\FQSENException if parsing cached stubs fails
     */
    private static function loadConfiguredPHPExtensionStubs(CodeBase $code_base): void
    {
        // Get default stub configuration (always needed for fallback and version selection)
        $default_config = Config::getDefaultInternalStubConfiguration();

        // Extensions that provide template annotations for CLASSES that aren't available via reflection.
        // These stubs must replace reflection classes to ensure template types are available.
        $extensions_with_template_classes = Config::getValue('autoload_internal_extension_signatures_template_classes');
        // If null (e.g., in -n mode), use bundled defaults
        if ($extensions_with_template_classes === null) {
            $extensions_with_template_classes = $default_config['autoload_internal_extension_signatures_template_classes'];
        }

        // Extensions that provide template annotations for FUNCTIONS that aren't available via reflection.
        // These stubs should be loaded, but we don't need to flush classes (functions auto-replace).
        $extensions_with_template_functions = Config::getValue('autoload_internal_extension_signatures_template_functions');
        // If null (e.g., in -n mode), use bundled defaults
        if ($extensions_with_template_functions === null) {
            $extensions_with_template_functions = $default_config['autoload_internal_extension_signatures_template_functions'];
        }

        $stubs = Config::getValue('autoload_internal_extension_signatures');
        // If null (e.g., in -n mode), use bundled stubs.
        // Note: If user provided a config, setValue() already merged it with defaults.
        // $default_config already selects the correct stubs based on min(target_php_version, runtime),
        // so we use it directly rather than recomputing based on PHP_VERSION_ID alone.
        if ($stubs === null) {
            $stubs = $default_config['autoload_internal_extension_signatures'];
        }

        $included_extension_subset = CodeBase::getIncludedExtensionSubset();
        foreach ($stubs as $extension_name => $path_to_extension) {
            $extension_name = (string)$extension_name;

            // For most extensions, prefer reflection over stubs (reflection is always up-to-date).
            // Only load stubs for extensions not currently loaded, OR for extensions with templates.
            $needs_stub_for_template_classes = \in_array($extension_name, $extensions_with_template_classes, true);
            $needs_stub_for_template_functions = \in_array($extension_name, $extensions_with_template_functions, true);
            $needs_stub_for_templates = $needs_stub_for_template_classes || $needs_stub_for_template_functions;

            if (\extension_loaded($extension_name) && !$needs_stub_for_templates) {
                continue;
            }

            if (!is_string($path_to_extension)) {
                throw new \InvalidArgumentException("Invalid autoload_internal_extension_signatures: path for $extension_name is not a string: value: " . var_representation($path_to_extension));
            }
            if (self::isBundledStubExcludedByExtensionSubset($extension_name, $path_to_extension, $included_extension_subset, $default_config['autoload_internal_extension_signatures'])) {
                continue;
            }
            $path_to_extension = Config::projectPath($path_to_extension);
            if (!is_file($path_to_extension)) {
                throw new \InvalidArgumentException("Invalid autoload_internal_extension_signatures: path for $extension_name is not a file: value: " . var_representation($path_to_extension));
            }

            // For extensions with template classes, flush reflection classes so stub can replace them.
            // This allows the stub to provide template annotations not available from reflection.
            // For extensions with only template functions, we don't flush - stub functions will
            // automatically replace reflection functions when parsed (via addFunction()).
            if ($needs_stub_for_template_classes && \extension_loaded($extension_name)) {
                $code_base->flushReflectionClassesForExtension($extension_name);

                // Special case: WeakMap is in Core extension but included in SPL stub for template support
                if ($extension_name === 'spl') {
                    $code_base->flushReflectionClassByName('\\WeakMap');
                }
            }

            Analysis::parseFile($code_base, $path_to_extension, false, null, true);
        }
    }

    /**
     * Returns true if the stub $path for $extension_name is one of Phan's bundled stubs
     * and `included_extension_subset` declares that the extension is not available.
     * (A stub that the user configured in `autoload_internal_extension_signatures` is always loaded.)
     *
     * @param ?array<string,true> $included_extension_subset the normalized subset from CodeBase::getIncludedExtensionSubset()
     * @param array<string,string> $bundled_stubs the bundled stub paths, from Config::getDefaultInternalStubConfiguration()
     * @internal
     */
    public static function isBundledStubExcludedByExtensionSubset(string $extension_name, string $path, ?array $included_extension_subset, array $bundled_stubs): bool
    {
        if ($included_extension_subset === null || isset($included_extension_subset[\strtolower($extension_name)])) {
            return false;
        }
        // Compare directories rather than paths: the bundled file chosen for an extension (e.g. pcntl) depends on target_php_version,
        // which may have changed after Config::setValue() merged the bundled defaults into the user's config.
        $bundled_path = $bundled_stubs[$extension_name] ?? null;
        return $bundled_path !== null && \dirname($path) === \dirname($bundled_path);
    }
}
