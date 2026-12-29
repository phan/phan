<!-- This is mirrored at https://github.com/phan/phan/wiki/Phan-Config-Settings -->
<!-- The copy distributed with Phan is in the internal folder because it may be removed or moved elsewhere -->
<!-- This is regenerated from the comments and defaults in src/Phan/Config.php by tests/Phan/Internal/WikiConfigTest.php -->

See [`\Phan\Config`](https://github.com/phan/phan/blob/v6/src/Phan/Config.php) for the most up to date list of configuration settings.

Table of Contents
=================

Phan's configuration settings fall into the following categories:

- [Configuring Files](#configuring-files)
- [Issue Filtering](#issue-filtering)
- [Analysis](#analysis)
- [Analysis (of a PHP version)](#analysis-of-a-php-version)
- [Type Casting](#type-casting)
- [Dead Code Detection](#dead-code-detection)
- [Output](#Output)

# Configuring Files

These settings can be used to control the files that Phan will parse and analyze,
as well as the order in which these will be analyzed.

## analyzed_file_extensions

List of case-insensitive file extensions supported by Phan.
(e.g. `['php', 'html', 'htm']`)

(Default: `["php"]`)

## consistent_hashing_file_order

Setting this to true makes the process assignment for file analysis
as predictable as possible, using consistent hashing.

Even if files are added or removed, or process counts change,
relatively few files will move to a different group.
(use when the number of files is much larger than the process count)

NOTE: If you rely on Phan parsing files/directories in the order
that they were provided in this config, don't use this.
See [this note in Phan's wiki](https://github.com/phan/phan/wiki/Different-Issue-Sets-On-Different-Numbers-of-CPUs).

(Default: `false`)

## directory_list

A list of directories that should be parsed for class and
method information. After excluding the directories
defined in [`exclude_analysis_directory_list`](#exclude_analysis_directory_list), the remaining
files will be statically analyzed for errors.

Thus, both first-party and third-party code being used by
your application should be included in this list.

(Default: `[]`)

## exclude_analysis_directory_list

A directory list that defines files that will be excluded
from static analysis, but whose class and method
information should be included.

Generally, you'll want to include the directories for
third-party code (such as "vendor/") in this list.

n.b.: If you'd like to parse but not analyze 3rd
      party code, directories containing that code
      should be added to the [`directory_list`](#directory_list) as well as
      to `exclude_analysis_directory_list`.

(Default: `[]`)

## exclude_file_list

A list of files that will be excluded from parsing and analysis
and will not be read at all.

This is useful for excluding hopelessly unanalyzable
files that can't be removed for whatever reason.

(Default: `[]`)

## exclude_file_regex

A regular expression to match files to be excluded
from parsing and analysis and will not be read at all.

This is useful for excluding groups of test or example
directories/files, unanalyzable files, or files that
can't be removed for whatever reason.
(e.g. `'@Test\.php$@'`, or `'@vendor/.*/(tests|Tests)/@'`)

This regex is also matched against the directories in [`directory_list`](#directory_list) (with a trailing `/`, e.g. `packages/core/`),
and a directory that matches is skipped with everything in it: `'@packages/[^/]+/(?!src/)@'` excludes
all of `packages/`, while `'@packages/[^/]+/(?!src(?:/|$))[^/]+@'` keeps `packages/*/src/`.

(Default: `""`)

## file_list

A list of individual files to include in analysis
with a path relative to the root directory of the
project.

(Default: `[]`)

## include_analysis_file_list

A list of files that will be included in static analysis,
**to the exclusion of others.**

This typically should not get put in your Phan config file.
It gets set by `--include-analysis-file-list`.

Use [`directory_list`](#directory_list) and [`file_list`](#file_list) instead to add files
to be parsed and analyzed, and `exclude_*` to exclude files
and folders from analysis.

(Default: `[]`)

## process_file_assignment

Controls how the files to analyze are divided among the analysis processes
when [`processes`](#processes) (`--processes N`) is greater than 1.
This can only be set in the config file (there is no CLI flag).

- `'hierarchy'` (default): each file is grouped with the other files whose first class
  has the same hierarchy root (the topmost parent class, which may be an unanalyzed vendor class).
  Whole groups are assigned to processes round-robin,
  or by consistent hashing if [`consistent_hashing_file_order`](#consistent_hashing_file_order) is true.
  Files without classes are assigned one by one the same way.
  The size of a group is not taken into account, so one dominant hierarchy
  (e.g. thousands of test classes whose hierarchy root is a vendor class) lands on one process,
  which then finishes long after the others.
- `'balanced'`: files are grouped by the topmost ancestor class (of their first class) whose file is analyzed,
  so subclasses of an unanalyzed vendor class are not grouped together because of that class.
  Files without classes are groups of their own.
  Files are weighted by size. A group weighing more than an even share (total size / process count)
  is split into the subtrees of its root class's child classes, recursively;
  the root class's file joins the heaviest part. The same is tried with half and a quarter of a share,
  and the partition whose assignment has the lowest predicted maximum load is used. Groups are assigned heaviest first
  to the least loaded process, or, if [`consistent_hashing_file_order`](#consistent_hashing_file_order) is true, to the first process
  on the consistent hash ring whose load stays within 15% of an even share.
  Each process analyzes its files in the same relative order as with `'hierarchy'`
  (parent classes before their subclasses).
  File size is only an estimate of analysis time, so this helps most
  when one hierarchy holds a large share of the analyzed files.

Both settings are deterministic: `'hierarchy'` depends on the file list, the class hierarchy
and the process count, and `'balanced'` additionally on the file sizes
(so editing a file can move groups to other processes).
With a single process, both settings analyze files in the same order.

NOTE: Return types that Phan infers while analyzing a file are visible to the files
that the same process analyzes later, so changing the assignment can change
a small number of reported issues.
Projects that use a baseline should regenerate it once after changing this setting.

(Default: `"hierarchy"`)

# Issue Filtering

These settings can be used to control what issues show up in Phan's output.

## baseline_path

This is the path to a file containing a list of pre-existing issues to ignore, on a per-file basis.
It's recommended to set this with `--load-baseline=path/to/baseline.php`.
A baseline file can be created or updated with `--save-baseline=path/to/baseline.php`.

(Default: `null`)

## baseline_summary_type

This is the type of summary comment that will be generated when `--save-baseline=path/to/baseline.php` is used.
Supported values: 'ordered_by_count' (default), 'ordered_by_type', 'none'.
(The first type makes it easier to see uncommon issues when reading the code but is more prone to merge conflicts in version control)
(Does not affect analysis)

(Default: `"ordered_by_count"`)

## disable_file_based_suppression

Set to true in order to ignore file-based issue suppressions.

(Default: `false`)

## disable_line_based_suppression

Set to true in order to ignore line-based issue suppressions.
Disabling both line and file-based suppressions is mildly faster.

(Default: `false`)

## disable_suppression

Set to true in order to ignore issue suppression.
This is useful for testing the state of your code, but
unlikely to be useful outside of that.

(Default: `false`)

## minimum_severity

The minimum severity level to report on. This can be
set to `Issue::SEVERITY_LOW`, `Issue::SEVERITY_NORMAL` or
`Issue::SEVERITY_CRITICAL`. Setting it to only
critical issues is a good place to start on a big
sloppy mature code base.

(Default: `Issue::SEVERITY_LOW`)

## suppress_issue_types

Add any issue types (such as `'PhanUndeclaredMethod'`)
to this list to inhibit them from being reported.

(Default: `[]`)

## whitelist_issue_types

If this list is empty, no filter against issues types will be applied.
If this list is non-empty, only issues within the list
will be emitted by Phan.

See https://github.com/phan/phan/blob/v6/internal/Issue-Types-Caught-by-Phan.md
for the full list of issues that Phan detects.

Phan is capable of detecting hundreds of types of issues.
Projects should almost always use [`suppress_issue_types`](#suppress_issue_types) instead.

(Default: `[]`)

# Analysis

These configuration settings affects the way that Phan analyzes your project.
(E.g. they may enable/disable additional checks, or change the way that certain checks are carried out.)

## allow_missing_properties

If enabled, missing properties will be created when
they are first seen. If false, we'll report an
error message if there is an attempt to write
to a class property that wasn't explicitly
defined.

(Default: `false`)

## allow_overriding_vague_return_types

Allow adding types to vague return types such as @return object, @return ?mixed in function/method/closure union types.
Normally, Phan only adds inferred returned types when there is no `@return` type or real return type signature.
This setting can be disabled on individual methods by adding `@phan-hardcode-return-type` to the doc comment.

Disabled by default. This is more useful with `--analyze-twice`.

(Default: `false`)

## analyze_signature_compatibility

If enabled, check all methods that override a
parent method to make sure its signature is
compatible with the parent's.

This check can add quite a bit of time to the analysis.

This will also check if final methods are overridden, etc.

(Default: `true`)

## assume_no_external_class_overrides

Set this to true in order to aggressively assume class elements aren't overridden when analyzing uses of classes.
This is useful for standalone applications which have all code analyzed by Phan.

Currently, this just affects inferring that methods without return statements have type `void`

(Default: `false`)

## ast_trim_max_elements_per_level

Maximum number of literal array elements that ASTSimplifier keeps from a single array level
before trimming large arrays down to a representative subset.

(Default: `256`)

## ast_trim_max_total_elements

Maximum total number of literal array entries that ASTSimplifier keeps while summarizing nested arrays.

(Default: `512`)

## autoload_internal_extension_signatures

You can put paths to stubs of internal extensions in this config option.
If the corresponding extension is **not** loaded, then Phan will use the stubs instead.
Phan will continue using its detailed type annotations,
but load the constants, classes, functions, and classes (and their Reflection types)
from these stub files (doubling as valid php files).
Use a different extension from php to avoid accidentally loading these.
The `tool/make_stubs` script can be used to generate your own stubs

Phan ALWAYS includes bundled stubs (even in -n mode) for template type support.
User-provided stubs are MERGED with bundled stubs. For the same extension key,
user values override bundled defaults.

Example: ['myext' => '.phan/stubs/myext.phan_php'] adds your stub alongside bundled stubs.
Example: ['spl' => '.phan/stubs/custom_spl.phan_php'] replaces bundled SPL stub.

NOTE: Bundled stubs are computed at runtime to support phar/global installs.
See Config::getDefaultInternalStubConfiguration() for bundled stub list.

If `included_extension_subset` is a list, a bundled stub is only loaded for an extension in that list.
A stub configured here is loaded even for an extension outside of that list.

(Default: `null`)

## autoload_internal_extension_signatures_template_classes

A list of extension names that have template annotations in their stub files for CLASSES.
For these extensions, the stub classes will completely replace reflection-based classes.

Bundled defaults include 'spl' for SplObjectStorage<TKey,TValue>, WeakMap<TKey,TValue>, etc.
User-provided values are MERGED with bundled defaults (duplicates removed).

Example: ['myext'] adds your extension alongside bundled template extensions.

NOTE: Bundled defaults are computed at runtime to support phar/global installs.
See Config::getDefaultInternalStubConfiguration() for bundled template list.

(Default: `null`)

## autoload_internal_extension_signatures_template_functions

A list of extension names that have template annotations in their stub files for FUNCTIONS.
For these extensions, stub functions will be used alongside reflection data.

Bundled defaults include 'standard' for array_filter<T>, array_map<T>, etc.
User-provided values are MERGED with bundled defaults (duplicates removed).

Example: ['myext'] adds your extension alongside bundled template extensions.

NOTE: Bundled defaults are computed at runtime to support phar/global installs.
See Config::getDefaultInternalStubConfiguration() for bundled template list.

(Default: `null`)

## cache_directory

The directory used to cache ASTs when [`cache_polyfill_asts`](#cache_polyfill_asts) is enabled.
Relative paths are resolved against the project root.
If null or empty, the cache uses `sys_get_temp_dir() . '/phan'`, with `-$USERNAME` or `-$USER` appended if available.
Phan unserializes the files in this directory, so only trusted users and jobs should be able to write to it.
This can be overridden with `--cache <folder>`.

(Default: `null`)

## cache_polyfill_asts

If enabled, Phan will cache ASTs generated by the polyfill/fallback to disk
(except when running in the background as a language server/daemon)

ASTs generated by the native AST library (php-ast) are never cached,
because php-ast is faster than loading and unserializing data from the cache.

Disabling this is faster when the cache won't be reused,
e.g. if this would be run in a docker image without mounting the cache as a volume.

(Default: `true`)

## check_docblock_signature_param_type_match

If true, check to make sure the param types declared
in the doc-block (if any) matches the param types
declared in the method signature.

(Default: `true`)

## check_docblock_signature_return_type_match

If true, check to make sure the return type declared
in the doc-block (if any) matches the return type
declared in the method signature.

(Default: `true`)

## convergence_max_iterations

Maximum number of worklist iterations for --analyze-until-convergence.

(Default: `10`)

## convert_possibly_undefined_offset_to_nullable

If true, Phan will convert the type of a possibly undefined array offset to the nullable, defined equivalent.
If false, Phan will convert the type of a possibly undefined array offset to the defined equivalent (without converting to nullable).

(Default: `false`)

## enable_class_alias_support

If true, Phan will read `class_alias()` calls in the global scope, then

1. create aliases from the *parsed* files if no class definition was found, and
2. emit issues in the global scope if the source or target class is invalid.
   (If there are multiple possible valid original classes for an aliased class name,
   the one which will be created is unspecified.)

NOTE: THIS IS EXPERIMENTAL, and the implementation may change.

(Default: `false`)

## enable_extended_internal_return_type_plugins

Set this to true to enable the plugins that Phan uses to infer more accurate return types of `implode`, `json_decode`, and many other functions.

Phan is slightly faster when these are disabled.

(Default: `false`)

## enable_include_path_checks

Enable this to enable checks of require/include statements referring to valid paths.
The settings [`include_paths`](#include_paths) and [`warn_about_relative_include_statement`](#warn_about_relative_include_statement) affect the checks.

(Default: `false`)

## enable_inline_var_comments

If true (the default), Phan reads `/** @var T $x */` doc comments
(and `@phan-var`, `@phpstan-var`, `@psalm-var`) that are placed before a statement inside a function body or in the global scope,
as PHPStan and Psalm do. php-ast does not attach these doc comments to the AST, so Phan finds them in the file contents.

- Before an assignment (`$x = ...;`, `[$a, $b] = ...;`, `static $x;`, `global $x;`), the type is used for the assigned variable after the assignment.
  A nameless `/** @var T */` before `$x = ...;` applies to `$x`.
- Before a `foreach`, the types of the key and value variables are used inside of the loop.
- Before any other statement, the type of the named variable is set before the statement.
  A nameless `/** @var T */` before `return $x;` applies to `$x`.

Like `'@phan-var T $x';`, the annotated type replaces the inferred type of the variable.
A tag for a variable that is not defined is ignored in a function, and defines the variable in the global scope
(also `$this`, for templates that are included from a method).
In the global scope, the annotated variables are local to the file: other files don't see them.

This is not done when [`read_type_annotations`](#read_type_annotations) is false.

(Default: `true`)

## enable_internal_return_type_plugins

Set this to false to disable the plugins that Phan uses to infer more accurate return types of `array_map`, `array_filter`, and many other functions.

Phan is slightly faster when these are disabled.

(Default: `true`)

## error_prone_truthy_condition_detection

Set to true in order to attempt to detect error-prone truthiness/falsiness checks.

This is not suitable for all codebases.

(Default: `false`)

## exception_classes_with_optional_throws_phpdoc

Phan will not warn about lack of documentation of `@throws` for any of the configured classes or their subclasses.
This only matters when [`warn_about_undocumented_throw_statements`](#warn_about_undocumented_throw_statements) is true.
The default is the empty array (Don't suppress any warnings)

(E.g. `['RuntimeException', 'AssertionError', 'TypeError']`)

(Default: `[]`)

## force_full_analysis

Force a full re-analysis, ignoring the incremental manifest.
This is useful after major config changes or when the incremental analysis is misbehaving.

(Default: `false`)

## generic_types_enabled

Enable or disable support for generic templated
class types.

(Default: `true`)

## globals_type_map

Override to hardcode existence and types of (non-builtin) globals in the global scope.
Class names should be prefixed with `\`.

(E.g. `['_FOO' => '\FooClass', 'page' => '\PageClass', 'userId' => 'int']`)

(Default: `[]`)

## guess_unknown_parameter_type_using_default

Set this to true to make Phan guess that undocumented parameter types
(for optional parameters) have the same type as default values
(Instead of combining that type with `mixed`).

E.g. `function my_method($x = 'val')` would make Phan infer that `$x` had a type of `string`, not `string|mixed`.
Phan will not assume it knows specific types if the default value is `false` or `null`.

(Default: `false`)

## ignore_undeclared_functions_with_known_signatures

Set this to false to emit `PhanUndeclaredFunction` issues for internal functions that Phan has signatures for,
but aren't available in the codebase, or from Reflection.
(may lead to false positives if an extension isn't loaded)

If this is true(default), then Phan will not warn.

Even when this is false, Phan will still infer return values and check parameters of internal functions
if Phan has the signatures.

(Default: `true`)

## ignore_undeclared_variables_in_global_scope

If true, seemingly undeclared variables in the global
scope will be ignored.

This is useful for projects with complicated cross-file
globals that you have no hope of fixing.

(Default: `false`)

## include_paths

A list of [include paths](https://secure.php.net/manual/en/ini.core.php#ini.include-path) to check when checking if `require_once`, `include`, etc. are pointing to valid files.

To refer to the directory of the file being analyzed, use `'.'`
To refer to the project root directory, use \Phan\Config::getProjectRootDirectory()

(E.g. `['.', \Phan\Config::getProjectRootDirectory() . '/src/folder-added-to-include_path']`)

This is ignored if [`enable_include_path_checks`](#enable_include_path_checks) is not `true`.

(Default: `["."]`)

## included_extension_subset

This can be set to a list of extensions to limit Phan to using the reflection information of.
If this is a list, then Phan will not use the reflection information of extensions outside of this list.
The extensions loaded for a given php installation can be seen with `php -m` or `get_loaded_extensions(true)`.

Phan will not load reflection information or its bundled stubs for extensions outside of this set.
A stub that you configured in `autoload_internal_extension_signatures` is still loaded for an extension outside of this set
(e.g. for an extension that is available in production but not where Phan runs).
If you want to add stubs, see `autoload_internal_extension_signatures`.

If this is used, 'core', 'date', 'pcre', 'reflection', 'spl', and 'standard' will be automatically added.

When this is an array, [`ignore_undeclared_functions_with_known_signatures`](#ignore_undeclared_functions_with_known_signatures) will always be set to false.
(because many of those functions will be outside of the configured list)

Also see [`ignore_undeclared_functions_with_known_signatures`](#ignore_undeclared_functions_with_known_signatures) to warn about using unknown functions.

(Default: `null`)

## incremental_analysis

Enable incremental analysis to only re-analyze changed files and their dependents.
null = auto-detect (enabled for CLI mode, disabled for daemon/language server mode)
true = force enable, false = force disable

(Default: `null`)

## infer_default_properties_in_construct

When enabled, infer that the types of the properties of `$this` are equal to their default values at the start of `__construct()`.
This will have some false positives due to Phan not checking for setters and initializing helpers.
This does not affect inherited properties.

Set to true to enable.

(Default: `false`)

## inherit_phpdoc_types

If enabled, inherit any missing phpdoc for types from
the parent method if none is provided.

A constructor does not have to be compatible with the constructor
of the parent class, so it only inherits the phpdoc types of the
parameters with the same name, and only when it has an `@inheritDoc`
annotation.

NOTE: This step will only be performed if [`analyze_signature_compatibility`](#analyze_signature_compatibility) is also enabled.

(Default: `true`)

## internal_access_ignored_directory_list

A list of directories (relative to the project root) of code whose `@internal` tags Phan does not enforce,
with either value of [`internal_access_scope`](#internal_access_scope): a use of an `@internal` element is not reported if the declaration
that makes it `@internal` is in a file in one of these directories. That declaration is the element itself,
or the class of a method, property or constant that is only `@internal` because its class is.
The directories are matched like the ones of [`exclude_analysis_directory_list`](#exclude_analysis_directory_list).

E.g. `['vendor/phpunit/phpunit/']` for tests that call `$this->addToAssertionCount()`, which PHPUnit declares `@internal`.

(Default: `[]`)

## internal_access_scope

What `@internal` in a doc comment means for the code that may use the element.

- `'package'` (default since 6.1.0): the element may be used anywhere in the package that declares it,
  and in the namespace that declares it. This is how phpDocumentor defines the tag and how most libraries use it
  ("not a part of the public API").
  The package of an element is decided by the directory of the file that declares it:
  - a file in the vendor directory (`vendor`, or `config.vendor-dir` of `composer.json`) belongs to
    the Composer package that is installed in its directory;
  - a file in another directory of [`exclude_analysis_directory_list`](#exclude_analysis_directory_list)
    belongs to that directory (code that is parsed but not analyzed is code of somebody else);
  - any other file of the project belongs to the project.

  So a project may use its own `@internal` elements in all of its namespaces,
  and using an `@internal` element of a dependency is reported.
  An element may also be used in any namespace with the same root namespace (first segment, e.g. `Acme` of `Acme\Lib`),
  as with PHPStan and Psalm. The global namespace is not a root namespace.
- `'namespace'` (the default before 6.1.0): the element may only be used in the namespace that it is declared in
  (not in a namespace within that namespace).

This affects `PhanAccessMethodInternal`, `PhanAccessPropertyInternal`,
`PhanAccessClassInternal`, `PhanAccessClassConstantInternal` and `PhanAccessConstantInternal`.

To leave the `@internal` tags of a dependency unenforced, see [`internal_access_ignored_directory_list`](#internal_access_ignored_directory_list).

(Default: `"package"`)

## lazy_inherited_methods

Create the copies of inherited methods only when they are needed.
Classes inherit the methods of their parent classes as copies; a class extending a large base class
from a file excluded from analysis (e.g. a test framework) holds a copy of every method of that class.
With this option, such copies are created when a method is first looked up in that class,
which reduces memory and time on projects with many such classes. The output is unchanged.

This is disabled automatically in daemon mode and the language server, with dead code detection
or reference tracking, with --analyze-twice or --analyze-until-convergence, and when a plugin
implementing AnalyzeMethodCapability does not implement AnalyzeMethodSkipsInheritedCopiesCapability.
Phan says why on stderr only when this was set to true explicitly (here or with
PHAN_LAZY_INHERITED_METHODS=1). Set this to false to turn the option off.

(Default: `true`)

## max_literal_string_type_length

If a literal string type exceeds this length,
then Phan converts it to a regular string type.
This setting cannot be less than 50.

This setting can be overridden if users wish to store strings that are even longer than 50 bytes.

(Default: `200`)

## max_union_type_set_size

Maximum number of distinct types that may be tracked in a union before Phan summarizes it to generic
array/mixed types to conserve memory.

(Default: `1024`)

## maximum_recursion_depth

The maximum recursion depth that can be reached when analyzing the code.
This setting only takes effect when quick_mode is disabled.
A higher limit will make the analysis more accurate, but could possibly
make it harder to track the code bit where a detected issue originates.
As long as this is kept relatively low, performance is usually not affected
by changing this setting.

(Default: `2`)

## override_return_types

@deprecated Use [`track_all_inferred_types`](#track_all_inferred_types) instead.
Add types to all return types. Normally, Phan only adds inferred returned types when there is no `@return` type
or real return type signature. This setting can be disabled on individual methods by adding
`@phan-hardcode-return-type` to the doc comment.

Disabled by default. This is more useful with `--analyze-twice` and in conjunction with `PhoundPlugin` to
detect more callsite possibilities. See the [PR description](https://github.com/phan/phan/pull/4874) where
this setting was added for more details.

(Default: `false`)

## parent_constructor_required

A set of fully qualified class-names for which
a call to `parent::__construct()` is required.

(Default: `[]`)

## phpdoc_type_mapping

This setting maps case-insensitive strings to union types.

This is useful if a project uses phpdoc that differs from the phpdoc2 standard.

If the corresponding value is the empty string,
then Phan will ignore that union type (E.g. can ignore 'the' in `@return the value`)

If the corresponding value is not empty,
then Phan will act as though it saw the corresponding UnionTypes(s)
when the keys show up in a UnionType of `@param`, `@return`, `@var`, `@property`, etc.

This matches the **entire string**, not parts of the string.
(E.g. `@return the|null` will still look for a class with the name `the`, but `@return the` will be ignored with the below setting)

(These are not aliases, this setting is ignored outside of doc comments).
(Phan does not check if classes with these names exist)

Example setting: `['unknown' => '', 'number' => 'int|float', 'char' => 'string', 'long' => 'int', 'the' => '']`

(Default: `[]`)

## plugin_config

This can be used by third-party plugins that expect configuration.

E.g. this is used by `InvokePHPNativeSyntaxCheckPlugin`

(Default: `[]`)

## plugins

A list of plugin files to execute.

Plugins which are bundled with Phan can be added here by providing their name (e.g. `'AlwaysReturnPlugin'`)

Documentation about available bundled plugins can be found [here](https://github.com/phan/phan/tree/v6/.phan/plugins).

Alternately, you can pass in the full path to a PHP file with the plugin's implementation (e.g. `'vendor/phan/phan/.phan/plugins/AlwaysReturnPlugin.php'`)

(Default: `[]`)

## prefer_narrowed_phpdoc_param_type

If true, make narrowed types from phpdoc params override
the real types from the signature, when real types exist.
(E.g. allows specifying desired lists of subclasses,
 or to indicate a preference for non-nullable types over nullable types)

Affects analysis of the body of the method and the param types passed in by callers.

(*Requires [`check_docblock_signature_param_type_match`](#check_docblock_signature_param_type_match) to be true*)

(Default: `true`)

## prefer_narrowed_phpdoc_return_type

(*Requires [`check_docblock_signature_return_type_match`](#check_docblock_signature_return_type_match) to be true*)

If true, make narrowed types from phpdoc returns override
the real types from the signature, when real types exist.

(E.g. allows specifying desired lists of subclasses,
or to indicate a preference for non-nullable types over nullable types)

This setting affects the analysis of return statements in the body of the method and the return types passed in by callers.

(Default: `true`)

## processes

The number of processes to fork off during the analysis
phase.

(Default: `1`)

## quick_mode

If true, this runs a quick version of checks that takes less
time at the cost of not running as thorough
of an analysis. You should consider setting this
to true only when you wish you had more **undiagnosed** issues
to fix in your code base.

In quick-mode the scanner doesn't rescan a function
or a method's code block every time a call is seen.
This means that the problem here won't be detected:

```php
<?php
function test($arg):int {
    return $arg;
}
test("abc");
```

This would normally generate:

```
test.php:3 PhanTypeMismatchReturn Returning type string but test() is declared to return int
```

The initial scan of the function's code block has no
type information for `$arg`. It isn't until we see
the call and rescan `test()`'s code block that we can
detect that it is actually returning the passed in
`string` instead of an `int` as declared.

(Default: `false`)

## read_magic_method_annotations

If disabled, Phan will not read docblock type
annotation comments for `@method`.

Note: [`read_type_annotations`](#read_type_annotations) must also be enabled.

(Default: `true`)

## read_magic_property_annotations

If disabled, Phan will not read docblock type
annotation comments for `@property`.

- When enabled, in addition to inferring existence of magic properties,
  Phan will also warn when writing to `@property-read` and reading from `@property-read`.
Phan will warn when writing to read-only properties and reading from write-only properties.

Note: [`read_type_annotations`](#read_type_annotations) must also be enabled.

(Default: `true`)

## read_mixin_annotations

If disabled, Phan will not read docblock type
annotation comments for `@mixin`.

Note: [`read_type_annotations`](#read_type_annotations) must also be enabled.

(Default: `true`)

## read_type_annotations

If disabled, Phan will not read docblock type
annotation comments (such as for `@return`, `@param`,
`@var`, `@suppress`, `@deprecated`) and only rely on
types expressed in code.

(Default: `true`)

## runkit_superglobals

A custom list of additional superglobals and their types. **Only needed by projects using runkit/runkit7.**

(Corresponding keys are declared in `runkit.superglobal` ini directive)

[`globals_type_map`](#globals_type_map) should be set for setting the types of these superglobals.
E.g `['_FOO']`;

(Default: `[]`)

## simplify_ast

If true, then before analysis, try to simplify AST into a form
which improves Phan's type inference in edge cases.

This may conflict with [`dead_code_detection`](#dead_code_detection).
When this is true, this slows down analysis slightly.

E.g. rewrites `if ($a = value() && $a > 0) {...}`
into `$a = value(); if ($a) { if ($a > 0) {...}}`

Defaults to true as of Phan 3.0.3.
This still helps with some edge cases such as assignments in compound conditions.

(Default: `true`)

## track_all_inferred_types

If enabled, Phan will accumulate all inferred concrete types alongside declared types
for properties. For example, if a property is declared as an interface type and assigned
a concrete implementation, Phan will track both the interface and concrete type
(e.g. OutputInterface|ConsoleOutput rather than just OutputInterface).

This also enables the return type override behavior (subsuming the deprecated
[`override_return_types`](#override_return_types) setting): Phan will add inferred types to all return types,
even if a `@return` type or real return type signature exists.
This can be disabled on individual methods by adding `@phan-hardcode-return-type` to the doc comment.

This is more useful with `--analyze-twice` and in conjunction with `PhoundPlugin` to
detect more callsite possibilities.

(Default: `false`)

## use_tentative_return_type

If enabled, Phan will use the php 8.1+ tentative return types available for PHP and extensions.

(Default: `true`)

## warn_about_relative_include_statement

Enable this to warn about the use of relative paths in `require_once`, `include`, etc.
Relative paths are harder to reason about, and opcache may have issues with relative paths in edge cases.

This is ignored if [`enable_include_path_checks`](#enable_include_path_checks) is not `true`.

(Default: `false`)

## warn_about_undocumented_exceptions_thrown_by_invoked_functions

If enabled (and [`warn_about_undocumented_throw_statements`](#warn_about_undocumented_throw_statements) is enabled),
Phan will warn about function/closure/method invocations that have `@throws`
that aren't caught or documented in the invoking method.

(Default: `false`)

## warn_about_undocumented_throw_statements

If enabled, warn about throw statement where the exception types
are not documented in the PHPDoc of functions, methods, and closures.

(Default: `false`)

# Analysis (of a PHP Version)

These settings affect the way that Phan analyzes your project.
The values you will want depend on what PHP versions you are checking for compatibility with.

## minimum_target_php_version

The PHP version that will be used for feature/syntax compatibility warnings.

Supported values: `'8.1'`, `'8.2'`, `'8.3'`, `'8.4'`, `'8.5'`, `'8.6'`, `null`.
If this is set to `null`, Phan will first attempt to infer the value from
the project's composer.json's `{"require": {"php": "version range"}}` if possible.
If that could not be determined, then Phan assumes `target_php_version`.

(Default: `null`)

## polyfill_parse_all_element_doc_comments

Make the tolerant-php-parser polyfill generate doc comments
for all types of elements, even if php-ast wouldn't (for an older PHP version)

(Default: `true`)

## pretend_newer_core_methods_exist

Default: true. If this is set to true,
and `target_php_version` is newer than the version used to run Phan,
Phan will act as though functions added in newer PHP versions exist.

NOTE: Currently, this only affects `Closure::fromCallable()`

(Default: `true`)

## target_php_version

The PHP version that the codebase will be checked for compatibility against.
For best results, the PHP binary used to run Phan should have the same PHP version.
(Phan relies on Reflection for some types, param counts,
and checks for undefined classes/methods/functions)

Supported values: `'8.1'`, `'8.2'`, `'8.3'`, `'8.4'`, `'8.5'`, `'8.6'`, `null`.
If this is set to `null`,
then Phan assumes the PHP version which is closest to the minor version
of the php executable used to execute Phan.

(Default: `null`)

# Type Casting

These configuration settings affect the rules Phan uses to check if a given type can be cast to another type.
These affect what issues will be emitted, as well as the types that Phan will infer for elements.

## array_casts_as_null

If enabled, allow any array-like type to be cast to null.
This is an incremental step in migrating away from [`null_casts_as_any_type`](#null_casts_as_any_type).
If [`null_casts_as_any_type`](#null_casts_as_any_type) is true, this has no effect.

(Default: `false`)

## null_casts_as_any_type

If enabled, null can be cast to any type and any
type can be cast to null. Setting this to true
will cut down on false positives.

(Default: `false`)

## null_casts_as_array

If enabled, allow null to be cast as any array-like type.

This is an incremental step in migrating away from [`null_casts_as_any_type`](#null_casts_as_any_type).
If [`null_casts_as_any_type`](#null_casts_as_any_type) is true, this has no effect.

(Default: `false`)

## scalar_array_key_cast

If enabled, any scalar array keys (int, string)
are treated as if they can cast to each other.
E.g. `array<int,stdClass>` can cast to `array<string,stdClass>` and vice versa.
Normally, a scalar type such as int could only cast to/from int and mixed.

(Default: `false`)

## scalar_implicit_cast

If enabled, scalars (int, float, bool, string, null)
are treated as if they can cast to each other.
This does not affect checks of array keys. See [`scalar_array_key_cast`](#scalar_array_key_cast).

(Default: `false`)

## scalar_implicit_partial

If this has entries, scalars (int, float, bool, string, null)
are allowed to perform the casts listed.

E.g. `['int' => ['float', 'string'], 'float' => ['int'], 'string' => ['int'], 'null' => ['string']]`
allows casting null to a string, but not vice versa.
(subset of [`scalar_implicit_cast`](#scalar_implicit_cast))

(Default: `[]`)

## strict_array_checking

If enabled, Phan will warn about possibly invalid array offsets in unions containing
both array shape types and generic mixed array types.
When disabled (default), Phan is more lenient and only warns if the offset is invalid
across all union members. This avoids false positives when an array can be a generic
mixed array (which accepts any key) or a shape with specific keys.

(Default: `false`)

## strict_method_checking

If enabled, Phan will warn if **any** type in a method invocation's object
is definitely not an object,
or if **any** type in an invoked expression is not a callable.
Setting this to true will introduce numerous false positives
(and reveal some bugs).

(Default: `false`)

## strict_object_checking

If enabled, Phan will warn if **any** type of the object expression for a property access
does not contain that property.

(Default: `false`)

## strict_param_checking

If enabled, Phan will warn if **any** type in the argument's union type
cannot be cast to a type in the parameter's expected union type.
Setting this to true will introduce numerous false positives
(and reveal some bugs).

(Default: `false`)

## strict_property_checking

If enabled, Phan will warn if **any** type in a property assignment's union type
cannot be cast to a type in the property's declared union type.
Setting this to true will introduce numerous false positives
(and reveal some bugs).

(Default: `false`)

## strict_return_checking

If enabled, Phan will warn if **any** type in a returned value's union type
cannot be cast to the declared return type.
Setting this to true will introduce numerous false positives
(and reveal some bugs).

(Default: `false`)

# Dead Code Detection

These settings affect how Phan will track what elements are referenced to warn about them.

## assume_real_types_for_internal_functions

If enabled, Phan will act as though it's certain of real return types of a subset of internal functions,
even if those return types aren't available in reflection (real types were taken from php 8.4).

(Default: `false`)

## constant_variable_detection

Set to true in order to attempt to detect variables that could be replaced with constants or literals.
(i.e. they are declared once (as a constant expression) and never modified)
This is almost entirely false positives for most coding styles.

This is intended to be used to check for bugs where a variable such as a boolean was declared but is no longer (or was never) modified.

(Default: `false`)

## dead_code_detection

Set to true in order to attempt to detect dead
(unreferenced) code. Keep in mind that the
results will only be a guess given that classes,
properties, constants and methods can be referenced
as variables (like `$class->$property` or
`$class->$method()`) in ways that we're unable
to make sense of.

To more aggressively detect dead code,
you may want to set [`dead_code_detection_prefer_false_negative`](#dead_code_detection_prefer_false_negative) to `false`.

(Default: `false`)

## dead_code_detection_prefer_false_negative

If true, the dead code detection rig will
prefer false negatives (not report dead code) to
false positives (report dead code that is not
actually dead).

In other words, the graph of references will have
too many edges rather than too few edges when guesses
have to be made about what references what.

(Default: `true`)

## dead_code_detection_treat_never_type_as_unreachable

When this is true, treat a phpdoc or real type
of 'never' as unreachable.

Disabling this may avoid some false positives.

(Default: `true`)

## force_tracking_references

Set to true in order to force tracking references to elements
(functions/methods/consts/protected).

[`dead_code_detection`](#dead_code_detection) is another option which also causes references
to be tracked.

(Default: `false`)

## redundant_condition_detection

Set to true in order to attempt to detect redundant and impossible conditions.

This has some false positives involving loops,
variables set in branches of loops, and global variables.

(Default: `false`)

## unused_variable_detection

Set to true in order to attempt to detect unused variables.
[`dead_code_detection`](#dead_code_detection) will also enable unused variable detection.

This has a few known false positives, e.g. for loops or branches.

(Default: `false`)

## unused_variable_detection_assume_override_exists

Set to true in order to emit issues such as `PhanUnusedPublicMethodParameter` instead of `PhanUnusedPublicNoOverrideMethodParameter`
(i.e. assume any non-final non-private method can have overrides).
This is useful in situations when parsing only a subset of the available files.

(Default: `false`)

## warn_about_redundant_use_namespaced_class

Enable this to warn about harmless redundant use for classes and namespaces such as `use Foo\bar` in namespace Foo.

Note: This does not affect warnings about redundant uses in the global namespace.

(Default: `false`)

# Output

These settings will affect how the issues that Phan detects will be output,
as well as how Phan will warn about being misconfigured.

## color_issue_messages_if_supported

Enable this to automatically use colorized phan output for the 'text' output format if the terminal supports it.
Alternately, set PHAN_ENABLE_COLOR_OUTPUT=1.
This config setting can be overridden with NO_COLOR=1 or PHAN_DISABLE_COLOR_OUTPUT=1.

(Default: `false`)

## color_scheme

Allow overriding color scheme in `.phan/config.php` for printing issues, for individual types.

See the keys of `Phan\Output\Colorizing::STYLES` for valid color names,
and the keys of `Phan\Output\Colorizing::DEFAULT_COLOR_FOR_TEMPLATE` for valid color names.

E.g. to change the color for the file (of an issue instance) to red, set this to `['FILE' => 'red']`

E.g. to use the terminal's default color for the line (of an issue instance), set this to `['LINE' => 'none']`

(Default: `[]`)

## disable_suggestions

Set this to true to disable suggestions for what to use instead of undeclared variables/classes/etc.

(Default: `false`)

## hide_issue_column

If true, then hide the issue's column in plaintext and pylint output printers.
Note that phan only knows the column for a tiny subset of issues.

(Default: `false`)

## max_verbose_snippet_length

In `--output-mode=verbose`, refuse to print lines of context that exceed this limit.

(Default: `1000`)

## skip_missing_tokenizer_warning

By default, Phan will warn if the 'tokenizer' module isn't installed and enabled.

(Default: `false`)

## skip_slow_php_options_warning

By default, Phan will log error messages to stdout if PHP is using options that slow the analysis.
(e.g. PHP is compiled with `--enable-debug` or when using Xdebug)

(Default: `false`)

## skip_unknown_config_settings_warning

By default, Phan prints a warning to stderr for each setting of `.phan/config.php`
(or of the file passed to `--config-file`) that it does not know,
such as a misspelled setting or a setting that was removed from Phan.
Set this to true to hide these warnings (e.g. for settings that a third party plugin reads).
Settings of plugins in [`plugin_config`](#plugin_config) are never reported.

(Default: `false`)

## suggestion_check_limit

Phan will give up on suggesting a different name in issue messages
if the number of candidates (for a given suggestion category) is greater than `suggestion_check_limit`.

Set this to `0` to disable most suggestions for similar names, and only suggest identical names in other namespaces.
Set this to `PHP_INT_MAX` (or other large value) to always suggest similar names and identical names in other namespaces.

Phan will be a bit slower when this config setting is large.
A lower value such as 50 works for suggesting misspelled classes/constants in namespaces,
but won't give you suggestions for globally namespaced functions.

(Default: `1000`)
