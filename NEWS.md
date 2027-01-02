## Phan NEWS

Phan 6.1.2-dev
--------------

New features:
- Add `--cache <folder>` and the `cache_directory` config setting to choose where Phan caches polyfill ASTs. Relative paths are resolved against the project root. ([#4739](https://github.com/phan/phan/issues/4739))

Bug fixes:
- `PrintfCheckerPlugin` understands the additions of PHP 8.0 to `printf()` and related functions: the specifiers `%h` and `%H`, and `*` as the width or precision (`%*d`, `%.*f`, `%1$*2$.*3$f`), which reads it from an argument.
  - Such format strings gave false positives such as `PhanPluginPrintfNoSpecifiers` and `PhanPluginPrintfUnusedArgument`. A missing argument, or a width or precision that is not an `int` (a `ValueError` in PHP), is now reported. ([#4129](https://github.com/phan/phan/issues/4129), [#4330](https://github.com/phan/phan/issues/4330), [#4331](https://github.com/phan/phan/issues/4331))
  - Fix running out of memory for a `sprintf()` call with a large literal as the width for `*`.
- `PrintfCheckerPlugin` accepts the padding, alignment and sign specifiers of a format string in any order and number, as PHP does (`%-+5d`, `%+'x5d`, `%+0*d`). Such format strings gave the same false positives, and a large width in them could make Phan run out of memory.
- Report an issue such as `PhanTypeMismatchArgumentInternal` only once for the same expression, line and expected type when a method is analyzed again with other argument types and Phan infers another type for the expression. The issue with the shortest message is reported. ([#5750](https://github.com/phan/phan/issues/5750), [#5910](https://github.com/phan/phan/pull/5910))
  - Plugins can mark any part of an issue template to be ignored when Phan checks for duplicate issues, e.g. `{TYPE:nodedup}`.
  - This also merges issues that are not duplicates in two cases. A parameter without a type that gets different wrong types from several callers: for `function f($x) { return strlen($x); }` called as `f([1])` and `f(1.5)`, Phan reported one issue per argument type on the line of `strlen()`, and now reports one. And the same expression twice on one line with different inferred types.

Dec 19 2026, Phan 6.1.1
-----------------------

Bug fixes:
- Fix false positive `PhanAttributeWrongTarget` for `#[\Override]` on a class constant or enum case when Phan runs on PHP 8.5 or older, and on a property when Phan runs on PHP 8.3 or 8.4. `PhanCompatibleOverrideAttribute` still reports such a use when `target_php_version` is older than 8.6 (class constants) or 8.5 (properties).
- Fix false positives such as `PhanTypeMismatchArgumentNullable` for a property that was assigned through a static property (`self::$instance->id = $id; f(self::$instance->id);`) when the static property was not assigned or checked earlier in the function. The property now has the assigned type until the static property changes, as it already did after `if (self::$instance !== null)`. With `redundant_condition_detection`, `isset(self::$instance)` after such an assignment is now reported as `PhanRedundantCondition` when the static property has a declared type and no default value: the assignment throws if the property is not initialized.
- Fix a missed report and a false positive after a call whose body writes a property of the object in a static property (`self::$instance->id = null;` in `self::clear()`). The caller kept the type it had inferred for `self::$instance->id`: `self::$instance->id = 'x'; self::clear(); f(self::$instance->id);` was not reported, and after `self::$instance->id = null; self::load();` the property was reported as `null` (`PhanTypeMismatchArgumentReal`). What was inferred is now widened or forgotten after the call, as for `$this->a->id`: for the property that the body assigns, increments or unsets, and for every property of the object when the body calls a method on it. The type inferred for the static property itself is kept.
- Fix false positives and missed reports for a static property after a call in `quick_mode`. The bodies of called functions and methods are not kept there, so what the caller had inferred for `self::$prop`, or for a property of the object in it, survived every call: `if (self::$map !== null) { return self::$map; } self::init(); return self::$map;` was reported as returning `null` (`PhanTypeMismatchReturnReal`). The file of the called function or method is now parsed again, once, to find the static properties that its bodies write. That is done only for a call in a scope where a type is inferred for a static property. The results are those without `quick_mode`.
- Fix false positives after `@psalm-assert` and `@phpstan-assert` (and the `-assert-if-true` and `-assert-if-false` tags, the `@phan-` ones included) when a generic array such as `list<mixed>` or `array<string,mixed>` is asserted to be an `iterable<T>` or another generic array: Phan replaced its type with the asserted one. The array now keeps its kind and gets the asserted element type: a `list<mixed>` asserted to be an `iterable<Foo>` is a `list<Foo>`, where it was an `iterable<Foo>` that `count()` and `array_values()` reject (`PhanTypeMismatchArgumentInternal`), and a `list<Foo>` asserted to be a `non-empty-list` is a `non-empty-list<Foo>`, where it was a `non-empty-list<mixed>`. A `string` asserted to be `callable` is a `callable-string`, and an object with a declared type that is asserted to be an `iterable<T>` is of both types: a `\Countable` is a `\Countable&\Traversable<T>`. ([#5898](https://github.com/phan/phan/issues/5898))
- Fix false positives such as `PhanTypeMismatchArgumentReal` for the key of `foreach` over an object that is a `\Traversable` of unknown kind: a `\Countable` after `instanceof \Traversable`, a `\Countable&\Traversable<int,Foo>`, or an interface that extends only `\Traversable`. Phan took the key to be the name of a property (`string`, also as the real type). The keys and values of an intersection type now come from its `\Traversable` parts. The key of an object of a class that is not a `\Traversable` is still a `string`, but with the real type `string` only if the class is final: an object of a subclass can be a `\Traversable` with other keys. A wrong use of such a key is now reported as e.g. `PhanTypeMismatchArgument` where it was `PhanTypeMismatchArgumentReal`. In a union such as `array<int,string>|\Traversable`, the unknown keys of the `\Traversable` are no longer left out: the key is `int|mixed`, where it was `int`.
- Fix false positives such as `PhanRedundantCondition` for `array_is_list([...$x])` when the keys of `$x` are known to be `int` from phpdoc only, or are not known: `@param list<string>` or `@param array{0:string}` on an `array` or `iterable` parameter, a `\Traversable`, a value of unknown type. The spread operator keeps string keys, so the real type of the array is now `array` and not `list` or an array shape; its inferred type is still a list or the array shape. A wrong use of a key of such an array is now reported as e.g. `PhanTypeMismatchArgument` where it was `PhanTypeMismatchArgumentReal`. The array is still a real list when the real types of the unpacked values have `int` keys (`array_values($x)`, `explode()`, a literal list). Also, the key and value of `foreach` over an `\IteratorAggregate` no longer get real types from the methods of an iterator class that `getIterator()` returns in phpdoc only (`@return MyIterator` on `getIterator(): \Traversable`; `\ArrayObject`, whose `getIterator()` really returns `\Iterator`) or as one of several classes (`getIterator(): MyIterator|\ArrayIterator`). The value of `foreach` over `$b ? $x : [1]` no longer has the real type `1` when the values of `$x` are known from phpdoc only.

Dec 17 2026, Phan 6.1.0
-----------------------

Highlights:
- PHP 8.6 support: partial function application, readonly property defaults, `#[\Override]` on class constants, and the 8.6 deprecations and function signatures (`target_php_version` `'8.6'`).
- `@internal` now means internal to the package (see the first backwards incompatible change below).
- New `LaravelPlugin` for Laravel applications, including Eloquent models, scopes and relations.
- Phan reads most PHPStan and Psalm annotations: `@phpstan-param`/`-return`/`-var`, type aliases, assertions, `@param-out`, and type syntax such as `int<1, 10>` and `list{int, string}`.
- An inline `/** @var T $x */` comment on a statement sets the type of the variable.
- `phan --init` generates a working config for more projects from `composer.json`, the installed packages and the directory tree.
- `lazy_inherited_methods` is on by default, which cuts time and memory on code bases with many classes that extend excluded code, such as test classes.

Backwards incompatible changes:
- **`@internal` now means internal to the package, not to the namespace.** The new config setting `internal_access_scope` (default `'package'`) selects the meaning.
  - A use of a project's own `@internal` element in another namespace of the project is no longer reported (`PhanAccessMethodInternal` and related issues), so some suppressions may become unused.
  - A use of a dependency's `@internal` element is still reported, now also for members inherited from it (`$this->addToAssertionCount()` in a test). Add a copied library to `exclude_analysis_directory_list` to treat it as a dependency. Code in the same root namespace (`Acme\Tools` and `Acme\Lib`) may always use the element, also from another package.
  - To leave the `@internal` tags of a dependency unenforced, list its directory in the new config setting `internal_access_ignored_directory_list` (e.g. `['vendor/phpunit/phpunit/']`, which `phan --init` generates when PHPUnit is installed).
  - To keep the old meaning, set `'internal_access_scope' => 'namespace'` in `.phan/config.php`.
- **`included_extension_subset` now also applies to Phan's bundled stubs** (`internal/stubs`), so uses of an unlisted extension that is not loaded are now reported. Stubs in `autoload_internal_extension_signatures` are still loaded.
- **A direct call of an unavailable internal function is reported again as `PhanUndeclaredFunction`** when `ignore_undeclared_functions_with_known_signatures` is `false` (implied by `included_extension_subset`). Calls guarded by `function_exists()` are not reported.
- **Plugin API: `emitPluginIssue()` and `PluginV3::emitIssue()` now return the `IssueInstance` instead of `void`.** A plugin that overrides them with return type `void` must change it.

New features:
- Add `LaravelPlugin` for Laravel applications, which `phan --init` enables when `composer.json` requires `laravel/framework`. It reads the configuration and framework files statically and never runs them.
  - The global facade aliases (`\DB`, `\Log`, ...) are known from the framework, `config/app.php` and the installed packages.
  - Infer `Illuminate\Auth\AuthManager` for `auth()`, the user model of `config/auth.php` for `user()`, the bound class for container keys in `app()`/`App::make()`, and `Illuminate\Support\Carbon` for `now()`/`today()`.
  - `abort_if()`, `abort_unless()`, `throw_if()` and `throw_unless()` narrow their condition for the code after them.
- Plugins can register class aliases with `CodeBase::addClassAliasFromPlugin()` in `beforeAnalyze()`, whether or not `enable_class_alias_support` is set.
- `LaravelPlugin` understands Eloquent with Laravel 11 and newer: calls a model forwards to its query builder are checked and typed (`User::find(1)` is `?User`), also for custom builder classes and methods a model only gets from `@mixin`.
  - Local scopes (`scopeActive()` and `#[Scope]` methods) are callable on the model and its builders with checked arguments, and `#[Scope]` methods no longer give `PhanStaticCallToNonStatic` and related issues.
  - Relation properties (`$user->posts` for `posts(): HasMany`) get the relation's result type, and `parent::`, `self::` and `static::` calls in a model subclass use late static binding.
  - Writes of scalars, null or `DateTimeInterface` to a model's `@property`, and of any value to an attribute with a cast or set mutator, are no longer reported as `PhanTypeMismatchProperty`.
- Add plugin capabilities `MagicMethodCapability` (the method that handles a call PHP sends to `__call()`/`__callStatic()`) and `MagicPropertyCapability` (the type of a property read through `__get()`).
- Read `/** @var T $x */` doc comments before a statement in a function body or the global scope (also `@phan-var`, `@phpstan-var`, `@psalm-var`): the annotated type replaces the inferred type of the variable.
  - A nameless `/** @var T */` applies to the variable assigned or returned by the next statement. In the global scope a tag can define a variable, including `$this` in a template.
  - Such a comment before a closure or function is no longer read as a tag of that declaration, so `PhanUnextractableAnnotation` is no longer reported for it.
  - Add config setting `enable_inline_var_comments` (default `true`) to turn this off.
- Do not report issues in a branch of a PHP version check (`if (\PHP_VERSION_ID < 80000)`, `version_compare(PHP_VERSION, ...)`) that cannot run on any version from `minimum_target_php_version` to `target_php_version`. The branch is still analyzed.
- Fix false positive `PhanUndeclaredMethod` and `PhanPossiblyUndeclaredMethod` for a call guarded by `method_exists($x, 'name')` on a variable, `$this`, a property of `$this` or a class.
- `$x instanceof $class` now narrows `$x` when `$class` is a `class-string<T>`.
- Read the return type of a closure or callable type with type arguments, `?` or an array shape without parentheses (`Closure(): ?string`). A `|` after it is not part of the return type.
- Read `interface-string`, `trait-string`, `enum-string`, `closed-resource` and `finite-float`, `covariant`/`contravariant` before a type argument, and `*` and `$this` as type arguments (`Builder<*>`) in doc comments.
- Read string literal types with `<`, `>`, `|` or other printable characters (`'fundamentals@framework'`) in doc comments; Phan shows such characters escaped. A type alias followed by stray text is now `PhanUnextractableAnnotationSuffix`.
- Read an intersection of array shapes (`array{id: string}&array{name: string}`) as one merged shape.
- Read `{` and `}` in the quoted key of an array shape (`array{'{DAV:}displayname': string}`).
- Read `@psalm-type`, `@phpstan-type` and `@phan-type` with the type on the line after `Name =`.
- Read pseudo-types with a `-` in their name that Phan has no type for (`view-string`, `literal-int`) as the type their last part names, or `mixed`; some get a closer type (`stringable-object` is `Stringable`).
- Report `PhanCommentUnknownPseudoType` for a `-` pseudo-type that is not known but is close to a known one (`non-emtpy-string`).
- Read `int<1, 10>` as an int range like `int-range<1, 10>`, with `min` and `max` for open bounds (`int<1, max>` is `positive-int`). Ranges can now be used where `int` is expected, and `int` where a range is expected.
- Read `int-mask<1, 2, 4>` as the combinations of its flags and `int-mask-of<Foo::FLAG_*>` as `int`.
- Infer `int|string` for `key-of<Foo::MAP>` instead of `int|string|null`.
- Read `list{int, string}`, `non-empty-list{int}` and `non-empty-array{id: int}` as array shapes.
- Read a space before the `?` of an optional array shape key (`array{files ?: list<string>}`) and `//` comments in multi-line types.
- Read PHPStan's `__benevolent<int|false>` as the union type inside it.
- Infer `positive-int` for `imagesx()` and `imagesy()`.
- `@phpstan-assert-if-true` and `@phpstan-assert-if-false` (and the `phan-` and `psalm-` forms) on a non-static method can now narrow `$this` or a property of `$this` (`@phpstan-assert-if-true !null $this->file`).
- Read `@phpstan-assert` and `@psalm-assert` with a type like `@phan-assert`. A template type only used in such an assertion is no longer `PhanTemplateTypeNotUsedInFunctionReturn`.
- Read `@template-extends`, `@template-implements`, `@phpstan-extends`, `@phpstan-implements`, `@psalm-extends` and `@psalm-implements` like `@extends` and `@implements`.
- Accept `@throws void` for a function that throws nothing.
- Read `@phpstan-require-extends` and `@phpstan-require-implements` on a trait like `@require-extends` and `@require-implements`.
- A call does not return when its conditional return type resolves to `never` for its arguments, e.g. `@return ($args is array{exit: false} ? void : never)`, when those arguments are constant or omitted.
- Read `@phpstan-param`, `@phpstan-var` and `@phpstan-return` (also conditional return types) and the `@psalm-` forms as replacing the plain annotation, instead of combining types and reporting `PhanCommentDuplicateParam`. `@phpstan-template` is read like `@template`.
- Ignore a `@phpstan-param`, `@phpstan-var` or `@phpstan-return` that names an undeclared class (usually an unknown type alias) and use the plain annotation, instead of reporting `PhanUndeclaredTypeParameter` and similar issues.
- Read `@use Trait<T>` (also `@phpstan-use`, `@psalm-use`, `@template-use`) from the doc comment of a `use Trait;` statement, fixing false positives `PhanGenericMissingParameters` and `PhanInvalidCommentForDeclarationType`.
- Parse more PHPStan/Psalm type syntax: quoted array shape keys, shapes with `...`, whitespace inside shapes, `number`, `numeric`, `non-negative-int`, `non-positive-int`, `numeric-string`, `literal-string`, `truthy-string`, class constant types (as `mixed`) and double-quoted strings.
- Support PHPStan and Psalm type aliases: `@phpstan-type`, `@psalm-type`, `@phpstan-import-type`, `@psalm-import-type` and `@phan-import-type`. An import that cannot be resolved is reported as `PhanCommentUnextractableTypeAlias`.
- Support `@phpstan-assert-if-true`, `@phpstan-assert-if-false`, `@psalm-assert-if-true` and `@psalm-assert-if-false` for a parameter, and add `@phan-assert-if-true` and `@phan-assert-if-false`.
- Support `@immutable` and `@psalm-immutable` on classes and properties as aliases of `@phan-immutable`.
- Add `PhanAccessGetOnlyVirtualProperty` (critical) for a write to a virtual property with a `get` hook and no `set` hook, such as `$o->area = 1`, which PHP rejects.
- Add `PhanReservedClassName` (critical) for a class, import alias, `extends`/`implements` target or qualified type that uses a name PHP reserves for its types, such as `class int {}`.
- Analyze the second argument of `clone($obj, ['prop' => $value])` (PHP 8.5): each string-keyed entry is checked as an assignment to the property of the new object, with `PhanUndeclaredProperty`, `PhanTypeMismatchProperty` and the access checks.
- Report `PhanTypeMismatchArgumentInternal` for a `clone()` properties argument that is not an array, and count those properties as written for dead code detection.
- Support partial function application (PHP 8.6) such as `f(1, ?)`: the result is a closure of the remaining parameters and bound arguments are checked. Add `PhanCompatiblePartialApplication` (critical) for `minimum_target_php_version` older than 8.6. With php-ast 1.1.4, Phan re-parses the files that use partial application to recover its arguments; it uses AST version 130 automatically once a php-ast release with it is installed.
- Add `PhanInvalidMagicMethodSignature` (critical) for magic method signatures that are fatal errors in PHP, `PhanMagicMethodNonPublic` for a non-public magic method (not for `__construct()`, `__destruct()` and `__clone()`), and `PhanDeprecatedNullableDebugInfoReturnType` for `__debugInfo(): ?array` (PHP 8.6).
- Add `PhanAccessOverridesFinalProperty` (critical) for a redeclaration of a `final` property of an ancestor, including an implicitly final `private(set)` property.
- Emit `PhanPropertyHookFinalOverride` for a hook that is `final` in an ancestor, `PhanClassContainsAbstractMethod` for an unimplemented abstract hook, and `PhanCommentOverrideOnNonOverrideMethod` for a hook with `#[\Override]` that overrides nothing.
- `PhanPropertyHookIncompatibleParamType` is now also emitted when a `set` hook parameter type does not accept every type of the property or only one of them is typed. The message names the property.
- `PhanPropertyHookWithDefaultValue` now follows PHP's definition of a virtual property. Emit `PhanInvalidNode` for a hook without a body in a non-abstract property. Hook attributes are now recorded.
- Fix false positive `PhanIncompatibleCompositionProp` for a hooked property inherited from both a parent class and an interface or trait.
- Support casts, first-class callables and partial application in constant expressions (PHP 8.5/8.6), e.g. `const F = strlen(...);`. Add `PhanCompatibleCastInConstExpression` and `PhanCompatibleFirstClassCallableInConstExpression` (critical).
- `PhanCompatibleClosureInConstExpression` is now also emitted for the defaults of parameters that are not promoted properties.
- Allow any expression as a static variable initializer when `target_php_version` is 8.3 or newer, and add `PhanCompatibleStaticVariableInitializer` (critical) for older `minimum_target_php_version`. Variables in the initializer now count as used.
- Report `PhanInvalidConstantExpression` for `static::class`, `new static`, argument unpacking, `(object)` casts in class constants and property defaults, and other calls that PHP rejects in constant expressions.
- Report the functions, methods and constants deprecated in PHP 8.6 (such as `is_double()`, `spl_object_hash()` and `SORT_LOCALE_STRING`) when `target_php_version` is 8.6 or newer, whatever PHP version runs Phan.
- Add `PhanDeprecatedReservedName` for a function, class or class constant named `let`, `is`, `readonly` or `namespace` where PHP 8.6 deprecates it, when `target_php_version` is 8.6 or newer.
- Support `#[\Override]` on class constants and enum cases (PHP 8.6), with `PhanCommentOverrideOnNonOverrideConstant` when nothing is overridden and `PhanCompatibleOverrideAttribute` for older `target_php_version`. Trait constants are checked per using class.
- Support default values of readonly properties (PHP 8.6): assigning one in the constructor is `PhanAccessReadOnlyPropertyMultipleTimes`. Add `PhanCompatibleReadonlyPropertyDefault` (critical) for `minimum_target_php_version` older than 8.6.
- Support writes to properties of an object in a constant (PHP 8.6), such as `OBJ->prop = 1`. For older `minimum_target_php_version`, `PhanInvalidWriteToTemporaryExpression` is now reported for all such writes, not only `unset()`.
- Add `PhanDeprecatedReturnInFinally` for a `return` in a `finally` block when `target_php_version` is 8.6 or newer.
- Add the signatures of the functions and methods added or changed in PHP 8.6 (such as `clamp()` and `ReflectionProperty::isReadable()`), used when `target_php_version` is `'8.6'`.
- Use the return type from Reflection for an internal function or method that Phan has no signature for, such as those of newer PHP classes or of extensions without stubs.
- Accept `'8.6'` for `target_php_version` and `minimum_target_php_version` and their CLI flags (it was treated as 8.5), and let `phan --init` pick `'8.5'` or `'8.6'` from `composer.json`. Running Phan on PHP 8.6 needs php-ast 1.1.4+.
- `StrictLiteralComparisonPlugin` emits `PhanPluginComparisonNotStrictForScalarSafe` instead of `PhanPluginComparisonNotStrictForScalar` when a strict comparison gives the same result, such as `$x != 5` for an `int`. ([#5527](https://github.com/phan/phan/issues/5527))
- Add `PhanInvalidReferenceToNullsafeChain` (critical) for a reference to a nullsafe chain such as `$x = &$y?->prop`, which PHP refuses to compile.
- Add `PhanUnreferencedPrivateTraitMethod`, `PhanUnreferencedPrivateTraitProperty`, `PhanUnreferencedPrivateTraitClassConstant`, `PhanReadOnlyPrivateTraitProperty` and `PhanWriteOnlyPrivateTraitProperty` for private trait elements. ([#5526](https://github.com/phan/phan/issues/5526))
- Add `PhanInvalidWriteToNullsafeChain` (critical) for a write to a nullsafe chain such as `unset($x?->prop)` or `$x?->prop = 1`, which PHP refuses to compile.
- Add `PhanTypeUnsetStaticProperty` (critical) for `unset(self::$prop)` and other unsets of a static property, which always throw an `Error`.
- A trait can use the members of the class or interface named by `@require-extends` or `@require-implements`, and `$this` is an instance of it, fixing false positives such as `PhanUndeclaredMethod`. ([#5635](https://github.com/phan/phan/issues/5635))
- Check the class or interface named by `@require-extends` or `@require-implements` where the annotation is declared, with `PhanUndeclaredClassReference`, `PhanAccessWrongInheritanceCategory` or `PhanUnextractableAnnotation`. ([#5639](https://github.com/phan/phan/issues/5639))
- Analyze a closure literal bound with `Closure::bind()`, `->bindTo()` or `->call()` to a known class in that class's scope, as with `@phan-closure-scope`, fixing false positives such as `PhanAccessClassConstantPrivate`. ([#5260](https://github.com/phan/phan/issues/5260))
- `--phase-timings-json` and `--dump-phase-timings` record cycle collector statistics (`gc_runs`, `gc_collected`, ...) for the main process and each analysis worker.
- `PHPUnitNotDeadCodePlugin` recognizes PHPUnit 10+ attributes such as `#[Test]` and `#[DataProvider]`, follows every `@dataProvider` of a test, and sees tests and providers from traits. ([#5629](https://github.com/phan/phan/issues/5629))
- `@inheritDoc` on a constructor inherits the parent constructor's phpdoc parameter types by name, also for promoted properties, and reports `PhanCommentInheritDocOnNonOverrideMethod` when no ancestor has a constructor. ([#5631](https://github.com/phan/phan/issues/5631))
- Infer the return type of `array_first()` and `array_last()` (PHP 8.5) from the element types of the array, e.g. `?string` for `list<string>`. ([#5634](https://github.com/phan/phan/issues/5634))
- Add the plugin capability `ConditionalCallCapability`, which lets plugins narrow types when a function or method call is used as a condition, such as `if (isSafe($x))`. ([#5637](https://github.com/phan/phan/issues/5637))
- Add the plugin capability `CustomAnnotationCapability`, which lets plugins declare and handle their own `@phan-x-*` doc comment annotations. `phan --help-annotations` lists them. ([#5663](https://github.com/phan/phan/issues/5663))
- Read `@extends` (and `@template-extends`, `@phpstan-extends`, `@psalm-extends`) on an interface, so template types flow to the interfaces it extends and to implementing classes. Add `PhanCommentExtendsUnrelatedInterface`.
- Read the default of a template type (`@template T = int`), used where no type is given or inferred. `PhanGenericMissingParameters` is not reported for omitted template types with defaults.
- A type alias can be used before it is declared or imported in the same doc comment.
- Warn on stderr about unknown settings in the config file, with a suggestion for a misspelling or the version that removed it. Add config setting `skip_unknown_config_settings_warning` to hide these warnings.
- `phan --init` detects PHP files with extensions such as `.inc` and `.module` in the directories it adds, and adds those extensions to `analyzed_file_extensions`.
- `phan --init` without `composer.json` adds `minimum_target_php_version` and TODO comments, and prints a short hint when the config already exists.
- `phan --init` generates a config that analyzes the project's own code and knows the code it uses, also without usable Composer autoload information, reading only `composer.json`, `installed.json` and the directory tree.
- `phan --init` keeps autoload paths and a vendor directory outside of the project as `../` paths, and adds `autoload.files` and `classmap` files with the files they include by a known path.
- `phan --init` parses every installed Composer package (including `require-dev`) by package directory, and `vendor/composer/ClassLoader.php`. Package tests are excluded with `'^vendor/.*/(tests?|Tests)/'`.
- `phan --init` excludes the project's tests with `exclude_file_regex`, and adds the usual directories of Laravel and Symfony applications such as `config/` and `routes/`.
- `phan --init` adds the directory of `phpunit/phpunit` to `internal_access_ignored_directory_list` when PHPUnit is installed, so that calls in tests to methods that PHPUnit marks `@internal`, such as `$this->addToAssertionCount()`, are not reported.
- `phan --init` uses the top-level directories with PHP files when autoload paths are missing or cover too little of an application, and puts bundled third-party code in `exclude_analysis_directory_list`.
- `phan --init` sets the PHP versions from the `"php"` requirement, `enable_class_alias_support` for literal `class_alias()` calls, and `processes` for large projects with `pcntl`.
- `phan --init` parses only the referenced parts of a very large indirectly required package, and prints a summary of what it found and the next command.
- Warn on stderr when a directory of `directory_list` contains PHP files but yields none to parse because of `exclude_file_regex` or `analyzed_file_extensions`.
- Issues about an undeclared class created by a literal `class_alias()` call suggest enabling `enable_class_alias_support` when it is false.
- Fix false positive `PhanPossiblyUndeclaredVariable` for a variable assigned under conditions on an unmodified variable and read where those conditions hold, e.g. `if ($id !== 0) { $name = 1; } ... if ($id !== 0) { use($name); }`.
- Support `@param-out T $x` (also `@phpstan-`, `@psalm-` and `@phan-param-out`): after a call, the by-reference argument has type T. Template types, `static`, inherited methods and properties passed by reference are supported.
- Add `PhanCommentParamOutWithoutRealParam` and `PhanCommentParamOutOnNonReferenceParam` for an `@param-out` of a parameter that does not exist or is not passed by reference.
- Plugin API: add `analyzeWithPluginRecursionLimit()` to `Method` and `Func`, which analyzes a body on demand with the plugin's own recursion limit instead of `maximum_recursion_depth`. ([#5706](https://github.com/phan/phan/issues/5706))
- `ArrayObject`, `ArrayIterator` and `SeekableIterator` are generic (`ArrayObject<TKey, TValue>`), so offsets, `getIterator()` and `getArrayCopy()` give the element types. The template types default to `mixed`, and a `foreach` directly over an `ArrayObject<K, V>` does not use them yet. ([#5730](https://github.com/phan/phan/issues/5730))

Performance improvements:
- Configure the internal functions and classes that plugins know about when the code first uses them. Add `CodeBase::whenFunctionIsLoaded()`, `CodeBase::whenInternalClassIsLoaded()` and `HandleLazyLoadInternalMethodCapability`. ([#5626](https://github.com/phan/phan/issues/5626))
- Enable `lazy_inherited_methods` by default: inherited methods of classes in excluded files are copied on first lookup. It turns itself off silently in modes it does not support. Set it to false to disable it.
- Keep PHP's cycle collector disabled in daemon mode and the language server, which makes startup and requests faster.
- Cache the hash of an AST node (`ASTHasher::hash()`) in a `WeakMap` instead of a dynamic property of the node, using less memory. ([#5638](https://github.com/phan/phan/issues/5638))

Bug fixes:
- Fix false positive `PhanUndeclaredMethod` for a call on `$this->prop` that its declared class lacks when the class, a parent class or a local variable assigned once gives the property an intersection type that has the method, such as a PHPUnit mock (`MockObject&Foo`).
- Report `PhanUndeclaredClassMethod` for the undeclared class of an intersection type, instead of `PhanUndeclaredMethod` for the declared class, when no declared class of the intersection has the called method.
- Fix the search for class declarations used for names in `@phpstan-param`, `@phpstan-var` and `@phpstan-return` treating a word after `class` in a comment or string as a declared class.
- `LaravelPlugin` merges the framework's base configuration (Laravel 11+) also for an older `bootstrap/app.php` that uses `new Application(...)`, unless it calls `dontMergeFrameworkConfiguration()`, so the default facade aliases are found.
- `phan --init` also adds the top-level directories with PHP files when the autoload paths of `composer.json` leave out many of the project's PHP files, even if they cover most of them.
- A variable captured by reference with `use (&$var)` now has, after the closure, both its earlier types and the types that the closure body assigns to it.
- After `$ok = $x instanceof Foo`, testing `$ok` no longer narrows `$x` once `$ok` was assigned another value (also on one branch only, in a `catch` block, by a list assignment, a `foreach` or a by-reference argument) or `$x` was passed by reference or assigned in a `catch` block. An assignment to `$x` on one branch no longer ends the narrowing on the other branches.
- Do not report `PhanTypeExpectedObjectPropAccessButGotNull`, `PhanUndeclaredVariableDim` or `PhanUndeclaredVariableAssignOp` for a write through an undeclared global variable with `ignore_undeclared_variables_in_global_scope`.
- `LaravelPlugin` reads the facade aliases of a `config/app.php` that calls `->forget()`, `->except()` or `->only()` with literal keys on `Facade::defaultAliases()`.
- `phan --init` at the levels that enable `enable_include_path_checks` also sets `include_paths` to `['.', \Phan\Config::getProjectRootDirectory()]`, so a relative `require`/`include` path is also looked up in the project root.
- The value and member parameters of phpredis `Redis` methods such as `set()` are now `mixed`, not `string`, fixing false positive `PhanTypeMismatchArgumentInternal`.
- Fix a call of a named function (`hash('sha256', $s)`) creating a class type with the function's name, which could give `PhanUndeclaredClassMethod` with that spelling for a later undeclared class of the same name.
- A `mixed` variable stays `mixed`, not `?mixed`, after a null check whose branches are merged (`isset($p) ? $p : null`), fixing false positive `PhanTypeArraySuspiciousNullable`.
- A `mixed` value is no longer nullable after a falsey check that follows a check of one of its elements (`!empty($m['key'])`), fixing false positive `PhanTypeArraySuspiciousNullable`.
- A global variable that the file does not assign no longer keeps the type from a check of its element after an `if` without `else` (`if (!empty($project['x']))`), which also leaked into files analyzed later. It is now `mixed|non-empty-array`.
- An `@param-out` type that uses a method template shadowing a class template (`PhanTemplateTypeShadowsClass`) now uses the type inferred from the arguments, as `@return` does.
- A nullable generic array type with a template type (`?array<T>`) stays nullable when the template type is substituted, so a use that does not accept null may now be reported.
- Infer a function's template type from an argument whose class extends or implements the generic parameter class through `@extends`/`@implements`, or from the generic class without template arguments (its default, else its bound, else `mixed`).
- An `@param-out` type that uses a class template is now applied for a call on an object of the class without template arguments, with `mixed` for a template type without default or bound.
- An offset assignment to an untyped property that holds a non-null object (an `ArrayAccess` container) no longer adds array types to the property, fixing false positive `PhanUndeclaredMethod` in other methods. Also for static properties.
- A `mixed` value is no longer nullable after a falsey check (`if (!$m)`) whose branches are merged, fixing false positive `PhanTypeArraySuspiciousNullable`.
- The same for a `mixed` property (of `$this`, of another object, or static): after `if (!$this->p)`, `empty($this->p)` or `if ($this->p ?? false)` it is `mixed` again instead of `non-empty-mixed` next to each falsey value, fixing false positives `PhanTypeArraySuspiciousNullable` and, with the strict type checks, `PhanPartialTypeMismatchProperty`.
- Infer `\C`, not `\C<mixed>`, for `new C()` of a generic class when no template argument is inferred and each template type of `C` is `mixed`.
- Do not report `PhanAccessMethodInternal`/`PhanAccessPropertyInternal` for a member that an `@internal` class has through `@mixin` unless the member itself is `@internal`.
- Do not report `PhanTypeComparisonToArray`/`PhanTypeComparisonFromArray` for comparing an `iterable` with an array (`$iterable === []`).
- Fix false positive `PhanParamTooManyInternal` for the optional `$category` argument of `xdebug_info()` (Xdebug 3.1+).
- With `--analyze-twice` (and `--analyze-until-convergence`), pass 2 analyzes a function body with a call's argument types even when pass 1 already did, so issues that a single pass reports are no longer missing. This makes it slower. ([#5706](https://github.com/phan/phan/issues/5706))
- A truthiness check (`if ($x && $x->ok())`) of a value whose real type cannot be falsey no longer widens its type to nullable falsey types, fixing false positive `PhanTypeMismatchArgumentNullable`.
- In a trait, do not report `PhanUndeclaredMethod`, `PhanUndeclaredProperty` and the other undeclared member issues for a member of `$this`, `self` or `static` that every class using the trait has.
- With dead code detection, such a trait member use now references that member of each using class, and no longer marks every method of the same name as referenced with `dead_code_detection_prefer_false_negative`.
- A redundant null or false check (`if ($x !== null)` on a `Foo $x`) no longer adds null or false to a value whose real type cannot be null or false, fixing false positive `PhanTypeMismatchArgumentNullable`.
- `exclude_file_regex` now sees the same relative path (without a leading `./`) whatever the spelling of the `directory_list` entry, so a regex anchored at the start matches.
- A namespaced function with the name of a global function (`NS\in_array()`) is no longer analyzed as the global function in a condition.
- Report `PhanUndeclaredVariable` again for a read at the start of a loop body of a variable that the body assigns later (`foreach ($l as $i) { echo $name; $name = $i; }`).
- Report `PhanTypeMismatchPropertyByRef`/`PhanTypeMismatchPropertyRealByRef` at most once per call, not for a condition that narrows the by-reference parameter, and not when `PhanTypeMismatchArgumentPropertyReference` is reported. The message shows the expression instead of `(unknown)`.
- `PhanTypeMismatchArgumentPropertyReference` and `PhanTypeMismatchArgumentPropertyReferenceReal` number the arguments from 1, like the other argument issues.
- `isset($x)`, `empty($x)` and `$x ?? ...` in a condition treat a variable that a loop assigns but that is not assigned yet on the path as not existing, fixing false positive `PhanPossiblyUndeclaredVariable`.
- Fix Phan terminating on a PHP warning or notice from a call silenced with the `@` operator, such as a failed `@unlink()` in Phan or a plugin.
- Fix a crash (`TypeError`) of `unused_variable_detection` for a variable with a numeric name (`${'123'} = 1;`).
- A variable that a loop body assigns is now visible at the start of the body on later iterations, fixing false positive `PhanUndeclaredVariable` for a state machine `switch`. A read that no path to the next iteration assigns is still reported.
- When a function body is analyzed again with a call's argument types, a by-reference parameter keeps its declared type, as a by-value one does. An undeclared by-reference parameter still takes the argument's type, with `static` resolved in the caller.
- A property passed to a by-reference parameter of a template type is checked against the bound of the template type, fixing false positive `PhanTypeMismatchArgumentPropertyReferenceReal`.
- Infer a template type not used in the parameters through the bound of another template type that is (`@template TList of array<T>`), fixing false positive `PhanTemplateTypeNotDeclaredInFunctionParams`.
- A value of a template type whose bound includes `null` (`@template T of array|null`) can be passed where `null` is not accepted, fixing false positive `PhanTypeMismatchArgument`/`PhanTypeMismatchArgumentInternal`.
- Do not report `PhanTypeNonVarReturnByRef` for `return` in a generator that returns by reference (`function &walk(): Generator`).
- Do not infer a template type from argument types that another type of the parameter's union accepts (`null` for `@param T|null`), fixing false positive `PhanTemplateTypeConstraintViolation`. A bounded template in a union of templates only gets types that satisfy its bound.
- A method that a generic class re-declares without a return type (or with `{@inheritDoc}`) and inherits it from an interface or parent class maps the template types of its class for a subclass.
- Methods copied from a `@mixin` of an interface are no longer abstract methods of the interface or inherited by implementing classes, fixing false positives `PhanAbstractStaticMethodCall` and `PhanParamSignatureMismatch`.
- A method or property that a class declares or inherits takes precedence over a copy from a `@mixin`, and a class's own `@mixin` takes precedence over an inherited `@mixin` copy.
- `@mixin Builder<TRelatedModel>` keeps its template arguments for the copied methods and properties, and `static` in the parameter types of a copied method is the mixin class.
- A function with a `@template` unused in its return type still substitutes the templates used there. Do not report `PhanTemplateTypeNotUsedInFunctionReturn` for a template used in two or more parameters or only as nullable.
- `@method static name(...)` without a return type is a static method returning `mixed` in a class with a static `__callStatic()`, fixing false positive `PhanStaticCallToNonStatic`.
- Infer `B`, not `(A&B)|B`, for `$x instanceof B` on a value of type `A|B`.
- Do not report `PhanTypePossiblyInvalidDimOffset` for a constant key or a variable with a literal value when the type has a generic array that can have that key.
- `X ?? D` as a condition, with `D` a literal that is always falsey such as `null`, narrows `X` as `!empty(X)` does.
- `method_exists($obj, $m)` with a single literal string type for `$m` guards calls of that method as a string literal does, fixing false positive `PhanUndeclaredMethod`.
- Do not report `PhanTypeMismatchDimAssignment` or `PhanTypeMismatchDimEmpty` for a write with a string key or `[]` to a value of type `mixed|string`.
- A large literal array that Phan trims (`ast_trim_max_elements_per_level`, `ast_trim_max_total_elements`) now has the type `non-empty-list<mixed>` or `non-empty-array<mixed,mixed>` instead of an array shape that lacks the dropped elements.
- A write to a nested array element no longer removes the other keys of its containers when Phan cannot tell what the container was, fixing false positive `PhanTypeInvalidDimOffset`.
- The type of a property narrowed in an `if` without `else` no longer leaks past it once a second condition narrows another property, fixing false positive `PhanSuspiciousWeakTypeComparison`.
- A conditional inside a returned conditional is analyzed with the types that the outer condition narrows (`return $x === null ? null : (inet_ntop($x) ?: null);`).
- `PhanTypeMismatchProperty` and related issues for a compound assignment to a property name the assigned value (`($this->content . $buf)`) instead of `$this` or `(unknown)`.
- `LoopVariableReusePlugin` no longer reports a `while` loop whose condition uses the key or value of an outer `foreach` that is not a reference.
- Do not report `PhanTypeMissingReturnReal` for a `: void` function whose `@return` disagrees with the signature. For other real return types, the message shows the real return type.
- Do not report `PhanEmptyForeachBody` for a `foreach` by reference (`foreach ($args as &$value);`).
- Infer `mixed` for a key that an array shape lacks on a value that can also be `mixed`, instead of the types of the other keys of the shape.
- Do not report `PhanRedefineClass` and the related issues for a class, interface, trait or enum declared in different branches of the same `if`/`elseif`/`else` statement.
- A variadic parameter whose type is a class template type (`@param TValue ...$values`) no longer gets the type `array`, fixing false positive `PhanTypeMismatchArgumentReal`.
- An `@method` or `@mixin` tag on an interface no longer makes an implementing class abstract. A method overriding such a tag is no longer `PhanAccessSignatureMismatch`, and is `PhanParamSignaturePHPDocMismatch*` instead of `PhanParamSignatureMismatch`.
- Do not report `PhanTypeComparisonObjectOrdering` for comparing an object with null, a nullable value or a value that can be an object. Its message now says how PHP compares them instead of saying that this throws a TypeError.
- Type mismatch messages list each parameter type name once (`\Dir|string`), and show the values when both the argument and the parameter have literal string types.
- `#[\Override]` (or `@override`) on a trait method is checked in each class using the trait, as PHP 8.3 does. `#[\Override]` on a method that only overrides an `@method` or `@mixin` method is now reported.
- `UseReturnValuePlugin` no longer reports the conditions of a `match` arm with more than one condition as unused.
- `mime_content_type()` accepts a stream as well as a file name.
- Fix a crash (`EmptyFQSENException`) when a method returning `static<...>` is called on an intersection type such as `Coll&iterable<string>`. The result is the class of the intersection with those template parameters.
- Fix false positive `PhanUndeclaredFunctionInCallable` for a string passed to an inherited method whose `{@inheritDoc}` parent got a callable-or-string phpdoc type from an interface.
- For a parameter of type `class-string<T>|string`, a string literal that is not a declared class name is no longer used for `T`, fixing false positives `PhanUndeclaredClassReference` and `PhanTemplateTypeConstraintViolation`.
- `isset($x->prop['key'])` makes the key of the property's array shape defined in the guarded code, as for a variable, fixing false positive `PhanTypePossiblyInvalidDimOffset`.
- `DuplicateExpressionPlugin`: Do not report `PhanPluginDuplicateAdjacentStatement` for a repeated increment or decrement, compound assignment or call whose result is unused (`$w->endElement();`).
- `DuplicateArrayKeyPlugin`: Do not report `PhanPluginMixedKeyNoKey` for an unpacked array next to keyed entries (`[...$status, 'health' => 'x']`).
- Fix false positive `PhanImpossibleTypeComparison` for `in_array($this, self::cases(), true)` in an enum.
- Do not report `PhanParamSuspiciousOrder` for `str_pad()`.
- Infer `mixed` for a constant guarded by `defined('NAME')`, fixing false positives `PhanTypeMismatchArgumentNullableInternal` and `PhanTypeExpectedObjectPropAccess`.
- Fix false positive `PhanTypeArraySuspicious` for `$list[0]` on a `DOMNodeList` or `DOMNamedNodeMap`.
- Fix a crash (`InvalidFQSENException`) on a doc comment with a very long type. Text that cannot be read as a type is now `mixed`.
- Fix false positive `PhanTypeMismatchDeclaredReturn` and `PhanTypeMismatchDeclaredParam` for a nullable doc type that fits a real union type with `null` (`@return ?int` for `: int|string|null`).
- A typed property of a built-in class with a `null` default (`SoapFault::$faultcode`) now has its declared type, not only `null`. `RegexIterator::$replacement` is `?string`.
- Add `DateInterval::$f`. `sys_getloadavg()` can return `false`.
- Do not report `PhanParamSuspiciousOrder` for `preg_match($pattern, '')`.
- Do not report `PhanTypeMismatchDeclaredParam` or `PhanTypeMismatchDeclaredReturn` for a doc type that is the value of a class constant (`@param self::MODE_* $mode`), and count a class named in such a type as a use of its `use` statement (was `PhanUnreferencedUseNormal`).
- The signatures of the `mongodb` extension are now those of version 2 of the extension, with its new classes and methods (`MongoDB\BSON\Document`) added and the removed ones dropped.
- Fix false positive `PhanAccessReadOnlyPropertyMultipleTimes` for an assignment after a branch that assigns the readonly property and then returns or throws, and for a `switch` whose last case has no `break`.
- `class-string<T>` in the type of an inherited property is resolved with the type that the class gives in `@extends Parent<Foo>`.
- Fix false positive `PhanRedundantCondition` for `$x instanceof $class` when the class is not known.
- Forget what was inferred about a property of a variable (`$db->error`) after a call of a method of that variable that assigns the property.
- Do not report `PhanTypeInvalidThrowsIsInterface` for `@throws` with an interface that extends `Throwable`.
- Fix false positive `PhanTypeMismatchDeclaredParamNullable` for a phpdoc type that narrows a `mixed` parameter (`@param resource $stream`). The phpdoc type is now used, so arguments that do not fit it are reported.
- Do not report `PhanParamSuspiciousOrder` when a string that lists characters is searched for a character (`strpos('+-*/', $operator)`).
- `gc_status()` has the keys added in PHP 8.3 when the target version is 8.3 or newer. `getrusage()`, `ini_get_all()` and `DateTimeZone::getTransitions()` can return `false`.
- Fix false positive `PhanTypeMismatchArgumentInternal` for a `set_error_handler()` callback that returns `void` or `?bool`.
- `UseReturnValuePlugin`: Do not report `PhanPluginUseReturnValueInternalKnown` for `json_decode()` used to validate JSON, with `JSON_THROW_ON_ERROR` or in a function that calls `json_last_error()` or `json_last_error_msg()`.
- Do not report `PhanParamSuspiciousOrder` when the searched text is a constant such as `PHP_OS` or `PHP_VERSION` (`strpos(PHP_OS, 'WIN')`).
- Do not report `PhanCommentParamOnEmptyParamList` or `PhanCommentParamWithoutRealParam` for a non-variadic function that reads its arguments with `func_get_args()`, `func_get_arg()` or `func_num_args()`.
- Fix false positive `PhanPossiblyUndeclaredVariable` for a variable set by reference in a call whose result is compared inside `&&` or `||` (`$url && preg_match($re, $url, $m) !== 0 && $m[1]`).
- A property of `$this` no longer keeps its narrowed type after a call of a method of `$this` that assigns it or that may be overridden, fixing false positive `PhanNonClassMethodCall`.
- Fix false positive `PhanUnreferencedUseNormal` for a `use` statement referred to only by the doc comment of a statement (`/** @var ProcessedMetric[] $metrics */`).
- Do not report `PhanTemplateTypeStaticMethod` for a static method of an interface, trait or abstract class that uses a template type of the class.
- Do not split a doc comment type at an `&` inside a literal string (`@return 'R&D'`), fixing false positive `PhanTypeMismatchReturnProbablyReal`.
- Fix false positive `PhanAbstractStaticMethodCall` for `$class::method()` when `$class` is a `class-string<Foo>` of an abstract class or interface.
- `PhanAbstractStaticMethodCallInTrait` is no longer emitted for `self::method()` or `static::method()` in a trait that declares the abstract static method.
- Do not infer the opposite of `@phpstan-assert-if-true`/`-false` for a type that Phan reads as a wider one, such as `numeric-string`, `int<1, 10>` or a type alias.
- Join the lines of a multi-line doc comment type whenever a bracket is open at the end of a line, fixing false positive `PhanUnextractableAnnotationSuffix`.
- Keep the order of the `@var` annotations of a multi-property declaration when `@phan-var` replaces one, so the properties no longer get each other's types.
- Fix the array shape kept after `!isset($x['field'])` when only some array shapes of `$x` have the field, fixing false positive `PhanTypeInvalidDimOffset`.
- `AlwaysReturnPlugin`: Check the code after each `goto` label instead of reporting any function with `goto` as `PhanPluginAlwaysReturnFunction`/`Method`, the `InconsistentReturn` issues or `PhanPluginNeverReturnFunction`/`Method`.
- Fix false positive `PhanTypeMissingReturn`/`PhanTypeMissingReturnReal` for a function with `goto` where every path throws or exits. `AddNeverReturnTypePlugin` suggests `never` for it.
- Follow `break 2`, `continue 2` and depth 3 to the loop or switch they apply to, fixing false positive `PhanPluginUnreachableCode` after nested loops.
- After a `foreach` that may run no iterations, a variable has the types it had before the loop or at the end of an iteration, and no longer a type it only had inside the body (`$x = f(); if ($x === null) { throw ...; }` in the body left `$x` nullable after the loop), fixing false positive `PhanTypeMismatchArgumentNullable`.
- `DuplicateArrayKeyPlugin`: Compare switch cases and match arms that are negative floats or float constants (`case -1.5:`) with the other cases. A `static::NAME` case no longer takes the value of the constant in the current class.
- `sprintf()`, `printf()` and `fprintf()` accept `null` and `bool` values.
- `socket_get_status()` and `socket_set_blocking()` take a stream resource, not a `Socket`. The `wrapper_type`, `wrapper_data` and `uri` keys of `stream_get_meta_data()` are optional, and `crypto` is added.
- `get_defined_constants()` returns `array<string,mixed>`.
- Do not report `PhanRedefineFunction`, `PhanRedefineFunctionInternal`, `PhanRedefineClass`, `PhanRedefineClassInternal` or `PhanRedefinedClassReference` for a declaration guarded by `if (!function_exists('name'))` or `!class_exists()` outside a function.
- `@phan-assert !T $x` now removes only the subtypes of `T` from the type of the argument, and also removes a nullable `?ClassName`.
- Report an issue in a doc comment at its own line when an annotation before or after it spans several lines.
- A type alias for a nullable type keeps its nullability (`@phan-type MaybeInt = ?int`).
- A `never` function called by its unqualified name inside a namespace is now known not to return.
- A conditional return type that tests for an array shape with a required field is no longer satisfied by an empty array (`f([])`).
- When a call omits an argument, the parameter keeps its declared type instead of the type of its default, fixing false positive `PhanTypeInvalidDimOffset` for `array $content = []`.
- `!empty($x['k'])` narrows the element to a non-falsey type for lists, generic arrays, nested elements and elements of properties.
- `array_merge()`, `array_replace()` and their `_recursive` forms no longer return only the first argument's array shape when a later argument has unknown keys, and no longer drop `array` or `mixed` arguments from the result.
- Infer `int|float|array` for `$a + $b` and `$a += $b` when both operands may be arrays, fixing false positives `PhanTypeInvalidLeftOperand` and `PhanTypeArrayUnsetSuspicious`. `[] + 5` is now `PhanTypeInvalidRightOperand`.
- Do not report `PhanSuspiciousBinaryAddLists` for a list of unknown length plus a list of known elements (`explode('@', $address, 2) + ['', '']`).
- Fix false positive `PhanPossiblyUndeclaredVariable` for a variable that is assigned and used in the same arm of a `match`.
- Join a multi-line annotation whose type starts with a bracket (`@return (` followed by a conditional type).
- `UnreachableCodePlugin`: Do not report a label after `return` or `throw` as `PhanPluginUnreachableCode`.
- `DuplicateArrayKeyPlugin`: `PhanPluginDuplicateSwitchCaseLooseEquality` follows PHP 8 comparison, so `case '0':` no longer equals `case 'hold':` and cases `==` to an earlier `true`, `false` or `null` case are reported.
- `isset($x['a']['b'])` with literal offsets records that the nested element exists and is not null, fixing false positive `PhanTypePossiblyInvalidDimOffset`.
- Fix false positives after one branch narrows or assigns an element of an array that also has other elements: the merged field now includes the element types of the other branch.
- Report `PhanTemplateTypeVarianceViolation` for a covariant template in a property that redeclares only the `get` hook but can still be written.
- Taking a reference creates the variable or offset, as PHP does, also for named by-reference arguments, fixing false positives `PhanTypeInvalidDimOffset`, `PhanUndeclaredVariable`, `PhanTypeArraySuspiciousNull` and `PhanPossiblyUndeclaredVariable`.
- A reference to a variable that is undefined on every path (`$b = &$a`) is reported only once, and `$b[0] = &$b` no longer adds `PhanUndeclaredVariableDim`.
- `PhanTemplateTypeVarianceViolation` follows the variance position of a template (callable parameters, contravariant class templates, `private(set)` properties) and skips constructors and private members.
- `PhanTemplateTypeVarianceViolation` checks the phpdoc type of a property with a real type, and knows the variance of classes declared later or in other files.
- The fallback parser keeps the interfaces of an enum (`enum Suit implements HasLabel`).
- The fallback parser returns the same lines as php-ast for more multi-line code (`new`, heredocs, arrays, argument lists), and reads `\__CLASS__` as a constant, as php-ast does.
- `AsymmetricVisibilityPlugin`: Do not report `PhanPluginAsymmetricVisibilityLessRestrictive` for a property with the same visibility for reading and writing (`protected protected(set)`).
- Resolve `self` in the signature of a trait method to the class that uses the trait, also in subclasses and nested types, fixing false positive `PhanTypeMismatchArgumentSuperType`.
- Fix false positive `PhanTypeMismatchArgumentSuperType` for a closure or callable whose parameter type is wider than the expected one (`function (Base $b)` for `Closure(Child):Base`).
- Infer `__FUNCTION__` and `__METHOD__` in a property hook instead of reporting `PhanUndeclaredMagicConstant`.
- Support `parent::$prop::get()` and `parent::$prop::set($value)` in a property hook instead of reporting `PhanAccessPropertyNonStaticAsStatic`.
- Analyze the hooks of a promoted constructor property, or of a class declared in a function, apart from the enclosing body, fixing false positives `PhanUndeclaredVariable` for `$value` and `PhanTypeMagicVoidWithReturn`.
- Infer a template used as the key type of an array parameter (`@param array<TKey, TValue> $items`) from the keys of the array instead of the whole array, fixing false positive `PhanTemplateTypeConstraintViolation` and wrong return types.
- Update the signatures of internal functions and methods to match PHP 8.1 through 8.6 (parameters, optionality, parameter and return types), fixing false positives such as `PhanParamTooManyInternal` for `strrchr($h, $n, true)` and `PhanParamTooFewInternal`.
- Fix the names of by-reference variadic parameters of internal functions such as `sscanf()` (`$vars` instead of `$w_vars`).
- Fix crashes, a hang and internal exceptions on unusual code such as circular inheritance, constant folding that throws, or named arguments that skip a parameter. Some invalid code is now reported as `PhanInvalidNode` or `PhanContextNotObject`.
- Fix false positive `PhanPluginCaseMismatchNamespace` for a class name relative to the current namespace, such as `DOM\Node` in the namespace `Demo`. The casing is now checked against the class the name refers to. ([#5648](https://github.com/phan/phan/issues/5648))
- Fix false positive `PhanTypeMismatchReturnReal` and others for an outdated static property type after calling a method that assigns it through `self::`, `static::` or `parent::` with a type Phan does not know. ([#5651](https://github.com/phan/phan/issues/5651))
- Fix false positive `PhanIncompatibleCompositionConstant` for a trait constant vs. a private, redeclared or (PHP 8.5+) parent constant, and report it when `final` or types differ. Check trait constants for `PhanConstantTypeMismatchInheritance`. ([#5647](https://github.com/phan/phan/issues/5647))
- Fix the inferred type of a chain of three or more pipes (PHP 8.5), which could be the type of an earlier stage.
- Use the parameter names of a closure type (`Closure(int $count):void`) in issues about the arguments of calls to it, instead of `$p0`, `$p1`.
- Fix a crash of the fallback parser on PHP 8.6 for a binary, octal or hexadecimal integer literal that does not fit in an int (`0xffffffffffffffff`). It now converts such literals to the same float as PHP.
- Fix false positive `PhanUnreferencedClass` with `--dead-code-detection` and `PHPUnitNotDeadCodePlugin` for every test case class. ([#5629](https://github.com/phan/phan/issues/5629))
- Fix false positive `PhanDeprecatedFunctionInternal` in daemon mode for a polyfill of a deprecated internal function the running PHP lacks. Plugins are now notified of lazily loaded internal elements only during the analysis and `beforeAnalyze()`. ([#5649](https://github.com/phan/phan/issues/5649))
- Fix false positive `PhanWriteOnlyPrivateProperty`, `PhanReadOnlyPrivateProperty` and `PhanUnreferenced*` issues with `--dead-code-detection` for a property, method or constant that a class redeclares from a trait it uses. ([#5630](https://github.com/phan/phan/issues/5630))
- Fix the template types of a method overriding a method of a generic interface in a class with a parent class, which used `@extends` instead of `@implements` and caused false positive `PhanParamSignatureMismatch`. ([#5631](https://github.com/phan/phan/issues/5631))
- Fix false positive `PhanUnreferencedProtectedMethod` and `PhanUnreferencedPrivateTraitMethod` with `--dead-code-detection` for a method of a trait used through another trait. ([#5632](https://github.com/phan/phan/pull/5632))
- Fix false positive `PhanTypeInvalidDimOffset` for reading a key of an array shape element after assigning another key of it (`$arr[0]['key2'] = 'value'`). Keys that may now be missing are reported as `PhanTypePossiblyInvalidDimOffset`. ([#4881](https://github.com/phan/phan/issues/4881))
- Report `PhanPossiblyUndeclaredVariable` (and `PhanPossiblyUndeclaredGlobalVariable`) for reads of an element of a possibly undeclared variable, such as `echo $var[0]`. ([#5621](https://github.com/phan/phan/issues/5621))
- Fix false positive `PhanUnreferencedPrivateClassConstant`/`PhanUnreferencedProtectedClassConstant` with `--dead-code-detection` for a trait constant used from a class using the trait. An unused trait constant is reported once, on the trait. ([#5619](https://github.com/phan/phan/issues/5619))
- Fix false positive `PhanReadOnlyPrivateProperty` (and the protected/public variants) with `--dead-code-detection` for a property only modified by `unset($this->prop['key'])`, `unset()` or `++`/`--` on one of its keys. ([#5617](https://github.com/phan/phan/issues/5617))
- Report `PhanInvalidWriteToTemporaryExpression` for `unset()` of a dimension or property of a temporary expression, such as `unset(self::DEMO['key'])`. ([#5617](https://github.com/phan/phan/issues/5617))
- Add `PhanDeprecatedBacktickOperator`, `PhanDeprecatedStringIncrement` and `PhanDeprecatedNullArrayOffset` for syntax deprecated in PHP 8.3 to 8.6 when `target_php_version` is at least that version, and report more names as `PhanDeprecatedReservedName`.
- Report `PhanDeprecatedFunctionArgument` for calls of internal functions that PHP deprecates only for some argument counts, types or values, such as `get_class()` without arguments, when `target_php_version` is at least the version of the deprecation.
- Report the deprecations of internal functions, methods, constants and DOM properties up to PHP 8.6 that Phan did not know, such as `assert_options()`. `internal/check_deprecations_against_php_src.php` lists what the tables are missing.
- Fix false positive `PhanTypeMismatchArgumentNullableInternal` and `PhanTypeMismatchArgumentInternal` for null passed to nullable parameters of internal functions, such as `mb_strlen($s, null)`. Nullability now matches the php-src stubs for PHP 8.1-8.6.
- Update internal function parameters made nullable in PHP 8.0. With `--target-php-version 8.5`, `closedir()`, `readdir()` and `rewinddir()` accept null again and reject a `Directory` object. ([#5616](https://github.com/phan/phan/pull/5616))
- Check `PhanIncompatibleCompositionConstant` for constants a trait gets from its traits, and compare constant values with `===` as PHP does. Fix false positive `PhanConstantTypeMismatchInheritance` for `iterable` overriding `array|\Traversable`. ([#5661](https://github.com/phan/phan/issues/5661))
- Resolve `static` in the parameter and return types of a callable type (`callable(static):void`), fixing false positives such as `PhanTypeMismatchArgumentSuperType` and `PhanContextNotObject`.
- Fix false positive `PhanTypeInvalidDimOffset` after a condition on a key of an array element (`if ($x['a']['b'])`) when the element is not a declared array shape.
- Infer the element type of the generic arrays for a key missing from an array shape in a union with generic arrays (`array{tax:int}|array<string,string>`), instead of the type of an unrelated field.
- Fix false positive `PhanTypeInvalidDimOffset` after a write to a key of an existing array element (`$x['a']['b'] = 1`) when the element is not a declared array shape. ([#4926](https://github.com/phan/phan/issues/4926))
- Fix the return type of a function whose template type has the name of a template type of the returned class with another variance or bound, and false positive `PhanTemplateTypeNotUsedInFunctionReturn` for it.
- Infer the template types in the return type of `parent::method()` from `@extends Parent<T>`, as for `$this->method()`, fixing false positive `PhanTypeMismatchReturn`.
- Fix false positive `PhanUnextractableAnnotationPart` for a `@method` parameter default that contains a comma or a parenthesis (`string $separator = ','`).
- An assignment in `empty()` now narrows the variable as `!($x = expr)` does, as in `if (empty($x = f())) { return; }`.
- Do not report `PhanParamTooMany` or `PhanParamTooFew` for a call of a value that may be a `Closure` or `callable` of unknown signature as well as a known closure.
- `@phpstan-require-extends` on an interface no longer adds the required class's methods as abstract to implementing classes (false positive `PhanClassContainsAbstractMethod`). Add `PhanInterfaceRequireExtendsMissing` and `PhanInterfaceRequireImplementsMissing`.
- When a closure or arrow function tests a captured boolean variable that was assigned from a condition (`$ok = $x instanceof Foo`), apply only the parts of the condition that read variables it also captures by value, fixing false positives such as `PhanUndeclaredVariable` and `PhanImpossibleTypeComparison`.
- Report `PhanAttributeWrongTargetPromotedProperty` only for an attribute on a promoted property that supports neither `Attribute::TARGET_PARAMETER` nor `Attribute::TARGET_PROPERTY`.
- Do not report `PhanParamSignatureRealMismatchReturnType` for a method returning `static` that overrides a method returning `self` or an interface of the class.
- `self` and `static` in the signature of a closure or arrow function declared in a trait now refer to the class using the trait, fixing false positives such as `PhanUndeclaredTypeParameter`.
- Do not check an array passed to a `Closure` parameter as a callable array (false positive `PhanTypeInvalidCallableArraySize` or `PhanTypeInvalidCallableMethodName`).
- Do not limit the keys of a public or protected property without a declared type or `@var` to those of its array default, fixing false positive `PhanTypeInvalidDimOffset` for other keys.
- A static property of that kind keeps the keys of its array default when no code in the project assigns to it through its class, a subclass, a parent class or trait, or a class that Phan cannot determine, so a read of a missing key is reported as in 6.0.
- Treat the output parameters of `sscanf()` and `fscanf()` as written, not read, fixing false positive `PhanTypeMismatchArgumentInternal`. An output variable keeps its earlier type in addition to `float|int|string`.
- Fix the signatures of `uploadprogress_get_info()` and of `RecursiveIterator::getChildren()` and `RecursiveFilterIterator::getChildren()`, which return nullable types (false positive `PhanParamSignatureMismatchInternal`).
- Do not report `PhanSyntaxReturnStatementInNever` or `PhanPluginNeverReturnFunction` for an arrow function returning `never` whose expression never completes (`fn (): never => throw new Exception()`) when `minimum_target_php_version` is 8.2+.
- Do not report `PhanTypeInvalidUnaryOperandIncOrDec` for `++` on a value that can be null (`$x = null; $x++`). `--` on such a value is still reported.
- The fallback parser now parses more valid syntax that it rejected, such as `new readonly class {}`, and matches php-ast for offsets in interpolated strings. `phan/tolerant-php-parser` is updated to 0.2.2.
- Analyze `clone(?)` and `clone(...)` as partial application of `clone`, with both parsers.
- Analyze `clone(object: $obj)` (PHP 8.5) as a clone of `$obj`. `clone(object: 42)` is now reported as `PhanTypeInvalidCloneNotObject`.
- The fallback parser now parses partial function application (`f(1, ?)`), the `(void)` cast, asymmetric visibility and more, and returns the same node as php-ast for `mixed`. `phan/tolerant-php-parser` is updated to 0.2.1, and cached ASTs are invalidated on parser updates.
- The bound of a template type can refer to another template type of the same doc comment (`@template T1 of T2`). An unreadable bound is now reported as `PhanUnextractableAnnotation`, and a literal string can be a bound.
- Check a template bound that refers to a class template type against the type the class gives it (`@extends Collection<Delivery>`), fixing false positive `PhanTemplateTypeConstraintViolation`.
- Fix false positive `PhanTemplateTypeConstraintViolation` for a template type passed for the bound `mixed` or for a bound that is that template type.
- Infer `list<array{0:string,1:int}>|false` for `preg_split()` with `PREG_SPLIT_OFFSET_CAPTURE`, fixing false positive `PhanTypeInvalidExpressionArrayDestructuring`.
- Do not report `PhanTypeComparisonFromArray`/`PhanTypeComparisonToArray` for comparing a scalar with a value whose real type is not only an array, such as the result of `json_decode($json, true)`.
- Infer `mixed|void` instead of `void` for a function without a declared return type that has both `return;` and a return of a value of unknown type, fixing false positive `PhanTypeVoidAssignment`.
- Parse array shapes in doc comments with a space before a comma or a trailing comma (`array{a: string , b: int,}`).
- Fix the signatures of `DateTime::getLastErrors()`, `DateTimeImmutable::getLastErrors()` and `date_get_last_errors()` (an array shape or `false`) and of `sPop()` of `Redis`, `RedisCluster` and `RedisArray`.
- Do not report `PhanNonClassMethodCall` for a method call on a `?object` value, as for `?Foo`. With `strict_method_checking`, `PhanPossiblyNonClassMethodCall` is reported for the null part.
- A real private or protected property now takes precedence over a `@property`, `@property-read` or `@property-write` annotation of the same name where it is accessible, fixing false positives such as `PhanAccessReadOnlyMagicProperty`.
- Fix the signatures of `call_user_func_array()`, `forward_static_call_array()` and `ReflectionClass::newInstanceArgs()` (string keys allowed), `assert()`, `SessionHandlerInterface::gc()` and `DateInterval::createFromDateString()`.
- Pick the matching branch of a conditional return type whose condition is an enum case or a class constant (`$capability is Cap::Language`), instead of always the first one.
- Support conditional return types that test a template type of the class or method (`@return (T is 'array' ? A : B)`), which were `PhanUnextractableAnnotation`.
- Infer `static` and `$this` as a template argument of a return type (`@return Builder<static>`) as the type of the object with its own template arguments, fixing false positives such as `PhanNonClassMethodCall`.
- Infer a method template type that shadows a class template type (`PhanTemplateTypeShadowsClass`) from the arguments of the call instead of from the object's template arguments.
- A method called on a union of generic types (`Box<int>|Box<string>`) now gets the template types of all of them that are instances of the method's class.
- Do not report `PhanArgumentUnpackingUsedWithNamedArgument` for named arguments after argument unpacking (`f(...$args, b: $x)`), valid since PHP 8.1. `PhanDuplicateNamedArgument` and `PhanMissingNamedArgument` account for what unpacked arrays supply.
- `SimpleXMLElement::children()`, `addChild()` and other methods (also of `SimpleXMLIterator`) return `static`, and iterating a `SimpleXMLElement` gives elements of its class. The bundled `simplexml` stub is regenerated from PHP 8.
- Fix false positive `PhanInvalidTraitUse` for a `readonly` class that uses a trait with a `@property` annotation.
- Fix false positive `PhanTypeNonVarPassByRef` for `extract()` or `array_multisort()` with an array that is not a variable, e.g. `extract($this->getData())`.
- An untyped parameter with the default `null` now accepts `null` even when its `@param` type omits it, fixing false positives `PhanParamSignatureMismatch` and `PhanTypeMismatchArgumentNullable`. Its default is no longer shown as `= unknown`.
- `is_iterable($x)` now narrows a `mixed` part of the type of `$x` to `iterable`, fixing false positive `PhanEmptyForeach`.
- Fix false positive `PhanImpossibleIntersectionType` for an intersection of a template type and a class (`Workflow&T`), and `PhanTemplateTypeConstraintViolation` when a part of the intersection satisfies the bound.
- Infer the type of `$x` for `(int)$x` when `$x` is already an int type such as `positive-int` or `int<1, max>`.
- Report a `positive-int` where a `negative-int` is expected, and the reverse (`PhanTypeMismatchArgument`, `PhanTypeMismatchReturn`, ...).
- Fix false positive `PhanAccessReadOnlyProperty` for initializing a `readonly` or `@phan-read-only` property in `__unserialize()`.
- Issue messages show `__NAMESPACE__` and an increment or decrement of a property (`++($this->count)`) as written.
- `PhanAccessMethodInternal`, `PhanAccessPropertyInternal` and `PhanAccessClassConstantInternal` now name the `@internal` element of the parent class or trait that declares it, and its namespace, not the class that inherits it.
- A subclass now gets the phpdoc types that its parent's method inherits from an interface or an overridden method, including template types from `@implements`/`@extends` and parameter types.
- Keep a key type of `array<K, V>` that maps to a template type of the class (`array<TKey, T>`), so a subclass with `@extends Base<string, Album>` gets `array<string, Album>`.
- `PhanPluginPrintfNoArguments` suggests the string itself for `sprintf()`/`vsprintf()`, `echo` for `printf()`/`vprintf()`, and `fwrite` for `fprintf()`/`vfprintf()`.
- Infer the match keys of `preg_match()` and `preg_match_all()` correctly for lookbehind assertions (`(?<=...)`) and many other PCRE constructs such as atomic groups, inline options and the `x` and `n` modifiers.
- Fix false positives `PhanAmbiguousTraitAliasSource` and `PhanUndeclaredMethod` for a trait alias without a trait name when only one trait of the `use` statement has the method.
- Support a trailing comma in the type arguments of a doc comment type (`list<int,>`), which was `PhanUnextractableAnnotationElementName`.
- `static::NAME` for a non-final constant in a non-final class now has the declared type of the constant (or a generalized type of its value), not its value, since a subclass can override it. Literal strings and ints are kept.
- Check named arguments to an internal function that the PHP running Phan does not have against Phan's signature map, fixing false positive `PhanUndeclaredNamedArgumentInternal`.
- Support template types in `@method` (`@method T only<T of \Countable>(T $value)`): the method is declared and its template types are inferred from the arguments. It was `PhanUnextractableAnnotation`.
- `isset($a['k'])`, `!empty($a['k'])` and `array_key_exists()` on a variable known to be `[]` no longer narrow it to a shape with only that key, fixing false positive `PhanTypeInvalidDimOffset`.
- Argument type mismatch messages (`PhanTypeMismatchArgument` and its variants) show the type of the argument without its ancestor classes and interfaces.
- After `extract()` of an array with unknown keys, do not report `PhanUndeclaredVariable` or `PhanPossiblyUndeclaredVariable` for variables it may define, following the `EXTR_*` flags. `extract()` with `EXTR_PREFIX_*` now defines `$prefix_key`, as PHP does.
- Infer `TKey` as the key type of a class that itself declares `@implements IteratorAggregate<TKey, TValue>`, fixing false positive `PhanTemplateTypeConstraintViolation`. The `foreach` key of an internal iterator is no longer nullable.
- A truthy field in a condition (`if ($x['a']['b'])`) no longer narrows a container of unknown, `mixed` or object type to an array shape, fixing false positive `PhanNonClassMethodCall`.
- A loose `in_array()` narrows the needle only when loose comparison cannot match an element of another type, fixing false positives such as `PhanNonClassMethodCall` for an object with `__toString()`.
- `count($x)` in a condition no longer narrows a value of unknown, `mixed` or `object` type to `Countable|array`, fixing false positive `PhanUndeclaredMethod`.
- Fix false positive `PhanStaticCallToNonStatic` for `Sub::method()` called from an instance method of an ancestor of `Sub`.
- `is_callable([$obj, 'name'])` now shows that the method exists in the code it guards, as `method_exists()` does, also for array callables (`PhanUndeclaredMethod`, `PhanUndeclaredMethodInCallable`).
- Fix false positive `PhanUndeclaredMethod` for a dynamic method, property or constant name whose type mixes string literals and other types (`''|string`).
- Fix false positives `PhanTypeComparisonFromArray` and `PhanTypeComparisonToArray` for comparing an `ArrayAccess` object with a scalar.
- `UnusedSuppressionPlugin` no longer reports a suppression as unused in quick mode when a loaded plugin cannot emit its issue type in quick mode. Plugins list such types in a public constant `ISSUE_TYPES_NOT_EMITTED_IN_QUICK_MODE`.
- Infer the fallback types of a function's variables again in quick mode (`--quick`), fixing false positive `PhanSuspiciousTruthyCondition`.
- `isset($x['a'][$i])` now shows that `$x` is defined in the guarded code also when the type of `$x` is unknown, fixing false positive `PhanPossiblyUndeclaredVariable`.
- An assignment no longer changes the type of a property with a declared type (native, `@var` or `@property`) outside the assigning function unless `track_all_inferred_types` is enabled, so results no longer depend on file order or `-j`.
- `isset($obj->prop)` and `if ($obj->prop)` now narrow `$obj->prop` for any variable `$obj`, and `$obj->prop` has the assigned type after an assignment in the same function, as for `$this->prop`.
- A property of a property (`$this->client->member`, `$x->client->member`, `self::$instance->id`) now has the assigned type after an assignment in the same function, until the receiver changes. The receiver (`$this->client`) must itself have been assigned or checked in the function.
- After a call of a method on the object that holds such a receiver (`$this->reset()`, `$x->reset()`), the properties of the receiver that the body of the method, or of a method that it calls on `$this`, writes are widened as for a property of `$this`: forgotten if a write may make them null (`$this->client->member = null`), and otherwise also given the declared type without null (`.=`, `++`, an offset). What was inferred for all the properties of the receiver is forgotten if the body calls a method on it (`$this->client->close()`).
- A write to a property through another expression (`$list[0]->member = null;`, `$this->getClient()->member = null;`, also by reference, `unset()`, destructuring and `foreach`) now widens the type inferred for that property of `$x`, `$this` or `$this->client` when it may be the same object, fixing false negatives.
- After a call of a method that may assign null to a nullable property, infer `?T` for the property, so passing it to a non-nullable parameter is reported.
- A write to a typed property that is not tracked precisely (by reference or through an offset) no longer keeps the previously inferred type: it gets the declared type, without null when the write guarantees it. Calls widen the static properties that their bodies assign.
- `ClassName::$prop` now has the type inferred from assignments and conditions in the scope, as `self::$prop` does, fixing false positives such as `PhanTypeMismatchReturnNullable`.
- With `allow_overriding_vague_return_types` or `override_return_types`, a function declared to return a nullable type keeps a nullable return type.
- `in_array($var, $array)` now defines a possibly undefined `$var` in the guarded code also when the element type of `$array` is unknown, so it is reported only at the first read.
- Report `PhanGenericConstructorTypes` for a generic class without a constructor at each `new` whose template types cannot be inferred, not once per analysis process.
- An undeclared property of a class with `__get()` now starts with the return type of `__get()`, not only the type of an assignment analyzed before any read.
- When that type is `mixed` or unknown, assignments no longer add their types to it, so a read has the same type whether or not a write was analyzed before it, fixing false positives such as `PhanPossiblyNullTypeArgument` for `mixed|null` after `$obj->prop = null`.
- Do not report `PhanGenericConstructorTypes` at instantiations of a generic class declared in a file excluded from analysis.
- Fix false positive `PhanGenericConstructorTypes` at the constructor and at the `new`, and template types inferred as `mixed`, when a `new` of a generic class is analyzed before its constructor (such as `new Box('a')` as the default of a parameter of a method declared earlier): the `@param` types of the constructor are now used.
- Resolve the template types of a `clamp()` or `preg_split()` declared by the analyzed code (such as a polyfill) when Phan runs on a PHP version without that function.
- Fix false positive `PhanAccessPropertyNonStaticAsStatic` for `Cls::$prop` in a class that declares both a static property and a magic `@property` of the same name.
- Infer `class-string<ClassInScope>` for `static::class` in a non-final class, fixing false positives `PhanTypeInvalidDimOffset` and `PhanTypeInstantiateAbstract`.
- A nullable DNF type `(A&B)|null` now accepts a nullable object of both types, fixing false positives `PhanTypeMismatchArgumentNullable` and `PhanPossiblyNullTypeMismatchProperty`.
- With `enable_include_path_checks`, do not report `PhanMissingRequireFile` for an include that is the first statement of an `if` checking `file_exists()`, `is_file()` or `is_readable()` of the same literal path.
- Do not report `PhanUndeclaredFunction` for a call guarded by `function_exists('f')` with the same literal name, also after an early `if (!function_exists('f')) { return; }`. An unavailable internal function is also guarded by `extension_loaded()`.
- Fix false positive `PhanClassContainsAbstractMethod` for an enum that implements an interface with a `get` hook property `$name` or `$value`.
- Fix false positive `PhanAccessPropertyPrivate` for `$this->prop` in a trait or class that declares its own private `prop` after `$this` is narrowed to another class.
- Fix false positive `PhanUndeclaredThis` for `$this` in a non-static closure or arrow function declared in a static method, which can be bound later. `$this` is an `object` there.
- Fix false positive `PhanPossiblyUndeclaredVariable` after a `for` loop whose literal condition is true for the literal initial value, e.g. `for ($i = 0; $i < 4; $i++)`.
- Infer `int` instead of `float|int` for `$this->prop++` and other increments or decrements of a property whose type is unknown, `int` or `null`. `null--` stays `null`.
- Do not report issues for the narrowing read of `$a[$k]` in `empty()` or `isset()` that the read itself does not report, such as `PhanTypeMismatchDimFetchNullable`, `PhanTypeMismatchDimAssignment` or `PhanTypeArraySuspicious`.
- Fix false positives `PhanTypeMismatchArgumentInternal` and `PhanParamSpecial2` for `implode()` and `join()` of an array of scalars, `null` or `mixed`.
- `UseReturnValuePlugin`: fix false positive `PhanUseReturnValueOfNever` for a call of a `never` function or `exit()` that is the body of an arrow function.
- With `strict_property_checking`, fix false positive `PhanPartialTypeMismatchProperty` for assigning a union with `static` (`static::$instance ??= new static()`) to a property of the class. `null|static` for a non-nullable property is now `PhanPossiblyNullTypeMismatchProperty`.
- Fix false positives `PhanRedundantCondition` and `PhanCoalescingNeverNull` for `isset()` or `??` on a typed property without a default value, which may be uninitialized.
- Fix false positive `PhanUndeclaredMethod` for `__construct` of a trait for `new static(...)` or `new self(...)` in the trait.
- Fix false positive `PhanUndeclaredProperty` for a read guarded by `property_exists($this, 'name')`.
- Infer `array` instead of `array<int,null>` for `array_pad()` of an input with unknown element types.
- Do not report `PhanTypeInvalidLeftOperandOfBitwiseOp`, `PhanTypeInvalidRightOperandOfBitwiseOp`, `PhanTypeInvalidLeftOperandOfIntegerOp` or `PhanTypeInvalidRightOperandOfIntegerOp` for an operand of type `?mixed`.
- Fix false positive signature mismatches (`PhanParamSignatureMismatch`, ...) between a trait method and the non-abstract method of a used trait that it replaces.
- `new $class(...)` with a `class-string<T>` of an abstract class `T` no longer checks the arguments against the constructor of `T`, unless that constructor is `abstract`, `final` or declared in an interface.
- Fix false positive `PhanPossiblyUndeclaredVariable` for a variable defined before `extract()` of an array shape with an optional key. Its type is the union of the previous type and the field's type.
- Infer `class-string<TheClass>` for `$this::class` (and `$obj::class` for a non-final class) in a non-final class, as for `static::class`.
- Infer `mixed|null` instead of `null` for a function without a declared return type that returns `null` on one path and a value of unknown type on another.
- A property without a declared type whose only analyzed assignment so far is `null` is no longer read as `null` through `$this` in other methods, fixing false positives such as `PhanNonClassMethodCall`.
- Fix false positive `PhanTypeMismatchArgumentInternalReal` for a callable array whose object is nullable.
- A strict `in_array()` that is false against a literal array containing `null`, `false` or `true` now removes them from the needle's type.
- Report `PhanTypeMismatchProperty` instead of `PhanTypeMismatchPropertyReal` for an assignment whose type is known only from phpdoc or whose real type may match at runtime, as for arguments and returns.
- With `strict_property_checking`, do not check an assignment to a property without a declared type against its inferred type (`PhanPartialTypeMismatchProperty` and its variants).
- Keep a `mixed` value `mixed` after `$m ?: $default` and after `empty($row['k'])` on it.
- With `redundant_condition_detection`, do not report `PhanTypeMismatchDimFetch` for `isset($s['x'])` or `empty($s['x'])` on a string.
- With `redundant_condition_detection`, do not report `PhanTypeArraySuspicious` for `isset()` or `empty()` of an offset of a value that is not certainly a non-`ArrayAccess` object.
- Do not report `PhanPluginEmptyStatementPossiblyNonThrowingTryBody` (`EmptyStatementListPlugin`) for a `try` body with a `(string)` cast of a value that may be an object.
- In quick mode (`--quick`), what a call of a method on `$this` or on a variable does to the inferred types of properties now depends on the body of the method, as without quick mode: a property inferred to be `null`, `false` or empty is no longer forgotten after a call of a method that does not assign it, fixing false positives such as `PhanTypeMismatchReturnNullable`.
- A nullable type next to the same type without `?` (`?T|T`) is now `?T` for an array shape field merged with the elements of the arrays of another branch, for a property of `$this`, of a variable or of a property (`$x->prop`, `$this->client->prop`) whose types on branches are merged or that a called method may assign, and next to `mixed`. A value that may be null is reported as `PhanTypeMismatchArgumentNullable` (or the return and property variants) again, where it was `PhanPartialTypeMismatchArgument` with "(?T is incompatible)" under the strict type checks and not reported without them.

Maintenance:
- Add `internal/check_signature_map_against_reflection.php`, `internal/update_signature_map_from_reflection.php` and `internal/lib/SignatureReflectionCheckPlugin.php` to compare the signature map with Reflection and the bundled stubs and update it.
- The PHPUnit test suite runs faster: the file tests no longer collect reference cycles after every test. ([#5626](https://github.com/phan/phan/issues/5626))
- Remove the unmaintained Code Climate engine (`plugins/codeclimate/`). The `codeclimate` output format is unaffected.
- The unit tests of `lazy_inherited_methods` capture its verify mode messages instead of printing them. Tests can set `CLI::$stderr_printer` to capture what `CLI::printToStderr()` prints.

Oct 15 2026, Phan 6.0.11
--------------

Performance improvements:
- In the `'balanced'` `process_file_assignment`, also try splitting groups of files weighing more than half or a quarter of an even share (not only more than a whole share) and use the partition with the lowest predicted maximum load: a large class hierarchy that is under a share but placed first no longer leaves one analysis process noticeably heavier than the others (on a large codebase with `--processes 4`, the heaviest worker went from ~25 % above the mean to a few percent) ([#5601](https://github.com/phan/phan/pull/5601))
- Speed up the loading of plugins' return type overrides and function call analyzers, which took ~10 s on a large codebase before the analysis processes were forked: the inherited copies of a method are found by walking the subclasses of its class instead of grouping every method of the code base by its defining method, the internal callable-parameter checks are generated once per declared method instead of once per inherited copy, and the analyzer for plugins checking callable arguments is built once per declared method ([#5603](https://github.com/phan/phan/pull/5603))
- Add the option `lazy_inherited_methods` (off by default): the copies of methods that a class inherits from a parent class declared in a file excluded from analysis (e.g. a test framework) are created on their first lookup instead of when the class is hydrated. On a large codebase with many test classes this cut the wall time by 22-24 % and the peak memory of the main process by ~40 % with identical results; the verification mode `PHAN_LAZY_INHERIT_VERIFY=1` checks every lazily created copy against the copy an eager import would have made. Plugins implementing `AnalyzeMethodCapability` must also implement the new marker interface `AnalyzeMethodSkipsInheritedCopiesCapability` (their `analyzeMethod()` may then be called late, or not at all, for inherited copies that are never used); otherwise the option disables itself ([#5605](https://github.com/phan/phan/pull/5605))

Bug fixes:
- Keep the type of a variable unknown when it is unknown on some branches and known on others: `$x = null; if ($c) { $x = unknown(); }` (or the same with `try`/`catch`, `switch`, a loop, ...) used to make `$x` exactly `null` because the unknown branch contributed nothing to the merged type, so `PhanTypeMismatchArgument` (and related issues) were reported with certainty for a value that may be anything. The merged type is now `mixed` (resp. `T|mixed`), as the ternary operator already inferred in the same situation. This also makes the issues reported by `--processes N` runs less dependent on which process analyzed the callee, since a callee's inferred return type is only known to the process that analyzed its file ([#5602](https://github.com/phan/phan/pull/5602))
- Fix `PhanParamTooManyInternal` being reported for every call with arguments to 58 internal methods and functions that the PHP 8.2, 8.3 and 8.5 signature deltas listed with their return type only: the `Random\Randomizer` methods (`getBytes`, `getInt`, `pickArrayKeys`, `shuffleArray`, `shuffleBytes`), the `__unserialize` methods of the date, `SplFixedArray` and random engine classes, `Random\Engine\PcgOneseq128XslRr64::jump`, the PHP 8.3 `DOMNode` methods `contains`, `getRootNode`, `isEqualNode` and `replaceChildren` on every DOM node class, `IntlGregorianCalendar::setDate`/`setDateTime` and `curl_share_init_persistent`. The deltas now have the parameters, and a signature map entry without parameters no longer replaces the parameters known from reflection ([#5604](https://github.com/phan/phan/pull/5604))
- Fix the false positive `PhanTypeExpectedObjectOrClassName` for `new $x()` when `$x` has the type `object` without a known class, e.g. a `mixed` value narrowed by `method_exists($x, 'run')` to `class-string|object`: `new $obj()` creates an instance of the class of `$obj`, whatever that class is. The expression now has the type `object` ([#5606](https://github.com/phan/phan/pull/5606))

Oct 12 2026, Phan 6.0.10
--------------

Bug fixes:
- Fix `/** @var int */ public mixed $value;` being inferred as `?int` instead of `int` (a 6.0.8 regression of [#5560](https://github.com/phan/phan/pull/5560) that reported `PhanTypeMismatchArgumentNullable` when the property was passed to an `int` parameter): `mixed` says nothing about the property, so the `@var` type is used as for an untyped property; only an explicitly nullable native type such as `?Box` keeps its nullability ([#5596](https://github.com/phan/phan/pull/5596))
- Fix false positives in `catch` blocks for variables assigned in a branch of the `try` block that ends in a `throw` (e.g. `PhanNonClassMethodCall` on a variable inferred as always `null`, or `PhanUndeclaredVariable` instead of `PhanPossiblyUndeclaredVariable`): the catch blocks now also see the variables at each `throw` statement and `throw` expression in the `try` block, not only those before and at the end of it ([#5598](https://github.com/phan/phan/pull/5598))
- Fix false positives `PhanNonClassMethodCall` and `PhanTypeExpectedObjectPropAccessButGotNull` for `$x?->method()` and `$x?->prop` when `$x` is known to be `null`: the nullsafe operator short-circuits to `null`, so the method is never called and the property never accessed. Receivers of other non-object types are still reported ([#5597](https://github.com/phan/phan/pull/5597))
- Fix an unwarranted `null` in the type of an offset read from a union of an array shape and `mixed`, e.g. `$g[$k]['tax']` after `$g[$k]['tax'] = $v;` on an `array $g` with an unknown key `$k` (where `$g[$k]` is `array{tax:int}|mixed`): the type is now `int` instead of `int|null`, and unknown instead of `null` when the assigned value has no known type, so `PhanTypeMismatchArgument` is no longer reported for a non-nullable parameter. Only an array that may itself be null still makes the element nullable ([#5599](https://github.com/phan/phan/pull/5599))

Oct 11 2026, Phan 6.0.9
--------------

Bug fixes (regressions in 6.0.8):
- Fix false positives on `class-string<I>` for an interface `I`: static methods, static properties and class constants that `I` doesn't declare (e.g. an enum's `cases()`) are no longer reported as undeclared, and the arguments of `new $class()` are only checked when the represented class declares a constructor or is final ([#5558](https://github.com/phan/phan/issues/5558), [#5595](https://github.com/phan/phan/pull/5595))
- Fix `PhanTypeMismatchArgumentInternalProbablyReal` for `ReflectionProperty::setValue(null, $value)`, `ReflectionProperty::getValue(null)` and `ReflectionMethod::getClosure(null)`: these parameters accept `?object`, as in PHP ([#5568](https://github.com/phan/phan/pull/5568), [#5594](https://github.com/phan/phan/pull/5594))
- Fix a false positive in the global scope (`PhanTypeMismatchArgumentNullable` with a falsey type such as `?''|?'0'|?0|?0.0|?array{}|?false`) when the condition of a ternary used as a call argument or in a `return` expression narrowed a variable: the condition visitors no longer modify the shared global scope ([#5593](https://github.com/phan/phan/pull/5593))

Oct 10 2026, Phan 6.0.8
--------------

New features:
- Support PHPStan/Psalm-style conditional return types such as `@return ($x is null ? A : B)` in `@return`, `@psalm-return` and `@phan-return`; add `PhanCommentReturnConditionalWithoutRealParam` ([#5574](https://github.com/phan/phan/issues/5574), [#5576](https://github.com/phan/phan/pull/5576))
- Add `--dump-phase-timings` and `--phase-timings-json <path>` to report the time and memory of each phase of a run ([#5583](https://github.com/phan/phan/pull/5583))
- Add the `process_file_assignment` config setting to balance files across `--processes N` analysis processes ([#5589](https://github.com/phan/phan/pull/5589))
- Infer `positive-int`, `negative-int` and `non-zero-int` for arithmetic results when the sign is known ([#5577](https://github.com/phan/phan/issues/5577), [#5580](https://github.com/phan/phan/pull/5580))

Performance improvements:
- Reduce FQSEN, `Type` and `UnionType` overhead and skip redundant `realpath()`/stat calls and the `clone` normalization pass for files without `clone` ([#5564](https://github.com/phan/phan/pull/5564), [#5586](https://github.com/phan/phan/pull/5586))
- Reduce the per-inherited-method cost of the class and method analysis phases ([#5587](https://github.com/phan/phan/pull/5587))
- Speed up the parse phase by about 12 % on large projects ([#5591](https://github.com/phan/phan/pull/5591))
- Skip emit-only declaration checks of functions and methods declared in excluded files ([#5588](https://github.com/phan/phan/pull/5588))
- Skip the `@phan-mandatory-param` and `@throws` ancestor walks of inherited methods when they cannot find anything ([#5590](https://github.com/phan/phan/pull/5590))
- Replay the declaration analysis of inherited methods instead of repeating it ([#5592](https://github.com/phan/phan/pull/5592))
- Exit `--processes N` analysis workers without PHP's shutdown sequence to avoid copying shared pages (`PHAN_DISABLE_FAST_EXIT=1` restores the old behavior) ([#5585](https://github.com/phan/phan/pull/5585))

Bug fixes:
- Make the output of `--processes N` deterministic by combining worker results in worker order ([#5584](https://github.com/phan/phan/pull/5584))
- Narrow the receiver of a nullsafe access (`$x?->method()`, `$x?->prop`) to non-null in conditions that imply the access succeeded ([#5569](https://github.com/phan/phan/issues/5569), [#5571](https://github.com/phan/phan/pull/5571))
- Keep the real type of constants declared with `define()` and infer `constant('NAME')` for them ([#5542](https://github.com/phan/phan/issues/5542), [#5570](https://github.com/phan/phan/pull/5570))
- Fix false positives when a branch calls a `never`-returning method on a variable assigned with `new ClassName()` ([#5553](https://github.com/phan/phan/issues/5553), [#5554](https://github.com/phan/phan/pull/5554))
- Fix crash in `is_callable()` narrowing on intersection types ([#5555](https://github.com/phan/phan/issues/5555), [#5557](https://github.com/phan/phan/pull/5557))
- Fix `@var Foo<T>` losing its template parameter on properties with a native type declaration ([#5556](https://github.com/phan/phan/issues/5556), [#5560](https://github.com/phan/phan/pull/5560))
- Fix static calls on `class-string<Foo>` variables not resolving ([#5558](https://github.com/phan/phan/issues/5558), [#5561](https://github.com/phan/phan/pull/5561))
- Fix false positive `PhanTypeMismatchPropertyDefault` for promoted property defaults using a class declared later ([#5578](https://github.com/phan/phan/issues/5578), [#5581](https://github.com/phan/phan/pull/5581))
- Fix false positive `PhanImpossibleConditionInGlobalScope` when a loop in the global scope precedes a function that modifies a global ([#5575](https://github.com/phan/phan/issues/5575), [#5579](https://github.com/phan/phan/pull/5579))
- Fix false positive `PhanParamTooFewInternal` for `array_diff()`, `array_intersect()` and related functions called with one array ([#5566](https://github.com/phan/phan/issues/5566), [#5568](https://github.com/phan/phan/pull/5568))
- Fix `array_is_list()` being false narrowing arrays to `non-empty-associative-array<array>` ([#5565](https://github.com/phan/phan/issues/5565), [#5567](https://github.com/phan/phan/pull/5567))
- Infer the return type of `hrtime()` from its `$as_number` argument ([#5550](https://github.com/phan/phan/issues/5550))
- Infer the return type of `substr_replace()` from its `$string` argument ([#5551](https://github.com/phan/phan/issues/5551), [#5552](https://github.com/phan/phan/pull/5552))
- Fix parameter signatures of `imagecreatefromavif()` and `imageavif()` ([#5562](https://github.com/phan/phan/issues/5562), [#5563](https://github.com/phan/phan/pull/5563))

Miscellaneous:
- Add `tool/perf/` scripts for benchmarking and profiling Phan ([#5582](https://github.com/phan/phan/pull/5582))
- Update squizlabs/php_codesniffer to 3.13.6 in `internal/PHP_CodeSniffer` ([#5559](https://github.com/phan/phan/pull/5559))

Jun 22 2026, Phan 6.0.7
--------------

Miscellaneous:
- Fix `Redis::setnx()` and `RedisCluster::setoption()` stub parameter definitions ([#5546](https://github.com/phan/phan/pull/5546))
- Fix `StringFunctionPlugin` crash with `Undefined array key 1` when checked functions are called with named arguments that skip positional parameters ([#5547](https://github.com/phan/phan/issues/5547), [#5548](https://github.com/phan/phan/pull/5548))

Jun 22 2026, Phan 6.0.6
--------------

New features:
- Add `non-falsy-string` type (excludes both `''` and `'0'`); align `non-empty-string` with PHPStan/Psalm semantics to only exclude `''` — `!== ''` now narrows to `non-empty-string` while `if ($x)` narrows to `non-falsy-string` ([#5514](https://github.com/phan/phan/issues/5514), [#5517](https://github.com/phan/phan/pull/5517))

Bug fixes:
- Fix `PhanUndeclaredVariable` false positive for the implicit `$value` parameter in property set hooks that have no explicit parameter node ([#5512](https://github.com/phan/phan/issues/5512), [#5513](https://github.com/phan/phan/pull/5513))
- Fix `PhanImpossibleTypeComparison` false positive when comparing a string to `'0'` after narrowing out `''` ([#5514](https://github.com/phan/phan/issues/5514), [#5517](https://github.com/phan/phan/pull/5517))
- Fix `class_exists()` check losing the `<T>` generic parameter from `class-string<T>` variables inside the if-branch ([#5515](https://github.com/phan/phan/issues/5515), [#5518](https://github.com/phan/phan/pull/5518))
- Fix `PhanInvalidConstantExpression` false positive for closures and arrow functions in constant expressions on PHP 8.5 ([#5516](https://github.com/phan/phan/issues/5516), [#5519](https://github.com/phan/phan/pull/5519))
- Fix false positive `PhanPossiblyUndeclaredVariable` for variables assigned in a `try` block when there is no `catch` ([#4419](https://github.com/phan/phan/issues/4419), [#5520](https://github.com/phan/phan/pull/5520))
- Fix parsing failure for union types with spaces around `|` or `&` inside array shape (`array{...}`) and generic (`array<...>`) annotation syntax ([#5521](https://github.com/phan/phan/issues/5521), [#5524](https://github.com/phan/phan/pull/5524))
- Fix false positive `PhanTypeMismatchArgument` when a `@template T of A|B` parameter is passed to a function expecting `A|B` ([#5522](https://github.com/phan/phan/issues/5522), [#5525](https://github.com/phan/phan/pull/5525))
- Fix `PhanConstantTypeMismatchInheritance` false positive for covariant class constant overrides where the child's type is a proper subtype of the parent's ([#5528](https://github.com/phan/phan/issues/5528), [#5530](https://github.com/phan/phan/pull/5530))
- Fix false positive `PhanAccessReadOnlyProperty` when using `??=` as a lazy-initialization pattern on non-nullable native `readonly` properties ([#5531](https://github.com/phan/phan/issues/5531), [#5532](https://github.com/phan/phan/pull/5532))
- Fix `self` keyword being incorrectly rejected inside arguments of attributes applied to classes ([#5536](https://github.com/phan/phan/issues/5536), [#5537](https://github.com/phan/phan/pull/5537))
- Fix false positive `PhanIncompatibleRealPropertyType` when a child class redeclares a property with the same intersection type as the parent — intersection types are now interned so identity comparisons work correctly ([#5534](https://github.com/phan/phan/issues/5534), [#5539](https://github.com/phan/phan/pull/5539))
- Fix `PhanReadOnlyPrivateProperty` false positive when using compound assignment operators (`??=`, `+=`, etc.) on array keys of a private property ([#5538](https://github.com/phan/phan/issues/5538), [#5540](https://github.com/phan/phan/pull/5540))
- Fix false positive `PhanTypeMissingReturnReal` for `: never`-declared functions whose last statement calls another `never`-returning userland function — was intermittent due to AST node flag caching ([#5535](https://github.com/phan/phan/issues/5535), [#5541](https://github.com/phan/phan/pull/5541))
- Fix child class properties that redeclare a parent property (e.g. to widen visibility or via `@inheritDoc`) without their own type annotation being assigned an empty union type instead of inheriting the parent's type ([#5544](https://github.com/phan/phan/issues/5544), [#5545](https://github.com/phan/phan/pull/5545))

Miscellaneous:
- Fix `Redis::mget()` and `Redis::mset()` stub signatures ([#5529](https://github.com/phan/phan/pull/5529))
- Update Composer to 2.9.8 in Docker test environment ([#5533](https://github.com/phan/phan/pull/5533))

Mar 27 2026, Phan 6.0.5
--------------
Deprecations:
- Deprecate `override_return_types` config flag in favor of `track_all_inferred_types`, which subsumes its behavior and also accumulates concrete types on interface-typed properties ([#5476](https://github.com/phan/phan/pull/5476))

Bug fixes:
- Fix `json_decode()` false positives by improving return type inference for various flag combinations ([#5503](https://github.com/phan/phan/pull/5503))
- Fix `@inheritDoc` false positives ([#5504](https://github.com/phan/phan/pull/5504))
- Add depth guard to `ArrayShapeType::withStaticResolvedInContext` to prevent infinite recursion on self-referential array shapes ([#5508](https://github.com/phan/phan/pull/5508))

Mar 23 2026, Phan 6.0.4
--------------
Bug fix:
- Fix crash in DependentReturnTypeOverridePlugin when functions are called with named arguments that skip positional parameters (e.g. `json_decode($data, flags: JSON_OBJECT_AS_ARRAY)`) ([#5502](https://github.com/phan/phan/pull/5502))

Mar 23 2026, Phan 6.0.3
--------------
New features:
- Add `AnalyzeCallableArgumentCapability` plugin interface that automatically fires for every callable-typed argument across the codebase, eliminating boilerplate for callable analysis plugins ([#5483](https://github.com/phan/phan/issues/5483), [#5499](https://github.com/phan/phan/pull/5499))
- Add `CaseMismatchPlugin` for detecting casing inconsistencies in class, function, method, and namespace references ([#5480](https://github.com/phan/phan/pull/5480))
- Add `--analyze-until-convergence` flag and improve `--analyze-twice` to only re-analyze files whose inferred types changed ([#5488](https://github.com/phan/phan/issues/5488), [#5495](https://github.com/phan/phan/pull/5495))
- Add `track_all_inferred_types` config flag to accumulate concrete types on interface-typed properties across assignments ([#5476](https://github.com/phan/phan/pull/5476))
- Add `--from-checkstyle` option to `tool/add_suppressions.php` to accept Phan checkstyle XML output ([#5482](https://github.com/phan/phan/pull/5482))
- Warn when `@inheritDoc` is used with nothing to inherit ([#5404](https://github.com/phan/phan/issues/5404), [#5498](https://github.com/phan/phan/pull/5498))
- Propagate PhoundPlugin callsites up the inheritance hierarchy ([#5484](https://github.com/phan/phan/pull/5484))
- Track callables passed to higher-order array functions in PhoundPlugin ([#5475](https://github.com/phan/phan/pull/5475))

Bug fixes:
- Fix false positive `PhanTypeMismatchArgument` when passing `positive-int` or `negative-int` to a `float` parameter ([#5467](https://github.com/phan/phan/issues/5467))
- Fix named arguments breaking `AnalyzeFunctionCallCapability` and `ReturnTypeOverrideCapability` plugin closures — args are now normalized to declaration order ([#5483](https://github.com/phan/phan/issues/5483), [#5499](https://github.com/phan/phan/pull/5499))
- Fix `isset()`/`empty()` type narrowing for static properties (`self::$prop`) ([#5471](https://github.com/phan/phan/pull/5471), [#5472](https://github.com/phan/phan/pull/5472))
- Fix false positive `PhanCoalescingNeverUndefined` for static properties ([#5473](https://github.com/phan/phan/pull/5473))
- Fix `class-string<T>` template resolution dropping literal string types ([#5474](https://github.com/phan/phan/pull/5474))
- Fix false positive `PhanTypeExpectedObjectPropAccess` for template types ([#5479](https://github.com/phan/phan/issues/5479), [#5485](https://github.com/phan/phan/pull/5485))
- Preserve typed generic array element types alongside `mixed` in dim access ([#5478](https://github.com/phan/phan/pull/5478))
- Fix `expressionHasClassReference` to recurse into nested arrays during large-array trimming ([#5470](https://github.com/phan/phan/pull/5470))
- Fix `stdClass` shape type narrowing losing dynamic property types in branches ([#5486](https://github.com/phan/phan/pull/5486))
- Fix stub loading to respect `target_php_version` instead of `PHP_VERSION_ID` for template stub selection ([#5489](https://github.com/phan/phan/issues/5489), [#5492](https://github.com/phan/phan/pull/5492))
- Fix `PhanInfiniteRecursion` false positive when throwing expressions in non-call contexts ([#5490](https://github.com/phan/phan/issues/5490), [#5493](https://github.com/phan/phan/pull/5493))
- Fix three false positives related to PHP 8.4 property hooks: `PhanUnreferencedUseFunction` for functions used in hook bodies, `PhanReadOnlyPHPDocProperty` for backed properties with hooks, and `PhanTypeInvalidPropertyDefaultReal` for virtual properties ([#5491](https://github.com/phan/phan/issues/5491), [#5494](https://github.com/phan/phan/pull/5494))
- Fix variable scope handling in `try`/`catch`/`finally` blocks when finally is present ([#5496](https://github.com/phan/phan/issues/5496), [#5497](https://github.com/phan/phan/pull/5497))

Miscellaneous:
- Improve `RedisArray` stub definitions ([#5481](https://github.com/phan/phan/pull/5481))

Mar 5 2026, Phan 6.0.2
--------------
New features:
- Add class, interface, and trait hierarchy tables to PhoundPlugin's SQLite database ([#5443](https://github.com/phan/phan/pull/5443), [#5460](https://github.com/phan/phan/pull/5460))
- Add function/method signatures and parameter tables to PhoundPlugin's SQLite database ([#5458](https://github.com/phan/phan/pull/5458))
- Improve type narrowing for comparisons with `0` and `''` — infer `positive-int`/`negative-int` for ordering comparisons, and `non-zero-int`/`non-empty-string` for inequality comparisons ([#5452](https://github.com/phan/phan/issues/5452))
- Add `Phan-Agents.md` guidance document for coding agents ([#5461](https://github.com/phan/phan/pull/5461))

Bug fixes:
- Fixed false `PhanRedundantValueComparison` when real type resolution returns no types ([#5422](https://github.com/phan/phan/issues/5422))
- Fixed false `PhanPossiblyUndeclaredMethod`/`PhanPossiblyNonClassMethodCall` from wider union type assignments to typed properties ([#5440](https://github.com/phan/phan/issues/5440))
- Fixed false `PhanRedundantCondition`/`PhanCoalescingNeverNull` for `isset()` and `??` on `ArrayAccess` objects ([#5441](https://github.com/phan/phan/issues/5441))
- Fixed `InvalidFQSENException` crash on method calls on `non-empty-mixed` typed variables ([#5442](https://github.com/phan/phan/issues/5442))
- Fixed false `PhanTypePossiblyInvalidDimOffset` warnings when accessing keys on `mixed`-typed variables with inferred array shapes ([#5444](https://github.com/phan/phan/issues/5444))
- Fixed false `PhanTypePossiblyInvalidDimOffset` when `array<string,mixed>` or `array<int,mixed>` is in the union type ([#5455](https://github.com/phan/phan/issues/5455))
- Fixed `get_class()` return type to erase template parameters from `class-string<>` ([#5454](https://github.com/phan/phan/issues/5454))
- Fixed false `PhanUnreferencedUseNormal` when class references (`A::class`, `A::CONST`) appear in large arrays subject to literal array summarization ([#5462](https://github.com/phan/phan/issues/5462))
- Fixed nullsafe method call type inference losing nullability when it comes from PHPDoc annotations ([#5463](https://github.com/phan/phan/issues/5463))
- Fixed Xdebug restart handler for PHP 8.4+ where `proc_open` no longer passes file descriptors ([#5464](https://github.com/phan/phan/pull/5464))

Miscellaneous:
- Replace `felixfbecker/advanced-json-rpc` with `danog/advanced-json-rpc`, allow `sabre/event` 6.0 ([#5450](https://github.com/phan/phan/pull/5450))

Feb 7 2026, Phan 6.0.1
--------------
New features:
- Allow a `&` before the method name in `@method` annotations, to declare that the method returns by reference ([#5430](https://github.com/phan/phan/issues/5430))
- New `PhanTypeComparisonObjectOrdering` issue type to detect when ordering operators (`<`, `<=`, `>`, `>=`, `<=>`) are used to compare an object with a non-object value, which throws TypeError in PHP 8.0+

Bug fixes:
- Fixed analysis of `array_map` with ternary expression as array argument ([#5424](https://github.com/phan/phan/issues/5424))
- Skip redundant/impossible condition detection on static properties ([#5423](https://github.com/phan/phan/issues/5423))
- Fixed `value-of<T>` and `key-of<T>` not evaluating to the expected types ([#5421](https://github.com/phan/phan/issues/5421))
- Fixed more inconsistencies in type inference for `if` statement vs `?:` ternary expression ([#5408](https://github.com/phan/phan/issues/5408))
- Fixed templated subtypes of `array` not being treated as array-like ([#5433](https://github.com/phan/phan/issues/5433))
- Treat readonly classes as such when read from Reflection ([#5436](https://github.com/phan/phan/pull/5436))

Miscellaneous:
- Replace TysonAndre/var_representation_polyfill with the phan/ fork for PHP 8.5 support ([#5420](https://github.com/phan/phan/issues/5420))

Jan 16 2026, Phan 6.0.0
-----------------------

Bug fixes:
- Fixed crash when analyzing implicit float-to-int conversion in modulo operator ([#5392](https://github.com/phan/phan/issues/5392))
- Fixed `PhanUnreferencedClosure` being emitted too aggressively for closure function parameters ([#5389](https://github.com/phan/phan/issues/5389))
- Fixed false positives for readonly properties in traits when targeting PHP < 8.2 ([#5390](https://github.com/phan/phan/issues/5390))
- Fixed detection of property usages from trait methods ([#5391](https://github.com/phan/phan/issues/5391))
- Fixed `match` expression type narrowing when multiple conditional expressions are used ([#5398](https://github.com/phan/phan/issues/5398))
- Fixed `PhanTypeMismatchArgumentSuperType` false positives on closure parameters ([#5402](https://github.com/phan/phan/issues/5402))
- Fixed array shape narrowing with `count()` - only narrow closed array shapes with optional keys ([#5406](https://github.com/phan/phan/issues/5406))
- Improved distinction between list-like array shapes and general array shapes ([#5407](https://github.com/phan/phan/issues/5407))
- Fixed "Possibly invalid offset" only appearing for some accesses in a foreach loop ([#5409](https://github.com/phan/phan/issues/5409))
- Fixed `IS_PROMOTED_PROPERTY` flag detection for constructor property promotion ([#5411](https://github.com/phan/phan/issues/5411), [#5416](https://github.com/phan/phan/pull/5416))
- Fixed non-exhaustive `match` detection with literal bool edge cases ([#5388](https://github.com/phan/phan/issues/5388))

Improvements:
- Performance optimizations for template type substitution and FQSEN caching ([#5417](https://github.com/phan/phan/pull/5417), [#5418](https://github.com/phan/phan/pull/5418))
  - Early-exit checks in `Method::cloneWithTemplateParameterTypeMap` to avoid unnecessary cloning
  - Optimized `CallableParamPlugin` for functions with no parameters
  - Two-level cache for `FullyQualifiedClassElement::make` using object IDs
- Allow Symfony 8.0 compatibility ([#5401](https://github.com/phan/phan/pull/5401))
- Fixed `composer-patches` package location for PHP 8.5 compatibility ([#5387](https://github.com/phan/phan/pull/5387))

Nov 20 2025, Phan 6.0.0-beta
----------------------------
Breaking changes:
- Requires PHP 8.1+ to run and minimum target version is now PHP 8.1
- Requires php-ast 1.1.3+ for PHP 8.4+ analysis (AST version 110/120 support)
- The `-i` CLI option is now an alias of `--incremental` instead of `--ignore-undeclared`
- Renamed the `PhanPluginCanUsePHP71Void` issue to `PhanPluginCanUseVoidReturnType`
- Dropped the `allow_method_param_type_widening` config option (contravariance is now always allowed)
- Dropped the `backward_compatibility_checks` config option, along with its respective `--backward-compatibility-checks` and `-b` CLI flags

New features (Analysis):
- Large literal arrays are now summarized to representative samples during parsing, significantly reducing peak memory when analyzing massive datasets.
  - Default limits can be tuned via the new config options `ast_trim_max_elements_per_level` (default 256) and `ast_trim_max_total_elements` (default 512).
- Union types are automatically clamped once they exceed `max_union_type_set_size` (default 1024), preventing runaway growth from deeply nested array merges while keeping type inference useful.
- These trim/clamp thresholds are also exposed as CLI flags (`--ast-trim-max-elements-per-level`, `--ast-trim-max-total-elements`, `--max-union-type-set-size`) for easy experimentation without editing config files.
- Detect implicit float-to-int conversion in modulo operator (deprecated in PHP 8.1)
  - New issue type: PhanTypeInvalidModuloOperand
  - Warns when float types are used with the modulo (%) operator
- Improved analysis of intersection types with unknown classes ([#4431](https://github.com/phan/phan/issues/4431))
  - When an intersection type includes both known and unknown classes, Phan now analyzes the known types
  - Method calls and property access are checked against known classes in the intersection
  - Enables type checking even when some dependencies are missing or stubs are incomplete
  - Also improves analysis of catch blocks with mixed known/unknown exception types
- Full support for PHP 8.5 features:
  - #[NoDiscard] attribute support with detection of ignored return values (PhanNoDiscardReturnValueIgnored)
  - #[Override] attribute extended to properties (in addition to methods)
  - Pipe operator (`|>`) with full type inference through piped call chains
  - `(void)` cast support for suppressing NoDiscard warnings
  - Updated function signatures for PHP 8.5 standard library changes
- Full support for PHP 8.4 property hooks
  - Parse and validate property hook syntax (get/set hooks)
  - Parameter type checking for set hook parameters
  - Validation of hooks with default values (PhanPropertyHookWithDefaultValue)
  - Validation of readonly properties with set hooks (PhanReadonlyPropertyHasSetHook)
  - Return type compatibility validation (PhanPropertyHookIncompatibleReturnType)
  - Parameter type compatibility validation (PhanPropertyHookIncompatibleParamType)
  - Final hook override detection (PhanPropertyHookFinalOverride)
- Support for PHP 8.4 #[Deprecated] attribute
  - Recognize #[Deprecated] attribute on functions, methods, and class constants
  - Works alongside existing @deprecated PHPDoc comment support
  - Emits PhanDeprecatedFunction and PhanDeprecatedClassConstant warnings when deprecated elements are used
- Support for new PHP 8.4 functions and methods
  - DateTime::createFromTimestamp() / DateTimeImmutable::createFromTimestamp()
  - DOMXPath::registerPHPFunctionNS()
  - All new PHP 8.4 functions: array_find, array_find_key, array_any, array_all, mb_trim, mb_ltrim, mb_rtrim, mb_ucfirst, mb_lcfirst, and more
- Full support for "new without parentheses" syntax (e.g., `new MyClass()->method()`)
  - Type inference works correctly across method chains
  - Property and array access supported
- Multiline doc comments for `@param`, `@var`, and `@return`
  - Doc comment parsing now normalizes multi-line `@param`, `@var`, and `@return`
    annotations before analysis, allowing nested array/generic syntax to be laid out
    across several lines without being misinterpreted.
  - Extended multiline support to Phan-specific annotations: `@phan-param`, `@phan-var`, `@phan-return`, `@phan-real-return`, `@phan-property*`, `@phan-assert`, `@phan-type`, `@phan-implements`, `@phan-extends`, `@phan-inherits`, `@phan-use` ([#4252](https://github.com/phan/phan/issues/4252))
  - `PHPDocRedundantPlugin` now flags redundant `@var` annotations on typed
    properties, matching its existing coverage for functions and methods.
- `PreferNamespaceUsePlugin` now handles union types
- Improved generics support ([#5182](https://github.com/phan/phan/pull/5182))
  - Enhanced template type handling and generic type inference
  - Better resolution of generic types in complex scenarios
- Full support for PHP 8.3 typed class constants ([#5140](https://github.com/phan/phan/pull/5140), [#5128](https://github.com/phan/phan/pull/5128))
  - Inheritance checking and validation
  - New issue types: PhanTypeMismatchDeclaredConstant, PhanTypeMismatchDeclaredConstantNever, PhanConstantTypeMismatchInheritance
  - Proper type narrowing for class constants in conditions ([#5127](https://github.com/phan/phan/pull/5127))
- Literal type exclusion in `!in_array()` checks ([#5185](https://github.com/phan/phan/pull/5185))
  - Type narrowing when checking values against literal arrays (up to 50 elements)
  - Improves precision when checking against known sets of values
- Reference assignment literal type erasure ([#5197](https://github.com/phan/phan/pull/5197), [#4354](https://github.com/phan/phan/issues/4354))
  - Variables involved in reference assignments (`$var2 =& $var1`) now have their literal types erased
  - Prevents incorrect literal type tracking when variables are aliased
  - Applies to both sides of reference assignment and persists across subsequent assignments
- Enhanced type inference improvements:
  - `array_filter()` recognizes null-stripping callbacks and keeps element types non-null ([#5100](https://github.com/phan/phan/pull/5100))
  - `array_chunk()` return type inference based on `preserve_keys` parameter ([#5165](https://github.com/phan/phan/pull/5165))
  - `constant()` return type inference from Phan's constant table for non-dynamic constants ([#5157](https://github.com/phan/phan/pull/5157))
  - stdClass property inference from array shape casts ([#5151](https://github.com/phan/phan/pull/5151))
  - Better static return type resolution preserving intersection types and generics ([#5126](https://github.com/phan/phan/pull/5126))
  - Improved `foreach` iterator type inference honoring explicit iterator generics ([#5108](https://github.com/phan/phan/pull/5108))
  - Conditional type refinement after array field checks ([#5179](https://github.com/phan/phan/pull/5179))
  - Static properties in conditional expressions ([#5194](https://github.com/phan/phan/pull/5194))
  - Type conditions with intermediary variables ([#5125](https://github.com/phan/phan/pull/5125))
  - Enum property access in constant expressions ([#5158](https://github.com/phan/phan/pull/5158)): support for `self::CASE->value`
- New detection capabilities:
  - UncoveredEnumCasesInMatchPlugin ([#5164](https://github.com/phan/phan/pull/5164)): Detects when match expressions with enum conditions don't cover all enum cases
  - Duplicate static variable detection ([#5176](https://github.com/phan/phan/pull/5176)): New PhanDuplicateStaticVariable issue (fatal error in PHP 8.3+)
  - Multiple readonly property assignment ([#5175](https://github.com/phan/phan/pull/5175)): New PhanAccessReadOnlyPropertyMultipleTimes issue
  - Redundant boolean type combinations ([#5174](https://github.com/phan/phan/pull/5174)): Warns on redundant type combinations
  - Trait constant compatibility ([#5119](https://github.com/phan/phan/pull/5119)): New PhanIncompatibleCompositionConstant for conflicting trait constants
  - Interface traits and readonly classes ([#5118](https://github.com/phan/phan/pull/5118)): Warns when interfaces use traits or readonly classes use non-readonly trait properties
  - Improved unused variable detection ([#5093](https://github.com/phan/phan/pull/5093)): Catches more cases with compound assignment operators (`+=`, `-=`, etc.)
  - Redundant property comments ([#5107](https://github.com/phan/phan/pull/5107)): Warns on redundant `@var` docblocks on typed properties

New features (CLI):
- Git-style config discovery ([#5092](https://github.com/phan/phan/pull/5092)):
  - Searches parent directories for `.phan/config.php`
  - Filters output when running from subdirectories
  - New `--subdirectory-only` flag for analyzing specific modules with better performance
- `-n`/`--no-config-file` implicitly limits analysis to just the files provided
  on the command line (e.g. `phan -n test1.php test2.php`) avoiding analysis of
  the rest of the project when you only want quick ad-hoc checks.
- Added support for incremental analysis, where only changed files and their dependents
  will be analyzed on subsequent runs. Significantly speeds up re-analysis.
  - Add the `--incremental` / `-i` option that enables incremental analysis.
  - Add the `--force-full-analysis` flag to force a full re-analysis of all files, ignoring the incremental analysis manifest.
  - Add the `--no-incremental` / `-N` option that disables incremental analysis (useful if it was enabled in config.php).

Performance improvements:
- phan_helpers C extension integration ([#5096](https://github.com/phan/phan/pull/5096)):
  - Optional C extension for 2-3x faster AST hashing and type deduplication
  - Overall analysis speedup: 5-15% for large projects
  - Automatically detected and used when available
- Internal PHP stub definitions are now cached between CodeBase instances, so repeated test runs and daemon/server reloads reuse the previously parsed classes/functions without reparsing dozens of stub files on every initialization.
- Conditional visitor optimization ([#5186](https://github.com/phan/phan/pull/5186)):
  - Skip visitor creation for ~60-70% of if statements (those without else/elseif)
  - Reduces memory usage and improves analysis speed
- Incremental analysis support (see CLI features above)
- Subdirectory-only mode for faster focused analysis

New features (Tools):
- Add `tool/add_suppressions.php` to assist in adding `@suppress` or `@phan-suppress` annotations to files
  - Useful for batch suppressing specific issue types across the codebase
  - See `tool/SuppressionsToolImplementation.md` for technical details

Bug fixes:

Type Inference & Analysis:
- Fixed too strict type inference after `!empty()` condition on arrays ([#5295](https://github.com/phan/phan/issues/5295))
- Fixed union types containing both known objects and mixed being checked too strictly ([#5292](https://github.com/phan/phan/issues/5292))
- Fixed `PhanAccessReadOnlyPropertyMultipleTimes` failing to account for mutually exclusive branches ([#5285](https://github.com/phan/phan/issues/5285))
- Fixed `declare` blocks causing Phan to lose track of declared variables ([#5284](https://github.com/phan/phan/issues/5284))
- Fixed conditionals causing wrong type inference for static properties ([#5283](https://github.com/phan/phan/issues/5283))
- Fixed too strict `PhanTemplateTypeConstraintViolation` when type can't be resolved ([#5282](https://github.com/phan/phan/issues/5282))
- Fixed Phan using unrelated array elements when inferring types ([#5281](https://github.com/phan/phan/issues/5281))
- Fixed array shape type inference for `is_object` and `!is_array` checks with mixed types ([#5277](https://github.com/phan/phan/issues/5277))
- Fixed static property type narrowing with type-check functions like `is_null()` and `!is_null()` ([#5277](https://github.com/phan/phan/pull/5277))
- Fixed type accumulation for interface-typed properties ensuring method calls are validated against interface contract ([#5300](https://github.com/phan/phan/issues/5300))
- Fixed spurious `PhanPossiblyUndeclaredVariable` with function calls and following usage ([#5269](https://github.com/phan/phan/issues/5269))
- Fixed `PhanTypeMismatchGeneratorYieldKey` false positive when yield has no key ([#5258](https://github.com/phan/phan/issues/5258))
- Fixed `PhanAccessOwnConstructor` incorrectly warning on valid usage of `self::__construct` ([#5257](https://github.com/phan/phan/issues/5257))
- Fixed unnecessary array key aliasing in type narrowing when assignment happens in foreach iteration ([#5255](https://github.com/phan/phan/issues/5255))
- Fixed array unions containing mixed types being checked too strictly for array offsets ([#5299](https://github.com/phan/phan/issues/5299))
- Fixed condition-based type narrowing using outdated context when variable is modified in conditionals ([#5301](https://github.com/phan/phan/issues/5301))
- Fixed `isset()` and `empty()` warning on undefined properties (now only warns on direct access and unset) ([#5273](https://github.com/phan/phan/issues/5273))
- Fixed property type narrowing scope leaking into unrelated code paths ([#5249](https://github.com/phan/phan/issues/5249))
- Fixed ArrayAccess type checking not validating offsetGet signature ([#5251](https://github.com/phan/phan/issues/5251))
- Fixed DNF type false positive when using null defaults ([#5252](https://github.com/phan/phan/issues/5252))
- Fixed `array_combine` signature being too strict for null values ([#5219](https://github.com/phan/phan/issues/5219))
- Improved type inference for `get_class()` to return more specific class-string types ([#5274](https://github.com/phan/phan/issues/5274))
- Improved handling of `getIterator()` returning Iterator with explicit generics ([#5108](https://github.com/phan/phan/pull/5108))
- Traits can now declare `@require-extends` / `@require-implements` (and their Psalm aliases) to ensure consuming classes satisfy those requirements
- Fixed `PhanPossiblyInfiniteRecursionSameParams` false positive for instance methods that guard recursion with property state ([#5371](https://github.com/phan/phan/issues/5371))
- Fixed `PhanTypeMismatchDeclaredConstant` false positives for enum cases whose values are strings/ints (#5378)
- Improved parameter and property default type representation in error messages ([#5271](https://github.com/phan/phan/pull/5271))

Tooling:
- Baselines generated with `--save-baseline` now store suppressions per symbol (class/method/function) instead of line numbers and normalize anonymous class/closure names, so suppressions remain stable when code moves or hashes change (#5381/#5383)

Plugins:
- Fixed UnusedSuppressionPlugin incorrectly flagging magic method suppressions in class doc comments as unused ([#5304](https://github.com/phan/phan/issues/5304))
- Added missing ANSI color mappings for terminal output ([#5294](https://github.com/phan/phan/issues/5294))
- Improved confusing `PhanSuspiciousValueComparison` message when all literal possibilities exhausted ([#5276](https://github.com/phan/phan/issues/5276))
- Fixed issue message for `PhanCommentAbstractOnInheritance` ([#5265](https://github.com/phan/phan/issues/5265))

Other Fixes:
- Fixed nested closure scope tracking bug ([#5291](https://github.com/phan/phan/issues/5291))
- Fixed multiline PHPDoc comment parsing issues ([#5293](https://github.com/phan/phan/issues/5293))
- Fixed private property static/non-static mismatch detection in traits ([#5247](https://github.com/phan/phan/issues/5247))
- Fixed internal stubs not being included in releases ([#5244](https://github.com/phan/phan/issues/5244))
- Fixed nullsafe property access: No more strict object checking false positives with `?->` ([#5112](https://github.com/phan/phan/pull/5112))
- Fixed trait method multi-level inheritance: Track trait methods through multiple inheritance levels ([#5120](https://github.com/phan/phan/pull/5120))
- Fixed DNS aliases: Corrected reversed DNS aliases ([#5170](https://github.com/phan/phan/pull/5170))
- Fixed private final constructor: Don't warn on private final constructors (exempted in PHP 8.0+) ([#5169](https://github.com/phan/phan/pull/5169))
- Fixed float-to-int in modulo: Detect implicit float-to-int conversion in `%` operator ([#5189](https://github.com/phan/phan/pull/5189))
- Fixed sibling type compatibility: Assignment visitor type checking now works correctly ([#5168](https://github.com/phan/phan/pull/5168))
- Fixed dynamic array offset constants: Skip premature constant resolution for `define()` ([#5156](https://github.com/phan/phan/pull/5156))
- Fixed unary operator type aggregation: Corrected numeric fallback ordering bug ([#5146](https://github.com/phan/phan/pull/5146))
- Fixed xml_parser_create signature: Corrected incorrect signature ([#5139](https://github.com/phan/phan/pull/5139))
- Fixed crash with intersection types: No more `EmptyFQSENException` with `--analyze-twice` ([#5086](https://github.com/phan/phan/pull/5086))
- Fixed class constant regression: Corrected typed constant false positives after [#5128](https://github.com/phan/phan/pull/5128) ([#5133](https://github.com/phan/phan/pull/5133))
- Fixed intersection types with unknown classes: Proper method resolution when intersection contains both known and unknown classes ([#5190](https://github.com/phan/phan/pull/5190))
- Fixed template type compatibility: No more false positive `PhanTypeMismatchDeclaredReturn` with template types ([#5181](https://github.com/phan/phan/pull/5181))
- Fixed readonly property access: No more false positives with `isset()` on readonly properties in `@phan-side-effect-free` classes ([#5180](https://github.com/phan/phan/pull/5180))
- Fixed switch fall-through variable tracking: Variable definitions now flow correctly through fall-through cases ([#5155](https://github.com/phan/phan/pull/5155))
- Fixed try/catch variable scope: Variable definitions in try blocks with finally clauses now track correctly ([#5152](https://github.com/phan/phan/pull/5152), [#5131](https://github.com/phan/phan/pull/5131))
- Fixed global variable type pollution in daemon mode: Incremental re-analysis no longer pollutes global variable types ([#5183](https://github.com/phan/phan/pull/5183))
- Fixed ternary in function arguments: Proper type narrowing for conditional expressions in arguments ([#5166](https://github.com/phan/phan/pull/5166))
- Fixed empty array vs non-empty union: Re-checks union arguments mixing empty and non-empty arrays ([#5115](https://github.com/phan/phan/pull/5115))
- Fixed array map callback analysis: No more false positive `PhanParamTooFewUnpack` with array_map ([#5114](https://github.com/phan/phan/pull/5114))
- Fixed static call on trait properties: No more false positives after instanceof checks ([#5111](https://github.com/phan/phan/pull/5111))
- Fixed never return type inheritance: Proper detection of inherited never methods via `parent::`/`static::` ([#5109](https://github.com/phan/phan/pull/5109))
- Fixed nested array shape field refinement: Suppressed property mismatch warnings when refining nested fields ([#5106](https://github.com/phan/phan/pull/5106))
- Fixed enums as class constants: Allow enum types as class constant values ([#5103](https://github.com/phan/phan/pull/5103))
- Fixed SID constant handling: Special-case handling for dynamically defined SID constant ([#5150](https://github.com/phan/phan/pull/5150))
- Fixed reference assignment literal type erasure: Variables involved in reference assignments now correctly erase literal types to prevent false positives ([#5197](https://github.com/phan/phan/pull/5197))

PHPDoc & Attributes:
- Fixed @deprecated detection for callable parameters: Emit PhanDeprecatedFunction when deprecated functions are passed as callable string arguments ([#4858](https://github.com/phan/phan/issues/4858))
- Fixed @phan-suppress on class constants: Suppression annotations are no longer ignored ([#5188](https://github.com/phan/phan/pull/5188))
- Fixed @phan-mandatory-param inheritance: Inherit annotation from interface methods ([#5116](https://github.com/phan/phan/pull/5116))
- Fixed @phan-pure inheritance: Exclude `__call` and `__callStatic` from automatic inheritance ([#5124](https://github.com/phan/phan/pull/5124))
- Fixed internal method purity: ArrayObject->count() now inherits pure flag from Countable ([#5122](https://github.com/phan/phan/pull/5122))
- Fixed PHPDoc type inheritance: Proper inheritance of parameter types from interfaces ([#5117](https://github.com/phan/phan/pull/5117))

Plugin Fixes:
- Fixed MoreSpecificElementTypePlugin: No more false positives with `array{}|non-empty-array<K,V>` ([#5187](https://github.com/phan/phan/pull/5187))
- Fixed UnknownElementTypePlugin: No more false positives on inherited methods ([#5177](https://github.com/phan/phan/pull/5177))
- Fixed RedundantConditionVisitor: No more false positives with static property empty() checks ([#5148](https://github.com/phan/phan/pull/5148))
- Fixed CompactPlugin: Added check for possibly undefined variables ([#5167](https://github.com/phan/phan/pull/5167))
- Fixed PHPDocRedundantPlugin: Added auto-fixer for redundant property comments ([#5178](https://github.com/phan/phan/pull/5178))

Loop & Control Flow:
- Fixed possibly infinite loop detection: No more false positives when loop condition uses array count ([#5153](https://github.com/phan/phan/pull/5153))
- Fixed `!isset()` variable tracking: Possibly-undefined flag preservation now works correctly ([#5172](https://github.com/phan/phan/pull/5172))
- Fixed redundant condition after `empty()`: Proper static property handling ([#5148](https://github.com/phan/phan/pull/5148))

AST Compatibility:
- Fixed AST version 110/120 compatibility for PHP 8.4
  - Updated TolerantASTConverter to support AST version 120
  - Fixed AST structural changes: closure 'name' field removal, parameter 'hooks' field addition, property 'hooks' field addition
  - Fixed `clone` being incorrectly treated as a function call in AST version 110+ (it's now AST_CALL instead of AST_CLONE)

Oct 4 2025, Phan 5.5.2
-----------------------
New features(Analysis):
- Detect duplicate `@template` annotations [#5082](https://github.com/phan/phan/pull/5082)
  - New issue type: `PhanTemplateTypeDuplicate` - when the same `@template` type appears more than once in one comment
  - New issue type: `PhanTemplateTypeShadowsClass` - when the same `@template` type appears in a class comment and a (non-static) method comment
- Handle intersection types in `@throws` annotations [#5073](https://github.com/phan/phan/pull/5073), [#5071](https://github.com/phan/phan/issues/5071)
- Flag `catch` variables declared as unused in PHP 8 [#5050](https://github.com/phan/phan/pull/5050)

New features(Plugins):
- UseReturnValuePlugin: support `#[\NoDiscard]` attribute [#5051](https://github.com/phan/phan/pull/5051)
  - Detects when return values of functions/methods with `#[\NoDiscard]` attribute are ignored
  - Works even when the attribute class does not exist (PHP < 8.5)

Bug fixes:
- Fix never-return type narrowing [#5078](https://github.com/phan/phan/pull/5078)
- Fix SelfType instantiation in certain contexts [#5069](https://github.com/phan/phan/pull/5069), [#5057](https://github.com/phan/phan/issues/5057)
- Fix method type inheritance with generic concrete subclass overrides [#5068](https://github.com/phan/phan/pull/5068), [#4843](https://github.com/phan/phan/issues/4843)
  - Map overridden method types before inheriting them
- Fix `static` return type resolution in traits [#5067](https://github.com/phan/phan/pull/5067), [#4845](https://github.com/phan/phan/issues/4845)
  - Resolve `static` before emitting PhanTypeMismatchReturn
- Fix handling of `@extends`/`@inherits` in PHPDoc on traits [#5061](https://github.com/phan/phan/pull/5061), [#5002](https://github.com/phan/phan/issues/5002)
  - Allow `@extends`/`@inherits` on traits to document that the trait is only used on specific classes
- Fix ArrayObject/ArrayIterator type checking with object type parameters [#5064](https://github.com/phan/phan/pull/5064)
  - Now complains about ArrayObject/ArrayIterator with objects as type parameters
- Normalize generic multi-type elements before expanding them [#5059](https://github.com/phan/phan/pull/5059), [#5049](https://github.com/phan/phan/issues/5049)
  - `(A|null)[]` and `(?A)[]` are now treated consistently
- Use `mixed` instead of empty union to substitute unspecified template types [#5058](https://github.com/phan/phan/pull/5058), [#5052](https://github.com/phan/phan/issues/5052)
  - Better handling of template types used in union types (e.g., `T|null` becomes `mixed|null` instead of just `null`)
- Fix phan_client `-l` flag handling to support one or multiple files [#5056](https://github.com/phan/phan/pull/5056)
- Fix type inference for array unions [#5047](https://github.com/phan/phan/pull/5047)
  - Infer more partial types for array union
- Increase max recursion depth in asExpandedTypes [#5046](https://github.com/phan/phan/pull/5046)
  - Fixes issues with long inheritance chains
- Restore compatibility with older php-ast versions [#5045](https://github.com/phan/phan/pull/5045)
- Consider ClosureType as callable in CallableParamPlugin [#5041](https://github.com/phan/phan/pull/5041)
- Improve handling of complex callables [#5039](https://github.com/phan/phan/pull/5039)
  - Move code for complex callables from ContextNode to UnionTypeVisitor
- Respect log_error for invalid maybe-callable FQSENs [#5038](https://github.com/phan/phan/pull/5038)

Miscellaneous:
- Add hash options argument to the 8.1 function signature delta map [#5048](https://github.com/phan/phan/pull/5048)
- Update php-ast to 1.1.3 [#5042](https://github.com/phan/phan/pull/5042)
- Add PHP 8.5 compatibility fixes
  - Fix SplObjectStorage deprecations (replaced `attach()` with `offsetSet()`, `contains()` with `offsetExists()`)
  - Add `__unserialize()` method to Type class to address PHP 8.5 deprecation
  - Suppress PHP 8.5 deprecation warnings in error handler for symfony/string compatibility

August 6 2025, Phan 5.5.1
-----------------------
New features:
- Add GitHub Issue Printer for GitHub Actions [#5025](https://github.com/phan/phan/issues/5025)
- Check write access for property using asymmetric visibility.
  New issue type: `PhanAccessSetPropertyWrongContext` [#5027](https://github.com/phan/phan/pull/5027)

Bug fixes:
- Fixed crash when using PHPDocRedundantPlugin on doc comment containing `@throws` [#5003](https://github.com/phan/phan/issues/5003)
- Infer intersection types in `instanceof` with generic types [#4673](https://github.com/phan/phan/issues/4673)
- Distinguish anonymous classes on the same line [#4823](https://github.com/phan/phan/issues/4823)
- Do not warn for trailing commas in function calls when using the polyfill parser in PHP 8 [#5008](https://github.com/phan/phan/pull/5008)
- Ignore `@extends` and `@inherit` used on interfaces, to avoid false positive `PhanAccessWrongInheritanceCategoryInternal` issues
  (phan does not support generic interfaces yet) [#5002](https://github.com/phan/phan/issues/5002)
- Addressed various limitations in analysis of generic types [#5013](https://github.com/phan/phan/pull/5013)
- Prevent generic type parameters from leaking out of function calls where some generic types aren't filled [#4982](https://github.com/phan/phan/issues/4982)
- Do not emit issues about invalid callables for parameters taking `string|callable` or `array|callable` [](https://github.com/phan/phan/issues/1648)
- Do not emit `PhanUndeclaredConstant` etc. when the constant may not be loaded yet [#4855](https://github.com/phan/phan/issues/4855)
- Fix the issue message for `CompatibleIntersectionType` to state that PHP 8.1 is required, not PHP 8.0 [#5017](https://github.com/phan/phan/pull/5017)
- Handle possibly undefined keys when merging array shapes [#4864](https://github.com/phan/phan/issues/4864)
- Type checks involving generic classes and inheritance now detect more errors when the parent and child type parameters are not the same,
  and provide substituted template types in error messages. [#5011](https://github.com/phan/phan/pull/5011)
- Support validating callable arrays where the object is of intersection type [#4851](https://github.com/phan/phan/issues/4851)
- Handle PhanAttributeWrongTarget for constructor property promotion [#4915](https://github.com/phan/phan/issues/4915)
- Improve handling of promoted properties also declared via doc comments [#5022](https://github.com/phan/phan/issues/5022)
- Improve handling of never-typed functions and methods [#4779](https://github.com/phan/phan/issues/4779)
- Improve real type inference for array union [#5029](https://github.com/phan/phan/issues/5029)

Internal changes:
- The (`@internal`) `Builder::RETURN_COMMENT_REGEX` constant no longer matches `@throws` tags. `Builder::RETURN_OR_THROWS_COMMENT_REGEX` does now [#5004](https://github.com/phan/phan/pull/5004)
- Throw an exception when emitting issues with an invalid format string [#5005](https://github.com/phan/phan/pull/5005)

June 30 2025, Phan 5.5.0
-----------------------
New features(Analysis):
- Update real signatures of internal functions for PHP 8.1, add version for PHP 8.2, 8.3, and 8.4. [#4960](https://github.com/phan/phan/pull/4960)
- Support [dynamic class constant fetch](https://www.php.net/releases/8.3/en.php#dynamic_class_constant_fetch) in PHP >= 8.3.
  New issue type, `PhanTypeInvalidConstantName`, emitted when the dynamic constant name cannot be a string. [#4963](https://github.com/phan/phan/pull/4963)
- Add basic support for [deep-cloning of readonly properties](https://wiki.php.net/rfc/readonly_amendments#proposal_2readonly_properties_can_be_reinitialized_during_cloning)
  in PHP >= 8.3. [#4962](https://github.com/phan/phan/issues/4962)
- Warn when a subclass of a generic class does not use @extends or @inherit to substitute template types [#4993](https://github.com/phan/phan/pull/4993)
  New issue type: `PhanGenericMissingParameters`
- New plugin, `AsymmetricVisibilityPlugin` to analyze properties with asymmetric visibility when running in PHP 8.4.
  New issue types: `PhanPluginAsymmetricVisibilityNoType`, `PhanPluginAsymmetricVisibilityLessRestrictive` [#4996](https://github.com/phan/phan/pull/4996)

Bug fixes:
- Fix type inference for properties with a PHPDoc type of `static` in assignments [#4883](https://github.com/phan/phan/issues/4883)
- Fix type inference for `json_decode` returning objects vs associative arrays [#4745](https://github.com/phan/phan/issues/4745)
- Fix infinite loop detection with calls to `openssl_error_string`, `ob_get_level`, and `error_get_last` [#4971](https://github.com/phan/phan/pull/4971)
- Do not emit `PhanPossiblyInfiniteRecursionSameParams` if an array element or object property was modified [#4972](https://github.com/phan/phan/issues/4972)
- Do not treat `non-empty-string` as a subtype of `callable-string`. Treat `callable-array` as a subtype of `non-empty-array` [#4974](https://github.com/phan/phan/pull/4974)
- Properly infer template types when analyzing property assignments [#4987](https://github.com/phan/phan/pull/4987)
- Fix edge cases when parsing generic types [#4992](https://github.com/phan/phan/pull/4992)
- Do not infer all iterator key/value types from PHPDoc as real types [#4986](https://github.com/phan/phan/issues/4986)

Miscellaneous:
- Update PHP >= 8.1 signatures of internal functions for [resource to object migration](https://www.php.net/manual/en/migration81.incompatible.php#migration81.incompatible.resource2object) [#4960](https://github.com/phan/phan/pull/4960)
- Emit `PhanTypeInvalidDimOffset` when accessing a string offset of a union type containing `string` [#4709](https://github.com/phan/phan/issues/4709)
- Mark `imap_header()` as removed in PHP 8.0
- Infer key/element types more accurately for callable-array [#4977](https://github.com/phan/phan/pull/4977)
- Infer parameter default type more accurately [#4398](https://github.com/phan/phan/issues/4398)

Plugins:
- Fix PHPDocToRealTypesPlugin suggesting union types containing `mixed` as a non-standalone type [#4952](https://github.com/phan/phan/issues/4952)
- Make PHPDocRedundantPlugin detect redundant `@param` annotations.
  This only warns if _all_ the `@param` are redundant, and does not flag individual redundant parameters. [#4955](https://github.com/phan/phan/issues/4955)
- Make UseReturnValuePlugin not require using the return value of `similar_text` when the `&$percent` argument is passed. [#4979](https://github.com/phan/phan/pull/4979) [#4981](https://github.com/phan/phan/pull/4981)

June 9 2025, Phan 5.4.6
-----------------------
New features(Analysis):
- Infer that `json_encode` always returns a string in PHP >= 7.3 when `JSON_THROW_ON_ERROR` is used [#4946](https://github.com/phan/phan/pull/4946)

New features(CLI, Configs):
- Allow passing `--minimum-target-php-version=native` from the command line. [#4939](https://github.com/phan/phan/pull/4939)

Bug fixes:
- Fix type of the `$gc` argument to `session_set_save_handler` [#4891](https://github.com/phan/phan/pull/4891)
- Update various `IntlDateFormatter` signatures [#4898](https://github.com/phan/phan/issues/4898)
- Fix various false positives when using `enable_class_alias_support` and two aliases refer to each other [#4897](https://github.com/phan/phan/pull/4897)
- Fix deprecation warnings when using the CSV printer in PHP 8.4 [#4913](https://github.com/phan/phan/pull/4913)
- Fix false positive `PhanParamTooFewInternal` with `exit()` in PHP 8.4 [#4888](https://github.com/phan/phan/issues/4888)
- Fix edge case false positives for inferred type of properties of `$this` [#4916](https://github.com/phan/phan/issues/4916)
- Fix false positive `PhanPossiblyUndeclaredVariable` in loops when redundant condition detection is enabled [#4885](https://github.com/phan/phan/issues/4885), [#4617](https://github.com/phan/phan/issues/4617)
- Fix crash in PHP >= 8.3 due to increment or decrement on non-literal strings [#4860](https://github.com/phan/phan/issues/4860)

Plugins:
- Fix `dir()` and `getdir()` being reversed in DeprecateAliasPlugin [#4882](https://github.com/phan/phan/pull/4882)
- Make PHPDocRedundantPlugin handle magic methods [#4931](https://github.com/phan/phan/pull/4931)
- Fix UnknownElementTypePlugin flagging variadic parameters with `mixed` type [#4927](https://github.com/phan/phan/issues/4927)
- Update PHPDocToRealTypesPlugin for PHP 8 [#4936](https://github.com/phan/phan/pull/4936)

Miscellaneous:
- Require php-ast 1.1.2 or newer in PHP 8.4+ if php-ast is installed. [#4895](https://github.com/phan/phan/pull/4895)
- Support automatically setting target PHP version from composer.json for PHP >= 8.2 [#4903](https://github.com/phan/phan/pull/4903), [#4940](https://github.com/phan/phan/pull/4940)
- Allow netresearch/jsonmapper ^5.0 [#4901](https://github.com/phan/phan/issues/4901)
- Update tests for PHP 8.4 [#4902](https://github.com/phan/phan/pull/4902), [#4907](https://github.com/phan/phan/pull/4907), [#4909](https://github.com/phan/phan/pull/4909), [#4911](https://github.com/phan/phan/pull/4911)
  [#4912](https://github.com/phan/phan/pull/4912), [#4917](https://github.com/phan/phan/pull/4917), [#4923](https://github.com/phan/phan/pull/4923), [#4925](https://github.com/phan/phan/pull/4925), [#4934](https://github.com/phan/phan/pull/4934)
- Support analyzing `exit()` in PHP 8.4 [#4908](https://github.com/phan/phan/pull/4908)
- Consistently disable the garbage collector for all entry points [#4928](https://github.com/phan/phan/pull/4928)

Aug 13 2024, Phan 5.4.5
-----------------------
New features(Analysis):
- Emit `PhanDeprecatedImplicitNullableParam` for uses of [implicitly nullable](https://wiki.php.net/rfc/deprecate-implicitly-nullable-types) parameters (`int $x = null` instead of `?int $x = null`). These can be fixed automatically via the accompanying [IssueFixer](https://github.com/phan/phan/pull/4875/commits/8e22228cae7dcea529eb3c58cbd2b63832bf7595#diff-c4e601780333523f24a0d1d62084b5dabaf37126e7673183c153f36810feb217). [#4875](https://github.com/phan/phan/pull/4875)

New features(CLI, Configs):
- Add `override_return_types` to add types to all return types. Normally, Phan only adds inferred returned types when there is no `@return` type
  or real return type signature. This setting can be disabled on individual methods by adding
  `@phan-hardcode-return-type` to the doc comment.

  Disabled by default. This is more useful with `--analyze-twice` and in conjunction with `PhoundPlugin` to
  detect more callsite possibilities. See the [PR description](https://github.com/phan/phan/pull/4874) where
  this setting was added for more details.

  (Default: `false`)

  Along with this change, we are analyzing the return types of traits a bit more aggressively now. [#4874](https://github.com/phan/phan/pull/4874)

Bug fixes:
- Fix crash in PHP 8.4 due to deprecation warning about implicitly nullable parameters [#4875](https://github.com/phan/phan/pull/4875)

Maintenance:
- Update download links for php-ast zip files [#4876](https://github.com/phan/phan/pull/4876)

Jul 25 2024, Phan 5.4.4
-----------------------
New features:
- New plugin [PhoundPlugin](https://github.com/phan/phan/blob/3a17b9697c63b4807c6cddaa4112962e49cce5d0/src/Phan/Plugin/Internal/PhoundPlugin.php#L13-L31) to populate a sqlite database with callsites of all class elements. The database can be queried to find callsites of a given class element. This was actually introduced in 5.4.3, but not announced at the time. [#18](https://github.com/phan/phan/issues/18)
- In 5.4.4, the accuracy of PhoundPlugin is improved by giving it access to the full method, property, and constant list that phan infers for a given callsite [#4865](https://github.com/phan/phan/pull/4865)

Miscellaneous:
- Fix DOMNode::insertBefore method signature [#4837](https://github.com/phan/phan/pull/4837)
- Update Google\Protobuf\Internal\Message::mergeFromJsonString method signature [#4840](https://github.com/phan/phan/pull/4840)
- Update fputcsv function signature [#4856](https://github.com/phan/phan/pull/4856)
- Update preg_replace_* function signatures [#4856](https://github.com/phan/phan/pull/4856)
- Update ReflectionClass::getConstants and ReflectionObject::getConstants method signatures [#4861](https://github.com/phan/phan/pull/4861)
- Add support to column position on file location in CodeClimatePrinter [#4862](https://github.com/phan/phan/pull/4862)

Dec 26 2023, Phan 5.4.3
-----------------------

New Features(Analysis):
- Automatically inherit `@throws` types from parent methods if `enable_phpdoc_types` is true (which it is by default). (#4757)

Miscellaneous:
- Fix ldap function signatures
- Fix a couple of array spread crash bugs
- Extend supported dependency versions of symfony/console to also allow 7.x (#4822)
- Require php-ast 1.1.1 or newer in PHP 8.3+ if php-ast is installed.

Bug fixes:
- Fix interfaces can extend BackedEnum and UnitEnum (#4782)
- Fix ini_set() signature to take any scalar since PHP 8.1 (#4806)
- Fix RedisCluster setOption/getOption signatures (#4790)
- Don't emit `PhanTypeMismatchUnpackKeyArraySpread` when `minimum_target_php_version` is `'8.1'` or newer. (#4788)
- Fix a couple of array spread crash bugs (#4780)
- Fix crash if match is used inside for-loop (#4767)
- Fix DateTime::getTimestamp return type (#4731)
- Avoid deprecation warning for ASSERT constants in php 8.3+ (#4808)
- Use `ini_set()` instead of `assert_options()` when Phan's assertion options match PHP's assert ini setting defaults to keep those values and avoid deprecation warnings in php 8.3+.
- Fix crash in AST fallback parser when parsing invalid ArgumentExpression in php 8.0+
- Fix false positive warnings and skipping internal constants declared by PECLs prefixed with `\x00` (`APCu`, `immutable_cache`)

Mar 03 2023, Phan 5.4.2
-----------------------

Miscellaneous:
- Fix wording in EmptyStatementListPlugin issue messages.
- Add a few more functions where the return value should be used.
- Fix signature of exif_read_data() #4759
- Make allow_missing_properties setting aware of AllowDynamicProperties attribute for PHP 8.2

Maintenance:
- Require php-ast 1.1.0 or newer in PHP 8.2+ if php-ast is installed.
  This release of php-ast makes the parsing of `AST_ARROW_FUNC` in php 8.2 match older php versions.
- Support parsing of PHP 8.2 syntax such as disjunctive normal form types and `readonly` classes in the polyfill/fallback parser.
- Fix bugs parsing `__halt_compiler()` in the polyfill/fallback parser.

Aug 25 2022, Phan 5.4.1
-----------------------

New Features(Analysis):
- Support parsing php 8.2's disjunctive normal form types (e.g. `A|(B&C)` (https://wiki.php.net/rfc/dnf_types). (#4699)
- Support php 8.2 class constants on trait RFC. (#4687)
  Emit `PhanCompatibleTraitConstant` when using constants on traits with a `minimum_target_php_version` below `'8.2'`
  Emit `PhanAccessClassConstantOfTraitDirectly` when directly referencing the class constant on the trait declaration.
- Emit `PhanTypeModifyImmutableObjectProperty` for PHP 8.1 `readonly` properties when modified anywhere outside of the
  declaring class's scope. (#4710)

Miscellaneous:
- Allow `array_filter` `$callback` to be null (#4715)

Bug fixes:
- Fix false positive warning in PHP < 8.0 for inferring the method signature of `new SoapFault`. (#4724)
  (The constructor was internally declared in reflection as `SoapFault::SoapFault` until php 8.0)
  Adjust the method signature of `SoapFault::__construct` to match the documentation/implementation.

Aug 08 2022, Phan 5.4.0
-----------------------

New Features(CLI, Configs):
- Add `tool/analyze_phpt` to analyze phpt files. See https://www.phpinternalsbook.com/tests/phpt_file_structure.html

New Features(Analysis):
- Support php 8.2's `true` type (https://wiki.php.net/rfc/true-type).
  Emit `PhanCompatTrueType` when `true` is used when `minimum_target_php_version` is less than 8.2.
- Emit `PhanCompatStandaloneType` instead of `PhanInvalidNode` for uses of null/false as real standalone types to support php 8.2 https://wiki.php.net/rfc/null-false-standalone-types
  (Not emitted when `minimum_target_php_version` is 8.2 or higher)
- Improve support for php 8.2 readonly classes and php 8.1 readonly properties

Bug fixes:
- Fix php 8.2.0-dev deprecation notice for `ast\Node` when running Phan in php 5.2.0 with the polyfill instead of the native php-ast version.
- Fix DuplicateArrayKeyPlugin "Implicit conversion from float ... to int" warning causing crash in php 8.1 (#4666)
- Fix slow memory leak of reference cycles in the language server - enable garbage collection for the Phan daemon/language server consistently. (#4665)
  (This fix is only enabled in php 7.3+ when using pcntl, the pcntl fallback already re-enabled garbage collection. php 7.3 improved the garbage collection efficiency for large collections of objects.)
- Move `PhanGenericConstructorTypes` warning to the class inheriting a constructor if needed (#4675)
- Fix crash when combining types for null and an array with PHP_INT_MAX as a key (#4688)
- Fix incorrect type inference for arrays with keys that were invalid UTF-8 (#4688)
- Fix error due to deprecation notice running Phan in php 8.2 due to use of `"${}"` string interpolation (#4692)

Jan 31 2022, Phan 5.3.2
-----------------------

New Features(Analysis):
- Use intersection type of original variable value and array elements when inferring type of `$var` in `in_array($var, $array)`
  instead of just the type of the array elements (#4630)
- Treat type of concatenation of one or more non-real strings as a phpdoc(non-real) string with the real type string. (#4635)
- In `phan --init`, allow inferring php 8.1 as the target php version in the generated config file. (#4655)

Maintenance:
- Allow installing xdebug-handler version ^3.0 (#4639)
- Allow installing symfony/console version ^6.0 (#4642)

Bug fixes:
- Fix AST download link for PHP 8.0+ for Windows (#4645)
- Fix dead code detection for PHP 8.0 non-capturing catch statements. (#4633)
  This should still analyze the catch body even if there is no caught exception variable.
- Ignore phpdoc comment tags that don't start at the start of a line of the doc comment (`* @sometag`) or aren't an inline tag (`* something {@sometag}`). (#4640)
  See https://docs.phpdoc.org/3.0/guide/references/phpdoc/tags/internal.html and https://docs.phpdoc.org/2.9/guides/docblocks.html

  E.g. `* This is not @abstract.` is no longer treated as an abstract method.

Dec 14 2021, Phan 5.3.1
-----------------------

New Features(Analysis):
- Emit `PhanDeprecatedPartiallySupportedCallable` for functions that work with `call_user_func($expr)` but not `$expr()`.
  The literal strings `'self'`, `'parent'`, and `'static'` in `'self::methodName'` or `['self', 'methodName']` in callables were deprecated in PHP 8.2.
- Emit `PhanDeprecatedPartiallySupportedCallableAlternateScope` for uses of callables such as `[new SubClass(), 'Base::method']` specifying an alternate scope.
- Make pass-by-ref vars result in a merged union type, not an overwritten one. (#4602)

Plugins:
- Update format string message for `PhanPluginUnknownClosureParamType` and `PhanPluginUnknownFunctionParamType`.

Bug fixes:
- Avoid crashing when running in PHP 8.2+ after php 8.2 deprecated dynamic(undeclared) properties on classes without `#[AllowDynamicProperties]`.

Nov 13 2021, Phan 5.3.0
-----------------------

New Features(Analysis):
- Fix false positive PhanPossiblyUndeclaredVariable warning when a `try` block unconditionally returns/throws/exits (#4419)
- Fix false positive warnings when analyzing enums, infer that automatically generated methods of enums exist. (#4313)
- Properly resolve template type when `getIterator` returns an `Iterator` that includes a template. (#4556)
- Fix false positives such as `PhanTypeMismatchArgumentNullable` analyzing recursive call with parameter set to literal, without real type information. (#4550)
  (e.g. `function ($retry = true) { if ($retry) {/*...*/} some_call_using_retry($retry); }`)
- Properly detect `PhanUnusedVariable` in try-catch where catch always rethrows. (#4567)
- Make read-only/write-only property detection more accurate for assignment operations (e.g. `+=`, `??=`) and increment/decrement operations. (#4570)
- Improve estimates of array sizes when analyzing calls that unpack values, based on the inferred real type set. (#4577)
- Infer that variadic parameters can have string keys (as of php 8.0) (#4579)
- Emit `PhanParamTooFewUnpack` and `PhanParamTooFewInternalUnpack` to indicate when argument unpacking may provide too few arguments to the called function. (#4577)
- Support the non-standard `@no-named-arguments` PHPDoc comment on function-likes. (#4580, #4152)
  Treat variadic parameters as list types when this annotation is used,
  warn about unpacking string arguments or explicitly passing named arguments to functions using this declaration.
- Warn about argument unpacking that may pass strings to internal functions (e.g. `var_dump(...['a' => 'unsupported'])`) (#4579)
  New issue types: `PhanSuspiciousNamedArgumentVariadicInternalUnpack`
- Support `@phan-type AliasName=UnionType` annotation in inline strings or element comments (#4562)

  These aliases will apply to remaining statements in the current
  **top-level namespace blocks,** similar to use statements, but can also be defined
  in methods and apply to subsequent methods.

  This can be of use in avoiding repetition of phpdoc for long type definitions.

  ```php
  // Alternate inline string version to work around php-ast limitations
  '@phan-type UserData = array{name: string, id: int, createdAt: DateTime}';

  /**
   * @type-alias UserData = array{name: string, id: int, createdAt: DateTime}
   * (applies to phpdoc in this and all subsequent AST nodes in the namespace block)
   */
  class ExampleElementWithPHPDoc {
      /**
       * @param UserData[] $users
       * @return list<UserData>
       */
      public function filterUsers(array $values): array { /* ... */ }
  }

  // The UserData alias is still defined and can be used in other statements

  namespace XYZ;
  // The UserData alias is no longer defined in the new namespace block.
  ```
- When analyzing calls that modify variables as pass by reference, merge old types with existing types
  to account for possibility of branches or early returns (#4602)

Plugins:
- Warn about non-empty try statements that are unlikely to throw in `EmptyStatementListPlugin` (#4555)
- Warn in `AlwaysReturnPlugin` about functions/methods with no return type that have at least one return statement with an expression, but may fall through to the end of the function body without an explicit return (#4587)

Bug fixes:
- Fix off-by-one error when inferring from comparison conditions such as `count($arr) > 0` and `count($arr) >= 1` that the array is non-empty. (#4551)
- Fix checking file path suppressed by baseline (with `/`) on windows (#4149)
- Fix crash when inferring type of array access for scalar other than int/string (e.g. `$arr[true]`) (#4573)
- Properly read `--processes N` CLI flag before checking if phan should restart without `grpc`  (#4608)

Maintenance:
- Account for a few PHP 8.0 signature changes for PDOStatement::fetchAll and Phar methods. (#4569)

Sep 14 2021, Phan 5.2.1
-----------------------

New Features(Analysis):
- Improve analysis of conditions detecting the empty/non-empty array. (#4523)
  E.g. support `if ($x === []) {...} else {...}`, `if (count($x) > 0) {...} else {...}`, etc.
- Raise severity of `PhanTypeNonVarPassByRef` to critical. It throws an Error in php 8.0+. (#3830)
- Infer from conditions such as `in_array($var, $array, true)` that $array is a non-empty array and that $var is of a type found in the elements of $array. (#2511)

Plugins:
- Emit a proper warning when `InvokePHPNativeSyntaxCheckPlugin` is passed a path to a php binary that is missing or invalid (or if the syntax check crashed). (#4116)
  Previously, Phan would crash with an error such as `fwrite(): write of 8196 bytes failed with errno=32 Broken pipe`
- Fix false positive `PhanPluginMoreSpecificActualReturnType` for phpdoc array shape return type and returned generic array. (#4531)

Bug fixes:
- Fix type inference logic that was looking for array specializations rather than array or any array subtype (#4512)
- Fix false positive `PhanUnreferencedClosure`/`PhanUnreferencedFunction` seen when a closure/function name was passed to a function such as `uasort` that already had a plugin analyzing calls of the closure. (#4090, #4519)
- Fix false positive/negative `PhanTypeMissingReturn*` instances. (#4537)

  The check was wrong and should have been checking for a statement list that throws/exits.
  Return statements can be omitted if a function unconditionally exits.

  Also, check for the real `never` return type when emitting issues
- Fix false positive `PhanPossiblyUndefinedGlobalVariable*` instance when `global $var` is used within a conditional. (#4539)
- Fix false positive `PhanPluginRedundantAssignmentInLoop` instance when a variable is modified in a catch statement with a break/continue. (#4542)
- Fix some incorrect line numbers in some plugin issues.
- Fix crash seen when parsing intersection types containing union types such as `non-empty-array&array<'a'|'b'>` (#4544)

Maintenance:
- Fix old return type signature for `get_headers` (#3273)
- Print instructions on how to upgrade php-ast to 1.0.11+ if an outdated version is installed. (#4532)

Aug 26 2021, Phan 5.2.0
-----------------------

Plugins:
- Add `AddNeverReturnTypePlugin`` which will suggest adding a phpdoc return type of `@return never`. (#4468)

Bug fixes:
- When using the polyfill parser, properly parse nullable class property declarations as nullable. (#4492)
- Don't emit PhanIncompatibleRealPropertyType for private base property. (#4426)
- Fix false positive where a method overriding an existing method could be treated as having overrides. (#4502)
- Consistently support `numeric-string` in all phpdoc
- Fix false positive `PhanTypeMismatchPropertyDefaultReal` warning for literal integer and `float` typed property. (#4507)
- Fix false positive warnings such as `PhanImpossibleTypeComparison` about string subtypes not casting to other string subtypes (#4514)

Maintenance:
- Change internal representation of FunctionSignatureMap delta files.
- Add a new exit status bit flag to `BlockExitStatusChecker` to indicate that a function will exit or infinitely loop (`STATUS_NORETURN`) (#4468)
- Internally represent the base function map using php 8.0 signatures instead of php 7.3 - applying deltas backwards has the same result (#4478)

Aug 07 2021, Phan 5.1.0
-----------------------

New Features (Analysis):
- Support running Phan 5 with AST version 80 instead of 85 but warn about php-ast being outdated.

Documentation:
- Update documentation of `--target-php-version` and `--minimum-target-php-version`

Aug 01 2021, Phan 5.0.0
-----------------------

New Features (Analysis):
- Warn about implicitly nullable parameter intersection types (`function(A&B $paramName = null)`) being a compile error.
  New issue type: `PhanTypeMismatchDefaultIntersection`
- Emit `PhanTypeMismatchArgumentSuperType` instead of `PhanTypeMismatchArgument` when passing in an object supertype (e.g. ancestor class) of an object instead of a subtype.
  Emit `PhanTypeMismatchReturnSuperType` instead of `PhanTypeMismatchReturn` when returning an object supertype (e.g. ancestor class) of an object instead of a subtype.

  Phan 5 starts warning about ancestor classes being incompatible argument or return types in cases where it previously allowed it. (#4413)

Jul 24 2021, Phan 5.0.0a4
-------------------------

New Features (Analysis):
- Use the enum class declaration type (int, string, or absent) from AST version 85 to check if enum cases are valid. (#4313)
  New issue types: `PhanSyntaxEnumCaseExpectedValue`, `PhanSyntaxEnumCaseUnexpectedValue`, `PhanTypeUnexpectedEnumCaseType`

Backwards incompatible changes:
- Bump the minimum required AST version from 80 to 85 (Required to analyze php 8.1 enum classes - 'type' was added in AST version 85).
- In php 8.1, require php-ast 1.0.14 to natively parse AST version 85.

Maintenance:
- Upgrade tolerant-php-parser from 0.1.0 to 0.1.1 to prepare to support new php syntax in the polyfill/fallback parser. (#4449)

Bug fixes:
- Fix extraction of reflection attribute target type bitmask from internal attributes such as PHP 8.1's `ReturnTypeWillChange`

Jul 15 2021, Phan 5.0.0a3
-------------------------

New Features (Analysis):
+ Support parsing php 8.1 intersection types in php-ast 1.0.13+ (#4469)
  (not yet supported in polyfill)
+ Support parsing php 8.1 first-class callable syntax in unreleased php-ast version (#4464)
+ Support parsing php 8.1 readonly property modifier (#4463)
+ Support allowing `new` expressions in php 8.1 readonly property modifier (#4460)
+ Emit `PhanTypeInvalidArrayKey` and `PhanTypeInvalidArrayKeyValue` for invalid array key literal types or values.
+ Fix false positive `PhanTypeMissingReturn`/`PhanPluginAlwaysReturnMethod` for method with phpdoc return type of `@return never`
+ Warn about direct access to static methods or properties on traits (instead of classes using those methods/properties) being deprecated in php 8.1 (#4396)
+ Add `Stringable` to allowed types for sprintf variadic arguments. This currently requires explicitly implementing Stringable. (#4466)

Bug fixes:
- Fix a crash when analyzing array literals with invalid key literal values in php 8.1.
- Fix a crash due to deprecation notices for accessing trait methods/properties directly in php 8.1

Jun 26 2021, Phan 5.0.0a2
-------------------------

New Features (Analysis):
- Improve accuracy of checks for weak type overlap for redundant condition warnings on `<=`
- Emit `PhanAccessOverridesFinalConstant` when overriding a final class constant. (#4436)
- Emit `PhanCompatibleFinalClassConstant` if class constants have the final modifier in codebases supporting a minimum target php version older than 8.1 (#4436)
- Analyze class constants declared in interfaces as if they were final in php versions prior to 8.1. (#4436)
- Warn about using $this or superglobals as a parameter or closure use. (#4336)

New Features (CLI)
- Use `var_representation`/polyfill for generating representations of values in issue messages.

Maintenance:
- Upgrade tolerant-php-parser from 0.0.23 to 0.1.0 to prepare to support new php syntax in the polyfill/fallback parser. (#4449)

Bug fixes:
- Properly warn about referencing $this from a `static fn` declared in an instance method. (#4336)
- Fix a crash getting template parameters of intersection types

May 30 2021, Phan 5.0.0a1
-------------------------

Phan 5 introduces support for intersection types, and improves the accuracy of type casting checks and type inference to catch more issues.

This is the unstable branch for alpha releases of Phan 5. Planned/remaining work is described in https://github.com/phan/phan/issues/4413

If you are migrating from Phan 4, it may be useful to set up or update a Phan [baseline file](https://github.com/phan/phan/wiki/Phan-Config-Settings#baseline_path) to catch issues such as nullable type mismatches.
https://github.com/phan/phan/wiki/Tutorial-for-Analyzing-a-Large-Sloppy-Code-Base has other advice on setting up suppressions.
For example, Phan is now more consistently warning about nullable arguments (i.e. both `\X|null` and `?\X`) in a few cases where it may have not warned about passing `\X|null` to a function that expects a non-null type.

If you are using plugins that are not part of Phan itself, they may have issues in Phan 5 due
to additional required methods being added to many of Phan's methods.

New Features (Analysis):
+ Support parsing intersection types in phpdoc and checking if intersection types satisfy type comparisons
+ Support inferring intersection types from conditions such as `instanceof`
+ Warn about impossible type combinations in phpdoc intersection types.
  New issue types: `PhanImpossibleIntersectionType`
+ Improve type checking precision for whether a type can cast to another type.
+ Improve precision of checking if a type is a subtype of another type.
+ Split out warnings about possibly invalid types for property access (non-object) and possibly invalid classes for property access
  New issue types: `PhanPossiblyUndeclaredPropertyOfClass`
+ Also check for partially invalid expressions for instance properties during assignment (`PhanPossiblyUndeclaredProperty*`)
+ Treat `@template-covariant T` as an alias of `@template T` - Previously, that tag was not parsed and `T` would be treated like a (probably undeclared) classlike name. (#4432)

Bug fixes:
+ Fix wrong expression in issue message for PhanPossiblyNullTypeMismatchProperty (#4427)

Breaking Changes:
+ Many internal methods now require a mandatory `CodeBase` instance. This will affect third party plugins.
+ Remove `--language-server-min-diagnostic-delay-ms`.

May 19 2021, Phan 4.0.7 (dev)
-----------------------

Language Server/Daemon mode:
+ Fix an uncaught exception sometimes seen checking for issue suppressions when pcntl is unavailable.

Bug fixes:
+ Don't emit `PhanCompatibleNonCapturingCatch` when `minimum_target_php_version` is `'8.0'` or newer. (#4433)
+ Stop ignoring `@return null` and `@param null $paramName` in phpdoc. (#4453)

  Stop special casing `@param null` now that Phan allows many other literal types in param types.

May 19 2021, Phan 4.0.6
-----------------------

New Features (Analysis):
+ Partially support php 8.1 enums (#4313)
  (infer the real type is the class type, that they cannot be instantiated, that enum values cannot be reused, and that class constants will exist for enum cases)

  New issue types: `PhanReusedEnumCaseValue`, `PhanTypeInstantiateEnum`, `PhanTypeInvalidEnumCaseType`, `PhanSyntaxInconsistentEnum`,
  `PhanInstanceMethodWithNoEnumCases`, `PhanInstanceMethodWithNoEnumCases`, `PhanEnumCannotHaveProperties`, `PhanUnreferencedEnumCase`,
  `PhanEnumForbiddenMagicMethod`.
+ Support php 7.4 covariant return types and contravariant parameter types when the configured or inferred `minimum_target_php_version` is `'7.4'` or newer (#3795)
+ Add initial support for the php 8.1 `never` type (in real return types and phpdoc). (#4380)
  Also add support for the phpdoc aliases `no-return`, `never-return`, and `never-returns`
+ Support casting `iterable<K, V>` to `Traversable<K, V>` with `is_object` or `!is_array` checks
+ Detect more types of expressions that never return when inferring types (e.g. when analyzing `?:`, `??` operators)
+ Use php 8.1's tentative return types from reflection (`hasTentativeReturnType`, `getTentativeReturnType`) to assume real return types of internal functions/methods (#4400)

  This can be disabled by setting `use_tentative_return_type` to `false` (e.g. when using subclasses of internal classes that return incompatible types).
+ Warn about modifying properties of classes that are immutable at runtime (enums, internal classes such as `\Closure` and `\WeakRef`, etc.) (#4313)
  New issue type: `PhanTypeModifyImmutableObjectProperty`

Dead code detection:
+ Infer that functions with a return type of `never` (or phpdoc aliases such as `no-return`) are unreachable when performing control flow analysis.
  This can be disabled by setting `dead_code_detection_treat_never_type_as_unreachable` to false

  Note that control flow is only affected when `UseReturnValuePlugin` is enabled.

Plugins:
+ In `UseReturnValuePlugin`, also start warning about when using the result of an expression that evaluates to `never`
  New issue types: `PhanUseReturnValueOfNever`

Bug fixes:
+ As part of the work on php 7.4 contravariant parameter types,
  don't automatically inherit inferred parameter types from ancestor classlikes when (1) there is no `@param` tag with a type for the parameter on the overriding method and (2) the ancestor parameter types are a subtype of the real parameter types unless

  1. `@inheritDoc` is used.
  2. This is a generic array type such as `array<string,mixed>` that is a specialization of an array type.
     If you want to indicate that the overriding method can be any array type, add `@param array $paramName`.
+ Change composer.json dependency on `composer/xdebug-handler` from `^2.0` to `^1.1|2.0` to avoid conflicting with other libraries or applications that depend on xdebug-handler 1.x (#4382)
+ Support parsing multiple declare directives in the polyfill/fallback parser (#4160)

Apr 29 2021, Phan 4.0.5
-----------------------

New Features (Analysis):
+ Fix handling of some redundant condition checks involving `non-null-mixed` and `null` (#4388, #4391)
+ Emit `PhanCompatibleSerializeInterfaceDeprecated` when a class implements Serializable without also implementing the `__serialize` and `__unserialize` methods as well. (#4387)
  PHP 8.1 deprecates the `Serializable` interface when `__serialize` and `__unserialize` aren't also implemented to be used instead of `serialize`/`unserialize`.

Maintenance:
+ Warn about running phan with multiple processes without pcntl before the analysis phase starts.
+ Start implementing `__serialize`/`__unserialize` in Phan itself in places that use `Serializable`.
+ Use different static variables in different subclasses of `Phan\Language\Type` to account for changes in static variable inheritance in php 8.1. (#4379)

Bug fixes:
+ Allow `?T` to be used in parameter/property types with `@template T` (#4388)

Apr 14 2021, Phan 4.0.4
-----------------------

New Features (CLI, Config):
+ Support `--doc-comment` flag on `tool/make_stubs` to emit the doc comments Phan
  is using for internal elements along with the stubs.
  (these are the doc comments Phan would use for hover text in the language server)
+ Allow `target_php_version` and `minimum_target_php_version` to be 8.1 or newer.

New Features (Analysis):
+ Support the php 8.1 array unpacking with string keys RFC (#4358).
  Don't emit warnings about array unpacking with string keys when `minimum_target_php_version` is '8.1' or newer.
+ Support php 8.1 `array_is_list(array $array): bool` conditional and its negation. (#4348)
+ Fix some false positive issues when trying to eagerly evaluate expressions without emitting issues (#4377)

Bug fixes:
+ Fix crash analyzing union type in trait (#4383)

Maintenance:
+ Update from xdebug-handler 1.x to 2.0.0 to support Xdebug 3 (#4382)

Plugins:
+ Cache plugin instances in `ConfigPluginSet`. This is useful for unit testing stateless plugins which declare the plugin class in the same file returning the plugin instance. (#4352)

Jan 29 2021, Phan 4.0.3
-----------------------

New Features:
+ Support inferring iterable value types/keys from `getIterator` returning an ordinary `Iterator<X>` (previously only inferred types for subclasses of Iterator)

Bug fixes:
+ Fix crash when rendering `[...$x]` in an issue message (#4351)
+ Infer that `if ($x)` `converts non-null-mixed` to `non-empty-mixed`
+ Fix false positive warning case for PhanParamSignaturePHPDocMismatchParamType when a phpdoc parameter has a default value (#4357)
+ Properly warn about accessing a private class constant as `self::CONST_NAME` from inside of a subclass of the constant's declaring class (#4360)
+ Properly infer `allow_method_param_type_widening` from `minimum_target_php_version` to avoid false positive `PhanParamSignatureRealMismatchHasNoParamType`.

Jan 09 2021, Phan 4.0.2
-----------------------

New Features:
+ Improve suggestions for `PhanUndeclaredThis` inside of static methods/closures (#4336)

Language Server/Daemon mode:
+ Properly generate code completions for `::` and `->` at the end of a line on files using Windows line endings(`\r\n`) instead of Unix newlines(`\n`) on any OS (#4345)
  Previously, those were not completed.

Bug fixes:
+ Fix false positive `PhanParamSignatureMismatch` for variadic overriding a function using `func_get_args()` (#4340)
+ Don't emit PhanTypeNoPropertiesForeach for the Countable interface on its own. (#4342)
+ Fix false positive type mismatch warning for casts from callable-object/callable-array/callable-string
  to `function(paramtypes):returntype` (#4343)

Dec 31 2020, Phan 4.0.1
-----------------------

New Features:
+ Emit `PhanCompatibleAssertDeclaration` when declaring a function called `assert`. (#4333)

Bug fixes:
+ Fix false positive `PhanInvalidConstantExpression` for named arguments in attributes (#4334)

Merge changes from Phan 3.2.10

Dec 23 2020, Phan 4.0.0
-----------------------

+ Merge changes from Phan 3.2.9.
+ Relax minimum php-ast restrictions when polyfill is used for Phan 4.
+ Fix conflicting class constant seen in polyfill when php-ast 1.0.6 was installed.

The Phan v4 release line has the following changes from Phan 3:
- Bump the minimum required AST version from 70 to 80 (Required to analyze php 8.0 attributes - the rest of the php 8.0 syntax changes are supported in both Phan 3 and Phan 4).
  A few third party plugins may be affected by the increase of the AST version.
- Supports analyzing whether `#[...]` attributes are used properly when run with PHP 8.0+

Dec 23 2020, Phan 4.0.0-RC2
---------------------------

Merge changes from Phan 3.2.8.

Dec 13 2020, Phan 4.0.0-RC1
---------------------------

Merge changes from Phan 3.2.7.

Nov 27 2020, Phan 4.0.0-alpha5
------------------------------

Merge changes from Phan 3.2.6.

Nov 26 2020, Phan 4.0.0-alpha4
------------------------------

Merge changes from Phan 3.2.5.

Nov 12 2020, Phan 4.0.0-alpha3
------------------------------

Merge changes from Phan 3.2.4.

Oct 12 2020, Phan 4.0.0-alpha2
------------------------------

Merge changes from Phan 3.2.3.

Sep 19 2020, Phan 4.0.0-alpha1
------------------------------

New features (Analysis):
+ Support analyzing PHP 8.0 attributes when Phan is run with php 8.0 or newer.
  Warn if the attribute syntax is likely to be incompatible in php 7.
  Warn if using attributes incorrectly or with incorrect argument lists.

  New issue types: `PhanCompatibleAttributeGroupOnSameLine`, `PhanCompatibleAttributeGroupOnMultipleLines`,
  `PhanAttributeNonAttribute`, `PhanAttributeNonClass`, `PhanAttributeNonRepeatable`,
  `PhanUndeclaredClassAttribute`, `PhanAttributeWrongTarget`, `PhanAccessNonPublicAttribute`.

Backwards incompatible changes:
+ Switch from AST version 70 to AST version 80.
  `php-ast` should be upgraded to version 1.0.10-dev or newer.
+ Drop the no-op `--polyfill-parse-all-doc-comments` flag.

Miscellaneous:
+ Make various classes from Phan implement `Stringable`.

Dec 31 2020, Phan 3.2.10 (dev)
-----------------------

Bug fixes:
+ Fix false positive PhanPossiblyFalseTypeReturn with strict type checking for substr when target php version is 8.0+ (#4335)

Dec 26 2020, Phan 3.2.9
-----------------------

Bug fixes:
+ Fix a few parameter names for issue messages (#4316)
+ Fix bug that could cause Phan not to warn about `SomeClassWithoutConstruct::__construct`
  in some edge cases. (#4323)
+ Properly infer `self` is referring to the current object context even when the object context is unknown in namespaces. (#4070)

Deprecations:
+ Emit a deprecation notice when running this in PHP 7 and php-ast < 1.0.7. (#4189)
  This can be suppressed by setting the environment variable `PHAN_SUPPRESS_AST_DEPRECATION=1`.

Dec 23 2020, Phan 3.2.8
-----------------------

Bug fixes:
+ Fix false positive PhanUnusedVariable for variable redefined in loop (#4301)
+ Fix handling of `-z`/`--signature-compatibility` - that option now enables `analyze_signature_compatibility` instead of disabling it. (#4303)
+ Fix possible `PhanCoalescingNeverUndefined` for variable defined in catch block (#4305)
+ Don't emit `PhanCompatibleConstructorPropertyPromotion` when `minimum_target_php_version` is 8.0 or newer. (#4307)
+ Infer that PHP 8.0 constructor property promotion's properties have write references. (#4308)
  They are written to by the constructor.
+ Inherit phpdoc parameter types for the property declaration in php 8.0 constructor property promotion (#4311)

Dec 13 2020, Phan 3.2.7
-----------------------

New features (Analysis):
+ Update real parameter names to match php 8.0's parameter names for php's own internal methods (including variadics and those with multiple signatures). (#4263)
  Update real parameter names, types, and return types for some PECL extensions.
+ Raise the severity of some php 8.0 incompatibility issues to critical.
+ Fix handling of references after renaming variadic reference parameters of `fscanf`/`scanf`/`mb_convert_variables`
+ Mention if PhanUndeclaredFunction is potentially caused by the target php version being too old. (#4230)
+ Improve real type inference for conditionals on literal types (#4288)
+ Change the way the real type set of array access is inferred for mixes of array shapes and arrays (#4296)
+ Emit `PhanSuspiciousNamedArgumentVariadicInternal` when using named arguments with variadic parameters of internal functions that are
  not among the few reflection functions known to support named arguments. (#4284)
+ Don't suggest instance properties as alternatives to undefined variables inside of static methods.

Bug fixes:
+ Support a `non-null-mixed` type and change the way analysis involving nullability is checked for `mixed` (phpdoc and real). (#4278, #4276)

Nov 27 2020, Phan 3.2.6
-----------------------

New features (Analysis):
+ Update many more real parameter names to match php 8.0's parameter names for php's own internal methods. (#4263)
+ Infer that an instance property exists for PHP 8.0 constructor property promotion. (#3938)
+ Infer types of properties from arguments passed into constructor for PHP 8.0 constructor property promotion. (#3938)
+ Emit `PhanInvalidNode` and `PhanRedefineProperty` when misusing syntax for constructor property promotion. (#3938)
+ Emit `PhanCompatibleConstructorPropertyPromotion` when constructor property promotion is used. (#3938)
+ Emit `PhanSuspiciousMagicConstant` when using `__FUNCTION__` inside of a closure. (#4222)

Nov 26 2020, Phan 3.2.5
-----------------------

New features (Analysis):
+ Convert more internal function signature types from resource to the new object types with `target_php_version` of `8.0`+ (#4245, #4246)
+ Make internal function signature types and counts consistent with PHP 8.0's `.php.stub` files used to generate some reflection information.

Bug fixes
+ Fix logic error inferring the real key type of lists and arrays
  and infer that the real union type of arrays is `array<int,something>`
  when all keys have real type int. (#4251)
+ Fix rendering of processed item count in `--long-progress-bar`.

Miscellaneous:
+ Rename OCI-Collection and OCI-Lob to OCICollection and OCILob internally to prepare for php 8 support.
  (Previously `OCI_Collection` and `OCI_Lob` were used to be valid fqsens internally)

Nov 12 2020, Phan 3.2.4
-----------------------

New features (Analysis):
+ Partially support `self<A>` and `static<B>` in phpdoc types. (#4226)
  This support is incomplete and may run into issues with inheritance.

Bug fixes:
+ Properly infer the literal string value of `__FUNCTION__` for global functions in namespaces (#4231)
+ Fix false positive `PhanPossiblyInfiniteLoop` for `do {} while (false);` that is unchangeably false (#4236)
+ Infer that array_shift and array_pop return null when the passed in array could be empty, not false. (#4239)
+ Handle `PhpToken::getAll()` getting renamed to `PhpToken::tokenize()` in PHP 8.0.0RC4. (#4189)

Oct 12 2020, Phan 3.2.3
-----------------------

New features (CLI, Config):
+ Add `light_high_contrast` support for `--color-scheme`. (#4203)
  This may be useful in terminals or CI web pages that use white backgrounds.

New features (Analysis):
+ Infer that `parent::someMethodReturningStaticType()` is a subtype of the current class, not just the parent class. (#4202)
+ Support phpdoc `@abstract` or `@phan-abstract` on non-abstract class constants, properties, and methods
  to indicate that the intent is for non-abstract subclasses to override the definition. (#2278, #2285)
  New issue types: `PhanCommentAbstractOnInheritedConstant`, `PhanCommentAbstractOnInheritedProperty`, `PhanCommentOverrideOnNonOverrideProperty`

  For example, code using `static::SOME_CONST` or `static::$SOME_PROPERTY` or `$this->someMethod()`
  may declare a placeholder `@abstract` constant/property/method,
  and use this annotation to ensure that all non-abstract subclasses override the constant/property/method
  (if using real abstract methods is not practical for a use case)
+ Warn about `@override` on properties that do not override an ancestor's property definition.
  New issue type: `PhanCommentOverrideOnNonOverrideProperty`.
  (Phan already warns for constants and methods)

Plugins:
+ Emit `PhanPluginUseReturnValueGenerator` for calling a function returning a generator without using the returned Generator. (#4013)

Bug fixes:
+ Properly analyze the right hand side for `$cond || throw ...;` (e.g. emit `PhanCompatibleThrowException`) (#4199)
+ Don't infer implications of `left || right` on the right hand expression when the right hand side has no side effects. (#4199)
+ Emit `PhanTypeInvalidThrowStatementNonThrowable` for thrown expressions that definitely aren't `\Throwable`
  even when `warn_about_undocumented_throw_statements` is disabled or the throw expression is in the top level scope. (#4200)
+ Increase the minimum requirements in composer.json to what Phan actually requires. (#4217)

Sep 19 2020, Phan 3.2.2
-----------------------

New features (Analysis):
+ Improve handling of missing argument info when analyzing calls to functions/methods.
  This will result in better issue detection for inherited methods or methods which Phan does not have type info for.

Bug fixes:
+ Fix false positive `PhanUnusedVariable` in `for (; $loop; ...) {}` (#4191)
+ Don't infer defaults of ancestor class properties when analyzing the implementation of `__construct`. (#4195)
  This is only affects projects where the config setting `infer_default_properties_in_construct` is overridden to be enabled.
+ Check `minimum_target_php_version` for more compatibility warnings about parameter types.

Sep 13 2020, Phan 3.2.1
-----------------------

New features (Analysis):
+ Don't compare parameter types against alternate method signatures which have too many required parameters.
  (e.g. warn about `max([])` but not `max([], [1])`)
+ Support `/** @unused-param $param_name */` in doc comments as an additional way to support suppressing warnings about individual parameters being unused.
+ Warn about loop conditions that potentially don't change due to the body of the loop.
  This check uses heuristics and is prone to false positives.
  New issue types: `PhanPossiblyInfiniteLoop`
+ Treat `unset($x);` as shadowing variable definitions during dead code detection.
+ Change the way `$i++`, `--$i`, etc. are analyzed during dead code detection
+ Properly enable `allow_method_param_type_widening` by default when the inferred `minimum_target_php_version` is `'7.2'` or newer. (#4168)
+ Start preparing for switching to AST version 80 in an upcoming Phan 4 release. (#4167)`

Bug fixes:
+ Fix various crashes in edge cases.
+ Fix crash with adjacent named labels for gotos.
+ Fix false positive unused parameter warning with php 8.0 constructor property promotion.

Plugins:
+ Warn about `#` comments in `PHPDocInWrongCommentPlugin` if they're not used for the expected `#[` syntax of php 8.0 attributes.

Maintenance:
+ Update polyfill/fallback parser to properly skip attributes in php 8.0.
  The upcoming Phan 4 release will support analyzing attributes, which requires AST version 80.

Aug 25 2020, Phan 3.2.0
-----------------------

New features (CLI, Config):
+ **Add the `minimum_target_php_version` config setting and `--minimum-target-php-version` CLI flag.** (#3939)
  Phan will use this instead of `target_php_version` for some backwards compatibility checks
  (i.e. to check that the feature in question is supported by the oldest php version the project supports).

  If this is not configured, Phan will attempt to use the composer.json version ranges if they are available.
  Otherwise, `target_php_version` will be used.

  Phan will use `target_php_version` instead if `minimum_target_php_version` is greater than `target_php_version`.

  Update various checks to use `minimum_target_php_version` instead of `target_php_version`.
+ Add `--always-exit-successfully-after-analysis` flag.
  By default, phan exits with a non-zero exit code if 1 or more unsuppressed issues were reported.
  When this CLI flag is set, phan will instead exit with exit code 0 as long as the analysis completed.
+ Include the installed php-ast version and the php version used to run Phan in the output of `phan --version`. (#4147)

New features (Analysis):
+ Emit `PhanCompatibleArrowFunction` if using arrow functions with a minimum target php version older than php 7.4.
+ Emit `PhanCompatibleMatchExpression` if using match expressions with a minimum target php version older than php 8.0.
+ Emit `PhanNoopRepeatedSilenceOperator` for `@@expr` or `@(@expr)`.
  This is less efficient and only makes a difference in extremely rare edge cases.
+ Avoid false positives for bitwise operations on floats such as unsigned 64-bit numbers (#4106)
+ Incomplete support for analyzing calls with php 8.0's named arguments. (#4037)
  New issue types: `PhanUndeclaredNamedArgument*`, `PhanDuplicateNamedArgument*`,
  `PhanMissingNamedArgument*`,
  `PhanDefinitelyDuplicateNamedArgument`, `PhanPositionalArgumentAfterNamedArgument`, and
  `PhanArgumentUnpackingUsedWithNamedArgument`, `PhanSuspiciousNamedArgumentForVariadic`
+ Incomplete support for analyzing uses of PHP 8.0's nullsafe operator(`?->`) for property reads and method calls. (#4067)
+ Warn about using `@var` where `@param` should be used (#1366)
+ Treat undefined variables as definitely null/undefined in various places
  when they are used outside of loops and the global scope. (#4148)
+ Don't warn about undeclared global constants after `defined()` conditions. (#3337)
  Phan will infer a broad range of types for these constants that can't be narrowed.
+ Parse `lowercase-string` and `non-empty-lowercase-string` in phpdoc for compatibility, but treat them like ordinary strings.
+ Emit `PhanCompatibleTrailingCommaParameterList` and `PhanCompatibleTrailingCommaArgumentList` **when the polyfill is used**. (#2269)
  Trailing commas in argument lists require a minimum target version of php 7.3+,
  and trailing commas in parameters or closure use lists require php 8.0+.

  This is only available in the polyfill because the native `php-ast` parser
  exposes the information that php itself tracks internally,
  and php deliberately does not track whether any of these node types have trailing commas.

  There are already other ways to detect these backwards compatibility issues,
  such as `--native-syntax-check path/to/php7.x`.
+ Warn about variable definitions that are unused due to fallthroughs in switch statements. (#4162)

Plugins:
+ Add more aliases to `DeprecateAliasPlugin`

Miscellaneous:
+ Raise the severity of `PhanUndeclaredConstant` and `PhanStaticCallToNonStatic` from normal to critical.
  Undeclared constants will become a thrown `Error` at runtime in PHP 8.0+.

Bug fixes:
+ Suppress `PhanParamNameIndicatingUnused` in files loaded from `autoload_internal_extension_signatures`
+ Improve compatibility of polyfill/fallback parser with php 8.0
+ Also try to check against the realpath() of the current working directory when converting absolute paths
  to relative paths.
+ Generate baseline files with `/` instead of `\` on Windows in `--save-baseline` (#4149)

Jul 31 2020, Phan 3.1.1
-----------------------

New features (CLI, Config):
+ Add `--baseline-summary-type={ordered_by_count,ordered_by_type,none}` to control the generation
  of the summary comment generated by `--save-baseline=path/to/baseline.php` (#4044)
  (overrides the new `baseline_summary_type` config).
  The default comment summary (`ordered_by_count`) is prone to merge conflicts in large projects.
  This does not affect analysis.
+ Add `tool/phan_repl_helpers.php`, a prototype tool that adds some functionality to `php -a`.
  It can be required by running `require_once 'path/to/phan/tool/phan_repl_helpers.php'` during an interactive session.

  - This replaces the readline code completion and adds autocomplete for `->` on global variables.
    This is currently buggy and very limited, and is missing some of the code completion functionality that is available in `php -a`.
    (And it's missing a lot of the code completion functionality from the language server)
  - This adds a global function `help($element_name_or_object)`. Run `help('help')` for usage and examples.
  - Future releases may advantage of Phan's parsing/analysis capabilities in more ways.
  - Several alternatives to the php shell already exist, such as [psysh](https://github.com/bobthecow/psysh).
    `tool/phan_repl_helpers.php` is an experiment in augmenting the interactive php shell, not an alternative shell.
+ Update progress bar during class analysis phase. (#4099)

New features (Analysis):
+ Support casting `iterable<SubClass>` to `iterable<BaseClass>` (#4089)
+ Change phrasing for `analyze` phase in `--long-progress-bar` with `--analyze-twice`
+ Add `PhanParamNameIndicatingUnused` and `PhanParamNameIndicatingUnusedInClosure`
  to indicate that using parameter names(`$unused*`, `$_`) to indicate to Phan that a parameter is unused is no longer recommended. (#4097)
  Suppressions or the `@param [Type] $param_name @unused-param` syntax can be used instead.
  PHP 8.0 will introduce named argument support.
+ Add a message to `PhanParamSignatureMismatch` indicating the cause of the issue being emitted. (#4103)
  Note that `PhanParamSignaturePHPDocMismatch*` and `PhanParamSignatureReal*` have fewer false positives.
+ Warn about invalid types in class constants. (#4104)
  Emit `PhanUndeclaredTypeClassConstant` if undeclared types are seen in phpdoc for class constants.
  Emit `PhanCommentObjectInClassConstantType` if object types are seen in phpdoc for class constants.
+ Warn about `iterable<UndeclaredClass>` containing undeclared classes. (#4104)

Language Server/Daemon mode:
+ Include PHP keywords such as `__FILE__`, `switch`, `function`, etc. in suggestions for code completions.

Plugins:
+ Make `DuplicateExpressionPlugin` warn if adjacent statements are identical. (#4074)
  New issue types: `PhanPluginDuplicateAdjacentStatement`.
+ Consistently make `PhanPluginPrintfNonexistentArgument` have critical severity. (#4080)
  Passing too few format string arguments (e.g. `printf("%s %s", "Hello,")`) will be an `ArgumentCountError` in PHP 8.

Bug fixes:
+ Fix false positive `PhanParamSignatureMismatch` issues (#4103)
+ Fix false positive `PhanParamSignaturePHPDocMismatchHasParamType` seen for magic method override of a real method with no real signature types. (#4103)

Jul 16 2020, Phan 3.1.0
-----------------------

New features (CLI, Config):
+ Add `--output-mode=verbose` to print the line of code which caused the issue to be emitted after the textual issue output.
  This is only emitted if the line is not whitespace, could be read, and does not exceed the config setting `max_verbose_snippet_length`.
+ Add `included_extension_subset` to limit Phan to using the reflection information to a subset of available extensions. (#4015)
  This can be used to make Phan warn about using constants/functions/classes that are not in the target environment or dependency list
  of a given PHP project/library.
  Note that this may cause issues if a class from an extension in this list depends on classes from another extension that is outside of this list.

New features (Analysis):
+ Don't emit `PhanTypeInvalidLeftOperandOfBitwiseOp` and other binary operation warnings for `mixed`
+ Emit `PhanIncompatibleRealPropertyType` when real property types are incompatible (#4016)
+ Change the way `PhanIncompatibleCompositionProp` is checked for. (#4024)
  Only emit it when the property was redeclared in an inherited trait.
+ Emit `PhanProvidingUnusedParameter` when passing an argument to a function with an optional parameter named `$unused*` or `$_`. (#4026)
  This can also be suppressed on the functionlike's declaration, and should be suppressed if this does not match the project's parameter naming.
  This is limited to functions with no overrides.
+ Emit `PhanParamTooFewInPHPDoc` when a parameter that is marked with `@phan-mandatory-param` is not passed in. (#4026)
  This is useful when needing to preserve method signature compatibility in a method override, or when a parameter will become mandatory in a future backwards incompatible release of a project.
+ Emit `PhanTypeMismatchArgumentProbablyReal` instead of `PhanTypeMismatchArgument` when the inferred real type of an argument has nothing in common with the phpdoc type of a user-defined function/method.
  This is usually a stronger indicator that the phpdoc parameter type is inaccurate/incomplete or the argument is incorrect.
  (Overall, fixing phpdoc errors may help ensure compatibility long-term if the library/framework being used moves to real types (e.g. php 8.0 union types) in the future.)

  **Note that Phan provides many ways to suppress issues (including the `--save-baseline=.phan/baseline.php` and `--load-baseline=.phan/baseline.php` functionality) in case
  the switch to `ProbablyReal` introduces too many new issues in your codebase.**
  (The new `ProbablyReal` issues are more severe than the original issue types.
  When they're suppressed, the original less severe issue types will also be suppressed)
+ Emit `PhanTypeMismatchReturnProbablyReal` instead of `PhanTypeMismatchReturn` when the inferred real return type has nothing in common with the declared phpdoc return type of a user-defined function/method. (#4028)
+ Emit `PhanTypeMismatchPropertyProbablyReal` instead of `PhanTypeMismatchProperty` when the inferred assigned property type has nothing in common with a property's declared phpdoc type. (#4029)
+ Emit `PhanTypeMismatchArgumentInternalProbablyReal` instead of `PhanTypeMismatchArgumentInternal` in a few more cases.
+ Be stricter about checking if callables/closures have anything in common with other types.
+ Preserve more specific phpdoc types when the php 8.0 `mixed` type is part of the real type set.
+ Also emit `PhanPluginUseReturnValueNoopVoid` when a function/method's return type is implicitly void (#4049)
+ Support `@param MyType $name one line description @unused-param` to suppress warnings about individual unused method parameters.
  This is a new alias of `@phan-unused-param`.
+ Support analyzing [PHP 8.0's match expression](https://wiki.php.net/rfc/match_expression_v2). (#3970)

Plugins:
+ Warn and skip checks instead of crashing when running `InlineHTMLPlugin` without the `tokenizer` extension installed. (#3998)
+ Support throwing `\Phan\PluginV3\UnloadablePluginException` instead of returning a plugin object in plugin files.
+ When a plugin registers for a method definition with `AnalyzeFunctionCallCapability`, automatically register the same closure for all classlikes using the same inherited definition of that method. (#4021)
+ Add `UnsafeCodePlugin` to warn about uses of `eval` or the backtick string shorthand for `shell_exec()`.
+ Add `DeprecateAliasPlugin` to mark known aliases such as `sizeof()` or `join()` as deprecated.
  Implement support for `--automatic-fix`.
+ Add `PHPDocInWrongCommentPlugin` to warn about using `/*` instead of `/**` with phpdoc annotations supported by Phan.

Miscellaneous
+ Update more unit tests for php 8.0.
+ Emit a warning and load an extremely limited polyfill for `filter_var` to parse integers/floats if the `filter` extension is not loaded.

Bug Fixes:
+ Make suppressions on trait methods/properties consistently apply to the inherited definitions from classes/traits using those traits.
+ Fix false positive where Phan would think that union types with real types containing `int` and other types had an impossible condition.
  Fix another false positive checking if `?A|?B` can cast to another union type.

Jul 03 2020, Phan 3.0.5
-----------------------

New features(CLI, Configs):
+ Add `-X` as an alias of `--dead-code-detection-prefer-false-positive`.

New features(Analysis):
+ Emit `PhanTypeInvalidLeftOperandOfBitwiseOp` and `PhanTypeInvalidRightOperandOfBitwiseOp` for argument types to bitwise operations other than `int|string`.
  (affects `^`, `|`, `&`, `^=`, `|=`, `&=`)

Bug fixes:
+ Fix false positives in php 8.0+ type checking against the real `mixed` type. (#3994)
+ Fix unintentionally enabling GC when the `pcntl` extension is not enabled. (#4000)
  It should only be enabled when running in daemon mode or as a language server.

Jul 01 2020, Phan 3.0.4
-----------------------

New features(Analysis):
+ Emit `PhanTypeVoidExpression` when using an expression returning `void` in places such as array keys/values.
+ More accurately infer unspecified types when closures are used with `array_map` (#3973)
+ Don't flatten array shapes and literal values passed to closures when analyzing closures. (Continue flattening for methods and global functions)
+ Link to documentation for internal stubs as a suggestion for undeclared class issues when Phan has type information related to the class in its signature files.
  See https://github.com/phan/phan/wiki/Frequently-Asked-Questions#undeclared_element
+ Properly render the default values if available(`ReflectionParameter->isDefaultValueAvailable()`) in php 8.0+.
+ Properly set the real union types based on reflection information for functions/methods in more edge cases.
+ Properly infer that union types containing the empty array shape are possibly empty after sorting (#3980)
+ Infer a more accurate real type set from unary ops `~`, `+`, and `-` (#3991)
+ Improve ability to infer assignments within true branch of complex expressions in conditions such as `if (A && complex_expression) { } else { }` (#3992)

Plugins:
+ Add `ShortArrayPlugin`, to suggest using `[]` instead of `array()` or `list()`
+ In `DuplicateExpressionPlugin`, emit `PhanPluginDuplicateExpressionAssignmentOperation` if `X = X op Y` is seen and it can be converted to `X op= Y` (#3985)
  (excluding `??=` for now)
+ Add `SimplifyExpressionPlugin`, to suggest shortening expressions such as `$realBool ? true : false` or `$realBool === false`
+ Add `RemoveDebugStatementPlugin`, to suggest removing debugging output statements such as `echo`, `print`, `printf`, `fwrite(STDERR, ...)`, `var_export(...)`, inline html, etc.
  This is only useful in applications or libraries that print output in only a few places, as a sanity check that debugging statements are not accidentally left in code.

Bug fixes:
+ Treat `@method static foo()` as an instance method returning the union type `static` (#3981)
  Previously, Phan treated it like a static method with type `void` based on an earlier phpdoc spec.
+ Fix the way that Phan inferred the `finally` block's exit status affected the `try` block. (#3987)

Jun 21 2020, Phan 3.0.3
-----------------------

New features(Analysis):
+ Include the most generic types when conditions such as `is_string()` to union types containing `mixed` (#3947)
+ More aggressively infer that `while` and `for` loop bodies are executed at least once in functions outside of other loops (#3948)
+ Infer the union type of `!$expr` from the type of `$expr` (#3948)
+ Re-enable `simplify_ast` by default in `.phan/config.php` (#3944, #3945)
+ Avoid false positives in `--constant-variable-detection` for `++`/`--`
+ Make `if (!$nullableValue) { }` remove truthy literal scalar values such as `'value'` and `1` and `1.0` when they're nullable
+ Emit `PhanTypeVoidArgument` when passing a void return value as a function argument (#3961)
+ Correctly merge the possible union types of pass-by-reference variables (#3959)
+ Improve php 8.0-dev shim support. Fix checking for array references and closure use references in php 8.0+.
+ More aggressively check if expression results should be used for conditionals and binary operators.

Plugins:
+ Add `ConstantVariablePlugin` to point out places where variables are read when they have only one possible scalar value. (#3953)
  This may help detect logic errors such as `$x === null ? json_encode($x) : 'default'` or code that could be simplified,
  but most issues it emits wouldn't be worth fixing due to hurting readability or being false positives.
+ Add `MergeVariableInfoCapability` for plugins to hook into ContextMergeVisitor and update data for a variable
  when merging the outcome of different scopes. (#3956)
+ Make `UseReturnValuePlugin` check if a method is declared as pure before using the dynamic checks based on percentage of
  calls where the return value is used, if that option is enabled.
+ In `DuplicateArrayKeyPlugin`, properly check for duplicate non-scalar cases.

Language Server/Daemon mode:
+ Fix bug where the Phan daemon would crash on the next request after analyzing a file outside of the project being analyzed,
  when pcntl was disabled or unavailable (#3954)

Bug fixes:
+ Fix `PhanDebugAnnotation` output for variables after the first one in `@phan-debug-var $a, $b` (#3943)
+ Use the correct constant to check if closure use variables are references in php 8.0+

Miscellaneous:
+ Update function signature stubs for the `memcache` PECL (#3841)

Jun 07 2020, Phan 3.0.2
-----------------------

New features(CLI, Configs):
+ Add `--dead-code-detection-prefer-false-positive` to run dead code detection,
  erring on the side of reporting potentially dead code even when it is possibly not dead.
  (e.g. when methods of unknown objects are invoked, don't mark all methods with the same name as potentially used)

New features(Analysis):
+ Fix false positive `PhanAbstractStaticMethodCall` (#3935)
  Also, properly emit `PhanAbstractStaticMethodCall` for a variable containing a string class name.

Plugins:
+ Fix incorrect check and suggestion for `PregRegexCheckerPlugin`'s warning if
  `$` allows an optional newline before the end of the string when the configuration includes
  `['plugin_config' => ['regex_warn_if_newline_allowed_at_end' => true]]`) (#3938)
+ Add `BeforeLoopBodyAnalysisCapability` for plugins to analyze loop conditions before the body (#3936)
+ Warn about suspicious param order for `str_contains`, `str_ends_with`, and `str_starts_with` in `SuspiciousParamOrderPlugin` (#3934)

Bug fixes:
+ Don't report unreferenced class properties of internal stub files during dead code detection
  (i.e. files in `autoload_internal_extension_signatures`).
+ Don't remove the leading directory separator when attempting to convert a file outside the project to a relative path.
  (in cases where the directory is different but has the project's name as a prefix)

Jun 04 2020, Phan 3.0.1
-----------------------

New features(Analysis):
+ Support analysis of php 8.0's `mixed` type (#3899)
  New issue types: `PhanCompatibleMixedType`, `PhanCompatibleUseMixed`.
+ Treat `static` and `false` like real types and emit more severe issues in all php versions.
+ Improve type inferences from negated type assertions (#3923)
  (analyze more expression kinds, infer real types in more places)
+ Warn about unnecessary use of `expr ?? null`. (#3925)
  New issue types: `PhanCoalescingNeverUndefined`.
+ Support PHP 8.0 non-capturing catches (#3907)
  New issue types: `PhanCompatibleNonCapturingCatch`.
+ Infer type of `$x->magicProp` from the signature of `__get`
+ Treat functions/methods that are only called by themselves as unreferenced during dead code detection.
+ Warn about `each()` being deprecated when the `target_php_version` is php 7.2+. (#2746)
  This is special cased because PHP does not flag the function itself as deprecated in `ReflectionFunction`.
  (PHP only emits the deprecation notice for `each()` once at runtime)

Miscellaneous:
+ Check for keys that are too long when computing levenshtein distances (when Phan suggests alternatives).

Plugins:
+ Add `AnalyzeLiteralStatementCapability` for plugins to analyze no-op string literals (#3911)
+ In `PregRegexCheckerPlugin`, warn if `$` allows an optional newline before the end of the string
  when configuration includes `['plugin_config' => ['regex_warn_if_newline_allowed_at_end' => true]]`) (#3915)
+ In `SuspiciousParamOrderPlugin`, warn if an argument has a near-exact name match for a parameter at a different position (#3929)
  E.g. warn about calling `foo($b)` or `foo(true, $this->A)` for `function foo($a = false, $b = false)`.
  New issue types: `PhanPluginSuspiciousParamPosition`, `PhanPluginSuspiciousParamPositionInternal`

Bug fixes:
+ Fix false positive `PhanTypeMismatchPropertyDefault` involving php 7.4 typed properties with no default
  and generic comments (#3917)
+ Don't remove leading directory separator when attempting to convert a file outside the project to a relative path.

May 09 2020, Phan 3.0.0
-----------------------

New features(CLI, Config):
+ Support `PHAN_COLOR_PROGRESS_BAR` as an environment variable to set the color of the progress bar.
  Ansi color names (e.g. `light_blue`) or color codes (e.g. `94`) can be used. (See src/Phan/Output/Colorizing.php)

New features(Analysis):
+ Infer that `foreach` keys and values of possibly empty iterables are possibly undefined after the end of a loop. (#3898)
+ Allow using the polyfill parser to parse internal stubs. (#3902)
  (To support newer syntax such as union types, trailing commas in parameter lists, etc.)

May 02 2020, Phan 3.0.0-RC2
-----------------------

Fix published GitHub release tag (used `master` instead of `v3`).

May 02 2020, Phan 3.0.0-RC1
-----------------------

Backwards incompatible changes:
+ Drop PHP 7.1 support.  PHP 7.1 reached its end of life for security support in December 2019.
  Many of Phan's dependencies no longer publish releases supporting php 7.1,
  which will likely become a problem running Phan with future 8.x versions
  (e.g. in the published phar releases).
+ Drop PluginV2 support (which was deprecated in Phan 2) in favor of PluginV3.
+ Remove deprecated classes and helper methods.

??? ?? 2020, Phan 2.7.3 (dev)
-----------------------

Bug fixes:
+ Fix handling of windows path separators in `phan_client`
+ Fix a crash when emitting `PhanCompatibleAnyReturnTypePHP56` or `PhanCompatibleScalarTypePHP56` for methods with no parameters.

May 02 2020, Phan 2.7.2
-----------------------

New features(CLI, Config):
+ Add a `--native-syntax-check=/path/to/php` option to enable `InvokePHPNativeSyntaxCheckPlugin`
  and add that php binary to the `php_native_syntax_check_binaries` array of `plugin_config`
  (treated here as initially being the empty array if not configured).

  This CLI flag can be repeated to run PHP's native syntax checks with multiple php binaries.

New features(Analysis):
+ Emit `PhanTypeInvalidThrowStatementNonThrowable` when throwing expressions that can't cast to `\Throwable`. (#3853)
+ Include the relevant expression in more issue messages for type errors. (#3844)
+ Emit `PhanNoopSwitchCases` when a switch statement contains only the default case.
+ Warn about unreferenced private methods of the same name as methods in ancestor classes, in dead code detection.
+ Warn about useless loops. Phan considers loops useless when the following conditions hold:

  1. Variables defined within the loop aren't used outside of the loop
     (requires `unused_variable_detection` to be enabled whether or not there are actually variables)
  2. It's likely that the statements within the loop have no side effects
     (this is only inferred for a subset of expressions in code)

     (Enabling the plugin `UseReturnValuePlugin` (and optionally `'plugin_config' => ['infer_pure_methods' = true]`) helps detect if function calls are useless)
  3. The code is in a functionlike scope.

  New issue types: `PhanSideEffectFreeForeachBody`, `PhanSideEffectFreeForBody`, `PhanSideEffectFreeWhileBody`, `PhanSideEffectFreeDoWhileBody`
+ Infer that previous conditions are negated when analyzing the cases of a switch statement (#3866)
+ Support using `throw` as an expression, for PHP 8.0 (#3849)
  (e.g. `is_string($arg) || throw new InvalidArgumentException()`)
  Emit `PhanCompatibleThrowException` when `throw` is used as an expression instead of a statement.

Plugins:
+ Emit `PhanPluginDuplicateCatchStatementBody` in `DuplicateExpressionPlugin` when a catch statement has the same body and variable name as an adjacent catch statement.
  (This should be suppressed in projects that support php 7.0 or older)
+ Add `PHP53CompatibilityPlugin` as a demo plugin to catch common incompatibilities with PHP 5.3. (#915)
  New issue types: `PhanPluginCompatibilityArgumentUnpacking`, `PhanPluginCompatibilityArgumentUnpacking`, `PhanPluginCompatibilityArgumentUnpacking`
+ Add `DuplicateConstantPlugin` to warn about duplicate constant names (`define('X', value)` or `const X = value`) in the same statement list.
  This is only recommended in projects with files with too many global constants to track manually.

Bug Fixes:
+ Fix a bug causing FQSEN names or namespaces to be converted to lowercase even if they were never lowercase in the codebase being analyzed (#3583)

Miscellaneous:
+ Replace `PhanTypeInvalidPropertyDefaultReal` with `TypeMismatchPropertyDefault` (emitted instead of `TypeMismatchProperty`)
  and `TypeMismatchPropertyDefaultReal` (#3068)
+ Speed up `ASTHasher` for floats and integers (affects code such as `DuplicateExpressionPlugin`)
+ Call `uopz_allow_exit(true)` if uopz is enabled when initializing Phan. (#3880)
  Running Phan with `uopz` is recommended against (unless debugging Phan itself), because `uopz` causes unpredictable behavior.
  Use stubs or internal stubs instead.

Apr 11 2020, Phan 2.7.1
-----------------------

New features(CLI, Configs):
+ Improve the output of `tool/make_stubs`. Use better defaults than `null`.
  Render `unknown` for unknown defaults in `tool/make_stubs` and Phan's issue messages.
  (`default` is a reserved keyword used in switch statements)

Bug Fixes:
+ Work around unintentionally using `symfony/polyfill-72` for `spl_object_id` instead of Phan's polyfill.
  The version used caused issues on 32-bit php 7.1 installations, and a slight slowdown in php 7.1.

Plugins:
+ PHP 8.0-dev compatibility fixes for `InvokePHPNativeSyntaxCheckPlugin` on Windows.
+ Infer that some new functions in PHP 8.0-dev should be used in `UseReturnValuePlugin`
+ Emit the line and expression of the duplicated array key or switch case (#3837)

Apr 01 2020, Phan 2.7.0
-----------------------

New features(CLI, Configs):
+ Sort output of `--dump-ctags=basic` by element type before sorting by file name (#3811)
  (e.g. make class and global function declarations the first tag type for a tag name)
+ Colorize the output of `phan_client` by default for the default and text output modes. (#3808)
  Add `phan --no-color` option to disable colors.
+ Warn about invalid CLI flags in `phan_client` (#3776)
+ Support representing more AST node types in issue messages. (#3783)
+ Make some issue messages easier to read (#3745, #3636)
+ Allow using `--minimum-severity=critical` instead of `--minimum-severity=10` (#3715)
+ Use better placeholders for parameter default types than `null` in issue messages and hover text (#3736)
+ Release `phantasm`, a prototype tool for assembling information about a codebase and aggressively optimizing it.
  Currently, the only feature is replacing class constants with their values, when safe to do so.
  More features (e.g. inlining methods, aggressively optimizing out getters/setters, etc.) are planned for the future.
  See `tool/phantasm --help` for usage.

New features(Analysis):
+ Improve analysis of php 7.4 typed properties.
  Support extracting their real union types from Reflection information.
  Infer the existence of properties that are not in `ReflectionClass->getPropertyDefaults()`
  due to being uninitialized by default.
+ Emit `PhanAbstractStaticMethodCall*` when calling an abstract static method statically. (#3799)
+ Emit `PhanUndeclaredClassReference` instead of `PhanUndeclaredClassConstant` for `MissingClass::class`.

Language Server/Daemon mode:
+ Catch exception seen when printing debug info about not being able to parse a file.
+ Warn when Phan's language server dependencies were installed for php 7.2+
  but the language server gets run in php 7.1. (phpdocumentor/reflection-docblock 5.0 requires php 7.2)
+ Immediately return cached hover text when the client repeats an identical hover request. (#3252)

Miscellaneous:
+ PHP 8.0-dev compatibility fixes, analysis for some new functions of PHP 8.0-dev.
+ Add `symfony/polyfill-php72` dependency so that symfony 5 will work better in php 7.1.
  The next Phan major release will drop support for php 7.1.

Mar 13 2020, Phan 2.6.1
-----------------------

New features(CLI, Configs):
+ Add a `--dump-ctags=basic` flag to dump a `tags` file in the project root directory. (https://linux.die.net/man/1/ctags)
  This is different from `tool/make_ctags_for_phan_project` - it has no external dependencies.

New features(Analysis):
+ Infer that the real type set of the key in `foreach ($arrayVar as $key => ...)` is definitely an `int|string`
  in places where Phan previously inferred the empty union type, improving redundant condition detection. (#3789)

Bug fixes:
+ Fix a crash in `phan --dead-code-detection` when a trait defines a real method and phpdoc `@method` of the same name (#3796)

Miscellaneous:
+ Also allow `netresearch/jsonmapper@^2.0` as a dependency when enforcing the minimum allowed version (#3801)

Mar 07 2020, Phan 2.6.0
-----------------------

New features(CLI, Configs):
+ Show empty union types as `(empty union type)` in issue messages instead of as an empty string.
+ Add a new CLI option `--analyze-twice` to run the analysis phase twice (#3743)

  Phan infers additional type information for properties, return types, etc. while analyzing,
  and this will help it detect more potential errors.
  (on the first run, it would analyze files before some of those types were inferred)
+ Add a CLI option `--analyze-all-files` to analyze all files, ignoring `exclude_analysis_file_list`.
  This is potentially useful if third party dependencies are missing type information (also see `--analyze-twice`).
+ Add `--dump-analyzed-file-list` to dump all files Phan would analyze to stdout.
+ Add `allow_overriding_vague_return_types` to allow Phan to add inferred return types to functions/closures/methods declared with `@return mixed` or `@return object`.
  This is disabled by default.

  When this is enabled, it can be disabled for individual methods by adding `@phan-hardcode-return-type` to the comment of the method.
  (if the method has any type declarations such as `@return mixed`)

  Previously, Phan would only add inferred return types if there was no return type declaration.
  (also see `--analyze-twice`)
+ Also emit the code fragment for the argument in question in the `PhanTypeMismatchArgument` family of issue messages (#3779)
+ Render a few more AST node kinds in code fragments in issue messages.

New features(Analysis):
+ Support parsing php 8.0 union types (and the static return type) in the polyfill. (#3419, #3634)
+ Emit `PhanCompatibleUnionType` and `PhanCompatibleStaticType` when the target php version is less than 8.0 and union types or static return types are seen. (#3419, #3634)
+ Be more consistent when warning about issues in values of class constants, global constants, and property defaults.
+ Infer key and element types from `iterator_to_array()`
+ Infer that modification of or reading from static properties all use the same property declaration. (#3760)
  Previously, Phan would track the static property's type separately for each subclass.
  (static properties from traits become different instances, in each class using the trait)
+ Make assignments to properties of the declaring class affect type inference for those properties when accessed on subclasses (#3760)

  Note that Phan is only guaranteed to analyze files once, so if type information is missing,
  the only way to ensure it's available is to add it to phpdoc (`UnknownElementTypePlugin` can help) or use `--analyze-twice`.
+ Make internal checks if generic array types are strict subtypes of other types more accurate.
  (e.g. `object[]` is not a strict subtype of `stdClass[]`, but `stdClass[]` is a strict subtype of `object[]`)

Plugins:
+ Add `UnknownClassElementAccessPlugin` to warn about cases where Phan can't infer which class an instance method is being called on.
  (To work correctly, this plugin requires that Phan use a single analysis process)
+ Add `MoreSpecificElementTypePlugin` to warn about functions/methods where the phpdoc/actual return type is vaguer than the types that are actually returned by a method. (#3751)
  This is a work in progress, and has a lot of false positives.
  (To work correctly, this plugin requires that Phan use a single analysis process)
+ Fix crash in `PrintfCheckerPlugin` when analyzing code where `fprintf()` was passed an array instead of a format string.
+ Emit `PhanTypeMissingReturnReal` instead of `PhanTypeMissingReturn` when there is a real return type signature. (#3716)
+ Fix bug running `InvokePHPNativeSyntaxCheckPlugin` on Windows when PHP binary is in a path containing spaces. (#3766)

Bug fixes:
+ Fix bug causing Phan to fail to properly recursively analyze parameters of inherited methods (#3740)
  (i.e. when the methods are called on the subclass)
+ Fix ambiguity in the way `Closure():T[]` and `callable():T[]` are rendered in error messages. (#3731)
  Either render it as `(Closure():T)[]` or `Closure():(T[])`
+ Don't include both `.` and `vendor/x/y/` when initializing Phan configs with settings such as `--init --init-analyze-dir=.` (#3699)
+ Be more consistent about resolving `static` in generators and template types.
+ Infer the iterable value type for `Generator<V>`. It was previously only inferred when there were 2 or more template args in phpdoc.
+ Don't let less specific type signatures such as `@param object $x` override the real type signature of `MyClass $x` (#3749)
+ Support PHP 7.4's `??=` null coalescing assignment operator in the polyfill.
+ Fix crash analyzing invalid nodes such as `2 = $x` in `RedundantAssignmentPlugin`.
+ Fix crash inferring type of `isset ? 2 : 3` with `--use-fallback-parser` (#3767)
+ Fix false positive unreferenced method warnings for methods from traits
  when the methods were referenced in base classes or interfaces of classes using those traits.

Language Server/Daemon mode:
+ Various performance improvements for the language server/daemon with or without pcntl (#3758, #3769, #3771)

Feb 20 2020, Phan 2.5.0
-----------------------

New Features(CLI):
+ Support using `directory_suppressions` in Phan baseline files in `--load-baseline`. (#3698)
+ Improve error message for warnings about Phan being unable to read files in the analyzed directory.

New Features(Analysis):
+ Instead of failing to parse intersection types in phpdoc entirely, parse them as if they were union types. (#1629)
  The annotations `@phan-param`, `@phan-return`, `@phan-var`, etc. can be used to override the regular phpdoc in the various cases where this behavior causes problems.

  **Future** Phan releases will likely about unsupported phpdoc (e.g. `int&string`) and have actual support for intersection types.
+ Emit `PhanUndeclaredConstantOfClass` (severity critical) for undeclared class constants instead of `PhanUndeclaredConstant` (severity normal)
  This should not be confused with `PhanUndeclaredClassConstant`, which already exists and refers to accessing class constants of classes that don't exist.
+ Emit the expression that's an invalid object with issue types such as `PhanTypeExpectedObject*`, `PhanTypeInvalidInstanceof` (#3717)
+ Emit `PhanCompatibleScalarTypePHP56` and `PhanCompatibleAnyReturnTypePHP56` for function signatures when `target_php_version` is `'5.6'` (#915)
  (This also requires that `backward_compatibility_checks` be enabled.)
+ Use more accurate line numbers for warnings about function parameters.
+ When `assume_real_types_for_internal_functions` is on *and* a function has a non-empty return type in Reflection,
  make Phan's known real type signatures override the real reflection return type information (useful when Phan infers `list<string>` and Reflection says `array`).
  Phan previously used the type from Reflection.
+ Normalize phpdoc parameter and return types when there is a corresponding real type in the signature. (#3725)
  (e.g. convert `bool|false|null` to `?bool`)

Plugins:
+ Add `SubscribeEmitIssueCapability` to detect or suppress issues immediately before they are emitted. (#3719)

Bug fixes:
+ Don't include issues that weren't emitted in the file generated by `--save-baseline` (#3719)
+ Fix incorrect file location for other definition in `PhanRedefinedClassReference` under some circumstances.
+ Fix incorrect issue name: `PhanCompatibleNullableTypePHP71` should be named `PhanCompatibleObjectTypePHP71`
+ Fix false positive `PhanPartialTypeMismatchProperty` when a php 7.4 typed property has a default expression value (#3725)

Feb 13 2020, Phan 2.4.9
-----------------------

New Features(Analysis):
+ Infer that `class_exists` implies the first argument is a class-string,
  and that `method_exists` implies the first argument is a class-string or an object. (#2804, #3058)

  Note that Phan still does not infer that the class or method actually exists.
+ Emit `PhanRedefineClass` on **all** occurrences of a duplicate class, not just the ones after the first occurrence of the class. (#511)
+ Emit `PhanRedefineFunction` on **all** occurrences of a duplicate function/method, not just the ones after the first.
+ Emit `PhanRedefinedClassReference` for many types of uses of user-defined classes that Phan has parsed multiple definitions of.
  Phan will not warn about internal classes, because the duplicate definition is probably a polyfill.
  (e.g. `new DuplicateClass()`, `DuplicateClass::someMethod()`)

Bug fixes:
+ Fix false positive `PhanParamSuspiciousOrder` for `preg_replace_callback` (#3680)
+ Fix false positive `PhanUnanalyzableInheritance` for renamed methods from traits. (#3695)
+ Fix false positive `PhanUndeclaredConstant` previously seen for inherited class constants in some parse orders. (#3706)
+ Fix uncaught `TypeError` converting `iterable<T>` to nullable (#3709)

Jan 25 2020, Phan 2.4.8
-----------------------

Bug fixes:
+ Fix bug introduced in 2.4.7 where there were more false positives when `--no-progress-bar` was used. (#3677)

Jan 22 2020, Phan 2.4.7
-----------------------

New features(CLI, Configs):
+ Add an environment variable `PHAN_NO_UTF8=1` to always avoid UTF-8 in progress bars.
  This may help with terminals or logs that have issues with UTF-8 output.
  Error messages will continue to include UTF-8 when part of the error.
+ Allow `phan --init` to complete even if composer.json has no configured `autoload` directories,
  as long as at least one directory or file was configured.
+ Add a setting `error_prone_truthy_condition_detection` that can be enabled to warn about error-prone truthiness/falsiness checks.  New issue types:
  - `PhanSuspiciousTruthyCondition` (e.g. for `if ($x)` where `$x` is `object|int`)
  - `PhanSuspiciousTruthyString` (e.g. for `?string` - `'0'` is also falsey in PHP)
+ Limit calculation of max memory usage to the **running** worker processes with `--processes N` (#3606)
+ Omit options that should almost always be on (e.g. `analyze_signature_compatibility`) from the output of `phan --init` (#3660)
+ Allow `phan --init` to create config file with `target_php_version` of `'7.4'` or `'8.0'` based on composer.json (#3671)

New Features(Analysis):
+ Infer that merging defined variables with possibly undefined variables is also possibly undefined. (#1942)
+ Add a fallback when some types of conditional check results in a empty union type in a loop:
  If all types assigned to the variable in a loop in a function are known,
  then try applying the condition to the union of those types. (#3614)
  (This approach was chosen because it needs to run only once per function)
+ Infer that assignment operations (e.g. `+=`) create variables if they were undefined.
+ Properly infer that class constants that weren't literal int/float/strings have real type sets in their union types.
+ Normalize union types of generic array elements after fetching `$x[$offset]`.
  (e.g. change `bool|false|null` to `?bool`)
+ Normalize union types of result of `??` operator.
+ Fix false positives in redundant condition detection for the real types of array accesses. (#3638, #3645, #3650)
+ Support the `non-empty-string` type in phpdoc comments (neither `''` nor `'0'`).
  Warn about redundant/impossible checks of `non-empty-string`.
+ Support the `non-zero-int` type in phpdoc comments. Infer it in real types and warn about redundant checks for zero/truthiness.
+ Support the the `non-empty-mixed` in phpdoc comments and in inferences.
+ Fix false positives possibly undefined variable warnings after conditions
  such as `if (X || count($x = []))`, `if (X && preg_match(..., $matches))`, etc.

Bug fixes:
+ Fix a crash analyzing assignment operations on `$GLOBALS` such as `$GLOBALS['var'] += expr;` (#3615)
+ Fix false positive `Phan[Possibly]UndeclaredGlobalVariable` after conditions such as `assert($var instanceof MyClass` when the variable was not assigned to within the file or previously analyzed files. (#3616)
+ Fix line number of 0 for some nodes when `simplify_ast` is enabled. (#3649)

Plugins:
+ Make Phan use the real type set of the return value of the function being analyzed when plugins return a union type without a real type set.

Maintenance:
+ Infer that `explode()` is possibly the empty list when `$limit` is possibly negative. (#3617)
+ Make Phan's code follow more PSR-12 style guidelines
  (`<?php` on its own line, `function(): T` instead of `function() : T`, declare visibility for class constants)
+ Internal: Check if strings are non-zero length in Phan's implementation instead of checking for variable truthiness.
  (`'0'` is falsey)
+ Show `null` as lowercase instead of uppercase (the way `var_export` renders it) in more places.

Dec 29 2019, Phan 2.4.6
-----------------------

New features(CLI, Configs):
+ Add more detailed instructions for installing dependencies new php installations on Windows without a php.ini
+ Handle being installed in a non-standard composer directory name (i.e. not `vendor`) (mentioned in #1612)

New Features(Analysis):
+ Improve inferred array shapes for multi-dimensional assignments or conditions on arrays
  (e.g. `$x['first']['second'] = expr` or `if (cond($x['first']['second']))`) (#1510, #3569)
+ Infer that array offsets are no longer possibly undefined after conditions such as `if (!is_null($x['offset']))`
+ Improve worst-case runtime when merging union types with many types (#3587)
+ Improve analysis of assignment operators. (#3597)
+ Infer `$x op= expr` and `++`/`--` operators have a literal value when possible, outside of loops. (#3250, #3248)
+ Move `PhanUndeclaredInterface` and `PhanUndeclaredTrait` warnings to the line number of the `use`/`implements`. (#2159)
+ Don't emit `PhanUndeclaredGlobalVariable` for the left side of `??`/`??=` in the global scope (#3601)
+ More consistently infer that variables are possibly undefined if they are not defined in all branches. (#1345, #1942)
+ Add new issue types for possibly undeclared variables: `PhanPossiblyUndeclaredVariable` and `PhanPossiblyUndeclaredGlobalVariable`.

Plugins:
+ Add `StrictLiteralComparisonPlugin` to warn about loose equality comparisons of constant string/int to other values. (#2310)

Bug fixes:
+ Fix false positive PhanTypePossiblyInvalidDimOffset seen after
  other array fields get added to an array shape by assignment or condition (#3579, #3569)
+ Properly extract the value of binary integer literals and binary/hex/octal float literals in the polyfill/fallback parser. (#3586)

Dec 10 2019, Phan 2.4.5
-----------------------

Plugins:
+ When adding a plugin overriding the return type of a method,
  make it affect all methods of descendant classlikes that inherited that method definition.

New Features(Analysis)
+ Infer that `!empty($x['field']...)` also implies `$x['field']` is non-falsey. (#3570)

Bug fixes:
+ Fix bug in native parsing of `AST_TYPE_UNION` (union type) nodes for PHP 8.0.0-dev.
+ Don't print duplicate entries for functions with alternate signatures in `tool/make_stubs`
+ Fix Error parsing internal template types such as `non-empty-list<string>` when using `Type::fromFullyQualifiedString()`.
+ Fix warnings about `password_hash()` algorithm constants with php 7.4 (#3560)
  `PASSWORD_DEFAULT` became null in php 7.4, and other constants became strings.

  Note that you will need to run Phan with both php 7.4 and a `target_php_version` of 7.4 to fix the errors.
+ Fix uncaught `AssertionError` when parsing `@return \\...` (#3573)

Nov 24 2019, Phan 2.4.4
-----------------------

New features(CLI, Configs):
+ When stderr is redirected a file or to another program, show an append-only progress bar by default. (#3514)
  Phan would previously disable the progress bar entirely by default.

  The new `--long-progress-bar` CLI flag can be used to choose this progress bar.

  (The `--no-progress-bar` CLI flag or the environment variable `PHAN_DISABLE_PROGRESS_BAR=1` can be used to disable this)
+ Treat `$var = $x['possibly undefined offset']` as creating a definitely defined variable,
  not a possibly undefined variable. (#3534)

  The config setting `convert_possibly_undefined_offset_to_nullable` controls
  whether the field type gets cast to the nullable equivalent after removing undefined.

New features(Analysis):
+ Emit `PhanPossiblyUndefinedArrayOffset` for accesses to array fields that are possibly undefined. (#3534)
+ Warn about returning/not returning in void/non-void functions.
  New issue types: `PhanSyntaxReturnValueInVoid`, `PhanSyntaxReturnExpectedValue`
+ Infer that `$var[$offset] = expr;`/`$this->prop[$offset] = expr;` causes that element to be non-null (#3546)
+ Emit `PhanEmptyForeachBody` when iterating over a type that isn't `Traversable` with an empty statement list.
+ Warn about computing `array_values` for an array that is already a list. (#3540)
+ Infer the real type is still an array after assigning to a field of an array.

Plugins:
+ In `DuplicateExpressionPlugin`, emit `PhanPluginDuplicateIfStatements`
  if the body for `else` is identical to the above body for the `if/elseif`.

Maintenance:
+ Support native parsing of `AST_TYPE_UNION` (union type) nodes for PHP 8.0.0-dev.
+ Reduce memory usage after the polyfill/fallback parser parses ASTs
  (when the final AST isn't cached on disk from a previous run)
+ Make the error message for missing `php-ast` contain more detailed instructions on how to install `php-ast`.

Nov 20 2019, Phan 2.4.3
-----------------------

New features(CLI, Configs):
+ Support `NO_COLOR` environment variable. (https://no-color.org/)
  When this variable is set, Phan's error message and issue text will not be colorized unless the CLI arg `--color` or `-c` is used.
  This overrides the `PHAN_ENABLE_COLOR_OUTPUT` setting.
+ Add `PHAN_DISABLE_PROGRESS_BAR` environment variable to disable progress bar by default unless the CLI arg `--progress-bar` is used.
+ Show an extra decimal digit of precision in the progress bar when the terminal is wide enough. (#3514)

New features(Analysis):
+ Make inferred real types more accurate for equality/identity/instanceof checks.
+ Combine array shape types into a single union type when merging variable types from multiple branches. (#3506)
  Do a better job of invalidating the real union type of fields of array shape types when the field is only checked/set on some code branches.
+ Make issue suggestions (and CLI suggestions) for completions of prefixes case-insensitive.
+ Support `@seal-properties` and `@seal-methods` as aliases of `@phan-forbid-undeclared-magic-properties` and `@phan-forbid-undeclared-magic-methods`
+ More aggressively infer real types of array destructuring(e.g. `[$x] = expr`) and accesses of array dimensions (e.g. `$x = expr[dim]`) (#3481)

  This will result in a few more false positives about potentially real redundant/impossible conditions and real type mismatches.
+ Fix false positives caused by assuming that the default values of properties are the real types of properties.
+ Infer that globals used in functions (`global $myGlobal;`) have unknown real types - don't emit warnings about redundant/impossible conditions. (#3521)

Plugins:
+ Also start checking if closures (and arrow functions) can be static in `PossiblyStaticMethodPlugin`
+ Add `AvoidableGetterPlugin` to suggest when `$this->prop` can be used instead of `$this->getProp()`.
  (This will suggest using the property instead of the getter method if there are no known method overrides of the getter. This is only checked for instance properties of `$this`)
+ Increase severity of `PhanPluginPrintfNonexistentArgument` to critical. It will become an ArgumentCountError in PHP 8.

Maintenance:
+ Bump minimum version of netresearch/jsonmapper to avoid php notices in the language server in php 7.4
+ Improve worst-case performance when analyzing code that has many possible combinations of array shapes.

Bug fixes:
+ Properly emit redundant and impossible condition warnings about uses of class constants defined as literal strings/floats/integers.
  (i.e. infer their real union types)
+ Fix false positive inference that `$x[0]` was `string` for `$x` of types such as `list<\MyClass>|string` (reported in #3483)
+ Consistently inherit analysis settings from parent classes recursively, instead of only inheriting them from the direct parent class. (#3472)
  (settings include presence of dynamic properties, whether undeclared magic methods are forbidden, etc.)
+ Don't treat methods that were overridden in one class but inherited by a different class as if they had overrides.
+ Fix a crash when running in php 8.0.0-dev due to Union Types being found in Reflection. (#3503)
+ Fix edge case looking up the `extends` class/interface name when the namespace is a `use` alias (#3494)

Nov 08 2019, Phan 2.4.2
-----------------------

New features(Analysis):
+ Emit `PhanTypeInvalidCallExpressionAssignment` when improperly assigning to a function/method's result (or a dimension of that result) (#3455)
+ Fix an edge case parsing `(0)::class` with the polyfill. (#3454)
+ Emit `PhanTypeInvalidDimOffset` for accessing any dimension on an empty string or an empty array. (#3385)
+ Warn about invalid string literal offsets such as `'str'[3]`, `'str'[-4]`, etc. (#3385)
+ Infer that arrays are non-empty and support array access from `isset($x[$offset])` (#3463)
+ Make `array_key_exists` imply argument is a `non-empty-array` (or an `object`). (#3465, #3469)
+ Make `isset($x[$offset])` imply argument is a `non-empty-array`, `object`, or `string`
  Make `isset($x['literal string'])` imply argument is a `non-empty-array` or `object`, and not a `string`.
+ Make `isset($x->prop)` imply `$x` is an `object`.
+ Make `isset($this->prop[$x])` imply `$this->prop` is not the empty array shape. (#3467)
+ Improve worst-case time of deduplicating unique types in a union type (#3477, suggested in #3475)

Maintenance:
+ Update function signature maps for internal signatures.

Bug fixes:
+ Fix false positive `PhanSuspiciousWeakTypeComparison` for `in_array`/`array_search`/`array_key_exists` with function arguments defaulting to `[]`

Nov 03 2019, Phan 2.4.1
-----------------------

New features(CLI, Configs):
+ Enable the progress bar by default, if `STDERR` is being rendered directly to a terminal.
  Add a new option `--no-progress-bar`.
+ Emit warnings about missing files in `file_list`, CLI args, etc. to `STDERR`. (#3434)
+ Clear the progress bar when emitting many types of warnings to STDERR.

New features(Analysis):
+ Suggest similarly named static methods and static properties for `PhanUndeclaredConstant` issues on class constants. (#3393)
+ Support `@mixin` (and an alias `@phan-mixin`) as a way to load public methods and public instance properties
  as magic methods and magic properties from another classlike. (#3237)

  Attempts to parse or analyze mixins can be disabled by setting `read_mixin_annotations` to `false` in your Phan config.
+ Support `@readonly` as an alias of the `@phan-read-only` annotation.
+ Also emit `PhanImpossibleTypeComparison` for `int === float` checks. (#3106)
+ Emit `PhanSuspiciousMagicConstant` when using `__METHOD__` in a function instead of a method.
+ Check return types and parameter types of global functions which Phan has signatures for,
  when `ignore_undeclared_functions_with_known_signatures` is `false` and `PhanUndeclaredFunction` is emitted. (#3441)

  Previously, Phan would emit `PhanUndeclaredFunction` without checking param or return types.
+ Emit `PhanImpossibleTypeComparison*` and `PhanSuspiciousWeakTypeComparison*`
  when `in_array` or `array_search` is used in a way that will always return false.
+ Emit `PhanImpossibleTypeComparison*` when `array_key_exists` is used in a way that will always return false.
  (e.g. checking for a string literal or negative key in a list, an integer in an array with known string keys, or anything in an empty array)
+ Add some missing function analyzers: Infer that `shuffle`, `rsort`, `natsort`, etc. convert arrays to lists.
  Same for `arsort`, `krsort`, etc.
+ Convert to `list` or `associative-array` in `sort`/`asort` in more edge cases.
+ Infer that `sort`/`asort` on an array (and other internal functions using references) returns a real `list` or `associative-array`.
  Infer that `sort`/`asort` on a non-empty array (and other internal functions using references) returns a real `non-empty-list` or `non-empty-associative-array`.
+ Infer that some array operations (`array_reduce`, `array_filter`, etc.) result in `array` instead of `non-empty-array` (etc.)

Bug fixes:
+ Fix a bug where global functions, closures, and arrow functions may have inferred values from previous analysis unintentionally
  left over in the original scope when analyzing that function again. (methods were unaffected)

Maintenance:
+ Clarify a warning message about "None of the files to analyze in /path/to/project exist"

Plugins:
+ Add a new plugin `RedundantAssignmentPlugin` to warn about assigning the same value a variable already has to that variable. (#3424)
  New issue types: `PhanPluginRedundantAssignment`, `PhanPluginRedundantAssignmentInLoop`, `PhanPluginRedundantAssignmentInGlobalScope`
+ Warn about alignment directives and more padding directives (`'x`) without width directive in `PrintfCheckerPlugin` (#3317)
+ Also emit `PhanPluginPrintfNoArguments` in cases when the format string could not be determined. (#3198)

Oct 26 2019, Phan 2.4.0
-----------------------

New features(CLI, Configs):
+ Support saving and loading baselines with `--save-baseline=.phan/baseline.php` and `--load-baseline=.phan/baseline.php`. (#2000)
  `--save-baseline` will save all pre-existing issues for the provided analysis settings to a file.
  When Phan is invoked later with `--load-baseline`, it will ignore any
  issue kinds in the files from `file_suppressions` in the baseline.

  This is useful for setting up analysis with Phan on a new project,
  or when enabling stricter analysis settings.

  Different baseline files can be used for different Phan configurations.
  (e.g. `.phan/baseline_deadcode.php` for runs with `--dead-code-detection`)

New features(Analysis):
+ Fix edge cases in checking if some nullable types were possibly falsey
  (`?true` and literal floats (e.g. `?1.1`))
+ Emit `PhanCoalescingNeverNull` instead of `PhanCoalescingNeverNullIn*`
  if it's impossible for the node kind to be null. (#3386)
+ Warn about array destructuring syntax errors (`[] = $arr`, `[$withoutKey, 1 => $withKey] = $arr`)
+ Return a clone of an existing variable if one already exists in Variable::fromNodeInContext. (#3406)
  This helps analyze `PassByReferenceVariable`s.
+ Don't emit PhanParamSpecial2 for min/max/implode/join with a single vararg. (#3396)
+ Properly emit PhanPossiblyInfiniteRecursionSameParams for functions with varargs.
+ Emit `PhanNoopNew` or `PhanNoopNewNoSideEffects` when an object is created with `new expr(...)` but the result is not used (#3410)
  This can be suppressed for all instances of a class-like by adding the `@phan-constructor-used-for-side-effects` annotation to the class's doc comment.
+ Emit `PhanPluginUseReturnValueInternalKnown` for unused results of function calls on the right-hand side of control flow operators (`??`/`?:`/`&&`/`||`) (#3408)

Oct 20 2019, Phan 2.3.1
-----------------------

New features(CLI, Configs):
+ Instead of printing the full help when Phan CLI args or configuration is invalid,
  print just the errors/warnings and instructions and `Type ./phan --help (or --extended-help) for usage.`
+ Add an option `--debug-signal-handler` that can be used to diagnose
  why Phan or a plugin is slow or hanging. (Requires the `pcntl` module)
  This installs a signal handler that response to SIGINT (aka Ctrl-C), SIGUSR1, and SIGUSR2.
+ Print a single backtrace in the crash reporter with the file, line, and arguments instead of multiple backtraces.
+ Emit a warning suggesting using `--long-option` instead when `-long-option[=value]` is passed in.
+ Change colorization of some error messages. Print some warnings to stderr instead of using `error_log()`.

New features(Analysis):
+ Emit `PhanTypeMismatchPropertyRealByRef` or `PhanTypeMismatchPropertyByRef`
  when potentially assigning an incompatible type to a php 7.4 typed property
  (or a property with a phpdoc type).
+ Warn about suspicious uses of `+` or `+=` on array shapes or lists. (#3364)
  These operator will prefer the fields from the left hand side,
  and will merge lists instead of concatenate them.
  New issue types: `PhanSuspiciousBinaryAddLists`, `PhanUselessBinaryAddRight`
+ Improvements to inferred types of `sort`, `array_merge`, etc. (#3354)
+ Fix bug allowing any array shape type to cast to a list.
+ Warn about unnecessary branches leading to identical return statements in pure functions, methods, and closures (#3383)
  This check is only run on pure methods.

  This requires that `UseReturnValuePlugin` be enabled and works best when `'plugin_config' => ['infer_pure_methods' => true]` is set.
+ Allow `list<X>` to cast to `array{0:X, 1?:X}` (#3390)
+ Speed up computing line numbers of diagnostics in the polyfill/fallback parser when there are multiple diagnostics.

Language Server/Daemon mode:
+ Reduce the CPU usage of the language server's main process when the `pcntl` module is used to fork analysis processes (Unix/Linux).
+ Speed up serializing large responses in language server mode (e.g. when a string has an unmatched quote).

Oct 13 2019, Phan 2.3.0
-----------------------

New features(CLI, Configs):
+ Limit --debug-emitted-issues to the files that weren't excluded from analysis.

New features(Analysis):
+ Add support for `list<T>` and `non-empty-list<T>` in phpdoc and in inferred values.
  These represent arrays with consecutive integer keys starting at 0 without any gaps (e.g. `function (string ...$args) {}`)
+ Add support for `associative-array<T>` and `non-empty-associative-array<T>` in phpdoc and in inferred values. (#3357)

  These are the opposite of `list<T>` and `non-empty-associative-list<T>`. `list` cannot cast to `associative-array` and vice-versa.
  These represent arrays that are unlikely to end up with consecutive integer keys starting at 0 without any gaps.
  `associative-array` is inferred after analyzing code such as the following:

  - Expressions such as `[$uid1 => $value, $uid2 => $value2]` with unknown keys
  - Unsetting an array key of a variable.
  - Adding an unknown array key to an empty array.
  - Certain built-in functions, such as `array_filter` or `array_unique`,
    which don't preserve all keys and don't renumber array keys.

  Note that `array<string, T>` is always treated like an associative array.

  However, `T[]` (i.e. `array<mixed, T>`) is not treated like `associative-array<mixed, T>` (i.e. `associative-array<T>`).
  Phan will warn about using the latter (`associative-array`) where a list is expected, but not the former (`array`).
+ Allow omitting keys from array shapes for sequential array elements
  (e.g. `array{stdClass, array}` is equivalent to `array{0:stdClass, 1:array}`).
+ Add array key of array shapes in the same field order that php would for assignments such as `$x = [10]; $x[1] = 11;`. (#3359)
+ Infer that arrays are non-empty after analyzing code such as `$x[expr] = expr` or `$x[] = expr`.
+ Infer that arrays are possibly empty after analyzing code such as `unset($x[expr]);`.
+ Fix false positives in redundant condition detection when the source union type contains the `mixed` type.

Oct 03 2019, Phan 2.2.13
------------------------

New features(CLI, Configs):
+ Always print 100% in `--progress-bar` after completing any phase of analysis.
  This is convenient for tools such as `tool/phoogle` that exit before starting the next phase.
+ Add GraphML output support to `DependencyGraphPlugin`.
  This allows `tool/pdep` output to be imported by Neo4j, Gephi and yEd
+ Add json output and import to `tool/pdep`
  For caching large graphs in order to generate multiple sub-graphs without re-scanning
+ Add setting `infer_default_properties_in_construct`.
  When this is enabled, infer that properties of `$this` are initialized to their default values at the start of `__construct()`. (#3213)
  (this is limited to instance properties which are declared in the current class (i.e. not inherited)).
  Off by default.
+ Add a config setting `strict_object_checking`. (#3262)
  When enabled, Phan will warn if some of the object types in the union type don't contain a property.
  Additionally, warn about definite non-object types when accessing properties.
  Also add `--strict-object-checking` to enable this setting.
+ Add CLI option `--debug-emitted-issues={basic,verbose}` to print the stack trace of when Phan emitted the issue to stderr.
  Useful for understanding why Phan emitted an issue.

New features(Analysis):
+ Disable `simplify_ast` by default.
  Phan's analysis of compound conditions and assignments/negations in conditions has improved enough that it should no longer be necessary.
+ Import more specific phpdoc/real array return types for internal global functions from opcache.
+ Emit `PhanUndeclaredVariable` and other warnings about arguments when there are too many parameters for methods. (#3245)
+ Infer real types of array/iterable keys and values in more cases.
+ Expose the last compilation warning seen when tokenizing or parsing with the native parser, if possible (#3263)
  New issue types: `PhanSyntaxCompileWarning`
  Additionally, expose the last compilation warning or deprecation notice seen when tokenizing in the polyfill.
+ Improve inference of when the real result of a binary operation is a float. (#3256)
+ Emit stricter warnings for more real type mismatches (#3256)
  (e.g. emit `PhanTypeMismatchArgumentReal` for `float->int` when `strict_types=1`, `'literal string'->int`, etc.)
+ Consistently infer that variadic parameters are arrays with integer keys. (#3294)
+ Improve types inferred when the config setting `enable_extended_internal_return_type_plugins` is enabled.
+ Speed up sorting the list of parsed files, and avoid unnecessary work in `--dump-parsed-file-list`.
+ Emit `PhanEmptyForeach` and `PhanEmptyYieldFrom` when iterating over empty arrays.
+ Infer that properties of `$this` are initialized to their default values at the start of `__construct()`. (#3213)
  (this is limited to instance properties which are declared in the current class (i.e. not inherited)).
  To disable this, set `infer_default_properties_in_construct` to false.
+ Improve analysis of conditions on properties of `$this`, such as `if (isset($this->prop['field1']['field2']))` (#3295)
+ Improve suggestions for `PhanUndeclaredFunction`.
  Properly suggest similar global functions for non-fully qualified calls in namespaces.
  Suggest `new ClassName()` as a suggestion for `ClassName()`.
+ Improve suggestions for global constants (`PhanUndeclaredConstant`).
  Suggest similar constant names case-insensitively within the same namespace or the global namespace.
+ Suggest obvious getters and setters for instance properties in `PhanAccessPropertyProtected` and `PhanAccessPropertyPrivate` (#2540)
+ When `strict_method_checking` is enabled,
  warn if some of the **object** types in the union type don't contain that method. (#3262)
+ Make stronger assumptions about real types of global constants.
  Assume that constants defined with `define(...)` can have any non-object as its real type,
  to avoid false positives in redundant condition detection.
+ Properly infer that parameter defaults and global constants will resolve to `null` in some edge cases.
+ Emit `PhanCompatibleDefaultEqualsNull` when using a different constant that resolves to null as the default of a non-nullable parameter. (#3307)
+ Emit `PhanPossiblyInfiniteRecursionSameParams` when a function or method calls itself with the same parameter values it was declared with (in a branch). (#2893)
  (This requires unused variable detection to be enabled, when there are 1 or more parameters)
+ Analyze complex conditions such as `switch (true)`, `if (($x instanceof stdClass) == false)`, etc. (#3315)
+ Add a `non-empty-array` type, for arrays that have 1 or more elements.
  This gets inferred for checks such as `if ($array)`, `if (!empty($array))` (checks on `count()` are not supported yet)
  (`non-empty-array<ValueT>` and `non-empty-array<KeyT, ValueT>` can also be used in phpdoc)
+ Support checking if comparisons of types with more than one possible literal scalar are redundant/impossible.
  Previously, Phan would only warn if both sides had exactly one possible scalar value.
  (e.g. warn about `'string literal' >= $nullableBool`)
+ Fix edge cases analyzing conditions on superglobals.
+ Be more consistent about when PhanTypeArraySuspiciousNullable is emitted, e.g. for `?mixed`, `array|null`, etc.
+ Fix false positive impossible condition for casting mixed to an array.

Language Server/Daemon mode:
+ Fix logged Error when language server receives `didChangeConfiguration` events. (this is a no-op)

Plugins:
+ Fix failure to emit `PhanPluginDescriptionlessComment*` when a description
  would be automatically generated from the property or method's return type. (#3265)
+ Support checking for duplicate phpdoc descriptions of properties or methods within a class in `HasPHPDocPlugin`.
  Set `'plugin_config' => ['has_phpdoc_check_duplicates' => true]` to enable these checks.
  (this skips deprecated methods/properties)
+ Implement `LoopVariableReusePlugin`, to detect reusing loop variables in nested loops. (#3045)
  (e.g. `for ($i = 0; $i < 10; $i++) { /* various code ... */ foreach ($array as $i => $value) { ... } }`)

Maintenance:
+ Make `\Phan\Library\None` a singleton in internal uses.
+ Normalize folders in the config file generated by `phan --init` in the vendor autoload directories.
+ Update internal element types and documentation maps.

Bug fixes:
+ Consistently deduplicate the real type set of union types (fixes some false positives in redundant condition detection).
+ Fix `\Phan\Debug`'s dumping representation of flags for `ast\AST_DIM`, `ast\AST_ARRAY_ELEM`,
  `ast\AST_PARAM`, `ast\AST_ASSIGN_OP` (`??=`), and `ast\AST_CONDITIONAL`.

  This affects some crash reporting and tools such as `internal/dump_fallback_ast.php`
+ Fix some infinite recursion edge cases caused parsing invalid recursive class inheritance. (#3264)

Sep 08 2019, Phan 2.2.12
------------------------

New features(CLI):
+ Improve error messages when the `--init-*` flags are provided without passing `--init`. (#3153)
  Previously, Phan would fail with a confusing error message.
+ New tool `tool/pdep` to visualize project dependencies - see `tool/pdep -h`
  (uses the internal plugin `DependencyGraphPlugin`)
+ Support running `tool/phoogle` (search for functions/methods by signatures) in Windows.
+ Add support for `--limit <count>` and `--progress-bar` to `tool/phoogle`.

New features(Analysis):
+ Support `@phan-immutable` annotation on class doc comments, to indicate that all instance properties are read-only.

  - Phan does not check if object fields of those immutable properties will change. (e.g. `$this->foo->prop = 'x';` is allowed)
  - This annotation does not imply that methods have no side effects (e.g. I/O, modifying global state)
  - This annotation does not imply that methods have deterministic return values or that methods' results should be used.

  `@phan-immutable` is an alias of `@phan-read-only`. `@phan-read-only` was previously supported on properties.
+ Support `@phan-side-effect-free` annotation on class doc comments,
  to indicate that all instances of the class are `@phan-immutable`
  and that methods of the class are free of external side effects. (#3182)

  - All instance properties are treated as read-only.
  - Almost all instance methods are treated as `@phan-side-effect-free` - their return values must be used.
    (excluding a few magic methods such as __wakeup, __set, etc.)
    This does not imply that they are deterministic (e.g. `rand()`, `file_get_contents()`, and `microtime()` are allowed)
+ Add `@phan-side-effect-free` as a clearer name of what `@phan-pure` implied for methods.
+ Fix false positives for checking for redundant conditions with `iterable` and `is_iterable`.
+ Properly infer real types for `is_resource` checks and other cases where UnionType::fromFullyQualifiedRealString() was used.
+ Avoid false positives for the config setting `'assume_real_types_for_internal_functions'`.
  Include all return types for many internal global functions for `--target-php-version` of `7.[0-4]`,
  including those caused by invalid arguments or argument counts.
+ Warn about division, modulo, and exponentiation by 0 (or by values that would cast to 0).
+ Fix a bug converting absolute paths to relative paths when the project directory is a substring of a subdirectory (#3158)
+ Show the real signature of the abstract method in PhanClassContainsAbstractMethod issues. (#3152)
+ Support analyzing php 7.3's `is_countable()`, and warn when the check is redundant or impossible (#3172)
+ Don't suggest `$this->prop` as an alternative to the undeclared variable `$prop` from a static method/closure. (#3174)
+ Make real return types of `Closure::bind()` and other closure helpers more accurate. (#3184)
+ Include `use($missingVar)` in suggestions for `PhanUndeclaredVariable` if it is defined outside the closure(s) scope.
  Also, suggest *hardcoded* globals such as `$argv`.
+ Warn about `$this instanceof self` and `$this instanceof static` being redundant.
+ Fix false positive `PhanInvalidConstantExpression` for php 7.4 argument unpacking (e.g. `function f($x = [1, ...SOME_CONST]) {}`)
+ Emit `PhanTypeMismatchArgumentInternalProbablyReal` when the real type of an argument doesn't match Phan's signature info for a function (#3199)
  (but there is no Reflection type info for the parameter)
  Continue emitting `PhanTypeMismatchArgumentInternal` when the real type info of the argument is unknown or is permitted to cast to the parameter.
+ Improve analysis of switch statements for unused variable detection and variable types (#3222, #1811)
+ Infer the value of `count()` for union types that have a real type with a single array shape.
+ Fix false positive `PhanSuspiciousValueComparisonInLoop` for value expressions that contain variables.
+ Warn about redundant condition detection in more cases in loops.
+ Warn about PHP 4 constructors such as `Foo::Foo()` if the class has no namespace and `__construct()` does not exist. (#740)
  Infer that defining `Foo::Foo()` creates the method alias `Foo::__construct()`.
+ Don't emit `PhanTypeMismatchArgumentReal` if the only cause of the mismatch is nullability of real types (if phpdoc types were compatible) (#3231)

Language Server/Daemon mode:
+ Ignore `'plugin_config' => ['infer_pure_methods' => true]` in language server and daemon mode. (#3220)
  That option is extremely slow and memory intensive.

Plugins:
+ If possible, suggest the types that Phan observed during analysis with `UnknownElementTypePlugin`. (#3146)
+ Make `InvalidVariableIssetPlugin` respect the `ignore_undeclared_variables_in_global_scope` option (#1403)

Maintenance:
+ Correctly check for the number of cpus/cores on MacOS in Phan's unit tests (#3143)

Bug fixes:
+ Don't parse `src/a.php` and `src\a.php` twice if both paths are generated from config or CLI options (#3166)

Aug 18 2019, Phan 2.2.11
------------------------

New features(Analysis):
+ Add a `@phan-real-return` annotation for functions/methods/closure (#3099),
  to make Phan act as if that method has the specified union type
  when analyzing callers for redundant conditions, etc. (if there was no real type).
  This can be used for multiple types, e.g. `@phan-real-return string|false`.
+ Improve union type inferred for clone() - It must be an object if clone() doesn't throw.
  Emit `PhanTypePossiblyInvalidCloneNotObject` for cloning possible non-objects when strict param checking is enabled.
+ Infer that `new $expr()` has a real type of object in all cases, not just common ones.
+ Improve real type inferred for `+(expr)`/`-(expr)`/`~(expr)` and warn about redundant conditions.
  This does not attempt to account for custom behavior for objects provided by PECL extensions.
+ Show argument names and types in issue messages for functions/methods for `PhanParamTooFew` and `PhanParamTooMany`.
+ Show more accurate columns for `PhanSyntaxError` for unexpected tokens in more cases.
+ Ignore scalar and null type casting config settings when checking for redundant or impossible conditions. (#3105)
+ Infer that `empty($x)` implies that the value of $x is null, an empty scalar, or the empty array.
+ Avoid false positives with `if (empty($x['first']['second']))` - Do not infer any types for the offset 'first' if there weren't any already. (#3112)
+ Avoid some bad inferences when using the value of expressions of the form `A || B`.
+ Improve redundant condition detection for empty/falsey/truthy checks, `self`, and internal functions building or processing arrays.
+ Include strings that are suffixes of variable names, classes, methods, properties, etc. in issue suggestions for undeclared elements. (#2342)
+ Emit `PhanTypeNonVarReturnByRef` when an invalid expression is returned by a function declared to return a reference.
+ Support manually annotating that functions/methods/closures are pure with `/** @phan-pure */`.
  This is automatically inherited by overriding methods.
  Also see `UseReturnValuePlugin` and `'plugin_config' => ['infer_pure_methods' => true]`.

Plugins:
+ In `UseReturnValuePlugin`, support inferring whether closures, functions, and methods are pure
  when `'plugin_config' => ['infer_pure_methods' => true]` is enabled.
  (they're expected to not have side effects and should have their results used)

  This is a best-effort heuristic.
  This is done only for the functions and methods that are not excluded from analysis,
  and it isn't done for methods that override or are overridden by other methods.

  Note that functions such as `fopen()` are not pure due to side effects.
  UseReturnValuePlugin also warns about those because their results should be used.

  Automatic inference of function purity is done recursively.
+ Add `EmptyMethodAndFunctionPlugin` to warn about functions/methods/closures with empty statement lists. (#3110)
  This does not warn about functions or methods that are deprecated, overrides, or overridden.
+ Fix false positive in InvalidVariableIssetPlugin for expressions such as `isset(self::$prop['field'])` (#3089)

Maintenance:
+ Add example vim syntax highlighting snippet for Phan's custom phpdoc annotations to `plugins/vim/syntax/phan.vim`
  This makes it easier to tell if annotations were correctly typed.

Bug fixes:
+ Don't scan over folders that would be excluded by `'exclude_file_regex'` while parsing. (#3088)
  That adds additional time and may cause unnecessary permissions errors.
+ Properly parse literal float union types starting with `0.`

Aug 12 2019, Phan 2.2.10
------------------------

New features(Analysis):
+ Add support for `@param MyClass &$x @phan-ignore-reference`,
  to make Phan ignore the impact of references on the passed in argument. (#3082)
  This can be used when the result should be treated exactly like the original type for static analysis.

Plugins:
+ In EmptyStatementListPlugin, warn about switch statements where all cases are no-ops. (#3030)

Bug fixes:
+ Fix infinite recursion seen when passing `void` to something expecting a non-null type. (#3085)
  This only occurs with some settings, e.g. when `null_casts_as_any_type` is true. (introduced in 2.2.9)

Aug 11 2019, Phan 2.2.9
-----------------------

New features(Analysis):
+ Emit the stricter issue type `PhanTypeMismatchReturnReal` instead of `PhanTypeMismatchReturn`
  when Phan infers that the real type of the returned expression is likely to cause a TypeError (accounting for `strict_types` in the file). (#403)
  See `internal/Issue-Types-Caught-by-Phan.md` for details on when it is thrown.
+ Emit the stricter issue type `PhanTypeMismatchArgumentReal` instead of `PhanTypeMismatchArgument`
  when Phan infers that the real type of the argument is likely to cause a TypeError at runtime (#403)
+ Support php 7.4 typed property groups in the polyfill/fallback parser.
+ Warn about passing properties with incompatible types to reference parameters (#3060)
  New issue types: `PhanTypeMismatchArgumentPropertyReference`, `PhanTypeMismatchArgumentPropertyReferenceReal`
+ Detect redundant conditions such as `is_array($this->array_prop)` on typed properties.
  Their values will either be a value of the correct type, or unset. (Reading from unset properties will throw an Error at runtime)
+ Emit `PhanCompatibleTypedProperty` if the target php version is less than 7.4 but typed properties are used.
+ Emit `PhanTypeMismatchPropertyReal` instead of `PhanTypeMismatchProperty` if the properties have real types that are incompatible with the inferred type of the assignment.
+ Stop warning about `(float) $int` being redundant - there are small differences in how ints and floats are treated by `serialize`, `var_export`, `is_int`, etc.
+ Treat all assignments to `$this->prop` in a scope the same way (for real, dynamic, and magic properties)
  Previously, Phan would not track the effects of some assignments to dynamic properties.
+ Make `unset($this->prop)` make Phan infer that the property is unset in the current scope (and treat it like null) (only affects `$this`). (#3025)
  Emit `PhanPossiblyUnsetPropertyOfThis` if the property is read from without setting it.
+ Don't emit `PhanTypeArraySuspiciousNull` when array access is used with the null coalescing operator. (#3032)
+ Don't emit `PhanTypeInvalidDimOffset` when array access is used with the null coalescing operator. (#2123)
+ Make Phan check for `PhanUndeclaredTypeProperty` suppressions on the property's doc comment, not the class. (#3047)
+ Make inferred real/phpdoc types for results of division more accurate.
+ Improve analysis of for loops and while loops.
  Account for the possibility of the loop iteration never occurring. (unless the condition is unconditionally true)
+ Fix some edge cases that can cause PhanTypeMismatchProperty (#3067, #1867)
  If there was a phpdoc or real type, check against that instead when emitting issues.
+ Analyze assignments to fields of properties of `$this` (e.g. `$this->prop[] = 'value';`)
  for correctness and for the new type combination. (#3059)
+ Infer that the `void` should be treated similarly to null
  (in addition to existing checks, it's redundant to compare them to null).
  Don't warn about `return null;` in functions/methods with phpdoc-only `@return void`.

Plugins:
+ Add `StrictComparisonPlugin`, which warns about the following issue types:

  1. Using `in_array` or `array_search` without specifying `$strict`. (`PhanPluginComparisonNotStrictInCall`)
  2. Using comparison or weak equality operators when both sides are possibly objects. (`PhanPluginComparisonObjectEqualityNotStrict`, `PhanPluginComparisonObjectOrdering`)
+ Don't warn in `EmptyStatementListPlugin` if a TODO/FIXME/"Deliberately empty" comment is seen around the empty statement list. (#3036)
  (This may miss some TODOs due to `php-ast` not providing the end line numbers)
  The setting `'plugin_config' => ['empty_statement_list_ignore_todos' => true]` can be used to make it unconditionally warn about empty statement lists.
+ Improve checks for UseReturnValuePlugin for functions where warning depend on their arg count (`call_user_func`, `trait`/`interface`/`class_exists`, `preg_match`, etc)

Bug fixes:
+ When a typed property has an incompatible default, don't infer the union type from the default. (#3024)
+ Don't emit `PhanTypeMismatchProperties` for assignments to dynamic properties. (#3042)
+ Fix false positive RedundantConditions analyzing properties of `$this` in the local scope. (#3038)
+ Properly infer that real type is always `int` (or a subtype) after the `is_int($var)` condition.
+ Emit `TypeMismatchUnpack*` for nullable key types of iterables if the union type didn't contain any int/mixed types. (fix logic error)

Jul 30 2019, Phan 2.2.8
-----------------------

New features(CLI):
+ Add heuristics to `tool/phoogle` to better handle `object`, and to include functions with nullable params in the results of searches for all functions. (#3014)

New features(Analysis):
+ Emit `PhanCompatibleImplodeOrder` when the glue string is passed as the second instead of the first argument (#2089)
+ Emit `PhanCompatibleDimAlternativeSyntax` when using array and string array access syntax with curly braces
  when using the polyfill parser or php 7.4+. (#2989)
+ Emit `PhanCompatibleUnparenthesizedTernary` for expressions such as `a ? b : c ? d : e`. (#2989)
  (when using the polyfill parser or php 7.4+)
+ Emit `PhanConstructAccessSignatureMismatch` when a constructor is less visible than the parent class's constructor
  and the target php version is 7.1 or older. (#1405)

Plugins:
+ Make `EmptyStatementListPlugin` check `if` statements with negated conditions (those were previously skipped because they were simplified).

Bug fixes:
+ Fix a crash analyzing a dynamic property by reference (introduced in 2.2.7) (#3020)

Jul 27 2019, Phan 2.2.7
-----------------------

New features(CLI, Configs):
+ Include columns with most (but not all) occurrences of `PhanSyntaxError`
  (inferred using the polyfill - these may be incorrect a small fraction of the time)

  When the error is from the native `php-ast` parser, this is a best guess at the column.

  `hide_issue_column` can be used to remove the column from issue messages.
+ Add `--absolute-path-issue-messages` to emit absolute paths instead of relative paths for the file of an issue. (#1640)
  Note that this does not affect files within the issue message.
+ Properly render the progress bar when Phan runs with multiple processes (#2928)
+ Add an HTML output mode to generate an unstyled HTML fragment.
  Example CSS styles can be generated with `internal/dump_html_styles.php`
+ Add a `light` color scheme for white backgrounds.

New features(Analysis):
+ Fix failure to infer real types when an invoked function or method had a phpdoc `@return` in addition to the real type.
+ Infer union type from all classes that an instance method could possibly be, not just the first type seen in the expression's union type. (#2988)
+ Preserve remaining real union types after negation of `instanceof` checks (e.g. to check for redundant conditions).
+ Warn about throwing from `__toString()` in php versions prior to php 7.4. (#2805)
+ Emit `PhanTypeArraySuspiciousNull` for code such as `null['foo']` (#2965)
+ If a property with no phpdoc type has a default of an empty array, assume that it's type can be any array (when reading it) until the first assignment is seen.
+ Attempt to analyze modifying dynamic properties by reference (e.g. `$var->$prop` when $prop is a variable with a known string)
+ For undeclared variables in the global scope, emit `PhanUndeclaredGlobalVariable` instead of `PhanUndeclaredVariable` to distinguish those from undeclared variables within functions/methods. (#1652)
+ Emit `PhanCompatibleSyntaxNotice` for notices such as the deprecated `(real)` cast in php 7.4, when the real parser is used (#3012)

Language Server/Daemon mode:
+ When `PhanSyntaxError` is emitted, make the start of the error range
  the column of the error instead of the start of the line.

Plugins:
+ Add `EmptyStatementListPlugin` to warn about empty statement lists involving if/elseif statements, try statements, and loops.
+ Properly warn about redundant `@return` annotations followed by other annotation lines in `PHPDocRedundantPlugin`.

Bug fixes:
+ Treat `Foo::class` as a reference to the class/interface/trait `Foo` (#2945)
+ Fix crash for `(real)` cast in php 7.4. (#3012)
+ Work around crash due to deprecation notices in composer dependencies in php 7.4

Jul 17 2019, Phan 2.2.6
-----------------------

New features(CLI, Configs):
+ Include files in completion suggestions for `-P`/`--plugin` in the [completion script for zsh](plugins/zsh/_phan).

Bug fixes:
+ Fix crash analyzing `&&` and `||` conditions with literals on both sides (#2975)
+ Properly emit `PhanParamTooFew` when analyzing uses of functions/methods where a required parameter followed an optional parameter. (#2978)

Jul 14 2019, Phan 2.2.5
-----------------------

New features(CLI, Configs):
+ Add `-u` as an alias of `--unused-variable-detection`, and `-t` as an alias of `--redundant-condition-detection`
+ Added a zsh completion script ([`plugins/zsh/_phan`](plugins/zsh/_phan) has installation instructions).
+ Added a bash completion script ([`plugins/bash/phan`](plugins/bash/phan) has installation instructions).

New features(Analysis):
+ Fix false positive `PhanSuspiciousValueComparisonInLoop` when both sides change in a loop. (#2919)
+ Detect potential infinite loops such as `while (true) { does_not_exit_loop(); }`. (Requires `--redundant-condition-detection`)
  New issue types: `PhanInfiniteRecursion`.
+ Track that the **real** type of an array variable is an array after adding fields to it (#2932)
  (affects redundant condition detection and unused variable detection)
+ Warn about adding fields to an unused array variable, if Phan infers the real variable type is an array. (#2933)
+ Check for `PhanInfiniteLoop` when the condition expression is omitted (e.g. `for (;;) {}`)
+ Avoid false positives in real condition checks from weak equality checks such as `if ($x == null) { if ($x !== null) {}}` (#2924)
+ Warn about `X ? Y : Y` and `if (cond1) {...} elseif (cond1) {...}` in DuplicateExpressionPlugin (#2955)
+ Fix failure to infer type when there is an assignment (or `++$x`, or `$x OP= expr`) in a condition (#2964)
  (e.g. `return ($obj = maybeObj()) instanceof stdClass ? $obj : new stdClass();`)
+ Warn about no-ops in for loops (e.g. `for ($x; $x < 10, $x < 20; $x + 1) {}`) (#2926)
+ Treat `compact('var1', ['var2'])` as a usage of $var1 and $var2 in `--unused-variable-detection` (#1812)

Bug fixes:
+ Fix crash in StringUtil seen in php 7.4-dev due to notice in `hexdec()` (affects polyfill/fallback parser).

Plugins:
+ Add `InlineHTMLPlugin` to warn about inline HTML anywhere in an analyzed file's contents.
  In the `plugin_config` config array, `inline_html_whitelist_regex` and `inline_html_blacklist_regex` can be used to limit the subset of analyzed files to check for inline HTML.
+ For `UnusedSuppressionPlugin`: `'plugin_config' => ['unused_suppression_whitelisted_only' => true]` will make this plugin report unused suppressions only for issues in `whitelist_issue_types`. (#2961)
+ For `UseReturnValuePlugin`: warn about unused results of function calls in loops (#2926)
+ Provide the `$node` causing the call as a 5th parameter to closures returned by `AnalyzeFunctionCallCapability->getAnalyzeFunctionCallClosuresStatic`
  (this can be used to get the variable/expression for an instance method call, etc.)

Maintenance:
+ Made `--polyfill-parse-all-element-doc-comments` a no-op, it was only needed for compatibility with running Phan with php 7.0.
+ Minor updates to CLI help for Phan.
+ Restart without problematic extensions unless the corresponding `PHAN_ALLOW_$extension` flag is set. (#2900)
  These include uopz and grpc (when Phan would use `pcntl_fork`) - Phan already restarts without Xdebug.
+ Fix `Debug::nodeToString()` - Make it use a polyfill for `ast\get_kind_name` if the php-ast version is missing or outdated.

Jul 01 2019, Phan 2.2.4
-----------------------

New features(CLI, Configs):
+ Warn if any of the files passed in `--include-analysis-file-list` don't exist.

New features(Analysis):
+ Reduce false positives inferring the resulting type of `$x++`, `--$x`, etc. (#2877)
+ Fix false positives analyzing variable modification in `elseif` conditions (#2878, #2860)
  (e.g. no longer emit `PhanRedundantCondition` analyzing `elseif ($offset = (int)$offset)`)
  (e.g. do a better job inferring variables set in complex `if` condition expressions)
+ Warn about suspicious comparisons (e.g. `new stdClass() <= new ArrayObject`, `2 >= $bool`, etc.) (#2892)
+ Infer real union types from function/method calls.
+ Don't emit the specialized `*InLoop` or `*InGlobalScope` issues for `--redundant-condition-detection`
  in more cases where being in a global or loop scope doesn't matter (e.g. `if (new stdClass())`)
+ Be more accurate about inferring real union types from array destructuring assignments. (#2901)
+ Be more accurate about inferring real union types from assertions that expressions are non-null. (#2901)
+ Support dumping Phan's internal representation of a variable's union type (and real union type) with `'@phan-debug-var $varName'` (useful for debugging)
+ Fix false positive `PhanRedundantCondition` analyzing `if ([$a] = (expr))` (#2904)
+ Warn about suspicious comparisons that are always true or always false, e.g. the initial check for `for ($i = 100; $i < 20; $i++)` (#2888)
+ Emit `PhanSuspiciousLoopDirection` when a for loop increases a variable, but the variable is checked against a maximum (or the opposite) (#2888)
  e.g. `for ($i = 0; $i <= 10; $i--)`
+ Emit critical errors for duplicate use for class/namespace, function, or constant (#2897)
  New issue types: `PhanDuplicateUseNormal`, `PhanDuplicateUseFunction`, `PhanDuplicateUseConstant`
+ Emit `PhanCompatibleUnsetCast` for uses of the deprecated `(unset)(expr)` cast. (#2871)
+ Emit `PhanDeprecatedClass`, `PhanDeprecatedTrait`, and `PhanDeprecatedInterface` on the class directly inheriting from the deprecated class, trait, or interface. (#972)
  Stop emitting that issue when constructing a non-deprecated class inheriting from a deprecated class.
+ Include the deprecation reason for user-defined classes that were deprecated (#2807)
+ Fix false positives seen when non-template class extends a template class (#2573)

Language Server/Daemon mode:
+ Fix a crash - always run the language server or daemon with a single analysis process, regardless of CLI or config settings (#2898)
+ Properly locate the defining class for `MyClass::class` when the polyfill/fallback is used.
+ Don't emit color in responses from the daemon or language server unless the CLI flag `--color` is passed in.

Maintenance:
+ Warn if running Phan with php 7.4+ when the installed php-ast version is older than 1.0.2.
+ Make the AST caches for dev php versions (e.g. 7.4.0-dev, 8.0.0-dev) depend on the date when that PHP version was compiled.
+ Make the polyfill support PHP 7.4's array spread operator (e.g. `[$a, ...$otherArray]`) (#2786)
+ Make the polyfill support PHP 7.4's short arrow functions (e.g. `fn($x) => $x*2`)
+ Fix parsing of `some_call(namespace\func_name())` in the polyfill

Jun 17 2019, Phan 2.2.3
-----------------------

New features(Analysis):
+ Reduce false positives about `float` not casting to `int` introduced in 2.2.2

Jun 17 2019, Phan 2.2.2
-----------------------

New features(Analysis):
+ Support inferring literal float types. Warn about redundant conditions with union types of floats that are always truthy/falsey.

Maintenance:
+ Support parsing PHP 7.4's numeric literal separator (e.g. `1_000_000`, `0xCAFE_F00d`, `0b0101_1111`) in the polyfill (#2829)

Bug fixes:
+ Fix a crash in the Phan daemon on Mac/Linux (#2881)

Jun 16 2019, Phan 2.2.1
-----------------------

New features(CLI, Configs):
+ When printing help messages for errors in `phan --init`, print only the related options.
+ Make `phan --init` enable `redundant_condition_detection` when the strictest init level is requested. (#2849)
+ Add `--assume-real-types-for-internal-functions` to make stricter assumptions about the real types of internal functions (for use with `--redundant-condition-detection`).
  Note that in PHP 7 and earlier, internal functions would return null/false for incorrect argument types/argument counts, so enabling this option may cause false positives.

New features(Analysis):
+ Reduce the number of false positives of `--redundant-condition-detection` for variables in loops
+ Warn about more types of expressions causing redundant conditions (#2534, #822).
+ Emit `PhanRedundantCondition` and `PhanImpossibleCondition` for `$x instanceof SomeClass` expressions.
+ Emit `PhanImpossibleCondition` for `is_array` and `is_object` checks.

Bug fixes:
+ Fix issue that would make Phan infer that a redundant/impossible condition outside a loop was in a loop.
+ Avoid false positives analyzing expressions within `assert()`.
+ Fix method signatures for php 7.4's `WeakReference`.
+ Fix false positives analyzing uses of `__call` and `__callStatic` (#702)
+ Fix false positive redundant conditions for casting `callable` to object types.

Jun 14 2019, Phan 2.2.0
-----------------------

New features(CLI, Configs):
+ Add `--color-scheme <scheme>` for alternative colors of outputted issues (also configurable via environment variable as `PHAN_COLOR_SCHEME=<scheme>`)
  Supported values: `default`, `vim`, `eclipse_dark`
+ Be consistent about starting parameter/variable names with `$` in issue messages.
+ Add `--redundant-condition-detection` to attempt to detect redundant conditions/casts and impossible conditions based on the inferred real expression types.

New features(Analysis):
+ New issue types: `PhanRedundantCondition[InLoop]`, `PhanImpossibleCondition[InLoop]` (when `--redundant-condition-detection` is enabled)
  (e.g. `is_int(2)` and `boolval(true)` is redundant, `empty(2)` is impossible).

  Note: This has many false positives involving loops, variables set in loops, and global variables.
  This will be split into more granular issue types later on.

  The real types are inferred separately (and more conservatively) from regular (phpdoc+real) expression types.

  (these checks can also be enabled with the config setting `redundant_condition_detection`)
+ New issue types: `PhanImpossibleTypeComparison[InLoop]` (when `--redundant-condition-detection` is enabled) (#1807)
  (e.g. warns about `$x = new stdClass(); assert($x !== null)`)
+ New issue types: `PhanCoalescingAlwaysNull[InLoop]`, `PhanCoalescingNeverNull[InLoop]` (when `--redundant-condition-detection` is enabled)
  (e.g. warns about `(null ?? 'other')`, `($a >= $b) ?? 'default'`)
+ Infer real return types from Reflection of php and the enabled extensions (affects `--redundant-condition-detection`)
+ Make Phan more accurately infer types for reference parameters set in conditionals.
+ Make Phan more accurately infer types after try-catch blocks.
+ Make Phan more accurately check if a loop may be executed 0 times.
+ Fix issue causing results of previous method analysis to affect subsequent analysis in some edge cases (#2857)
+ Support the type `callable-object` in phpdoc and infer it from checks such as `is_callable($var) && is_object($var)` (#1336)
+ Support the type `callable-array` in phpdoc and infer it from checks such as `is_callable($var) && is_array($var)` (#2833)
+ Fix false positives in more edge cases when analyzing variables with type `static` (e.g. `yield from $this;`) (#2825)
+ Properly emit `NonStaticCallToStatic` in more edge cases (#2826)
+ Infer that `<=>` is `-1|0|1` instead of `int`
+ Infer that eval with backticks is `?string` instead of `string`

Maintenance:
+ Add updates to the function/method signature map from Psalm and PHPStan.

Bug fixes:
+ Fix a crash that occurred when an expression containing `class-string<T>` became nullable.

01 Jun 2019, Phan 2.1.0
-----------------------

New features(CLI, Configs):
+ Add more options to configure colorized output. (#2799)

  The environment variable `PHAN_ENABLE_COLOR_OUTPUT=1` and the config setting `color_issue_messages_if_supported` can be used to enable colorized output by default
  for the default output mode (`text`) when the terminal supports it.

  This can be disabled by setting `PHAN_DISABLE_COLOR_OUTPUT=1` or by passing the flag `--no-color`.
+ Colorize output of `--help` and `--extended-help` when `--color` is used or the terminal supports it.
  This can be disabled by setting `PHAN_DISABLE_COLOR_OUTPUT=1` or by passing the flag `--no-color`.

New features(Analysis):
+ Support unary and binary expressions on literals/constants in conditions. (#2812)
  (e.g. `assert($x === -(1))` and `assert($x === 2+2)` now infer that $x is -1 and 4, respectively)
+ Infer that static variables with no default are `null`.
+ Improve control flow analysis of unconditionally true/false branches.
+ Improve analysis of some ways to initialize groups of static variables.
  e.g. `static $a = null; static $b = null; if ($a === null) { $a = $b = rand(0,10); } use($a, $b)`
  will now also infer that $b is non-null.
+ Infer from `return new static();` and `return $this;` that the return type of a method is `@return static`, not `@return self` (#2797)
  (and propagate that to inherited methods)
+ Fix some false positives when casting array types containing `static` to types containing the class or its ancestors. (#2797)
+ Add `PhanTypeInstantiateAbstractStatic` and `PhanTypeInstantiateTraitStaticOrSelf` as lower-severity warnings about `return new self()` and `return new static()` (#2797)
  (emitted in static methods of abstract classes)
+ Fix false positives passing `static` to other classes. (#2797)
+ Fix false positive seen when `static` implements `ArrayAccess` (#2797)

Language Server/Daemon mode:
+ Add `--language-server-min-diagnostics-delay-ms <ms>`, to work around race conditions in some language clients.

20 May 2019, Phan 2.0.0
-----------------------

New features(Analysis):
+ Add early support for PHP 7.4's typed properties. (#2314)
  (This is incomplete, and does not support inheritance, assignment, impossible conditions, etc.)
+ Change warnings about undeclared `$this` into a critical `PhanUndeclaredThis` issue. (#2751)
+ Fix the check for `PhanUnusedVariableGlobal` (#2768)
+ Start work on supporting analyzing PHP 7.4's unpacking inside arrays. (e.g. `[1, 2, ...$arr1, 5]`) (#2779)
  NOTE: This does not yet check all types of errors, some code is unmigrated, and the polyfill does not yet support this.
+ Improve the check for invalid array unpacking in function calls with iterable/Traversable parameters. (#2779)

Plugins:
+ Improve help messages for `internal/dump_fallback_ast.php` (this tool may be of use when developing plugins)

Bug fixes:
+ Work around issues parsing binary operators in PHP 7.4-dev.
  Note that the latest version of php-ast (currently 1.0.2-dev) should be installed if you are testing Phan with PHP 7.4-dev.

13 May 2019, Phan 2.0.0-RC2
-----------------------

New features(Analysis):
+ Support analysis of PHP 7.4's short arrow function syntax (`fn ($arg) => expr`) (#2714)
  (requires php-ast 1.0.2dev or newer)

  Note that the polyfill does not yet support this syntax.
+ Infer the return types of PHP 7.4's magic methods `__serialize()` and `__unserialize()`. (#2755)
  Improve analysis of return types of other magic methods such as `__sleep()`.
+ Support more of PHP 7.4's function signatures (e.g. `WeakReference`) (#2756)
+ Improve detection of unused variables inside of loops/branches.

Plugins:
+ Detect some new php 7.3 functions (`array_key_first`, etc.) in `UseReturnValuePlugin`.
+ Don't emit a `PhanNativePHPSyntaxCheckPlugin` error in `InvokePHPNativeSyntaxCheckPlugin` due to a shebang before `declare(strict_types=1)`
+ Fix edge cases running `PhanNativePHPSyntaxCheckPlugin` on Windows (in language server/daemon mode)

Bug fixes:
+ Analyze the remaining expressions in a statement after emitting `PhanTraitParentReference` (#2750)
+ Don't emit `PhanUndeclaredVariable` within a closure if a `use` variable was undefined outside of it. (#2716)

09 May 2019, Phan 2.0.0-RC1
-----------------------

New features(CLI, Configs):
+ Enable language server features by default. (#2358)
  `--language-server-disable-go-to-definition`, `--language-server-disable-hover`, and `--language-server-disable-completion`
  can be used to disable those features.

Backwards Incompatible Changes:
+ Drop support for running Phan with PHP 7.0. (PHP 7.0 reached its end of life in December 2018)
  Analyzing codebases with `--target-php-version 7.0` continues to be supported.
+ Require php-ast 1.0.1 or newer (or the absence of php-ast with `--allow-polyfill-parser`)
  Phan switched from using [AST version 50 to version 70](https://github.com/nikic/php-ast#ast-versioning).

Plugins:
+ Change `PluginV2` to `PluginV3`
  `PluginV2` and its capabilities will continue to work to make migrating to Phan 2.x easier, but `PluginV2` is deprecated and will be removed in Phan 3.

  `PluginV3` has the same APIs and capabilities as PluginV2, but uses PHP 7.1 signatures (`void`, `?MyClass`, etc.)
+ Third party plugins may need to be upgraded to support changes in AST version 70, e.g. the new node kinds `AST_PROP_GROUP` and `AST_CLASS_NAME`
+ Add `PHPDocToRealTypesPlugin` to suggest real types to replace (or use alongside) phpdoc return types.
  This does not check that the phpdoc types are correct.

  `--automatic-fix` can be used to automate making these changes for issues that are not suppressed.
+ Add `PHPDocRedundantPlugin` to detect functions/methods/closures where the doc comment just repeats the types in the signature.
  (or when other parts don't just repeat information, but the `@return void` at the end is redundant)
+ Add a `BeforeAnalyzePhaseCapability`. Unlike `BeforeAnalyzeCapability`, this will run after methods are analyzed, not before.

09 May 2019, Phan 1.3.4
-----------------------

Bug fixes:
+ Fix bug in Phan 1.3.3 causing polyfill parser to be used if the installed version of php-ast was older than 1.0.1.

08 May 2019, Phan 1.3.3
-----------------------

New features(CLI, Configs):
+ Make the progress bar guaranteed to display 100% at the end of the analysis phase (#2694)
  Print a newline to stderr once Phan is done updating the progress bar.
+ Add `maximum_recursion_depth` - This setting specifies the maximum recursion depth that
  can be reached during re-analysis.
  Default is 2.
+ Add `--constant-variable-detection` - This checks for variables that can be replaced with literals or constants. (#2704)
  This is almost entirely false positives in most coding styles, but may catch some dead code.
+ Add `--language-server-disable-go-to-definition`, `--language-server-disable-hover`, and `--language-server-disable-completion`
  (These are already disabled by default, but will be enabled by default in Phan 2.0)

New features(Analysis):
+ Emit `PhanDeprecatedClassConstant` for code using a constant marked with `@deprecated`.
+ When recursively inferring the return type of `BaseClass::method()` from its return statements,
  make that also affect the inherited copies of that method (`SubClass::method()`). (#2718)
  This change is limited to methods with no return type in the phpdoc or real signature.
+ Improve unused variable detection: Detect more unused variables for expressions such as `$x++` and `$x -= 2` (#2715)
+ Fix false positive `PhanUnusedVariable` after assignment by reference (#2730)
+ Warn about references, static variables, and uses of global variables that are probably unnecessary (never used/assigned to afterwards) (#2733)
  New issue types: `PhanUnusedVariableReference`, `PhanUnusedVariableGlobal`,  `PhanUnusedVariableStatic`
+ Warn about invalid AST nodes for defaults of properties and static variables. (#2732)
+ Warn about union types on properties that might have an incomplete suffix. (e.g. `/** @var array<int, */`) (#2708)

Plugins:
+ Add more forms of checks such as `$x !== null ? $x : null` to `PhanPluginDuplicateConditionalNullCoalescing` (#2691)

28 Apr 2019, Phan 1.3.2
-----------------------

New features(CLI, Configs):
+ Add `--debug`/`-D` flag to generate verbose debug output.
  This is useful when looking into poor performance or unexpected behavior (e.g. infinite loops or crashes).
+ Suggest similarly named plugins if `--plugin SomePluginName` refers to a built-in plugin that doesn't exist.
+ Add `assume_no_external_class_overrides` - When enabled, Phan will more aggressively assume class elements aren't overridden.
  - e.g. infer that non-final methods without return statements have type `void`.
  Disabled by default.

New features(Analysis):
+ Support locally tracking assignments to and conditionals on `$this->prop` inside of function scopes. (#805, #204)

  This supports only one level of nesting. (i.e. Phan will not track `$this->prop->subProp` or `$this->prop['field']`)

  Properties are deliberately tracked for just the variable `$this` (which can't be reassigned), and not other variables.
+ Fix false positives with dead code detection for internal stubs in `autoload_internal_extension_signatures`. (#2605)
+ Add a way to escape/unescape array shape keys (newlines, binary data, etc) (#1664)

  e.g. `@return array{\n\r\t\x01\\:true}` in phpdoc would correspond to `return ["\n\r\t\x01\\" => true];`

Plugins:
+ Add `FFIAnalysisPlugin` to avoid false positives in uses of PHP 7.4's `FFI\CData`  (#2659)
  (C data of scalar types may be read and assigned as regular PHP data. `$x = FFI::new(“int”); $x = 42;`)

  Note that this is only implemented for variables right now.

20 Apr 2019, Phan 1.3.1
-----------------------

New features(Analysis):
+ Fix false positive `PhanTypeMismatchReturnNullable` and `PhanTypeMismatchArgumentNullable` introduced in 1.3.0 (#2667)
+ Emit `PhanPossiblyNullTypeMismatchProperty` instead of `PhanTypeMismatchProperty` when assigning `?T`
  to a property expecting a compatible but non-nullable type.

  (The same issue was already emitted when the internal union type representation was `T|null` (not `?T`) and strict property type checking was enabled)

Plugins:
+ Add `PossiblyStaticMethodPlugin` to detect instance methods that can be changed to static methods (#2609)
+ Fix edge cases checking if left/right-hand side of binary operations are numbers in `NumericalComparisonPlugin`

19 Apr 2019, Phan 1.3.0
-----------------------

New features(Analysis):
+ Fix false positive `UnusedSuppression` when a doc comment suppresses an issue about itself. (#2571)
+ Improve analysis of argument unpacking with reference parameters, fix false positive `PhanTypeNonVarPassByRef` (#2646)
+ In issue descriptions and suggestions, replace invalid utf-8 (and literal newlines) with placeholders (#2645)
+ Suggest typo fixes in `PhanMisspelledAnnotation` for `@phan-*` annotations. (#2640)
+ Emit `PhanUnreferencedClass` when the only references to a class or its elements are within that class.
  Previously, it would fail to be emitted when a class referenced itself.
+ Emit `PhanUnusedPublicNoOverrideMethodParameter` for method parameters that are not overridden and are not overrides. (#2539)

  This is expected to have a lower false positive rate than `PhanUnusedPublicMethodParameter` because parameters
  might be unused by some of the classes overriding/implementing a method.

  Setting `unused_variable_detection_assume_override_exists` to true in `.phan/config.php` can be used to continue emitting the old issue names instead of `*NoOverride*` equivalents.
+ Warn about more numeric operations(+, /, etc) on unknown strings and non-numeric literal strings (#2656)
  The settings `scalar_implicit_cast` and `scalar_implicit_partial` affect this for the `string` union type but not for literals.
+ Improve types inferred from checks such as `if (is_array($var['field'])) { use($var['field']); }` and `if ($var['field'] instanceof stdClass) {...}` (#2601)
+ Infer that $varName is non-null and an object for conditions such as `if (isset($varName->field['prop']))`
+ Be more consistent about warning when passing `?SomeClass` to a parameter expecting non-null `SomeClass`.
+ Add `PhanTypeMismatchArgumentNullable*` and `PhanTypeMismatchReturnNullable` when the main reason the type check failed was nullability

  Previously, Phan would fail to detect that some nullable class instances were incompatible with the non-null expected types in some cases.
+ Improve analysis of negation of `instanceof` checks on nullable types. (#2663)

Language Server/Daemon mode:
+ Analyze new but unsaved files, if they would be analyzed by Phan once they actually were saved to disk.

Plugins:
+ Warn about assignments where the left-hand and right-hand side are the same expression in `DuplicateExpressionPlugin` (#2641)
  New issue type: `PhanPluginDuplicateExpressionAssignment`

Deprecations:
+ Print a message to stderr if the installed php-ast version is older than 1.0.1.
  A future major Phan version of Phan will probably depend on AST version 70 to support new syntax found in PHP 7.4.
+ Print a message to stderr if the installed PHP version is 7.0.
  A future major version of Phan will require PHP 7.1+ to run.

  Phan will still continue to support setting `target_php_version` to `'7.0'` and `--target-php-version 7.0` in that release.

Bug fixes:
+ Fix edge cases in how Phan checks if files are in `exclude_analysis_directory_list` (#2651)
+ Fix crash parsing comma in string literal in array shape (#2597)
  (e.g. `@param array{0:'test,other'} $x`)

06 Apr 2019, Phan 1.2.8
-----------------------

New features(CLI):
+ Fix edge cases initializing directory list and target versions of config files (#2629, #2160)

New features(Analysis):
+ Support analyzing `if (false !== is_string($var))` and similar complex conditions. (#2613)
+ Emit `PhanUnusedGotoLabel` for labels without a corresponding `goto` in the same function scope. (#2617)
  (note that Phan does not understand the effects of goto on control flow)
+ Don't emit `PhanUnreferencedClass` for anonymous classes. (#2604)
+ Detect undeclared types in phpdoc callables and closures. (#2562)
+ Warn about unreferenced PHPDoc `@property`/`@property-read`/`@property-write` annotations in `--dead-code-detection`.
  New issue types: `PhanWriteOnlyPHPDocProperty`, `PhanReadOnlyPHPDocProperty`, `PhanUnreferencedPHPDocProperty`.

Maintenance:
+ Make escaped string arguments fit on a single line for more issue types.
+ Rename `UseContantNoEffect` to `UseConstantNoEffect`.
+ Rename `AddressableElement::isStrictlyMoreVisibileThan()` to `isStrictlyMoreVisibleThan`.

Plugins:
+ Fix edge case where `WhitespacePlugin` would not detect trailing whitespace.
+ Detect `PhanPluginDuplicateSwitchCaseLooseEquality` in `DuplicateArrayKeyPlugin`. (#2310)
  Warn about cases of switch cases that are loosely equivalent to earlier cases, and which might get unexpectedly missed because of that. (e.g. `0` and `'foo'`)

Bug fixes:
+ Catch and handle "Cannot access parent when not in object context" when parsing global functions incorrectly using `parent` parameter type. (#2619)
+ Improve the performance of `--progress-bar` when the terminal width can't be computed by symfony. (#2634)

22 Mar 2019, Phan 1.2.7
-----------------------

New features(CLI,Configs)
+ Use a progress bar for `--progress-bar` on Windows instead of printing dots. (#2572)
  Use ASCII characters for the progress bar instead of UTF-8 if the code page isn't utf-8 or if Phan can't infer the terminal's code page (e.g. in PHP < 7.1)

Language Server/Daemon mode:
+ Make "Go to Definition" work when the constructor of a user-defined class is inherited from an internal class. (#2598)

Maintenance:
+ Update tolerant-php-parser version to 0.0.17
  (fix parsing of some edge cases, minor performance improvement, prepare to support php 7.4 in polyfill)
+ Use paratest for phpunit tests in Travis/Appveyor

Bug fixes:
+ Make the codeclimate plugin analyze the correct directory. Update the dependencies of the codeclimate plugin. (#2139)
+ Fix false positive checking for undefined offset with `$foo['strVal']` when strings are in the union type of `$foo` (#2541)
+ Fix crash in analysis of `call_user_func` (#2576)
+ Fix a false positive PhanTypeInvalidDimOffset for `unset` on array fields in conditional branches. (#2591)
+ Fix edge cases where types for variables inferred in one branch affect unrelated branches (#2593)

09 Mar 2019, Phan 1.2.6
-----------------------

New features(CLI,Configs)
+ Add config `enable_extended_internal_return_type_plugins` to more aggressively
  infer literal values for functions such as `json_decode`, `strtolower`, `implode`, etc. (disabled by default),
+ Make `--dead-code-detection` load `UnreachableCodePlugin` if that plugin isn't already loaded (#1824)
+ Add `--automatic-fix` to fix any issues Phan is capable of fixing
  (currently a prototype. Fixes are guessed based on line numbers).
  This is currently limited to:
  - unreferenced use statements on their own line (requires `--dead-code-detection`).
  - issues emitted by `WhitespacePlugin` (#2523)
  - unqualified global function calls/constant uses from namespaces (requires `NotFullyQualifiedUsagePlugin`)
    (will do the wrong thing for functions that are both global and in the same namespace)

New features(Analysis):
+ Make Phan infer more precise literal types for internal constants such as `PHP_EOF`.
  These depend on the PHP binary used to run Phan.

  In most cases, that shouldn't matter.
+ Emit `PhanPluginPrintfVariableFormatString` in `PrintfCheckerPlugin` if the inferred format string isn't a single literal (#2431)
+ Don't emit `PhanWriteOnlyPrivateProperty` with dead code detection when at least one assignment is by reference (#1658)
+ Allow a single hyphen between words in `@suppress issue-name` annotations (and `@phan-suppress-next-line issue-name`, etc.) (#2515)
  Note that CamelCase issue names are conventional for Phan and its plugins.
+ Emit `PhanCompatibleAutoload` when using `function __autoload() {}` instead of `spl_autoload_register() {}` (#2528)
+ Be more aggressive about inferring that the result is `null` when accessing array offsets that don't exist. (#2541)
+ Fix a false positive analyzing `array_map` when the closure has a dependent return type. (#2554)
+ Emit `PhanNoopArrayAccess` when an array field is fetched but not used (#2538)

Language Server/Daemon mode:
+ Fix an error in the language server on didChangeConfiguration
+ Show hover text of ancestors for class elements (methods, constants, and properties) when no summary is available for the class element. (#1945)

Maintenance
+ Don't exit if the AST version Phan uses (currently version 50) is deprecated by php-ast (#1134)

Plugins:
+ Write `PhanSelfCheckPlugin` for self-analysis of Phan and plugins for Phan. (#1576)
  This warns if too many/too few arguments are provided for the issue template when emitting an issue.
+ Add `AutomaticFixCapability` for plugins to provide fixes for issues for `--automatic-fix` (#2549)
+ Change issue messages for closures in `UnknownElementTypePlugin` (#2543)

Bug fixes:
+ Fix bug: `--ignore-undeclared` failed to properly ignore undeclared elements since 1.2.3 (#2502)
+ Fix false positive `PhanTypeInvalidDimOffset` for functions nested within other functions.
+ Support commas in the union types of parameters of magic methods (#2507)
+ Fix parsing `?(A|B|C)` (#2551)

27 Feb 2019, Phan 1.2.5
-----------------------

New features(Analysis):
+ Cache ASTs generated by the polyfill to disk by default, improving performance of the polyfill parser.
  (e.g. affects use cases where `php-ast` is not installed and `--use-polyfill-parser` is enabled).

  ASTs generated by the native parser (`php-ast`) are not cached.

  (For the language server/daemon mode, Phan stops reading from/writing to the cache after it finishes initializing)
+ Be more consistent warning about invalid callables passed to internal functions such as `register_shutdown_function` (#2046)
+ Add `@phan-suppress-next-next-line` to suppress issues on the line 2 lines below the comment. This is useful in block comments/doc comments. (#2470)
+ Add `@phan-suppress-previous-line` to suppress issues on the line above the comment. (#2470)
+ Detect `PhanRedefineClassConstant` and `PhanRedefineProperty` when class constants and properties are redefined. (#2492)

New features(CLI):
+ Add `--disable-cache` to disable the disk cache of ASTs generated by the polyfill.

Language Server/Daemon mode:
+ Show plaintext summaries of internal classes, functions, methods, constants, and properties when hover text is requested.
+ Show descriptions of superglobals and function parameters when hovering over a variable.

Maintenance
+ Render the constants in `PhanUndeclaredMagicConstant` as `__METHOD__` instead of `MAGIC_METHOD`

Plugins:
+ Add `WhitespacePlugin` to check for trailing whitespace, tabs, and carriage returns in PHP files.
+ Add `HandleLazyLoadInternalFunctionCapability` so that plugins can modify Phan's information about internal global functions when those functions are loaded after analysis starts.
+ Add `SuspiciousParamOrderPlugin` which guesses if arguments to functions are out of order based on the names used in the argument expressions.

  E.g. warns about invoking `function example($first, $second, $third)` as `example($mySecond, $myThird, $myFirst)`
+ Warn if too many arguments are passed to `emitIssue`, `emitPluginIssue`, etc. (#2481)

Bug fixes:
+ Support parsing nullable template types in PHPDoc (e.g. `@return ?T`)
+ Allow casting `null` to `?\MyClass<\Something>`.
+ Fix false positive PhanUndeclaredMagicConstant for `__METHOD__` and `__FUNCTION__` in function/method parameters (#2490)
+ More consistently emit `PhanParamReqAfterOpt` in methods (#1843).

18 Feb 2019, Phan 1.2.4
-----------------------

New features(Analysis):
+ Inherit more specific phpdoc template types even when there are real types in the signature. (#2447)
  e.g. inherit `@param MyClass<T>` and `@return MyClass<U>` from the
  ancestor class of `function someMethod(MyClass $x) : MyClass {}`.

  This is only done when each phpdoc type is compatible with the real signature type.
+ Warn about `@var Type` without a variable name in doc comments of function-likes (#2445)
+ Infer side effects of `array_push` and `array_unshift` on complex expressions such as properties. (#2365)
+ Warn when a non-string is used as a property name for a dynamic property access (#1402)
+ Don't emit `PhanAccessMethodProtected` for `if ($this instanceof OtherClasslike) { $this->protectedMethod(); }` (#2372)
  (This only applies to uses of the variable `$this`, e.g. in closures or when checking interfaces)

Plugins:
+ Warn about unspecialized array types of elements in UnknownElementTypePlugin. `mixed[]` can be used when absolutely nothing is known about the array's key or value types.
+ Warn about failing to use the return value of `var_export($value, true)` (and `print_r`) in `UseReturnValuePlugin` (#2391)
+ Fix plugin causing `InvalidVariableIssetPlugin` to go into an infinite loop for `isset(self::CONST['offset'])` (#2446)

Maintenance
+ Limit frames of stack traces in crash reports to 1000 bytes of encoded data. (#2444)
+ Support analysis of the upcoming php 7.4 `??=` operator (#2369)
+ Add a `target_php_version` option for PHP 7.4.
  This only affects inferred function signatures, and does not allow parsing newer syntax.

Bug fixes:
+ Fix a crash seen when parsing return typehint for `Closure` in a different case (e.g. `closure`) (#2438)
+ Fix an issue loading the autoloader multiple times when the `vendor` folder is not lowercase on case-sensitive filesystems (#2440)
+ Fix bug causing template types on methods to not work properly when inherited from a trait method.
+ Catch and warn when declaring a constant that would conflict with built in keywords (true/false/null) and prevent it from affecting inferences. (#1642)

10 Feb 2019, Phan 1.2.3
-----------------------

New features(CLI):
+ Add `-I <file_list>` as an alias of `--include-analysis-file-list <file>`.
+ Support repeating the include option (`-I <file_or_list> -I <file_or_list>`)
  and the exclude option (`-3 <file_or_list> -3 <file_or_list>`).

New features(Analysis):
+ Inherit more specific phpdoc types even when there are real types in the signature. (#2409)
  e.g. inherit `@param array<int,\stdClass>` and `@return MyClass[]` from the
  ancestor class of `function someMethod(array $x) : array {}`.

  This is only done when each phpdoc type is compatible with the real signature type.
+ Detect more expressions without side effects: `PhanNoopEmpty` and `PhanNoopIsset` (for `isset(expr)` and `empty(expr)`) (#2389)
+ Also emit `PhanNoopBinaryOperator` for the `??`, `||`, and `&&` operators,
  but only when the result is unused and the right-hand side has no obvious side effects. (#2389)
+ Properly analyze effects of a property/field access expression as the key of a `foreach` statement. (#1601)
+ Emit `PhanTypeInstantiateTrait` when calling `new TraitName()` (#2379)
+ Emit `PhanTemplateTypeConstant` when using `@var T` on a class constant's doc comment. (#2402)
+ Warn for invalid operands of a wider variety of binary operators (`/`, `/=`, `>>`, `<<=`, `-`, `%`, `**`, etc) (#2410)
  New issue types: `PhanTypeInvalidRightOperandOfIntegerOp` and `PhanTypeInvalidLeftOperandOfIntegerOp`.
  Also, mention the operator name in the issue message.

Language Server/Daemon mode:
+ Attempted fixes for bugs with issue filtering in the language server on Windows.
+ Add `--language-server-disable-output-filter`, which disables the language server filter to limit outputted issues
  to those in files currently open in the IDE.

Maintenance
+ Don't emit a warning to stderr when `--language-server-completion-vscode` is used.
+ Catch the rare RecursionDepthException in more places, improve readability of its exception message. (#2386)
+ Warn that php-ast 1.0.0 and older always crash with PHP 7.4-dev or newer.

Bug fixes:
+ Fix edge cases in checking if properties/methods are accessible from a trait (#2371)
+ Fix edge cases checking for `PhanTypeInstantiateInterface` and `PhanTypeInstantiateAbstract` (#2379)

Plugins:
+ Infer a literal string return value when calling `sprintf` on known literal scalar types in `PrintfCheckerPlugin`. (#2131)
+ Infer that `;@foo();` is not a usage of `foo()` in `UseReturnValuePlugin`. (#2412)
+ Implement `NotFullyQualifiedUsagePlugin` to warn about uses of global functions and constants that aren't fully qualified. (#857)

02 Feb 2019, Phan 1.2.2
-----------------------

New features(CLI):
+ Emit a warning to stderr if no files were parsed when Phan is invoked. (#2289)

New features(Analysis):
+ Add `@phan-extends` and `@extends` as an alias of `@inherits` (#2351)
+ Make checks such as `$x !== 'a literal'` (and `!=`) remove the literal string/int type from the union type. (#1789)

Language Server/Daemon mode:
+ Limit analysis results of the language server to only the currently open files. (#1722)
+ Limit analysis results of Phan daemon to just the requested files in **all** output formats (#2374)
  (not just when `phan_client` post-processes the output)
+ Make code completion immediately after typing `->` and `::` behave more consistently (#2343)
  Note: this fix only applies at the very last character of a line
+ Be more consistent about including types in hover text for properties (#2348)
+ Make "Go to Definition" on `new MyClass` go to `MyClass::__construct` if it exists. (#2276)
+ Support "Go to Definition" for references to global functions and global constants in comments and literal strings.
  Previously, Phan would only look for class definitions in comments and literal strings.
+ Fix a crash requesting completion results for some class names/global constants.

Maintenance:
+ Warn and exit immediately if any plugins are missing or invalid (instead of crashing after parsing all files) (#2099)
+ Emit warnings to stderr if any config settings seem to be the wrong type (#2376)
+ Standardize on logging to stderr.
+ Add more details about the call that crashed to the crash report.

Bug fixes:
+ Emit a warning and exit if `--config-file <file>` does not exist (#2271)
+ Fix inferences about `foreach ($arr as [[$nested]]) {...}` (#2362)
+ Properly analyze accesses of `@internal` elements of the root namespace from other parts of the root namespace. (#2366)
+ Consistently emit `UseNormalNoEffect` (etc.) when using names/functions/constants of the global scrope from the global scope.
+ Fix a bug causing incorrect warnings due to uses of global/class constants.

Plugins:
+ Add `UseReturnValuePlugin`, which will warn about code that calls a function/method such as `sprintf` or `array_merge` without using the return value.

  The list it uses is not comprehensive; it is a small subset of commonly used functions.

  This plugin can also be configured to automatically warn about failing to use a return value of **any** user-defined or internal function-like,
  when over 98% of the other calls in the codebase did use the return value.

18 Jan 2019, Phan 1.2.1
-----------------------

New features(CLI):
+ Add short flags: `-S` for `--strict-type-checking`, `-C` for `--color`, `-P` for `--plugin <plugin>`

New features(Analysis):
+ Infer that the result of `array_map` has integer keys when passed two or more arrays (#2277)
+ Improve inferences about the left-hand side of `&&` statements such as `$leftVar && (other_expression);` (#2300)
+ Warn about passing an undefined variable to a function expecting a reference parameter with a real, non-nullable type (#1344)
+ Include variables in scope as alternative suggestions for undeclared properties (#1680)
+ Infer a string literal when analyzing calls to `basename` or `dirname` on an expression that evaluates to a string literal. (#2323)
+ Be stricter about warning when literal int/string values are passed to incompatible scalar types when `scalar_implicit_cast` or `scalar_implicit_partial` are used. (#2340)

Maintenance:
+ End the output for `--output-mode <json>` with a newline.
+ Upgrade tolerant-php-parser, making the polyfill/fallback properly parse `$a && $b = $c` (#2180)
+ Add updates to the function/method signature map from Psalm and PHPStan.

Language Server/Daemon mode:
+ Add `--output-mode <mode>` to `phan_client`. (#1568)

  Supported formats: `phan_client` (default), `text`, `json`, `csv`, `codeclimate`, `checkstyle`, `pylint`, `html`, or `github`
+ Add `--color` to `phan_client` (e.g. for use with `--output-mode text`)
+ Add `--language-server-completion-vscode`. This is a workaround to make completion of variables and static properties work in [the Phan plugin for VS Code](https://github.com/tysonandre/vscode-php-phan)
+ Include Phan's signature types in hover text for internal and user-defined methods (instead of just the real types) (#2309)
  Also, show defaults of non-nullable parameters as `= default` instead of `= null`
+ Properly return a result set when requesting variable completion of `$` followed by nothing.
+ Fix code completion when `--language-server-analyze-only-on-save` is on. (#2327)

Plugins:
+ Add a new issue type to `DuplicateExpressionPlugin`: `PhanPluginBothLiteralsBinaryOp`. (#2297)

  (warns about suspicious expressions such as `null == 'a literal` in `$x ?? null == 'a literal'`)
+ Support `assertInternalType` in `PHPUnitAssertionPlugin` (#2290)
+ Warn when identical dynamic expressions (e.g. variables, function calls) are used as array keys in `DuplicateArrayKeyPlugin`
+ Allow plugins to include a `Suggestion` when calling `$this->emitIssue()`

05 Jan 2019, Phan 1.2.0
-----------------------

New features(Analysis):
+ Infer match keys of `$matches` for a wider range of regexes (e.g. non-capturing groups, named subgroups) (#2294)
+ Improve detection of invalid arguments in code implicitly calling `__invoke`.
+ Support extracting template types from more forms of `callable` types. (#2264)
+ Support `@phan-assert`, `@phan-assert-true-condition`, and `@phan-assert-false-condition`.
  Examples of side effects when this annotation is used on a function/method declaration:

  - `@phan-assert int $x` will assert that the argument to the parameter `$x` is of type `int`.
  - `@phan-assert !false $x` will assert that the argument to the parameter `$x` is not false.
  - `@phan-assert !\Traversable $x` will assert that the argument to the parameter `$x` is not `Traversable` (or a subclass)
  - `@phan-assert-true-condition $x` will make Phan infer that the argument to parameter `$x` is truthy if the function returned successfully.
  - `@phan-assert-false-condition $x` will make Phan infer that the argument to parameter `$x` is falsey if the function returned successfully.
  - This can be used in combination with Phan's template support.

  See [tests/plugin_test/src/072_custom_assertions.php](tests/plugin_test/src/072_custom_assertions.php) for example uses of these annotations.
+ Suggest typo fixes when emitting `PhanUnusedVariable`, if only one definition was seen. (#2281)
+ Infer that `new $x` is of the template type `T` if `$x` is `class-string<T>` (#2257)

Plugins:
- Add `PHPUnitAssertionPlugin`.
  This plugin will make Phan infer side effects of some of the helper methods PHPUnit provides within test cases.

  - Infer that a condition is truthy from `assertTrue()` and `assertNotFalse()` (e.g. `assertTrue($x instanceof MyClass)`)
  - Infer that a condition is null/not null from `assertNull()` and `assertNotNull()`
  - Infer class type of `$actual` from `assertInstanceOf(MyClass::class, $actual)`
  - Infer that `$actual` has the exact type of `$expected` after calling `assertSame($expected, $actual)`
  - Other methods aren't supported yet.

Bug fixes:
- Infer that some internal classes' properties (such as `\Exception->message`) are protected (#2283)
- Fix a crash running Phan without php-ast when no files were parsed (#2287)

30 Dec 2018, Phan 1.1.10
------------------------

New features(Analysis):
+ Add suggestions if to `PhanUndeclaredConstant` issue messages about undeclared global constants, if possible. (#2240)
  Suggestions include other global constants, variables, class constants, properties, and function names.
+ Warn about `continue` and `break` with no matching loop/switch scope. (#1869)
  New issue types: `PhanContinueOrBreakTooManyLevels`, `PhanContinueOrBreakNotInLoop`
+ Warn about `continue` statements targeting `switch` control structures (doing the same thing as a `break`) (#1869)
  New issue types: `PhanContinueTargetingSwitch`
+ Support inferring template types from array keys.
  int/string/mixed can be inferred from `array<TKey,\someType>` when `@template TKey` is in the class/function-like scope.
+ Phan can now infer template types from even more categories of parameter types in constructors and regular functions/methods. (#522)

  - infer `T` from `Closure(T):\OtherClass` and `callable(T):\OtherClass`
  - infer `T` from `array{keyName:T}`
  - infer `TKey` from `array<TKey,\OtherClass>` (as int, string, or mixed)

Bug fixes:
+ Refactor the way `@template` annotations are parsed on classes and function-likes to avoid various edge cases (#2253)
+ Fix a bug causing Phan to fail to analyze closures/uses of closures when used inline (e.g. in function calls)

27 Dec 2018, Phan 1.1.9
-----------------------

New features(Analysis):
+ Warn about `split` and other functions that were removed in PHP 7.0 by default. (#2235, #2236)
  (`target_php_version` can now be set to `'5.6'` if you have a PHP 5.6 project that uses those)
+ Fix a false positive `PhanUnreferencedConstant` seen when calling `define()` with a dynamic name. (#2245)
+ Support analyzing `@template` in PHPDoc of closures, functions and methods. (#522)

  Phan currently requires the template type to be part of the parameter type(s) as well as the return type.

  New issue types: `PhanTemplateTypeNotUsedInFunctionReturn`, `PhanTemplateTypeNotDeclaredInFunctionParams`
+ Make `@template` on classes behave more consistently. (#522)

  Phan will now check the union types of parameters instead of assuming that arguments will always occur in the same order and positions as `@template`.
+ Phan can now infer template types from more categories of parameter types in constructors and regular functions/methods. (#522)
  - `@param T[]`
  - `@param Closure():T`
  - `@param OtherClass<\stdClass,T>`

  - Note that this implementation is currently incomplete - Phan is not yet able to extract `T` from types not mentioned here (e.g. `array{0:T}`, `Generator<T>`, etc.)
+ Add `callable-string` and `class-string` types. (#1346)
  Warn if an invalid/undefined callable/class name is passed to parameters declared with those exact types.
+ Infer a more accurate literal string for the `::class` constant.

  Additionally, support inferring that a function/method will return instances of the passed in class name, when code has PHPDoc such as the following:

  ```
  /**
   * @template T
   * @param class-string<T> $className
   * @return T
   */
  ```

Plugins:
+ Detect more possible duplicates in `DuplicateArrayKeyPlugin`

Language Server/Daemon mode:
+ Be more consistent about how return types in methods (of files that aren't open) are inferred.

Bug fixes:
+ Fix a bug parsing the CLI option `--target-php-version major.minor` (Phan will now correctly set the `target_php_version` config setting)
+ Fix type inferences of `$x['offset'] = expr` in a branch, when outside of that branch. (#2241)

15 Dec 2018, Phan 1.1.8
-----------------------

New features(Analysis):
+ Infer more accurate types for return values/expected arguments of methods of template classes.
+ Support template types in magic methods and properties. (#776, related to #497)
+ Emit `PhanUndeclaredMagicConstant` when using a magic constant in a scope that doesn't make sense.
  Infer more accurate literal strings for some magic constants.

Bug fixes:
+ Fix a crash when an empty scalar value was passed to a function with variadic arguments (#2232)

08 Dec 2018, Phan 1.1.7
-----------------------

Maintenance:
+ Improve checks for empty/invalid FQSENs.
  Also, replace `PhanTypeExpectedObjectOrClassNameInvalidName` with `PhanEmptyFQSENInClasslike` or `PhanInvalidFQSENInClasslike`.

Bug fixes:
+ Fix uncaught crash on startup analyzing `class OCI-Lob` from oci8 (#2222)

08 Dec 2018, Phan 1.1.6
-----------------------

New features(Analysis):
+ Add suggestions to `PhanUndeclaredFunction` for functions in other namespaces
  and similarly named functions in the same namespace.
+ Add issue types `PhanInvalidFQSENInCallable` and `PhanInvalidFQSENInClasslike`
+ Properly analyze closures generated by `Closure::fromCallable()` on a method.
+ Emit `PhanDeprecatedCaseInsensitiveDefine` when define is used to create case-insensitive constants (#2213)

Maintenance:
+ Increase the default of the config setting `suggestion_check_limit` from 50 to 1000.
+ Shorten help messages for `phan --init` (#2162)

Plugins:
+ Add a prototype tool `tool/dump_markdown_preview`,
  which can be used to preview what description text Phan parses from a doc comment
  (similar to the language server's hover text)

Bug fixes:
+ Infer more accurate types after asserting `!empty($x)`
+ Fix a crash seen when analyzing anonymous class with 0 args
  when checking if PhanInfiniteRecursion should be emitted (#2206)
+ Fix a bug causing Phan to fail to warn about nullable phpdoc types
  replacing non-nullable param/return types in the real signature.
+ Infer the correct type for the result of the unary `+` operator.
  Improve inferences when `+`/`-` operators are used on string literals.
+ Fix name inferred for global constants `define()`d within a namespace (#2207).
  This now properly treats the constant name as being fully qualified.
+ Don't emit PhanParamSignatureRealMismatchReturnType for a return type of `T` replacing `?T`,
  or for `array` replacing `iterable` (#2211)

29 Nov 2018, Phan 1.1.5
-----------------------

Language Server:
+ Fix a crash in the Language Server when pcntl is not installed or enabled (e.g. on Windows) (#2186)

27 Nov 2018, Phan 1.1.4
-----------------------

New features(Analysis):
+ Preserve original descendent object types after type assertions, when original object types are all subtypes
  (e.g. infer `SubClass` for `$x = rand(0,1) ? new SubClass() : false; if ($x instanceof BaseClass) { ... }`)

Maintenance:
+ Emit `UnusedPluginSuppression` on `@phan-suppress-next-line` and `@phan-file-suppress`
  on the same line as the comment declaring the suppression. (#2167, #1731)
+ Don't emit `PhanInvalidCommentForDeclarationType` (or attempt to parse) unknown tags that have known tags as prefixes  (#2156)
  (e.g. `@param-some-unknown-tag`)

Bug fixes:
+ Fix a crash when analyzing a nullable parameter of type `self` in traits (#2163)
+ Properly parse closures/generic arrays/array shapes when inner types also contain commas (#2141)
+ Support matching parentheses inside closure params, recursively. (e.g. `Closure(int[],Closure(int):bool):int[]`)
+ Don't warn about properties being read-only when they might be modified by reference (#1729)

20 Nov 2018, Phan 1.1.3
-----------------------

New features(CLI):
+ Warn when calling method on union types that are definitely partially invalid. (#1885)
  New config setting: `--strict-method-checking` (enabled as part of `--strict-type-checking`)
  New issue type: `PhanPossiblyNonClassMethodCall`
+ Add a prototype tool `tool/phoogle`, which can be used to search for function/method signatures in user-declared and internal functions/methods.
  E.g. to look for functions that return a string, given a string and an array:
  `/path/phan/tool/phoogle 'string -> array -> string`

New features(Analysis):
+ Add a heuristic check to detect potential infinite recursion in a functionlike calling itself (i.e. stack overflows)
  New issue types: `PhanInfiniteRecursion`
+ Infer literal integer values from expressions such as `2 | 1`, `2 + 2`, etc.
+ Infer more accurate array shapes for `preg_match_all` (based on existing inferences for `preg_match`)
+ Make Phan infer union types of variables from switch statements on variables (#1291)
  (including literal int and string types)
+ Analyze simple assertions on `get_class($var)` of various forms (#1977)
  Examples:
  - `assert(get_class($x) === 'someClass')`
  - `if (get_class($x) === someClass::class)`
  - `switch (get_class($x)) {case someClass::class: ...}`
+ Warn about invalid/possibly invalid callables in function calls.
  New issue types: `PhanTypeInvalidCallable`, `PhanTypePossiblyInvalidCallable` (the latter check requires `--strict-method-checking`)
+ Reduce false positives for a few functions (such as `substr`) in strict mode.
+ Make Phan infer that variables are not null/false from various comparison expressions, e.g. `assert($x > 0);`
+ Detect invalid arguments to `++`/`--` operators (#680).
  Improve the analysis of the side effects of `++`/`--` operators.
  New issue type: `PhanTypeInvalidUnaryOperandIncOrDec`

Plugins:
+ Add `BeforeAnalyzeCapability`, which will be executed once before starting the analysis phase. (#2086)

Bug fixes:
+ Fix false positives analyzing `define()` (#2128)
+ Support declaring instance properties as the union type `static` (#2145)
  New issue types: `PhanStaticPropIsStaticType`
+ Fix a crash seen when Phan attempted to emit `PhanTypeArrayOperator` for certain operations (#2153)

05 Nov 2018, Phan 1.1.2
-----------------------

New features(CLI):
+ Make `phan --progress-bar` fit within narrower console widths. (#2096)
  (Make the old width into the new **maximum** width)
  Additionally, use a gradient of shades for the progress bar.

New features(Analysis):
+ Warn when attempting to read from a write-only real/magic property (or vice-versa) (#595)

  New issue types: `PhanAccessReadOnlyProperty`, `PhanAccessReadOnlyMagicProperty`, `PhanAccessWriteOnlyProperty`, `PhanAccessWriteOnlyMagicProperty`

  New annotations: `@phan-read-only` and `@phan-write-only` (on its own line) in the doc comment of a real property.
+ Warn about use statements that are redundant. (#2048)

  New issue types: `PhanUseConstantNoEffect`, `PhanUseFunctionNoEffect`, `PhanUseNormalNamespacedNoEffect`, `PhanUseNormalNoEffect`

  By default, this will only warn about use statements made from the global namespace, of elements also in the global namespace.
  To also warn about redundant **namespaced** uses of classes/namespaces (e.g. `namespace Foo; use Foo\MyClass;`), enable `warn_about_redundant_use_namespaced_class`
+ Warn when using a trait as a real param/return type of a method-like (#2007)
  New issue types: `PhanTypeInvalidTraitParam`, `PhanTypeInvalidTraitReturn`
+ Improve the polyfill/fallback parser's heredoc and nowdoc lexing (#1537)
+ Properly warn about an undefined variable being passed to `array_shift` (it expects an array but undefined is converted to null) (related to fix for #2100)
+ Stop adding generic int/string to the type of a class property when the doc comment mentions only literal int/string values (#2102)
  (e.g. `@var 1|2`)
+ Improve line number of warning about extra comma in arrays (i.e. empty array elements). (#2066)
+ Properly parse [flexible heredoc/nowdoc syntaxes](https://wiki.php.net/rfc/flexible_heredoc_nowdoc_syntaxes) that were added in PHP 7.3 (#1537)
+ Warn about more invalid operands of the binary operators `^`,`/`,`&` (#1825)
  Also, fix cases where `PhanTypeArrayOperator` would not be emitted.
  New issue types: `PhanTypeInvalidBitwiseBinaryOperator`, `PhanTypeMismatchBitwiseBinaryOperands`
+ Indicate when warnings about too many arguments are caused only by argument unpacking. (#1324)
  New issue types: `PhanParamTooManyUnpack`, `PhanParamTooManyUnpackInternal`
+ Properly warn about undefined namespaced constants/functions from within a namespace (#2112)
  Phan was failing to warn in some cases.
+ Always infer `int` for `<<` and `>>`
+ Support using dynamic values as the name for a `define()` statement (#2116)

Maintenance:
+ Make issue messages more consistent in their syntax used to describe closures/functions (#1695)
+ Consistently refer to instance properties as `Class->propname` and static properties as `Class::$staticpropname` in issue messages.

Bug fixes:
+ Properly type check `static::someMethodName()`.
  Previously, Phan would fail to infer types for the results of those method calls.
+ Improve handling of `array_shift`. Don't warn when it's used on a global or superglobal (#2100)
+ Infer that `self` and `static` in a trait refer to the methods of that trait. (#2006)

22 Oct 2018, Phan 1.1.1
-----------------------

New features(Analysis):
+ Add `defined at {FILE}:{LINE}` to warnings about property visibility.
+ Warn about missing references (`\n` or `$n`) in the replacement template string of `preg_replace()` (#2047)
+ Make `@suppress` on closures/functions/methods apply more consistently to issues emitted when analyzing the closure/function/method declaration. (#2071)
+ Make `@suppress` on warnings about unparseable doc comments work as expected (e.g. for `PhanInvalidCommentForDeclarationType on a class`) (#1429)
+ Support checking for missing/invalid files in `require`/`include`/`require_once`/`include_once` statements.

  To enable these checks, set `enable_include_path_checks` to `true` in your Phan config.

  New issue types: `PhanRelativePathUsed`, `PhanTypeInvalidEval`, `PhanTypeInvalidRequire`, `PhanInvalidRequireFile`, `PhanMissingRequireFile`

  New config settings: `enable_include_path_checks`, `include_paths`, `warn_about_relative_include_statement`
+ Warn when attempting to unset a property that was declared (i.e. not a dynamic or magic property) (#569)
  New issue type: `PhanTypeObjectUnsetDeclaredProperty`

  - This warning is emitted because declared properties are commonly expected to exist when they are accessed.
+ Warn about iterating over an object that's not a `Traversable` and not `stdClass` (#1115)
  New issue types (for those objects) were added for the following cases:

  1. Has no declared properties (`TypeNoPropertiesForeach`)
  2. Has properties and none are accessible. (`TypeNoAccessiblePropertiesForeach`)
  3. Has properties and some are accessible. (`TypeSuspiciousNonTraversableForeach`)
+ Add `@phan-template` and `@phan-inherits` as aliases for `@template` and `@inherits` (#2063)
+ Warn about passing non-objects to `clone()` (`PhanTypeInvalidCloneNotObject`) (#1798)

Maintenance:
+ Minor performance improvements.
+ Increase the default value of `max_literal_string_type_length` from 50 to 200.
+ Include Phan version in Phan's error handler and exception handler output. (#1639)

Bug fixes:
+ Don't crash when parsing an invalid cast expression. Only the fallback/polyfill parsers were affected.

Language Server/Daemon mode:
+ Fix bugs in the language server.

  1. The language server was previously using the non-PCNTL fallback
     implementation unconditionally due to an incorrect default configuration value.
     After this fix, the language server properly uses PCNTL by default
     if PCNTL is available.

     This bug was introduced by PR #1743

  2. Fix a bug causing the language server to eventually run out of memory when PCNTL was disabled.

08 Oct 2018, Phan 1.1.0
-----------------------

Maintenance:
+ Work on making this compatible with `php-ast` 1.0.0dev. (#2038)
  (Phan continues to support php-ast 0.1.5 and newer)

  Remove dead code (such as helper functions and references to constants) that aren't needed when using AST version 50 (which Phan uses).

  Some plugins may be affected if they call these helper methods or use those constants when the shim is used.

Bug fixes:
+ Fix a crash parsing an empty `shell_exec` shorthand string when using the fallback parser
  (i.e. two backticks in a row)
+ Fix a false positive `PhanUnusedVariable` warning about a variable declared prior to a do/while loop (#2026)

02 Oct 2018, Phan 1.0.7
-----------------------

New features(Analysis):
+ Support the `(int|string)[]` syntax of union types (union of multiple types converted to an array) in PHPDoc (#2008)

  e.g. `@param (int|string)[] $paramName`, `@return (int|string)[]`
+ Support spaces after commas in array shapes (#1966)
+ Emit warnings when using non-strings as dynamic method names (e.g. `$o->{$notAString}()`)
  New issue types: `PhanTypeInvalidMethodName`, `PhanTypeInvalidStaticMethodName`, `PhanTypeInvalidCallableMethodName`

Plugins:
+ In HasPHPDocPlugin, use a more compact representation to show what Phan sees from the raw doc comment.
+ In HasPHPDocPlugin, warn about global functions without extractable PHPDoc summaries.

  New issue types: `PhanPluginNoCommentOnFunction`, `PhanPluginDescriptionlessCommentOnFunction`
+ In HasPHPDocPlugin, warn about methods without extractable PHPDoc summaries.

  New issue types: `PhanPluginNoCommentOn*Method`, `PhanPluginDescriptionlessCommentOn*Method`

  These can be suppressed based on the method FQSEN with `plugin_config => [..., 'has_phpdoc_method_ignore_regex' => (a PCRE regex)]`
  (e.g. to suppress issues about tests, or about missing documentation about getters and setters, etc.)

Bug fixes:
+ Fix false positive `PhanUnusedVariable` for variables declared before break/continue that are used after the loop. (#1985)
+ Properly emit `PhanUnusedVariable` for variables where definitions are shadowed by definitions in branches and/or loops. (#2012)
+ Properly emit `PhanUnusedVariable` for variables which are redefined in a 'do while' loop.
+ Be more consistent about emitting `PhanUnusedVariableCaughtException` when exception variable names are reused later on.
+ Fix a crash when parsing `@method` annotations with many parameters (#2019)

25 Sep 2018, Phan 1.0.6
-----------------------

New features(Analysis):
+ Be more consistent about warning about undeclared properties in some edge cases.
  New issue types: `PhanUndeclaredClassProperty`, `PhanUndeclaredClassStaticProperty`

Maintenance:
+ Restore test files in future published releases' **git tags** (#1986)
  (But exclude them from the zip/tar archives published on GitHub Releases)

  - When `--prefer-dist` (the default) is used in composer to download a stable release,
    the test files will not be part of the downloaded files.

Language Server/Daemon mode:
+ Add support for code completion suggestions. (#1706)

  This can be enabled by passing `--language-server-enable-completion`

  This will complete references to the following element types:

  - variable names (using superglobals and local variables that have been declared in the scope)
  - global constants, global functions, and class names.
  - class constants, instance and static properties, and instance and static method names.

  NOTE: If you are completing from the empty string (e.g. immediately after `->` or `::`),
  Phan may interpret the next word token (e.g. on the next line) as the property/constant name/etc. to complete,
  due to the nature of the parser used (The cursor position doesn't affect the parsing logic).

  - Completion requests before tokens that can't be treated that way will not cause that problem.
    (such as `}`, `;`, `)`, the end of the file, etc.)

Bug fixes:
+ Fix various uncaught errors in Phan that occurred when parsing invalid ASTs.
  Instead of crashing, warn about the bug or invalid AST.

  New issue types: `PhanInvalidConstantFQSEN`, `PhanContextNotObjectUsingSelf`, `PhanInvalidTraitUse` (for unparsable trait uses)

21 Sep 2018, Phan 1.0.5
-----------------------

New Features(Analysis)
+ Warn if a PHPDoc annotation for an element(`@param`, `@method`, or `@property*`) is repeated. (#1963)

  New issue types: `PhanCommentDuplicateMagicMethod`, `PhanCommentDuplicateMagicProperty`, `PhanCommentDuplicateParam`
+ Add basic support for `extract()` (#1978)
+ Improve line numbers for warnings about `@param` and `@return` annotations (#1369)

Maintenance:
+ Make `ext-ast` a suggested composer dependency instead of a required composer dependency (#1981)

  `--use-fallback-parser` allows Phan to analyze files even when php-ast is not installed or enabled.
+ Remove test files from future published releases (#1982)

Plugins:
+ Properly warn about code after `break` and `continue` in `UnreachableCodePlugin`.
  Previously, Phan only warned about code after `throw` and `return`.

Bug fixes:
+ Don't infer bad types for variables when analyzing `array_push` using expressions containing those variables. (#1955)

  (also fixes other `array_*` functions taking references)
+ Fix false negatives in PHP5 backwards compatibility heuristic checks (#1939)
+ Fix false positive `PhanUnanalyzableInheritance` for a method inherited from a trait (which itself uses trait) (#1968)
+ Fix an uncaught `RuntimeException` when type checking an array that was roughly 12 or more levels deep (#1962)
+ Improve checks of the return type of magic methods against methods inherited from ancestor classes (#1975)

  Don't emit a false positive `PhanParamSignaturePHPDocMismatchReturnType`

Language Server/Daemon mode:
+ Fix an uncaught exception when extracting a URL with an unexpected scheme (not `file:/...`) (#1960)
+ Fix false positive `PhanUnreferencedUseNormal` issues seen when the daemon was running without pcntl (#1860)

10 Sep 2018, Phan 1.0.4
-----------------------

Plugins:
+ Fix a crash in `DuplicateExpressionPlugin`.
+ Add `HasPHPDocPlugin`, which checks if an element (class or property) has a PHPDoc comment,
  and that Phan can extract a plaintext summary/description from that comment.

Language Server/Daemon mode:
+ Support generating a hover description for variables.

  - For union types with a single non-nullable class/interface type, the hover text include the full summary description of that class-like.
  - For non-empty union types, this will just show the raw union type (e.g. `string|false`)
+ Improve extraction of summaries of elements (e.g. hover description)

  - Support using `@return` as a summary for function-likes.
  - Parse the lines after `@var` tag (before subsequent tags)
    as an additional part of the summary for constants/properties.

Maintenance:
+ Update Phar file to contain missing LICENSEs (#1950)
+ Add more documentation to Phan's code.

07 Sep 2018, Phan 1.0.3
-----------------------

Bug fixes
+ Fix bugs in analysis of assignments within conditionals (#1937)
+ Fix a crash analyzing comparison with variable assignment expression (#1940)
  (e.g. `if (1 + 1 > ($var = 1))`)

Plugins:
+ Update `SleepCheckerPlugin` to warn about properties that aren't returned in `__sleep()`
  that don't have a doc comment annotation of `@phan-transient` or `@transient`.
  (This is not an officially specified annotation)

  New issue type: `SleepCheckerPropertyMissingTransient`

  New setting: `$config['plugin_config']['sleep_transient_warning_blacklist_regex']`
  can be used to prevent Phan from warning about certain properties missing `@phan-transient`

06 Sep 2018, Phan 1.0.2
-----------------------

New features(Analysis)
+ Allow spaces on either side of `|` in union types
  (e.g. `@param array | ArrayAccess $x`)
+ Warn about array destructuring assignments from non-arrays (#1818)
  (E.g. `[$x] = 2`)

  New issue type: `PhanTypeInvalidExpressionArrayDestructuring`
+ Infer the number of groups for $matches in `preg_match()`

  Named subpatterns, non-capturing patterns, and regular expression options are not supported yet.
  Phan will just infer a more generic type such as `string[]` (depending on the bit flags).
+ Warn about ambiguous uses of `Closure():void` in phpdoc.
  Also, make that syntax count as a reference to `use Closure;` in that namespace.
+ Track the line number of magic method and magic properties (Instead of reporting the line number of the class).

Bug fixes
+ Fix a crash seen when using a temporary expression in a write context. (#1915)

  New issue type: `PhanInvalidWriteToTemporaryExpression`
+ Fix a crash seen with --use-fallback-parser with an invalid expression after `new`
+ Properly infer that closures have a class name of `Closure` for some issue types.
  (e.g. `call_user_func([function() {}, 'invalidMethod'])`)
+ Fix a bug analyzing nested assignment in conditionals (#1919)
+ Don't include impossible types when analyzing assertions such as `is_string($var)` (#1932)

26 Aug 2018, Phan 1.0.1
-----------------------

New features(CLI,Configs)
+ Support setting a `target_php_version` of PHP 7.3 in the config file or through `--target-php-version`.
+ Assume that `__construct`, `__destruct`, `__set`, `__get`, `__unset`, `__clone`, and `__wakeup` have return types of void if unspecified.

New features(Analysis)
+ Add function signatures for functions added/modified in PHP 7.3. (#1537)
+ Improve the line number for warnings about unextractable `@property*` annotations.
+ Make Phan aware that `$x` is not false inside of loops such as `while ($x = dynamic_value()) {...}` (#1646)
+ Improve inferred types of `$x` in complex equality/inequality checks such as `if (($x = dynamic_value()) !== false) {...}`
+ Make `!is_numeric` assertions remove `int` and `float` from the union type of an expression. (#1895)
+ Preserve any matching original types in scalar type assertions (#1896)
  (e.g. a variable `$x` of type `?int|?MyClass` will have type `int` after `assert(is_numeric($x))`)

Maintenance:
+ Add/modify various function, methods, and property type signatures.

Plugins:
+ Add `UnknownElementTypePlugin` to warn about functions/methods
  that have param/return types that Phan can't infer anything about.
  (it can still infer some things in non-quick mode about parameters)

  New issue types: `PhanPluginUnknownMethodReturnType`, `PhanPluginUnknownClosureReturnType`, `PhanPluginUnknownFunctionReturnType`, `PhanPluginUnknownPropertyType`
+ Add `DuplicateExpressionPlugin` to warn about duplicated expressions such as:
  - `X == X`, `X || X`, and many other binary operators (for operators where it is likely to be a bug)
  - `X ? X : Y` (can often simplify to `X ?: Y`)
  - `isset(X) ? X : Y` (can simplify to `??` in PHP 7)

  New issue types: `PhanPluginDuplicateExpressionBinaryOp`, `PhanPluginDuplicateConditionalTernaryOperation`, `PhanPluginDuplicateConditionalNullCoalescing`
+ Improve types inferred for `$matches` for PregRegexCheckerPlugin.

Bug fixes:
+ Properly handle `CompileError` (that are not the subclass `ParseError`). CompileError was added in PHP 7.3.
  (Phan now logs these the same way it would log other syntax errors, instead of treating this like an unexpected Error.)
+ Make sure that private methods that are generators, that are inherited from a trait, aren't treated like a `void`.
+ Fix a crash analyzing a dynamic call to a static method, which occurred when dead code detection or reference tracking was enabled. (#1889)
+ Don't accidentally emit false positive issues about operands of binary operators in certain contexts. (#1898)

12 Aug 2018, Phan 1.0.0
-----------------------

The Phan 1.0.0 release supports analysis of php 7.0-7.2, and can be executed with php 7.0+.
This release replaces the previous 0.12.x releases.
Because Phan uses PHP's Reflection APIs, it's recommended to use the same PHP minor version for analyzing the code as would be used to run the code.
(For the small number of function/method signatures, etc., that were added or changed in each minor release of PHP.)

Plugins:
+ Plugins: Remove V1 plugins (and V1 plugin examples), as well as legacy plugin capabilities. (#249)
  Third party plugin authors must use V2 of the plugin system.

  Removed capabilities:

  - `AnalyzeNodeCapability`, `LegacyAnalyzeNodeCapability`, `LegacyPostAnalyzeNodeCapability` (use `PostAnalyzeNodeCapability` instead)
  - `LegacyPreAnalyzeNodeCapability` (use `PreAnalyzeNodeCapability` instead)
+ API: Remove various methods that were deprecated. (#249)
  Any plugins using those methods will need to be updated.
  (e.g. `Config::getValue('config_value')` must be used instead of `Config::get()->config_value`)
+ Config: Remove `progress_bar_sample_rate` (#249)
  (`progress_bar_sample_interval` must be used instead if you want the progress bar to be faster or slower)
+ Maintenance: Immediately report the exception and exit if any plugins threw an uncaught `Throwable` during initialization.
  (E.g. this results in a better error message when a third party plugin requires PHP 7.1 syntax but PHP 7.0 is used to run Phan)

21 Jul 2018, Phan 0.12.15
-------------------------

New features(Analysis)
+ Make Phan's unused variable detection also treat exception variables as variable definitions,
  and warn if the caught exception is unused. (#1810)
  New issue types: `PhanUnusedVariableCaughtException`
+ Be more aggressive about inferring that a method has a void return type, when it is safe to do so
+ Emit `PhanInvalidConstantExpression` in some places where PHP would emit `"Constant expression contains invalid operations"`

  Phan will replace the default parameter type (or constant type) with `mixed` for constants and class constants.

  Previously, this could cause Phan to crash, especially with `--use-fallback-parser` on invalid ASTs.
+ Improve analysis of arguments passed to `implode()`

New features(CLI)
+ Add `--daemonize-tcp-host` CLI option for specifying the hostname for daemon mode (#1868).
  The default will remain `127.0.0.1` when not specified.
  It can be overridden to values such as `0.0.0.0` (publicly accessible, e.g. for usage with Docker)

Language Server/Daemon mode:
+ Implement support for hover requests in the Language Server (#1738)

  This will show a preview of the element definition (showing signature types instead of PHPDoc types)
  along with the snippet of the element description from the doc comment.

  Clients that use this should pass in the CLI option `--language-server-enable-hover` when starting the language server.

  - Note that this implementation assumes that clients sanitize the mix of markdown and HTML before rendering it.
  - Note that this may slow down some language server clients if they pause while waiting for the hover request to finish.

Maintenance:
+ Add a workaround for around a notice in PHP 7.3alpha4  (that Phan treats as fatal) (#1870)

Bug fixes:
+ Fix a bug in checking if nullable versions of specialized type were compatible with other nullable types. (#1839, #1852)
  Phan now correctly allows the following type casts:

  - `?1`               can cast to `?int`
  - `?'a string'`      can cast to `?string`
  - `?Closure(T1):T2`  can cast to `?Closure`
  - `?callable(T1):T2` can cast to `?callable`,
+ Make `exclude_file_list` work more consistently on Windows.

08 Jul 2018, Phan 0.12.14
-------------------------

New features(CLI, Configs)
+ Add `warn_about_undocumented_throw_statements` and `exception_classes_with_optional_throws_phpdoc` config. (#90)

  If `warn_about_undocumented_throw_statements` is true, Phan will warn about uncaught throw statements that aren't documented in the function's PHPDoc.
  (excluding classes listed in `exception_classes_with_optional_throws_phpdoc` and their subclasses)
  This does not yet check function and method calls within the checked function that may themselves throw.

  Add `warn_about_undocumented_exceptions_thrown_by_invoked_functions`.
  If enabled (and `warn_about_undocumented_throw_statements` is enabled),
  Phan will warn about function/closure/method invocations that have `@throws`
  that aren't caught or documented in the invoking method.
  New issue types: `PhanThrowTypeAbsent`, `PhanThrowTypeAbsentForCall`,
  `PhanThrowTypeMismatch`, `PhanThrowTypeMismatchForCall`

  Add `exception_classes_with_optional_throws_phpdoc` config.
  Phan will not warn about lack of documentation of `@throws` for any of the configured classes or their subclasses.
  The default is the empty array (Don't suppress any warnings.)
  (E.g. Phan suppresses `['RuntimeException', 'AssertionError', 'TypeError']` for self-analysis)

New Features (Analysis):
+ Warn when string literals refer to invalid class names (E.g. `$myClass::SOME_CONSTANT`). (#1794)
  New issue types: `PhanTypeExpectedObjectOrClassNameInvalidName` (emitted if the name can't be used as a class)
  This will also emit `PhanUndeclaredClass` if the class name could not be found.
+ Make Phan aware that `$this` doesn't exist in a static closure (#768)

Language Server/Daemon mode:
+ Fix another rare bug that can cause crashes in the polyfill/fallback parser when parsing invalid or incomplete ASTs.
+ Add a `--language-server-hide-category` setting to hide the issue category from diagnostic messages.
+ Remove the numeric diagnostic code from the language server diagnostics (a.k.a. issues).
  (Certain language clients such as LanguageClient-neovim would render that the code in the quickfix menu, wasting space)
+ Support "go to definition" for union types within all code comment types  (#1704)
  (e.g. can go to definition in `// some annotation or comment mentioning MyType`)

New features(Analysis)
+ Support analysis of [`list()` reference assignment](https://wiki.php.net/rfc/list_reference_assignment) for php 7.3 (which is still in alpha). (#1537)
+ Warn about invalid operands of the unary operators `+`, `-`, and `~`
  New issue types: `PhanTypeInvalidUnaryOperandNumeric` and `PhanTypeInvalidUnaryOperandBitwiseNot` (#680)

Bug fixes:
+ Fix a bug causing Phan to infer extra wrong types (`ancestorClass[][]`) for `@return className[]` (#1822)
+ Start warning about assignment operations (e.g. `+=`) when the modified variable isn't referenced later in the function.
+ Make exceptions in `catch{}` always include the type `Throwable` even if the declared type doesn't. (#336)

16 Jun 2018, Phan 0.12.13
-------------------------

New features(Analysis)
+ Support integer literals both in PHPDoc and in Phan's type system. (E.g. `@return -1|string`)
  Include integer values in issue messages if the values are known.
+ Support string literals both in PHPDoc and in Phan's type system. (E.g. `@return 'example\n'`)
  Phan can now infer possible variable values for dynamic function/method calls, etc.

  Note: By default, Phan does not store representations of strings longer than 50 characters. This can be increased with the `'max_literal_string_type_length'` config.

  Supported escape codes: `\\`, `\'`, `\r`, `\n`, `\t`, and hexadecimal (`\xXX`).
+ Improve inferred types of unary operators.
+ Warn about using `void`/`iterable`/`object` in use statements based on `target_php_version`. (#449)
  New issue types: `PhanCompatibleUseVoidPHP70`, `PhanCompatibleUseObjectPHP71`, `PhanCompatibleUseObjectPHP71`
+ Warn about making overrides of inherited property and constants less visible (#788)
  New issue types: `PhanPropertyAccessSignatureMismatch`, `PhanPropertyAccessSignatureMismatchInternal`,
  `PhanConstantAccessSignatureMismatch`, `PhanConstantAccessSignatureMismatchInternal`.
+ Warn about making static properties into non-static properties (and vice-versa) (#615)
  New issue types: `PhanAccessNonStaticToStaticProperty`, `PhanAccessStaticToNonStaticProperty`
+ Warn about inheriting from a class/trait/interface that has multiple possible definitions (#773)
  New issue types: `PhanRedefinedExtendedClass`, `PhanRedefinedUsedTrait`, `PhanRedefinedInheritedInterface`
+ Infer more accurate types for the side effects of assignment operators (i.e. `+=`, `.=`, etc) and other binary operations. (#1775)
+ Warn about invalid arguments to binary operators or assignment operators.
  New issue types: `PhanTypeInvalidLeftOperandOfAdd`,  `PhanTypeInvalidLeftOperandOfNumericOp`,
                   `PhanTypeInvalidRightOperandOfAdd`, `PhanTypeInvalidRightOperandOfNumericOp`
+ Warn about using negative string offsets and multiple catch exceptions in PHP 7.0 (if `target_php_version` is less than `'7.1'`). (#1771, #1778)
  New issue types: `PhanCompatibleMultiExceptionCatchPHP70`, `PhanCompatibleNegativeStringOffset`.

Maintenance:
+ Update signature map with more accurate signatures (#1761)
+ Upgrade tolerant-php-parser, making the polyfill/fallback able to parse PHP 7.1's multi exception catch.

Bug fixes:
+ Don't add more generic types to properties with more specific PHPDoc types (#1783).
  For example, don't add `array` to a property declared with PHPDoc type `/** @var string[] */`
+ Fix uncaught `AssertionError` when `parent` is used in PHPDoc (#1758)
+ Fix various bugs that can cause crashes in the polyfill/fallback parser when parsing invalid or incomplete ASTs.
+ Fix unparsable/invalid function signature entries of rarely used functions
+ Warn about undefined variables on the left-hand side of assignment operations (e.g. `$x .= 'string'`) (#1613)

08 Jun 2018, Phan 0.12.12
-------------------------

Maintenance:
+ Increase the severity of some issues to critical
  (if they are likely to cause runtime Errors in the latest PHP version).

Bug fixes:
+ Allow suppressing `PhanTypeInvalidThrows*` with doc comment suppressions
  in the phpdoc of a function/method/closure.
+ Fix crashes when fork pool is used and some issue types are emitted (#1754)
+ Catch uncaught exception for PhanContextNotObject when calling `instanceof self` outside a class scope (#1754)

30 May 2018, Phan 0.12.11
-------------------------

Language Server/Daemon mode:
+ Make the language server work more reliably when `pcntl` is unavailable. (E.g. on Windows) (#1739)
+ By default, allow the language server and daemon mode to start with the fallback even if `pcntl` is unavailable.
  (`--language-server-require-pcntl` can be used to make the language server refuse to start without `pcntl`)

Bug fixes:
+ Don't crash if `ext-tokenizer` isn't installed (#1747)
+ Fix invalid output of `tool/make_stubs` for APCu (#1745)

27 May 2018, Phan 0.12.10
-------------------------

New features(CLI, Configs)
+ Add CLI flag `--unused-variable-detection`.
+ Add config setting `unused_variable_detection` (disabled by default).
  Unused variable detection can be enabled by `--unused-variable-detection`, `--dead-code-detection`, or the config.

New features(Analysis):
+ Add built-in support for unused variable detection. (#345)
  Currently, this is limited to analyzing inside of functions, methods, and closures.
  This has some minor false positives with loops and conditional branches.

  Warnings about unused parameters can be suppressed by adding `@phan-unused-param` on the same line as `@param`,
  e.g. `@param MyClass $x @phan-unused-param`.
  (as well as via standard issue suppression methods.)

  The built in unused variable detection support will currently not warn about any of the following issue types, to reduce false positives.

  - Variables beginning with `$unused` or `$raii` (case-insensitive)
  - `$_` (the exact variable name)
  - Superglobals, used globals (`global $myGlobal;`), and static variables within function scopes.
  - Any references, globals, or static variables in a function scope.

  New Issue types:
  - `PhanUnusedVariable`,
  - `PhanUnusedVariableValueOfForeachWithKey`, (has a high false positive rate)
  - `PhanUnusedPublicMethodParameter`, `PhanUnusedPublicFinalMethodParameter`,
  - `PhanUnusedProtectedMethodParameter`, `PhanUnusedProtectedFinalMethodParameter`,
  - `PhanUnusedPrivateMethodParameter`, `PhanUnusedProtectedFinalMethodParameter`,
  - `PhanUnusedClosureUseVariable`, `PhanUnusedClosureParameter`,
  - `PhanUnusedGlobalFunctionParameter`

  This is similar to the third party plugin `PhanUnusedVariable`.
  The built-in support has the following changes:

  - Emits fewer/different false positives (e.g. when analyzing loops), but also detects fewer potential issues.
  - Reimplemented using visitors extensively (Similar to the code for `BlockAnalysisVisitor`)
  - Uses a different data structure from `PhanUnusedVariable`.
    This represents all definitions of a variable, instead of just the most recent one.
    This approximately tracks the full graph of definitions and uses of variables within a function body.
    (This allows warning about all unused definitions, or about definitions that are hidden by subsequent definitions)
  - Integration: This is planned to be integrated with other features of Phan, e.g. "Go to Definition" for variables. (Planned for #1211 and #1705)

Bug fixes:
+ Minor improvements to `UnusedSuppressionPlugin`

Misc:
+ Support  `composer.json`'s `vendor-dir` for `phan --init`

22 May 2018, Phan 0.12.9
------------------------

New features(CLI, Configs):
+ Add CLI flag `--language-server-enable-go-to-definition`. See the section "Language Server/Daemon mode".
+ Add Config setting `disable_line_based_suppression` to disable line-based suppression from internal comments. See the section "New Features"
+ Add Config setting `disable_file_based_suppression` to disable file-based issue suppressions.

New features(Analysis):
+ Make `@suppress`, `@phan-suppress`, `@phan-file-suppress` accept a comma separated issue list of issue types to suppress. (#1715)
  Spaces aren't allowed before the commas.
+ Implement `@phan-suppress-current-line` and `@phan-suppress-next-line` to suppress issues on the current or next line.

  These can occur within any comment or doc comment (i.e. the comment types for `/*`, `//`, and `/**`)

  These suppressions accept a comma separated list of issue type names.
  Commas must be immediately after the previous issue type.

  Note: Phan currently does not support inline comments anywhere else.
  Phan also does not associate these inline comments with any information about the current scope.
  This suppression is based on tokenizing the PHP file and determining the line based on that comment line.

  Examples:

  ```php
  // @phan-suppress-next-line PhanUndeclaredVariable, PhanUndeclaredFunction optional reason goes here
  $result = call_undefined_function() + $undefined_variable;

  $closure();  /* @phan-suppress-current-line PhanParamTooFew optional reason for suppression */

  /**
   * This can also be used within doc comments:

   * @phan-suppress-next-line PhanInvalidCommentForDeclarationType optional reason for suppression
   * @property int $x
   */
  function my_example() {
  }
  ```

  `PhanUnusedSuppressionPlugin` is capable of detecting if line-based suppressions are unused.
+ Allow using `@phan-file-suppress` as a regular comment anywhere within a file (`//`, `/*`, or `/**` comments).
  Previously, `@phan-file-suppress` could only be used inside the doc comment of an element.

  `@phan-file-suppress` in no-op string literals will be deprecated in a future Phan release.
+ Emit class name suggestions for undeclared types in param, property, return type, and thrown type declarations. (#1689)

  Affects `PhanUndeclaredTypeParameter`, `PhanUndeclaredTypeProperty`, `PhanUndeclaredTypeReturnType`,
  `PhanUndeclaredTypeThrowsType`, and `PhanInvalidThrowsIs*`
+ Add `pretend_newer_core_methods_exist` config setting.
  If this is set to true (the default),
  and `target_php_version` is newer than the version used to run Phan,
  Phan will act as though functions added in newer PHP versions exist.

  Note: Currently only affects `Closure::fromCallable()`, which was added in PHP 7.1.
  This setting will affect more functions and methods in the future.

Language Server/Daemon mode:
+ Support "Go to definition" for properties, classes, global/class constants, and methods/global functions (Issue #1483)
  (Must pass the CLI option `--language-server-enable-go-to-definition` when starting the server to enable this)
+ Support "Go to type definition" for variables, properties, classes, and methods/global functions (Issue #1702)
  (Must pass the CLI option `--language-server-enable-go-to-definition` when starting the server to enable this)
  Note that constants can't have object types in PHP, so there's no implementation of "Go To Type Definition" for those.

Plugins:
+ Add a new plugin capability `SuppressionCapability`
  that allows users to suppress issues in additional ways. (#1070)
+ Add a new plugin `SleepCheckerPlugin`. (PR #1696)
  Warn about returning non-arrays in sleep,
  as well as about returning array values with invalid property names.

  Issue types: `SleepCheckerInvalidReturnStatement`, `SleepCheckerInvalidPropNameType`, `SleepCheckerInvalidPropName`,
  `SleepCheckerMagicPropName`, and `SleepCheckerDynamicPropName`
+ Make `PhanPregRegexCheckerPlugin` warn about the `/e` modifier on regexes (#1692)

Misc:
+ Add simple integration test for the language server mode.

Bug fixes:
+ Be more consistent about emitting `PhanUndeclaredType*` for invalid types within array shapes.
+ Avoid a crash when the left-hand side of an assignment is invalid. (#1693)
+ Prevent an uncaught `TypeError` when integer variable names (e.g. `${42}`) are used in branches (Issue #1699)

12 May 2018, Phan 0.12.8
------------------------

Bug fixes
+ Fix a crash that occurs when the `iterable<[KeyType,]ValueType>` annotation is used in phpdoc. (#1685)

08 May 2018, Phan 0.12.7
------------------------

New features:
+ For `PhanUndeclaredMethod` and `PhanUndeclaredStaticMethod` issues, suggest visible methods (in the same class) with similar names.
+ For `PhanUndeclaredConstant` issues (for class constants), suggest visible constants (in the same class) with similar names.
+ For `PhanUndeclaredProperty` and `PhanUndeclaredStaticProperty` issues, suggest visible properties (in the same class) with similar names.
+ When suggesting alternatives to undeclared classes,
  also include suggestions for similar class names within the same namespace as the undeclared class.
  (Comparing Levenshtein distance)

Language Server/Daemon mode
+ Make the latest version of `phan_client` include any suggestion alongside the issue message (for daemon mode).
+ Include text from suggestions in Language Server Protocol output

Bug fixes
+ Fix a bug generating variable suggestions when there were multiple similar variable names
  (The suggestions that would show up might not be the best set of suggestions)
+ Fix a crash in the tolerant-php-parser polyfill seen when typing out an echo statement
+ Fix incorrect suggestions to use properties (of the same name) instead of undeclared variables in class scopes.
  (Refer to static properties as `self::$name` and don't suggest inaccessible inherited private properties)
+ Don't suggest obviously invalid alternatives to undeclared classes.
  (E.g. don't suggest traits or interfaces for `new MisspelledClass`, don't suggest interfaces for static method invocations)

06 May 2018, Phan 0.12.6
------------------------

New features(Analysis)
+ Warn about properties that are read but not written to when dead code detection is enabled
  (Similar to existing warnings about properties that are written to but never read)
  New issue types: `PhanReadOnlyPrivateProperty`, `PhanReadOnlyProtectedProperty`, `PhanReadOnlyPublicProperty`
+ When warning about undeclared classes, mention any classes that have the same name (but a different namespace) as suggestions.

  E.g. `test.php:26 PhanUndeclaredClassInstanceof Checking instanceof against undeclared class \MyNS\InvalidArgumentException (Did you mean class \InvalidArgumentException)`
+ When warning about undeclared variables (outside of the global scope), mention any variables that have similar names (based on case-insensitive Levenshtein distance) as suggestions.

  In method scopes: If `$myName` is undeclared, but `$this->myName` is declared (or inherited), `$this->myName` will be one of the suggestions.
+ Warn about string and numeric literals that are no-ops. (E.g. `<?php 'notEchoedStr'; "notEchoed $x"; ?>`)
  New issue types: `PhanNoopStringLiteral`, `PhanNoopEncapsulatedStringLiteral`, `PhanNoopNumericLiteral`.

  Note: This will not warn about Phan's [inline type checks via string literals](https://github.com/phan/phan/wiki/Annotating-Your-Source-Code#inline-type-checks-via-string-literals)
+ When returning an array literal (with known keys) directly,
  make Phan infer the array literal's array shape type instead of a combination of generic array types.
+ Make type casting rules stricter when checking if an array shape can cast to a given generic array type.
  (E.g. `array{a:string,b:int}` can no longer cast to `array<string,int>`, but can cast to `array<string,int>|array<string,string>`).

  E.g. Phan will now warn about `/** @return array<string,int> */ function example() { $result = ['a' => 'x', 'b' => 2]; return $result; }`
+ Warn about invalid expressions/variables encapsulated within double-quoted strings or within heredoc strings.
  New issue type: `TypeSuspiciousStringExpression` (May also emit `TypeConversionFromArray`)

+ Add support for template params in iterable types in phpdoc. (#824)
  Phan supports `iterable<TValue>` and `iterable<TKey, TValue>` syntaxes. (Where TKey and TValue are union types)
  Phan will check that generic arrays and array shapes can cast to iterable template types.
+ Add support for template syntax of Generator types in phpdoc. (#824)
  Supported syntaxes are:

  1. `\Generator<TValue>`
  2. `\Generator<TKey,TValue>`
  3. `\Generator<TKey,TValue,TSend>` (TSend is the expected type of `$x` in `$x = yield;`)
  4. `\Generator<TKey,TValue,TSend,TReturn>` (TReturn is the expected type of `expr` in `return expr`)

  New issue types: `PhanTypeMismatchGeneratorYieldValue`, `PhanTypeMismatchGeneratorYieldKey` (For comparing yield statements against the declared `TValue` and `TKey`)

  Additionally, Phan will use `@return Generator|TValue[]` to analyze the yield statements
  within a function/method body the same way as it would analyze `@return Generator<TValue>`.
  (Analysis outside the method would not change)

+ Add support for template params in Iterator and Traversable types in phpdoc. (#824)
  NOTE: Internal subtypes of those classes (e.g. ArrayObject) are not supported yet.
  Supported syntaxes are:

  1. `Traversable<TValue>`/`Iterator<TValue>`
  2. `Traversable<TKey,TValue>`/`Iterator<TKey,TValue>`

+ Analyze `yield from` statements.

  New issue types: `PhanTypeInvalidYieldFrom` (Emitted when the expression passed to `yield from` is not a Traversable or an array)

  Warnings about the inferred keys/values of `yield from` being invalid reuse `PhanTypeMismatchGeneratorYieldValue` and `PhanTypeMismatchGeneratorYieldKey`
+ Make the union types within the phpdoc template syntax of `iterator`/`Traversable`/`Iterator`/`Generator` affect analysis of the keys/values of `foreach` statements
+ Improve Phan's analysis of array functions modifying arguments by reference, reducing false positives. (#1662)
  Affects `array_shift`/`array_unshift`/`array_push`/`array_pop`/`array_splice`.

Misc
+ Infer that a falsey array is the empty array shape.

Bug Fixes
+ Consistently warn about unreferenced declared properties (i.e. properties that are not magic or dynamically added).
  Previously, Phan would just never warn if the class had a `__get()` method (as a heuristic).

03 Apr 2018, Phan 0.12.5
------------------------

Plugins
+ Add an option `'php_native_syntax_check_max_processes'` to `'plugin_config'` for `InvokePHPNativeSyntaxCheckPlugin`.

Bug Fixes
+ Remove extra whitespace from messages of comment text in `UnextractableAnnotationElementName` (e.g. `"\r"`)
+ Fix bugs in `InvokePHPNativeSyntaxCheckPlugin`

31 Mar 2018, Phan 0.12.4
------------------------

New Features(CLI, Configs)
+ Add a `strict_param_checking` config setting. (And a `--strict-param-checking` CLI flag)
  If this is set to true, then Phan will warn if at least one of the types
  in an argument's union type can't cast to the expected parameter type.
  New issue types: `PhanPartialTypeMismatchArgument`, `PhanPossiblyNullTypeArgument`, and `PhanPossiblyFalseTypeArgument`
  (along with equivalents for internal functions and methods)

  Setting this to true will likely introduce large numbers of warnings.
  Those issue types would need to be suppressed entirely,
  or with `@phan-file-suppress`, or with `@suppress`.
+ Add a `strict_property_checking` config setting. (And a `--strict-property-checking` CLI flag)
  If this is set to true, then Phan will warn if at least one of the types
  in an assignment's union type can't cast to the expected property type.
  New issue types: `PhanPartialTypeMismatchProperty`, `PhanPossiblyNullTypeProperty`, and `PhanPossiblyFalseTypeProperty`

  NOTE: This option does not make Phan check if all possible expressions have a given property, but may do that in the future.
+ Add a `strict_return_checking` config setting. (And a `--strict-return-checking` CLI flag)
  If this is set to true, then Phan will warn if at least one of the types
  in a return statement's union type can't cast to the expected return type.
  New issue types: `PhanPartialTypeMismatchReturn`, `PhanPossiblyNullTypeReturn`, and `PhanPossiblyFalseTypeReturn`

  Setting this to true will likely introduce large numbers of warnings.
  Those issue types would need to be suppressed entirely,
  or with `@phan-file-suppress`, or with `@suppress`.
+ Add a `--strict-type-checking` CLI flag, to enable all of the new strict property/param/return type checks.
+ Add a `guess_unknown_parameter_type_using_default` config,
  which can be enabled to make Phan more aggressively infer the types of undocumented optional parameters
  from the parameter's default value.
  E.g. `function($x = 'val')` would make Phan infer that the function expects $x to have a type of `string`, not `string|mixed`.

Plugins
+ Add a new plugin `InvokePHPNativeSyntaxCheckPlugin` on all analyzed files (but not files excluded from analysis) (#629)
+ Add a new plugin capability `AfterAnalyzeFileCapability` that runs after a given file is analyzed.
  This does not get invoked for files that are excluded from analysis, or for empty files.

New Features(Analysis)
+ Detect unreachable catch statements (#112)
  (Check if an earlier catch statement caught an ancestor of a given catch statement)
+ Support phpdoc3's `scalar` type in phpdoc. (#1589)
  That type is equivalent to `bool|float|int|string`.
+ Improve analysis of return statements with ternary conditionals (e.g. `return $a ?: $b`).
+ Start analyzing negated `instanceof` conditionals such as `assert(!($x instanceof MyClass))`.
+ Infer that the reference parameter's resulting type for `preg_match` is a `string[]`, not `array` (when possible)
  (And that the type is `array{0:string,1:int}[]` when `PREG_OFFSET_CAPTURE` is passed as a flag)
+ Warn in more places when Phan can't extract union types or element identifiers from a doc comment.
  New issue types: `UnextractableAnnotationElementName`, `UnextractableAnnotationSuffix`.
  (E.g. warn about `@param int description` (ideally has param name) and `@return int?` (Phan doesn't parse the `?`, should be `@return ?int`))

Bug Fixes
+ Don't emit false positive `PhanTypeArraySuspiciousNullable`, etc. for complex isset/empty/unset expressions. (#642)
+ Analyze conditionals wrapped by `@(cond)` (e.g. `if (@array_key_exists('key', $array)) {...}`) (#1591)
+ Appending an unknown type to an array shape should update Phan's inferred keys(int) and values(mixed) of an array. (#1560)
+ Make line numbers for arguments more accurate
+ Infer that the result of `|` or `&` on two strings is a string.
+ Fix a crash caused by empty FQSENs for classlike names or function names (#1616)

24 Mar 2018, Phan 0.12.3
------------------------

New Features(CLI, Configs)
+ Add `--polyfill-parse-all-element-doc-comments` for PHP 7.0.
  If you're using the polyfill (e.g. using `--force-polyfill-parser`), this will parse doc comments on class constants in php 7.0.
  (Normally, the polyfill wouldn't include that information, to closely imitate `php-ast`'s behavior)

New Features(Analysis)
+ Infer the type of `[]` as `array{}` (the empty array), not `array`. (#1382)
+ Allow phpdoc `@param` array shapes to contain optional fields. (E.g. `array{requiredKey:int,optionalKey?:string}`) (#1382)
  An array shape is now allowed to cast to another array shape, as long as the required fields are compatible with the target type,
  and any optional fields from the target type are absent in the source type or compatible.
+ In issue messages, represent closures by their signatures instead of as `\closure_{hexdigits}`
+ Emit `PhanTypeArrayUnsetSuspicious` when trying to unset the offset of something that isn't an array or array-like.
+ Add limited support for analyzing `unset` on variables and the first dimension of arrays.
  Unsetting variables does not yet work in conditional branches.
+ Don't emit `PhanTypeInvalidDimOffset` in `isset`/`empty`/`unset`
+ Improve Phan's analysis of loose equality (#1101)
+ Add new issue types `PhanWriteOnlyPublicProperty`, `PhanWriteOnlyProtectedProperty`, and `PhanWriteOnlyPrivateProperty`,
  which will be emitted on properties that are written to but never read from.
  (Requires that dead code detection be enabled)
+ Improve Phan's analysis of switch statements and fix bugs. (#1561)
+ Add `PhanTypeSuspiciousEcho` to warn about suspicious types being passed to echo/print statements.
  This now warns about booleans, arrays, resources, null, non-stringable classes, combinations of those types, etc.
  (`var_export` or JSON encoding usually makes more sense for a boolean/null)
+ Make Phan infer that top-level array keys for expressions such as `if (isset($x['keyName']))` exist and are non-null. (#1514)
+ Make Phan infer that top-level array keys for expressions such as `if (array_key_exists('keyName', $x))` exist. (#1514)
+ Make Phan aware of types after negated of `isset`/`array_key_exists` checks for array shapes (E.g. `if (!array_key_exists('keyName', $x)) { var_export($x['keyName']); }`)
  Note: This will likely fail to warn if the variable is already a mix of generic arrays and array shapes.
+ Make Phan check that types in `@throws` annotations are valid; don't warn about classes in `@throws` being unreferenced. (#1555)
  New issue types: `PhanUndeclaredTypeThrowsType`, `PhanTypeInvalidThrowsNonObject`, `PhanTypeInvalidThrowsNonThrowable`, `PhanTypeInvalidThrowsIsTrait`, `PhanTypeInvalidThrowsIsInterface`

New types:
+ Add `Closure` and `callable` with annotated param types and return to Phan's type system(#1578, #1581).
  This is not a part of the phpdoc2 standard or any other standard.
  These can be used in any phpdoc tags that Phan is aware of,
  to indicate their expected types (`@param`, `@var`, `@return`, etc.)

  Examples:

  - `function(int $x) : ?int {return $x;}` has the type `Closure(int):?int`,
    which can cast to `callable(int):?int`
  - `function(array &$x) {$x[] = 2;}` has the type `Closure(array&):void`
  - `function(int $i = 2, int ...$args) : void {}`
    has the type `Closure(int=,int...):void`

  Note: Complex return types such as `int[]` or `int|false`
  **must** be surrounded by brackets to avoid potential ambiguities.

  - e.g. `Closure(int|array): (int[])`
  - e.g. `Closure(): (int|false)`
  - e.g. `Closure(): (array{key:string})` is not ambiguous,
    but the return type must be surrounded by brackets for now

  Other notes:
  - For now, the inner parameter list of `Closure(...)`
    cannot contain the characters `(` or `)`
    (or `,`, except to separate the arguments)
    Future changes are planned to allow those characters.
  - Phan treats `Closure(T)` as an alias of `Closure(T):void`
  - Placeholder variable names can be part of these types,
    similarly to `@method` (`Closure($unknown,int $count=0):T`
    is equivalent to `Closure(mixed,int):T`

Maintenance
+ Add `--disable-usage-on-error` option to `phan_client` (#1540)
+ Print directory which phan daemon is going to await analysis requests for (#1544)
+ Upgrade the dependency `Microsoft/tolerant-php-parser` to 0.0.10 (includes minor bug fixes)

Bug Fixes
+ Allow phpdoc `@param` array shapes to contain union types (#1382)
+ Remove leading `./` from Phan's relative paths for files (#1548, #1538)
+ Reduce false positives in dead code detection for constants/properties/methods.
+ Don't warn when base classes access protected properties of their subclasses.

02 Mar 2018, Phan 0.12.2
------------------------

New Features(Analysis)

+ Emit `PhanTypeInvalidDimOffsetArrayDestructuring` when an unknown offset value is used in an array destructuring assignment (#1534, #1477)
  (E.g. `foreach ($expr as ['key' => $value])`, `list($k) = [2]`, etc.)

Plugins
+ Add a new plugin capability `PostAnalyzeNodeCapability` (preferred) and `LegacyPostAnalyzeNodeCapability`.
  These capabilities give plugins for post-order analysis access to a list of parent nodes,
  instead of just the last parent node.
  Plugin authors should use these instead of `AnalyzeNodeCapability` and `LegacyAnalyzeNodeCapability`.

  (`parent_node_list` is set as an instance property on the visitor returned by PostAnalyzeNodeCapability
  if the instance property was declared)

Maintenance:
+ Speed up analysis when quick mode isn't used.

Bug Fixes
+ Reduce false positives in `PhanTypeInvalidDimOffset`
+ Don't warn when adding new keys to an array when assigning multiple dimensions at once (#1518)
+ Reduce false positives when a property's type gets inferred as an array shape(#1520)
+ Reduce false positives when adding fields to an array in the global scope.
+ Reduce false positives by converting array shapes to generic arrays before recursively analyzing method/function invocations (#1525)

28 Feb 2018, Phan 0.12.1
------------------------

New Features(Analysis)
+ Emit `PhanTypeInvalidDimOffset` when an unknown offset is fetched from an array shape type. (#1478)

Bug Fixes
+ Fix an "Undefined variable" error when checking for php 7.1/7.0 incompatibilities in return types. (#1511)
  Fix other crashes.

25 Feb 2018, Phan 0.12.0
------------------------

The Phan 0.12.0 release supports analysis of php 7.0-7.2, and can be executed with php 7.0+.
This release replaces the previous releases (The 0.11 releases for php 7.2, the 0.10 releases for php 7.1, and the 0.8 releases for php 7.0)
Because Phan uses Reflection, it's recommended to use the same PHP minor version for analyzing the code as would be used to run the code.
(For the small number of function/method signatures, etc., that were added or changed in each minor release of PHP.)

After upgrading Phan, projects using phan should add a `target_php_version` setting to their `.phan/config.php`.

New Features(CLI, Configs)
+ Add a `target_php_version` config setting, which can be set to `'7.0'`, `'7.1'`, `'7.2'`, or `null`/`'native'`. (#1174)
  This defaults to the same PHP minor version as the PHP binary used to run Phan.
  `target_php_version` can be overridden via the CLI option `--target-php-version {7.0,7.1,7.2,native}`

  NOTE: This setting does not let a PHP 7.0 installation parse PHP 7.1 nullable syntax or PHP 7.1 array destructuring syntax.

  If you are unable to upgrade the PHP version used for analysis to php 7.1, the polyfill parser settings may help
  (See `--force-polyfill-parser` or `--use-fallback-parser`. Those have a few known bugs in edge cases.)
+ Add `--init` CLI flag and CLI options to affect the generated config. (#145)
  (Options: `--init-level=1..5`, `--init-analyze-dir=path/to/src`, `--init-analyze-file=path/to/file.php`, `--init-no-composer`, `--init-overwrite`)

New Features(Analysis)
+ In doc comments, support `@phan-var`, `@phan-param`, `@phan-return`, `@phan-property`, and `@phan-method`. (#1470)
  These annotations will take precedence over `@var`, `@param`, `@return`, `@property`, and `@method`.
+ Support `@phan-suppress` as an alias of `@suppress`.
+ Add a non-standard way to explicitly set var types inline.  (#890)
  `; '@phan-var T $varName'; expression_using($varName);` and
  `; '@phan-var-force T $varName'; expression_using($varName);`

  If Phan sees a string literal containing `@phan-var` as a top-level statement of a statement list, it will immediately set the type of `$varName` to `T` without any type checks.
  (`@phan-var-force T $x` will do the same thing, and will create the variable if it didn't already exist).

  Note: Due to limitations of the `php-ast` parser, Phan isn't able to use inline doc comments, so this is the solution that was used instead.

  Example Usage:

  ```php
  $values = mixed_expression();

  // Note: This annotation must go **after** setting the variable.
  // This has to be a string literal; phan cannot parse inline doc comments.
  '@phan-var array<int,MyClass> $values';

  foreach ($x as $instance) {
      function_expecting_myclass($x);
  }
  ```
+ Add a way to suppress issues for the entire file (including within methods, etc.) (#1190)
  The `@phan-file-suppress` annotation can also be added to phpdoc for classes, etc.
  This feature is recommended for use at the top of the file or on the first class in the file.
  It may or may not affect statements above the suppression.
  This feature may fail to catch certain issues emitted during the parse phase.

  ```php
  <?php
  // Add a suppression for remaining statements in this file.
  '@phan-file-suppress PhanUnreferencedUseNormal (description)';
  use MyNS\MyClass;
  // ...

  /** @SomeUnreadableAnnotation {MyClass} */
  class Example { }
  ```

+ Add `CompatibleNullableTypePHP70`, `CompatibleShortArrayAssignPHP70`, `CompatibleKeyedArrayAssignPHP70`,
  `CompatibleKeyedArrayAssignPHP70`, and `CompatibleIterableTypePHP70`, (#1174, #624, #449)
  which are emitted when the `target_php_version` is less than '7.1'.
+ Add `CompatibleObjectTypePHP71`, which is emitted for the `object` typehint when the `target_php_version`
  is less than 7.2. (#1174, #827)
+ Add `PhanTypeMismatchDimFetchNullable`, which is emitted if the non-null
  version of the dimension type would be a valid index. (#1472)
+ Emit `PhanTypeArraySuspiciousNullable` when accessing fields of a nullable array (now including `?(T[])`, etc.). (#1472)
  (Stop emitting PhanTypeArraySuspicious for `?array`)
+ Add `PhanNoopBinaryOperator` and `PhanNoopUnaryOperator` checks (#1404)
+ Add `PhanCommentParamOutOfOrder` code style check. (#1401)
  This checks that `@param` annotations appear in the same order as the real parameters.
+ Detect unused imports (Does not parse inline doc comments) (#1095)
  Added `PhanUnreferencedUseNormal`, `PhanUnreferencedUseFunction`, `PhanUnreferencedUseConstant`.

  (Note that Phan does not parse inline doc comments, which may cause false positives for `PhanUnreferencedUseNormal`)
+ Add `PhanTypeMismatchArrayDestructuringKey` checks for invalid array key types in list assignments (E.g. `list($x) = ['key' => 'value']` (#1383)

Language Server
+ Support running Language Server and daemon mode on Windows (#819)
  (the `pcntl` dependency is no longer mandatory for running Phan as a server)
  The `--language-server-allow-missing-pcntl` option must be set by the client.

  When this fallback is used, Phan **manually** saves and restores the
  data structures that store information about the project being analyzed.

  This fallback is new and experimental.
+ Make Phan Language Server analyze new files added to a project (Issue #920)
+ Analyze all of the PHP files that are currently opened in the IDE
  according to the language server client,
  instead of just the most recently edited file (Issue #1147)
  (E.g. analyze other files open in tabs or split windows)
+ When closing or deleting a file, clear the issues that were emitted
  for that file.
+ If analysis requests (opening files, editing files, etc)
  are arriving faster than Phan can analyze and generate responses,
  then buffer the file changes (until end of input)
  and then begin to generate analysis results.

  Hopefully, this should reduce the necessity for limiting Phan to
  analyzing only on save.

Bug fixes
+ In files with multiple namespaces, don't use `use` statements from earlier namespaces. (#1096)
+ Fix bugs analyzing code using functions/constants provided by group use statements, in addition to `use function` and `use const` statements.

14 Feb 2018, Phan 0.11.3
------------------------

### Ported from Phan 0.10.5

New Features(CLI, Configs)
+ Add `--allow-polyfill-parser` and `--force-polyfill-parser` options.
  These allow Phan to be run without installing `php-ast`.

  Using the native `php-ast` extension is still recommended.
  The polyfill is slower and has several known bugs.

  Additionally, the way doc comments are parsed by the polyfill is different.
  Doc comments for elements such as closures may be parsed differently from `php-ast`

Maintenance:
+ Fix bugs in the `--use-fallback-parser` mode.
  Upgrade the `tolerant-php-parser` dependency (contains bug fixes and performance improvements)

Bug fixes
+ Fix a bug in `tool/make_stubs` when generating stubs of namespaced global functions.
+ Fix a refactoring bug that caused methods and properties to fail to be inherited (#1456)
+ If `ignore_undeclared_variables_in_global_scope` is true, then analyze `assert()`
  and conditionals in the global scope as if the variable was defined after the check.

11 Feb 2018, Phan 0.11.2
------------------------

### Ported from Phan 0.10.4

New Features(Analysis)

+ Support array key types of `int`, `string`, and `mixed` (i.e. `int|string`) in union types such as `array<int,T>` (#824)

  Check that the array key types match when assigning expected param types, return types, property types, etc.
  By default, an array with a key type of `int` can't cast to an array key type of `string`, or vice versa.
  Mixed union types in keys can cast to/from any key type.

  - To allow casting `array<int,T>` to `array<string,T>`, enable `scalar_array_key_cast` in your `.phan/config.php`.

+ Warn when using the wrong type of array keys offsets to fetch from an array (E.g. `string` key for `array<int,T>`) (Issue #1390)
+ Infer array key types of `int`, `string`, or `int|string` in `foreach` over arrays. (#1300)
  (Phan's type system doesn't support inferring key types for `iterable` or `Traversable` right now)
+ Support **parsing** PHPDoc array shapes
  (E.g. a function expecting `['field' => 'a string']` can document this as `@param array{field:string}` $options)
  For now, this is converted to generic arrays (Equivalent to `string[]`).

  `[[0, ...], new stdClass]` would have type `array{0:int[], 1:string}`

  - The field value types can be any union type.
  - Field keys are currently limited to keys matching the regex `[-_.a-zA-Z0-9\x7f-\xff]+`. (Identifiers, numbers, '-', and '.')
    Escape mechanisms such as backslashes (e.g. "\x20" for " ") may be supported in the future.
+ Add `PhanTypeMismatchUnpackKey` and `PhanTypeMismatchUnpackValue` to analyze array unpacking operator (also known as splat) (#1384)

  Emit `PhanTypeMismatchUnpackKey` when passing iterables/arrays with invalid keys to the unpacking operator (i.e. `...`).

  Emit `PhanTypeMismatchUnpackValue` when passing values that aren't iterables or arrays to the unpacking operator.
  (See https://secure.php.net/manual/en/migration56.new-features.php#migration56.new-features.splat)
+ When determining the union type of an array literal,
  base it on the union types of **all** of the values (and all of the keys) instead of just the first 5 array elements.
+ When determining the union type of the possible value types of an array literal,
  combine the generic types into a union type instead of simplifying the types to `array`.
  In practical terms, this means that `[1,2,'a']` is seen as `array<int,int|string>`,
  which Phan represents as `array<int,int>|array<int,string>`.

  In the previous Phan release, the union type of `[1,2,'a']` would be represented as `int[]|string[]`,
  which is equivalent to `array<mixed,int>|array<mixed,string>`

  Another example: `[$strKey => new MyClass(), $strKey2 => $unknown]` will be represented as
  `array<string,MyClass>|array<string,mixed>`.
  (If Phan can't infer the union type of a key or value, `mixed` gets added to that key or value.)
+ Improve analysis of try/catch/finally blocks (#1408)
  Analyze `catch` blocks with the inferences about the `try` block.
  Analyze a `finally` block with the combined inferences from the `try` and `catch` blocks.
+ Account for side effects of `&&` and `||` operators in expressions, outside of `if`/`assert` statements. (#1415)
  E.g. `$isValid = ($x instanceof MyClass && $x->isValid())` will now consistently check that isValid() exists on MyClass.
+ Improve analysis of expressions within conditionals, such as `if (!($x instanceof MyClass) || $x->method())`
  or `if (!(cond($x) && othercond($x)))`

  (Phan is now aware of the types of the right-hand side of `||` and `&&` in more cases)
+ Add many param and return type signatures for internal functions and methods,
  for params and return types that were previously untyped.
  (Imported from docs.php.net's SVN repo)
+ More precise analysis of the return types of `var_export()`, `print_r()`, and `json_decode()` (#1326, #1327)
+ Improve type narrowing from `iterable` to `\Traversable`/`array` (#1427)
  This change affects `is_array()`/`is_object()` checks and their negations.
+ Fix more edge cases which would cause Phan to fail to infer that properties, constants, or methods are inherited. (PR #1440 for issues #311, #1426, #454)

Plugins
+ Fix bugs in `NonBoolBranchPlugin` and `NonBoolInLogicalArithPlugin` (#1413, #1410)
+ **Make UnionType instances immutable.**
  This will affect plugins that used addType/addUnionType/removeType. withType/withUnionType/withoutType should be used instead.
  To modify the type of elements(properties, method return types, parameters, variables, etc),
  plugin authors should use `Element->setUnionType(plugin_modifier_function(Element->getUnionType()))`.

Language server:
+ Add a CLI option `--language-server-analyze-only-on-save` to prevent the client from sending change notifications. (#1325)
  (Only notify the language server when the user saves a document)
  This significantly reduces CPU usage, but clients won't get notifications about issues immediately.

Bug fixes
+ Warn when attempting to call an instance method on an expression with type string (#1314).
+ Fix a bug in `tool/make_stubs` when generating stubs of global functions.
+ Fix some bugs that occurred when Phan resolved inherited class constants in class elements such as properties. (#537 and #454)
+ Emit an issue when a function/method's parameter defaults refer to an undeclared class constant/global constant.

20 Jan 2018, Phan 0.11.1
------------------------

### Ported from Phan 0.10.3

New Features(CLI, Configs)

+ For `--fallback-parser`: Switch to [tolerant-php-parser](https://github.com/Microsoft/tolerant-php-parser)
  as a dependency of the fallback implementation. (#1125)
  This does a better job of generating PHP AST trees when attempting to parse code with a broader range of syntax errors.
  Keep `PHP-Parser` as a dependency for now for parsing strings.

Maintenance
+ Various performance optimizations, including caching of inferred union types to avoid unnecessary recalculation.
+ Make `phan_client` and the vim snippet in `plugins/vim/phansnippet.vim` more compatible with neovim
+ Upgrade felixfbecker/advanced-json-rpc dependency to ^3.0.0 (#1354)
+ Performance improvements.
  Changed the internal representation of union types to no longer require `spl_object_id` or the polyfill.

Bug Fixes
+ Allow `null` to be passed in where a union type of `mixed` was expected.
+ Don't warn when passing `?T` (PHPDoc or real) where the PHPDoc type was `T|null`. (#609, #1090, #1192, #1337)
  This is useful for expressions used for property assignments, return statements, function calls, etc.
+ Fix a few of Phan's signatures for internal functions and methods.

17 Nov 2017, Phan 0.11.0
------------------------

New Features (Analysis of PHP 7.2)
+ Support analyzing the `object` type hint in real function/method signatures. (#995)
+ Allow widening an overriding method's param types in php 7.2 branch (#1256)
  Phan continues warning about `ParamSignatureRealMismatchHasNoParamType` by default, in case a project needs to work with older php releases.
  Add `'allow_method_param_type_widening' => true` if you wish for Phan to stop emitting that issue category.
+ Miscellaneous function signature changes for analysis of PHP 7.2 codebases (#828)

### Ported from Phan 0.10.2

New Features(Analysis)
+ Enable `simplify_ast` by default.
  The new default value should reduce false positives when analyzing conditions of if statements. (#407, #1066)
+ Support less ambiguous `?(T[])` and `(?T)[]` in phpdoc (#1213)
  Note that `(S|T)[]` is **not** supported yet.
+ Support alternate syntax `array<T>` and `array<Key, T>` in phpdoc (PR #1213)
  Note that Phan ignores the provided value of `Key` completely right now (i.e. same as `T[]`); Key types will be supported in Phan 0.10.3.
+ Speed up Phan analysis on small projects, reduce memory usage (Around 0.15 seconds and 15MB)
  This was done by deferring loading the information about internal classes and functions until that information was needed for analysis.
+ Analyze existence and usage of callables passed to (internal and user-defined) function&methods expecting callable. (#1194)
  Analysis will now warn if the referenced function/method of a callable array/string
  (passed to a function/method expecting a callable param) does not exist.

  This change also reduces false positives in dead code detection (Passing in these callable arrays/strings counts as a reference now)
+ Warn if attempting to read/write to a property or constant when the expression is a non-object. (or not a class name, for static elements) (#1268)
+ Split `PhanUnreferencedClosure` out of `PhanUnreferencedFunction`. (Emitted by `--dead-code-detection`)
+ Split `PhanUnreferencedMethod` into `PhanUnreferencedPublicMethod`, `PhanUnreferencedProtectedMethod`, and `PhanUnreferencedPrivateMethod`.
+ Split errors for class constants out of `PhanUnreferencedConst`:
  Add `PhanUnreferencedPublicClassConst`, `PhanUnreferencedProtectedClassConst`, and `PhanUnreferencedPrivateClassConst`.
  `PhanUnreferencedConst` is now exclusively used for global constants.
+ Analyze uses of `compact()` for undefined variables (#1089)
+ Add `PhanParamSuspiciousOrder` to warn about mixing up variable and constant/literal arguments in calls to built in string/regex functions
  (`explode`, `strpos`, `mb_strpos`, `preg_match`, etc.)
+ Preserve the closure's function signature in the inferred return value of `Closure::bind()`. (#869)
+ Support indicating that a reference parameter's input value is unused by writing `@phan-output-reference` on the same line as an `@param` annotation.
  This indicates that Phan should not warn about the passed in type, and should not preserve the passed in type after the call to the function/method.
  (In other words, Phan will analyze a user-defined reference parameter the same way as it would `$matches` in `preg_match($pattern, $string, $matches)`)
  Example usage: `/** @param string $x @phan-output-reference */ function set_x(&$x) { $x = 'result'; }`
+ Make phan infer unreachability from fatal errors such as `trigger_error($message, E_USER_ERROR);` (#1224)
+ Add new issue types for places where an object would be expected:
  `PhanTypeExpectedObjectPropAccess`, `PhanTypeExpectedObjectPropAccessButGotNull`, `PhanTypeExpectedObjectStaticPropAccess`,
  `PhanTypeExpectedObject`, and `PhanTypeExpectedObjectOrClassName
+ Emit more accurate line numbers for phpdoc comments, when warning about phpdoc in doc comments being invalid. (#1294)
  This gives up and uses the element's line number if the phpdoc ends over 10 lines before the start of the element.
+ Work on allowing union types to be part of template types in doc comments,
  as well as types with template syntax.
  (e.g. `array<int|string>` is now equivalent to `int[]|string[]`,
  and `MyClass<T1|T2,T3|T4>` can now be parsed in doc comments)
+ Disambiguate the nullable parameter in output.
  E.g. an array of nullable integers will now be printed in error messages as `(?int)[]`
  A nullable array of integers will continue to be printed in error messages as `?int[]`, and can be specified in PHPDoc as `?(int[])`.

New Features (CLI, Configs)
+ Improve default update rate of `--progress-bar` (Update it every 0.10 seconds)

Bug Fixes
+ Fixes bugs in `PrintfCheckerPlugin`: Alignment goes before width, and objects with __toString() can cast to %s. (#1225)
+ Reduce false positives in analysis of gotos, blocks containing gotos anywhere may do something other than return or throw. (#1222)
+ Fix a crash when a magic method with a return type has the same name as a real method.
+ Allow methods to have weaker PHPdoc types than the overridden method in `PhanParamSignatureMismatch`. (#1253)
  `PhanParamSignatureRealMismatch*` is unaffected, and will continue working the same way in Phan releases analyzing PHP < 7.2.
+ Stop warning about `PhanParamSignatureMismatch`, etc. for private methods. The private methods don't affect each other. (#1250)
+ Properly parse `?self` as a *nullable* instance of the current class in union types (#1264)
+ Stop erroneously warning about inherited constants being unused in subclasses for dead code detection (#1260)
+ For dead code detection, properly track uses of inherited class elements (methods, properties, classes) as uses of the original definition. (#1108)
  Fix the way that uses of private/protected methods from traits were tracked.
  Also, start warning about a subset of issues from interfaces and abstract classes (e.g. unused interface constants)
+ Properly handle `static::class` as a class name in an array callable, or `static::method_name` in a string callable (#1232)
+ Make `@template` tag for [Generic Types](https://github.com/phan/phan/wiki/Generic-Types) case-sensitive. (#1243)
+ Fix a bug causing Phan to infer an empty union type (which can cast to any type) for arrays with elements of empty union types. (#1296)

Plugins
+ Make DuplicateArrayKeyPlugin start warning about duplicate values of known global constants and class constants. (#1139)
+ Make DuplicateArrayKeyPlugin start warning about case statements with duplicate values (This resolves constant values the same way as array key checks)
+ Support `'plugins' => ['AlwaysReturnPlugin']` as shorthand for full relative path to a bundled plugin such as AlwaysReturnPlugin.php (#1209)

Maintenance
+ Performance improvements: Phan analysis is 13%-22% faster than 0.10.1, with `simplify_ast` enabled.
+ Used PHP_CodeSniffer to automatically make Phan's source directory adhere closely to PSR-1 and PSR-2, making minor changes to many files.
  (e.g. which line each brace goes on, etc.)
+ Stop tracking references to internal (non user-defined) elements (constants, properties, functions, classes, and methods) during dead code detection.
  (Dead code detection now requires an extra 15MB instead of 17MB for self-analysis)

20 Oct 2017, Phan 0.10.1
------------------------

New Features(Analysis)
+ Support `@return $this` in phpdoc for methods and magic methods.
  (but not elsewhere. E.g. `@param $this $varName` is not supported, use `@param static $varName`) (#634)
+ Check if functions/methods passed to `array_map` and `array_filter` are compatible with their arguments.
  Recursively analyze the functions/methods passed to `array_map`/`array_filter` if no types were provided. (unless quick mode is being used)

New Features (CLI, Configs)

+ Add Language Server Protocol support (Experimental) (#821)
  Compatibility: Unix, Linux (depends on php `pcntl` extension).
  This has the same analysis capabilities provided by [daemon mode](https://github.com/phan/phan/wiki/Using-Phan-Daemon-Mode#using-phan_client-from-an-editor).
  Supporting a standard protocol should make it easier to write extensions supporting Phan in various IDEs.
  See https://github.com/Microsoft/language-server-protocol/blob/master/README.md
+ Add config (`autoload_internal_extension_signatures`) to allow users to specify PHP extensions (modules) used by the analyzed project,
  along with stubs for Phan to use (instead of ReflectionFunction, etc) if the PHP binary used to run Phan doesn't have those extensions enabled. (#627)
  Add a script (`tool/make_stubs`) to output the contents of stubs to use for `autoload_internal_extension_signatures` (#627).
+ By default, automatically restart Phan without Xdebug if Xdebug is enabled. (#1161)
  If you wish to analyze a project using Xdebug's functions, set `autoload_internal_extension_signatures`
  (e.g. `['xdebug' => 'vendor/phan/phan/.phan/internal_stubs/xdebug.phan_php']`)
  If you wish to use Xdebug to debug Phan's analysis itself, set and export the environment variable `PHAN_ALLOW_XDEBUG=1`.
+ Improve analysis of return types of `array_pop`, `array_shift`, `current`, `end`, `next`, `prev`, `reset`, `array_map`, `array_filter`, etc.
  See `ArrayReturnTypeOverridePlugin.php.`
  Phan can analyze callables (for `array_map`/`array_filter`) of `Closure` form, as well as strings/2-part arrays that are inlined.
+ Add `--memory-limit` CLI option (e.g. `--memory-limit 500M`). If this option isn't provided, there is no memory limit. (#1148)

Maintenance
+ Document the `--disable-plugins` CLI flag.

Plugins
+ Add a new plugin capability `ReturnTypeOverrideCapability` which can override the return type of functions and methods on a case by case basis.
  (e.g. based on one or more of the argument types or values) (related to #612, #1181)
+ Add a new plugin capability `AnalyzeFunctionCallCapability` which can add logic to analyze calls to a small subset of functions.
  (e.g. based on one or more of the argument types or values) (#1181)
+ Make line numbers more accurate in `DuplicateArrayKeyPlugin`.
+ Add `PregRegexCheckerPlugin` to check for invalid regexes. (uses `AnalyzeFunctionCallCapability`).
  This plugin is able to resolve literals, global constants, and class constants as regexes.
  See [the corresponding section of .phan/plugins/README.md](.phan/plugins/README.md#pregregexcheckerpluginphp)
+ Add `PrintfCheckerPlugin` to check for invalid format strings or incorrect arguments in printf calls. (uses `AnalyzeFunctionCallCapability`)
  This plugin is able to resolve literals, global constants, and class constants as format strings.
  See [the corresponding section of .phan/plugins/README.md](.phan/plugins/README.md#printfcheckerpluginphp)

Bug Fixes
+ Properly check for undeclared classes in arrays within phpdoc `@param`, `@property`, `@method`, `@var`, and `@return` (etc.) types.
  Also, fix a bug in resolving namespaces of generic arrays that are nested 2 or more array levels deep.
+ Fix uncaught TypeError when magic property has the same name as a property. (#1141)
+ Make AlwaysReturnPlugin warn about functions/methods with real nullable return types failing to return a value.
+ Change the behavior of the `-d` flag, make it change the current working directory to the provided directory.
+ Properly set the real param type and return types of internal functions, in rare cases where that exists.
+ Support analyzing the rare case of namespaced internal global functions (e.g. `\ast\parse_code($code, $version)`)
+ Improve analysis of shorthand ternary operator: Remove false/null from cond_expr in `(cond_expr) ?: (false_expr)` (#1186)

24 Sep 2017, Phan 0.10.0
------------------------

New Features(Analysis)
+ Check types of dimensions when using array access syntax (#406, #1093)
  (E.g. for an `array`, check that the array dimension can cast to `int|string`)

New Features (CLI, Configs)
+ Add option `ignore_undeclared_functions_with_known_signatures` which can be set to `false`
  to always warn about global functions Phan has signatures for
  but are unavailable in the current PHP process (and enabled extensions, and the project being analyzed) (#1080)
  The default was/is to not warn, to reduce false positives.
+ Add CLI flag `--use-fallback-parser` (Experimental).  If this flags is provided, then when Phan analyzes a syntactically invalid file,
  it will try again with a parser which tolerates a few types of errors, and analyze the statements that could be parsed.
  Useful in combination with daemon mode.
+ Add `phpdoc_type_mapping` config setting.
  Projects can override this to make Phan ignore or substitute non-standard phpdoc2 types and common typos (#294)
  (E.g. `'phpdoc_type_mapping' => ['the' => '', 'unknown_type' => '', 'number' => 'int|float']`)

Maintenance
+ Increased minimum `ext-ast` version constraint to 0.1.5, switched to AST version 50.
+ Update links to project from github.com/etsy/phan to github.com/phan/phan.
+ Use the native `spl_object_id` function if it is available for the union type implementation.
  This will make phan 10% faster in PHP 7.2.
  (for PHP 7.1, https://github.com/runkit7/runkit_object_id 1.1.0+ also provides a native implementation of `spl_object_id`)
+ Reduce memory usage by around 5% by tracking only the file and lines associated with variables, instead of a full Context object.


Plugins
+ Increased minimum `ext-ast` version constraint to 0.1.5, switched to AST version 50.
  Third party plugins will need to create a different version, Decls were changed into regular Nodes
+ Implement `AnalyzePropertyCapability` and `FinalizeProcessCapability`.
  Make `UnusedSuppressionPlugin` start using `AnalyzePropertyCapability` and `FinalizeProcessCapability`.
  Fix bug where `UnusedSuppressionPlugin` could run before the suppressed issues would be emitted,
  making it falsely emit that suppressions were unused.

Bug Fixes
+ Fix a few incorrect property names for Phan's signatures of internal classes (#1085)
+ Fix bugs in lookup of relative and non-fully qualified class and function names (#1097)
+ Fix a bug affecting analysis of code when `simplify_ast` is true.
+ Fix uncaught NodeException when analyzing complex variables as references (#1116),
  e.g. `function_expecting_reference($$x)`.

15 Aug 2017, Phan 0.9.4
-----------------------

New Features (Analysis)
+ Check (the first 5) elements of returned arrays against the declared return union types, individually (Issue #935)
  (E.g. `/** @return int[] */ function foo() {return [2, "x"]; }` will now warn with `PhanTypeMismatchReturn` about returning `string[]`)
+ Check both sides of ternary conditionals against the declared return union types
  (E.g. `function foo($x) : int {return is_string($x) ? $x : 0; }` will now warn with `PhanTypeMismatchReturn`
  about returning a string).
+ Improved analysis of negations of conditions within ternary conditional operators and else/else if statements. (Issue #538)
  Support analysis of negation of the `||` operator. (E.g. `if (!(is_string($x) || is_int($x))) {...}`)
+ Make phan aware of blocks of code which will unconditionally throw or return. (Issue #308, #817, #996, #956)

  Don't infer variable types from blocks of code which unconditionally throw or return.

  Infer the negation of type assertions from if statements that unconditionally throw/return/break/continue.
  (E.g. `if (!is_string($x)) { return false; } functionUsingX($x);`)

  When checking if a variable is defined by all branches of an if statement, ignore branches which unconditionally throw/return/break/continue.
+ To reduce the false positives from analysis of the negation of type assertions,
  normalize nullable/boolean union types after analyzing code branches (E.g. if/else) affecting the types of those variables.
  (e.g. convert "bool|false|null" to "?bool")
+ Add a new plugin file `AlwaysReturnPlugin`. (Issue #996)
  This will add a stricter check that a function with a non-null return type *unconditionally* returns a value (or explicitly throws, or exit()s).
  Currently, Phan just checks if a function *may* return, or unconditionally throws.
+ Add a new plugin file `UnreachableCodePlugin` (in development).
  This will warn about statements that appear to be unreachable
  (statements occurring after unconditional return/break/throw/return/exit statements)

New Features (CLI, Configs)
+ Add config setting `prefer_narrowed_phpdoc_return_type` (See "New Features (CLI, Configs)),
  which will use only the phpdoc return types for inferences, if they're narrowed.
  This config is enabled by default, and requires `check_docblock_signature_return_type_match` to be enabled.

Bug Fixes
+ Work around notice about COMPILER_HALT_OFFSET on Windows.
+ Fixes #462 : Fix type inferences for instanceof for checks with dynamic class names are provided.
  Valid class names are either a string or an instance of the class to check against.
  Warn if the class name is definitely invalid.
+ Fix false positives about undefined variables in isset()/empty() (Issue #1039)
  (Fixes bug introduced in Phan 0.9.3)
+ Fix false positive warnings about accessing protected methods from traits (Issue #1033)
  Act as though the class which used a trait is the place where the method was defined,
  so that method visibility checks work properly.
  Additionally, fix false positive warnings about visibility of method aliases from traits.
+ Warn about instantiation of class with inaccessible constructor (Issue #1043)
+ Fix rare uncaught exceptions (Various)
+ Make issues and plugin issues on properties consistently use suppressions from the plugin doc comment.

Changes In Emitted Issues
+ Improve `InvalidVariableIssetPlugin`. Change the names and messages for issue types.
  Emit `PhanPluginUndeclaredVariableInIsset` and `PhanPluginComplexVariableIsset`
  instead of `PhanUndeclaredVariable`.
  Stop erroneously warning about valid property fetches and checks of fields of superglobals.

0.9.3 Jul 11, 2017
------------------

New Features (Analysis)
+ Automatically inherit `@param` and `@return` types from parent methods.
  This is controlled by the boolean config `inherit_phpdoc_types`, which is true by default.
  `analyze_signature_compatibility` must also be set to true (default is true) for this step to be performed.
+ Better analysis of calls to parent::__construct(). (Issue #852)
+ Warn with `PhanAccessOwnConstructor` if directly invoking self::__construct or static::__construct in some cases (partial).
+ Start analyzing the inside of for/while loops using the loop's condition (Issue #859)
  (Inferences may leak to outside of those loops. `do{} while(cond)` is not specially analyzed yet)
+ Improve analysis of types in expressions within compound conditions (Issue #847)
  (E.g. `if (is_array($x) && fn_expecting_array($x)) {...}`)
+ Evaluate the third part of a for loop with the context after the inner body is evaluated (Issue #477)
+ Emit `PhanUndeclaredVariableDim` if adding an array field to an undeclared variable. (Issue #841)
  Better analyze `list($var['field']) = values`
+ Improve accuracy of `PhanTypeMismatchDeclaredReturn` (Move the check to after parse phase is finished)
+ Enable `check_docblock_signature_return_type_match` and `check_docblock_signature_param_type_match` by default.
  Improve performance of those checks.
  Switch to checking individual types (of the union type) of the phpdoc types and emitting issues for each invalid part.
+ Create `PhanTypeMismatchDeclaredParam` (Move the check to after parse phase is finished)
  Also add config setting `prefer_narrowed_phpdoc_param_type` (See "New Features (CLI, Configs))
  This config is enabled by default.

  Also create `PhanTypeMismatchDeclaredParamNullable` when params such as `function foo(string $x = null)`
  are documented as the narrowed forms `@param null $x` or `@param string $x`.
  Those should be changed to either `string|null` or `?string`.
+ Detect undeclared return types at point of declaration, and emit `PhanUndeclaredTypeReturnType` (Issue #835)
+ Create `PhanParamSignaturePHPDocMismatch*` issue types, for mismatches between `@method` and real signature/other `@method` tag.
+ Create `PhanAccessWrongInheritanceCategory*` issue types to warn about classes extending a trait/interface instead of class, etc. (#873)
+ Create `PhanExtendsFinalClass*` issue types to warn about classes extending from final classes.
+ Create `PhanAccessOverridesFinalMethod*` issue types to warn about methods overriding final methods.
+ Create `PhanTypeMagicVoidWithReturn` to warn if `void` methods such as `__construct`, `__set`, etc return a value that would be ignored. (Issue #913)
+ Add check for `PhanTypeMissingReturn` within closures. Properly emit `PhanTypeMissingReturn` in functions/methods containing closures. (Issue #599)
+ Improved checking for `PhanUndeclaredVariable` in array keys and conditional conditions. (Issue #912)
+ Improved warnings and inferences about internal function references for functions such as `sort`, `preg_match` (Issue #871, #958)
  Phan is now aware of many internal functions which normally ignore the original values of references passed in (E.g. `preg_match`)
+ Properly when code attempts to access static/non-static properties as if they were non-static/static. (Issue #936)
+ Create `PhanCommentOverrideOnNonOverrideMethod` and `PhanCommentOverrideOnNonOverrideConstant`. (Issue #926)
  These issue types will be emitted if `@override` is part of doc comment of a method or class constant which doesn't override or implement anything.
  (`@Override` and `@phan-override` can also be used as aliases of `@override`. `@override` is not currently part of any phpdoc standard.)
+ Add `@phan-closure-scope`, which can be used to annotate closure definitions with the namespaced class it will be bound to (Issue #309, #590, #790)
  (E.g. if the intent was that Closure->bindTo or Closure->bind would be called to bind it to `\MyNS\MyClass` (or an instance of that class),
  then a closure could be declared as `/** @phan-closure-scope \MyNS\MyClass */ function() { $this->somePrivateMyClassMethod(); }`
+ Add `Closure` as a first class type, (Previously, closures were treated as `callable` in some places) (Issue #978)

New Features (CLI, Configs)
+ Create `check_docblock_signature_param_type_match` (similar to `check_docblock_signature_return_type_match`) config setting
  to enable warning if phpdoc types are incompatible with the real types. True(enabled) by default.

  Create `prefer_narrowed_phpdoc_param_type` config setting (True by default, requires `check_docblock_signature_return_type_match` to be enabled).
  When it is true, Phan will analyze each function using the phpdoc param types instead of the provided signature types
  if the possible phpdoc types are narrower and compatible with the signature.
  (E.g. indicate that subclasses are expected over base classes, indicate that non-nullable is expected instead of nullable)
  This affects analysis both inside and outside the method.

  Aside: Phan currently defaults to preferring phpdoc type over real return type, and emits `PhanTypeMismatchDeclaredReturn` if the two are incompatible.
+ Create `enable_class_alias_support` config setting (disabled by default), which enables analyzing basic usage of class_alias. (Issue #586)
  Set it to true to enable it.
  NOTE: this is still experimental.
+ Warn to stderr about running Phan analysis with Xdebug (Issue #116)
  The warning can be disabled by the Phan config setting `skip_slow_php_options_warning` to true.
+ Add a config setting 'scalar_implicit_partial' to allow moving away from 'scalar_implicit_cast' (Issue #541)
  This allows users to list out (and gradually remove) permitted scalar type casts.
+ Add `null_casts_as_array` and `array_casts_as_null` settings, which can be used while migrating away from `null_casts_as_any_type`.
  These will be checked if one of the types has a union type of `null`, as well as when checking if a nullable array can cast to a regular array.

Plugins

+ Redesign plugin system to be more efficient. (Issue #600)
  New plugins should extend `\Phan\PluginV2` and implement the interfaces for capabilities they need to have,
  such as `\Phan\PluginV2\AnalyzeClassCapability`.
  In the new plugin system, plugins will only be run when they need to (Phan no longer needs to invoke an empty method body).
  Old subclasses of `\Phan\Plugin\PluginImplementation` will continue to work, but will be less efficient.

Maintenance
+ Reduce memory usage by around 15% by using a more efficient representation of union types (PR #729).
  The optional extension https://github.com/runkit7/runkit_object_id can be installed to boost performance by around 10%.
+ Check method signatures compatibility against all overridden methods (e.g. interfaces with the same methods), not just the first ones (Issue #925)

Bug Fixes
+ Work around known bugs in current releases of two PECL extensions (Issue #888, #889)
+ Fix typo - Change `PhanParamSignatureRealMismatch` to `PhanParamSignatureRealMismatchReturnType`
+ Consistently exit with non-zero exit code if there are multiple processes, and any process failed to return valid results. (Issue #868)
+ Fixes #986 : PhanUndeclaredVariable used to fail to be emitted in some deeply nested expressions, such as `return $undefVar . 'suffix';`
+ Make Phan infer the return types of closures, both for closures invoked inline and closures declared then invoked later (Issue #564)
+ Phan now correctly analyze global functions for mismatches of phpdoc types and real parameter types.
  Previously, it wouldn't emit warnings for global functions, only for methods.
+ Don't add `mixed` to inferred union types of properties which already have non-empty phpdoc types. (Issue #512)
  mixed would just result in Phan failing to emit any types of issues.
+ When `simplify_ast` is true, simplify the ASTs parsed in the parse mode as well.
  Makes analysis consistent when `quick_mode` is false (AST nodes from the parse phase would also be used in the analysis phase)
+ Don't emit PhanTypeNonVarPassByRef on arguments that are function/method calls returning references. (Issue #236)
+ Emit PhanContextNotObject more reliably when not in class scope.

Backwards Incompatible Changes
+ Fix categories of some issue types, renumber error ids for the pylint error formatter to be unique and consistent.

0.9.2 Jun 13, 2017
------------------

New Features (Analysis)
+ Add `PhanParamSignatureRealMismatch*` (e.g. `ParamSignatureRealMismatchTooManyRequiredParameters`),
  which ignores phpdoc types and imitates PHP's inheritance warning/error checks as closely as possible. (Issue #374)
  This has a much lower rate of false positives than `PhanParamSignatureMismatch`, which is based on Liskov Substitution Principle and also accounts for phpdoc types.
  (`PhanParamSignatureMismatch` continues to exist)
+ Create `PhanUndeclaredStaticProperty` (Issue #610)
  This is of higher severity than PhanUndeclaredProperty, because PHP 7 throws an Error.
  Also add `PhanAccessPropertyStaticAsNonStatic`
+ Supports magic instance/static `@method` annotations. (Issue #467)
  This is enabled by default.
+ Change the behavior of non-quick recursion (Affects emitted issues in large projects).
  Improve performance of non-quick analysis by checking for redundant analysis steps
  (E.g. calls from two different places passing the same union types for each parameter),
  continuing to recurse when passing by reference.
+ Support for checking for misuses of "@internal" annotations. Phan assumes this means it is internal to a namespace. (Issue #353)
  This checks properties, methods, class constants, and classes.
  (Adds `PhanAccessConstantInternal`, `PhanAccessClassInternal`, `PhanAccessClassConstantInternal`, `PhanAccessPropertyInternal`, `PhanAccessMethodInternal`)
  (The implementation may change)
+ Make conditionals such as `is_string` start applying to the condition in ternary operators (`$a ? $b : $c`)
+ Treat `resource`, `object`, and `mixed` as native types only when they occur in phpdoc.
  Outside of phpdoc (e.g. `$x instanceof resource`), analyze those names as if they were class names.
+ Emit low severity issues if Phan can't extract types from phpdoc,
  the phpdoc `@param` is out of sync with the code,
  or if the phpdoc annotation doesn't apply to an element type (Issue #778)
+ Allow inferring the type of variables from `===` conditionals such as `if ($x === true)`
+ Add issue type for non-abstract classes containing abstract methods from itself or its ancestors
  (`PhanClassContainsAbstractMethod`, `PhanClassContainsAbstractMethodInternal`)
+ Partial support for handling trait adaptations (`as`/`insteadof`) when using traits (Issue #312)
+ Start checking if uses of private/protected class methods *defined in a trait* are visible outside of that class.
  Before, Phan would always assume they were visible, to reduce false positives.
+ If Phan has inferred/been provided generic array types for a variable (e.g. `int[]`),
  then analysis of the code within `if (is_array($x))` will act as though the type is `int[]`.
  The checks `is_object` and `is_scalar` now also preserve known sub-types of the group of types.
  (If Phan isn't aware of any sub-types, it will infer the generic version, e.g. `object`)
+ Start checking if unanalyzable variable accesses such as `$$x` are very likely to be invalid or typos (e.g. $x is an object or array or null)
  Emit `PhanTypeSuspiciousIndirectVariable` if those are seen. (PR #809)
+ Add partial support for inferring the union types of the results of expressions such as `$x ^= 5` (e.g. in `foo($x ^= 5)`) (PR #809)
+ Thoroughly analyze the methods declared within traits,
  using only the information available within the trait. (Issue #800, PR #815)
  If new emitted issues are seen, users can (1) add abstract methods to traits, (2) add `@method` annotations, or (3) add `@suppress` annotations.

New Features (CLI, Configs)
+ (Linux/Unix only) Add Experimental Phan Daemon mode (PR #563 for Issue #22), which allows phan to run in the background, and accept TCP requests to analyze single files.
  (The implementation currently requires the `pcntl` extension, which does not in Windows)
  Server usage: `path/to/phan --daemonize-tcp-port 4846` (In the root directory of the project being analyzed)
  Client usage: `path/to/phan_client --daemonize-tcp-port 4846 -l src/file1.php [ -l src/file2.php ]`
+ Add `--color` CLI flag, with rudimentary unix terminal coloring for the plain text output formatter. (Issue #363)
  Color schemes are customizable with `color_scheme`, in the config file.
+ Add the `exclude_file_regex` config to exclude file paths based on a regular expression (e.g. tests or example files mixed with the codebase) (#635)
  The regular expression is run against the relative path within the project.
+ Add `--dump-parsed-file-list` option to print files which Phan would parse.
+ Add experimental `simplify_ast` config, to simplify the AST into a form which improves Phan's type inference.
  (E.g. handles some variable declarations within `if ()` statements.
   Infers that $x is a string for constructs such as `if (!is_string($x)) {return;} function_using_x($x);`)
  This is slow, and disabled by default.
+ Add `--include-analysis-file-list` option to define files that will be included in static analysis, to the exclusion of others.
+ Start emitting `PhanDeprecatedFunctionInternal` if an internal (to PHP) function/method is deprecated.
  (Phan emits `PhanUndeclaredFunction` if a function/method was removed; Functions deprecated in PHP 5.x were removed in 7.0)

Maintenance
+ Update function signature map to analyze `iterable` and `is_iterable` from php 7.1
+ Improve type inferences on functions with nullable default values.
+ Update miscellaneous new functions in php 7.1 standard library (e.g. `getenv`)

Bug Fixes
- Fix PhanTypeMismatchArgument, etc. for uses of `new static()`, static::CONST, etc in a method. (Issue #632)
- Fix uncaught exception when conditional node is a scalar (Issue #613)
- Existence of __get() no longer affects analyzing static properties. (Issue #610)
- Phan can now detect the declaration of constants relative to a `use`d namespace (Issue #509)
- Phan can now detect the declaration of functions relative to a `use`d namespace (Issue #510)
- Fix a bug where the JSON output printer accidentally escaped some output ("<"), causing invalid JSON.
- Fix a bug where a print/echo/method call erroneously marked methods/functions as having a return value. (Issue #811)
- Improve analysis of SimpleXMLElement (Issues #542, #539)
- Fix crash handling trait use aliases which change only the method's visibility (Issue #861)

Backwards Incompatible Changes
- Declarations of user-defined constants are now consistently
  analyzed in a case-sensitive way.
  This may affect projects using `define(name, value, case_insensitive = true)`.
  Change the code being analyzed to exactly match the constant name in define())

0.9.1 Mar 15, 2017
------------------

New Features (Analysis)
+ Conditions in `if(cond(A) && expr(A))` (e.g. `instanceof`, `is_string`, etc) now affect analysis of right-hand side of `&&` (PR #540)
+ Add `PhanDeprecatedInterface` and `PhanDeprecatedTrait`, similar to `PhanDeprecatedClass`
+ Supports magic `@property` annotations, with aliases `@property-read` and @property-write`. (Issue #386)
  This is enabled by default.

  Phan also supports the `@phan-forbid-undeclared-magic-properties` annotation,
  which will make it warn about undeclared properties if no real property or `@property` annotation exists.

New Features (CLI, Configs)
+ Add `--version` CLI flag
+ Move some rare CLI options from `--help` into `--extended-help`

Maintenance
+ Improved stability of analyzing phpdoc and real nullable types (Issue #567)
+ Fix type signatures Phan has for some internal methods.
+ Improve CLI `--progress-bar` tracking by printing 0% immediately.
+ Add Developer Certificate of Origin

Bug Fixes
+ Fix uncaught issue exception analyzing class constants (Issue #551)
+ Fix group use in ASTs
+ Fix false positives checking if native types can cast to/from nullable native types (Issue #567, #582)
+ Exit with non-zero exit code if an invalid CLI argument is passed to Phan

Backwards Incompatible Changes
+ Change the way that parameter's default values affect type inferences.
  (May now add to the union type or ignore default values. Used to always add the default value types)
  Add `@param` types if you encounter new issues.
  This was done to avoid false positives in cases such as `function foo($maybeArray = false)`
+ Increase minimum `ext-ast` version constraint to 0.1.4

0.9.0 Feb 21, 2017
------------------

The 0.9.x versions will be tracking syntax from PHP versions 7.1.x and is runnable on PHP 7.1+.
Please use version 0.8.x if you're using a version of PHP < 7.1.

New Features (Analysis)
+ Support php 7.1 class constant visibility
+ Support variadic phpdoc in `@param`, e.g. `@param string ...$args`
  Avoid ambiguity by emitting `PhanTypeMismatchVariadicComment` and `PhanTypeMismatchVariadicParam`.
+ Initial support for php 7.1 nullable types and void, both in phpdoc and real parameters.
+ Initial support for php 7.1 `iterable` type
+ Both conditions from `if(cond(A) && cond(B))` (e.g. `instanceof`, `is_string`, etc.) now affect analysis of the if element's block (PR #540)
+ Apply conditionals such as `is_string` to type guards in ternary operators (Issue #465)
+ Allow certain checks for removing null from Phan's inferred types, reducing false positives (E.g. `if(!is_null($x) && $x->method())`) (#518)
+ Incomplete support for specifying the class scope in which a closure will be used/bound  (#309)
+ Support `@return self` in class context

New Features (CLI, Configs)
+ Introduce `check_docblock_signature_return_type_match` config (slow, disabled by default)
  (Checks if the phpdoc types match up with declared return types)

Maintenance
+ Add Code of Conduct
+ Fix type signatures for some internal methods and internal class properties.

Bug Fixes
+ Allow asserting `object` is a specific object type without warning (Issue #516)
+ Fix bugs in analysis of varargs within a function(Issue #516)
+ Treat null defaults in functions and methods the same way (Issue #508)
  In both, add null defaults to the UnionType only if there's already another type.
  In both, add non-null defaults to the UnionType (Contains `mixed` if there weren't any explicit types)
+ Specially handle phpdoc type aliases such as `boolean` only in phpdoc (Issue #471)
  (Outside of phpdoc, it refers to a class with the name `boolean`)
+ Add some internal classes other than `stdClass` which are allowed to have dynamic, undeclared properties (Issue #433)
+ Fix assertion errors when passing references by reference (Issue #500)

Backwards Incompatible Changes
+ Requires newer `ext-ast` version (Must support version 35).

0.8.3 Jan 26, 2017
------------------

The 0.8.x versions will be tracking syntax from PHP versions 7.0.x and is runnable on PHP 7.0+.
Please use version 0.8.x if you're using a version of PHP < 7.1.
For best results, run version 0.8.x with PHP 7.0 if you are analyzing a codebase which normally runs on php <= 7.0
(If php 7.1 is used, Phan will think that some new classes, methods, and functions exist or have different parameter lists because it gets this info from `Reflection`)
