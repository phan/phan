<?php

declare(strict_types=1);

namespace Phan;

use ArrayObject;
use AssertionError;
use Closure;
use Exception;
use InvalidArgumentException;
use Phan\Analysis\LazyInheritedMethods;
use Phan\CodeBase\ClassMap;
use Phan\CodeBase\InheritedMethodLink;
use Phan\CodeBase\UndoTracker;
use Phan\Exception\FQSENException;
use Phan\Language\Context;
use Phan\Language\Element\ClassAliasRecord;
use Phan\Language\Element\ClassConstant;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionFactory;
use Phan\Language\Element\GlobalConstant;
use Phan\Language\Element\MarkupDescription;
use Phan\Language\Element\Method;
use Phan\Language\Element\Parameter;
use Phan\Language\Element\Property;
use Phan\Language\FQSEN\FullyQualifiedClassConstantName;
use Phan\Language\FQSEN\FullyQualifiedClassElement;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedGlobalConstantName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\FQSEN\FullyQualifiedPropertyName;
use Phan\Language\NamespaceMapEntry;
use Phan\Language\Type;
use Phan\Language\UnionType;
use Phan\Language\Type\StringType;
use Phan\Library\Map;
use Phan\Library\Set;
use Phan\Library\StringSuggester;
use Phan\Plugin\ConfigPluginSet;
use ReflectionClass;

use function array_keys;
use function count;
use function get_defined_constants;
use function get_extension_funcs;
use function get_loaded_extensions;
use function is_array;
use function strtolower;

use const STDERR;

/**
 * A CodeBase represents the known state of a code base
 * we're analyzing.
 *
 * In order to understand internal classes, interfaces,
 * traits and functions, a CodeBase needs to be
 * initialized with the list of those elements begotten
 * before any classes are loaded.
 *
 * # Example
 *
 * ```php
 * // Grab these before we define our own classes
 * $internal_class_name_list = get_declared_classes();
 * $internal_interface_name_list = get_declared_interfaces();
 * $internal_trait_name_list = get_declared_traits();
 * $internal_function_name_list = get_defined_functions()['internal'];
 *
 * // Load any required code ...
 *
 * $code_base = new CodeBase(
 *     $internal_class_name_list,
 *     $internal_interface_name_list,
 *     $internal_trait_name_list,
 *     CodeBase::getPHPInternalConstantNameList(),
 *     $internal_function_name_list
 * );
 *
 * // Do stuff ...
 * ```
 *
 * This supports undoing some operations in the parse phase,
 * for a background daemon analyzing single files. (Phan\CodeBase\UndoTracker)
 *
 * @phan-file-suppress PhanPartialTypeMismatchReturn the way generic objects is type hinted is inadequate, etc.
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 */
class CodeBase
{
    /**
     * @var Map<FullyQualifiedClassName,Clazz>
     * A map from FQSEN to an internal or user defined class
     *
     * TODO: Improve Phan's self-analysis, allow the shorthand array access set syntax to be used without making bad inferences
     * (e.g. $this->fqsen_class_map[$fqsen] = $clazz;
     */
    private $fqsen_class_map;

    /**
     * @var Map<FullyQualifiedClassName,Clazz>
     * A map from FQSEN to a user defined class
     */
    private $fqsen_class_map_user_defined;

    /**
     * @var Map<FullyQualifiedClassName,Clazz>
     * A map from FQSEN to an internal class
     */
    private $fqsen_class_map_internal;

    /**
     * @var Map<FullyQualifiedClassName,ReflectionClass>
     * A map from FQSEN to a ReflectionClass
     */
    private $fqsen_class_map_reflection;

    /**
     * @var Map<FullyQualifiedClassName,Set<ClassAliasRecord>>
     * A map from FQSEN to set of ClassAliasRecord objects
     */
    private $fqsen_alias_map;

    /**
     * @var array<string,array<string,array{0:FullyQualifiedClassName,1:string}>>
     * Maps the lowercase FQSEN of an alias in a class_alias('Original', 'Alias') call with literal arguments in the global scope,
     * which was not read because enable_class_alias_support is false, to the files with such calls,
     * and each of those files to the original class and the location of its first call (used for suggestions)
     */
    private $ignored_class_alias_locations = [];

    /**
     * @var array<string,array<string,array<string,?FullyQualifiedClassName>>>
     * Maps the name of a static property to the classes through which the parse phase saw a write to a static property of that name
     * (assignments, `foreach`, `unset()`, etc., see ParseVisitor::markStaticPropertyWrites()), and each class to the files with such writes
     * (and the FQSEN of the class).
     * The name is '' if it is not a literal (`self::$$name = ...`).
     * The class is '' (and its FQSEN null) if it cannot be determined in the parse phase (`$class::$p = ...`).
     * A write where neither is known (`$class::$$name = ...`) is not recorded.
     */
    private $static_property_writes = [];

    /**
     * @var bool true if a plugin registered a class alias with addClassAliasFromPlugin()
     * (then resolveClassAliases() is called even if enable_class_alias_support is false)
     */
    private $has_plugin_class_aliases = false;

    /**
     * @var ?array<string,list<FullyQualifiedClassName>>
     * The result of getDirectChildClassIndex(), until a class or a class alias is added or removed
     */
    private $direct_child_class_index = null;

    /**
     * @var Map<FullyQualifiedGlobalConstantName,GlobalConstant>
     * A map from FQSEN to a global constant
     */
    private $fqsen_global_constant_map;

    /**
     * @var Map<FullyQualifiedFunctionName,Func>
     * A map from FQSEN to function
     */
    private $fqsen_func_map;

    /**
     * @var Set<FullyQualifiedFunctionName>
     * A set of internal function FQSENs to lazily initialize.
     * Entries are removed as new entries get added to fqsen_func_map.
     */
    private $internal_function_fqsen_set;

    /**
     * @var array<string,list<Closure(Func):void>> maps the FQSEN of an internal function that plugins configure but that
     * nothing has loaded yet to the callbacks that configure it (see whenFunctionIsLoaded()).
     */
    private $function_load_callbacks = [];

    /**
     * @var array<string,list<Closure(Clazz):void>> maps the FQSEN of an internal class that plugins configure but that
     * nothing has loaded yet to the callbacks that configure it (see whenInternalClassIsLoaded()).
     */
    private $class_load_callbacks = [];

    /**
     * @var Set<Method>
     * The set of all methods
     */
    private $method_set;

    /**
     * @var int the number of calls to addMethod() so far: the rank of the last method added (see nextEagerOrdinal())
     */
    private $eager_ordinal = 0;

    /**
     * @var int monotonic sequence number for the imports that create lazy entries of inherited methods
     * and for the changes of class map slots that those entries resolve through (see nextLazySeq()).
     * This is shared by all code bases: those created by shallowClone() share class maps (e.g. of internal classes),
     * whose slot history must stay ordered with the imports of every code base using them.
     */
    private static $lazy_seq = 0;

    /**
     * @var ?LazyInheritedMethods the registry of the lazily created copies of inherited methods
     * (lazy_inherited_methods), or null if that is disabled. Hot paths check `$code_base->lazy_inherited !== null`.
     * This is not part of Phan's plugin API.
     */
    private $lazy_inherited = null;

    /**
     * Returns the registry of the lazily created copies of inherited methods (lazy_inherited_methods),
     * or null if that is disabled. Hot paths check `$code_base->getLazyInherited() !== null`.
     * This is not part of Phan's plugin API.
     */
    public function getLazyInherited(): ?LazyInheritedMethods
    {
        return $this->lazy_inherited;
    }

    /**
     * Sets the registry of the lazily created copies of inherited methods (LazyInheritedMethods::activate()).
     * This is not part of Phan's plugin API.
     */
    public function setLazyInherited(?LazyInheritedMethods $lazy_inherited): void
    {
        $this->lazy_inherited = $lazy_inherited;
    }

    /**
     * @var Map<FullyQualifiedClassName,ClassMap>
     * A map from FullyQualifiedClassName to a ClassMap,
     * an object that holds properties, methods and class
     * constants.
     */
    private $class_fqsen_class_map_map;

    /**
     * @var array<string,Set<Method>>
     * A map from a string method name to a Set of
     * Methods
     */
    private $name_method_map = [];

    /**
     * @var array<string,array<string,associative-array<int,array<string,NamespaceMapEntry>>>>
     * Maps the file and namespace identifier to the use statements found in that namespace
     */
    private $parsed_namespace_maps = [];

    /**
     * @var array<string,array<string,int>>
     * Maps file paths to a set of file-level suppressions (E.g. 'PhanUnreferencedUseNormal', etc.)
     * The corresponding value is the number of times the issue was suppressed
     */
    private $file_level_suppression_set = [];

    /**
     * @var bool
     * If true, elements will be ensured to be hydrated
     * on demand as they are requested.
     */
    private $should_hydrate_requested_elements = false;

    /**
     * @var bool
     * True if any doc comment parsed into this CodeBase used `@phan-mandatory-param`.
     */
    private $saw_mandatory_param_annotation = false;

    /**
     * @var array<string,true>
     * The class map keys (lowercase method names, with any alternate id suffix) of every method added to this CodeBase
     * whose doc comment has a parameter marked `@phan-mandatory-param`. Only ever added to.
     */
    private $method_keys_with_mandatory_phpdoc_param = [];

    /**
     * @var array<string,true>
     * The class map keys of every method added to this CodeBase whose doc comment declares `@throws` types. Only ever added to.
     */
    private $method_keys_with_throws = [];

    /**
     * @var bool
     * True if a class was hydrated (imported the methods of its ancestors) while the hydration of one of its ancestors
     * was not finished (an inheritance cycle, or a class hydrated as a side effect of hydrating one of its ancestors).
     */
    private $saw_class_hydrated_before_ancestor = false;

    /**
     * @var array<int,FullyQualifiedClassName>
     * The FQSENs with alternate id 0 (by object id) of the classes for which a class with the same name and a non-zero
     * alternate id (a class declared more than once) was added. Only ever added to.
     */
    private $class_fqsens_with_alternates = [];

    /**
     * @var UndoTracker|null - undoes the addition of global constants, classes, functions, and methods.
     */
    private $undo_tracker;

    /**
     * @var bool is the undo tracker currently enabled?
     *
     * If the Phan Language Server or Daemon Mode is enabled,
     * the undo tracker will be enabled prior to the analysis phase, and disabled afterwards.
     */
    private $has_enabled_undo_tracker = false;

    /**
     * @var bool should Phan expect files contents for any path to be changed frequently
     * (i.e. running as Daemon or the language server)
     */
    private $expect_changes_to_file_contents = false;

    /**
     * @var ?string (The currently parsed or analyzed file, if any. Used only for the crash reporting output)
     */
    private static $current_file = null;

    /**
     * Initialize a new CodeBase
     * TODO: Remove internal_function_name_list completely?
     * @param string[] $internal_class_name_list
     * @param string[] $internal_interface_name_list
     * @param string[] $internal_trait_name_list
     * @param string[] $internal_constant_name_list
     * @param string[] $internal_function_name_list
     */
    public function __construct(
        array $internal_class_name_list,
        array $internal_interface_name_list,
        array $internal_trait_name_list,
        array $internal_constant_name_list,
        array $internal_function_name_list
    ) {
        $this->fqsen_class_map = new Map();
        $this->fqsen_class_map_internal = new Map();
        $this->fqsen_class_map_reflection = new Map();
        $this->fqsen_class_map_user_defined = new Map();
        $this->fqsen_alias_map = new Map();
        $this->fqsen_global_constant_map = new Map();
        $this->fqsen_func_map = new Map();
        $this->class_fqsen_class_map_map = new Map();
        $this->method_set = new Set();
        $this->internal_function_fqsen_set = new Set();

        // Add any pre-defined internal classes, interfaces,
        // constants, traits and functions
        $this->addClassesByNames($internal_class_name_list);
        $this->addClassesByNames($internal_interface_name_list);
        $this->addClassesByNames($internal_trait_name_list);
        $this->addGlobalConstantsByNames($internal_constant_name_list);
        // These are keywords that Phan expects to always exist - make sure to add them even if they weren't provided.
        $this->addGlobalConstantsByNames(['true', 'false', 'null']);
        $this->ensureSidConstantExists();
        // We initialize the FQSENs early on so that they show up
        // in the proper casing.
        $this->addInternalFunctionsByNames($internal_function_name_list);
    }

    private function ensureSidConstantExists(): void
    {
        try {
            $sid_fqsen = FullyQualifiedGlobalConstantName::fromFullyQualifiedString('\\SID');
        } catch (FQSENException) {
            return;
        }
        if ($this->hasGlobalConstantWithFQSEN($sid_fqsen)) {
            return;
        }
        $sid_constant = new GlobalConstant(
            new Context(),
            'SID',
            StringType::instance(false)->asPHPDocUnionType(),
            0,
            $sid_fqsen
        );
        $sid_constant->setIsDynamicConstant(true);
        $this->addGlobalConstant($sid_constant);
    }

    /**
     * Start to enable the tracking of closures that can undo adding elements (class declarations, method declarations, etc.)
     * to this codebase.
     *
     * This should only be called once, before the start of the parse phase.
     */
    public function enableUndoTracking(): void
    {
        if ($this->has_enabled_undo_tracker) {
            throw new \RuntimeException("Undo tracking already enabled");
        }
        $this->has_enabled_undo_tracker = true;
        $this->undo_tracker = new UndoTracker();
    }

    /**
     * Start to disable the tracking of closures that can undo adding elements (class declarations, method declarations, etc.)
     * to this codebase.
     */
    public function disableUndoTracking(): void
    {
        if (!$this->has_enabled_undo_tracker) {
            throw new \RuntimeException("Undo tracking was never enabled");
        }
        $this->undo_tracker = null;
    }

    /**
     * @return bool is undo tracking enabled (i.e. are there closures that will revert the side effect of adding a file?)
     */
    public function isUndoTrackingEnabled(): bool
    {
        return $this->undo_tracker !== null;
    }

    /**
     * Get the UndoTracker instance if undo tracking is enabled, null otherwise.
     * Used by GlobalScope and other components that need to record undo operations.
     */
    public function getUndoTracker(): ?UndoTracker
    {
        return $this->undo_tracker;
    }

    /**
     * Enable hydration of elements. (populating class elements with information from their ancestors)
     *
     * This is called after the parse phase is finished.
     *
     * - Prior to the end of the parse phase, ancestors of class elements would be unavailable,
     *   so hydration would result in an inconsistent state.
     */
    public function setShouldHydrateRequestedElements(
        bool $should_hydrate_requested_elements
    ): void {
        $this->should_hydrate_requested_elements =
            $should_hydrate_requested_elements;
    }

    /**
     * Returns true if hydration of elements is enabled.
     * This is called after the parse phase is finished.
     */
    public function shouldHydrateRequestedElements(): bool
    {
        return $this->should_hydrate_requested_elements;
    }

    /**
     * Record that a parsed doc comment used `@phan-mandatory-param`.
     *
     * Called while parsing doc comments.
     * @internal
     */
    public function recordSawMandatoryParamAnnotation(): void
    {
        $this->saw_mandatory_param_annotation = true;
    }

    /**
     * Has any doc comment parsed into this CodeBase used `@phan-mandatory-param`?
     *
     * Doc comments are parsed before the analysis phases that read this, so a false value
     * means the annotation was absent from everything parsed so far. The flag is only ever
     * set, never cleared, so in a long-lived CodeBase (daemon mode, the language server, or
     * an incremental reparse) it can stay true after edits remove the last occurrence. That
     * is deliberate: a stale true only costs the work this flag is meant to skip, while a
     * stale false would change analysis results.
     *
     * Used to skip a per-parameter walk over ancestor methods that can only find something
     * when the annotation is actually used.
     * @see \Phan\Language\Element\FunctionTrait::addParamToScopeOfFunctionOrMethod()
     */
    public function sawMandatoryParamAnnotation(): bool
    {
        return $this->saw_mandatory_param_annotation;
    }

    /**
     * Could a method with the class map key $lowercase_name (the lowercase method name) in any class
     * have a doc comment with a parameter marked `@phan-mandatory-param`?
     *
     * This is true for every method of every class map that has such a doc comment (see addMethod()),
     * and may also be true for other names (e.g. after the method was removed in daemon mode).
     */
    public function mayHaveMethodWithMandatoryPHPDocParam(string $lowercase_name): bool
    {
        return isset($this->method_keys_with_mandatory_phpdoc_param[$lowercase_name]);
    }

    /**
     * Could a method with the class map key $lowercase_name (the lowercase method name) in any class
     * have a doc comment that declares `@throws` types? (see mayHaveMethodWithMandatoryPHPDocParam())
     */
    public function mayHaveMethodWithThrows(string $lowercase_name): bool
    {
        return isset($this->method_keys_with_throws[$lowercase_name]);
    }

    /**
     * Record that a class was hydrated while the hydration of one of its ancestors was not finished.
     * (Its imported methods may then precede methods that this ancestor adds to its own class map afterwards.)
     */
    public function recordClassHydratedBeforeAncestor(): void
    {
        $this->saw_class_hydrated_before_ancestor = true;
    }

    /**
     * Was a class hydrated while the hydration of one of its ancestors was not finished?
     */
    public function sawClassHydratedBeforeAncestor(): bool
    {
        return $this->saw_class_hydrated_before_ancestor;
    }

    /**
     * Could a class with the namespace and name of $fqsen and a non-zero alternate id (a class declared more than once) exist?
     *
     * If this is false, hasClassWithFQSEN($fqsen->withAlternateId($i)) is false for every $i >= 1
     * (and has no side effects), so callers can skip that lookup.
     */
    public function mayHaveAlternatesOfClass(FullyQualifiedClassName $fqsen): bool
    {
        if ($fqsen->getAlternateId() !== 0) {
            $fqsen = $fqsen->withAlternateId(0);
        }
        return ($this->class_fqsens_with_alternates[\spl_object_id($fqsen)] ?? null) === $fqsen;
    }

    /**
     * Record that a class with the FQSEN $fqsen may be added to fqsen_class_map or fqsen_class_map_reflection
     */
    private function recordClassFQSEN(FullyQualifiedClassName $fqsen): void
    {
        if ($fqsen->getAlternateId() !== 0) {
            // (FQSENs are unique objects, which are never freed)
            $canonical_fqsen = $fqsen->withAlternateId(0);
            $this->class_fqsens_with_alternates[\spl_object_id($canonical_fqsen)] = $canonical_fqsen;
        }
    }

    /**
     * @var array<string,array<string,Type>> maps the lowercase FQSEN of a class to the type aliases that its doc comment declares
     * (`(at)phpstan-type Name Type`), for `(at)phpstan-import-type Name from ClassName`
     */
    private $type_aliases_of_class = [];

    /** @var list<string> the files that are parsed (to find the file of a class that type aliases are imported from) */
    private $file_path_list_for_type_aliases = [];

    /**
     * Records the type aliases that the doc comment of a class declares.
     *
     * @param array<string,Type> $type_alias_map
     */
    public function setTypeAliasesOfClass(FullyQualifiedClassName $class_fqsen, array $type_alias_map): void
    {
        $this->type_aliases_of_class[\strtolower($class_fqsen->getCanonicalFQSEN()->__toString())] = $type_alias_map;
    }

    /**
     * @return bool whether the type aliases of the doc comment of this class were recorded (also if there are none)
     */
    public function hasTypeAliasesOfClass(FullyQualifiedClassName $class_fqsen): bool
    {
        return isset($this->type_aliases_of_class[\strtolower($class_fqsen->getCanonicalFQSEN()->__toString())]);
    }

    /**
     * @return ?Type the type alias with this name that the doc comment of the class declares
     */
    public function getTypeAliasOfClass(FullyQualifiedClassName $class_fqsen, string $alias_name): ?Type
    {
        return $this->type_aliases_of_class[\strtolower($class_fqsen->getCanonicalFQSEN()->__toString())][$alias_name] ?? null;
    }

    /**
     * Sets the files that are parsed, and forgets the type aliases of the classes: they are recorded again
     * when the files are parsed, or when an alias is imported.
     * (Called before the files are parsed, and for each request of the daemon or language server, where files can change)
     *
     * @param list<string> $file_path_list the files that are parsed
     */
    public function setFilePathListForTypeAliases(array $file_path_list): void
    {
        $this->file_path_list_for_type_aliases = $file_path_list;
        $this->type_aliases_of_class = [];
    }

    /**
     * @return list<string> the files that are parsed
     */
    public function getFilePathListForTypeAliases(): array
    {
        return $this->file_path_list_for_type_aliases;
    }

    /**
     * @return list<string> - The list of files which are successfully parsed.
     * This changes whenever the file list is reloaded from disk.
     * This also includes files which don't declare classes or functions or globals,
     * because those files use classes/functions/constants.
     *
     * (This is the list prior to any analysis exclusion or whitelisting steps)
     */
    public function getParsedFilePathList(): array
    {
        if ($this->undo_tracker) {
            return $this->undo_tracker->getParsedFilePathList();
        }
        throw new \RuntimeException("Calling getParsedFilePathList without an undo tracker");
    }

    /**
     * @return int The size of $this->getParsedFilePathList()
     */
    public function getParsedFilePathCount(): int
    {
        if ($this->undo_tracker) {
            return $this->undo_tracker->getParsedFilePathCount();
        }
        throw new \RuntimeException("Calling getParsedFilePathCount without an undo tracker");
    }

    /**
     * Records the file currently being parsed/analyzed so that crash/error reports
     * will indicate the analyzed file causing the error.
     */
    public function setCurrentParsedFile(?string $current_parsed_file): void
    {
        self::$current_file = $current_parsed_file;
        if ($this->undo_tracker) {
            $this->undo_tracker->setCurrentParsedFile($current_parsed_file);
        }
    }

    /**
     * Record that changes to file contents should be expected from now onwards, e.g. this is running as a language server or in daemon mode.
     *
     * E.g. this would disable caching ASTs of the polyfill/fallback to disk.
     */
    public function setExpectChangesToFileContents(): void
    {
        $this->expect_changes_to_file_contents = true;
    }

    /**
     * Returns true if changes to file contents should be expected frequently.
     *
     * E.g. this is called to check if Phan should disable caching ASTs of the polyfill/fallback to disk.
     */
    public function getExpectChangesToFileContents(): bool
    {
        return $this->expect_changes_to_file_contents;
    }

    /**
     * Sets the currently analyzed file, to improve Phan's crash reporting.
     */
    public function setCurrentAnalyzedFile(?string $current_analyzed_file): void
    {
        self::$current_file = $current_analyzed_file;
    }

    /**
     * Returns the most recently parsed or analyzed file.
     * @internal - For use only by the phan error handler, to help with debugging crashes
     */
    public static function getMostRecentlyParsedOrAnalyzedFile(): ?string
    {
        return self::$current_file;
    }

    /**
     * Called when a file is unparsable.
     * Removes the classes and functions, etc. from an older version of the file, if one exists.
     */
    public function recordUnparsableFile(string $current_parsed_file): void
    {
        if ($this->undo_tracker) {
            $this->undo_tracker->recordUnparsableFile($this, $current_parsed_file);
        }
    }

    /**
     * @param string[] $class_name_list
     * A list of class names to load type information for
     */
    private function addClassesByNames(array $class_name_list): void
    {
        $included_extension_subset = self::getIncludedExtensionSubset();
        foreach ($class_name_list as $class_name) {
            $reflection_class = new \ReflectionClass($class_name);
            if ($reflection_class->isUserDefined()) {
                continue;
            }
            if (is_array($included_extension_subset) && !isset($included_extension_subset[strtolower($reflection_class->getExtensionName() ?: '')])) {
                // Allow preventing Phan from loading type information for a subset of extensions.
                // This is useful if you have an extension installed locally (e.g. FFI, ast) but it won't be available in the target environment/php version.
                continue;
            }
            // include internal classes, but not external classes such as composer
            $this->addReflectionClass($reflection_class);
        }
    }

    /**
     * @return ?array<string,true> if non-null, the subset of extensions phan will limit the loading of reflection information and bundled stubs to.
     * @internal
     */
    public static function getIncludedExtensionSubset(): ?array
    {
        $included_extension_subset = Config::getValue('included_extension_subset');
        if (!is_array($included_extension_subset)) {
            return null;
        }
        $map = [
            'core' => true,
            'date' => true,
            'hash' => true,
            'json' => true,
            'pcre' => true,
            'reflection' => true,
            'spl' => true,
            'standard' => true,
        ];
        foreach ($included_extension_subset as $name) {
            if ($name === 'user') {
                continue;
            }
            $map[strtolower($name)] = true;
        }
        return $map;
    }

    /**
     * @param string[] $const_name_list
     * A list of global constant names to load type information for
     */
    private function addGlobalConstantsByNames(array $const_name_list): void
    {
        $included_extension_subset = self::getIncludedExtensionSubset();
        if (is_array($included_extension_subset)) {
            $excluded_constant_set = [];
            foreach (get_defined_constants(true) as $ext_name => $constant_values) {
                if (isset($included_extension_subset[strtolower($ext_name)])) {
                    continue;
                }
                foreach ($constant_values as $constant_name => $_) {
                    $excluded_constant_set[$constant_name] = true;
                }
            }
            foreach ($const_name_list as $i => $const_name) {
                if (isset($excluded_constant_set[$const_name])) {
                    unset($const_name_list[$i]);
                }
            }
        }
        foreach ($const_name_list as $const_name) {
            // #1015 workaround for empty constant names ('' and '0').
            if (!\is_string($const_name)) {
                // @phan-suppress-next-line PhanPluginRemoveDebugCall
                \fprintf(STDERR, "Saw constant with non-string name of %s. There may be a bug in a PECL extension you are using (php -m will list those)\n", \var_representation($const_name));
                continue;
            }
            try {
                $const_obj = GlobalConstant::fromGlobalConstantName($const_name);
                $this->addGlobalConstant($const_obj);
            } catch (InvalidArgumentException | FQSENException $e) {
                self::handleGlobalConstantException($const_name, $e);
            }
        }
    }

    private static function handleGlobalConstantException(string $const_name, Exception $e): void
    {
        // e.g. "\000apc_register_serializer-" APC_SERIALIZER_ABI or immutable_cache or windows bug in #1011
        if (\strncmp($const_name, "\x00", 1) === 0) {
            return;
        }
        // @phan-suppress-next-line PhanPluginRemoveDebugCall
        \fprintf(STDERR, "Failed to load global constant value for %s, continuing: %s\n", \var_representation($const_name), $e->getMessage());
    }

    /**
     * @param list<string> $new_file_list
     * @param array<string,string> $file_mapping_contents maps relative path to absolute paths
     * @param ?(string[]) $reanalyze_files files to re-analyze
     * @return list<string> - Subset of $new_file_list which changed on disk and has to be parsed again. Automatically unparses the old versions of files which were modified.
     */
    public function updateFileList(array $new_file_list, array $file_mapping_contents = [], ?array $reanalyze_files = null): array
    {
        if ($this->undo_tracker) {
            $this->invalidateDependentCacheEntries();

            return $this->undo_tracker->updateFileList($this, $new_file_list, $file_mapping_contents, $reanalyze_files);
        }
        throw new \RuntimeException("Calling updateFileList without undo tracker");
    }

    /**
     * @return bool - true if caller should replace contents
     */
    public function beforeReplaceFileContents(string $file_name): bool
    {
        if ($this->undo_tracker) {
            $this->invalidateDependentCacheEntries();

            return $this->undo_tracker->beforeReplaceFileContents($this, $file_name);
        }
        throw new \RuntimeException("Calling replaceFileContents without undo tracker");
    }

    /**
     * Eagerly load all signatures.
     *
     * This is useful if we expect Phan to be running for a long time and forking processes (in language server or daemon mode),
     * or if we need all of the signatures of functions (e.g. for tools that need all signatures)
     */
    public function eagerlyLoadAllSignatures(): void
    {
        $this->getInternalClassMap();  // Force initialization of remaining internal php classes to reduce latency of future analysis requests.
        $this->forceLoadingInternalFunctions();  // Force initialization of internal functions to reduce latency of future analysis requests.
    }

    /**
     * Load all internal global functions for analysis.
     *
     * This is useful if we expect Phan to be running for a long time and forking processes (in language server or daemon mode),
     * or if we need all of the signatures of functions (e.g. for tools that need all signatures)
     */
    public function forceLoadingInternalFunctions(): void
    {
        $internal_function_fqsen_set = $this->internal_function_fqsen_set;
        try {
            foreach ($internal_function_fqsen_set as $function_fqsen) {
                // hasFunctionWithFQSEN will automatically load $function_name, **unless** we don't have a signature for that function.
                if (!$this->hasFunctionWithFQSEN($function_fqsen)) {
                    // Force loading these even if automatic loading failed.
                    // (Shouldn't happen, the function list is fetched from reflection by callers.
                    $function_alternate_generator = FunctionFactory::functionListFromReflectionFunction(
                        $function_fqsen,
                        new \ReflectionFunction($function_fqsen->getNamespacedName())
                    );
                    foreach ($function_alternate_generator as $function) {
                        $this->addFunction($function);
                    }
                }
            }
        } finally {
            // Don't need to track these any more *after* loading everything.
            // hasFunctionWithFQSEN calls hasInternalFunctionWithFQSEN,
            // which will only load the function if it was in internal_function_fqsen_set
            $this->internal_function_fqsen_set = new Set();
        }
    }

    /**
     * @param string[] $internal_function_name_list
     * @suppress PhanThrowTypeAbsentForCall
     */
    private function addInternalFunctionsByNames(array $internal_function_name_list): void
    {
        $included_extension_subset = self::getIncludedExtensionSubset();
        if (is_array($included_extension_subset)) {
            $forbidden_function_set = [];
            // Forbid functions both from extensions and zend_extensions such as xdebug
            foreach (get_loaded_extensions() as $ext_name) {
                if (isset($included_extension_subset[strtolower($ext_name)])) {
                    continue;
                }
                foreach (get_extension_funcs($ext_name) ?: [] as $function_name) {
                    $forbidden_function_set[strtolower($function_name)] = true;
                }
            }
            foreach ($internal_function_name_list as $i => $function_name) {
                if (isset($forbidden_function_set[$function_name])) {
                    unset($internal_function_name_list[$i]);
                }
            }
        }

        foreach ($internal_function_name_list as $function_name) {
            $this->internal_function_fqsen_set->offsetSet(FullyQualifiedFunctionName::fromFullyQualifiedString($function_name));
        }
    }

    /**
     * Clone dependent objects when cloning this object.
     */
    public function __clone()
    {
        $lazy = $this->lazy_inherited;
        if ($lazy !== null) {
            // The lazy entries of the class maps refer to the class maps of the original, which are copied below,
            // and copies created after the method loop are only listed in the registry, which the clone does not keep.
            // So create every remaining copy first (in the class maps, which this clone still shares) and merge all of
            // them into the method set of the code base owning the registry, in eager order (as getMethodSet() does).
            // Then the original and the clone both have the complete method set.
            // (Only daemon mode and the language server clone code bases, and lazy_inherited_methods is disabled there.)
            $owner = $lazy->getCodeBase();
            $this->method_set = $lazy->getMethodSetInEagerOrder($owner->method_set, 'clone', static function (Set $sorted_set) use ($owner): void {
                $owner->method_set = $sorted_set;
            });
            $this->lazy_inherited = null;
        }
        $this->fqsen_class_map =
            $this->fqsen_class_map->deepCopyValues();

        $this->fqsen_class_map_user_defined =
            new Map();
        $this->direct_child_class_index = null;

        $this->fqsen_class_map_internal =
            new Map();

        foreach ($this->fqsen_class_map as $fqsen => $clazz) {
            if ($clazz->isPHPInternal()) {
                $this->fqsen_class_map_internal->offsetSet($fqsen, $clazz);
            } else {
                $this->fqsen_class_map_user_defined->offsetSet($fqsen, $clazz);
            }
        }

        $this->fqsen_class_map_reflection =
            clone($this->fqsen_class_map_reflection);

        $this->fqsen_alias_map =
            $this->fqsen_alias_map->deepCopyValues();

        $this->fqsen_global_constant_map =
            $this->fqsen_global_constant_map->deepCopyValues();

        $this->fqsen_func_map =
            $this->fqsen_func_map->deepCopyValues();

        // NOTE: If this were to become a deep copy, this would also have to update class_map.
        // (That also has references to Method, which should be shared in the resulting clone)
        $this->method_set = clone($this->method_set);

        $this->class_fqsen_class_map_map =
            $this->class_fqsen_class_map_map->deepCopyValues();

        $this->internal_function_fqsen_set =
            clone($this->internal_function_fqsen_set);

        $name_method_map = $this->name_method_map;
        $this->name_method_map = [];
        foreach ($name_method_map as $name => $method_map) {
            $this->name_method_map[$name] = $method_map->deepCopy();
        }
    }

    /**
     * @param array{clone:CodeBase,callbacks:(?Closure():void)[]} $restore_point
     */
    public function restoreFromRestorePoint(array $restore_point): void
    {
        $clone = $restore_point['clone'];

        // TODO: Restore the inner state of Clazz objects as well
        // (e.g. memoizations, types added in method/analysis phases, plugin changes, etc.
        // NOTE: Type::clearAllMemoizations is called elsewhere already.
        // @phan-suppress-next-line PhanTypeSuspiciousNonTraversableForeach this is intentionally iterating over the private properties of $clone
        foreach ($clone as $key => $value) {
            $this->{$key} = $value;
        }

        foreach ($restore_point['callbacks'] as $callback) {
            if ($callback) {
                $callback();
            }
        }
    }

    /**
     * For use by daemon mode when running without pcntl
     * Returns a serialized representation of everything in this CodeBase.
     * @internal
     * @return array{clone:CodeBase,callbacks:(?Closure():void)[]}
     */
    public function createRestorePoint(): array
    {
        // Create a deep copy of this CodeBase
        $clone = clone($this);
        // make a deep copy of the NamespaceMapEntry objects within parsed_namespace_maps
        // NOTE: It is faster to *create* the clone if this used unserialize(serialize(parsed_namespace_maps).
        // However, it is 10 times slower once you include the time needed to garbage collect the data in the copies, because strings in values are brand new copies in unserialize().
        // It is also likely to require more memory.
        $clone->parsed_namespace_maps = $this->parsed_namespace_maps;
        foreach ($clone->parsed_namespace_maps as &$map_for_file) {
            foreach ($map_for_file as &$map_for_namespace_id) {
                foreach ($map_for_namespace_id as &$map_for_use_type) {
                    foreach ($map_for_use_type as &$entry) {
                        $entry = clone($entry);
                    }
                }
            }
        }

        /** @var list<?Closure()> */
        $callbacks = [];
        // Create callbacks to restore classes
        foreach ($this->fqsen_class_map as $class) {
            $callbacks[] = $class->createRestoreCallback();
        }
        // Create callbacks to restore methods and global functions
        foreach ($this->fqsen_func_map as $func) {
            $callbacks[] = $func->createRestoreCallback();
        }
        // Create callbacks to back up global constants
        // (They may refer to constants from other files.
        // The other files may change.)
        foreach ($this->fqsen_global_constant_map as $const) {
            $callbacks[] = $const->createRestoreCallback();
        }
        // Create callbacks to back up global constants
        // (They may refer to constants from other files.
        // The other files may change.)
        foreach ($this->class_fqsen_class_map_map as $class_map) {
            // Create callbacks to back up class constants and properties.
            // Methods were already backed up.
            foreach ($class_map->getClassConstantMap() as $const) {
                $callbacks[] = $const->createRestoreCallback();
            }
            foreach ($class_map->getPropertyMap() as $property) {
                $callbacks[] = $property->createRestoreCallback();
            }
        }

        return [
            'clone' => $clone,
            'callbacks' => $callbacks,
        ];
    }

    /**
     * @return CodeBase
     * A new code base is returned which is a shallow clone
     * of this one, which is to say that the sets and maps
     * of elements themselves are cloned, but the keys and
     * values within those sets and maps are not cloned.
     *
     * Updates to elements will bleed through code bases
     * with only shallow clones. See
     * https://github.com/phan/phan/issues/257
     */
    public function shallowClone(): CodeBase
    {
        $code_base = new CodeBase([], [], [], [], []);
        $code_base->fqsen_class_map =
            clone($this->fqsen_class_map);
        $code_base->fqsen_class_map_user_defined =
            clone($this->fqsen_class_map_user_defined);
        $code_base->fqsen_class_map_internal =
            clone($this->fqsen_class_map_internal);
        $code_base->fqsen_class_map_reflection =
            clone($this->fqsen_class_map_reflection);
        $code_base->fqsen_alias_map =
            clone($this->fqsen_alias_map);
        $code_base->ignored_class_alias_locations = $this->ignored_class_alias_locations;
        $code_base->static_property_writes = $this->static_property_writes;
        $code_base->has_plugin_class_aliases = $this->has_plugin_class_aliases;

        $code_base->fqsen_global_constant_map =
            clone($this->fqsen_global_constant_map);
        $code_base->fqsen_func_map =
            clone($this->fqsen_func_map);
        $code_base->internal_function_fqsen_set =
            clone($this->internal_function_fqsen_set);
        $code_base->function_load_callbacks = $this->function_load_callbacks;
        $code_base->class_load_callbacks = $this->class_load_callbacks;
        $code_base->class_fqsen_class_map_map =
            clone($this->class_fqsen_class_map_map);
        $code_base->method_set =
            clone($this->method_set);
        // The class maps are shared, so are their lazy entries: a copy created through either code base is added to the
        // method set of the code base that owns the registry.
        $code_base->lazy_inherited = $this->lazy_inherited;
        return $code_base;
    }

    /**
     * @param Clazz $class
     * A class to add.
     */
    public function addClass(Clazz $class): void
    {
        // Map the FQSEN to the class
        $fqsen = $class->getFQSEN();
        $this->recordClassFQSEN($fqsen);
        $this->fqsen_class_map->offsetSet($fqsen, $class);
        $this->fqsen_class_map_user_defined->offsetSet($fqsen, $class);
        $this->direct_child_class_index = null;
        if ($this->undo_tracker) {
            $this->undo_tracker->recordUndo(static function (CodeBase $inner) use ($fqsen): void {
                Daemon::debugf("Undoing addClass %s\n", $fqsen);
                $inner->fqsen_class_map->offsetUnset($fqsen);
                $inner->fqsen_class_map_user_defined->offsetUnset($fqsen);
                $inner->direct_child_class_index = null;
                // unset($inner->fqsen_class_map_reflection[$fqsen]);  // should not be necessary
                $inner->class_fqsen_class_map_map->offsetUnset($fqsen);
            });
        }
    }

    /**
     * This should be called in the parse phase
     *
     * @param associative-array<int,array<string,NamespaceMapEntry>> $namespace_map
     * @internal
     */
    public function addParsedNamespaceMap(string $file, string $namespace, int $id, array $namespace_map): void
    {
        $key = "$namespace@$id";
        // print("Adding $file $key count=" .count($namespace_map) . "\n");
        // debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $this->parsed_namespace_maps[$file][$key] = $namespace_map;
        if ($this->undo_tracker) {
            $this->undo_tracker->recordUndo(static function (CodeBase $inner) use ($file, $key): void {
                Daemon::debugf("Undoing addParsedNamespaceMap file = %s namespace = %s\n", $file, $key);
                unset($inner->parsed_namespace_maps[$file][$key]);
                // Hack: addParsedNamespaceMap is called at least once per each file, so unset file-level suppressions at the same time in daemon mode
                unset($inner->file_level_suppression_set[$file]);
            });
        }
    }

    /**
     * This should be called in the analysis phase.
     * It retrieves the NamespaceMapEntry built in the parse phase
     * (This is implemented this way to allow Phan to know if 'use Foo\Bar' was ever used and warn if it wasn't.)
     *
     * @param string $file the value of $context->getFile()
     * @param string $namespace the namespace value. Probably redundant.
     * @param int $id (An incrementing counter for namespaces. 0 or 1 in single namespace/absent namespace files)
     * @return associative-array<int,array<string,NamespaceMapEntry>> $namespace_map
     * @internal
     */
    public function getNamespaceMapFromParsePhase(string $file, string $namespace, int $id): array
    {
        $key = "$namespace@$id";

        // I'd hope that this is always defined when this is called.
        // However, it may not be if files rapidly change and add/remove namespaces?
        return $this->parsed_namespace_maps[$file][$key] ?? [];
    }

    /**
     * Add a class from reflection to the codebase,
     * to be analyzed if any part of the analysis uses its fqsen.
     *
     * @param ReflectionClass $class
     * A class to add, lazily.
     */
    public function addReflectionClass(ReflectionClass $class): void
    {
        // Map the FQSEN to the class
        try {
            $class_fqsen = FullyQualifiedClassName::fromFullyQualifiedString($class->getName());
            // (No recordClassFQSEN(): PHP class names cannot contain the ',' that separates an alternate id, so this is always alternate id 0)
            $this->fqsen_class_map_reflection->offsetSet($class_fqsen, $class);
        } catch (FQSENException) {
            // Fixes uncaught Phan\Exception\InvalidFQSENException for #2222
            // Just give up on analyzing uses of the class "OCI-Lob" and anything similar - It's invalid because of the hyphen.
        }
    }

    /**
     * Remove reflection classes for a specific extension.
     * This is used when loading stubs for an extension that's already loaded,
     * so the stub classes can replace the reflection classes.
     */
    public function flushReflectionClassesForExtension(string $extension_name): void
    {
        $extension_name_lower = \strtolower($extension_name);
        $fqsens_to_remove = [];

        foreach ($this->fqsen_class_map_reflection as $fqsen => $reflection_class) {
            if (\strtolower($reflection_class->getExtensionName() ?: '') === $extension_name_lower) {
                $fqsens_to_remove[] = $fqsen;
            }
        }

        foreach ($fqsens_to_remove as $fqsen) {
            $this->fqsen_class_map_reflection->offsetUnset($fqsen);
        }
    }

    /**
     * Remove a specific reflection class by its fully-qualified name.
     * This is used when a stub provides template annotations for a class
     * that isn't part of the extension being flushed.
     *
     * Silently ignores invalid FQSEN strings.
     */
    public function flushReflectionClassByName(string $fqsen_string): void
    {
        try {
            $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($fqsen_string);
            $this->fqsen_class_map_reflection->offsetUnset($fqsen);
        } catch (\Exception) {
            // Ignore if FQSEN is invalid (can throw InvalidArgumentException or FQSENException)
        }
    }

    /**
     * Call this to record the existence of a class_alias in the global scope.
     * After parse phase is complete (And daemonize has split off a new process),
     * call resolveClassAliases() to create FQSEN entries.
     *
     * @param FullyQualifiedClassName $original
     *  an existing class to alias to
     *
     * @param FullyQualifiedClassName $alias
     *  a name to alias $original to
     */
    public function addClassAlias(
        FullyQualifiedClassName $original,
        FullyQualifiedClassName $alias,
        Context $context,
        int $lineno
    ): void {
        if (!$this->fqsen_alias_map->offsetExists($original)) {
            $this->fqsen_alias_map->offsetSet($original, new Set());
        }
        $alias_record = new ClassAliasRecord($alias, $context, $lineno);
        $this->fqsen_alias_map->offsetGet($original)->offsetSet($alias_record);
        $this->direct_child_class_index = null;

        if ($this->undo_tracker) {
            // TODO: Track a count of aliases instead? This doesn't work in daemon mode if multiple files add the same alias to the same class.
            // TODO: Allow .phan/config.php to specify aliases or precedences for aliases?
            /** @suppress PhanPluginUnknownObjectMethodCall TODO: Infer types from ArrayAccess->offsetGet in UnionTypeVisitor->visitDim() */
            $this->undo_tracker->recordUndo(static function (CodeBase $inner) use ($original, $alias_record): void {
                $fqsen_alias_map = $inner->fqsen_alias_map[$original] ?? null;
                if ($fqsen_alias_map) {
                    $fqsen_alias_map->offsetUnset($alias_record);
                    if ($fqsen_alias_map->count() === 0) {
                        unset($inner->fqsen_alias_map[$original]);
                    }
                }
                $inner->direct_child_class_index = null;
            });
        }
    }

    /**
     * Registers a class alias that a plugin derived from the project (e.g. the facade aliases of a Laravel application),
     * as if `class_alias($original, $alias)` was called in the global scope.
     *
     * Call this from BeforeAnalyzeCapability::beforeAnalyze() (after parsing, before classes are hydrated).
     * The alias is created by resolveClassAliases() whether or not `enable_class_alias_support` is set,
     * if $original exists then and $alias is not a declared class; otherwise it is skipped without an issue.
     * Unlike addClassAlias(), this is not undone when a file is parsed again (daemon mode, language server),
     * since it does not come from a parsed file: the alias is created for each analysis in which it is valid.
     */
    public function addClassAliasFromPlugin(
        FullyQualifiedClassName $original,
        FullyQualifiedClassName $alias,
        Context $context,
        int $lineno
    ): void {
        if (!$this->fqsen_alias_map->offsetExists($original)) {
            $this->fqsen_alias_map->offsetSet($original, new Set());
        }
        $this->fqsen_alias_map->offsetGet($original)->offsetSet(new ClassAliasRecord($alias, $context, $lineno, true));
        $this->direct_child_class_index = null;
        $this->has_plugin_class_aliases = true;
    }

    /**
     * @return bool true if a plugin registered a class alias with addClassAliasFromPlugin()
     */
    public function hasPluginClassAliases(): bool
    {
        return $this->has_plugin_class_aliases;
    }

    /**
     * Records a class_alias() call with literal arguments in the global scope that was not read
     * because `enable_class_alias_support` is false, so that issues about the undeclared alias can suggest that setting.
     */
    public function recordIgnoredClassAlias(FullyQualifiedClassName $original, FullyQualifiedClassName $alias, Context $context, int $lineno): void
    {
        $key = \strtolower($alias->__toString());
        $file = $context->getFile();
        if (isset($this->ignored_class_alias_locations[$key][$file])) {
            // Keep the first call in each file.
            return;
        }
        $this->ignored_class_alias_locations[$key][$file] = [$original, "$file:$lineno"];
        if ($this->undo_tracker) {
            // In daemon mode and the language server, forget this file's call when the file changes or is removed,
            // and keep the calls in other files.
            $this->undo_tracker->recordUndo(static function (CodeBase $inner) use ($key, $file): void {
                unset($inner->ignored_class_alias_locations[$key][$file]);
                if (\count($inner->ignored_class_alias_locations[$key] ?? []) === 0) {
                    unset($inner->ignored_class_alias_locations[$key]);
                }
            });
        }
    }

    /**
     * Returns the location of a class_alias() call that would create $alias if `enable_class_alias_support` was true, or null.
     *
     * Only a call whose original class exists (directly, or as the alias of another such call) is returned:
     * enable_class_alias_support does not create an alias of a class that doesn't exist.
     */
    public function getIgnoredClassAliasLocation(FullyQualifiedClassName $alias): ?string
    {
        if (\count($this->ignored_class_alias_locations) === 0) {
            return null;
        }
        return $this->findIgnoredClassAliasLocation(\strtolower($alias->__toString()), []);
    }

    /**
     * @param array<string,true> $visited the aliases already being resolved (to stop at cycles)
     */
    private function findIgnoredClassAliasLocation(string $key, array $visited): ?string
    {
        $calls = $this->ignored_class_alias_locations[$key] ?? null;
        if (!$calls || isset($visited[$key]) || \count($visited) >= 10) {
            return null;
        }
        $visited[$key] = true;
        \ksort($calls, \SORT_STRING);
        foreach ($calls as [$original, $location]) {
            if ($this->hasClassWithFQSEN($original) ||
                $this->findIgnoredClassAliasLocation(\strtolower($original->__toString()), $visited) !== null) {
                return $location;
            }
        }
        return null;
    }

    /**
     * Records that the parse phase saw a write to the static property $name through the class $class_fqsen in $file.
     *
     * @param ?FullyQualifiedClassName $class_fqsen null if the class cannot be determined in the parse phase
     * @param ?string $name null if the name is not a literal (the caller does not pass null for both)
     */
    public function recordStaticPropertyWrite(?FullyQualifiedClassName $class_fqsen, ?string $name, string $file): void
    {
        $name ??= '';
        $class_key = $class_fqsen ? $class_fqsen->__toString() : '';
        if (\array_key_exists($file, $this->static_property_writes[$name][$class_key] ?? [])) {
            return;
        }
        $this->static_property_writes[$name][$class_key][$file] = $class_fqsen;
        if ($this->undo_tracker) {
            // In daemon mode and the language server, forget this file's writes when the file changes or is removed.
            $this->undo_tracker->recordUndo(static function (CodeBase $inner) use ($name, $class_key, $file): void {
                unset($inner->static_property_writes[$name][$class_key][$file]);
                if (\count($inner->static_property_writes[$name][$class_key] ?? []) === 0) {
                    unset($inner->static_property_writes[$name][$class_key]);
                    if (\count($inner->static_property_writes[$name] ?? []) === 0) {
                        unset($inner->static_property_writes[$name]);
                    }
                }
            });
        }
    }

    /**
     * Returns true if the parse phase saw a write to a static property named $name (or whose name is not a literal)
     * through $class_fqsen, a subclass, a parent class or trait, a class that uses $class_fqsen if it is a trait,
     * or a class that it could not determine (see recordStaticPropertyWrite()).
     *
     * (Not found: a write in a trait to a property that a parent class of a class using the trait declares.
     * That would need the classes that use each trait.)
     *
     * Before all files are parsed, this returns true: the writes in the files not parsed yet are not recorded.
     */
    public function hasStaticPropertyWrite(FullyQualifiedClassName $class_fqsen, string $name): bool
    {
        if (!$this->should_hydrate_requested_elements) {
            // Still parsing (e.g. `define(C::$p['k'], ...)` resolves the type of C::$p in the parse phase)
            return true;
        }
        $class_key = $class_fqsen->__toString();
        $ancestor_keys = null;
        foreach ([$name, ''] as $key) {
            $writes = $this->static_property_writes[$key] ?? null;
            if (!$writes) {
                continue;
            }
            if (isset($writes[$class_key]) || isset($writes[''])) {
                // Through the class itself, or through a class that is not known
                return true;
            }
            // Through a parent class or a trait
            $ancestor_keys ??= $this->getClassAndAncestorKeys($class_fqsen);
            foreach ($ancestor_keys as $ancestor_key => $_) {
                if (isset($writes[$ancestor_key])) {
                    return true;
                }
            }
            // Through a subclass, or a class that uses the trait
            foreach ($writes as $files) {
                $written_fqsen = \reset($files);
                if ($written_fqsen && isset($this->getClassAndAncestorKeys($written_fqsen)[$class_key])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Returns the FQSEN strings of the class $fqsen, its parent classes, the traits that they use,
     * and the classes that those traits require with (at)phan-require-extends (what Type::asExpandedTypes() includes, without interfaces).
     * A class alias is resolved to its class. A class that is not loaded is included, without its ancestors.
     *
     * This does not hydrate any class: it is called while the default type of a property is resolved,
     * and a class hydrated then would copy that property without its type.
     *
     * @return array<string,true>
     */
    private function getClassAndAncestorKeys(FullyQualifiedClassName $fqsen): array
    {
        $keys = [];
        $pending = [$fqsen];
        while ($pending) {
            $fqsen = \array_pop($pending);
            // (Not hasClassWithFQSEN(), which loads internal classes from reflection: they do not declare the properties of the project)
            if (!$this->hasLoadedClassWithFQSEN($fqsen)) {
                $keys[$fqsen->__toString()] = true;
                continue;
            }
            $class = $this->getClassByFQSENWithoutHydrating($fqsen);
            $key = $class->getFQSEN()->__toString();
            if (isset($keys[$key])) {
                continue;
            }
            $keys[$key] = true;
            if ($class->hasParentType()) {
                $pending[] = $class->getParentClassFQSEN();
            }
            foreach ($class->getTraitFQSENList() as $trait_fqsen) {
                $pending[] = $trait_fqsen;
            }
            if ($class->isTrait()) {
                foreach ($class->getRequiredExtendsFQSENList() as $required_fqsen) {
                    $pending[] = $required_fqsen;
                }
            }
        }
        return $keys;
    }

    /**
     * Resolve the aliases of class FQSENs to other class FQSENs.
     *
     * This is called after all calls to class_alias are parsed and all class definitions are parsed
     */
    public function resolveClassAliases(): void
    {
        if ($this->undo_tracker) {
            throw new AssertionError('should only call this after daemon mode is finished');
        }
        // loop through fqsen_alias_map and add entries to fqsen_class_map.
        foreach ($this->fqsen_alias_map as $original_fqsen => $alias_set) {
            $this->resolveClassAliasesForAliasSet($original_fqsen, $alias_set);
        }
    }

    private function resolveClassAliasesForAliasSet(FullyQualifiedClassName $original_fqsen, Set $alias_set): void
    {
        if (!$this->hasClassWithFQSEN($original_fqsen)) {
            // The original class does not exist.
            // Emit issues at the point of every single class_alias call with that original class.
            foreach ($alias_set as $alias_record) {
                if (!($alias_record instanceof ClassAliasRecord)) {
                    throw new AssertionError("Expected instances of ClassAliasRecord in alias_set");
                }
                if ($alias_record->is_from_plugin) {
                    // (e.g. the class was removed since the plugin registered the alias, in daemon mode or the language server)
                    continue;
                }
                $suggestion = IssueFixSuggester::suggestSimilarClass($this, $alias_record->context, $original_fqsen);

                Issue::maybeEmitWithParameters(
                    $this,
                    $alias_record->context,
                    Issue::UndeclaredClassAliasOriginal,
                    $alias_record->lineno,
                    [$original_fqsen, $alias_record->alias_fqsen],
                    $suggestion
                );
            }
            return;
        }
        // The original class exists. Attempt to create aliases of the original class.
        // Don't hydrate yet, though, because the referenced class could itself
        // inherit from an alias, and not all of the aliases are loaded yet.
        $class = $this->getClassByFQSENWithoutHydrating($original_fqsen);
        foreach ($alias_set as $alias_record) {
            if (!($alias_record instanceof ClassAliasRecord)) {
                throw new AssertionError("Expected instances of ClassAliasRecord in alias_set");
            }
            $alias_fqsen = $alias_record->alias_fqsen;
            // Don't do anything if there is a real class, or if an earlier class_alias created an alias.
            if ($this->hasClassWithFQSEN($alias_fqsen)) {
                if ($alias_record->is_from_plugin) {
                    // A class with that name exists (now): it is used instead
                    continue;
                }
                // Emit a different issue type to make filtering out false positives easier.
                $clazz = $this->getClassByFQSENWithoutHydrating($alias_fqsen);
                Issue::maybeEmit(
                    $this,
                    $alias_record->context,
                    Issue::RedefineClassAlias,
                    $alias_record->lineno,
                    $alias_fqsen,
                    $alias_record->context->getFile(),
                    $alias_record->lineno,
                    $clazz->getFQSEN(),
                    $clazz->getFileRef()->getFile(),
                    $clazz->getFileRef()->getLineNumberStart()
                );
            } else {
                $this->recordClassFQSEN($alias_fqsen);
                $this->fqsen_class_map->offsetSet($alias_fqsen, $class);
                $this->direct_child_class_index = null;
            }
        }
    }

    /**
     * @return bool
     * True if a Clazz with the given FQSEN exists
     */
    public function hasClassWithFQSEN(
        FullyQualifiedClassName $fqsen
    ): bool {
        if ($this->fqsen_class_map->offsetExists($fqsen)) {
            return true;
        }
        return $this->lazyLoadPHPInternalClassWithFQSEN($fqsen);
    }

    /**
     * Returns true if the class $fqsen is declared or already loaded. Unlike hasClassWithFQSEN(), this does not load an
     * internal class from reflection.
     */
    public function hasLoadedClassWithFQSEN(FullyQualifiedClassName $fqsen): bool
    {
        return $this->fqsen_class_map->offsetExists($fqsen);
    }

    /**
     * Calls $callback with the internal class $fqsen when that class is loaded from reflection on its first use.
     * It is never called if nothing uses the class, or if the class is already loaded (see hasLoadedClassWithFQSEN()).
     *
     * Analysis::loadMethodPlugins() configures the methods of internal classes that plugins know about this way
     * instead of loading the classes (and the ancestors they are hydrated with) in every run.
     *
     * @param Closure(Clazz):void $callback
     */
    public function whenInternalClassIsLoaded(FullyQualifiedClassName $fqsen, Closure $callback): void
    {
        if ($this->fqsen_class_map_reflection->offsetExists($fqsen)) {
            $this->class_load_callbacks[$fqsen->__toString()][] = $callback;
        }
    }

    /**
     * @return bool
     * True if a Clazz with the given FQSEN was created
     */
    private function lazyLoadPHPInternalClassWithFQSEN(
        FullyQualifiedClassName $fqsen
    ): bool {
        if ($this->fqsen_class_map_reflection->offsetExists($fqsen)) {
            $reflection_class = $this->fqsen_class_map_reflection->offsetGet($fqsen);
            $this->loadPHPInternalClassWithFQSEN($fqsen, $reflection_class);
            return true;
        }
        return false;
    }

    private function loadPHPInternalClassWithFQSEN(
        FullyQualifiedClassName $fqsen,
        ReflectionClass $reflection_class
    ): void {
        // Check if a stub class already exists for this FQSEN.
        // If it does, prefer the stub (which may have template annotations) over reflection.
        if ($this->fqsen_class_map->offsetExists($fqsen)) {
            // Stub already loaded - keep it and just mark it as internal
            $stub_class = $this->fqsen_class_map->offsetGet($fqsen);
            $this->fqsen_class_map_internal->offsetSet($fqsen, $stub_class);
            $this->fqsen_class_map_reflection->offsetUnset($fqsen);
            return;
        }

        $class = Clazz::fromReflectionClass($this, $reflection_class);
        $this->fqsen_class_map->offsetSet($fqsen, $class);
        $this->fqsen_class_map_internal->offsetSet($fqsen, $class);
        $this->fqsen_class_map_reflection->offsetUnset($fqsen);
        if ($this->class_load_callbacks) {
            foreach ($this->class_load_callbacks[$fqsen->__toString()] ?? [] as $callback) {
                $callback($class);
            }
        }
        ConfigPluginSet::instance()->handleLazyLoadInternalClass($this, $class);
    }

    /**
     * @param FullyQualifiedClassName $fqsen
     * The FQSEN of a class to get
     *
     * @return Clazz
     * A class with the given FQSEN.
     *
     * If the parse phase has been completed, this will hydrate the returned class.
     */
    public function getClassByFQSEN(
        FullyQualifiedClassName $fqsen
    ): Clazz {
        $clazz = $this->fqsen_class_map->offsetGet($fqsen);

        // This is an optimization that saves us a few minutes
        // on very large code bases.
        //
        // Instead of 'hydrating' all classes (expanding their
        // types and importing parent methods, properties, etc.)
        // all in one go, we just do it on the fly as they're
        // requested. When running as multiple processes this
        // lets us avoid a significant amount of hydration per
        // process.
        if ($this->should_hydrate_requested_elements) {
            $clazz->hydrate($this);
        }

        return $clazz;
    }

    /**
     * @param FullyQualifiedClassName $fqsen
     * The FQSEN of a class to get
     *
     * @return Clazz
     * A class with the given FQSEN (without hydrating the class)
     */
    public function getClassByFQSENWithoutHydrating(
        FullyQualifiedClassName $fqsen
    ): Clazz {
        return $this->fqsen_class_map->offsetGet($fqsen);
    }

    /**
     * @return int the number of classes, including the internal classes that were loaded so far
     * (for PHAN_VERIFY_SKIPPED_CHECKS=1, see Analysis\EmitOnlyChecks)
     */
    public function getLoadedClassCount(): int
    {
        return \count($this->fqsen_class_map);
    }

    /**
     * @param FullyQualifiedClassName $original
     * The FQSEN of class to get aliases of
     *
     * @return ClassAliasRecord[]
     * A list of all aliases of $original (and their definitions)
     */
    public function getClassAliasesByFQSEN(
        FullyQualifiedClassName $original
    ): array {
        if ($this->fqsen_alias_map->offsetExists($original)) {
            return $this->fqsen_alias_map->offsetGet($original)->toArray();
        }

        return [];
    }


    /**
     * @return Map<FullyQualifiedClassName,Clazz>
     * A map from FQSENs to classes which are internal.
     */
    public function getUserDefinedClassMap(): Map
    {
        return $this->fqsen_class_map_user_defined;
    }

    /**
     * @return Map<FullyQualifiedClassName,Clazz>
     * A list of all classes which are internal.
     */
    public function getInternalClassMap(): Map
    {
        if ($this->fqsen_class_map_reflection->count() > 0) {
            $fqsen_class_map_reflection = $this->fqsen_class_map_reflection;
            // Free up memory used by old class map. Prevent it from being freed before we can load it manually.
            $this->fqsen_class_map_reflection = new Map();
            foreach ($fqsen_class_map_reflection as $fqsen => $reflection_class) {
                $this->loadPHPInternalClassWithFQSEN($fqsen, $reflection_class);
            }
        }
        // TODO: Resolve internal classes and optimize the implementation.
        return $this->fqsen_class_map_internal;
    }

    /**
     * @param Method $method
     * A method to add to the code base
     */
    public function addMethod(Method $method): void
    {
        $method->setEagerOrdinal($this->nextEagerOrdinal());
        // Add the method to the map
        $this->getClassMapByFQSEN(
            $method->getFQSEN()
        )->addMethod($method);

        $this->method_set->offsetSet($method);

        // Record the class map keys of methods whose doc comment has a parameter marked (at)phan-mandatory-param
        // or declares (at)throws types (the facts that the ancestor walks in FunctionTrait::addParamToScopeOfFunctionOrMethod()
        // and ThrowsTypesAnalyzer look for). Every method found by looking up a class map was added here,
        // and the doc comment of a method is not replaced once it is added.
        $comment = $method->getComment();
        if ($comment !== null) {
            $has_mandatory_param = $comment->hasParameterMarkedMandatoryInPHPDoc();
            $has_throws = !$comment->getThrowsUnionType()->isEmpty();
            if ($has_mandatory_param || $has_throws) {
                $key = \strtolower($method->getFQSEN()->getNameWithAlternateId());
                if ($has_mandatory_param) {
                    $this->method_keys_with_mandatory_phpdoc_param[$key] = true;
                }
                if ($has_throws) {
                    $this->method_keys_with_throws[$key] = true;
                }
            }
        }

        // If we're doing dead code detection(or something else) and this is a
        // method, map the name to the FQSEN so we can do hail-
        // mary references.
        if (Config::get_track_references()) {
            if (!isset($this->name_method_map[$method->getFQSEN()->getNameWithAlternateId()])) {
                $this->name_method_map[$method->getFQSEN()->getNameWithAlternateId()] = new Set();
            }
            $this->name_method_map[$method->getFQSEN()->getNameWithAlternateId()]->offsetSet($method);
        }
        if ($this->undo_tracker) {
            // The addClass's recordUndo should remove the class map. Only need to remove it from method_set
            $this->undo_tracker->recordUndo(static function (CodeBase $inner) use ($method): void {
                unset($inner->method_set[$method]);
            });
        }
    }

    /**
     * @return bool
     * True if an element with the given FQSEN exists
     */
    public function hasMethodWithFQSEN(
        FullyQualifiedMethodName $fqsen
    ): bool {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen->getFullyQualifiedClassName()
        )->hasMethodWithName(
            $fqsen->getNameWithAlternateId()
        );
    }

    /**
     * @param FullyQualifiedMethodName $fqsen
     * The FQSEN of a method to get
     *
     * @return Method
     * A method with the given FQSEN
     */
    public function getMethodByFQSEN(
        FullyQualifiedMethodName $fqsen
    ): Method {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen->getFullyQualifiedClassName()
        )->getMethodByName(
            $fqsen->getNameWithAlternateId()
        );
    }

    /**
     * Equivalent to hasMethodWithFQSEN() followed by getMethodByFQSEN()
     * for the method named $lowercase_name (with alternate id 0) in the class $fqsen,
     * without creating the method FQSEN.
     *
     * @param string $lowercase_name the lowercase name of the method
     * @return ?Method the method, or null if the class has no method with that name.
     */
    public function getMethodByClassAndLowercaseName(
        FullyQualifiedClassName $fqsen,
        string $lowercase_name
    ): ?Method {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen
        )->getMethodByLowercaseName($lowercase_name);
    }

    /**
     * @return array<string,Method>
     * The set of methods associated with the given class
     */
    public function getMethodMapByFullyQualifiedClassName(
        FullyQualifiedClassName $fqsen
    ): array {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen
        )->getMethodMap();
    }

    /**
     * Returns the entry of the method named $lowercase_name (with alternate id 0) in the class $fqsen, if any.
     *
     * An entry is a Method, or an InheritedMethodLink for an inherited method whose copy is created on the first lookup
     * by name (lazy_inherited_methods, see Analysis\LazyInheritedMethods); this accessor never creates those copies.
     *
     * @param string $lowercase_name the lowercase name of the method
     * @internal
     */
    public function getMethodEntryByClassAndLowercaseName(
        FullyQualifiedClassName $fqsen,
        string $lowercase_name
    ): Method|InheritedMethodLink|null {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen
        )->entry($lowercase_name);
    }

    /**
     * Returns the entries of the methods of the class $fqsen, by lowercase name (including any alternate id suffix).
     *
     * An entry is a Method, or an InheritedMethodLink for an inherited method whose copy is created on the first lookup
     * by name (lazy_inherited_methods, see Analysis\LazyInheritedMethods); this accessor never creates those copies.
     *
     * @return array<string,Method|InheritedMethodLink>
     * @internal
     */
    public function getMethodEntryMapByFullyQualifiedClassName(
        FullyQualifiedClassName $fqsen
    ): array {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen
        )->getMethodEntryMap();
    }

    /**
     * @return Set<Method>
     * A set of all known methods with the given name
     */
    public function getMethodSetByName(string $name): Set
    {
        if (!Config::get_track_references()) {
            throw new AssertionError(
                __METHOD__ . ' can only be called when dead code '
                . ' detection (or force_tracking_references) is enabled.'
            );
        }

        return $this->name_method_map[$name] ?? new Set();
    }

    /**
     * @return Set<Func|Method>
     * The set of all methods and functions
     *
     * This is slow and should be used only for debugging.
     */
    private function getFunctionAndMethodSet(): Set
    {
        $set = clone($this->getMethodSetForPublicApi('export'));
        foreach ($this->fqsen_func_map as $value) {
            // @phan-suppress-next-line PhanTypeMismatchArgumentInternal deliberately adding different class instances to an existing set
            $set->offsetSet($value);
        }
        return $set;
    }

    /**
     * @return Set<Method>
     * The set of all methods that Phan is tracking.
     */
    public function getMethodSet(): Set
    {
        return $this->getMethodSetForPublicApi('method_set');
    }

    /**
     * The set of all methods for the public APIs that return or iterate over all methods.
     *
     * With lazy_inherited_methods, this first creates the copies of all lazily inherited methods
     * (in the order in which they would have been added), and returns the methods in the order in which
     * they were (or would have been) added to the code base, as without that option.
     *
     * @param string $caller the API (for the counter lazy_materialize_all_<caller>)
     * @return Set<Method>
     */
    private function getMethodSetForPublicApi(string $caller): Set
    {
        $lazy = $this->lazy_inherited;
        if ($lazy === null) {
            return $this->method_set;
        }
        return $lazy->getMethodSetInEagerOrder($this->method_set, $caller, function (Set $sorted_set): void {
            $this->method_set = $sorted_set;
        });
    }

    /**
     * Adds a copy of an inherited method that was created lazily to the set of methods
     * (CodeBase::addMethod() without the other bookkeeping: the copy already has its slot and its rank)
     * @internal
     */
    public function addMethodToMethodSet(Method $method): void
    {
        $this->method_set->offsetSet($method);
    }

    /**
     * Returns the next sequence number for the lazy entries of inherited methods (see LazyInheritedMethods).
     * @internal
     */
    public function nextLazySeq(): int
    {
        return ++self::$lazy_seq;
    }

    /**
     * Returns the class map of the class $fqsen (created if it does not exist yet), for LazyInheritedMethods.
     * @internal
     */
    public function getClassMapForLazyInheritance(FullyQualifiedClassName $fqsen): ClassMap
    {
        return $this->getClassMapByFullyQualifiedClassName($fqsen);
    }

    /**
     * Returns the next rank in the order in which methods are added to this code base
     * (addMethod() records it on the method, see Method::getEagerOrdinal()).
     * A later change that creates inherited method copies lazily uses it to process those copies
     * in the order in which they would have been added.
     * @internal
     */
    public function nextEagerOrdinal(): int
    {
        return ++$this->eager_ordinal;
    }

    /**
     * Returns the set of all methods that Phan is tracking, without the lazy entries of inherited methods.
     *
     * This is the same set as getMethodSet() today. A later change adds lazy entries for inherited methods,
     * which are never in this set; getMethodSet() will then create their copies first. Phan's own passes over
     * all methods use this so that they do not create those copies.
     *
     * @return Set<Method>
     * @internal
     */
    public function getMethodSetWithoutLazyEntries(): Set
    {
        return $this->method_set;
    }

    /**
     * Returns the number of lazy entries of inherited methods in all class maps (0 unless lazy_inherited_methods is enabled).
     *
     * @internal
     */
    public function getLazyEntryCount(): int
    {
        return $this->lazy_inherited?->getLazyEntryCount() ?? 0;
    }

    /**
     * @return array<string,list<FullyQualifiedClassName>>
     * For each class, interface or trait (by FQSEN string; internal ones such as `\ArrayObject` can be keys),
     * the user-defined classes that directly extend, implement, use or `@mixin` it.
     * The index is built once, and again after a class or a class alias is added or removed.
     */
    public function getDirectChildClassIndex(): array
    {
        return $this->direct_child_class_index ??= $this->computeDirectChildClassIndex();
    }

    /**
     * @return array<string,list<FullyQualifiedClassName>>
     * @see getDirectChildClassIndex()
     */
    private function computeDirectChildClassIndex(): array
    {
        $index = [];
        // Iterate over a shallow clone: the index can be built during another iteration over this map
        // (e.g. in Analysis::analyzeClasses()), which shares the map's iteration pointer.
        foreach (clone($this->fqsen_class_map_user_defined) as $class) {
            $fqsen = $class->getFQSEN();
            if ($class->hasParentType()) {
                $index[$this->canonicalClassFQSENString($class->getParentClassFQSEN())][] = $fqsen;
            }
            foreach ($class->getInterfaceFQSENList() as $interface_fqsen) {
                $index[$this->canonicalClassFQSENString($interface_fqsen)][] = $fqsen;
            }
            foreach ($class->getTraitFQSENList() as $trait_fqsen) {
                $index[$this->canonicalClassFQSENString($trait_fqsen)][] = $fqsen;
            }
            foreach ($class->getMixinTypes() as $mixin_type) {
                try {
                    $index[$this->canonicalClassFQSENString(FullyQualifiedClassName::fromType($mixin_type))][] = $fqsen;
                } catch (\Exception) {
                    // An invalid @mixin type; Clazz::importMixin() reports it.
                }
            }
        }
        return $index;
    }

    /**
     * The FQSEN string of the class that $fqsen names once class aliases are resolved (`class_alias()` maps the alias FQSEN
     * to the original class), or $fqsen itself if it names no class in the code base (yet).
     * Does not load internal classes: an alias of an internal class is not resolved.
     */
    private function canonicalClassFQSENString(FullyQualifiedClassName $fqsen): string
    {
        if ($this->fqsen_class_map->offsetExists($fqsen)) {
            return $this->fqsen_class_map->offsetGet($fqsen)->getFQSEN()->__toString();
        }
        return $fqsen->__toString();
    }

    /**
     * Returns the methods whose defining FQSEN or real defining FQSEN is $fqsen: the method itself, if it exists,
     * and the copies of it that the classes extending, implementing, using or mixing in its class inherited
     * (recursively) without overriding it.
     *
     * This is what getMethodsMapGroupedByDefiningFQSEN()->offsetGet($fqsen) contains, found by walking the descendants
     * of the method's class instead of the whole method set, which large projects dominate with inherited copies.
     *
     * With lazy_inherited_methods, copies that were not created yet are not returned: $passed_lazy_entry is set to true
     * if there are any (they get the plugin closures attached to the returned methods when they are created,
     * see Analysis\LazyInheritedMethods::replayOps()).
     *
     * @param array<string,list<FullyQualifiedClassName>> $child_class_index the result of getDirectChildClassIndex()
     * @param bool $passed_lazy_entry set to true if a copy of the method was not created yet
     * @return list<Method>
     */
    public function getMethodsInheritedFrom(FullyQualifiedMethodName $fqsen, array $child_class_index, bool &$passed_lazy_entry = false): array
    {
        $passed_lazy_entry = false;
        $fqsen_string = $fqsen->__toString();
        $result = [];
        // The names a copy of the method can have in each class: the method's name, plus the aliases given to it with
        // `use T { m as n; }` in a class on the way down, which that class's subclasses inherit under the alias.
        /** @var array<string,array<string,true>> $names_seen the names already checked for each visited class */
        $names_seen = [];
        // Classes to visit, with the names to check there (two stacks, popped together).
        $class_queue = [$fqsen->getFullyQualifiedClassName()];
        $names_queue = [[$fqsen->getName() => true]];
        while ($class_queue) {
            $class_fqsen = \array_pop($class_queue);
            $names = \array_pop($names_queue);
            $class = $this->hasClassWithFQSEN($class_fqsen) ? $this->getClassByFQSEN($class_fqsen) : null;
            // A class alias names the original class: visit it (and look its subclasses up) under its own FQSEN.
            if ($class) {
                $class_fqsen = $class->getFQSEN();
            }
            $class_fqsen_string = $class_fqsen->__toString();
            $new_names = \array_diff_key($names, $names_seen[$class_fqsen_string] ?? []);
            if (!$new_names) {
                continue;
            }
            $names_seen[$class_fqsen_string] = ($names_seen[$class_fqsen_string] ?? []) + $new_names;
            if ($class) {
                if ($class->getTraitFQSENList() || $class->getMixinTypes()) {
                    // A method of a trait may have been given another name here (`use T { m as n; }`), so check every method.
                    // (A lazily inherited copy keeps the name of the method it was cloned from, so only the names being
                    // checked can match one: resolving every lazy entry of the class would cost too much here.)
                    $lowercase_names = \array_change_key_case($names);
                    foreach ($this->getMethodEntryMapByFullyQualifiedClassName($class_fqsen) as $lowercase_name => $method) {
                        if ($method instanceof InheritedMethodLink) {
                            if (isset($lowercase_names[$lowercase_name])) {
                                if (self::isMethodDefinedBy($method->registry->templateOf($method, (string)$lowercase_name), $fqsen_string)) {
                                    $passed_lazy_entry = true;
                                }
                            }
                            continue;
                        }
                        if (self::isMethodDefinedBy($method, $fqsen_string)) {
                            $result[] = $method;
                            $name = $method->getFQSEN()->getName();
                            $names[$name] = true;
                            $lowercase_names[\strtolower($name)] = true;
                        }
                    }
                } else {
                    foreach ($new_names as $name => $_) {
                        $lowercase_name = \strtolower((string)$name);
                        $method = $this->getMethodEntryByClassAndLowercaseName($class_fqsen, $lowercase_name);
                        if ($method instanceof InheritedMethodLink) {
                            if (self::isMethodDefinedBy($method->registry->templateOf($method, $lowercase_name), $fqsen_string)) {
                                $passed_lazy_entry = true;
                            }
                            continue;
                        }
                        if ($method && self::isMethodDefinedBy($method, $fqsen_string)) {
                            $result[] = $method;
                        }
                    }
                }
            }
            foreach ($child_class_index[$class_fqsen_string] ?? [] as $child_fqsen) {
                $class_queue[] = $child_fqsen;
                $names_queue[] = $names;
            }
        }
        return $result;
    }

    /**
     * Whether $method is a copy of a method of another class (its defining FQSEN names that method, and Clazz::addMethod()
     * recorded the method it was cloned from) that still has the parameter list and comment of that method, so that
     * anything computed from them for the defining method (e.g. the parameters that accept callables) holds for the copy.
     * Copies whose types were specialized by template substitution (`@extends Base<callable>`, see
     * Method::cloneWithTemplateParameterTypeMap()) have parameters and a comment of their own and are not such copies.
     */
    public function isInheritedCopyWithSameSignature(Method $method): bool
    {
        return $method->getCloneSource() !== null
            && !$method->isTemplateSpecialized()
            && $method->getDefiningFQSEN() !== $method->getFQSEN();
    }

    private static function isMethodDefinedBy(Method $method, string $fqsen_string): bool
    {
        return $method->getDefiningFQSEN()->__toString() === $fqsen_string
            || $method->getRealDefiningFQSEN()->__toString() === $fqsen_string;
    }

    /**
     * @return Map<FullyQualifiedMethodName,ArrayObject<Method>>
     */
    public function getMethodsMapGroupedByDefiningFQSEN(): Map
    {
        $methods_by_defining_fqsen = new Map();
        '@phan-var Map<FullyQualifiedMethodName,ArrayObject<Method>> $methods_by_defining_fqsen';
        foreach ($this->getMethodSetForPublicApi('grouped') as $method) {
            $defining_fqsen = $method->getDefiningFQSEN();
            $real_defining_fqsen = $method->getRealDefiningFQSEN();
            // Older php versions have issues with ?? on SplObjectStorage
            if ($methods_by_defining_fqsen->offsetExists($defining_fqsen)) {
                $methods_by_defining_fqsen->offsetGet($defining_fqsen)->append($method);
            } else {
                $methods_by_defining_fqsen->offsetSet($defining_fqsen, new ArrayObject([$method]));
            }
            if ($real_defining_fqsen !== $defining_fqsen) {
                if ($methods_by_defining_fqsen->offsetExists($real_defining_fqsen)) {
                    $methods_by_defining_fqsen->offsetGet($real_defining_fqsen)->append($method);
                } else {
                    $methods_by_defining_fqsen->offsetSet($real_defining_fqsen, new ArrayObject([$method]));
                }
            }
        }
        return $methods_by_defining_fqsen;
    }

    /**
     * @return array<string,array<string,string>>
     * A human readable encoding of $this->func_and_method_set [string $function_or_method_name => [int|string $pos => string $spec]]
     * Excludes internal functions and methods.
     *
     * This can be used for debugging Phan's inference
     */
    public function exportFunctionAndMethodSet(): array
    {
        $result = [];
        foreach ($this->getFunctionAndMethodSet() as $function_or_method) {
            if ($function_or_method->isPHPInternal()) {
                continue;
            }
            $fqsen = $function_or_method->getFQSEN();
            $function_or_method_name = (string)$fqsen;
            $signature = [(string)$function_or_method->getUnionType()];
            foreach ($function_or_method->getParameterList() as $param) {
                $name = $param->getName();
                $param_type = (string)$param->getUnionType();
                if ($param->isVariadic()) {
                    $name = '...' . $name;
                }
                if ($param->isPassByReference()) {
                    $name = '&' . $name;
                }
                if ($param->isOptional()) {
                    $name .= '=';
                }
                $signature[$name] = $param_type;
            }
            $result[$function_or_method_name] = $signature;
        }
        \ksort($result);
        return $result;
    }

    /**
     * @param Func $function
     * A function to add to the code base
     */
    public function addFunction(Func $function): void
    {
        // Add it to the map of functions
        $this->fqsen_func_map[$function->getFQSEN()] = $function;

        if ($this->undo_tracker) {
            $this->undo_tracker->recordUndo(static function (CodeBase $inner) use ($function): void {
                Daemon::debugf("Undoing addFunction on %s\n", $function->getFQSEN());
                unset($inner->fqsen_func_map[$function->getFQSEN()]);
            });
        }
    }

    /**
     * @return bool
     * True if a global function with the given FQSEN exists
     */
    public function hasFunctionWithFQSEN(
        FullyQualifiedFunctionName $fqsen
    ): bool {
        $has_function = $this->fqsen_func_map->offsetExists($fqsen);

        if ($has_function) {
            return true;
        }

        // Make the following checks:
        //
        // 1. this is an internal function that hasn't been loaded yet.
        // 2. Unless 'ignore_undeclared_functions_with_known_signatures' is true, require that the current php binary or its extensions define this function before that.
        return $this->hasInternalFunctionWithFQSEN($fqsen);
    }

    /**
     * @param FullyQualifiedFunctionName $fqsen
     * The FQSEN of a function to get
     *
     * @return Func
     * A function with the given FQSEN
     */
    public function getFunctionByFQSEN(
        FullyQualifiedFunctionName $fqsen
    ): Func {
        return $this->fqsen_func_map[$fqsen];
    }

    /**
     * @return Map<FullyQualifiedFunctionName,Func>
     */
    public function getFunctionMap(): Map
    {
        return $this->fqsen_func_map;
    }

    /**
     * Calls $callback with the function $fqsen now if that function is declared or already loaded, and otherwise when the
     * internal function is loaded from the signature map on its first use. It is never called for a function that does not exist.
     *
     * Analysis::loadMethodPlugins() configures the functions that plugins know about this way: loading them up front created
     * a Func (plus its alternates) for the ~200 internal functions the built-in plugins mention in every run, whether or not
     * the analyzed code called any of them.
     *
     * @param Closure(Func):void $callback
     */
    public function whenFunctionIsLoaded(FullyQualifiedFunctionName $fqsen, Closure $callback): void
    {
        if ($this->fqsen_func_map->offsetExists($fqsen)) {
            $callback($this->fqsen_func_map->offsetGet($fqsen));
            return;
        }
        $this->function_load_callbacks[$fqsen->__toString()][] = $callback;
    }

    /**
     * Marks that the given internal function (canonical alternate id) has been fully loaded,
     * preventing lazy loading from signature maps.
     */
    public function markFunctionFullyLoaded(FullyQualifiedFunctionName $fqsen): void
    {
        $canonical = $fqsen->withAlternateId(0);
        unset($this->internal_function_fqsen_set[$canonical]);
    }

    /**
     * @param ClassConstant $class_constant
     * A class constant to add to the code base
     */
    public function addClassConstant(ClassConstant $class_constant): void
    {
        $this->getClassMapByFullyQualifiedClassName(
            $class_constant->getClassFQSEN()
        )->addClassConstant($class_constant);
    }

    /**
     * @return bool
     * True if an class constant with the given FQSEN exists
     */
    public function hasClassConstantWithFQSEN(
        FullyQualifiedClassConstantName $fqsen
    ): bool {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen->getFullyQualifiedClassName()
        )->hasClassConstantWithName($fqsen->getNameWithAlternateId());
    }

    /**
     * @param FullyQualifiedClassConstantName $fqsen
     * The FQSEN of a class constant to get
     *
     * @return ClassConstant
     * A class constant with the given FQSEN
     */
    public function getClassConstantByFQSEN(
        FullyQualifiedClassConstantName $fqsen
    ): ClassConstant {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen->getFullyQualifiedClassName()
        )->getClassConstantByName($fqsen->getNameWithAlternateId());
    }

    /**
     * @return ClassConstant[]
     * The set of class constants associated with the given class
     */
    public function getClassConstantMapByFullyQualifiedClassName(
        FullyQualifiedClassName $fqsen
    ): array {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen
        )->getClassConstantMap();
    }

    /**
     * @param GlobalConstant $global_constant
     * A global constant to add to the code base
     */
    public function addGlobalConstant(GlobalConstant $global_constant): void
    {
        $this->fqsen_global_constant_map[
            $global_constant->getFQSEN()
        ] = $global_constant;
        if ($this->undo_tracker) {
            $this->undo_tracker->recordUndo(static function (CodeBase $inner) use ($global_constant): void {
                Daemon::debugf("Undoing addGlobalConstant on %s\n", $global_constant->getFQSEN());
                $inner->removeGlobalConstantDeclaration($global_constant->getFQSEN(), $global_constant->getDeclarationKey());
            });
        }
    }

    /**
     * Removes a single declaration of a global constant (used to undo parsing a file in daemon mode).
     *
     * A constant declared with `define()` in several places tracks the additional declarations as alternates
     * of the first one seen. If the declaration being removed is the one in the code base,
     * an alternate declaration (from a file that was not changed) is promoted to replace it, if there is one.
     *
     * @param string $declaration_key the declaration key of the define() call (see GlobalConstant::getDeclarationKey()), or '' for a `const`
     */
    public function removeGlobalConstantDeclaration(FullyQualifiedGlobalConstantName $fqsen, string $declaration_key): void
    {
        if (!$this->fqsen_global_constant_map->offsetExists($fqsen)) {
            return;
        }
        $constant = $this->fqsen_global_constant_map[$fqsen];
        if ($constant->getDeclarationKey() !== $declaration_key) {
            $constant->removeAlternateDeclaration($declaration_key);
            return;
        }
        $replacement = $constant->promoteAlternateDeclaration();
        if ($replacement) {
            Daemon::debugf("Promoting alternate declaration of %s from %s\n", $fqsen, $replacement->getDeclarationKey());
            $this->fqsen_global_constant_map[$fqsen] = $replacement;
        } else {
            unset($this->fqsen_global_constant_map[$fqsen]);
        }
    }

    /**
     * @return bool
     * True if a a global constant with the given FQSEN exists
     */
    public function hasGlobalConstantWithFQSEN(
        FullyQualifiedGlobalConstantName $fqsen
    ): bool {
        return $this->fqsen_global_constant_map->offsetExists($fqsen);
    }

    /**
     * @param FullyQualifiedGlobalConstantName $fqsen
     * The FQSEN of a global constant to get
     *
     * @return GlobalConstant
     * A global constant with the given FQSEN
     */
    public function getGlobalConstantByFQSEN(
        FullyQualifiedGlobalConstantName $fqsen
    ): GlobalConstant {
        return $this->fqsen_global_constant_map[$fqsen];
    }

    /**
     * @return Map<FullyQualifiedGlobalConstantName,GlobalConstant>
     */
    public function getGlobalConstantMap(): Map
    {
        return $this->fqsen_global_constant_map;
    }

    /**
     * @param Property $property
     * A property to add to the code base
     */
    public function addProperty(Property $property): void
    {
        $this->getClassMapByFullyQualifiedClassName(
            $property->getClassFQSEN()
        )->addProperty($property);
    }

    /**
     * @return bool
     * True if a property with the given FQSEN exists
     */
    public function hasPropertyWithFQSEN(
        FullyQualifiedPropertyName $fqsen
    ): bool {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen->getFullyQualifiedClassName()
        )->hasPropertyWithName($fqsen->getNameWithAlternateId());
    }

    /**
     * @param FullyQualifiedPropertyName $fqsen
     * The FQSEN of a property to get
     *
     * @return Property
     * A property with the given FQSEN
     */
    public function getPropertyByFQSEN(
        FullyQualifiedPropertyName $fqsen
    ): Property {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen->getFullyQualifiedClassName()
        )->getPropertyByName($fqsen->getNameWithAlternateId());
    }

    /**
     * @return Property[]
     * The set of properties associated with the given class
     */
    public function getPropertyMapByFullyQualifiedClassName(
        FullyQualifiedClassName $fqsen
    ): array {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen
        )->getPropertyMap();
    }

    /**
     * @param FullyQualifiedClassElement $fqsen
     * The FQSEN of a class element
     *
     * @return ClassMap
     * Get the class map for the class of the given class element's fqsen.
     */
    private function getClassMapByFQSEN(
        FullyQualifiedClassElement $fqsen
    ): ClassMap {
        return $this->getClassMapByFullyQualifiedClassName(
            $fqsen->getFullyQualifiedClassName()
        );
    }

    /**
     * @param FullyQualifiedClassName $fqsen
     * The FQSEN of a class
     *
     * @return ClassMap
     * Get the class map for an FQSEN of the class.
     */
    private function getClassMapByFullyQualifiedClassName(
        FullyQualifiedClassName $fqsen
    ): ClassMap {
        $class_fqsen_class_map_map = $this->class_fqsen_class_map_map;
        if ($class_fqsen_class_map_map->offsetExists($fqsen)) {
            return $class_fqsen_class_map_map->offsetGet($fqsen);
        }
        $map = new ClassMap();
        $class_fqsen_class_map_map->offsetSet($fqsen, $map);
        return $map;
    }

    /**
     * @return Map<FullyQualifiedClassName,ClassMap>
     */
    public function getClassMapMap(): Map
    {
        return $this->class_fqsen_class_map_map;
    }

    /**
     * @param FullyQualifiedFunctionName $fqsen
     * The FQSEN of a function we'd like to look up
     *
     * @return bool
     * If the FQSEN represents an internal function that
     * hasn't been loaded yet, true is returned.
     */
    private function hasInternalFunctionWithFQSEN(
        FullyQualifiedFunctionName $fqsen
    ): bool {
        $canonical_fqsen = $fqsen->withAlternateId(0);
        $found = isset($this->internal_function_fqsen_set[$canonical_fqsen]);
        if (!$found) {
            // Act as though functions don't exist if they aren't loaded into the php binary
            // running phan (or that binary's extensions), even if the signature map contains them.
            // (All of the functions were loaded during initialization)
            //
            // Also, skip over user-defined global functions defined **by Phan** and its dependencies for analysis
            if (!Config::getValue('ignore_undeclared_functions_with_known_signatures')) {
                return false;
            }
            // If we already created the alternates, do nothing.
            // TODO: This assumes we call hasFunctionWithFQSEN before adding.
            if ($this->fqsen_func_map->offsetExists($canonical_fqsen)) {
                return false;
            }
        }

        $name = $canonical_fqsen->getName();
        if ($canonical_fqsen->getNamespace() !== '\\') {
            $name = \ltrim($canonical_fqsen->getNamespace(), '\\') . '\\' . $name;
        }

        // For elements in the root namespace, check to see if
        // there's a static method signature for something that
        // hasn't been loaded into memory yet and create a
        // method out of it as it's requested

        $function_signature_map =
            UnionType::internalFunctionSignatureMap(Config::get_closest_target_php_version_id());

        // Don't need to track this any more
        unset($this->internal_function_fqsen_set[$canonical_fqsen]);
        $load_callbacks = $this->function_load_callbacks[$canonical_fqsen->__toString()] ?? [];

        if (isset($function_signature_map[$name])) {
            $signature = $function_signature_map[$name];

            // Add each method returned for the signature
            foreach (FunctionFactory::functionListFromSignature(
                $canonical_fqsen,
                $signature
            ) as $function) {
                if ($found) {
                    $reflection_function = new \ReflectionFunction($name);
                    if ($reflection_function->isDeprecated()) {
                        $function->setIsDeprecated(true);
                    }
                    $real_return_type = FunctionFactory::getRealReturnTypeFromReflection($reflection_function);
                    if (Config::getValue('assume_real_types_for_internal_functions')) {
                        $real_type_string = UnionType::getLatestRealFunctionSignatureMap(Config::get_closest_target_php_version_id())[$name] ?? null;
                        if (\is_string($real_type_string)) {
                            $real_return_type = UnionType::fromStringInContext($real_type_string, new Context(), Type::FROM_TYPE);
                        }
                    }
                    if (!$real_return_type->isEmpty()) {
                        $real_type_set = $real_return_type->getTypeSet();
                        $function->setRealReturnType($real_return_type);
                        $function->setUnionType(UnionType::of($function->getUnionType()->getTypeSet() ?: $real_type_set, $real_type_set));
                    }

                    $real_parameter_list = Parameter::listFromReflectionParameterList($reflection_function->getParameters());
                    $function->setRealParameterList($real_parameter_list);
                    $function->inheritRealParameterDefaults();
                }
                $this->addFunction($function);
                self::runFunctionLoadCallbacks($function, $load_callbacks);
                $this->notifyPluginsOnInternalFunctionLoad($function);
            }

            return true;
        } elseif ($found) {
            // Phan doesn't have extended information for the signature for this function, but the function exists.
            foreach (FunctionFactory::functionListFromReflectionFunction(
                $canonical_fqsen,
                new \ReflectionFunction($name)
            ) as $function) {
                $this->addFunction($function);
                self::runFunctionLoadCallbacks($function, $load_callbacks);
                $this->notifyPluginsOnInternalFunctionLoad($function);
            }

            return true;
        }
        return false;
    }

    /**
     * Runs the callbacks registered by whenFunctionIsLoaded() for an internal function that was just loaded.
     * Only the canonical function gets them: Analysis::loadMethodPlugins() configured the function registered under
     * the plugin's FQSEN, never its alternates.
     * @param list<Closure(Func):void> $load_callbacks
     */
    private static function runFunctionLoadCallbacks(Func $function, array $load_callbacks): void
    {
        if (!$load_callbacks || $function->getFQSEN()->getAlternateId() !== 0) {
            return;
        }
        foreach ($load_callbacks as $callback) {
            $callback($function);
        }
    }

    /**
     * Returns 0 or more stub functions for a FQSEN that wasn't found in stub files (from .phan/config.php) or Reflection.
     *
     * This is used to warn about invalid argument counts and types when invoking a method,
     * to return the type that would exist if the function existed, etc.
     *
     * NOTE: These placeholders do not get added to the CodeBase instance,
     * and are currently different objects every time they get used.
     *
     * @return list<Func>
     */
    public function getPlaceholdersForUndeclaredFunction(FullyQualifiedFunctionName $fqsen): array
    {
        $canonical_fqsen = $fqsen->withAlternateId(0);
        if ($this->fqsen_func_map->offsetExists($canonical_fqsen)) {
            // Should not be needed
            return [$this->fqsen_func_map->offsetGet($canonical_fqsen)];
        }

        $name = $canonical_fqsen->getName();
        if ($canonical_fqsen->getNamespace() !== '\\') {
            $name = \ltrim($canonical_fqsen->getNamespace(), '\\') . '\\' . $name;
        }

        // For elements in the root namespace, check to see if
        // there's a static method signature for something that
        // hasn't been loaded into memory yet and create a
        // method out of it as it's requested

        $function_signature_map =
            UnionType::internalFunctionSignatureMap(Config::get_closest_target_php_version_id());

        // Don't need to track this any more
        unset($this->internal_function_fqsen_set[$canonical_fqsen]);

        if (!isset($function_signature_map[$name])) {
            return [];
        }
        $signature = $function_signature_map[$name];
        return FunctionFactory::functionListFromSignature(
            $canonical_fqsen,
            $signature
        );
    }

    /**
     * Notify plugins when an internal function is loaded (either from reflection or from stubs).
     * This allows plugins like CallableParamPlugin to register checkers for the function.
     */
    public function notifyPluginsOnInternalFunctionLoad(Func $function): void
    {
        ConfigPluginSet::instance()->handleLazyLoadInternalFunction($this, $function);
    }

    /**
     * @return int
     * The total number of elements of all types in the
     * code base.
     */
    public function totalElementCount(): int
    {
        $sum = (
            \count($this->fqsen_func_map)
            + \count($this->fqsen_global_constant_map)
            + \count($this->fqsen_class_map_user_defined)
            + \count($this->fqsen_class_map_internal)  // initialized internal classes
            + \count($this->fqsen_class_map_reflection)  // uninitialized internal classes
        );

        foreach ($this->class_fqsen_class_map_map as $class_map) {
            $sum += (
                \count($class_map->getClassConstantMap())
                + \count($class_map->getPropertyMap())
                + \count($class_map->getMethodEntryMap())
            );
        }

        return $sum;
    }

    /**
     * @param string $file_path @phan-unused-param
     * @suppress PhanPluginUseReturnValueNoopVoid
     */
    public function flushDependenciesForFile(string $file_path): void
    {
        // TODO: ...
    }

    /**
     * @param string $file_path @phan-unused-param
     * @return string[]
     * The list of files that depend on the code in the given
     * file path
     */
    public function dependencyListForFile(string $file_path): array
    {
        // TODO: ...
        return [];
    }

    /**
     * @return non-empty-list<string> every constant name except user-defined constants.
     */
    public static function getPHPInternalConstantNameList(): array
    {
        // Unit tests call this on every test case. Cache the **internal** constants in a static variable for efficiency; those won't change.
        static $constant_name_list = null;
        if ($constant_name_list === null) {
            // 'true', 'false', and 'null' aren't actually defined constants, they're keywords? Add them because anything using AST_CONST would expect them to exist.
            $constant_name_list = \array_keys(\array_merge(['true' => true, 'false' => false, 'null' => null], ...\array_values(
                \array_diff_key(\get_defined_constants(true), ['user' => []])
            )));
        }
        return $constant_name_list;
    }

    /**
     * @param string $file path to a file
     * @param string $issue_type (e.g. 'PhanUnreferencedUseNormal')
     */
    public function addFileLevelSuppression(string $file, string $issue_type): void
    {
        // TODO: Modify the implementation so that it can be checked by UnusedSuppressionPlugin.
        if (!isset($this->file_level_suppression_set[$file][$issue_type])) {
            $this->file_level_suppression_set[$file][$issue_type] = 0;
        }
    }

    /**
     * @param string $file path to a file
     * @param string $issue_type (e.g. 'PhanUnreferencedUseNormal')
     */
    public function hasFileLevelSuppression(string $file, string $issue_type): bool
    {
        // TODO: Modify the implementation so that it can be checked by UnusedSuppressionPlugin.
        if (isset($this->file_level_suppression_set[$file][$issue_type])) {
            ++$this->file_level_suppression_set[$file][$issue_type];
            return true;
        }
        return false;
    }

    /**
     * @return list<string>
     */
    public function getFileLevelSuppressions(string $file): array
    {
        return array_keys($this->file_level_suppression_set[$file] ?? []);
    }

    /**
     * @var array<string,array<string,string>>|null
     * Maps lowercase class name to (lowercase namespace => namespace)
     */
    private $namespaces_for_class_names = null;

    /**
     * @var array<string,array<string,string>>|null
     * Maps lowercase function name to (lowercase namespace => namespace)
     */
    private $namespaces_for_function_names = null;

    /**
     * @var array<string,array<string,string>>|null
     * Maps lowercase class name to (lowercase class => class)
     */
    private $class_names_in_namespace = null;

    /**
     * @var array<string,array<string,string>>|null
     * Maps lowercase function name to (lowercase function => function)
     */
    private $function_names_in_namespace = null;

    /**
     * @var array<string,array<string,string>>|null
     * Maps lowercase function name to (lowercase constant => constant)
     */
    private $constant_names_in_namespace = null;

    /**
     * @var array<string,StringSuggester>
     * Maps namespace to an object suggesting class names in that namespace
     */
    private $class_names_suggester_in_namespace = [];

    /**
     * @var array<string,StringSuggester>
     * Maps namespace to an object suggesting function names in that namespace
     */
    private $function_names_suggester_in_namespace = [];

    /**
     * @var array<string,StringSuggester>
     * Maps namespace to an object suggesting constant names in that namespace
     */
    private $constant_names_suggester_in_namespace = [];

    private function invalidateDependentCacheEntries(): void
    {
        // TODO: Should refactor suggestions logic into a separate class
        $this->namespaces_for_class_names = null;
        $this->namespaces_for_function_names = null;
        $this->class_names_in_namespace = null;
        $this->function_names_in_namespace = null;
        $this->constant_names_in_namespace = null;
        $this->class_names_suggester_in_namespace = [];
        $this->function_names_suggester_in_namespace = [];
        $this->constant_names_suggester_in_namespace = [];
        $this->constant_lookup_map_for_name = null;
    }

    /**
     * @return array<string,array<string,string>>
     */
    private function getNamespacesForClassNames(): array
    {
        return $this->namespaces_for_class_names ?? ($this->namespaces_for_class_names = $this->computeNamespacesForClassNames());
    }

    /**
     * @return array<string,array<string,string>>
     */
    private function getNamespacesForFunctionNames(): array
    {
        return $this->namespaces_for_function_names ?? ($this->namespaces_for_function_names = $this->computeNamespacesForFunctionNames());
    }

    /**
     * @return array<string,array<string,string>> a newly computed list of namespaces which have each class name
     */
    private function computeNamespacesForClassNames(): array
    {
        $class_fqsen_list = [];
        // NOTE: This helper performs shallow clones to avoid interfering with the iteration pointer
        // in other iterations over these class maps
        foreach (clone($this->fqsen_class_map_user_defined) as $class_fqsen => $_) {
            $class_fqsen_list[] = $class_fqsen;
        }
        foreach (clone($this->fqsen_class_map_internal) as $class_fqsen => $_) {
            $class_fqsen_list[] = $class_fqsen;
        }

        $suggestion_set = [];
        foreach ($class_fqsen_list as $class_fqsen) {
            $namespace = $class_fqsen->getNamespace();
            $suggestion_set[strtolower($class_fqsen->getName())][strtolower($namespace)] = $namespace;
        }
        foreach (clone($this->fqsen_class_map_reflection) as $reflection_class) {
            $namespace = '\\' . $reflection_class->getNamespaceName();
            // https://secure.php.net/manual/en/reflectionclass.getnamespacename.php
            $suggestion_set[strtolower($reflection_class->getShortName())][strtolower($namespace)] = $namespace;
        }
        return $suggestion_set;
    }

    /**
     * @return array<string,array<string,string>> a newly computed list of namespaces which have each function name
     */
    private function computeNamespacesForFunctionNames(): array
    {
        $function_fqsen_list = [];
        // NOTE: This helper performs shallow clones to avoid interfering with the iteration pointer
        // in other iterations over these function maps
        foreach (clone($this->fqsen_func_map) as $function_fqsen => $_) {
            $function_fqsen_list[] = $function_fqsen;
        }
        foreach (clone($this->internal_function_fqsen_set) as $function_fqsen) {
            $function_fqsen_list[] = $function_fqsen;
        }

        $suggestion_set = [];
        foreach ($function_fqsen_list as $function_fqsen) {
            $namespace = $function_fqsen->getNamespace();
            $suggestion_set[strtolower($function_fqsen->getName())][strtolower($namespace)] = $namespace;
        }
        return $suggestion_set;
    }

    /**
     * @return list<FullyQualifiedClassName> (Don't rely on unique names)
     */
    private function getClassFQSENList(): array
    {
        $class_fqsen_list = [];
        // NOTE: This helper performs shallow clones to avoid interfering with the iteration pointer
        // in other iterations over these class maps
        foreach (clone($this->fqsen_class_map_user_defined) as $class_fqsen => $_) {
            $class_fqsen_list[] = $class_fqsen;
        }
        foreach (clone($this->fqsen_class_map_internal) as $class_fqsen => $_) {
            $class_fqsen_list[] = $class_fqsen;
        }
        return $class_fqsen_list;
    }

    /**
     * @return array<string,array<string,string>> a list of namespaces which have each class name
     */
    private function getClassNamesInNamespaceMap(): array
    {
        return $this->class_names_in_namespace ?? ($this->class_names_in_namespace = $this->computeClassNamesInNamespace());
    }

    /**
     * @return array<string,array<string,string>> a list of namespaces which have each function name
     */
    private function getFunctionNamesInNamespaceMap(): array
    {
        return $this->function_names_in_namespace ?? ($this->function_names_in_namespace = $this->computeFunctionNamesInNamespace());
    }

    /**
     * @return array<string,array<string,string>> a list of namespaces which have each constant name
     */
    private function getConstantNamesInNamespaceMap(): array
    {
        return $this->constant_names_in_namespace ?? ($this->constant_names_in_namespace = $this->computeConstantNamesInNamespace());
    }

    /**
     * @return array<string,string> a list of class names in $namespace
     */
    public function getClassNamesOfNamespace(string $namespace): array
    {
        $namespace = strtolower($namespace);
        if (!str_starts_with($namespace, '\\')) {
            $namespace = "\\$namespace";
        }
        return $this->getClassNamesInNamespaceMap()[$namespace] ?? [];
    }

    /**
     * @return array<string,string> a list of function names in $namespace
     */
    public function getFunctionNamesOfNamespace(string $namespace): array
    {
        $namespace = strtolower($namespace);
        if (!str_starts_with($namespace, '\\')) {
            $namespace = "\\$namespace";
        }
        return $this->getFunctionNamesInNamespaceMap()[$namespace] ?? [];
    }

    /**
     * @return array<string,string> a list of constant names in $namespace
     */
    public function getConstantNamesOfNamespace(string $namespace): array
    {
        $namespace = strtolower($namespace);
        if (!str_starts_with($namespace, '\\')) {
            $namespace = "\\$namespace";
        }
        return $this->getConstantNamesInNamespaceMap()[$namespace] ?? [];
    }

    /**
     * This limits the suggested class names from getClassNamesOfNamespace for $namespace_lower to
     * the names which are similar enough in length to be a potential suggestion,
     * or those which have the requested name as a prefix
     */
    private function getClassNameSuggesterForNamespace(string $namespace): StringSuggester
    {
        $namespace = strtolower($namespace);
        return $this->class_names_suggester_in_namespace[$namespace]
            ?? ($this->class_names_suggester_in_namespace[$namespace] = new StringSuggester($this->getClassNamesOfNamespace($namespace)));
    }

    /**
     * This limits the suggested function names from getFunctionNamesOfNamespace for $namespace_lower to
     * the names which are similar enough in length to be a potential suggestion,
     * or those which have the requested name as a prefix
     */
    private function getFunctionNameSuggesterForNamespace(string $namespace): StringSuggester
    {
        $namespace = strtolower($namespace);
        return $this->function_names_suggester_in_namespace[$namespace]
            ?? ($this->function_names_suggester_in_namespace[$namespace] = new StringSuggester($this->getFunctionNamesOfNamespace($namespace)));
    }

    /**
     * This limits the suggested constant names from getConstantNamesOfNamespace for $namespace_lower to
     * the names which are similar enough in length to be a potential suggestion,
     * or those which have the requested name as a prefix
     */
    private function getConstantNameSuggesterForNamespace(string $namespace): StringSuggester
    {
        $namespace = strtolower($namespace);
        return $this->constant_names_suggester_in_namespace[$namespace]
            ?? ($this->constant_names_suggester_in_namespace[$namespace] = new StringSuggester($this->getConstantNamesOfNamespace($namespace)));
    }

    /**
     * @return array<string,array<string,string>> maps namespace name to unique classes in that namespace.
     */
    private function computeClassNamesInNamespace(): array
    {
        $class_fqsen_list = $this->getClassFQSENList();

        $suggestion_set = [];
        foreach ($class_fqsen_list as $class_fqsen) {
            $namespace = $class_fqsen->getNamespace();
            $name = $class_fqsen->getName();
            $suggestion_set[strtolower($namespace)][strtolower($name)] = $name;
        }
        foreach (clone($this->fqsen_class_map_reflection) as $reflection_class) {
            $namespace = '\\' . $reflection_class->getNamespaceName();
            $name = '\\' . $reflection_class->getName();
            // https://secure.php.net/manual/en/reflectionclass.getnamespacename.php
            $suggestion_set[strtolower($namespace)][strtolower($name)] = $name;
        }
        return $suggestion_set;
    }

    /**
     * @return array<string,array<string,string>> maps namespace name to unique functions in that namespace.
     */
    private function computeFunctionNamesInNamespace(): array
    {
        $suggestion_set = [];
        foreach (clone($this->fqsen_func_map) as $function_fqsen => $_) {
            $namespace = $function_fqsen->getNamespace();
            $name = $function_fqsen->getName();
            $suggestion_set[strtolower($namespace)][strtolower($name)] = $name;
        }
        foreach (clone($this->internal_function_fqsen_set) as $function_fqsen) {
            $namespace = $function_fqsen->getNamespace();
            $name = $function_fqsen->getName();
            $suggestion_set[strtolower($namespace)][strtolower($name)] = $name;
        }
        return $suggestion_set;
    }

    /**
     * @return array<string,array<string,string>> maps namespace name to unique constants in that namespace.
     */
    private function computeConstantNamesInNamespace(): array
    {
        $suggestion_set = [];
        foreach (clone($this->fqsen_global_constant_map) as $fqsen => $_) {
            if ($this->isDeprecatedConstantSuggestion($fqsen)) {
                continue;
            }
            $namespace = $fqsen->getNamespace();
            $name = $fqsen->getName();
            $suggestion_set[strtolower($namespace)][$name] = $name;
        }
        foreach (['TRUE', 'FALSE', 'NULL'] as $redundant) {
            unset($suggestion_set['\\'][$redundant]);
        }
        return $suggestion_set;
    }

    /**
     * @unused-param $context
     * @return list<FullyQualifiedClassName> 0 or more namespaced class names found in this code base
     */
    public function suggestSimilarClassInOtherNamespace(
        FullyQualifiedClassName $missing_class,
        Context $context
    ): array {
        $class_name = $missing_class->getName();
        $class_name_lower = strtolower($class_name);
        $namespaces_for_class_names = $this->getNamespacesForClassNames();

        $namespaces_for_class = $namespaces_for_class_names[$class_name_lower] ?? [];
        if (count($namespaces_for_class) === 0) {
            return [];
        }
        // We're looking for similar names, not identical ones
        unset($namespaces_for_class[strtolower($missing_class->getNamespace())]);
        $namespaces_for_class = \array_values($namespaces_for_class);

        \usort($namespaces_for_class, 'strcmp');

        /** @suppress PhanThrowTypeAbsentForCall */
        return \array_map(static function (string $namespace_name) use ($class_name): FullyQualifiedClassName {
            return FullyQualifiedClassName::make($namespace_name, $class_name);
        }, $namespaces_for_class);
    }

    /**
     * @unused-param $context
     * @return list<FullyQualifiedFunctionName> 0 or more namespaced function names found in this code base with the same name but different namespaces
     */
    public function suggestSimilarGlobalFunctionInOtherNamespace(
        string $namespace,
        string $function_name,
        Context $context,
        bool $include_same_namespace = false
    ): array {
        $function_name_lower = strtolower($function_name);
        $namespaces_for_function_names = $this->getNamespacesForFunctionNames();

        $namespaces_for_function = $namespaces_for_function_names[$function_name_lower] ?? [];
        if (count($namespaces_for_function) === 0) {
            return [];
        }
        if (!$include_same_namespace) {
            // We're looking for similar names, not identical ones
            unset($namespaces_for_function[strtolower($namespace)]);
        }
        $namespaces_for_function = \array_values($namespaces_for_function);

        \usort($namespaces_for_function, 'strcmp');

        /** @suppress PhanThrowTypeAbsentForCall */
        return \array_map(static function (string $namespace_name) use ($function_name): FullyQualifiedFunctionName {
            return FullyQualifiedFunctionName::make($namespace_name, $function_name);
        }, $namespaces_for_function);
    }

    private static function phpVersionIdToString(int $php_version_id): string
    {
        return \sprintf('%d.%d', intdiv($php_version_id, 10000), intdiv($php_version_id, 100) % 100);
    }

    /**
     * @unused-param $context
     * @return list<string> 0 or more namespaced function names found in this code base for newer php versions
     */
    public function suggestSimilarGlobalFunctionInNewerVersion(
        string $namespace,
        string $function_name,
        Context $context,
        bool $suggest_in_global_namespace
    ): array {
        if (!$suggest_in_global_namespace && $namespace !== '\\') {
            return [];
        }
        $target_php_version_config = Config::get_closest_target_php_version_id();
        $target_php_version = intdiv(\min($target_php_version_config, \PHP_VERSION_ID), 100) * 100;
        $targets = [80100, 80200, 80300, 80400, 80500];
        $function_name_lower = strtolower($function_name);
        foreach ($targets as $i => $target) {
            // If $target_php_version is 8.1 only check for functions added in 8.2 or newer that weren't in the previous version.
            // Don't suggest functions added in 8.1
            $next_target = $targets[$i + 1] ?? 0;
            if (!$next_target || $next_target <= $target_php_version) {
                continue;
            }
            $signature_map = UnionType::internalFunctionSignatureMap($next_target);
            if (isset($signature_map[$function_name_lower])) {
                $old_signature_map = UnionType::internalFunctionSignatureMap($target);
                if (!isset($old_signature_map[$function_name_lower])) {
                    $details = \sprintf('target_php_version=%s run with PHP %s', self::phpVersionIdToString($target_php_version_config), self::phpVersionIdToString(\PHP_VERSION_ID));
                    $suggestion = \sprintf(
                        '(to use the function %s() added in PHP %s in a project with %s without a polyfill parsed by Phan)',
                        $function_name,
                        self::phpVersionIdToString($next_target),
                        $details
                    );
                    return [$suggestion];
                }
            }
        }
        return [];
    }

    /**
     * @internal
     */
    protected const _NON_CLASS_TYPE_SUGGESTION_SET = [
        'array'     => 'array',
        'bool'      => 'bool',
        'callable'  => 'callable',
        'false'     => 'false',
        'float'     => 'float',
        'int'       => 'int',
        'iterable'  => 'iterable',
        'mixed'     => 'mixed',
        'null'      => 'null',
        'object'    => 'object',
        'resource'  => 'resource',
        'scalar'    => 'scalar',
        'self'      => 'self',
        'static'    => 'static',
        'string'    => 'string',
        'true'      => 'true',
        // 'void' only makes sense for return type suggestions
    ];

    /**
     * @return list<FullyQualifiedFunctionName|string> 0 or more namespaced function names found in this code base in $namespace
     */
    public function suggestSimilarGlobalFunctionInSameNamespace(
        string $namespace,
        string $name,
        Context $context,
        bool $suggest_in_global_namespace
    ): array {
        $suggestions = $this->suggestSimilarGlobalFunctionForNamespaceAndName($namespace, $name, $context);
        if ($namespace !== "\\" && $suggest_in_global_namespace) {
            $suggestions = \array_merge(
                $suggestions,
                $this->suggestSimilarGlobalFunctionForNamespaceAndName("\\", $name, $context)
            );
        }
        return $suggestions;
    }

    /**
     * @throws FQSENException
     */
    private function getClassIfConstructorAccessible(string $namespace, string $name, Context $context): ?FullyQualifiedClassName
    {
        $fqsen = FullyQualifiedClassName::makeIfLoaded($namespace, $name);
        if (!$fqsen || !$this->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        $class = $this->getClassByFQSEN($fqsen);
        if (!$class->isClass()) {
            return null;
        }
        if (!$class->hasMethodWithName($this, '__construct', true)) {
            // Allow both the constructor and the absence of a constructor
            return $fqsen;
        }
        $class_fqsen_in_current_scope = IssueFixSuggester::maybeGetClassInCurrentScope($context);
        if ($class->getMethodByName($this, '__construct')->isAccessibleFromClass($this, $class_fqsen_in_current_scope)) {
            return $fqsen;
        }
        return null;
    }

    /**
     * @return list<FullyQualifiedClassName> 0 or more namespaced class names found in this code base in $namespace
     */
    public function suggestSimilarNewInAnyNamespace(
        string $namespace,
        string $name,
        Context $context,
        bool $suggest_in_global_namespace
    ): array {
        $suggestions = [];
        try {
            $fqsen = $this->getClassIfConstructorAccessible($namespace, $name, $context);
            if ($fqsen && $this->hasClassWithFQSEN($fqsen)) {
                $suggestions[] = $fqsen;
            }
            if ($namespace !== "\\" && $suggest_in_global_namespace) {
                $fqsen = $this->getClassIfConstructorAccessible('\\', $name, $context);
                if ($fqsen && $this->hasClassWithFQSEN($fqsen)) {
                    $suggestions[] = $fqsen;
                }
            }
        } catch (Exception) {
            // ignore
        }
        return $suggestions;
    }

    /**
     * @return list<FullyQualifiedGlobalConstantName> an array of constants similar to the missing constant.
     */
    public function suggestSimilarConstantsToConstant(string $name): array
    {
        $map = $this->getConstantLookupMapForName();
        $results = $map[strtolower($name)] ?? [];
        return \array_values(\array_filter($results, function (FullyQualifiedGlobalConstantName $fqsen): bool {
            return !$this->isDeprecatedConstantSuggestion($fqsen);
        }));
    }

    /**
     * @var ?array<string,array<string,FullyQualifiedGlobalConstantName>> maps lowercase name to FQSEN to constant
     */
    private $constant_lookup_map_for_name;

    /** @return array<string,array<string,FullyQualifiedGlobalConstantName>> maps constant name to namespace to constant (cached) */
    private function getConstantLookupMapForName(): array
    {
        return $this->constant_lookup_map_for_name ?? ($this->constant_lookup_map_for_name = $this->computeConstantLookupMapForName());
    }

    private function isDeprecatedConstantSuggestion(FullyQualifiedGlobalConstantName $fqsen): bool
    {
        try {
            if ($this->getGlobalConstantByFQSEN($fqsen)->isDeprecated()) {
                return true;
            }
        } catch (Exception) {
            // ignore missing constant info
        }
        $key = \strtolower(\ltrim((string)$fqsen, '\\'));
        $description_map = MarkupDescription::loadConstantDescriptionMap();
        if (isset($description_map[$key]) && \stripos($description_map[$key], 'deprecated') !== false) {
            return true;
        }
        return false;
    }

    /** @return array<string,array<string,FullyQualifiedGlobalConstantName>> maps constant name to namespace to constant */
    private function computeConstantLookupMapForName(): array
    {
        $result = [];
        foreach ($this->fqsen_global_constant_map as $fqsen => $_) {
            $result[strtolower($fqsen->getName())][$fqsen->__toString()] = $fqsen;
        }
        return $result;
    }

    /**
     * @unused-param $context
     * @return list<FullyQualifiedFunctionName> 0 or more namespaced function names found in this code base, from various namespaces
     */
    public function suggestSimilarGlobalFunctionForNamespaceAndName(
        string $namespace,
        string $name,
        Context $context
    ): array {
        $suggester = $this->getFunctionNameSuggesterForNamespace($namespace);
        $suggested_function_names = $suggester->getSuggestions($name);

        /**
         * @suppress PhanThrowTypeAbsentForCall
         */
        return \array_values(\array_map(static function (string $function_name) use ($namespace): FullyQualifiedFunctionName {
            return FullyQualifiedFunctionName::make($namespace, $function_name);
        }, $suggested_function_names));
    }

    /**
     * @return list<FullyQualifiedGlobalConstantName> 0 or more namespaced constant names found in this code base, from various namespaces
     */
    public function suggestSimilarGlobalConstantForNamespaceAndName(
        string $namespace,
        string $name
    ): array {
        $suggester = $this->getConstantNameSuggesterForNamespace($namespace);
        $suggested_constant_names = $suggester->getSuggestions($name);

        /**
         * @suppress PhanThrowTypeAbsentForCall
         */
        return \array_values(\array_map(static function (string $constant_name): FullyQualifiedGlobalConstantName {
            return FullyQualifiedGlobalConstantName::fromFullyQualifiedString($constant_name);
        }, $suggested_constant_names));
    }

    /**
     * @param int $class_suggest_type value from IssueFixSuggester::CLASS_SUGGEST_*
     * @unused-param $context
     *
     * @return list<FullyQualifiedClassName|string> 0 or more namespaced class names found in this code base
     *
     * NOTE: Non-classes are always represented as strings (and will be suggested even if there is a namespace),
     * classes are always represented as FullyQualifiedClassName
     */
    public function suggestSimilarClassInSameNamespace(
        FullyQualifiedClassName $missing_class,
        Context $context,
        int $class_suggest_type = IssueFixSuggester::CLASS_SUGGEST_ONLY_CLASSES
    ): array {
        $namespace = $missing_class->getNamespace();
        $class_name = $missing_class->getName();
        $class_name_lower = strtolower($class_name);

        $suggester = $this->getClassNameSuggesterForNamespace($namespace);
        $class_names_in_namespace = $suggester->getSuggestions($class_name);

        if (count($class_names_in_namespace) > Config::getValue('suggestion_check_limit')) {
            return [];
        }

        $suggestion_set = $class_names_in_namespace;
        if ($class_suggest_type !== IssueFixSuggester::CLASS_SUGGEST_ONLY_CLASSES) {
            // TODO: Could limit earlier here and precompute (based on similar string length)
            $suggestion_set += self::_NON_CLASS_TYPE_SUGGESTION_SET;
            if ($class_suggest_type === IssueFixSuggester::CLASS_SUGGEST_CLASSES_AND_TYPES_AND_VOID) {
                $suggestion_set['void'] = 'void';
            }
        }
        unset($suggestion_set[$class_name_lower]);
        if (count($suggestion_set) === 0) {
            return [];
        }

        // We're looking for similar names, not identical names
        $suggested_class_names = \array_keys(
            IssueFixSuggester::getSuggestionsForStringSet($class_name_lower, $suggestion_set)
        );

        if (\count($suggested_class_names) === 0) {
            return [];
        }
        \usort($suggested_class_names, 'strcmp');

        /**
         * @suppress PhanThrowTypeAbsentForCall
         */
        return \array_map(static function (string $class_name_lower) use ($namespace, $class_names_in_namespace) : FullyQualifiedClassName|string {
            if (!\array_key_exists($class_name_lower, $class_names_in_namespace)) {
                // This is a builtin type
                return $class_name_lower;
            }
            $class_name = $class_names_in_namespace[$class_name_lower];
            return FullyQualifiedClassName::make($namespace, $class_name);
        }, $suggested_class_names);
    }
}
