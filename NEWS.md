## Phan NEWS

Phan 6.1.0-dev
-------------

Backwards incompatible changes:
- **`@internal` now means internal to the package, not to the namespace.** The new config setting `internal_access_scope` selects the meaning, and its default is `'package'`.
  - Before, an `@internal` element could only be used in the namespace that declares it (not in a namespace within it). This is not what phpDocumentor defines or what most projects mean by the tag ("not a part of the public API"), and a project that uses it that way got `PhanAccessMethodInternal` for most uses of its own internal elements: 880 for Matomo, 128 for PHP-Parser and 4,911 for PHPUnit. None of those are left.
  - Now, an `@internal` element can be used anywhere in the package that declares it (and still in its namespace). The package is decided by the directory of the file that declares the element: a file in the vendor directory (`vendor`, or `config.vendor-dir` of `composer.json`) belongs to the Composer package that is installed in its directory (from `vendor/composer/installed.json`); a file in another directory of `exclude_analysis_directory_list` belongs to that directory; any other file of the project belongs to the project. This does not depend on namespaces or on how the classes are loaded.
  - **What changes for a project**: the internal access issues (`PhanAccessMethodInternal`, `PhanAccessPropertyInternal`, `PhanAccessClassInternal`, `PhanAccessClassConstantInternal`, `PhanAccessConstantInternal`) are no longer reported for a use of an `@internal` element of the project in another namespace of the project. Suppressions of these issues may no longer be needed (`UnusedSuppressionPlugin` reports them). A use of an `@internal` element of a dependency is reported as before.
  - **There can also be new reports**: an `@internal` method, property or constant that a class of the project inherits from a class of a dependency, or gets from a trait of a dependency, now belongs to the dependency. It was treated as an element of the namespace of the class that inherits it, and its use in that namespace was not reported. For example, `$this->addToAssertionCount()` in a test class is now `PhanAccessMethodInternal`, since `PHPUnit\Framework\TestCase` marks that method `@internal`.
  - **A library that is copied into the source tree and analyzed is a part of the project**, and its `@internal` elements can be used. Add its directory to `exclude_analysis_directory_list` to treat it as code of somebody else.
  - **Code in the same root namespace** (the first segment, e.g. `Acme` of `Acme\Lib\Internals` and `Acme\Tools`) may also use an `@internal` element, also from another package, as with PHPStan and Psalm. The global namespace is not a root namespace.
  - **To keep the old meaning**, set `'internal_access_scope' => 'namespace'` in `.phan/config.php`.
- **`included_extension_subset` now also applies to Phan's bundled stubs** (`internal/stubs`, e.g. for igbinary, tidy, soap, xsl, pcntl and the sysv extensions). It only limited reflection, so for an extension that is not in the list and not loaded in the PHP that runs Phan, the bundled stub was loaded and the use of its classes, constants and functions was not reported. A project that sets `included_extension_subset` may now get new, correct reports (e.g. `PhanUndeclaredClassMethod` for `new tidy()`, `PhanUndeclaredFunctionInCallable`) for extensions it did not list. A stub that the project configured itself in `autoload_internal_extension_signatures` is still loaded for an extension that is not in the list. Nothing changes when `included_extension_subset` is not set.
- **A direct call of an internal function that is not available is reported again** as `PhanUndeclaredFunction` when `ignore_undeclared_functions_with_known_signatures` is `false` (which `included_extension_subset` implies): a function that Phan has a signature for, of an extension that is not in `included_extension_subset` or not loaded in the PHP that runs Phan (e.g. `curl_init()` with `'included_extension_subset' => ['core', 'standard', 'spl']`). Such calls were only reported as callables (`array_map('curl_init', ...)`), not when called directly. The arguments and the return type are still checked with the signature. A call guarded by `function_exists('name')` is not reported. Nothing changes with the default `ignore_undeclared_functions_with_known_signatures` of `true`.

New features:
- Add `LaravelPlugin` (`.phan/plugins/LaravelPlugin.php`) for Laravel applications. `phan --init` adds it to `plugins` when `composer.json` has `laravel/framework` in `require`. It reads the project statically: the configuration files and the framework's files are parsed, never included or run, and only literal values (`Foo::class`, `env('NAME', <default>)`, arrays of them) are used.
  - The global facade aliases (`\DB`, `\Log`, `\Auth`, `\Eloquent`, ...) are known as class aliases: from `Facade::defaultAliases()` of the installed framework, `'aliases'` in `config/app.php` (a literal array or `Facade::defaultAliases()->merge([...])->toArray()`), and `extra.laravel.aliases` of the installed packages (except `dont-discover`). An alias with the name of a declared class is not added.
  - `auth()` is `Illuminate\Auth\AuthManager` instead of the `Factory` contract, so `auth()->user()`, `auth()->id()` and `auth()->check()` are no longer `PhanUndeclaredMethod`. `user()` of `auth()`, the `Auth` facade, the guards and `Request` (also a `FormRequest`) is the user model of `config/auth.php` (`?App\Models\User`) instead of `Authenticatable` or `mixed`; `$request->user('admin')` uses the model of that guard.
  - `app('cache')`, `resolve('config')` and `App::make('cache')` with a container key of `Application::registerCoreContainerAliases()` are the bound class, `App::make(Foo::class)` is `Foo` (it was `mixed|object`), and `now()`/`today()` are `Illuminate\Support\Carbon`.
  - `abort_if()`, `abort_unless()`, `throw_if()` and `throw_unless()` narrow their condition for the code after them.
  - On Snipe-IT, it removes 1,140 issues (571 from the aliases and 496 `PhanUndeclaredMethod` for `auth()`) and adds 61, which come from the types that are now known: mostly `PhanTypeMismatchArgumentNullable` for `auth()->user()` (which is null for a guest) passed to a parameter that does not accept null.
  - Plugins can register class aliases of their own with `CodeBase::addClassAliasFromPlugin()` (in `BeforeAnalyzeCapability::beforeAnalyze()`); they are created whether or not `enable_class_alias_support` is set.
- `LaravelPlugin` understands Eloquent (with Laravel 11 and newer, whose query builder is generic; nothing changes with an older framework). The result types are what the framework declares for the method that handles a call, with the builder's template type `TModel` as the model; whatever cannot be decided statically keeps the type it had.
  - A call that a model forwards to its query builder through `__callStatic()` and `__call()` is checked and typed as the method that handles it: `User::where(...)` is `Builder<User>`, `User::where(...)->first()` and `User::find(1)` are `?User`, `User::find([1, 2])` is `Collection<int, User>`, `User::create([...])` is `User`, `User::count()` is `int` (a method of the builder's `$passthru`), `User::whereIn(...)` and `User::whereEmail($email)` (a dynamic where) are `Builder<User>`, also on an instance (`$user->where(...)`). These calls had no type at all, so nothing that used their results was checked, and their arguments were not checked. A model's own builder class (`newQuery()`/`newEloquentBuilder()` with a declared return type, `#[UseEloquentBuilder]` on the model, or `protected static string $builder`) is used.
  - A method that the model has (declared or `@method`) is called as before. A method that the model only has as a copy for `@mixin` is forwarded to the builder when the builder handles it: `Server::where()` on a model with a trait that has `@mixin \Illuminate\Support\Collection` (spatie/laravel-schemaless-attributes) was `Collection::where()` and `PhanStaticCallToNonStatic`.
  - Local scopes (`scopeActive(Builder $query, string $x)` and Laravel 12's `#[Scope]` methods) are callable on the model and on its builders, with their arguments checked and the builder as the result (unless the scope may return something else, or uses its builder parameter in another way than calls declared to return that builder; a scope that returns a builder of another model, `@return Builder<Post>`, or another builder class of the same model, `@return UserBuilder`, gives that builder). As in the framework, a `#[Scope]` method is used before `scopeX()`, and a scope before a method of the base query builder with the same name. A `#[Scope]` method no longer gives `PhanAccessMethodProtectedWithCallMagicMethod`, `PhanStaticCallToNonStatic`, `PhanParamTooFew` and `PhanNonClassMethodCall`.
  - A relation property (`$user->posts` for `posts(): HasMany`) is the result of the relation: `Collection<int, Post>`, and `Team` for `BelongsTo` and `HasOne` (the framework declares `?Team`, but whether the related row can be missing depends on the schema, which Phan does not see, so the plugin does not assert it; the type is not a real type, as for a `@property`, so null checks on it are not reported as redundant). A `MorphTo` property gets no type from the plugin (the framework declares the related model as `Model`). The related model is read from the template arguments of the declared return type (`@return HasMany<Post, $this>`) or from a body `return $this->hasMany(Post::class);` with literal arguments.
  - `parent::first()`, `self::first()` and `static::first()` in a subclass of a model are calls on that subclass (late static binding).
  - Not known, as before: receivers whose model is a template type (`$class::create([])` with `class-string<T>`), receivers with an alternative that is not a class of the code base (`User|object`, `User|mixed`), methods of the base query builder for a model that overrides `newBaseQueryBuilder()`, a builder class whose model is not bound by its `@extends Builder<...>`, models whose `__call()`/`__callStatic()` (or whose base model's) is not the framework's, builders whose `__call()` is not the framework's (for scopes and base query builder methods), abstract models, `class-string<Model>`, a union of models of which one is not known, `find($id)` when the type of `$id` does not decide its conditional return type, macros and unknown method names (not reported).
  - On Coolify it removes 24 issues (20 from the `@mixin Collection` trait) and adds 22; on Snipe-IT it removes 65 (60 of them writes to attributes, below) and adds 36, 11 of which are real bugs in doc comments and arguments; on koel nothing changes. Most of the other added issues are values that violate the declared types of the application (`?Setting` passed where `Setting` is required), or come from conditions and derived values that Phan does not correlate, in calls whose arguments were not checked before.
  - A write of null, a bool, an int, a float, a string or a `DateTimeInterface` to a property that a model's doc comment declares (`@property int $active`, e.g. from laravel-ide-helper) is not reported as a type mismatch (unless a native property of that name is accessible where it is written, which PHP then writes) (`PhanTypeMismatchProperty` and the other issue types of that family), since Eloquent's `setAttribute()` stores or converts it; nor is any value for an attribute with a cast or a set mutator (`setXAttribute()`, or `x(): Attribute` with a `set` callable; a body that cannot be read counts as a mutator). Arrays and objects of other classes are still reported. On Snipe-IT this removes 77 more issues (59 of them reported before this change).
  - Plugins can now provide the method that handles a call that PHP sends to `__call()` or `__callStatic()` (`MagicMethodCapability`: for method and static calls, also for a method that the class only has from `@mixin` or that is not accessible from the caller; for `parent::`, `self::` and `static::` calls the object type is the calling class), and the type of a property that PHP reads through `__get()` (`MagicPropertyCapability`; that type is not a real type: the real type stays that of `__get()`). Plugins are asked only when every alternative of the object is null, `static`/`self`, a class of the code base, or a class-string or literal string naming one.
- Read `/** @var T $x */` doc comments that are placed before a statement in a function body or in the global scope, as PHPStan and Psalm do (also `@phan-var`, `@phpstan-var` and `@psalm-var`). Phan ignored them, since php-ast only keeps the doc comments of declarations, so code that annotates the result of a call (`/** @var MarkdownFile[] $files */` before `$files = $repo->findFilesByType('md');`) got `PhanUndeclaredMethod`, `PhanUndeclaredProperty` and `PhanTypeMismatchArgumentSuperType` for the declared type of the call: 361 fewer issues for EspoCRM, 37 for Kimai, 27 for Flarum and 11 of the 20 for Couscous.
  - Before an assignment (`$x = ...;`, `[$a, $b] = ...;`, `$x .= ...;`, `static $x;`, `global $x;`), the type is used for the assigned variable after the assignment. A nameless `/** @var T */` before `$x = ...;` applies to `$x`.
  - Before a `foreach`, the types of the key and value variables are used in the loop body.
  - Before any other statement, the named variable gets the type before the statement. A nameless `/** @var T */` before `return $x;` applies to `$x`.
  - As with the string statement `'@phan-var T $x';`, the annotated type replaces the inferred type. When a comment has several tags for one variable, `@phan-var` takes precedence over `@phpstan-var` and `@psalm-var`, which take precedence over `@var`. A tag for a variable that is not defined is ignored in a function, and defines the variable in the global scope (for templates: `<?php /** @var Foo $model */ ?>`). This includes `$this`: in the global scope of a file (a template that is included from a method), `/** @var View $this */` defines `$this`, while in a function, a static method or a static closure it never does, and where `$this` exists it is refined like any other variable. In the global scope, the annotated variables are local to the file, so an annotation in one template doesn't change the type of a variable with the same name in another file. A tag whose type Phan cannot read completely is ignored, and a type can be written on several lines. A doc comment in a string, a heredoc or another comment is not read.
  - Only a doc comment that begins a line is read (not `$a = 1; /** @var T $b */ $b = f();`), and only for the first statement after it (not for the body of a statement without braces).
  - PHP attaches such a comment to the next closure, arrow function, function or class (`/** @var list<string> */` before `$x = array_map(function ...)`). Its `@var` tags are no longer read as tags of that declaration, so `PhanUnextractableAnnotation` is no longer reported for a nameless tag.
  - Only the files that contain a doc comment with such a tag before something other than a declaration are tokenized to find the comments; the cost was under 1% of the run time for the project with the most of them (1,294 in EspoCRM). The new config setting `enable_inline_var_comments` (default `true`) turns this off, and it is not done when `read_type_annotations` is false.
- Code that checks the PHP version is analyzed for the PHP versions that Phan analyzes for (`minimum_target_php_version` to `target_php_version`). A branch that cannot run on any of them is still analyzed (so what it uses counts as referenced, its suppressions count as used, and the variables it sets are merged as before), but its issues are not reported: e.g. `PhanUndeclaredFunction` for `each()` and `PhanDeprecatedFunctionInternal` for `libxml_disable_entity_loader()` in `if (\PHP_VERSION_ID < 80000) { ... }`, and `PhanPossiblyUndeclaredVariable` for a variable that is set and read under that condition.
  - The conditions are comparisons of `PHP_VERSION_ID`, `PHP_MAJOR_VERSION` or `PHP_MINOR_VERSION` (if the targeted versions have one major version) with an integer, `version_compare(PHP_VERSION, '8.0', '<')` (with any operator of `version_compare()`) and `version_compare(PHP_VERSION, '8.0') < 0`, with `<`, `<=`, `>`, `>=`, `==`, `===`, `!=`, `!==`, in either order, and `&&` and `||` of those. They are recognized in `if`/`elseif` (an always-true condition makes the `elseif` and `else` after it unreachable), on the right side of `&&` and `||`, and in the sides of `?:`.
  - The range of versions is whole minor versions starting at PHP 8.1, since Phan 6 analyzes code as PHP 8.1 or newer: a `minimum_target_php_version` below 8.1 counts as 8.1, so `PHP_VERSION_ID < 80000` is always false. With `target_php_version` 8.6 (or `null` when running PHP 8.6), there is no upper bound. A branch that can run on some of the targeted versions (e.g. `PHP_VERSION_ID < 80300` for 8.1 to 8.4) is analyzed and reported as before.
- A call of a method that `method_exists($variable, 'name')` guards is not reported as `PhanUndeclaredMethod` (or `PhanPossiblyUndeclaredMethod`): `method_exists($e, 'getResponse') ? $e->getResponse() : null`, `if (method_exists($e, 'isHtmlMessage') && $e->isHtmlMessage())`, and the code after `if (!method_exists($this, 'setUp')) { return; }`. This is for a variable, `$this`, a property of `$this` (`method_exists($this->driver, 'name')`) and a class (`method_exists(self::class, 'name')` for `self::name()`, also `static::class` and `Foo::class`), with a method name that is a string literal, until the variable or the property is assigned another value.
- `$x instanceof $class` narrows `$x` when `$class` is a `class-string<T>`: to the class, or for a template type to `T` and what `$x` already was (`T&Stub` after `assert($stub instanceof $type)`).
- Read more of the type syntax of PHPStan and Psalm in doc comments:
  - The return type of a closure or callable type with type arguments, `?` or an array shape, without parentheses: `Closure(): Generator<int>`, `callable(int): array<string, int>`, `Closure(): ?string`. As for PHPStan, a `|` after it is not part of the return type: `Closure(): Gen<int>|string` is a closure or a string. (`Closure(): int[]` is still an array of closures.)
  - `interface-string`, `trait-string` and `enum-string` (read as `class-string`), `closed-resource` (as `resource`) and `finite-float` (as `float`).
  - `covariant` and `contravariant` before a type argument: `ArrayAccess<array-key, covariant mixed>`.
  - `*` as a type argument, for any type: `Builder<*>`, `Relation<*, *, *>` (read as `mixed`). Before, the annotation was unextractable and the rest of a union type was dropped: with `@param \Closure|Builder<*>|Expression|string $column`, as Laravel 13 documents `orderBy()`, a string argument was reported as `PhanTypeMismatchArgumentProbablyReal` and looked up as a function (`PhanUndeclaredFunctionInCallable`).
  - `$this` as a type argument: `@param Builder<$this> $query` (read as `static`).
  - `<`, `>` and `|` in a string literal: `'->'|'::'`, `'<'|'<='|'>'|'>='`. Phan shows such a literal with the character escaped (`'-\x3e'`), as it does for the other characters that it cannot write in a literal.
  - Any other printable character in a string literal: `'fundamentals@framework'`, `'a~b'`, `'c(d)'`, `'e[f]'`, `'a{b}'`, `` '`cmd`' ``, `'App\Models\User'`, and a double-quoted literal with such a character or with `$`, `&` or `'` (`"a@b"`). With `@phpstan-type Pkg 'framework'|'fundamentals@framework'|'saas-infrastructure'`, the alias was silently read as `'framework'`, and passing one of the other values was `PhanTypeMismatchArgumentProbablyReal` (409 times in Shopware). `@param 'a~b'|'c(d)'|'ok' $x` was `PhanUnextractableAnnotation`. This also works in a type on several lines (`array{pkg: 'fundamentals@framework',` and the other fields on the next lines), and a comma in a literal keeps the spaces around it (`'x ,y'`). Phan shows such a character escaped (`'fundamentals\x40framework'`) where it shows a type, and a type alias that is followed by something that is not a description (`@phpstan-type T 'a'|'b'|`) is now reported as `PhanUnextractableAnnotationSuffix` instead of using the start of the type.
  - An intersection of array shapes, which PHPStan and Psalm use to extend a shape: `array{id: string}&array{name: string}` is read as `array{id:string,name:string}`. A key in both shapes keeps the type of the first one and is required if either shape requires it. `PhanTypeArraySuspicious` was reported for every access to an offset.
  - `{` and `}` in the quoted key of an array shape: `array{'{DAV:}displayname': string}`. `PhanUnextractableAnnotationSuffix` was reported, and the type was `array`.
  - `@psalm-type`, `@phpstan-type` and `@phan-type` with the type on the line after `Name =`. `PhanCommentUnextractableTypeAlias` was reported, and the name was read as a class.
  - Any pseudo-type with a `-` in its name that Phan has no type of its own for, such as `view-string` (Larastan), `html-escaped-string`, `non-empty-uppercase-string`, `literal-int`, `open-resource`, `pure-callable` and `template-type<...>`. A class name cannot contain `-`, so such a type is read as the type that the last part of its name names (`view-string<Foo>` is a `string`, `non-empty-uppercase-string` a `non-empty-string`, `literal-int` an `int`), or as `mixed` if that is not a type. Before, `view-string` was read as a class `view` and the rest of the annotation was dropped: Filament got 56 issues for it (`PhanUnextractableAnnotationSuffix`, `PhanUndeclaredTypeProperty \Filament\Widgets\view`, `PhanTypeMismatchPropertyDefault`). Some of these types have a type that fits them better: `class-string-map<...>` and `properties-of<...>` (and `public-`, `protected-` and `private-properties-of`) are `array`, `model-property<...>` is `string`, `stringable-object` is `Stringable`, and `pure-callable(int): string` and `pure-Closure(int): string` keep the types of their parameters and result. As for `numeric-string`, an assertion that a value is not of such a type (`@phpstan-assert !view-string $x`) is not used, since Phan reads a wider type.
  - A name with a `-` that is not a type that Phan reads, but is close to one, is reported as the new issue `PhanCommentUnknownPseudoType` (`Unknown type non-emtpy-string in a doc comment: treating it as string (did you mean non-empty-string)`), and is still read as described above. The names that Phan has a type for and the types of PHPStan, Psalm and Larastan that it reads as a wider type (`view-string`, `literal-int`, ...) are not reported, and neither is a name that is not close to one of them (`foo-bar-string`).
  - `int<1, 10>` is the same as `int-range<1, 10>`, with `min` and `max` for a range without a lower or upper bound: `int<0, max>` is `0|positive-int`, `int<1, max>` (or a higher lower bound) is `positive-int`, `int<min, -1>` is `negative-int`, `int<min, 0>` is `0|negative-int`, and other open ranges are `int` (also for `int-range<...>`). Before, `int<...>` was read as `int`. A value of a range can now be used where an `int`, a `float` or an int type that has all of its values is expected (`int<1, 30>` for `int` or `positive-int`, also in `intdiv()`, `sprintf()` and a template bound of `int|float`; `PhanTypeMismatchArgument` was reported), and an `int` can be used where a range is expected, as for a literal int (only a value that is known is checked: `11` for `int<1, 10>` is still reported). A method that returns `int` is compatible with an overridden method that returns a range (`PhanParamSignatureMismatch` was reported). `non-zero-int` can be used as `negative-int|positive-int` (`int<min, -1>|int<1, max>`).
  - `int-mask<1, 2, 4>` is 0 or a combination of the flags (`0|1|2|3|4|5|6|7`), or `int` if there are more than 32 combinations or the flags are not literal ints. `int-mask-of<Foo::FLAG_*>` is `int`, and its class counts as a reference to its `use` statement. Before, both were `PhanUnextractableAnnotationSuffix` and the annotation was dropped.
  - `key-of<Foo::MAP>` (of a class constant) is `int|string`, instead of `int|string|null`. As for `value-of<Foo::MAP>` (`mixed`), the value of the constant is not known while doc comments are parsed.
  - `list{int, string}`, `non-empty-list{int}` and `non-empty-array{id: int}` are read as array shapes (they were `list<mixed>` and `non-empty-array<mixed,mixed>`).
  - A space before the `?` of an optional key of an array shape: `array{files ?: list<string>}`. `PhanUnextractableAnnotationSuffix` was reported, and the type was `array`.
  - A comment to the end of the line (`// ...`) in an array shape or another type on several lines: `name: string, // the name`. `PhanUnextractableAnnotationSuffix` was reported (9 times for the `@psalm-type` aliases of Nextcloud), and the type was `array`.
  - `__benevolent<int|false>` of PHPStan is the union type inside of it (it was an undeclared class).
  - `imagesx()` and `imagesy()` return `positive-int`.
- `@phpstan-assert-if-true`, `@phpstan-assert-if-false` and the `phan-` and `psalm-` forms can be about `$this` and about a property of `$this`, for a method that is not static:
  - `@phpstan-assert-if-true TestMethod $this` on `isTestMethod()` narrows the object that the method is called on: `$test` in `if ($test->isTestMethod())`, also `$this`, and a property (`$this->test->isTestMethod()`).
  - `@phpstan-assert-if-true !null $this->file` on `hasFile()` narrows that property of the object: `$this->file` after `if (!$this->hasFile()) { throw ...; }`, and `$config->file` for `$config->hasFile()`. A property that the code with the call cannot read (a private property of another class) is left alone.
  As for a parameter, the opposite is assumed for the other result: when `hasFile()` returns false, `$this->file` is null. Write `=!null` (or use the `psalm-` form) for a method that can also return false for another reason.
  These were `PhanCommentParamAssertionWithoutRealParam` before, which is still reported for a function, a static method, and a name that is not a parameter.
- Read `@phpstan-assert` and `@psalm-assert` with a type (`T`, `!T`, `=T`) like `@phan-assert`: the type of the argument is assumed after the call. A template type that is only used in such an assertion is no longer `PhanTemplateTypeNotUsedInFunctionReturn`. An assertion without a condition about `$this` or a property is not read.
- Read `@template-extends` and `@template-implements`, and `@phpstan-extends`, `@phpstan-implements`, `@psalm-extends` and `@psalm-implements`, like `@extends` and `@implements`. A class that only gave the template types of its parent that way was reported as `PhanGenericMissingParameters`, and its inherited methods returned the template type.
- `@throws void` is accepted: it says that a function throws nothing (PHPStan, Psalm).
- Read `@phpstan-require-extends` and `@phpstan-require-implements` on a trait like `@require-extends` and `@require-implements` (`@psalm-require-extends` and `@psalm-require-implements` were already read). The trait can then call the methods of the class or interface that it names, and the name counts as a reference to its `use` statement.
- A call does not return when the conditional return type of the function resolves to `never` for its arguments: with `@return ($args is array{exit: false} ? void : never)` on `wp_die()`, the code after `if ($x === null) { wp_die('...'); }` knows that `$x` is not null, and a function that ends in `wp_die('...')` is not missing a return. This is only decided when the arguments that the conditions look at are constant expressions or are left out.
- Read `@phpstan-return` when it is a conditional return type that Phan can parse (`@phpstan-return ($x is int ? A : B)`), like `@psalm-return`. Other uses of `@phpstan-return` are ignored without an issue, as before.
- Read `@phpstan-param`, `@phpstan-var` and `@phpstan-return` with a type that is not conditional, and read `@psalm-param`, `@psalm-var` and `@psalm-return` the same way (they were read as another `@param`, `@var` or `@return`: the types were combined, and `PhanCommentDuplicateParam` was reported). The type replaces the type of `@param`, `@var` or `@return`, like `@phan-param`, `@phan-var` and `@phan-return` (which are preferred when both are present). An annotation that Phan cannot parse completely (`int-mask<1, 2>`, a conditional parameter type) is ignored, and the plain annotation is used: without an issue for `@phpstan-`, and with the same issue as before for `@psalm-`. A union type can be continued on the next line, starting with `|`. `@phpstan-template` is read like `@template`; if the comment has one and one of these annotations is ignored, none of them is used (the template type is kept if it is also declared with `@template` or `@psalm-template`, or if a plain annotation uses a template type).
- Don't use a `@phpstan-param`, `@phpstan-var` or `@phpstan-return` annotation that names a class that is not declared in the files that Phan parses: the plain `@param`, `@var` or `@return` is used, without an issue. Such a name is usually a type alias that Phan does not know (e.g. one of `typeAliases` in `phpstan.neon`), which Phan reads as a class: `PhanUndeclaredTypeParameter`, `PhanUndeclaredTypeProperty` or `PhanUndeclaredTypeReturnType` was reported, and the element had the type of that class. The classes of files that are not parsed yet are found with a search of the files for declarations, which is done once, when it is first needed. `@psalm-` annotations are reported as before.
- Read `@use Trait<T>` from a doc comment above a `use Trait;` statement in a class, as PHPStan and Psalm do (also `@phpstan-use`, `@psalm-use` and `@template-use`, which are now read in the doc comment of a class as well). Phan only read `@use` in the doc comment of the class: `PhanGenericMissingParameters` was reported for the class, and `PhanInvalidCommentForDeclarationType` for the method, property or constant after the statement, which is where php-ast puts that comment. The comment is read from the source of the file, since the node of the statement has none.
- Parse more of the doc comment type syntax of PHPStan, Psalm and PHPDoc:
  - A key of an array shape in quotes: `array{'Content-Type': string, "a b"?: int}`. `PhanUnextractableAnnotationSuffix` was reported, and the type was `array`.
  - An array shape that can have other keys: `array{message: string, ...}` and `array{a: int, ...<string, mixed>}`. Phan has no such type, and reads it as the array shape or any array (`array{message:string}|mixed[]`): the fields that are listed have their types, and another offset is not an invalid one. A conditional return type with such a condition (`$args is array{fields: 'ids', ...}`) is not used, as before.
  - `number` (`int|float`) and `numeric` (`int|float|string`), in lower case. Phan read them as classes, and reported `PhanUndeclaredTypeParameter` and similar issues.
- Parse more of the type syntax that PHPStan and Psalm use in doc comments. Each of these made Phan give up on the annotation (`PhanUnextractableAnnotation`, `PhanUnextractableAnnotationSuffix`) or read the first word as the name of a class:
  - whitespace after `{` and before `}` of an array shape: `array{ a: int, b?: string }`;
  - `non-negative-int` (`0|positive-int`), `non-positive-int` (`0|negative-int`), `numeric-string` in `@param`/`@var`/`@property` (it is a `string`), `literal-string` (`string`), `non-empty-literal-string` (`non-empty-string`) and `truthy-string` (`non-falsy-string`);
  - the value of a class constant: `Foo::BAR`, `self::BAR|self::BAZ`, `Foo::TYPE_*`. Class constants are not known while doc comments are parsed, so this is `mixed`; the rest of the type is used (`array<string, self::A|self::B>` is an `array<string,mixed>`);
  - a literal string in double quotes: `"UTF-8"` is `'UTF-8'`.
- Support the type aliases of PHPStan and Psalm in doc comments:
  - `@phpstan-type Name Type` and `@psalm-type Name = Type` declare an alias, like `@phan-type Name = Type`. The type can span several lines (`array{` ... `}`).
  - `@phpstan-import-type Name from ClassName` and `@psalm-import-type Name from ClassName as OtherName` (also `@phan-import-type`) import an alias that the doc comment of another class declares. If the file of that class was not parsed yet, Phan looks for it by the name of the class among the files to analyze (`Name.php`, or a name that contains the class name, such as `class-wp-filesystem-base.php`) and reads the aliases from the doc comments of its classes.
  - As for `@phan-type`, an alias applies to the rest of the file (the namespace block), not only to the class. An import that cannot be resolved is reported as `PhanCommentUnextractableTypeAlias`, and the name is then treated as `mixed` instead of as the name of a class.
- Support `@phpstan-assert-if-true`, `@phpstan-assert-if-false`, `@psalm-assert-if-true` and `@psalm-assert-if-false` for a parameter, and add `@phan-assert-if-true` and `@phan-assert-if-false`. With `@phpstan-assert-if-true \WP_Error $thing` on `is_wp_error($thing)`, `$x` is a `WP_Error` in the body of `if (is_wp_error($x))` and is not one after `if (is_wp_error($x)) { return; }`. As in PHPStan, the opposite is assumed when the function returns the other value, unless the type is written as `=T`; `!T` asserts that the parameter is not a `T`. For the `@psalm-` forms, nothing is assumed for the other value. Assertions about `$this->prop` and about template types are not supported.
- Support `@immutable` and `@psalm-immutable` on classes and properties as aliases of `@phan-immutable`: the properties cannot be modified after the object is created (`PhanAccessReadOnlyProperty`), and they can use a covariant template.
- Add `PhanAccessGetOnlyVirtualProperty` (critical) for an assignment to a virtual property that has a `get` hook and no `set` hook, where PHP throws `Cannot write to get-only virtual property`: `$o->area = 1`, `$o->area += 1`, `$o->area++`, `[$o->area] = $list`, `foreach ($list as $o->area)` and `clone($o, ['area' => 1])`. It was not reported.
  - It is also reported inside of the class and its constructor.
  - Not reported when the property can be written: the `get` hook reads the property itself (the property is backed), a parent class declares a `set` hook or the property without hooks, or a subclass that Phan knows does.
  - Not reported for an abstract property or a property of an interface (the class of the object can declare `set`), for `$o->list[] = 1` when the hook is `&get`, and for `$o->p ??= 1` (it only assigns when the hook returns null).
- Add `PhanReservedClassName` (critical) for the names that PHP reserves for its types, where PHP stops with a fatal error. None of these were reported, or they were reported as an undeclared class or as `PhanContextNotObject`:
  - a class, interface, trait or enum with a reserved name: `class int {}`, `enum Mixed {}`;
  - the alias of a class import: `use Foo as self;`, `use Foo\string;` (not for `use function` and `use const`);
  - `self`, `parent` or `static` after `extends` or `implements`: `class A extends parent {}`;
  - a qualified type with a reserved name: `\self`, `Foo\int`.
- Analyze the second argument of `clone($obj, ['prop' => $value])` (php 8.5). It was dropped from the AST, so an assignment or a variable in it was not seen (`clone($o, $props = [...])` left `$props` undeclared). Each entry of an array literal with a string key is now checked as an assignment to the property of the new object from the scope of the caller: `PhanUndeclaredProperty`, `PhanTypeMismatchProperty`, `PhanAccessPropertyPrivate`/`Protected`, `PhanAccessSetPropertyWrongContext` and `PhanTypeModifyImmutableObjectProperty` (a readonly property can be set this way where its set visibility allows: in its class, its subclasses and its base classes, or anywhere with `public(set)`). An argument that is not an array is reported as `PhanTypeMismatchArgumentInternal`. The properties count as written for dead code detection. Clones inside the arguments of a clone (`clone(clone($a))`) are no longer analyzed as calls of a function, and the fallback parser returns the line that php-ast returns for a clone that spans several lines
- Support partial function application (PHP 8.6), such as `f(1, ?)`, `f(1, ...)`, `$obj->method(?, 2)` or `f(b: ?, a: 1)`. Phan uses AST version 130 when the installed php-ast supports it (1.1.5+), which provides the arguments. With an older php-ast (version 120), partial function application cannot be told apart from first-class callable syntax (`f(...)`), so Phan parses a file that contains it a second time with the placeholders replaced, and recovers the arguments from that.
  - The type of the expression is a closure with the parameters that are left, e.g. `Closure(int $b):int` for `add3(1, ?, 3)`: a parameter for each `?` (required, also when the parameter of the function is optional), the parameters of named placeholders in the order they are written, and the remaining parameters for `...`. Calls of the closure are checked against those parameters.
  - The arguments that are bound to values are checked against the parameters of the function when the closure is created, and so is the number of arguments (`PhanTypeMismatchArgument`, `PhanParamTooMany`, `PhanParamTooFew`, ...).
  - `$x |> f(1, ?)` and `$x |> f(1, ...)` pass `$x` in the place of the placeholder.
  - Add `PhanCompatiblePartialApplication` (critical), emitted when `minimum_target_php_version` is older than 8.6.
- Check the signatures of magic methods against the rules that PHP enforces when it compiles a class. None of these were reported:
  - Add `PhanInvalidMagicMethodSignature` (critical) for the declarations that are fatal errors: a wrong number of parameters (`__get()`, `__set($name)`, `__toString($x)`; a variadic parameter is not counted), a parameter passed by reference, a `static` method that cannot be static or the reverse (`__callStatic()` and `__set_state()` must be static), a declared parameter type that does not allow the `string` or `array` that PHP passes, a declared return type other than the one that PHP expects (`__toString(): ?string`, `__isset($name): int`, `__clone(): int`), a return type on `__construct()` or `__destruct()`, and `#[\NoDiscard]` on a magic method that returns nothing (PHP 8.5+). An `iterable` parameter of `__call()` is reported when `minimum_target_php_version` is older than 8.2
  - Add `PhanMagicMethodNonPublic` for a magic method that is not public, for which PHP emits a warning (not for `__construct()`, `__destruct()` and `__clone()`)
  - Add `PhanDeprecatedNullableDebugInfoReturnType` for `__debugInfo(): ?array`, deprecated in PHP 8.6. Emitted when `target_php_version` is 8.6 or newer
- Check the rules of property hooks and final properties (PHP 8.4) that are fatal errors in PHP and were not reported:
  - Add `PhanAccessOverridesFinalProperty` (critical), emitted when a class redeclares a `final` property of an ancestor, including a `final` promoted constructor property and a `private(set)` property, which is implicitly final
  - Emit `PhanPropertyHookFinalOverride`, which was defined but never emitted, when a property declares a hook that is `final` in an ancestor
  - Emit `PhanClassContainsAbstractMethod` for a non-abstract class that does not implement an abstract hook of an abstract property or of a property of an interface, e.g. `\P::$x::get`. A property without hooks, or a hooked property that uses its backing value, implements both hooks
  - Emit `PhanCommentOverrideOnNonOverrideMethod` for a hook with `#[\Override]` when no ancestor has that hook or a backed property of that name
  - `PhanPropertyHookIncompatibleParamType` is now also emitted when the type of the parameter of a `set` hook does not accept every type of the property (`string` for `string|array`), when the parameter has no type and the property does, and when the parameter has a type and the property does not. The message now names the property instead of the class
  - `PhanPropertyHookWithDefaultValue` now follows PHP's definition of a virtual property: no hook uses `$this->prop` (outside of closures), has no body, or is of the form `set => expr`. A virtual property with a `set` hook and a default is now reported, and a backed property with only a `get` hook and a default no longer is. A property that overrides a backed property of a parent class keeps the backing value and can have a default
  - Emit `PhanInvalidNode` for a hook without a body in a property that is not abstract
  - The attributes of hooks are now recorded
  - Fix a `PhanIncompatibleCompositionProp` false positive for a hooked property that a class gets from both a parent class and an interface or trait
- Support the constant expressions added in PHP 8.5 and 8.6, which emitted `PhanInvalidConstantExpression`: casts (`const S = (string) 1;`), first-class callables of functions and static methods (`const F = strlen(...);`, `const M = A::f(...);`) and their partial application (`const P = f(?, 1);`), in class constants, property and parameter defaults, global constants and attribute arguments. Add `PhanCompatibleCastInConstExpression` and `PhanCompatibleFirstClassCallableInConstExpression` (critical), emitted when `minimum_target_php_version` is older than 8.5. `PhanCompatibleClosureInConstExpression` is now also emitted for the defaults of parameters that are not promoted properties
  - Any expression is allowed as the initializer of a static variable when `target_php_version` is 8.3 or newer (e.g. `static $a = compute();`), as PHP 8.3 does. Add `PhanCompatibleStaticVariableInitializer` (critical), emitted when `minimum_target_php_version` is older than 8.3 and the initializer is not a constant expression of PHP 8.2 (casts and first-class callables are allowed there since PHP 8.3, not 8.5). Variables used in the initializer now count as used, assignments in it are treated as conditional because it only runs on the first call (e.g. after `static $cached = ($value = 42);`, a `string` parameter `$value` is `42|string`), and the static variable is nullable instead of possibly undefined when the initializer uses a possibly undefined variable
  - Emit `PhanInvalidConstantExpression` for the forms PHP rejects in constant expressions that were not reported: `static::class`, `static::CONST`, `new static` and `static::f(...)`, unpacking in arguments (`new A(...$args)`), `(object)` casts in class constants and property defaults, and calls that are not first-class callables or partial application
- Report the functions, methods and constants deprecated in PHP 8.6 when `target_php_version` is 8.6 or newer, with any PHP version running Phan: `is_double()`, `is_integer()`, `is_long()`, `doubleval()`, `strcoll()`, `metaphone()`, `spl_classes()`, `spl_object_hash()`, the `mb_ereg*()` functions, `mb_split()`, `mb_regex_encoding()` and `mb_regex_set_options()` (`PhanDeprecatedFunctionInternal`), the sorting, flag and serialization methods of `ArrayIterator` and the CSV methods of `SplFileObject` (`PhanDeprecatedFunctionInternal`), and the constants `SORT_LOCALE_STRING` and `MB_ONIGURUMA_VERSION` (`PhanDeprecatedGlobalConstant`). Functions and methods declared by Phan's stubs, such as `spl_object_hash()` and the SPL methods, were not reported even when running PHP 8.6
- Add `PhanDeprecatedReservedName`, emitted when `target_php_version` is 8.6 or newer for the declaration of a function named `let`, `is` or `readonly`, a class, interface, trait or enum named `let` or `is`, or a class constant named `namespace`, which PHP 8.6 deprecates
- Support `#[\Override]` on class constants and enum cases (PHP 8.6): `PhanCommentOverrideOnNonOverrideConstant` is emitted when no constant of a parent class or interface is overridden, which is a fatal error in PHP, and `PhanCompatibleOverrideAttribute` when `target_php_version` is older than 8.6. A private constant of a parent class and a constant of a trait used by the class no longer count as overridden, also for `@override`. The constants of a trait are now checked for each class using the trait instead of for the trait itself, as PHP does: they may override a constant of the parent class or of an interface of that class
- Support default values of readonly properties (PHP 8.6): assigning to such a property in the constructor is reported as `PhanAccessReadOnlyPropertyMultipleTimes`, because the default value is its initialization. Add `PhanCompatibleReadonlyPropertyDefault` (critical), emitted when `minimum_target_php_version` is older than 8.6, where the declaration is a compile error
- Support writing to the properties of an object referenced by a constant (PHP 8.6), such as `OBJ->prop = 1` or `unset(Foo::OBJ->list['key'])`: `unset()` of such a property no longer emits `PhanInvalidWriteToTemporaryExpression` when `minimum_target_php_version` is 8.6. For older versions, where these are compile errors, the issue is now also emitted for assignments, `??=`, `+=`, `++` and other writes, which were not reported
- Add `PhanDeprecatedReturnInFinally`, emitted when `target_php_version` is 8.6 or newer for a `return` in a `finally` block, which PHP 8.6 deprecates
- Add the signatures of the functions and methods added in PHP 8.6 (`clamp()`, `grapheme_strrev()`, `stream_last_errors()`, `stream_clear_errors()`, `gmp_powm_sec()`, `locale_get_display_keyword()`, `Locale::getDisplayKeyword()`, `ReflectionProperty::isReadable()`, `ReflectionParameter::getDocComment()`, `ZipArchive::openString()` and others) and the signatures that changed (e.g. the `$context` parameter of `stream_select()` and the `$padding` and `$salt_length` parameters of `openssl_sign()`), used when `target_php_version` is `'8.6'`. The type of `clamp($value, $min, $max)` is the union of the types of its arguments
- Use the return type from Reflection for an internal function or method that Phan has no signature for, instead of an unknown type. This applies to the classes added in a newer PHP version than the signature maps describe (e.g. `Time\Duration::fromSeconds()` or `Io\Poll\Context::getBackend()` in PHP 8.6, `Uri\Rfc3986\Uri::parse()` in PHP 8.5) and to extensions that Phan has no signatures or stubs for, so that e.g. `strlen(Time\Duration::fromSeconds(5))` is now reported
- Accept `'8.6'` for `target_php_version` and `minimum_target_php_version` (and `--target-php-version 8.6`, `--minimum-target-php-version 8.6`). Phan previously treated every version from 8.5 on as 8.5. `phan --init` now guesses `'8.5'` or `'8.6'` from the php version constraint of `composer.json` instead of stopping at `'8.4'`, and the hint that an undeclared function was added in a newer PHP version is now also given for the functions added in PHP 8.5. php-ast 1.1.4+ is needed to run Phan with PHP 8.6
- `StrictLiteralComparisonPlugin` emits `PhanPluginComparisonNotStrictForScalarSafe` instead of `PhanPluginComparisonNotStrictForScalar` when the type of the other operand guarantees that a strict comparison gives the same result: a non-zero integer literal compared to `int` or `?int`, or a non-empty, non-numeric string literal compared to `string` or `?string`. Tools can change those to `===`/`!==` without changing behavior, while comparisons that may rely on type juggling, such as `$x != 0`, `$x == ''`, `$x == '10'` or a `mixed` operand, keep the previous issue type ([#5527](https://github.com/phan/phan/issues/5527))
- Add `PhanInvalidReferenceToNullsafeChain` (critical), emitted for a reference to a nullsafe chain such as `$x = &$y?->prop`, `$x = &$y?->items['k']` or `$x = &$y?->m()`, which PHP refuses to compile (`Cannot take reference of a nullsafe chain`) but `php -l` does not catch
- Add `PhanUnreferencedPrivateTraitMethod`, `PhanUnreferencedPrivateTraitProperty`, `PhanUnreferencedPrivateTraitClassConstant`, `PhanReadOnlyPrivateTraitProperty` and `PhanWriteOnlyPrivateTraitProperty`, emitted by `--dead-code-detection` for private elements declared in a trait instead of the `PhanUnreferencedPrivate*`, `PhanReadOnlyPrivateProperty` and `PhanWriteOnlyPrivateProperty` issue types. A private element of a trait can be used by classes using the trait, which a library providing the trait does not necessarily contain, so these can now be suppressed separately. A `@suppress` of the previous issue type on a trait element keeps working ([#5526](https://github.com/phan/phan/issues/5526))
- Add `PhanInvalidWriteToNullsafeChain` (critical), emitted for a write to a nullsafe chain, which PHP refuses to compile (`Can't use nullsafe operator in write context`) but `php -l` does not catch: `unset($x?->prop)`, `unset($x?->items['k'])`, `$x?->prop = 1`, `$x?->prop .= 's'`, `$x?->prop++`, `[$x?->prop] = [1]` and `foreach ($it as $x?->prop)`. Any `?->` anywhere in the chain is reported, e.g. `unset($x?->child->prop)` or `$x->m()?->prop = 1`. These previously produced `PhanUnanalyzable` or nothing
- Add `PhanTypeUnsetStaticProperty` (critical), emitted for `unset(self::$prop)`, `unset(Foo::$prop)` and other attempts to unset a static property, which always throw `Error: Attempt to unset static property` at runtime. `unset(self::$prop['key'])` and `unset(self::$prop->field)` are still allowed
- The methods and properties of the class or interface that a trait names with `@require-extends` or `@require-implements` (or the `@psalm-` versions) can be used in the trait: `$this->method()`, `$this->prop`, `self::method()`, `static::$prop` and the like no longer emit `PhanUndeclaredMethod`, `PhanUndeclaredProperty`, `PhanUndeclaredStaticMethod` or `PhanUndeclaredStaticProperty`, and are checked as they would be in a subclass of that class or interface, so the protected members can be used and the private ones are reported as inaccessible. Calling an abstract static method of the required interface with `self::` or `static::` (e.g. `self::cases()` with `@require-implements \BackedEnum`) does not emit `PhanAbstractStaticMethodCallInTrait`. These members are not copied to the classes using the trait. `$this`, `self` and `static` in the trait are also instances of the required class or interface, so e.g. `return $this;`, `return static::make();` or passing `$this` where that class is expected no longer emit `PhanTypeMismatchReturn` or `PhanTypeMismatchArgument` ([#5635](https://github.com/phan/phan/issues/5635))
- Check the class named by `@require-extends` and the interface named by `@require-implements` (or the `@psalm-` versions) where the annotation is declared, and no longer only where the trait is used: `PhanUndeclaredClassReference` is emitted if it is not declared, `PhanAccessWrongInheritanceCategory` or `PhanAccessWrongInheritanceCategoryInternal` if `@require-extends` does not name a class or `@require-implements` does not name an interface, and `PhanUnextractableAnnotation` if the annotation names no class (`@require-extends`, `@require-extends int`, `@require-implements static`) ([#5639](https://github.com/phan/phan/issues/5639))
- Analyze a closure literal passed directly to `Closure::bind()`, or used as the receiver of `->bindTo()` or `->call()`, in the scope it is bound to when that scope is a known class (`Foo::class`, `'Foo'`, or an object of a single known class), as if it had `@phan-closure-scope Foo`: accesses to private and protected members of the bound class and `$this`, `self::` and `static::` inside the closure no longer produce false positives such as `PhanAccessClassConstantPrivate`. `$this` stays undefined when the closure is bound to `null`, and nothing is inferred when the bound object is not an instance of the scope class. A closure stored in a variable before being bound still needs the annotation ([#5260](https://github.com/phan/phan/issues/5260))
- `--phase-timings-json` and `--dump-phase-timings` record PHP's cycle collector statistics for the main process and each analysis worker: `gc_enabled`, `gc_runs`, `gc_collected`, `gc_roots` and, on PHP 8.3+, `gc_collector_s`
- `PHPUnitNotDeadCodePlugin` recognizes the attributes of PHPUnit 10+: methods with `#[Test]`, the data providers named by `#[DataProvider]` and `#[DataProviderExternal]`, and the hook methods with `#[Before]`, `#[After]`, `#[BeforeClass]`, `#[AfterClass]`, `#[PreCondition]` or `#[PostCondition]` (or the corresponding `@before`, `@after`, ... annotations) are marked as referenced for `--dead-code-detection`, like the methods starting with `test`, `@test` methods and `@dataProvider` methods already were. All `@dataProvider` annotations of a test are now followed instead of only the first, and the attributes and annotations of tests, data providers and hook methods that a trait provides to the test case are now seen (also when the test case renames the method or changes its visibility, and `self::class` in a `#[DataProviderExternal]` of a trait is the class using the trait) ([#5629](https://github.com/phan/phan/issues/5629))
- `@inheritDoc` on a constructor now inherits the phpdoc types of the constructor of the parent class: a parameter without a type of its own gets the type of the parent constructor's parameter of the same name, and so does the property it promotes (also as its declared type, for the checks of assignments to the property). A parameter documented with the inline `@var` of its promoted property keeps that type. A constructor does not have to be compatible with the constructor of the parent class, so its types are inherited by name and only with the annotation, where the other methods inherit their missing types by position by default (`inherit_phpdoc_types`). A constructor implementing an abstract constructor already inherited the types of its parameters by position; the properties it promotes now get those types too. The template types of a generic class inherited this way (`@template U` with `@extends P<U>`) are used to infer the type of `new C(...)` ([#5631](https://github.com/phan/phan/issues/5631))
- `PhanCommentInheritDocOnNonOverrideMethod` is now also emitted for `@inheritDoc` on a constructor when no ancestor declares a constructor: the constructor is no longer exempt from the check as a magic method ([#5631](https://github.com/phan/phan/issues/5631))
- Infer the return type of `array_first()` and `array_last()` (PHP 8.5) from the element types of the array, as already happened for `array_pop()` and `array_shift()`: `list<string>` gives `?string`, `non-empty-list<string>` (or an array already checked to be non-empty) gives `string`, and `array{a:int,b:string}` gives `int|string`. Both functions previously returned `mixed` ([#5634](https://github.com/phan/phan/issues/5634))
- Add the plugin capability `ConditionalCallCapability`, which lets plugins change the context (e.g. narrow the type of a variable) when a call of a function or method is used as a condition, such as `if (isSafe($x)) { ... }`. Previously only a fixed set of internal functions such as `is_string()` narrowed their arguments. `getConditionalCallClosures()` maps the FQSEN of a function or method to a closure that is passed the call, its arguments in declaration order (as for `AnalyzeFunctionCallCapability`) and whether the call is assumed to be falsey (`!isSafe($x)`, the `else` branch, the code after `if (isSafe($x)) { return; }`), and returns the new context. It also applies to `&&`, `||`, ternaries, `assert()` and comparisons of a function call with `true` or `false`. The closure runs after Phan's own narrowing for the call, only when the call resolves to exactly one function or method; the closure for a method also applies to the copies that subclasses inherit, and the closures of several plugins for the same function run in plugin order ([#5637](https://github.com/phan/phan/issues/5637))
- Add the plugin capability `CustomAnnotationCapability`, which lets plugins declare annotations of their own in doc comments, such as `@phan-x-my-assert $x`. The names of these annotations start with `phan-x-` (`CustomAnnotationCapability::NAME_PREFIX`), and Phan will not add annotations of its own with that prefix, so an annotation of a plugin keeps its meaning when Phan adds annotations. `getCustomAnnotations()` maps each name (in lowercase) to a description. Phan does not emit `PhanMisspelledAnnotation` for these names, suggests them for a misspelled annotation, and calls `handleCustomAnnotation()` in the parse phase for each occurrence, with the element that the doc comment belongs to (a class, property, class constant, enum case, global constant, method, function or closure) and the annotation: its name, the text after the name on its line, and its line. `getCustomAnnotations()` of an element (`AddressableElementInterface`) returns the annotations later, also for the copies of a member that classes inherit or import from traits. A plugin that declares a name without the prefix fails to load. `phan --help-annotations` now reads the config file and lists the annotations that the plugins declare after those of Phan ([#5663](https://github.com/phan/phan/issues/5663))
- `emitPluginIssue()` (and its alias `PluginV3::emitIssue()`) now returns the `IssueInstance` that it creates, instead of `void`. A plugin that overrides one of these methods with the return type `void` must change the return type to `IssueInstance`.
- Read `@extends` (and `@template-extends`, `@phpstan-extends`, `@psalm-extends`) on an interface, one for each interface that it extends: `@template-extends ReadableCollection<TKey, T>` and `@template-extends ArrayAccess<TKey, T>` on Doctrine's `Collection`. The template types flow from the interface to the interfaces it extends, to the classes implementing it and their subclasses: `$this->get($name)` in a class with `@extends ArrayCollection<string, Suite>` is a `?Suite`, not `T|null`, and `foreach` and `$collection[$key]` on a `Collection<int, Item>` or such a subclass give `int` and `Item` (through `IteratorAggregate<TKey, T>` and `ArrayAccess<TKey, T>` of an ancestor, or `Traversable<K, V>` of an interface; a more specific type that `current()`, `key()` or `offsetGet()` of the class declares takes precedence). The interface was `PhanGenericMissingParameters` (found 0), and every Doctrine collection subclass leaked the raw template types. An `@extends` naming an interface that the interface does not extend is reported as the new issue `PhanCommentExtendsUnrelatedInterface`.
- Read the default of a template type: `@template T of Base = Impl` and `@template T = int` (PHPStan). The default is the type of the template type where a type does not give it one (`@extends BelongsToMany<Model>` for a class with `@template TPivot of Pivot = Pivot`, a parameter or return type `BelongsToMany<Model>` or `BelongsToMany`), and for a template type of a function or method that cannot be inferred because its arguments were omitted, or that the arguments of a known type do not give a type (a table name for `class-string<TPivotModel>|string`). An argument of an unknown type still leaves it unknown. A default can refer to the template types declared before it (`@template U = T`). An interface or trait with template types with defaults that is implemented or used without `@implements`/`@use` gives its members the defaults. `PhanGenericMissingParameters` is not reported for template types with defaults that are not given. (The template types of a class created with `new` are still inferred from the arguments of the constructor; a template type with a default that the constructor does not use gets the default: `new Box()` is a `Box<int>` for `@template T = int`, without `PhanGenericConstructorTypes`.)
- A type alias can be used before it is declared or imported in the same doc comment: `@phpstan-type Report array{spend: Spend}` before `@phpstan-import-type Spend from SpendQuery`, or before `@phpstan-type Spend ...`.
- Warn on stderr (once, when the config file is read) about each setting of `.phan/config.php` (or of the file passed to `--config-file`) that Phan does not know, which has no effect: a misspelled setting gets a suggestion (`Unknown config setting 'dead_code_detecton' in .phan/config.php (did you mean 'dead_code_detection'?)`), and a setting that was removed from Phan says when (`backward_compatibility_checks` and `allow_method_param_type_widening` were removed in Phan 6). Nothing in `plugin_config` and no setting starting with `__` is reported, the output file and the exit code don't change, and the new setting `skip_unknown_config_settings_warning` hides the warnings (e.g. for a third party plugin that reads a setting of its own).
- `phan --init` looks for PHP files with the extensions `.inc`, `.module`, `.install`, `.profile`, `.theme` and `.engine` in the directories that it adds to `directory_list` (files starting with `<?php`; not in `vendor`, test and fixture directories or directories starting with a dot), and adds the extensions it finds to `analyzed_file_extensions` (spelled as in the file names, since Phan compares extensions case-sensitively), with a comment. FIFOs, sockets and other files that are not regular files are not opened, and the walk stops after 100,000 directory entries. The config generated for Backdrop CMS (a Drupal 7 fork) only analyzed `.php` files, which hold a third of its code, and the first run reported 1,650 `PhanUndeclaredFunction` for the functions of the `.inc` and `.module` files; there are now 62. The config generated for a project whose PHP files all end in `.php` doesn't change.
- `phan --init` for a project without `composer.json` adds `minimum_target_php_version` (`null`) with a TODO to set it, and TODO comments on `exclude_file_regex` and `exclude_analysis_directory_list` about templates, tests and third party code. When the config already exists, it prints the error and a one-line hint instead of the `--init` part of the help.
- `phan --init` generates a first configuration that analyzes the project's own code and knows the code it uses, for Composer projects and for projects without (usable) Composer autoload information. On 60 real projects (applications built on Laravel, Symfony and Drupal, CMSs such as Joomla, Moodle and Magento, and libraries), the first runs of the generated configs had 155,000 issues instead of 238,200 (their hand-written configs: 130,900), 16,100 instead of 95,400 about undeclared classes, functions and constants (hand-written: 14,000), and 6,900 instead of 72,300 in tests. On QloApps, opencart and concretecms, `--init` no longer fails. Everything is read from composer.json, `vendor/composer/installed.json` and the directory tree: no project code is run, `composer` is not invoked, and the generated config is sorted and the same on every run.
  - Autoload paths and a vendor directory (`config.vendor-dir`) outside of the project directory (`"App\\": "../src/"`, `"../vendor"` in a monorepo) are kept as `../` paths.
  - **`autoload.files`** and `classmap` files are added, with the files that they `require`/`include` with a path known without running them (`__DIR__ . '/x.php'`, `dirname(__FILE__)`, `DIRECTORY_SEPARATOR`), and the directory of a `glob(__DIR__ . '/helpers/*.php')` whose files they require. On Coolify, the 23 helper files of `bootstrap/includeHelpers.php` were missing: 4,696 `PhanUndeclaredFunction`.
  - **The Composer packages are all of the installed ones**: every package of `installed.json` (Composer 1 and 2, `config.vendor-dir`), also those of `require-dev`, with their `psr-4`, `psr-0`, `classmap` and `files` (and the files that a `files` entry includes in its package, as in thecodingmachine/safe). Only the direct requirements were listed before, so Carbon, Symfony components, PSR interfaces, Guzzle promises and `trigger_deprecation()` were undeclared (about 400 issues on each Laravel and Symfony application). The packages of `require-dev` are parsed too, since the analyzed code often uses them (Behat contexts in `src/`, Faker in Laravel's model factories, test helpers): on the 60 projects, selecting only the ones that the code names gave 16,700 issues about undeclared code instead of 16,100, and leaving them all out gave 220,600 issues (76,500 about undeclared code). This costs at most a quarter more time and memory (Krayin; 5-13 % on the largest projects). Packages that Composer installs in the project outside of the vendor directory (composer/installers: `web/modules/contrib/token`) are parsed and excluded from analysis like the others; only the packages of a path repository there (drupal/core in Drupal's repository) are first-party code, and a package symlinked from the vendor directory to first-party code (Filament's `vendor/filament/support`) is not parsed twice. Metapackages, replaced packages, autoload paths that don't exist and autoload paths that `exclude_file_regex` excludes no longer give warnings or contradictory entries. The generated regex for the tests of the packages is now `'^vendor/.*/(tests?|Tests)/'`: it no longer excludes `Test/` directories, which are often namespaces of helpers that other code uses (`SebastianBergmann\CodeCoverage\Test` in PHPUnit). Each package directory is listed (rather than all of `vendor/`): this parsed fewer files and used slightly less memory on Sylius and Coolify, and doesn't parse the stubs that some packages ship (`laravel/fortify/stubs` redeclares the application's classes).
  - `vendor/composer/ClassLoader.php` is parsed (and not analyzed) like `vendor/composer/InstalledVersions.php`, when it exists: `Composer\Autoload\ClassLoader`, which `vendor/autoload.php` returns, was undeclared for code that registers autoload paths of its own (`$loader->addPsr4(...)`; 6 issues on Kanboard). The other files of `vendor/composer` are not parsed (their class names contain a hash, or they run code).
  - **Tests of the project are excluded** with `exclude_file_regex`: the `autoload-dev` directories inside the analyzed directories that are about tests (a `tests`/`Tests`/`test`/`spec`/`Fixtures` component, or files of tests), the patterns of `exclude-from-classmap` that name a directory of tests, fixtures or dependencies (a `Test`, `Tests`, `tests`, `Fixtures`, `fixtures`, `node_modules` or `ThirdParty`-like component, as Magento's `**/Test/Unit/**` and CodeIgniter's `system/ThirdParty/`; not patterns of files, since Composer still autoloads the files of a psr-4 root), and directories named `tests` or `Tests` (or `test` and `spec` with files such as `*Test.php`, `*Spec.php`, `*.phpt`, `*.test`). A directory that `autoload` maps is never excluded. A comment says how to analyze tests. On Sulu, 3,864 of the 4,788 issues were in `src/Sulu/**/Tests`.
  - **Laravel and Symfony applications** also get `config/`, `routes/`, `bootstrap/` (without `bootstrap/cache/`), `database/`, `artisan` and `public/index.php` (Laravel), or `config/`, `migrations/`, `public/index.php` and `bin/console` (Symfony), when they have PHP files, and a comment about the plugins.
  - **Projects without usable autoload information** no longer get a config that analyzes nothing (FreshRSS) or an error (QloApps: "expects composer.json to contain autoload psr-4"): when composer.json has no autoload paths that exist, when there is no composer.json, or when the autoload paths have less than two thirds of the PHP files of an application (not a `library`: Drupal, Joomla, Moodle, Nextcloud), the top-level directories with PHP files and the PHP files at the top level are used, except for directories of tests, generated files (`cache`, `var`, `storage`, ...), documentation, `build` and translations/resources. Copies of other projects inside them are put in `exclude_analysis_directory_list`, and listed in the output so that they can be corrected: nested Composer `vendor` directories, `3rdparty`/`third_party`, directories with the composer.json of a package of another vendor, directories listed in Moodle's `thirdpartylibs.xml`, well-known libraries such as `lib/tcpdf` or `tools/smarty`, and directories with a license file and a README in `lib`/`libs`/`tools`/... `*.tpl.php` templates are excluded, and `.phtml` files are detected like `.inc` and `.module`. The vendor directory no longer needs to exist (`phan --init` warns and continues).
  - This also applies to a small application: the autoload paths need to leave out 10 PHP files (not 50) for the top-level directories to be used. The config generated for YOURLS, whose composer.json autoloads only `includes/`, analyzed 32 of its 50 PHP files and left out `admin/`, `user/` and the `yourls-*.php` entry points; it now analyzes all 50.
  - **PHP versions**: `minimum_target_php_version` is the oldest version that the `"php"` requirement allows, and `target_php_version` the newest one, up to the PHP version that runs `phan --init` (it was the oldest one, without a minimum). `--init-no-composer` and projects whose composer.json has no autoload read the requirement too; Drupal's comes from `drupal/core`. Without a requirement, nothing changes.
  - Of a package that is only required indirectly and has more than 5,000 PHP files, only the parts of its namespace that the parsed code refers to are parsed (the project's code, the packages that require it, its own autoload files, and the kept parts themselves, read with PHP's tokenizer, to a fixpoint; on Relaticle and Krayin, the first run is identical to one with the whole package): google/apiclient-services (38,000 files for all of Google's APIs) made the first run of Relaticle take 125 s and 10.7 GB; with `Gmail` and `Calendar` only, as in the hand-written config, it takes 66 s and 5.6 GB, like the hand-written config.
  - `enable_class_alias_support` is set when the code calls `class_alias()` with literal class names (Moodle declares `moodle_url`, `html_writer`, ... this way: 40,000 `PhanUndeclaredClassMethod` without it).
  - `processes` is 4 for a project with 1,000 or more PHP files when the `pcntl` extension is loaded (Phan stops with an error for more than one process without it, e.g. on Windows).
  - `phan --init` prints what it found and a summary: the first-party directories and files, the Composer packages (direct, indirect, and left out), what was excluded as tests or third-party code, the plugins (and why LaravelPlugin), the PHP versions, and the next command. `exclude_file_regex` is written with one alternative per line, with a comment for each. It takes under a second on the largest of these projects (Magento, Moodle) when their files are in the file system cache.
- Warn on stderr when a directory of `directory_list` yields no files to parse although it contains PHP files: when `exclude_file_regex` matches the directory or one of its subdirectories (it is also matched against the paths of directories, so `'@packages/[^/]+/(?!src/)@'` excludes all of `packages/` by matching `packages/core/`), or when its PHP files have extensions that are not in `analyzed_file_extensions` (e.g. `.inc`). The documentation of `exclude_file_regex` explains how it applies to directories.
- When `enable_class_alias_support` is false, the issues about an undeclared class that a `class_alias('Original', 'Alias')` call with literal arguments in the global scope creates suggest enabling it: `PhanUndeclaredClassMethod Call to method make from undeclared class \Core (Did you mean to set 'enable_class_alias_support' => true in the config (while it is false, Phan ignores the class_alias() call at .phan/aliases.php:2 that creates this class))`.
- `PhanPossiblyUndeclaredVariable` is no longer reported for a variable that is assigned under conditions on another variable and read where those conditions are known to hold: `if ($event === 'push') { $branch = ...; } if ($event === 'pull_request') { $branch = ...; $action = ...; } if (!in_array($event, ['push', 'pull_request'])) { return; } use($branch);`, `if ($event === 'pull_request' && $action !== 'closed')`, `if ($id !== 0) { $name = ...; } ... if ($id !== 0) { use($name); }` (for a parameter `$id`), `if ($isCopyable) { $label = ...; } ... $isCopyable ? $label : null`.
  - For each branch of an `if` statement that leaves the variable undefined, Phan records the tests of local variables in the conditions that lead to it (truthiness, `===`, `!==`, `==` and `in_array()` being false, with literals, `true`, `false` and `null`, combined with `!`, `&&` and `||`). The variable is treated as defined where every one of those cases is impossible for the current types of the tested variables (e.g. `$event` is `'push'|'pull_request'`, `$id` is `non-zero-int`, `$isCopyable` is `true`).
  - Only tests of variables that have the same value everywhere in the function are used: parameters passed by value that are never modified, and local variables that are assigned once, by an assignment statement of the function body itself or of the body of a `try` statement of the function body (not in a branch, loop, `catch`, `finally` or expression), before they are used. (Where such an assignment may not have run, e.g. in `catch` or after a `try` whose `catch` proceeds, the variable is possibly undefined and its tests are not used.) Such a variable must not be a reference or be referred to (`=&`, `foreach (... as &$v)`, `[&$a] = ...`, `use (&$x)`), be `global` or `static`, be unset, or be passed to any call other than a call by name of an internal function that takes it by value (when no user-defined function with that name exists): a user-defined function or any method may be another declaration at run time than the one Phan sees. Nothing is tracked in a function with `$$name`, `extract()` or `parse_str()` (also through `use function ... as`), `eval()`, `include`/`require`, `goto`, or a by-reference return (`function &gen()`), or in the global scope. A variable that the function may unset is always reported. This also works with `--quick`.
  - 64 fewer issues for Coolify (its webhook controllers, `Application::generateGitImportCommands()` and others), 21 for Filament, 5 for Nextcloud, 2 for TYPO3, 2 for Matomo and 1 for Snipe-IT, and no new ones.
- Support `@param-out T $x` (also `@phpstan-param-out`, `@psalm-param-out` and `@phan-param-out`), as PHPStan and Psalm do: after a call, the argument of a parameter passed by reference (a variable, a property, a static property or an array element) has the type T, instead of the type of the parameter and of what the function assigns to it. Composer's `Preg::isMatch($re, $s, $m)` (`@param-out array<int|string, string|null> $matches`) left `$m` as `?array`, and every `$m[1]` was `PhanTypeArraySuspiciousNullable`: 281 of Composer's 688 issues are gone (437 are left). 30 are added, mostly `PhanTypeMismatchArgumentNullable` for a group passed to a parameter that does not accept null, since the annotation says that a group can be null (Composer's PHPStan extension for composer/pcre infers which groups cannot be). On TYPO3, 20 issues are added for `BackendUtility::workspaceOL()` and `PageRepository::versionOL()`, whose `@param-out false|array|null $row` says that the record can be `false` or `null` afterwards.
  - This applies to calls of functions, static and instance methods, constructors (`new`), closures and first-class callables, with named arguments, and to variadic parameters (`@param-out int ...$values`). The annotation is inherited by a method that overrides one without an `@param-out` of its own, as `@param` is. The type can use the template types of the function or of the class, which are resolved for the call from the arguments as they are passed and from the type of the object (`@param-out list<T> $out`; `int|string` for an object of type `Box<int>|Box<string>`; for an object without template arguments, the default or the bound of the template type of the class, else `mixed`; for one of the function that is not known, its bound: without one, the annotation is not used for the call; a template type of the caller is kept), and `static`, which is the class of the call.
  - A property passed by reference (`$this->prop`, `$obj->prop`, `self::$prop`) has the type of the annotation in the rest of the scope, as after an assignment of a value of that type: its declared type does not change, and a type that is not compatible with the declared type is reported (`PhanTypeMismatchArgumentPropertyReference`) and leaves the declared type.
  - A call with `?->` on something that can be null may not happen: the argument may also keep what it had before, and a variable that the call would define is possibly undefined after it. A call of a generator (also a generator method that may be overridden) does not run its body yet: the argument may keep what it had (null included; a variable that the call creates is null) or get the type of the annotation later.
  - A call that may call one of several functions or methods (an object of type `A|B`, a union of closures, `new $class(...)` with several classes, a method name with several known values) gives an argument the union of their types, if each of them has an `@param-out` for it; otherwise it is analyzed as without the annotations. Each of them checks the arguments as they are passed: the types of the annotations are assigned after all of them.
  - The type of the annotation is checked against the declared type of a property (`PhanTypeMismatchArgumentPropertyReference`), not against what the property is known to be before the call (e.g. null).
  - `@phan-param-out` takes precedence over `@phpstan-param-out` and `@psalm-param-out`, which take precedence over `@param-out`. An `@param-out`, `@phpstan-param-out` or `@psalm-param-out` whose type Phan cannot read completely (a conditional type, an unknown type alias) is ignored, without an issue except for `@psalm-`. An annotation (of any of the forms) whose type names a class that is not declared is ignored too. `@phan-ignore-reference` on the same parameter takes precedence, and a variable that the call defines is defined afterwards. In the body of the function, the parameter still has the type of `@param`, and the body is not checked against the annotation.
  - New issue types: `PhanCommentParamOutWithoutRealParam` for an `@param-out` of a parameter that does not exist, and `PhanCommentParamOutOnNonReferenceParam` for one of a parameter that is not passed by reference. A property passed by reference is checked against the type of `@param-out` instead of the type of the parameter (`PhanTypeMismatchArgumentPropertyReference`). A `use` statement for a class that is only named in an `@param-out` type is no longer `PhanUnreferencedUseNormal`, and a template type that is only used in an `@param-out` type is no longer `PhanTemplateTypeNotUsedInFunctionReturn`.
- Plugin API: `analyzeWithPluginRecursionLimit(Context $context, CodeBase $code_base, int $max_depth)` of `Method` and `Func` (`Analyzable`) lets a plugin analyze the body of a function or method on demand with its own limit of recursion, instead of `analyze()`, which is limited by `maximum_recursion_depth` (default 2). The depth of these calls is counted separately: a call is not blocked by Phan's depth and does not use any of it, so Phan's own analyses inside the body (with the types of the arguments) are done as at the depth Phan was at. The parameters have their declared types in the body, also when the call is made while Phan analyzes a function with the types of the arguments. The plugin's `$max_depth` is its protection against infinite recursion. ([#5706](https://github.com/phan/phan/issues/5706))
- `ArrayObject`, `ArrayIterator` and `SeekableIterator` are generic (`ArrayObject<TKey, TValue>`), as in PHPStan and Psalm. For an `ArrayObject<string, Foo>`, `$o['k']`, `offsetGet()` and `foreach ($o->getIterator() as $k => $v)` give `Foo` (and `string` keys), `getArrayCopy()` is `array<string, Foo>`, and `offsetSet()` and `append()` check the value; the same for `current()`, `key()` and `foreach` of an `ArrayIterator<int, string>`, and for a class with `@extends ArrayObject<int, Foo>`. The template types default to `mixed`, so an `ArrayObject` without template arguments and a class that extends one without `@extends` are not checked against them (and are not `PhanGenericMissingParameters`). Not yet: the template arguments are not inferred from the constructor's argument, a `foreach` directly over an `ArrayObject<K, V>` does not use them, and `$o['k'] = $v` is not checked against `TValue`. ([#5730](https://github.com/phan/phan/issues/5730))

Performance improvements:
- Configure the internal functions and the methods of internal classes that plugins know about (return type overrides, function call analyzers) when the analyzed code first uses them, instead of loading all of them at the start of the analysis phase. The built-in plugins mention about 200 functions and the `Closure`, `ReflectionClass` and `ReflectionFunction` classes, and most runs call few of them. Plugins can use `CodeBase::whenFunctionIsLoaded()` and `CodeBase::whenInternalClassIsLoaded()` for the same purpose. The new `HandleLazyLoadInternalMethodCapability` is the counterpart of `HandleLazyLoadInternalFunctionCapability` for the methods of internal classes loaded during the analysis phase: `CallableParamPlugin` uses it to check the callable and class-string parameters of those methods (e.g. `Closure::fromCallable()`), which previously had no checks when the class was loaded during analysis ([#5626](https://github.com/phan/phan/issues/5626))
- Enable `lazy_inherited_methods` by default: the copies of methods inherited from classes declared in files excluded from analysis (e.g. a test framework's base classes) are created on their first lookup instead of when the class is loaded. The option still disables itself in the modes it does not support (daemon mode and the language server, dead code detection or reference tracking, `--analyze-twice`, `--analyze-until-convergence`, a plugin implementing `AnalyzeMethodCapability` without `AnalyzeMethodSkipsInheritedCopiesCapability`), now silently unless it was set to true explicitly in the config or with `PHAN_LAZY_INHERITED_METHODS=1`; `--phase-timings-json` records the reason either way. Set it to false to turn it off. A week of CI runs on a large codebase with the option on reported identical issues at 20-25 % less wall time and 40 % less peak memory
- Keep PHP's cycle collector disabled in daemon mode and the language server, as it already is for ordinary runs. It was re-enabled there for the fallback without `pcntl`, which creates reference cycles when it clones the code base for a restore point, but that fallback collects them itself once per request (the language server fallback now does too), and the forked analysis processes exit after one request. With automatic collection on, every collector run walked the millions of possible roots left by the parse phase to free a few thousand cycles: on a local benchmark the daemon took 56 s instead of 24 s to start listening and 26 s instead of 6.7 s per request, at the same peak memory
- Cache the hash of an AST node (`ASTHasher::hash()`) in a `WeakMap` instead of a dynamic property of the node. PHP allocates a property table of 376 bytes for the first dynamic property of an object, and the hash was the only dynamic property of most of the nodes that had one: in Phan's analysis of itself, 27 % of the nodes of an analyzed file had a dynamic property, and 5 % do now. The saving in peak memory is small (2 MB of 724 MB for that run), because few of those nodes are alive at the same time. A modified clone of a hashed node no longer keeps the hash of the original node ([#5638](https://github.com/phan/phan/issues/5638))

Bug fixes:
- A method call on `$this->prop` that the declared type of the property lacks is not `PhanUndeclaredMethod` when a method of the class assigns the property a value whose type intersects the declared class with a type that has the method, e.g. `$this->foo->expects(...)` for a property declared as `Foo` that `setUp()` assigns `$this->createMock(Foo::class)` (`MockObject&Foo`); the method of that type is used for the call. Since the declared type of a property is no longer changed by assignments, this PHPUnit pattern was reported. This is only done when the method is not found, for the declared type of the property (not after an assignment to it in the same method), and only for assignments in the methods declared in the class whose value is a call without variables other than `$this` of functions and methods with declared return types (so that the result does not depend on the order of the methods and of the files).
- The assigned intersection type of `$this->prop` (e.g. a PHPUnit mock) is also found when a parent class assigns the property (in `setUp()` of a base test class, for a property that is not private to that class), when the arguments of the call read properties of `$this` with declared types (`$this->getMockBuilder(Foo::class)->setConstructorArgs([$this->task])->getMock()`), and when it is assigned through a local variable (`$mock = $this->createMock(Foo::class); $mock->method(...); $this->foo = $mock;`) that is assigned only once, in a statement before the one that reads it, and not otherwise used than as the object of method calls and property accesses. In quick mode, the file of a parent class is parsed again for this (only when the method is not found on the declared type).
- A call of a method that no declared class of an intersection type has is reported as `PhanUndeclaredClassMethod` for the class of the intersection that is not declared, instead of `PhanUndeclaredMethod` for the declared class: `$x->expects()` for `/** @var Foo&MockObject $x */` without an import of `MockObject` is `Call to method expects from undeclared class \App\MockObject`, not `Call to undeclared method \App\Foo::expects`. The same goes for `$x?->m()`, `$x::m()` and a type made by `instanceof` of an undeclared class. A method that a declared class of the intersection has is not reported, as before.
- The search of the files for class declarations (for `@phpstan-param`, `@phpstan-var` and `@phpstan-return` with a name that may be an alias) only takes a name after `class`, `interface`, `trait` or `enum` that is followed by `{`, `extends` or `implements` (or `:` after the name of an enum). The word after `class` in prose ("this class handles requests" in a comment or a string) was taken as a declared class, so an annotation that named it was used, and its class was reported as undeclared, instead of the annotation being ignored.
- `LaravelPlugin` uses the framework's base configuration (Laravel 11 and newer) also for an application with the older `bootstrap/app.php` that creates the application with `new Application(...)` instead of calling `Application::configure()`, as the framework does: it merges its base configuration for any bootstrap unless `bootstrap/app.php` calls `dontMergeFrameworkConfiguration()`. Such an application without `'aliases'` in `config/app.php` got none of the default facade aliases, and every call through `\Log`, `\DB` or `\Auth` was `PhanUndeclaredClassMethod`. An application that extends the container, or has no `bootstrap/app.php` that can be parsed, still does not use the base configuration.
- `phan --init` also adds the top-level directories with PHP files when the autoload paths of `composer.json` leave out 500 or more of the project's PHP files, even if they cover two thirds of them. The include-style pages and function libraries of a large application whose autoload paths cover only its newer classes were neither parsed nor analyzed, so the functions they define were `PhanUndeclaredFunction` and the pages were never checked.
- A variable that a closure captures by reference (`use (&$var)`) and modifies has, after the closure expression, the types it had before and the types it has at the end of the closure's body, without literal values. It kept the type it had before, so `$list = []` followed by a closure that does `$list[] = $x` left `$list` as `array{}` and `$list[0]` was `PhanTypeInvalidDimOffset`, and `$obj = null` followed by a closure that assigns an object left a method call on `$obj` as `PhanNonClassMethodCall`. (Assignments in the closure that are followed by an early `return` are not seen.)
- With `ignore_undeclared_variables_in_global_scope`, a write through an undeclared variable in the global scope is no longer reported: `$x->prop = 1;` is no longer `PhanTypeExpectedObjectPropAccessButGotNull` (the variable may be an object that the including file defined), `$x['k'][] = 1;` is no longer `PhanUndeclaredVariableDim`, and `$x .= 'a';` is no longer `PhanUndeclaredVariableAssignOp`. Inside functions, and without the setting, these are still reported.
- `LaravelPlugin` reads the facade aliases of a `config/app.php` that removes some of them with `->forget([...])`, `->except([...])` or `->only([...])` on `Facade::defaultAliases()` (with literal keys). Such a call made the whole value unknown, so no alias was loaded and every call through a facade alias (`\DB::`, `\Log::`, ...) was `PhanUndeclaredClassMethod`.
- `phan --init` at the levels that enable `enable_include_path_checks` (1 to 3) also sets `include_paths` to `['.', \Phan\Config::getProjectRootDirectory()]`, so a relative path in `require`/`include` is looked up in the project root as well as in the directory of the including file. PHP looks up a relative path in the working directory of the script (`.` in PHP's `include_path`), which is usually the project root, but Phan resolves `'.'` in `include_paths` to the directory of the including file, so a generated config gave `PhanMissingRequireFile` for every `require 'includes/file.php'` made from a file outside the project root. A file that exists in neither directory is still reported.
- The value parameters of the phpredis `Redis` methods that the extension declares `mixed` (the values and members of `set()`, `setex()`, `hSet()`, `rPush()`, `sAdd()`, `zAdd()`, `zScore()` and others) are `mixed` in Phan's signature map instead of `string`: values are serialized or converted by the extension, so `$redis->set('k', time())` and `$redis->setex('k', 60, $array)` no longer give `PhanTypeMismatchArgumentInternal` or `PhanTypeMismatchArgumentInternalProbablyReal`.
- A call of a named function (`hash('sha256', $s)`) no longer makes a class type with the name of the function: the check whether the called value is `mixed` or a callable with an unknown signature looked up the type of the function's name as a class name. Because class types are shared by case-insensitive name, a later `Hash::extract()` of the undeclared class `Hash` gave `PhanUndeclaredClassMethod ... from undeclared class \hash`, and with `--processes N` the spelling depended on which files a process had analyzed before.
- A `mixed` variable is still `mixed`, not `?mixed`, after a null check whose branches are merged (`isset($p) ? $p : null`, `if (isset($p)) {...}`, `is_null($p)`, `$p === null`, `$p !== null`): the union of `non-null-mixed` and `null` is `mixed`. A use of the variable after the check no longer gives `PhanTypeArraySuspiciousNullable` (or `PhanPossiblyUndeclaredProperty` in strict mode) for `?mixed`. An explicit `@param ?mixed` still does. In a union with other types, `mixed` (or `non-null-mixed` and `null`) includes null, so null is not added to the other types: `array{k:int}|mixed` with `null` is not `?array{k:int}|?mixed`.
- A falsey check of a `mixed` value after a check of one of its elements (`if (!empty($m['key'])) { ... } if (!empty($m)) { ... }`, or `$m['key']` and `array_key_exists()` in the condition) no longer makes it nullable after the branches are merged: the empty array of the falsey branch is merged with the array shapes of the element checks into a shape with only optional fields (`array{key?:...}`), which also includes the empty array, so the union is `mixed` again. `$m['other']` was `PhanTypeArraySuspiciousNullable`.
- A global variable that the file does not assign (e.g. one set by a file that includes it) no longer keeps the type of a check of its element after an `if` without `else`: after `if (!empty($project['x'])) { ... }` (or `if (empty($project['x']))`), `$project` was a `non-empty-array` also on the path where the condition was false, and because the global scope is shared between files, that type was used in the files analyzed later (false positives such as `PhanTypeMismatchArgumentInternal` for `strlen($project)` in another file). It is now `mixed|non-empty-array`, as `is_string($x)` gives `mixed|string`.
- An `@param-out` type that uses a template type that the method declares itself with the name of a template type of its class (`PhanTemplateTypeShadowsClass`: `@template T` on a method of a class with `@template T`) uses the type inferred from the arguments, as `@return T` does: `$box->copy('x', $out)` for `@param-out T $out` gave `$out` the type of the class's template argument (`int` for a `Box<int>`, `mixed` for a `Box`) instead of `'x'`.
- A nullable generic array type with a template type (`?array<T>`, `?T[]`, `?list<T>`, `?non-empty-array<T>`) is still nullable when its template type is replaced, in `@return`, `@param-out`, `@var` of a property and the result of a function with `@template`: `@return ?array<T>` of a method of `Box<int>` is `?int[]`, not `int[]`. A use of the result that does not accept null may now be reported (e.g. `PhanTypeMismatchArgumentNullableInternal`). `?array<K, T>` with a key template type, `?array{a:T}` and `?iterable<T>` already kept it.
- A template type of a function that is inferred from an argument whose class inherits from the generic class of the parameter (`@param Box<U> $box` called with a `FloatBox` that has `@extends Box<float>`, or with a class that has `@implements` for a generic interface) is the template argument of that `@extends` or `@implements`, also through several levels of inheritance and through a generic subclass that passes its own template type on (`@template V` with `@extends Box<V>`, called with `PassBox<bool>`). Nothing was inferred from a subclass without template arguments, so the function's own default or nothing was used (`unwrap($float_box)` was `int` for `@template U = int`), and a generic subclass gave its own template argument in the same position (`SecondBox<bool, string>` with `@extends Box<B>` gave `bool`, not `string`). A subclass without `@extends` gives the default of the parent class (else its bound, else `mixed`), as the parent class without template arguments does.
- A template type of a function that is inferred from an argument of a generic class type without template arguments (`@param Box<U> $box` called with a `Box`) is what that class type gives the template type of the class: its default (`@template T = string`), else its bound (`@template T of Countable`), else `mixed`. Nothing was inferred, so the function's own default (`@template U = int`) or nothing was used: `unwrap(new Box())` was `int` for a class with `@template T = mixed`. A subclass of the generic class is unchanged.
- An `@param-out` type that uses a template type of the class is used for a call on an object of the class without template arguments (`$box->fill($out)` with `$box` a `Box`) when the template type has no default and no bound: the template type is `mixed`, so `@param-out array<T> $out` gives `array`. The annotation was not used, and the argument had the type of the parameter and of what the method assigns (`array{}|mixed`).
- An assignment to an offset of a property without a declared type (no native type and no `@var`) that holds a non-null object in the scope of the assignment no longer adds array types to the property: after `$this->container = new Box(); $this->container['svc'] = new Svc();` (`Box` implements `ArrayAccess`, as a Pimple container does), `$this->container` was `\Box|array<string,\Svc>` in the other methods, and `$this->container['db']->table('x')` was `PhanUndeclaredMethod Call to undeclared method \Svc::table`. Also for static properties (`self::$c['x'] = ...`). A property that may be an array or null, or whose type is not known, gets the array types as before.
- A falsey check of a `mixed` value (`if (!$m) { ... }`, `empty($m)`, ...) no longer makes it nullable after the branches are merged: `$m` was `?''|?'0'|?0|?0.0|?array{}|?false|?non-empty-mixed` after the `if`, and `$m['key']` was `PhanTypeArraySuspiciousNullable`. A union of `non-empty-mixed` with every falsey value is now `mixed`. Inside the branches, `$m` is narrowed as before.
- `new C()` of a generic class is the type `\C`, not `\C<mixed>`, when no template argument was inferred and each template type of `C` is `mixed` without template arguments (a default of `mixed`, or no default and no bound). `\C<mixed>` behaved like `\C` but was a different type: `return new C();` for a declared `C&I` was `PhanTypeMismatchReturn` instead of `PhanTypeMismatchReturnSuperType`. A template argument that is inferred, or a default or bound that is not `mixed` (`new Box()` with `@template T = int` is `\Box<int>`), is kept.
- A method or property that an `@internal` class has through `@mixin` is no longer reported as `PhanAccessMethodInternal`/`PhanAccessPropertyInternal` because of the `@internal` of that class: it is internal only if it is `@internal` itself (the `@internal` of the class with `@mixin`, or of the mixin class, is about using that class), and then it belongs to the namespace and package of its declaration in the mixin (e.g. the methods of `Expectation` that Pest calls on `PendingArchExpectation`, an `@internal` class of pest-plugin-arch with `@mixin Expectation`). Members declared on the `@internal` class itself are reported as before.
- Comparing an `iterable` with an array (`$iterable === []`) is no longer reported as `PhanTypeComparisonToArray`/`PhanTypeComparisonFromArray`: an `iterable` can be an array.
- `xdebug_info()` takes an optional `$category` (Xdebug 3.1+): `xdebug_info('mode')` was reported as `PhanParamTooManyInternal`.
- With `--analyze-twice` (and `--analyze-until-convergence`), the body of a function or method is analyzed again in pass 2 with the types of the arguments of a call, also when pass 1 already analyzed it with the same types. Pass 2 skipped it, so the issues that only that analysis finds were missing (pass 1 discards its issues), even when reported without `--analyze-twice` (`call_foo(42)` of `function call_foo($x) { return $x->foo(); }` gave no `PhanNonClassMethodCall`), and the body was not analyzed with what pass 1 had inferred since (e.g. the type of a property that is assigned in a function analyzed after the call). With `--analyze-twice`, this adds back 3 issues for Composer and 39 for Livewire that a single pass reports, and makes the analysis 4% to 9% slower (Phan, Grav, Composer, Livewire). ([#5706](https://github.com/phan/phan/issues/5706))
- A truthiness check of a value whose real type cannot be falsey no longer widens its type after the check: after `if ($x && $x->ok()) { ... }` (also `!$x`, `empty($x)`, `||`, ternaries and loop conditions) on a `Foo $x` or `$x = new Foo()`, `$x` was `?''|?'0'|?0|?0.0|?\Foo|?array{}|?false` in some forms (e.g. inside another block), and passing it to a `Foo` parameter was `PhanTypeMismatchArgumentNullable`. In the branch where `$x` is falsey, `$x` now keeps its type. Types that can be falsey, types only known from phpdoc and possibly undefined variables are narrowed as before.
- In the body of a trait, a method, property, static property or class constant used on `$this`, `self` or `static` that the trait does not declare is no longer reported as undeclared (`PhanUndeclaredMethod`, `PhanUndeclaredStaticMethod`, `PhanUndeclaredProperty`, `PhanUndeclaredStaticProperty`, `PhanUndeclaredConstantOfClass`) when at least one class uses the trait (also through another trait) and every such class has the member: declared, inherited (not a private member of an ancestor), from `@method`/`@property`, or handled by `__call`/`__callStatic`/`__get`/`__set`. The member still has no type. It is reported as before when no analyzed class uses the trait, when one of the using classes lacks the member (the subclasses of an abstract using class are not checked), and for `parent::` and other receivers.
- With dead code detection, a member of `$this`, `self` or `static` in the body of a trait that is not reported as undeclared because every class using the trait has it is now a reference to that member of each using class (read or write for a property), so it is no longer reported as unreferenced (`PhanUnreferencedPrivateMethod`, `PhanUnreferencedPublicProperty`, `PhanUnreferencedPublicClassConstant`, ...); and such a method call no longer marks every method of the same name in the code base as referenced (with `dead_code_detection_prefer_false_negative`), so an unrelated method that nobody calls is reported again.
- A redundant check of a value whose real type cannot be null (or false) no longer adds null (or false) to its type after the check: after `if ($x !== null) { ... }` (also `=== null`, `!= null`, `is_null()`, `isset()`, `!== false`) on a parameter `Foo $x`, `$x` is still `Foo`, not `?Foo`, and passing it to a `Foo` parameter is no longer `PhanTypeMismatchArgumentNullable`. A type that is only known from phpdoc is narrowed to null as before.
- `exclude_file_regex` sees the same relative path for a file whatever the spelling of its `directory_list` entry: with `'directory_list' => ['.']` (or `'./src'`), the paths it was matched against started with `./` (`./skip/a.php`), so a regex anchored at the start such as `'@^skip/@'` excluded nothing, although `--dump-parsed-file-list` prints `skip/a.php`. The leading `./` is now removed before matching (on Windows, after `\` is replaced with `/`). A regex that was written for the old paths (`'@^\./skip/@'`) still matches them.
- A function of the current namespace or one imported with `use function` that has the name of a global function, such as `NS\in_array()` or `NS\is_string()`, is no longer analyzed as that global function in a condition: `if (!in_array($e, ['a'])) { return; }` narrowed `$e` to `'a'`, and `if (!is_string($v)) { return; }` narrowed `$v` to `string`, whatever the namespace's function does. (`use function in_array as contains;` is still the global function.)
- A read of a variable that a loop body assigns later is `PhanUndeclaredVariable` again when the first iteration always reaches it before the assignment: `foreach ($list as $item) { echo $name; $name = $item; }`. (Since 6.1.0-dev, such a read was assumed to be set by an earlier iteration.) The read must be in one of the statements at the start of the body before any statement that can leave it (`continue`, `break`, `return`, `throw`, ...), outside of `if`, `switch`, `match`, `try`, nested loops, closures and the right side of `&&`, `||` and `??`; `$x ?? $default` and `isset($x)` are not reported. Other reads of such a variable are reported as before (only when no iteration can set it).
- `PhanTypeMismatchPropertyByRef` (and `PhanTypeMismatchPropertyRealByRef`) for a property passed to a parameter by reference: a condition that narrows the parameter in the function (`if (empty($element['children']))`) is not an assignment to the property and is no longer reported; an incompatible assignment is reported at most once per call for each of the two issue types (the first one); and nothing more is reported when the call already reports that the type of the parameter is incompatible with the property (`PhanTypeMismatchArgumentPropertyReference`). The expression of an assignment through an argument passed by reference is shown instead of `(unknown)`. Since parameters passed by reference keep their declared types in the analysis of the function with the arguments of a call (6.1.0-dev), Moodle got 34 such lines for 7 calls.
- `PhanTypeMismatchArgumentPropertyReference` and `PhanTypeMismatchArgumentPropertyReferenceReal` number the arguments from 1, like the other argument issues (`Argument 1 is property ...` for the first argument; it was `Argument 0`).
- `isset($x)`, `empty($x)` and `$x ?? ...` in a condition treat a variable that a loop assigns (and that is not assigned yet on the path) like a variable that does not exist, as before 6.1.0-dev: `if (!isset($course) || ...) { $course = ...; }` in a loop no longer leads to `PhanPossiblyUndeclaredVariable` where the conditions are related.
- Fix Phan terminating on a PHP warning or notice of a call that is silenced with the `@` operator. Phan's error handler looked for `error_reporting() === 0` to recognize `@`, which is never the case since PHP 8.0 (inside of `@`, `error_reporting()` is the mask of the fatal error types), so e.g. a failed `@file_get_contents()` or `@unlink()` in Phan or in a plugin ended the run with a backtrace. The handler now ignores an error whose level is excluded from `error_reporting()`.
- Fix a crash (`TypeError`) of unused variable detection (`unused_variable_detection`) for a variable with a numeric name, such as `${'123'} = 1;`.
- A variable that a loop assigns is visible at the start of the loop body on the iterations after the first one (`for`, `foreach`, `while` and `do`-`while`). Reading a variable in one `case` of a `switch` (or a branch of an `if`) that another `case` assigned on an earlier iteration, as a state machine does, was reported as `PhanUndeclaredVariable`, and the variable was inferred to be `null`, which caused more false positives where it was used (`PhanTypeMismatchArgumentInternalReal`, `PhanTypeInvalidRightOperandOfNumericOp`, `PhanTypeSuspiciousEcho`, ...): 77 lines in PHPTAL, 9 in Backdrop. Such a read is not reported, and its type is unknown. Before the body is analyzed, Phan collects the names of the variables that the body assigns (with `=`, `=&`, `??=`, `list()`, `foreach`, `catch`, `static`, `global` and `use (&$x)` of a closure; not `.=`, `++` and the like, which read the variable first, and not in closures, arrow functions or classes in the body); the body is still analyzed once. These are still reported:
  - `PhanUndeclaredVariable` for a read of a variable that no path through the body to the next iteration assigns: one that is only assigned before a `return`, `throw`, `break` (or `break 2`, etc.), `exit`, `continue 2` or a call of a function that never returns (also when the body always ends with one of these), or that is `unset()` before the end of the body, and any such read in a loop whose condition is a constant that is always false (`do { ... } while (false);`). A `continue` reaches the next iteration of the loop it targets; `break` and `continue` in a `switch` in the loop body count the `switch` as PHP does. This is the same for a read of the variable as an array (`$prev['id']`), an object (`$prev->id`, `$prev->m()`), an argument, in `compact()` and in `use` of a closure, and it follows the same rules as the read of an undefined variable (not reported in the global scope with `ignore_undeclared_variables_in_global_scope`, and not for `$x ?? $default` in the global scope or `$x ??= $value`).
  - `PhanPossiblyUndeclaredVariable` for a read after a conditional assignment in the same iteration (`if ($c) { $y = 1; } echo $y;`), and for a read after the loop.
  - `PhanUndeclaredVariable` for a variable that the loop does not assign (or that only a closure in the loop assigns).
- When the body of a function or method is analyzed again with the types of the arguments of a call (outside of quick mode), a parameter passed by reference keeps its declared type, as a parameter passed by value does, instead of taking the type of the argument. The body was checked against the declared types with the argument's type: `PhanImpossibleTypeComparison` for `if ($list === null)` with `?array &$list` when an array was passed, `PhanTypeMismatchGeneratorYieldValue` for yielding an element of `@param TList $list` from a `@return Generator<T>` (30 lines in Latte), and the same `PhanPartialTypeMismatchArgument` reported twice with two different types for a recursive call. An undeclared parameter passed by reference still takes the type of the argument, with `static` resolved in the caller: passing `$this` to `function f(&$argument)` made `$argument` the type `static` in `f()`, reported as `PhanContextNotObject` ("Cannot access static when not in object context") for every use (31 lines in Backdrop).
- A property passed to a parameter passed by reference whose type is a template type is checked against the bound of the template type: `self::walk($this->children)` with `@template TList of array<T>|null` and `@param TList $list` was reported as `PhanTypeMismatchArgumentPropertyReferenceReal` (21 lines in Latte).
- A template type that is not used in the parameters is inferred through the bound of another template type that is used in them: `T` for `@template TList of array<T>` and `@param TList $list`, with `@return Generator<T>`. This was reported as `PhanTemplateTypeNotDeclaredInFunctionParams` (and `TList` as `PhanTemplateTypeNotUsedInFunctionReturn`), and `T` was `mixed`.
- A value of a template type whose bound includes `null` (`@template T of array|null`) can be passed where `null` is not accepted (as for `array_filter($list)` after `if ($list === null) { return; }`, since Phan can't remove `null` from the template type). It was `PhanTypeMismatchArgument` or `PhanTypeMismatchArgumentInternal`. `?T` is still checked.
- `return;` (or `return $value;`) in a generator that returns by reference (`function &walk(): Generator`) is not `PhanTypeNonVarReturnByRef`: the yielded values are references, and PHP does not emit a notice for the returned value.
- A template type is not inferred from the types of an argument that another type of the union type of the parameter accepts: `null` for `@param T|null $identity`, an `Entity` for `@param TCollection|Entity|null $data`, an array for `@param T|array|class-string<T>|null`, and, for the template type itself, a class name for `T|class-string<T>`, a list for `T|list<T>` or a closure for `(callable(T): bool)|T` (from which the template type is inferred). If nothing is left, the template type is not inferred from that argument. These were reported as `PhanTemplateTypeConstraintViolation` for a template type with a bound (`setIdentity(null)` on Yii's `User`, Shopware's `JsonEntityEncoder::encode($entity)`, Craft's `normalizeCondition($array)`). (The type of the default value of a parameter is not such a type: `@param T $x = []`.) An argument that no type of the parameter accepts is still reported. In a union of template types where one has a bound (`@param TReason|TPromise $reason` with `@template TPromise of PromiseInterface`, Guzzle's `Create::rejectionFor()`), that template type only gets the argument types that satisfy its bound when another of them can take the rest: an exception or a string was `PhanTemplateTypeConstraintViolation`.
- A method that a generic class re-declares without a return type (or with `{@inheritDoc}`) and that gets its return type from an interface or a parent class returns the template types of its class mapped for a subclass: `$this->first()` in a subclass with `@extends ArrayCollection<string, Suite>` was the raw `T` of `ArrayCollection`.
- `@mixin` on an interface: the methods copied from the mixin class are no longer abstract methods of the interface, and a class implementing the interface no longer inherits them (as for `@phpstan-require-extends`). A class that extends the mixin class and implements the interface (Laravel models implementing an interface with `@mixin Model`) no longer gets `PhanAbstractStaticMethodCall` for `Workspace::query()`, and a class that implements the interface and declares one of the mixin's methods (Laravel's `Eloquent\Builder` implementing a contract with `@mixin Query\Builder`) is no longer checked against it, so its subclasses no longer get `PhanParamSignatureMismatch`. Calls through a value of the interface type still find the mixin's methods and properties (`TheInterface::method()` for a static method is still `PhanAbstractStaticMethodCall`). A method of a class implementing the interface is not checked against the interface's `@mixin` methods. A class implementing the interface without having the methods (or `__call()`) now gets `PhanUndeclaredMethod` for them.
- A real method or property that a class declares or inherits takes precedence over a copy from a `@mixin` (of the class, a parent class, a trait or an interface), whichever is imported first. A trait with `@mixin Base` (to say that the using class is a `Base`) used by a subclass of `Base` replaced the methods that the subclass inherits from `Base`: a method returning `static` returned `\Child|static`, reported as `PhanParamSignaturePHPDocMismatchReturnType` (Craft's `NestedElementTrait` with `@mixin Element`). The `@mixin` of a class also takes precedence over a `@mixin` copy that it inherits (an interface with `@mixin EloquentBuilder` extending an interface with `@mixin QueryBuilder`).
- `@mixin Builder<TRelatedModel>` keeps its template arguments: the methods and properties copied from `Builder` use `TRelatedModel` in place of the template types of `Builder`, so `$category->products()->firstOrFail()` on a `HasMany<Product>` is a `Product`, not `TModel`. With `@mixin Builder` (no template arguments), the template types of `Builder` are `mixed` instead of a template type that the class does not have. In the parameter types of a method copied from a `@mixin`, `static` is the mixin class (the object that the call is forwarded to): `@param Closure(static): mixed $column` of `Builder::where()` accepts a `Closure(Builder): void` on a relation with `@mixin Builder<TRelatedModel>` (a `static` return type is still the class with the `@mixin`, and so is `static` in the template arguments: `@mixin Builder<static>`). A template type that a method of the mixin class declares itself keeps its meaning.
- A function or method with a `@template` that is not used in its return type (e.g. one only used in parameters) now still substitutes the templates that are used in the return type. With `@template TKey`, `@template TValue`, `@template TLastDefault`, `@param iterable<TKey, TValue> $array`, `@param (callable(TValue, TKey): bool)|null $callback`, `@param TLastDefault|(\Closure(): TLastDefault) $default = null` and `@return TValue|TLastDefault` (Laravel's `Arr::last()`), the result of `last(explode(',', $s))` was `TLastDefault|TValue` and is now `null|string`, and a `belongsToMany()` with a `@template TPivotTable` only used for `$table` returned `BelongsToMany<TRelatedModel, ...>` with the raw template names. A template whose argument is omitted gets the type of the parameter's default value (and the types of the elements of an argument unpack before it, which may supply it; if those are unknown, so is the template). If a template gets no type (e.g. from an argument of an unknown type), a type that has it as a member is unknown instead of the other members, also in an array shape field, an array element or a type argument (`array{value:T|null}` was `array{value:null}`): `(new Collection($mixed))->first()` with `@return TValue|TFirstDefault` was `null`, which caused false positives such as `PhanTypeExpectedObjectPropAccessButGotNull`. `PhanTemplateTypeNotUsedInFunctionReturn` is no longer reported for a template that is used in two or more parameters, since it relates the types of those parameters, or for a template that is only used as nullable (`@param ?T $x`, `@return ?T`), which also substitutes `?T` in the return type now.
- `@method static name(...)` without a return type is a static method with an unknown (`mixed`) return type in a class that has a static `__callStatic()` (declared in the class, a parent class or a trait), as Laravel facades document their methods. This also applies to such an annotation of a parent class or a trait when the class that inherits it has the `__callStatic()`. A method of a subclass that overrides such a method can be static or not. It was an instance method returning `static`, and `Settings::get('timezone')` was reported as `PhanStaticCallToNonStatic` and inferred to be a `Settings`. In other classes, it is still an instance method returning `static`, as phpDocumentor defines it.
- `$x instanceof B` on a value of type `A|B` gives `B`, not `(A&B)|B`: for unrelated interfaces `JobA|JobB` with different `run()` methods, `if ($job instanceof JobB) { $job->run(); }` checked the call against `JobA::run()` and reported `PhanParamTooFew`. An intersection that contains the asserted type is dropped when the asserted type itself is in the result. A value that cannot be a `B` otherwise (`A $x; if ($x instanceof B)`) is still `A&B`.
- `PhanTypePossiblyInvalidDimOffset` is no longer reported for a key that is a constant, or a variable with a literal value, when the union type has a generic array that can have that key, as it already was not for a literal key: `if (!isset($options[Ctx::NAME])) { $options[Ctx::NAME] = new Ctx(); } return $options[Ctx::NAME];` for an `array<string, mixed> $options`. An array shape without such a generic array (`array{a:int}`) is still reported.
- `X ?? D` as a condition, where `D` is a literal that is always falsey (`null`, `false`, `0`, `0.0`, `''`, `'0'` or `[]`) and `X` is a variable, property or array element, narrows `X` as `!empty(X)` does (and the negation as `empty(X)` does): `if ($data['b'] ?? null) { return $data['b']; }` for an `array{a:string,b?:?string} $data` reported `PhanTypePossiblyInvalidDimOffset` and `PhanTypeMismatchReturnNullable`. A default that is not known to be falsey does not narrow, and neither does a variable that is not defined.
- `method_exists($obj, $m)` with a method name whose type is a single literal string (a variable assigned a literal, or a constant) guards calls of that method like a string literal does: `$m = 'checkScope'; if (!method_exists($c, $m)) { return; } $c->$m();` no longer reports `PhanUndeclaredMethod`.
- `PhanTypeMismatchDimAssignment` and `PhanTypeMismatchDimEmpty` are no longer reported for a write with a string key (or `[]`) to a value whose type has `mixed` as well as `string`, as `PhanTypeArraySuspicious` already was not: the value may be an array. `$child['content'] ??= ''` for a `$child` of type `mixed|string` reported `When appending to a value of type mixed|string, found an array access index of type 'content'`. A value that is only a string (`string $s; $s['k'] = 'x';`) is still reported.
- A large array of literals of which Phan keeps only some of the elements (`ast_trim_max_elements_per_level`, `ast_trim_max_total_elements`) no longer has an array shape type that lacks the dropped elements: for a class constant with 128 entries such as `"GET /r0" => ["d0", "op0", "Ctrl0", false]`, Phan kept the elements 0, 1 and 3 of each tuple and numbered them 0, 1 and 2, so `[$d, $n, , $ro] = R::ROUTES[$k]` reported `PhanTypeInvalidDimOffsetArrayDestructuring` for offset 3, `$n` was a bool, and a key of a larger array that was dropped was an invalid offset. An array that lost elements now has the type `non-empty-list<mixed>` (or `non-empty-array<mixed,mixed>` if it has keys), and `in_array()` with it no longer narrows to the values that were kept. An array that kept all of its elements still has an array shape type.
- A write to a nested array element no longer removes the other keys of its containers when Phan cannot tell what the container was before, as for a key that is not a literal or a property: after `$this->buckets[$k]['inflows']['a']['amount'] += 1.0`, `$this->buckets[$k]['inflows']['a']['count']++` reported `PhanTypeInvalidDimOffset` (the element was `array{amount:float|int}`), and so did `$buckets[$key]['children'][$l]['tax_amount']` after a write to `['taxable_amount']`. For a key that is not a literal, the types of all of the elements of the array are used, and for a property of `$this`, the type of the property, so that a write to a new element (`$b = []; $b[$k]['y'] = 1;`) or to an array shape still gives a closed array shape.
- The type of a property that is narrowed in an `if` without `else` (or another branch that does not narrow it) no longer leaks into the code after it once a second condition narrows another property: after `if ($this->id && in_array($this->object_type, ['A', 'B'])) {}` and `if ($this->id && $this->object_type === 'C') {}`, `$this->object_type` was `'A'|'B'|'C'` and `in_array($this->object_type, ['D', 'E'])` reported `PhanSuspiciousWeakTypeComparison`. A property that has no inferred type on some of the branches has its declared type. A static property narrowed only on some of the branches has the narrowed type and its declared type, and a class constant its declared type (`if (in_array(self::$s, ['A'])) {}` made `self::$s` `'A'` after the `if`).
- A conditional inside a returned conditional is analyzed with the types that the outer condition narrows: `return $x === null ? null : (inet_ntop($x) ?: null);` reported `PhanTypeMismatchArgumentNullableInternal` for `$x`. The condition of the inner conditional (and a PHP version check in it) was analyzed with the types from before the outer condition.
- `PhanTypeMismatchProperty` (and the related issues) for a compound assignment to a property names the value that is assigned: `$this->content .= $buf` printed `Assigning $this of type string`, a static property printed `(unknown)`, and `$this->map['k'] .= $buf` printed `($this->map as a field)`. They are now `($this->content . $buf)`, `(self::$s . $buf)` and `(($this->map['k'] . $buf) as a field)`.
- `LoopVariableReusePlugin` no longer reports a `while` loop whose condition uses the key or value of an outer `foreach` that is not a reference: `foreach ($open_tags as $tag => $count) { while ($count > 0) { ...; $count--; } }`. The variable is a copy, so the inner loop does not change what the `foreach` iterates over. A value taken by reference (`as &$count`), and an inner `for` or `foreach` that reuses the variable, are still reported.
- `PhanTypeMissingReturnReal` is no longer reported for a `: void` method or function whose `@return` disagrees with the signature (`PhanTypeMismatchDeclaredReturn` is still reported). For another real return type, the message shows the real return type (`static`, not `\C|static` or the `@return` type).
- `PhanEmptyForeachBody` is no longer reported for a `foreach` with an empty body that iterates by reference (`foreach ($args as &$value);`): it makes each element of the array a reference.
- Reading a key that an array shape does not have from a value that can also be `mixed` gives `mixed`, and not the types of the other keys of the shape. After `$product['option'][$key]['value'] = $v;` on a `$product` of unknown type, `$product['subscription']` had the type of the elements of `$product['option']`, and `sprintf('%s', $product['subscription']['duration'])` was reported as `PhanTypeMismatchArgumentInternal` (OpenCart).
- A class, interface, trait or enum declared in different branches of the same `if`/`elseif`/`else` statement (a compatibility shim) is not reported as `PhanRedefineClass`, `PhanRedefinedClassReference`, `PhanRedefinedUsedTrait`, `PhanRedefinedExtendedClass` or `PhanRedefinedInheritedInterface`: only one of the branches runs. Declarations in the same branch, in separate statements or files, in an `if` inside a loop, and declarations of a name whose existence a condition checks (`class_exists()` etc.) are still reported, as is a third declaration of the name elsewhere.
- A variadic parameter whose type is a template type of the class (`@param TValue ...$values`, Laravel's `Collection::push()`) no longer gets the type `array` when the template types are substituted: no `PhanTypeMismatchArgumentReal` (`$x of type object but \Coll::push() takes array`). An argument of the wrong type is still reported when the template type is known.
- An `@method` or `@mixin` tag on an interface does not make a class that implements the interface abstract: no `PhanClassContainsAbstractMethod` for a method the class does not declare (Laravel's `Illuminate\Contracts\Database\Query\Builder` has `@mixin \Illuminate\Database\Query\Builder`). A method with less visibility than a method from an `@method` or `@mixin` tag is no longer `PhanAccessSignatureMismatch`. A method that overrides an `@method` tag, or an `@method` tag that overrides a method, is no longer reported as `PhanParamSignatureMismatch` (as if PHP checked the tag): differences in the parameters are `PhanParamSignaturePHPDocMismatch*` issues as before, and a different return type is `PhanParamSignaturePHPDocMismatchReturnType` (when the overridden `@method` tag has no return type, or has `void`, a return type of the method is not reported). A tag without `&` for a method that returns a reference is still `PhanParamSignatureMismatch`.
- `PhanTypeComparisonObjectOrdering` is no longer reported for an ordering comparison of an object with null or a nullable value, or with a value that can be an object (`?\DateTime > \DateTime|null`, `iterable`). It is still reported for an object compared with a number, string, bool or array, and its message no longer says that this throws a TypeError (it does not): it says how PHP compares them.
- The type of a parameter in a type mismatch message lists each type name once (`\Dir|string`, not `\Dir|string|string` for `\Dir|'asc'|'desc'`). When both the argument and the parameter have literal string types, an argument type mismatch message shows the values (`'DESC' of type 'DESC' but \Q::orderBy() takes 'asc'|'desc'|\Dir`).
- `#[\Override]` (or `@override`) on a method of a trait is checked in each class that uses the trait, as PHP 8.3 does, and not in the trait: no `PhanCommentOverrideOnNonOverrideMethod` for a trait method that implements an interface method of the class that uses the trait. It is reported for a class that uses the trait where the method overrides nothing. `#[\Override]` on a method that only overrides a method from an `@method` or `@mixin` tag is now reported (PHP 8.3+ throws a fatal error for it).
- `UseReturnValuePlugin` no longer reports the conditions of a `match` arm with more than one condition (`is_string($v), is_int($v) => ...`) as unused. In the condition list of a `for`, a value before the last one is still reported.
- `mime_content_type()` accepts a stream as well as a file name.
- Fix a crash (`EmptyFQSENException: Type name cannot be empty`) when a method that returns `static<...>` is called on an intersection type such as `Coll&iterable<string>` (Flarum). The result is the one class in the intersection with those template parameters (`Coll<TKey,TMapValue>`); the other parts of the intersection are about the object that the method was called on and are left out. With more than one class, the result is those classes without template parameters; with none, the intersection is kept.
- Don't report `PhanUndeclaredFunctionInCallable` for a string passed to a method of a class that inherits it from a class whose `{@inheritDoc}` method got a callable-or-string phpdoc type from an interface (Laravel: `$query->get()->keyBy('group_id')` on an Eloquent collection). The inherited copy had no type for the parameter, and the callable check used the type of the parameter of that copy.
- For a parameter of type `class-string<T>|string`, or `class-string<T>|TTable` with `@template TTable of string|null`, a string literal that is not the name of a declared class is no longer used as the class for `T`: no `PhanUndeclaredClassReference` and no `PhanTemplateTypeConstraintViolation` (Laravel: `belongsToMany(Role::class, 'role_user')`). It is still reported for a parameter of type `class-string<T>` alone.
- `isset($x->prop['key'])` and `isset($this->prop['key'])` make the key of the array shape type of the property defined in the guarded code, as `isset($x['key'])` does for a variable: no `PhanTypePossiblyInvalidDimOffset` for `$x->prop['key']` there. An assignment `$x->prop = ...` then replaces the type that a condition inferred for `$x->prop`.
- `DuplicateExpressionPlugin` no longer reports `PhanPluginDuplicateAdjacentStatement` for an increment or decrement (`++$pos;`), a compound assignment (`$pos += 2;`) or a call whose result is not used (`$w->endElement();`) that is repeated on the next line. Other repeated statements, such as an assignment, are still reported.
- `DuplicateArrayKeyPlugin` no longer reports `PhanPluginMixedKeyNoKey` for an unpacked array next to keyed entries: `[...$status, 'health' => 'x']`.
- Don't report `PhanImpossibleTypeComparison` for `in_array($this, [self::A, self::B], true)` or `in_array($this, self::cases(), true)` in an enum: `static` is resolved before the types are compared.
- Don't emit `PhanParamSuspiciousOrder` for `str_pad()`, whose first two arguments (a string and an int) cannot be swapped.
- A constant whose use is guarded by `defined('NAME')` is `mixed` instead of `?array|?bool|?float|?int|?resource|?string`, so `intdiv(\NAME, 2)` is no longer `PhanTypeMismatchArgumentNullableInternal`. `\NAME->prop` is no longer `PhanTypeExpectedObjectPropAccess`: since PHP 8.1, `define()` accepts an object.
- Don't report `PhanTypeArraySuspicious` for `$list[0]` on a `DOMNodeList` or `DOMNamedNodeMap`, which PHP reads as `$list->item(0)`.
- Fix a crash (`InvalidFQSENException`) on a doc comment with a type of several thousand characters, such as the nested object shapes and array shapes of the `@property` and `@param` annotations that `stripe/stripe-php` is generated with. The JIT compiler of PCRE cannot match such a type; Phan now tries again without it. A project with `stripe/stripe-php` in a parsed directory could not be analyzed, also with `vendor/` in `exclude_analysis_directory_list`. Text that cannot be read as a type is `mixed`, and not the name of a class.
- Fix a false positive `PhanTypeMismatchDeclaredReturn` and `PhanTypeMismatchDeclaredParam` for a nullable doc type that fits a real union type with `null`: `@return ?int` for `: int|string|null`.
- A property of a built-in class that has a type and null as its default (`SoapFault::$faultcode`, `?string`) has that type, and not only `null`. `RegexIterator::$replacement` is `?string`.
- Add `DateInterval::$f`. `sys_getloadavg()` can return `false`.
- Don't emit `PhanParamSuspiciousOrder` for `preg_match($pattern, '')`, which checks whether a pattern is valid.
- Don't report `PhanTypeMismatchDeclaredParam` and `PhanTypeMismatchDeclaredReturn` for a parameter or return type that is documented with the value of a class constant: `@param self::MODE_* $mode` for `int $mode`, `@return LogLevel::*` for `: string`, `@param value-of<self::NAMES> $name` (which was reported twice, for `mixed` and for `null`). Phan reads such a type as `mixed`, since the constants are not known when doc comments are parsed, and that is not what the author wrote. The real type is used, as before.
- A class that is only named in such a doc type (`LogLevel::*`) counts as a reference to its `use` statement: it was `PhanUnreferencedUseNormal`.
- The signatures of the `mongodb` extension are the ones of version 2 of the extension (they were the ones of version 1): 43 signatures are corrected (`new MongoDB\Driver\Manager()` without a URI, `MongoDB\BSON\ObjectId::__construct(?string $id)`, `MongoDB\Driver\BulkWrite::delete()` with `$filter`, ...), 202 methods and functions that the extension added are added (`MongoDB\BSON\Document`, `MongoDB\BSON\PackedArray`, `MongoDB\Driver\BulkWriteCommand`, ...), and 79 methods that it removed are removed.
- Don't report `PhanAccessReadOnlyPropertyMultipleTimes` for an assignment to a readonly property after a branch that assigns it and then returns or throws (`if ($x === null) { $this->a = 1; return; } $this->a = 2;`), and for a `switch` statement of which the last case has no `break`. An assignment that is reached after another one is still reported, also from the `finally` block of a `try` statement, in a loop, and through a case that falls through.
- The template type of `class-string<T>` in the type of a property that a class inherits is the one that the class gives with `@extends Parent<Foo>`: `class-string<Foo>`, as for the other types with a template type.
- Don't report `PhanRedundantCondition` ("Redundant attempt to cast $x of type object to object") for `$x instanceof $class`, where the class is not known.
- What was inferred about a property of a variable (`if ($db->error === null)`) is forgotten after a call of a method of that variable that assigns the property (`$db->connect()`), as for the properties of `$this`.
- Don't report `PhanTypeInvalidThrowsIsInterface` for `@throws` with an interface that extends `Throwable`, such as the exception interface of a library. An interface that does not is still reported.
- Don't report `PhanTypeMismatchDeclaredParamNullable` for a phpdoc type that narrows a parameter with the real type `mixed` to a type without null (`@param resource $stream` for `mixed $stream`): `mixed` is the only real type for what has none. The phpdoc type is now used for the parameter, in the function and for its callers: an argument that does not fit `@param string $s` of `mixed $s` is now reported (`PhanTypeMismatchArgument` and the like), where the parameter took anything before.
- Don't report `PhanParamSuspiciousOrder` when a string that lists characters is searched for a character: `str_contains('0123456789', $character)`, `strpos('+-*/', $operator)`. A word (`str_contains('/admin', $url)`) and a single character are still reported.
- `gc_status()` has the keys that PHP 8.3 added (`running`, `protected`, `full`, `buffer_size` and the four times) when the target version is 8.3 or newer, and `getrusage()`, `ini_get_all()` and `DateTimeZone::getTransitions()` can return `false`.
- Don't report `PhanTypeMismatchArgumentInternal` for a callback of `set_error_handler()` that returns nothing (`: void`, or a closure that only throws) or `?bool`: only `false` passes the error on to the error handler of PHP. A callback that returns something else, or that takes other parameters, is still reported.
- Don't report `PhanPluginUseReturnValueInternalKnown` for `json_decode()` (`UseReturnValuePlugin`) when it is called to check that a string is JSON: with `JSON_THROW_ON_ERROR` in an argument, or in a function that calls `json_last_error()` or `json_last_error_msg()` (`json_decode($json); if (json_last_error()) {...}`). A call of which the result is not used is still reported without either.
- Don't report `PhanParamSuspiciousOrder` when the text that is searched or matched is a constant that describes where the code runs, such as `PHP_OS`, `PHP_OS_FAMILY`, `PHP_VERSION` or `PHP_SAPI`: `preg_match($pattern, PHP_OS)`, `strpos(PHP_OS, 'WIN')`.
- Don't report `PhanCommentParamOnEmptyParamList` and `PhanCommentParamWithoutRealParam` for the `@param` annotations of a function that reads its arguments with `func_get_args()`, `func_get_arg()` or `func_num_args()` and that is not variadic.
- Don't report `PhanPossiblyUndeclaredVariable` for a variable that a call sets by reference, when the result of the call is compared and the comparison is not the first operand of `&&`: `return $url && preg_match($regex, $url, $matches) !== 0 && strlen($matches[3]) > 0;`. This already worked for the call alone (`$url && preg_match(...) && ...`) and for `=== 1`. Also for `!=`, `<`, `>`, `<=` and `>=`, for calls of methods, and for `if (!$a || preg_match(...) === 0) { return; }` followed by a use of the variable.
- Don't keep the type that was inferred for a property of `$this` after a call of a method of `$this` that assigns the property: after `if ($this->connection) { return; } $this->connect();`, `$this->connection` was still `null`, and `$this->connection->query()` was reported as `PhanNonClassMethodCall`. The body of the called method is looked at, with the methods that it calls on `$this` (also for `parent::connect()`): a property that they assign has its previous type or its declared type after the call, and what was inferred for the other properties is kept. After a call of a method of which the body that runs is not known (an abstract method, or a method that a class that extends this one can override), a property that was inferred to be null, false or empty has its declared type again.
- Don't report `PhanUnreferencedUseNormal` for a `use` statement that is referred to by the type of a comment of a statement, such as `/** @var ProcessedMetric[] $metrics */` above an assignment or in a loop (also `@param`, `@return` and `@throws`, with or without `phan-`, `phpstan-` or `psalm-`, in `/** */` and `/* */` comments). php-ast has no node for such a comment, so the comments of a file with a `use` statement that nothing else refers to are now read from its tokens. The type itself is still not used for the variable: write `'@phan-var ProcessedMetric[] $metrics';` for that.
- Don't report `PhanTemplateTypeStaticMethod` for a static method of an interface, a trait or an abstract class that uses a template type of the class. A class that inherits the method gives the template type its type with `@implements Setting<bool>`, `@use Getter<bool>` or `@extends Base<bool>`, and Phan already used that type for calls of the method (`Flag::value()` is a `bool`). The issue is still reported for a static method of a class that is not abstract, where nothing gives the template type a type.
- Don't split a doc comment type at the `&` of a literal string. `@return 'R&D'` was read as the literal string `'R,D'` (and `array{sep: '&'|'&amp;'}` as `array{sep:','|',amp;'}`), so that returning `'R&D'` was reported as `PhanTypeMismatchReturnProbablyReal`: the type was split as an intersection type and the parts were joined with a comma.
- Don't report `PhanAbstractStaticMethodCall` for `$class::method()` when `$class` is a `class-string<Foo>` and `method()` is an abstract static method of the abstract class or interface `Foo`. Such a string is the name of a class that is a `Foo`, which implements the method. It is still reported when the variable can be the name of the abstract class itself (`$class = Foo::class;`), and for `Foo::method()`.
- Don't report `PhanAbstractStaticMethodCallInTrait` for `self::method()` and `static::method()` in a method of a trait that declares the abstract static method. In a trait, `self` and `static` are the class that uses the trait. The abstract method is only reached when the method of the trait is called on the trait itself, which is deprecated since PHP 8.1 and reported as `PhanCompatibleAccessMethodOnTraitDefinition` where it is done. This issue is no longer emitted.
- Don't assume the opposite of `@phpstan-assert-if-true`/`-false` (and the `@phan-` forms) for a type that Phan reads as a wider one: `numeric`, `numeric-string`, `literal-string`, `lowercase-string`, `class-string<Foo>` and its relatives, `int<1, 10>`, the value of a class constant, an array shape that can have other keys, and a type alias (which can stand for any of these). After `@phpstan-assert-if-true numeric-string $x`, a `?string` was `null` when the function returned false, although a string that is not numeric is still a string. The asserted type is still used for the result that the annotation names. A negated assertion of such a type (`!numeric-string $x`) is not used.
- Join the lines of a type that is written on several lines whenever a bracket is open at the end of a line. `@return array<string, array{` (two brackets that are open on the first line) and a line that ends with a comma within a bracket (`@return array{id: int,` followed by `name: string}`) were not joined, and `PhanUnextractableAnnotationSuffix` was reported.
- Keep the order of the `@var` annotations of a declaration of several properties when `@phan-var` replaces one of them. For `public $a, $b;` with `@var int $a`, `@var string $b` and `@phan-var positive-int $a`, the annotation of `$a` was moved to the end, and the two properties got the type of the other.
- Don't keep the wrong array shape after `!isset($x['field'])` when only some of the array shapes of `$x` have the field. For `array{file: string}|array{error: string}`, the code after `if (isset($x['error'])) { return; }` saw `array{error: ?string}`, and `PhanTypeInvalidDimOffset` was reported for `$x['file']`. An array shape without the field is now kept, and an array shape in which the field is always set and not null is removed.
- `AlwaysReturnPlugin`: don't report a function that contains `goto` when no path reaches the end of the function. Any `goto` made `PhanPluginAlwaysReturnFunction`/`Method` (and the `InconsistentReturn` issues) be reported, also for `if ($x) { goto done; } ... done: return $x;`. The code after each label is now checked instead. The same applies to `PhanPluginNeverReturnFunction`/`Method`.
- Don't emit `PhanTypeMissingReturn`/`PhanTypeMissingReturnReal` for a function that contains `goto` when every path throws or exits, e.g. `if ($x) { goto done; } exit(1); done: throw new E();`. `AddNeverReturnTypePlugin` suggests `never` for such a function.
- Follow `break 2`, `break 3`, `continue 2` and `continue 3` to the loop or switch they apply to when deciding how a block can be left. They were treated as `break`/`continue` of the innermost loop, so `while (true) { while (true) { break 2; } return 1; }` was taken to always return, and the statements after the outer loop were reported as `PhanPluginUnreachableCode`. (With a depth above 3, they are still treated that way.)
- `DuplicateArrayKeyPlugin`: compare switch cases and match arms that are negative floats or float constants (`case -1.5:`, `case -1e999:`, `case HALF:`) with the other cases. Only identical expressions were found before. A case that uses `static::NAME` is no longer taken to have the value of the constant in the current class.
- Fix the signatures of some internal functions:
  - `sprintf()`, `printf()` and `fprintf()` accept `null` and `bool` values. PHP declares `mixed ...$values`, and these print without a notice.
  - `socket_get_status()` and `socket_set_blocking()` take a stream resource, not a `Socket`: they are aliases of `stream_get_meta_data()` and `stream_set_blocking()`. In the array that `stream_get_meta_data()` returns, `wrapper_type`, `wrapper_data` and `uri` are optional (a socket or a pipe has none of them), and `crypto` is added.
  - `get_defined_constants()` returns `array<string,mixed>`. Only `get_defined_constants(true)` returns the constants grouped by extension.
- Don't emit `PhanRedefineFunction`, `PhanRedefineFunctionInternal`, `PhanRedefineClass`, `PhanRedefineClassInternal` or `PhanRedefinedClassReference` for a declaration that cannot redefine anything: a function in `if (!function_exists('name')) { ... }` or a class in `if (!class_exists('name')) { ... }` outside of a function (also `interface_exists`, `trait_exists`, `enum_exists`, `Name::class`, as an operand of `&&`, and in the `else` of `if (function_exists('name'))`). The check has to be for the fully qualified name and the kind of the declaration, and the declaration has to be the only one of that name in the branch. A guarded function that takes a different number of parameters than the other declaration is still reported (a polyfill of an internal function may leave out optional parameters, e.g. `if (!function_exists('json_encode')) { function json_encode($value) { ... } }`: calls are checked against the internal function), and so are declarations of the same name in different branches of an `if`.
- `@phan-assert !T $x` only removes the types that are subtypes of `T` from the type of the argument: for `!ClassName`, the class and its subclasses. It removed every type that can be cast to `T` (`object` for a class, `string` for `non-empty-string`), and did not remove a nullable `?ClassName`.
- Report an issue in a doc comment at its own line when an annotation before or after it spans several lines (`@return array{` ... `}`). The lines of such an annotation were joined before the lines were counted, so the issue was reported at the line of the declaration.
- A type alias for a nullable type keeps its nullability: with `@phan-type MaybeInt = ?int`, `@param MaybeInt $x` was an `int`.
- A function that is declared to return `never` and is called by its unqualified name inside a namespace (`namespace NS; function halt(): never {...} ... halt();`) is now known not to return. Only the global function of that name was looked up.
- A conditional return type that tests for an array shape with a required field is not satisfied by an empty array: with `($args is array{exit: false} ? A : B)`, `f([])` and a default of `[]` give `B`, not `A|B`.
- When a call omits an argument, the parameter keeps its declared type (real or phpdoc) while the function is analyzed with the types of that call, instead of taking the narrower type of its default value. With `array $content = []`, `$content` was `array{}`, and `$content['html']` was reported as `PhanTypeInvalidDimOffset`. A default of `null` still adds `null`, and an undeclared parameter still takes the type of its default.
- `!empty($x['k'])` (and the code after `if (empty($x['k'])) { return; }`) narrows the element to a non-falsey type for a list or generic array, for nested elements (`$x['a']['b']`) and for elements of properties (`$this->arr['k']`), as `if ($x['k'])` does. Only the container was narrowed (or the element of an array shape), so `$x['k']` of a `list<?string>` was still `?string`. This is done when the offsets are literals and the container is an array.
- `array_merge()`, `array_replace()` and their `_recursive` forms no longer return only the array shape of the first argument when a later argument has unknown keys (a generic array, `array` or `mixed`): such an argument can add any key and replace any value. For `array_merge(['class' => 'Foo', ...], $details)` the result was `array{class:'Foo',...}` (`PhanTypeInvalidDimOffset` for other keys, and the type `null` for an overwritten value); it is now the shape with the value types of the later arguments added to each field, combined with the types of the later arguments. The types of arguments of type `array` or `mixed` were dropped from the result (`array_merge($list, $untyped)` was `list<...>`). A shape is still returned when every argument is a shape, and a later shape still overrides earlier keys.
- `$a + $b` and `$a += $b` are `int|float|array` when both operands may be arrays (`mixed`, unknown, `array{}`), not `int|float`; a numeric type is only inferred when one of the operands cannot be an array (as for `int + mixed`). `$options + $cfg + ['timeout' => 30]` was reported as `PhanTypeInvalidLeftOperand`, and `$merged = $a + $b; unset($merged['k']);` as `PhanTypeArrayUnsetSuspicious`. An empty array literal is also recognized as an array operand (`[] + 5` is now `PhanTypeInvalidRightOperand`).
- Don't emit `PhanSuspiciousBinaryAddLists` for a list of unknown length plus a list of 2 or more known elements, which fills in missing elements: `[$local, $domain] = explode('@', $address, 2) + ['', ''];`.
- Don't emit `PhanPossiblyUndeclaredVariable` for a variable that is assigned and used in the same arm of a `match`: `'a' => [$post = find(), $post?->id]`. The type of each arm was computed in the context after the `match`, where the variable is only possibly defined.
- A multi-line annotation whose type starts with the bracket (`@return (` followed by the lines of a conditional type) is joined like other multi-line annotations.
- `UnreachableCodePlugin`: don't report a label after `return`, `throw`, etc. as `PhanPluginUnreachableCode`: a `goto` can jump to it.
- `DuplicateArrayKeyPlugin`: fix false positives and negatives of `PhanPluginDuplicateSwitchCaseLooseEquality`. A string that is not numeric was compared as the number 0, so `case '0':` was reported as equal to `case 'hold':`. The comparison now follows PHP 8: `0 == 'foo'` and `1 == '1bar'` are no longer reported, and cases that are `==` to an earlier `true`, `false` or `null` case are reported (`case true: ... case 'x':`). The message prints the string `'0'` as `'0'`, not `0`.
- `isset($x['a']['b'])` with literal offsets now records that the element exists and is not null when the type of the element is known, as `isset($x['a'])` did. Reading `$x['a']['b']` inside of the condition was reported as `PhanTypePossiblyInvalidDimOffset` when `$x['a']` was `array{b?:int}`.
- Fix false positives after a condition narrowed or assigned one element of an array that also has other elements (`array{year:array}|array<string,mixed>`) in one branch only. After the branches were merged the field kept the type of that branch (`year:array` or `year?:array`), so `$q['year']` was `array` after `if (is_array($q['year'])) {...}`. The field now includes the type of the elements of the arrays of the other branch (`year?:'x'|int`), or is `year?:mixed` if those can be anything.
- `PhanTemplateTypeVarianceViolation` is reported for a covariant template in a property that redeclares only the `get` hook when the property can still be written: the `set` hook or the backing storage of the parent class is inherited. Such a property was treated as read-only.
- Taking a reference creates what it refers to, as PHP does without any warning:
  - `$r = &$a['k']` and `[&$a['k']]` create the offset `'k'` (as null). It was reported as `PhanTypeInvalidDimOffset`.
  - A parameter passed by reference creates its argument also when the argument is named (`preg_match($re, $s, matches: $m)`, `exec($cmd, output: $out)`), and an argument such as `$out['m']` creates `$out` and the offset with the type of the parameter. These were reported as `PhanUndeclaredVariable` and `PhanTypeArraySuspiciousNull`. A named argument of a function that Phan cannot find is no longer reported as undeclared, the same as an argument passed by position.
  - `$b = &$a`, `[&$a]` and `use (&$a)` with an `$a` that is only possibly undefined make `$a` nullable instead of reporting `PhanPossiblyUndeclaredVariable`.
  - An `$a` that is undefined on every path is still reported for `$b = &$a`, `[&$a]` and `return $a;` in a function returning a reference (it is probably a typo), but only once: the variable is null afterwards, and `$b[0] = &$b` no longer adds `PhanUndeclaredVariableDim`.
- `PhanTemplateTypeVarianceViolation` follows the position a template is used in instead of reporting every covariant template in a parameter and every template inside of an array or callable:
  - The parameters of the constructor, private methods and private properties are no longer checked: `@param T $value` in the constructor of a class with `@template-covariant T` was reported.
  - The parameter of a callable reverses the position: `@param Closure(T):void $f` is allowed for a covariant `T`, and `@return callable(T):void` is now reported for it. The return type of a callable, array elements and iterables keep the position: `@return callable():T` and a readonly `list<T>` property were reported for a covariant `T`.
  - A template parameter of a class declared `@template-contravariant` reverses the position: `@param Consumer<T> $c` is allowed for a covariant `T`, `@return Consumer<T>` is reported.
  - A `private(set)` property and a property of an interface that only requires `get` can use a covariant template, like a readonly property. A property with `@phan-write-only` can use a contravariant template.
  - A property with a real type is checked with its phpdoc type (`/** @var Consumer<T> */ public Consumer $c;` was not checked).
  - The check runs after all classes are parsed, so it knows the variance of the templates of classes that are declared later or in another file.
- The fallback parser dropped the interfaces of an enum (`enum Suit implements HasLabel`), so the enum was not a subtype of its interfaces when a file was parsed with it
- The fallback parser returns the lines that php-ast returns for more code that spans several lines: `new` and anonymous classes (the line of the class name or of `class`, and of `{` for the members), a heredoc or nowdoc that starts an array, an argument list or an expression (the first line of its body), array elements (the line of the value), arrays (the line of the first element, or of the `]` when empty), destructuring assignments and argument lists. `\__CLASS__` and `namespace\__LINE__` are constants and not magic constants, as in php-ast
- `AsymmetricVisibilityPlugin` no longer reports `PhanPluginAsymmetricVisibilityLessRestrictive` for a property with the same visibility for reading and writing (`public public(set)`, `public(set)` on its own, `protected protected(set)`, `private private(set)`). PHP only rejects a property that can be written from more places than it can be read from: `protected public(set)`, `private public(set)` and `private protected(set)`
- Resolve `self` in the signature of a method of a trait to the class that uses the trait, also for a subclass that inherits the method and where `self` is nested in a type. For `trait T { /** @param self $x */ function take($x) }` used by `Base`, a `Child extends Base` no longer requires a `Child`: `$child->take($base)` was reported as `PhanTypeMismatchArgumentSuperType`, and `@param list<self>`, `@return array{v:self}` and `@return Closure(self):static` gave `Child` where `self` is `Base`. `static` is still the class of the object
- Fix false positive `PhanTypeMismatchArgumentSuperType` for a closure or callable whose parameter type is wider than the expected one, such as a `function (Base $b)` passed where `Closure(Child):Base` or `callable(Child):void` is expected: the callable accepts every value that it will be called with. Parameter types were only compared in the other direction, which is still accepted. Unrelated parameter types are still reported, and so are different template parameters (`Box<string>` for `Box<int>`)
- Fix false positives in property hooks (PHP 8.4):
  - `__FUNCTION__` and `__METHOD__` in a hook no longer emit `PhanUndeclaredMagicConstant`. Their values are inferred, e.g. `'$prop::get'` and `'NS\\MyClass::$prop::get'`
  - `parent::$prop::get()` and `parent::$prop::set($value)` in the hook of the same name of `$prop` no longer emit `PhanAccessPropertyNonStaticAsStatic`. The type of the call is the type of the parent's property (`null` for `set` when the parent's property has a `set` hook, which returns nothing), and the call counts as a reference to that property. `PhanUndeclaredProperty` is emitted if the parent class does not declare the property, `PhanAccessPropertyPrivate` if it is private, and `PhanParentlessClass` if the class has no parent
  - The hooks of a promoted constructor property are no longer analyzed as part of the body of the constructor: the implicit `$value` of a `set` hook is defined (was `PhanUndeclaredVariable`), a `return` in a hook is not a return statement of the constructor (was `PhanTypeMagicVoidWithReturn` and `PhanTypeMismatchReturn`), and the parameters of the constructor are not in scope in the hook, as in PHP. The same applies to the hooks of a class declared inside of a function, where a `return` in a hook was checked against the return type of that function
- Fix the inference of a template used as the key type of an array parameter (`@param array<TKey, TValue> $items`): Phan inferred `TKey` from the whole array instead of its keys. A call such as `f(['a' => 1])` got a false positive `PhanTemplateTypeConstraintViolation` for `@template TKey of array-key` ("must be compatible with int|string, but array{a:1} was provided"), and the return type was wrong (`1[]` instead of `array<string,1>` for `@return array<TKey, TValue>`)
- Update the signatures of internal functions and methods to match PHP 8.1 through 8.6, which fixes false positives such as `PhanParamTooManyInternal` for `strrchr($h, $n, true)` (PHP 8.3), `hash_file(..., $options)` or `grapheme_strpos(..., locale: ...)`, `PhanParamTooFewInternal` for `IntlChar::forDigit($digit)` or `IntlDateFormatter::create($locale)`, and wrong named arguments such as `Phar::copy(from: ..., to: ...)`. About 200 functions and methods had missing, extra or renamed parameters, parameters that were wrongly optional or required, or return types that contradicted PHP (e.g. `ArrayObject::asort()` and the other sorting methods of `ArrayObject` and `ArrayIterator` were `void` instead of `bool`, `SplObjectStorage::removeAll()` was `void` instead of `int`, `SplDoublyLinkedList::unshift()` was `bool` instead of `void`), and parameter types that rejected values PHP accepts (e.g. `ArrayIterator::setFlags()` took `string` instead of `int`, `mysqli_stmt::__construct()` took `string` instead of `mysqli`, `imagestring()` and the other GD font functions did not accept `GdFont`, and `openssl_cms_encrypt()` does not accept a cipher name before PHP 8.5). `Phar::offsetGet()` and `PharData::offsetGet()` return `PharFileInfo`, `PhpToken::tokenize()` returns `list<static>`, `XMLReader::open()` and `XMLReader::XML()` return `XMLReader|bool` (an `XMLReader` when called statically), and `SplHeap` and `SplPriorityQueue` have `__serialize()` and `__unserialize()` (PHP 8.6). Return types that included a failure value PHP does not return are corrected (e.g. `IntlDateFormatter::create()`, `NumberFormatter::create()` and `IntlTimeZone::createTimeZone()` return `null` instead of `false`, and `SplFileObject::fgets()` and `DOMDocument::createTextNode()` do not return `false`). `mb_convert_encoding()` returns an array for an array
- Fix the names of by-reference variadic parameters of internal functions such as `sscanf()` and `mb_convert_variables()` (`$vars` instead of `$w_vars`)
- Fix crashes, a hang and internal exceptions found by running Phan on the test suites of php-src, Psalm and PHPStan. Phan now analyzes the following without crashing (it does not yet report all of them as errors):
  - circular inheritance such as `class A extends B {}` with `class B extends A {}` (infinite recursion)
  - `\static` as a return type, `parent&Iterator` in a trait, `@return X&static` called on an intersection type, `self&B` in the phpdoc of a class constant, `value-of<T>` iterated with `foreach`, and `@extends`, `@implements` or `@use` with a type that is not a class (e.g. `class-string<T>`)
  - `#[Attr(...)]` and `#[Attr(?)]` (now `PhanInvalidNode`), `class A extends parent {}`, `class A implements parent {}`, `@return parent` outside of a class and `parent::f()` outside of a class (now `PhanContextNotObject`)
  - a `(void)` cast in a `for` loop expression, a `match` statement with a literal subject, `Foo::{$name}` as the default value of a parameter in an issue message, and the enum default of an internal function's parameter (e.g. `round()`) in an issue message
  - constant folding that emits PHP notices or throws (`0 ** -1`, `$x |= 1.5`, `list(1.5 => $x) = ...`, `[PHP_INT_MAX => 1, 2]`)
  - named arguments that skip a parameter of an internal function that a plugin analyzes (e.g. `sort(flags: SORT_STRING)`, `implode(array: $a)`, `in_array($x, strict: true)`, `array_filter($a, mode: ARRAY_FILTER_USE_KEY)`)
  - a `match` arm in a loop with `redundant_condition_detection`
  - a closure after a deprecated cast such as `(double)` (PHP 8.5+): the deprecation was emitted while parsing, which corrupted the line numbers of the closures that followed
- Fix false positive `PhanPluginCaseMismatchNamespace` of `CaseMismatchPlugin` for a class name with a namespace that is not fully qualified, such as `DOM\Node` for the class `\Demo\DOM\Node` in the namespace `Demo`: the plugin compared it with the class `\DOM\Node` of the global namespace, which is `\Dom\Node` in PHP 8.4+. A casing mismatch in such a name is now reported against the class that the name refers to ([#5648](https://github.com/phan/phan/issues/5648))
- Fix false positive `PhanTypeMismatchReturnReal` and other issues caused by an outdated type of a static property after calling a method that assigns it with `self::`, `static::` or `parent::`, when Phan does not know the type that the method assigns: in `if (self::$prop === null) { self::setProp(new stdClass()); } return self::$prop;`, the type of `self::$prop` stayed `null` when `setProp()` was declared after the calling method (it is analyzed later), inherited from a parent class, or declared in a subclass of the class that declares the property. The property now has its previous type or its declared type after such a call, or an unknown type if it declares none ([#5651](https://github.com/phan/phan/issues/5651))
- Fix false positive `PhanIncompatibleCompositionConstant` for a trait constant with the same name as a parent class constant when the parent constant is private, when the class using the trait declares the constant itself, or when `minimum_target_php_version` is 8.5 or newer (from PHP 8.5 on, a trait constant overrides a parent class constant). `PhanIncompatibleCompositionConstant` is now also reported when the constants with the same name of two traits, of a class and a trait it uses, or (before PHP 8.5) of a parent class and a trait differ in `final` or in their declared type (only one of them has a type, or the types are not equivalent), which PHP rejects even when their visibility and value are the same. Types that are spelled differently but are equivalent, such as `?int` and `int|null`, are compatible, and types that contain `self` are not compared. `PhanConstantTypeMismatchInheritance` now also checks public constants imported from traits, and, for `target_php_version` 8.3 or newer, reports an untyped constant that overrides a typed constant of a parent class or an interface, which PHP 8.3+ rejects. This is not reported for a constant of an internal class when `target_php_version` is older than 8.4: Phan knows the type of such a constant from the PHP version running it or from its stubs, and most internal constants got their type in PHP 8.4. Issues about a trait constant that overrides an inherited constant (`PhanConstantAccessSignatureMismatch`, `PhanAccessOverridesFinalConstant`, `PhanConstantTypeMismatchInheritance`) are reported at the class using the trait. `self` in the type of a constant of a trait is the class using the trait in the subclasses of that class too: overriding such a constant below an intermediate subclass with the type of that class was a false positive `PhanConstantTypeMismatchInheritance`. A constant that a class imports from a trait now takes precedence over a constant with the same name of an interface that the class implements, as in PHP: Phan used the constant of the interface for such a class, and did not check the constant of the trait against it (its type, `final` and its visibility) ([#5647](https://github.com/phan/phan/issues/5647))
- Fix the inferred type of a chain of three or more pipes (PHP 8.5), such as `$i |> abs(...) |> strval(...) |> strlen(...) |> strval(...)`, which could be the type of an earlier stage (`int` instead of `string` here). Phan caches the types of nodes by object id, and created a new temporary call node for a pipe each time it was looked at, which could get the id and the cached type of an earlier one
- Use the name of a parameter of a closure type that declares one (`Closure(int $count):void`) in the issues about arguments of calls to it, instead of `$p0`, `$p1`, ...
- Fix a crash of the fallback parser (`--use-fallback-parser`, `--force-polyfill-parser`, the language server) in PHP 8.6 for a binary, octal or hexadecimal integer literal that does not fit in an int, such as `0xffffffffffffffff`: `bindec()`, `hexdec()` and `octdec()` emit a notice for such a number in PHP 8.6. The fallback parser now converts these literals to the same float as php does, which it did not for binary literals (`bindec()` rounds differently) or for hexadecimal literals containing the digit `e`
- Fix false positive `PhanUnreferencedClass` with `--dead-code-detection` and `PHPUnitNotDeadCodePlugin` for every test case class: the reference the plugin added to the class was ignored as a reference from within the class itself ([#5629](https://github.com/phan/phan/issues/5629))
- Fix false positive `PhanDeprecatedFunctionInternal` for calls of a function that the analyzed code declares with the name of a deprecated internal function that the running PHP does not have, such as a polyfill of `mhash()` for a PHP built without it. It could be reported in daemon mode, by the language server and in an analysis after the first one in the same process (as in Phan's test suite), and was not by a single run from the command line. Plugins were notified of the internal functions and classes that were loaded while files were parsed after the first parse phase (`HandleLazyLoadInternalFunctionCapability` and `HandleLazyLoadInternalMethodCapability`, which are for the ones loaded during the analysis), so `PhpDeprecationPlugin` marked the function as deprecated when the declaration was parsed. Plugins are now only notified during the analysis and during their `beforeAnalyze()`. The type of a call of such a function is still the return type of the internal function ([#5649](https://github.com/phan/phan/issues/5649))
- Fix false positive `PhanWriteOnlyPrivateProperty`, `PhanReadOnlyPrivateProperty`, `PhanUnreferencedPrivateProperty`, `PhanUnreferencedPrivateMethod` and `PhanUnreferencedPrivateClassConstant` with `--dead-code-detection` for a property, method or constant (PHP 8.2+) that a class declares with the same name as a property, an abstract or concrete method, a `@method` or a constant of a trait it uses: `$this->prop`, `$this->method()` and `self::X` in the trait now count as references to the class's declaration, as they already did for a `@property` of the trait. Uses of the class's property or constant also count as references to the trait's declaration of the same name, as they do when the class does not redeclare it, so a trait property that is only written through the class's declaration is no longer reported as `PhanReadOnlyPrivateTraitProperty`. This also applies to traits used through other traits ([#5630](https://github.com/phan/phan/issues/5630))
- Fix the template types of a method overriding a method of a generic interface in a class that also has a parent class: they were mapped with the `@extends` annotation of the parent class instead of the `@implements` annotation of the interface (`@implements I<int>` on the class, or `@implements I<T>` on a parent class with `@extends P<int>` on the class), which left the template type unbound in the signature checks (a false positive `PhanParamSignatureMismatch` for an override with `@param int`) and in the phpdoc types inherited with `inherit_phpdoc_types`. The `@extends` and `@implements` annotations are now followed through the parent classes and interfaces of the class ([#5631](https://github.com/phan/phan/issues/5631))
- Fix false positive `PhanUnreferencedProtectedMethod` and `PhanUnreferencedPrivateTraitMethod` with `--dead-code-detection` for a protected or private method of a trait used through another trait, depending on the order of the declarations: the copy of the method in the class using the outer trait now refers to the inner trait's declaration, as the copies of properties and constants already did ([#5632](https://github.com/phan/phan/pull/5632))
- Fix false positive `PhanTypeInvalidDimOffset` for reading a key of an element of an array after assigning to another key of that element, such as `$arr[0]['key1']` after `$arr[0]['key2'] = 'value'` when `$arr` is an `array<array{key1:string,key2:string}>` or a `list` of such shapes: the type of `$arr[0]` became `array{key2:'value'}`. The assignment now modifies the element type of the generic array or list of the PHPDoc type, also for deeper nesting (`$arr[0][1]['key'] = ...`), for properties and static properties, and for a condition on one key (`if ($arr[0]['key2'] !== null)`). This is only done for an assignment to a literal key of an element that is an array shape or one of several array shapes: nothing changes when the element can also be null or have another type, when the array itself can be null, `false` or an object, or for `$arr[0][] = ...` and `$arr[0][$key] = ...`. A field of an array shape that can be an object, `mixed` or a template type (such as `array{x:\ArrayObject<string,int>}`) keeps that type after an assignment to a key of the field, which was a false positive `PhanNonClassMethodCall`, `PhanTypeMismatchReturn` or `PhanTypeInvalidDimOffset`. A field is no longer null or `false` after an assignment to a nested key of it (`$a['x']['y']['z'] = 1`), because PHP replaces null and `false` with an array: this was a false positive `PhanPossiblyNullTypeReturn` or `PhanPossiblyFalseTypeReturn` with `strict_return_checking`. After an assignment to a key of a field that is optional or nullable (`$a['x']['a'] = 1` for `array{x?:array{a:int,b:string}}`), the other keys of the field are possibly undefined, because PHP creates the field with only the assigned key when it did not exist, and so are the keys that are not in every shape of a field or element that is one of several array shapes: reading such a key is now reported as `PhanTypePossiblyInvalidDimOffset` ([#4881](https://github.com/phan/phan/issues/4881))
- Emit `PhanPossiblyUndeclaredVariable` (and `PhanPossiblyUndeclaredGlobalVariable`) for reads of an element of a possibly undeclared variable, such as `echo $var[0]`, `$x = $var['k'][1]`, `foreach ($var[0] as ...)`, `$var[0]++`, `$var[0] .= 'a'` or `f($var[0])` when the parameter is not by reference, as already happened for `$var` and `$var->prop`. Writes (`$var[0] = 1`, `$var[0] ??= 1`, `unset($var[0])`), references (`$x = &$var[0]`, `sort($var[0])`) and `isset`, `empty` and `??` are not reported ([#5621](https://github.com/phan/phan/issues/5621))
- Fix false positive `PhanUnreferencedPrivateClassConstant`/`PhanUnreferencedProtectedClassConstant` with `--dead-code-detection` for a private or protected constant declared in a trait and used from a class using the trait: uses of the class's copy now count as references to the trait's constant, as they already did for trait properties and methods. A trait constant that is really unused is now reported once, on the trait, instead of once on the trait and once more for every class using it ([#5619](https://github.com/phan/phan/issues/5619))
- Fix false positive `PhanReadOnlyPrivateProperty` (and the protected/public variants) with `--dead-code-detection` for a property that is only modified by `unset($this->prop['key'])`, `unset(self::$prop['key'])`, `unset($this->prop)`, or `$this->prop['key']++`/`--`: these are now tracked as write references, as `$this->prop['key'] = ...`, `$this->prop['key'] .= ...` and `$this->prop++` already were ([#5617](https://github.com/phan/phan/issues/5617))
- Emit `PhanInvalidWriteToTemporaryExpression` for `unset()` of a dimension or property of a constant, class constant, literal, `new` expression or other temporary expression (e.g. `unset(self::DEMO['key'])`, `unset((new Foo())->prop['key'])`), which is a compile error in PHP ([#5617](https://github.com/phan/phan/issues/5617))
- Report the syntax that PHP 8.3 to 8.6 deprecate, when `target_php_version` is at least the version of the deprecation. Add `PhanDeprecatedBacktickOperator` for the backtick operator (8.5). Add `PhanDeprecatedStringIncrement` for `++` and `--` on a value that is known to be a non-numeric string: `--`, and `++` on an empty or non-alphanumeric string, since 8.3, and `++` on any other non-numeric string (`'a'` to `'b'`) since 8.5. Add `PhanDeprecatedNullArrayOffset` for `null` as the offset of an array (`$array[null]`, also in `isset()` and on the left of an assignment, and `[null => 1]`), deprecated in 8.5; not reported for an `ArrayAccess` object or when the value is not certain to be an array. `PhanDeprecatedReservedName` is now also emitted for `_` as the name of a class, interface, trait or enum (8.4), for an enum case called `namespace` (8.6), for a global constant called `let`, `is` or `_` (8.6), and for the aliases `let`, `is` and `_` of `use` statements for classes and constants and `let` and `is` for functions (8.6); its message has the version of the deprecation
- Emit `PhanDeprecatedFunctionArgument` for the ways of calling an internal function that PHP deprecates while other calls of it are not deprecated, when `target_php_version` is at least the version of the deprecation. By number of arguments: `get_class()` and `get_parent_class()` without arguments (8.3), `mb_check_encoding()` without arguments (8.1), `new ReflectionMethod('A::m')` with 1 argument (8.4), `stream_context_set_option()` with 2 arguments (8.4), `session_set_save_handler()` with individual callbacks (8.4), `new IntlGregorianCalendar()` with more than 2 arguments (8.4), the `$num_points` argument of `imagepolygon()`, `imageopenpolygon()` and `imagefilledpolygon()` (8.1) and the `$key_length` argument of `openssl_pkey_derive()` (8.5). By the type of an argument, when it is certain: `reset()`, `end()`, `key()`, `current()`, `next()` and `prev()` on an object (8.1), an object passed to `array_walk()`, `array_walk_recursive()`, `http_build_query()` or `mb_convert_variables()` (8.6), `new DatePeriod()` with an ISO 8601 string (8.4), and `is_a()` with a string when `$allow_string` is not true (8.6). By the value of an argument: `trigger_error()` and `user_error()` with `E_USER_ERROR` (8.4), `array_key_exists(null, $array)` (8.5), `chr()` with an integer that is not between 0 and 255 and `ord()` with a string that is not one byte long (8.5), and `spl_autoload_unregister('spl_autoload_call')` (8.5)
- Report the deprecations of internal functions, methods, constants and properties that Phan did not know. Phan gets the deprecated functions and methods of the running PHP from Reflection, but not for an extension that is not loaded, for a `target_php_version` newer than the running PHP, or for constants. The tables of the built-in deprecation checks now have every element that php-src marks as deprecated up to PHP 8.6: 50 more functions (e.g. `assert_options()`, `libxml_disable_entity_loader()`, the `zip_*()` and old `pg_*()` functions), 24 more methods (e.g. `SplObjectStorage::attach()`, `detach()` and `contains()`, `ReflectionMethod::setAccessible()`, `ReflectionParameter::isArray()`), 33 more global constants (e.g. `FILTER_SANITIZE_STRIPPED`, the `ASSERT_*` and `SUNFUNCS_RET_*` constants) and 53 more class constants, most of them the driver constants of the `PDO` class deprecated in PHP 8.5 (`PDO::MYSQL_ATTR_INIT_COMMAND`, `PDO::SQLITE_ATTR_OPEN_FLAGS`). Also emit `PhanDeprecatedProperty` for the DOM properties deprecated in PHP 8.4 (`DOMDocument::$actualEncoding` and `$config`, `DOMEntity::$actualEncoding`, `$encoding` and `$version`), and `PhanDeprecatedFunctionInternal` for a deprecated method called on an internal subclass (`SplTempFileObject::setCsvControl()`, inherited from `SplFileObject`). `internal/check_deprecations_against_php_src.php` lists what the tables are missing
- Fix false positive `PhanTypeMismatchArgumentNullableInternal` and `PhanTypeMismatchArgumentInternal` for passing null to the parameters of internal functions and methods that PHP declares as nullable, such as `mb_strlen($s, null)`, `substr($s, 1, $length)` with a `?int` length, `date('Y', $timestamp)` with a `?int` timestamp, `array_splice($a, 1, null)`, `bcadd($a, $b, null)` or `Closure::bind($closure, null, null)`. About 490 parameters of 350 functions and methods were not nullable in the signature map. They now match the stubs of php-src for PHP 8.1-8.6, for every bundled extension. `internal/check_signature_map_against_reflection.php` reports these differences, `internal/update_signature_map_from_reflection.php` fixes them for the extensions of the running PHP, and the new `internal/update_signature_map_nullability_from_stubs.php` reads them from the stubs of php-src
- Updated parameter types for internal functions which were made nullable in PHP 8.0, allowing null to be passed to represent the behaviour when the parameter was omitted ([#5616](https://github.com/phan/phan/pull/5616)). With `--target-php-version 8.5`, `closedir()`, `readdir()` and `rewinddir()` also accept null again and no longer accept a `Directory` object, which PHP rejects with a TypeError
- Fix `PhanIncompatibleCompositionConstant` for the constants that a trait gets from the traits it uses, which were not checked: they are now checked against the constants of the class using the trait, of its other traits and (before PHP 8.5) of its parent class, as PHP does ("P and Outer define the same constant (C) in the composition of Ch"). Fix false positive `PhanIncompatibleCompositionConstant` for constants with the same value on different lines, such as `[1, 2]`, `null` or `1 + 1` in two traits: the values were compared with their line numbers. Phan now evaluates the values and compares them with `===`, as PHP does, so `1 + 1` and `2`, or `self::A` and `1` when `A` is 1, are compatible, and `[1, 2]` and `[1 => 2, 0 => 1]`, `1` and `1.0`, or an enum case and its backing value are not. `self` in the value of a constant of a trait is the class using the trait. An int value of a constant whose declared type accepts `float` and not `int` is a float, as in PHP (`const float C = 1;` is `1.0`). A value that accesses a constant through a trait (`T::X`, or `self::X` in a trait that uses other traits) is reported, because PHP throws an Error when it evaluates it. `X::class` is the name that PHP gives, resolved with the namespace and the `use` statements (the class does not have to exist), and the integer operators (`%`, `|`, `&`, `^`, `<<`, `>>` and `~`) are evaluated for integers. Values that Phan does not evaluate are not reported: global constants other than `null`, `true` and `false` (`namespace\true` is a constant of the namespace), magic constants other than `__LINE__`, the integer operators for operands that are not integers, operations that throw (such as `%` by zero), operators applied to a class name that Phan resolves through a `use` statement, `self` or `parent` (it may know the name with other letters in uppercase than PHP), a value with a class constant that the declared type converts to float (PHP converts it only if it replaced the class constant at compile time), the value of a constant inherited from the parent class if it depends on the class that `self` is (PHP evaluates it in the scope of the class or of the parent class, depending on whether it evaluated it before), large arrays of literals of which Phan keeps only some elements (`ast_trim_max_elements_per_level`, `ast_trim_max_total_elements`), values that would take Phan more than 3000 steps to evaluate (a constant is evaluated again for each reference to it), and some expressions, such as `?:` and `self::X[0]`. Fix false positive `PhanConstantTypeMismatchInheritance` for a constant declared as `iterable` that overrides a constant declared as `array|\Traversable` (e.g. `?iterable` and `array|\Traversable|null`), which PHP 8.3+ accepts ([#5661](https://github.com/phan/phan/issues/5661))
- Resolve `static` in the parameter and return types of a callable type, which was left as it is. `callable(static):void` in a method of `C` is `callable(\D):void` when the method is called on a `D`, so a `function (D $d)` can be passed (was `PhanTypeMismatchArgumentSuperType`), and `$callback($this)` inside the method is no longer reported. The result of a method that returns `Closure():static` has the type of the object it is called on, including an intersection type, so calling it no longer emits `PhanContextNotObject`
- Fix false positive `PhanTypeInvalidDimOffset` after a condition on a key of an array element, such as `if ($x['a']['b'])`, `$x['a']['b'] !== null` or `is_string($x['a']['b'])`: Phan narrowed `$x['a']` to an array shape with only the key `b`, so reading `$x['a']['c']` afterwards was reported, when `$x['a']` was `array`, `mixed`, untyped or a generic array such as `array<string,mixed>` or the elements of `$_FILES`. The keys of declared array shapes are still checked
- Fix the type of an array element whose key is missing from an array shape when the union type also has generic arrays, such as `$x['n']` for `array{m:array{c:string}}|non-empty-array<mixed,mixed>` (the type of `$x` after `is_string($x['m']['c'])`): it was the type of the unrelated field (`array{c:string}`), so `$x['n']['c']` was `string` and could cause false positives such as `PhanTypeMismatchArgumentInternal`. It is now the type of the elements of the generic arrays, e.g. `string` for `$x['other']` of `array{tax:int}|array<string,string>` (was `int|string`). The type is still unknown when the union type has `mixed` or an object
- Fix false positive `PhanTypeInvalidDimOffset` after a write to a key of an array element, such as `$x['a']['b'] = 1`: Phan set the type of `$x['a']` to an array shape with only the key `b`, so reading `$x['a']['c']` afterwards was reported, when `$x['a']` already existed and was `array`, `mixed`, untyped or a generic array such as `array<string,mixed>` (e.g. an element of `$_SESSION` or of the result of `json_decode()`) ([#4926](https://github.com/phan/phan/issues/4926)). The keys of declared array shapes, of an element assigned before (`$x['a'] = []`) and of an element created by the write are still checked
- A function whose template type has the name of a template type of the class that it returns, with another variance or bound, now gets its return type: for `@template TValue` and `@return Collection<TKey, TValue>` of Laravel's `collect()`, where `Collection` declares `@template-covariant TValue`, `collect($items)->first()` was `TValue|null`, and `PhanTemplateTypeNotUsedInFunctionReturn` was reported for the function. The generic type `Collection<TKey, TValue>` was cached by its name, which does not include the variance or bound of `TValue`, so the function got the class's own `TValue`. This depended on whether the class or the function was parsed first. The same applied to `@template T of Foo` in a function and `@template T` in the class.
- The template types of the parent class in the return type of `parent::method()` are those given by `@extends Parent<T>`, as for `$this->method()`: no `PhanTypeMismatchReturn` ("Returning parent::one() of type T but one() is declared to return T") when the class declares its own `@template T` with another variance or bound than the parent.
- A default value with a comma or a parenthesis in a quoted string, or with a comma in an array, no longer breaks the parameter list of `@method` (`string $separator = ','`, `string $close = ')'`): `@method static string groupConcat(string $column, string $separator = ',', bool $distinct = false)` was reported as `PhanUnextractableAnnotationPart` and the method was not added.
- An assignment in `empty()` narrows the variable as `!($x = expr)` does: after `if (empty($x = f())) { return; }`, `$x` is not null or falsey.
- Don't report `PhanParamTooMany` or `PhanParamTooFew` for a call of a value that may be a `Closure` or `callable` of unknown signature as well as a known closure: after `$progress ??= fn () => null;` for a `?Closure $progress` parameter, `$progress($path, 'skipped')` may call the closure of the caller. The call of a known closure is still reported.
- `@phpstan-require-extends` (or `@require-extends`, `@psalm-require-extends`) on an interface no longer makes the classes that implement it, directly or through an interface that extends it, contain the methods of the required class as abstract methods: each of these classes was reported as `PhanClassContainsAbstractMethod` for every method of the required class (and of its traits), and its static calls of them as `PhanAbstractStaticMethodCall`. The members of the required class can still be used through the interface type (`function f(Auditable $a) { $a->getKey(); }`). A class implementing the interface that does not extend the required class is reported as the new `PhanInterfaceRequireExtendsMissing` (and `PhanInterfaceRequireImplementsMissing` for `@require-implements`).
- A closure or arrow function that captures a boolean variable assigned from a condition (`$isOpt = in_array($field['type'] ?? null, ['a'], true);`, then `function () use ($isOpt) { if ($isOpt) { ... } }`) no longer re-applies that condition when testing the variable: the variables of the condition were looked up in the closure, giving `PhanUndeclaredVariable` ("Did you mean use($field)") and `PhanImpossibleTypeComparison` or `PhanCoalescingAlwaysNull` at the line of the assignment. The condition is still re-applied in the function that assigns the variable.
- `PhanAttributeWrongTargetPromotedProperty` is only reported for an attribute on a constructor-promoted property that supports neither `Attribute::TARGET_PARAMETER` nor `Attribute::TARGET_PROPERTY`. PHP attaches such an attribute to both the property and the parameter and only checks the target in `ReflectionAttribute::newInstance()`, so libraries use property-only attributes (spatie/laravel-data `#[WithCast]`, `#[DataCollectionOf]`) and parameter-only attributes (Symfony `#[TaggedIterator]`, `#[AutowireIterator]`, `#[AutowireLocator]`, `#[AutowireServiceClosure]`) on promoted properties and read them through the matching reflection API. A property-only attribute on a parameter that is not promoted is still `PhanAttributeWrongTarget`.
- Don't report `PhanParamSignatureRealMismatchReturnType` for a method with the return type `static` that overrides a method returning the class or an interface of the class: `function f(): static` for `function f(): self` or `function f(): ParentInterface`. `static` with a return type that the class is not a subtype of (`: stdClass`) is still reported.
- `self` and `static` in the signature of a closure or arrow function declared in a trait refer to the class that uses the trait, as in a method of the trait: no `PhanUndeclaredTypeParameter` ("undeclared type self"), `PhanUndeclaredTypeReturnType` or `PhanTypeInvalidTraitReturn` for `fn (self $model): self => $model`. `self` in a closure outside of a class is still reported. The result of calling such a closure where the class is not known is unknown only when its return type has `self` or `static` in it: an array or array shape without them (`list<int>`, `array{a:int}`) keeps its type.
- An array passed to a parameter of type `Closure` (`array<int,Stringable>|Closure`) is no longer checked as a callable array: no `PhanTypeInvalidCallableArraySize` or `PhanTypeInvalidCallableMethodName`. Arrays and strings are still checked as callables for a parameter of type `callable` or `callable-string`.
- An array default of a public or protected property with no declared type and no `@var` no longer limits the keys the property can have: `public $vars = ['value' => null, 'attr' => []];` then `$view->vars['data']` was `PhanTypeInvalidDimOffset` and `null` (Symfony's `FormView`). The property is analyzed as `public array $vars = [...]` is: the types of the keys of the default are kept, and other keys are `mixed`. Private properties keep the keys of their default, since Phan sees their writes.
- The output parameters of `sscanf()` (and `fscanf()`, which now has them) are not read: `$a = null; sscanf($line, '%s', $a)` is no longer `PhanTypeMismatchArgumentInternal`. The variadic parameter lost the reference type of the signature when it was used for an argument. An output variable keeps its earlier type in addition to `float|int|string` after the call, since it is left unchanged when its conversion fails.
- Signature fixes: `uploadprogress_get_info(string $identifier): ?array` (was without parameters), `RecursiveIterator::getChildren()` and `RecursiveFilterIterator::getChildren()` return `?RecursiveIterator` and `?RecursiveFilterIterator` as in PHP, so an override that returns null is not `PhanParamSignatureMismatchInternal`.
- An arrow function with the return type `never` whose expression never completes (`fn (): never => $this->fail()` with a method declared `never`, `fn (): never => throw new Exception()`, `fn (): never => exit(1)`) is no longer reported as `PhanSyntaxReturnStatementInNever` when `minimum_target_php_version` is 8.2 or newer (PHP 8.1 rejects every arrow function with the return type `never` at compile time), and `AlwaysReturnPlugin` no longer reports it as `PhanPluginNeverReturnFunction`: its implicit return is never reached. An arrow function with the return type `never` whose expression can complete (`fn (): never => 42`), which PHP rejects with a `TypeError` when called, and an explicit `return` in a function with the return type `never` are still reported.
- `++` on a value that can be null (`?int $retry; $retry++`, `$x = null; $x++`) is no longer `PhanTypeInvalidUnaryOperandIncOrDec`: `null++` is `1` without a notice in all PHP versions. `--` on a value that can be null is still reported, since `null--` leaves it `null` and warns since PHP 8.3, and so is `++` on a nullable `bool`, array or object.

- The fallback parser parses more valid code that it reported as a syntax error: `clone` with placeholders (`clone(?)`, `clone($obj, ...)`, php 8.6), `new readonly class {}`, property hooks that return by reference (`&get`), hooks on constructor parameters, `__PROPERTY__`, semi-reserved words in trait adaptations (`f as list;`), negative offsets in interpolated strings (`"$a[-3]"`), the binary prefix of interpolated strings (`b"a $x"`), reserved words in use clauses (`use string as X;`) and calls of a function named `readonly`. It also returns the same offsets as php-ast for `"$a[03]"`, `"$a[0x1]"` and `"$a[key]"`, and no longer mistakes an interpolated string after several spaces for a heredoc. `phan/tolerant-php-parser` is updated to 0.2.2 for this
- `clone(?)` and `clone(...)` are analyzed as partial application of `clone` (a closure that takes an object), with both parsers. They were analyzed as a clone of nothing
- `clone(object: $obj)` and `clone(withProperties: [...], object: $obj)` (php 8.5) are analyzed as a clone of `$obj`: the result has its class, and `clone(object: 42)` is reported (`PhanTypeInvalidCloneNotObject`)

- The fallback parser (`--force-polyfill-parser`, or when php-ast is not installed) now parses valid code that it reported as a syntax error: partial function application (`f(1, ?)`, `f(1, ...)`, `f(a: ?)`, php 8.6), the `(void)` cast (php 8.5), dereferencing and calling array literals and the constants `null`, `true` and `false` (`[0, 1]->prop`, `['A', 'm']()`, `null?->x`), a property with only a modifier for writes (`protected(set) int $x;`), `clone (expr)->prop` and hooks after a constant default value (`public ?int $x = null { get => ... }`). These were 173 of the 217 files of valid code in the tests of php-src that only the fallback parser rejected. The fallback parser now also returns the same node as php-ast for the type `mixed`. `phan/tolerant-php-parser` is updated to 0.2.1 for this. The cached ASTs of the fallback parser are no longer reused after the parser is updated

- The bound of a template type can refer to another template type of the same doc comment, declared before or after it, also through a chain of bounds (`T0 of T1`, `T1 of T2`, ...). In a bound that refers back to itself (`T of \Iterator<T>`, or `A of B[]` and `B of A`), that reference is any type (`\Iterator<mixed>`): `@template TException of \Throwable` and `@template TExceptionValue of TException|class-string<TException>|string` (Laravel 13 `throw_if()` and `throw_unless()`). `TException` in the bound was the class `\TException`, so passing an exception object was `PhanTemplateTypeConstraintViolation` (52 times in a Laravel application). An argument is checked against the bound with the bound of the other template type in its place (`\Throwable|class-string<\Throwable>|string`), so `5` and `new stdClass()` are still reported. A template type without a bound is `mixed` in its place (`TValue of T[]` still requires an array). A closure argument for a parameter of type `Closure(TParams): TExceptionValue|TExceptionValue` is the closure, and not a `TExceptionValue` (and so is any callable for `callable(): T|T`). A bound that Phan cannot read (`@template T of (int`) is reported as `PhanUnextractableAnnotation` instead of leaving the template type without a bound, and a literal string can be a bound (`@template T of 'a@b'`).
- The bound of a template type that refers to a template type of the class is checked with the type that the class gives it: `@template T of TElement` of a method of `Collection` called on a class with `@extends Collection<Delivery>` was reported as `PhanTemplateTypeConstraintViolation` "must be compatible with TElement, but \Delivery was provided", and is now checked against `Delivery`, also through another template type of the method (`@template U of TElement`, `@template T of U`) and for a call on a `Collection<Delivery>` parameter. In the same way, `@extends BaseProvider<CustomerEntity, CustomerCollection>` is checked against the bound `EntityCollection<TEntity>` of `@template TEntityCollection` with `CustomerEntity` for `TEntity`.
- A template type argument satisfies the bound `mixed` (`@template TReturn of mixed`, for a caller that forwards its own `@template T`), and a template type satisfies a bound that is that template type (passing a `TElement` for `@template T of TElement`). These were `PhanTemplateTypeConstraintViolation`.
- `preg_split()` with `PREG_SPLIT_OFFSET_CAPTURE` in its flags returns `list<array{0:string,1:int}>|false`, and with flags of an unknown value either that or `list<string>|false`. `foreach (preg_split($re, $s, -1, PREG_SPLIT_OFFSET_CAPTURE) as [$word, $offset])` was `PhanTypeInvalidExpressionArrayDestructuring`.
- A comparison with a scalar of a value whose real type is not only an array (`json_decode($json, true)`, an `array` with the real type `array|string|float|int|bool|null`) is no longer reported as `PhanTypeComparisonFromArray`/`PhanTypeComparisonToArray`: `$value === false`. It is still reported for a value whose real type is an array, or that only has a phpdoc type.
- A function or method without a declared return type that has both `return;` and `return <expression of unknown type>;` (such as `return $obj->$method();`) returns `mixed|void`, not `void`: assigning its result was `PhanTypeVoidAssignment`, and passing it `PhanTypeVoidArgument`. One with only `return;` still returns `void`.
- A doc comment type with a space before a comma or a comma before `}` in an array shape is read: `array{a: string , b: int,}`.
- Signature fixes: `DateTime::getLastErrors()`, `DateTimeImmutable::getLastErrors()` and `date_get_last_errors()` return `array{warning_count:int,warnings:array<int,string>,error_count:int,errors:array<int,string>}|false` (so `$errors !== false` is not `PhanTypeComparisonFromArray`), `Redis::sPop()`, `RedisCluster::sPop()` and `RedisArray::sPop()` have the optional parameter `int $count` and return `array|string|false` (or the client object, in a transaction or pipeline).
- A method call on a value of type `?object` (or `?mixed`) is no longer `PhanNonClassMethodCall`, as for `?Foo`, `object` and a doc comment `object|null`: `service('routes')->loadRoutes()` for `function service(string $name): ?object` (267 times in CodeIgniter 4). This also applies to a real `object|null` (which PHP normalizes to `?object`), a static call (`$o::make()`), a nullsafe call (`$o?->get()`), and what is left of `?object` after `if ($o instanceof Foo) { return ...; }`. With `strict_method_checking`, `PhanPossiblyNonClassMethodCall` is reported for the null part, as for `?Foo`. A call on `?int`, `?string` or `null` is still reported.
- A real private or protected property that a class declares takes precedence over a `@property`, `@property-read` or `@property-write` annotation for the same name in the scopes where the real property is accessible: the class itself (and its subclasses, for a protected property). The annotation documents what the code outside the class can access through `__get()` and `__set()`. Before, the annotation replaced the property everywhere, so `$this->counter++` in a class with `@property-read int $counter` and `private int $counter` was `PhanAccessReadOnlyMagicProperty` (52 times in CodeIgniter 4), and the property had the type of the annotation in the class. In the class, the property now has its declared type. Outside, the annotation applies as before (reads have the documented type, a write of a `@property-read` is reported, and a write or `unset()` of a `readonly` property goes through `__set()`/`__unset()`). This also applies to an annotation of a parent class or interface for a property that a subclass declares, to a subclass that declares the property again, to a property from a trait (with the template types of `@use`), and to a `@mixin` of the class. A `@property` annotation of a subclass for a property that it inherits (e.g. to narrow its type) and an annotation for a public property still replace the property, but the subclass (and its subclasses) can write a `@property-read` property and read a `@property-write` property where the inherited property is accessible (its own restrictions, such as `readonly` or `@phan-read-only`, still apply there): `$this->db = ...` in a CodeIgniter model with `@property-read BaseConnection $db` for the `protected $db` of its parent class.
- Signature fixes: `call_user_func_array()`, `forward_static_call_array()` and `ReflectionClass::newInstanceArgs()` accept an array with string keys (named arguments), not only a list. `assert()` accepts any value (`mixed`). `SessionHandler::gc()` and `SessionHandlerInterface::gc()` return `int|false`: an implementation declared `: int|false` or `: int` is no longer `PhanParamSignatureMismatchInternal` (one declared `: bool` is still accepted, as PHP's tentative return type allows). `DateInterval::createFromDateString()` returns `DateInterval|false` before PHP 8.3 (which throws `DateMalformedIntervalStringException` instead), and `date_interval_create_from_date_string()` returns `DateInterval|false`.
- A conditional return type whose condition is an enum case or a class constant (`@return ($capability is Cap::Language ? LanguageCapability : ($capability is Cap::Label ? LabelCapability : ...))`) picks the branch of the argument. Phan reads `Cap::Language` as `mixed`, which every argument is, so the first branch was always used: TYPO3's `TcaSchema::getCapability()` returned a `LanguageAwareSchemaCapability` for every case, which was 240 `PhanUndeclaredMethod` such as `getFieldName()`. An enum case argument (`Cap::Label`, also as the default of the parameter) is compared with the enum cases of the condition, and an argument of another type with the values of the class constants (`self::MODE_A`) when they are literals. An argument that is a value of the enum but not a known case (`Cap $c`) gets the union of the branches, as does a condition with a constant that Phan does not know.
- A conditional return type can test a template type of the class or of the method instead of a parameter: `@return (T is 'array' ? ArrayNodeDefinition<$this> : NodeDefinition<$this>)` with `@template T of 'array'|'scalar' = 'array'` on the class, as Symfony 7.3 documents `TreeBuilder::getRootNode()`. The annotation was `PhanUnextractableAnnotation` and the declared return type was used, so `$treeBuilder->getRootNode()->children()` was `PhanUndeclaredMethod` (24 lines in Sulu). The template type is the one of the object the method is called on (`TreeBuilder<'array'>`, `@extends Tree<'scalar'>`, or the default of the template type for an object type without template arguments), or the one inferred from the arguments for a template type of the method. Where it is not known (in the class itself, or without a default), the call gets the union of the branches. A name that is not a template type is reported as before.
- `static` and `$this` as a template argument of a return type (`@return Builder<static>`, `@return ArrayNodeDefinition<$this>`) are the type of the object the method is called on, with its own template arguments. They were the class of the object without them: on a `NodeBuilder<ArrayNodeDefinition>`, Symfony's `arrayNode()` returned `ArrayNodeDefinition<NodeBuilder>`, so `->end()` was a `NodeBuilder` without a parent, and the `->end()` after it returned `null`, which was `PhanNonClassMethodCall` (16 lines in Sulu) and `PhanTypeMismatchArgumentSuperType` (11 lines). A `self` or class type that the return type declares next to it (`@return Box<static>|self`), or that a template type of the return type has for the call (`@return Box<static>|T` with `$c->m($c)`), is kept.
- A template type that a method declares with the name of a template type of its class (`PhanTemplateTypeShadowsClass`) is inferred from the arguments of a call, and is no longer replaced by the template argument of the object or of `@extends`: `@template T` with `@param T $x` and `@return T` on a method of `Box<T>` returned the `T` of the `Box<float>` it was called on, and an argument of another type was `PhanTypeMismatchArgumentProbablyReal`.
- A method called on a union of generic types (`Box<int>|Box<string>`) gets the template types of all of them: `@return T` is `int|string` (it was the type of the first one, `int`), and `@return static` is `Box<int>|Box<string>` (it was `Box<int>`). Only the types of the union that are instances of the class of the method are used: for `A<int>|B<string>`, the `T` of a method of `A` is `int`, also when `B` comes first (it was `string`).
- Named arguments after argument unpacking (`$view->render(...$arguments, slot: $slot)`, valid since PHP 8.1) are no longer reported as `PhanArgumentUnpackingUsedWithNamedArgument` (23 times in Filament). It is still reported for unpacking after a named argument (`f(name: $x, ...$args)`), which is an error, and its message now says that. A named argument after an unpacking is `PhanDuplicateNamedArgument` only when the unpacked arrays are known to supply that parameter: by position (the elements of a literal array or an array shape, or the first element of a non-empty list, counted across several unpackings until one of unknown length), or by a string key (`f(...['b' => 1], b: 2)`). A parameter that an unpacked array may supply is not `PhanMissingNamedArgument` (`f(...$list, b: 2)`, `f(...['a' => 1], b: 2)`, and anything for an array with unknown keys). An unpacking is not counted as supplying more arguments than it is known to have for `PhanParamTooManyUnpack`.
- `SimpleXMLElement::children()`, `addChild()`, `attributes()`, `xpath()`, `getChildren()` and `current()` (and those of `SimpleXMLIterator`) return `static`, and iterating over a `SimpleXMLElement` gives elements of its class: PHP creates the elements of a document with the class that was passed to `simplexml_load_string()`. A method of a subclass called on `$this->children()`, `$this->addChild()` or an element of `foreach ($this as $child)` was `PhanUndeclaredMethod` (19 times in Magento). The bundled stub used when the `simplexml` extension is not loaded (`internal/stubs/simplexml.phan_php`) is regenerated from PHP 8: `SimpleXMLElement` itself is the `RecursiveIterator` there, so `current()` and `getChildren()` are declared without the extension too.
- A `readonly` class that uses a trait with a `@property`, `@property-read` or `@property-write` annotation is no longer `PhanInvalidTraitUse` ("cannot use trait ... with non-readonly property"): the annotation does not declare a property (18 times in TYPO3, for Guzzle's `StreamDecoratorTrait` and others).
- A call of `extract()` or `array_multisort()` with an array that is not a variable (`extract($this->getData())`) is no longer `PhanTypeNonVarPassByRef`: PHP passes these parameters by reference only when it can ("prefer-ref") (7 times in Concrete CMS).
- A parameter without a native type and with the default `null` accepts `null`, as in PHP, when its `@param` type does not include it: `@param string $type` for `$type = null` is `string|null`. A method `supports($resource, $type = null)` with `@param string $type` was `PhanParamSignatureMismatch` against an interface method with `?string $type = null` (5 times in Sulu), and passing a `?string` to it was `PhanTypeMismatchArgumentNullable`. The message of such a mismatch also showed the default as `= unknown`. The body of the function is still analyzed with the documented type. This does not apply to a parameter with a native type (`?string $x = null` with `@param string $x` is still `PhanTypeMismatchDeclaredParamNullable`).
- `is_iterable($x)` narrows a `mixed` part of the type of `$x` to `iterable`, as it already did for a type that is only `mixed`: `$forms = $opts['forms'] ?? []; assert(is_iterable($forms));` was `array{}`, and the `foreach` over it `PhanEmptyForeach` (Sulu).
- An intersection of a template type and a class or interface (`@param Workflow&T $object` with `@template T of Dim`) is no longer `PhanImpossibleIntersectionType`: the template type can be a class that implements both. The bound of the template type is still checked (`T&string` with `@template T of int` is reported). Passing such a value to a parameter of a template type with a bound is not `PhanTemplateTypeConstraintViolation` when a part of the intersection satisfies the bound (Sulu).
- `(int)$x` has the type of `$x` when that is already an int type (`positive-int`, `int<1, max>`, a literal): `return (int)$this->uid;` in a method declared `@return int<1, max>|null` was `PhanTypeMismatchReturn` (TYPO3).
- A `positive-int` is no longer accepted where a `negative-int` is expected, and the reverse: they have no value in common. This is reported as `PhanTypeMismatchArgument`, `PhanTypeMismatchReturn`, `PhanTypeMismatchProperty` and so on, as an `int` or a `non-zero-int` already was.
- Initializing a `readonly` (or `@phan-read-only`) property in `__unserialize()` is no longer `PhanAccessReadOnlyProperty`: it initializes an object that is created without calling the constructor (3 times in Tempest). An assignment in `__wakeup()` is still reported, since PHP restores the properties before calling it.
- Issue messages show `__NAMESPACE__` as written, not as `__NAME__`.
- Issue messages show an increment or decrement of a property as written (`++($this->count)`), not as `($this->count - -1)`.
- `PhanAccessMethodInternal`, `PhanAccessPropertyInternal` and `PhanAccessClassConstantInternal` name the `@internal` element that is accessed and its namespace: the method of the parent class or the trait that declares it (`\Doctrine\DBAL\Connection::getParams() of namespace \Doctrine\DBAL`), not the class that inherits it (`\TYPO3\CMS\Core\Database\Connection::getParams() of namespace \TYPO3\CMS\Core\Database ... from namespace \TYPO3\CMS\Core\Database`, 50 times in TYPO3). A member that is only internal because the class it is accessed through is `@internal` is still named with that class.
- A subclass gets the phpdoc types that a method of its parent class inherits from an interface (or from another method it overrides). With `@implements RepositoryContract<T>` on `abstract class Repository` (whose `findOneBy()` has only `@inheritDoc`, no doc comment, or a doc comment without `@return`) and `@extends Repository<Album>` on `AlbumRepository`, `$albumRepository->findOneBy([])` was the declared `?Model`, not the `T|null` of the interface for `Album`: 30 fewer issues in koel (`PhanTypeMismatchArgumentSuperType` and `PhanTypeMismatchReturnSuperType`) and 2 in Sylius. The copies of the method in the subclasses were made before the parent's method inherited its types. A subclass that also implements an interface declaring the method still gets the type of that interface (which may be narrower). A subclass without template arguments (`class PlainRepository extends Repository`) gets the bound of the template type (`Model|null`), and a subclass never gets a type that is less precise than the declared type of the method. This also applies without template types, to parameter types (`@param T $entity`, inherited with `@inheritDoc` or by a parameter without a native type: passing a model of another class to `$albumRepository->save()` is now reported), through several abstract classes, an interface that `@extends` another, and a method of a trait used by the parent class.
- A key type `K` of `array<K, V>` that `@implements Pair<TKey, T>` maps to a template type of the class is kept (`array<TKey, T>`), so a subclass with `@extends Base<string, Album>` gets `array<string, Album>`. It became `T[]`.
- `PhanPluginPrintfNoArguments` suggests what fits the function: the string itself for `sprintf()` and `vsprintf()` (which return it, so `echo` was wrong), `echo` for `printf()` and `vprintf()` (`vprintf()` prints, so `fwrite` was wrong), and `fwrite` for `fprintf()` and `vfprintf()`.
- The keys of the matches of `preg_match()` and `preg_match_all()` are inferred correctly for lookbehind assertions (`(?<=...)`, `(?<!...)`), which were read as a named group with a garbage name, so the real named groups were `PhanTypeInvalidDimOffset` (FreshRSS). Lookahead (`(?=...)`, `(?!...)`), atomic groups (`(?>...)`), options with a group (`(?i:...)`), conditional groups (`(?(1)...|...)`), backreferences and subroutine calls (`(?P=n)`, `(?P>n)`, `(?R)`, `(?1)`, `(?&n)`), backtracking verbs (`(*SKIP)`), PCRE2 assertions (`(*pla:...)`), `\Q...\E` (also in a character class), parentheses in a character class (`[(]`), comments of the `x` modifier and the inline options that change it (`(?x)`, `(?-x:...)`, `(?^)`, scoped to their group), and the `n` option and modifier are also understood. Those patterns gave `string[]` or a wrong shape. A pattern with something that is not understood (e.g. `(*MARK:name)`, which adds the key `MARK`) still gives `string[]`.
- A trait alias that does not name its trait (`use A, B, C { __construct as private init; }`) takes the method of the one trait of the `use` statement that has it (or a trait it uses), as PHP does. It was `PhanAmbiguousTraitAliasSource` whenever the statement used several traits, and the alias was not declared, so its calls were `PhanUndeclaredMethod` (Sylius). The traits may be declared after the class: this is resolved when the class imports the methods of its traits. `PhanAmbiguousTraitAliasSource` is still reported when several of the traits have the method, or none (PHP refuses both).
- A trailing comma in the type arguments of a doc comment type (`array<string, array<array-key, string,>>`, `list<int,>`), as PHPStan allows, is read like an array shape with a trailing comma already was. It was `PhanUnextractableAnnotationElementName` and `PhanUnextractableAnnotationSuffix`, and the type was `array` (Sylius).
- `static::NAME` in a class that is not final, for a constant that is not `final`, no longer has the value of the constant in the class that declares it, since a subclass can override it: `return static::NAME;` with `const NAME = null;` in a method declared to return `string` was `PhanTypeMismatchReturn` (Sylius). It has the declared type of the constant (PHP 8.3), or else its `@var` type, or else: `null` is unknown, `true` and `false` are `bool`, and an array shape is a generic array (`['a' => 1]` is `array<string,int>`, so `static::MAP['b']` is not `PhanTypeInvalidDimOffset`). A literal string or int is kept (it is often a class name, as in `static::MODEL::find()`). `self::NAME`, a `final` constant, and `static::NAME` in a final class keep the value.
- The names of named arguments to an internal function that the PHP running Phan does not have (an extension that is not loaded, or `imagewebp()` when GD has no WebP support) are checked against the parameters of Phan's signature map. Every named argument was `PhanUndeclaredNamedArgumentInternal` (koel), and its type was not checked. A required parameter that is not passed is reported as `PhanMissingNamedArgumentInternal`, as for other internal functions.
- A magic method with template types (`@method static T applyFilters<T>(string $filter, T $value, mixed ...$args)`, `@method T only<T of \Countable>(T $value)`, `@method U pick<T of int, U of T>(T $a, U $b)`) is declared, and its template types are inferred from the arguments of a call, as for a method with `@template T`. A template type of the method with the name of a template type of the class is the method's own, also in a subclass (`@extends Base<string>`), a class using the trait, and a `@mixin`. The annotation was `PhanUnextractableAnnotation` and the method was not declared (koel).
- `isset($a['k'])`, `!empty($a['k'])` and `array_key_exists('k', $a)` on a variable that is known to be the empty array (`$prev = [];` before a loop that assigns another array to `$prev` at its end) no longer narrow it to an array shape with only that key: the variable is another array, which may have other keys (`array{k:mixed}|non-empty-array<mixed,mixed>`). `$prev['c_name']` was `PhanTypeInvalidDimOffset` after `if (!empty($prev['c_id']))` (FreshRSS). The narrowing of a non-empty array shape is unchanged. (The underlying cause is that the body of the loop is analyzed with the type of `$prev` before the loop; this is not changed.)
- The messages of argument type mismatches (`PhanTypeMismatchArgument`, `PhanTypeMismatchArgumentNullable`, `PhanTypeMismatchArgumentReal`, `PhanTypeMismatchArgumentInternal` and the other variants) show the type of the argument, not that type with all of its ancestor classes and interfaces: `$c of type ?\C` instead of `$c of type ?\C|?\I|?\P` (about 90 messages in koel). Only the message text changes.
- After `extract($array)` of an array whose keys Phan does not know (`array`, `array<string,T>`, an untyped value, or an array shape together with other array types), the reads of variables Phan does not know of in that function are no longer `PhanUndeclaredVariable` (also as a named argument, in `compact()`, `use (...)`, `$x .= ...` and `$x[] = ...`), and a variable that was only assigned on some branches before the call is no longer `PhanPossiblyUndeclaredVariable` (also for `$x['k']`): the call may have defined them. Their type is the value type of the array (`int` for `array<string,int>`), or `mixed`. A read after an `extract()` on only some of the branches is `PhanPossiblyUndeclaredVariable`. The flags are followed: integer keys (`list<T>`) only create variables with `EXTR_PREFIX_ALL` and `EXTR_PREFIX_INVALID`, `EXTR_PREFIX_ALL` and `EXTR_PREFIX_IF_EXISTS` only create names that start with the prefix and `_`, and `EXTR_IF_EXISTS` creates none; flags or a prefix that are not literals allow any name. A variable unset after the call is undeclared until another `extract()`. A read before the call, in another function or closure, or after `extract()` of an array shape with known keys is reported as before. (209 `PhanUndeclaredVariable` lines in QloApps.) `extract()` of an array shape with `EXTR_PREFIX_*` now defines `$prefix_key`, as PHP does (it defined `$prefixkey`), and also `$prefix_N` for integer keys.
- The key type of an object of a class that declares `@implements IteratorAggregate<TKey, TValue>` (or `Iterator<TKey, TValue>`) itself is `TKey`, as for a class that inherits such an interface: it was taken from the iterator that `getIterator()` returns (`int|null|string` for `ArrayIterator`). Passing a generic collection to a parameter `iterable<TKey, TValue>` (`Collection::merge()`, `concat()`, ...) no longer reports `PhanTemplateTypeConstraintViolation` (`must be compatible with int|string, but int|null|string was provided`), 85 lines in Coolify. The key of an internal iterator (`ArrayIterator::key()`) is no longer nullable as the key of an iteration (`foreach ($array_iterator as $k => $_)` has `$k` of type `int|string`), since `key()` is only null when the iterator is not valid.
- The truthiness of a field in a condition (`if ($x['a']['b'])`) no longer narrows a container of the field that has no array type (its type is unknown, `mixed` or an object) to an array shape: `$x['a']` may be an `ArrayAccess` object, and `if ($app['config']['useRedis']) { $app['config']->set(...); }` reported `PhanNonClassMethodCall` (twice) for an `$app` of unknown type. Fields of containers that are known to be arrays are narrowed as before.
- A loose `in_array($needle, $haystack)` (without `true` as the third argument) narrows the needle to the types of the elements only when loose comparison cannot match an element of another type: a string (or `?string` when no element is falsey) with string elements, an int with int elements, an object with object elements. An object with `__toString()` compared with strings (`if (in_array($type, ['mysql', 'redis'])) { $type->value(); }` was `PhanNonClassMethodCall on 'mysql'|'redis'`), a value of unknown type, or a string compared with ints keeps its type. `PhanSuspiciousWeakTypeComparison` is still reported for such calls, and strict calls narrow as before.
- `count($x)` in a condition (`if (count($x) > 0)`, `if (count($x))`) no longer narrows a value of unknown type, `mixed` or `object` to `Countable|array`: a countable object has other methods, and `$v->map(...)` after it was `PhanUndeclaredMethod Call to undeclared method \Countable::map` (10 lines in Coolify). Known types are narrowed as before (`?array` to `non-empty-array`, `ArrayObject|false` to `ArrayObject`), and `is_countable($x)` still narrows to `Countable|array`.
- `Sub::method()` for an instance method, called from an instance method of an ancestor of `Sub` (`Order::getCartRules()` in `OrderCore`, where `Order extends OrderCore`), is no longer `PhanStaticCallToNonStatic`. PHP 8 passes `$this` to such a call when `$this` is an instance of `Sub`, and throws an `Error` only when it is not, which Phan cannot prove (10 lines in QloApps). Such a call from a static method, or from a class that is not an ancestor of `Sub`, is reported as before.
- `is_callable([$obj, 'name'])` with a literal method name shows that the method exists in the code it guards, as `method_exists($obj, 'name')` does: `if (is_callable([$this, 'setDayValues'])) { $this->setDayValues(); }` is no longer `PhanUndeclaredMethod`. A method that `method_exists()` or `is_callable()` showed to exist is also accepted in an array callable (`call_user_func([$this, 'init'])`, `array_map([$this, 'init'], ...)`), which was `PhanUndeclaredMethodInCallable`.
- A method, property or constant name whose type is a union of string literals and other types (`''|string`, from a function returning `($value is '' ? '' : string)`) is no longer checked as if it were its literal: `$this->{Str::camel($key)}()` was `PhanUndeclaredMethod Call to undeclared method \M::` with a list of every method of the class as suggestions. Names whose types are only string literals are checked as before.
- Comparing an object of a class that implements `ArrayAccess` with a scalar (`$s == 'x'`, `$s != ''`, `$s === 'inactive'`) is no longer `PhanTypeComparisonFromArray`/`PhanTypeComparisonToArray` (`array to string comparison`): the object is not an array (a `Stringable` one is compared through `__toString()`). With `redundant_condition_detection`, `===` with a string is still `PhanImpossibleTypeComparison`.
- `UnusedSuppressionPlugin` does not report a suppression as unused in quick mode (`--quick`) when its issue type is one that a loaded plugin cannot emit in quick mode, because the plugin analyzes the nodes of functions and methods, which quick mode does not keep: `PhanPluginNeverReturnFunction`/`Method` (`AddNeverReturnTypePlugin`), `PhanPluginPreferNamespaceUseParamType`/`ReturnType` (`PreferNamespaceUsePlugin`), `PhanPluginPossiblyStatic*` (`PossiblyStaticMethodPlugin`) and `PhanPluginUseReturnValueNoopVoid` (`UseReturnValuePlugin`). A plugin lists such issue types in a public constant `ISSUE_TYPES_NOT_EMITTED_IN_QUICK_MODE`.
- In quick mode (`--quick`), the fallback types of the variables of a function (inferred from all of its assignments, e.g. for the else branch of `if ($is_first)` in a loop that sets `$is_first = false`) are inferred again: they need the node of the function, which quick mode does not keep, and the node of the function being analyzed is now used. `$is_first` after such a loop was `?''|?'0'|?0|?0.0|?array{}|?bool` instead of `bool`, and `PhanSuspiciousTruthyCondition` was reported for `if ($is_first)` with `error_prone_truthy_condition_detection`.
- `isset($x['a'][$i])` shows that `$x` is defined in the code it guards also when the type of `$x` is unknown: a variable assigned on only some of the branches before it was `PhanPossiblyUndeclaredVariable` when it was read in that code (e.g. `if (isset($availableRoomTypes['roomTypes'][$id])) { ... $availableRoomTypes['roomTypes'][$id] ... }` where `$availableRoomTypes` was the result of an untyped method). A truthy field (`if ($x['a']['b'])`) of a container whose type has no array type (see above) still shows that `$x` is defined and not null or false.
- An assignment no longer changes the type of a property that has a declared type (a native type, `@var`, or `@property` for a magic property), unless `track_all_inferred_types` is enabled. The types of the assignments that a process had analyzed so far were added to the declared type, so the issues about a read of the property depended on the order in which the files were analyzed and on the number of processes (`-j`):
  - A non-null value assigned to a nullable property made it `?string|string`, which hid `PhanTypeMismatchArgumentNullable` (and the other nullable issues) for the reads analyzed after the assignment: `check($user->password)` for `@property ?string $password` was reported or not depending on which file came first. Such reads are now always reported.
  - A property declared as `array`, `array|null`, `mixed` or with a type of an object collected the shapes and classes of what was assigned or appended to it (`$this->tree[] = [...]`, `self::$local[$key] = $value` with the values of every call site that had been analyzed), and the messages, and sometimes the issues, about the reads of it changed with the order of analysis. In the function that assigns the property, the assigned type is still used.
  - `[$this->prop] = [null];` replaced the type of a declared property with `null` for the code analyzed after it.
  - On TYPO3, the output of `-j 1` and `-j 4` differed in 180 lines and now in none (QloApps: 360 and 148, Leantime: 7 and 0, FreshRSS: 3 and 0, koel: 2 and 0); the remaining differences come from untyped properties and from functions without a declared return type. Not counting `PhanGenericConstructorTypes`, the output changes by about +77/−56 issues for TYPO3, +11/−6 for FreshRSS, +9/−9 for Leantime, +8/−14 for koel and +31/−113 for QloApps (counted by file, line and issue type): mostly nullable reads of properties declared as nullable (e.g. `$this->userSession` that an initialization method sets), and fewer issues about types that had piled up in declared `array` properties. A loose phpdoc type is now taken at its word: `@var \Closure|mixed|object|null` and `@var iterable<Entry>` no longer get the class or `Generator` that is assigned to them.
- `isset($obj->prop)` and `if ($obj->prop)` narrow `$obj->prop` for a variable `$obj` (they only did for `$this->prop`), as `$obj->prop !== null` does: `if (!isset($plugin->id)) { throw ...; } disable($plugin->id);` is no longer `PhanTypeMismatchArgumentNullable`. In the function that assigns a property with a declared type, `$obj->prop` (for a variable `$obj`) has the assigned type, as `$this->prop` already had: after `$obj->prop = <value>;` (`if (!isset($o->position)) { $o->position = ++$n; }`, `$box->value = new Derived(); $box->value->derivedOnly();`), `$obj->items[] = 1;`, and destructuring `[$obj->p] = ['x'];` or `[$this->p] = ['x'];`. A value that is not compatible with the declared type is not used, an int assigned to a `float` property is a float, and a scalar that PHP converts in coercive mode is not used. A property assigned by reference (`preg_match($re, $s, $obj->matches)`, also `self::$matches`, `static::`, `parent::` and `ClassName::`) has the assigned type too, and so does a property that is the key or value of a `foreach` in the loop body (after a loop that may not run, the types are normalized, so `'x'` or a `?string` element is `?string`). Nothing is inferred for a magic property (`__set()`) or a property with a `set` hook, which can store something else, also for `$this->prop` (it was the assigned value), except for `$this->prop` inside the hooks of that property, which writes the backing value. For a variable that may be an instance of several classes (`IntBox|FloatBox $box`), the property has the types stored by each of them (`1|1.0`), also after destructuring and a by-reference output. A write to `$b->prop` also gives its type to what was inferred for `$a->prop` and `$this->prop`, since `$a` may be the same object (`$b = $a; $b->data = [...]`), and a reference to the whole property forgets it; a variable whose class cannot be that of `$b` (an unrelated class, or a final class; compared without template arguments) is not changed. A write through another variable by a method call (`$b->replace()`) or to a property with a name that is not known (`$b->$name = ...`) does not change what was inferred for `$a->prop`. As for `$this->prop`, a call of a method on `$obj` that may assign the property widens it to the declared type. Assigning `$obj` in any way (also `[$obj] = ...`, `foreach (... as $obj)`, `catch`, `global`, `static`, `extract()`) forgets what was inferred about its properties, and so do `foreach (... as $obj->prop)`, `unset($obj->prop)`, and a reference to the property or to an offset of it (`$r = &$obj->prop['k']`, `foreach ($obj->prop as &$v)`, `[&$obj->prop]`, `['k' => &$r] = $obj->prop`, `preg_match($re, $s, $obj->prop['k'])`), also for `$this->prop`. A property with a dynamic name (`$obj->$name`) is resolved if `$name` is a known string; otherwise a write, reference or `unset()` forgets what was inferred for every property of the object.
- After a call of a method that may assign null to a property declared as nullable, the property is `?T` instead of `T|null`, so a read of it that is passed to a non-nullable parameter is reported (`PhanTypeMismatchReturnNullable` instead of nothing).
- A write to a property (with a declared type) that is not tracked precisely no longer keeps the type inferred before: it has its declared type without null in the rest of the function only when the write guarantees that it is not null, and its declared type otherwise. A write inside the property (a reference to an offset, `$r = &$x->prop['k']`, or an offset passed by reference, `sort($x->prop['k'])`: PHP creates the array or throws) and an argument for a parameter of an internal function by reference whose type is not nullable (`sort($x->prop)`, which throws for null) give the declared type without null. A write to the contents of the property (`foreach ($x->prop as &$v)`, `['k' => &$r] = $x->prop`) gives the declared type without null only if the property was not null before. A reference to the whole property (`$r = &$x->prop`, `[&$x->prop]`, `foreach (... as &$x->prop)`) or an argument for a parameter by reference of a function that is not internal (`function f(&$a)`) may write anything, including null: what was inferred is forgotten. A parameter by reference marked `@phan-ignore-reference` is not a write. This applies to `$this->prop`, `$x->prop` and every static property. For `$x->prop`, the type is that of a read of the property (with the template types of `$x`), and nothing is inferred when `$x` may be an instance of several classes. A `foreach` whose target is an offset of a property (`foreach ($values as $x->prop[])`) writes inside the property. A call of a function or method widens the types of the static properties that its body assigns, as calls through `self::` did, and gives the static properties of other classes the type after an untracked write; creating a closure from a callable (`f(...)`, `C::m(...)`, `$o->m(...)`) is not a call, and calling a generator function (that cannot be overridden) does not run its body, for the static properties and for the properties of the object. A call through `self::`, `static::` or `parent::` also updates the static properties of other classes.
- `ClassName::$prop` has the type inferred in the scope from assignments (also of offsets, destructuring and by-reference arguments) and from conditions (`=== null`, `isset()`, `instanceof`, `is_array()`, truthiness, early returns), as `self::$prop` already had: `if (Reg::$instance === null) { Reg::$instance = new Reg(); } return Reg::$instance;` is no longer `PhanTypeMismatchReturnNullable`. The class name (also a `use` alias, or a subclass that inherits the property) is resolved to the property that it declares, so `self::$prop` and `Reg::$prop` share it, while another class with a property of the same name, or a subclass that redeclares it, does not. For the properties of the class in scope, what is inferred is updated as for `self::$prop` (also after `Reg::reset()`); for those of other classes, it is forgotten after a call of a function or method that is not internal. A static property with a dynamic class or name (`$class::$prop = v`, `self::$$name = v`) forgets what was inferred for every static property.
- With `allow_overriding_vague_return_types` (or `override_return_types`), a function declared to return a nullable type (`?object`) keeps a nullable return type when the types of its return statements are added to it (`?object|Foo` hid nullable results).
- In the code that `in_array($var, $array)` guards, a possibly undefined `$var` is defined also when the type of the elements of `$array` is unknown (as it already was when they are known), so it is reported once, at the first read, and not again at each read in that code (QloApps `WebserviceRequest.php`, where `$available_filters` is built from a property declared as `array`).
- `PhanGenericConstructorTypes` for a generic class without a constructor (e.g. `Laminas\Stdlib\PriorityQueue`, TYPO3's `ObjectStorage`) is reported at each `new` that the template types can't be inferred for. It was reported once per analysis process, at the first instantiation that the process analyzed, so the number of reports depended on `-j` and on the order of the files (`new PriorityQueue()` in Sylius: 2 lines with `-j 1` and 8 with `-j 4`, now 12 with both; all of these issues in TYPO3: 7 and 9, now 35; koel: 2, now 7). A class with a constructor is still reported once, at the constructor, also when an instantiation was analyzed first (such as `new Foo()` as the default of a parameter), and a placeholder constructor of a class without one no longer counts as a constructor.
- A property that a class with `__get()` does not declare no longer has only the type of an assignment made somewhere else when that assignment is analyzed before any read: one `$input->filters = ['q' => 'x']` in a test gave `$input->filters` that type at every read in the project, with e.g. `PhanTypeMismatchDimFetch`, `PhanTypeMismatchForeach` or `PhanTypeMismatchArgument` as the result. The property now starts with the return type of `__get()`, as it already did when a read was analyzed first, and the types of assignments are added to it.
- `PhanGenericConstructorTypes` is no longer reported at the instantiations of a generic class that is declared in a file excluded from analysis (`exclude_analysis_directory_list`), as it already was not for such a class with a constructor: `new ModelNotFoundException('...')` (Laravel's `@template TModel` class without a constructor) was reported at each `new`, 375 lines in one project.
- Fix the return type of a `clamp()` declared by the analyzed code with template types, as the polyfill of `symfony/polyfill-php86` is (`@template V`, `L`, `H` and `@return V|L|H`): when Phan ran on PHP 8.5 or older, the type of `clamp($page, 1, 50)` was the unresolved `H|L|V`, and e.g. `PhanTypeMismatchArgument` was reported where the result was passed to an `int` parameter. The template types are now resolved from the arguments, as they are for a function of any other name. (The same applies to a `preg_split()` declared by the analyzed code.)
- A class that declares a static property and a magic property of the same name (with `@property` in its doc comment or in the doc comment of a parent or child class, accessed through `__get()`/`__set()`), as Eloquent models can (e.g. Flarum's `Post::$type`), is no longer reported as `PhanAccessPropertyNonStaticAsStatic` for `Cls::$prop`: a static access uses the static property, and an instance access (`$obj->prop`) uses the magic property. An instance access of a static property without a magic property is still reported as `PhanAccessPropertyStaticAsNonStatic`.
- `static::class` in a class that is not final is `class-string<ClassInScope>`, no longer the literal name of the class in scope: an array lookup such as `self::MAP[static::class]` with the names of the subclasses as keys is no longer reported as `PhanTypeInvalidDimOffset` and typed `null` (which led to e.g. `PhanTypeMismatchArgumentReal`), and `$class = static::class; new $class()` in an abstract class is no longer reported as `PhanTypeInstantiateAbstract`. `self::class`, and `static::class` in a final class or an enum, are still the literal name.
- A nullable DNF type `(A&B)|null` accepts `null` and a nullable object of both types: passing `?Book` (where `Book extends Model implements Ownable`) to a parameter `(Model&Ownable)|null` is no longer `PhanTypeMismatchArgumentNullable`, and assigning it to a property of that type is no longer `PhanPossiblyNullTypeMismatchProperty`.
- With `enable_include_path_checks`, an include of a missing file is not reported as `PhanMissingRequireFile` when it is the first statement of an `if` whose condition is `file_exists()`, `is_file()` or `is_readable()` of the same path, as in the `public/index.php` of Laravel applications: `if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) { require $maintenance; }`, or the same literal path in the condition and the include. The path must consist only of string literals, `__DIR__`, `__FILE__` and `.`; other forms of checks (`!file_exists()` with `return`, `&&`, `?:`, variables assigned elsewhere, constants) are reported as before.
- A call of a function that is not declared is no longer reported as `PhanUndeclaredFunction` when it is guarded by `function_exists()` with the same literal name: in the statements of `if (function_exists('f')) { f(); }` (also `elseif`), in `function_exists('f') ? f() : ...` and in `function_exists('f') && f()`, also when the condition is a chain of `&&` with `function_exists('f')` as one operand. A call is also guarded after an earlier statement `if (!function_exists('f')) { return; }` of the same or an enclosing statement list of the function body (or of the global scope), when the `if` has no `else`/`elseif`, its statements never fall through (`return`, `throw`, `exit`, `continue`, `break`), and its condition is `!function_exists('f')` or a chain of `||` with that as one operand (not when a `goto` label is declared between that `if` and the call). The name is compared case-insensitively and without a leading `\`; an unqualified call `f()` in namespace `NS` is guarded by `function_exists('f')` and by `function_exists('NS\f')`, a fully qualified or `namespace\` call only by its own name. Still reported: a call in an `else` branch, before such an early exit or after one in a nested block that does not contain the call, after `if (!function_exists('f') && $x) { return; }`, with `||` or `!` in a positive guard, with a name in a variable or constant, with `is_callable()`, a qualified call (`Sub\f()`) or a call of a function imported with `use function`, and a call in a closure, arrow function, function or class declared inside the guarded code. `PhanUndeclaredFunctionInCallable` is not affected. For a call of an internal function that is not available (Phan only has its signature, see `ignore_undeclared_functions_with_known_signatures`), `extension_loaded('...')` with any literal name guards the call in the same positions as `function_exists('f')`; the extension name is not compared with the function's extension (Phan does not know it), and a call of a function that Phan has no signature for is still reported.
- An enum that implements an interface with a property that has a `get` hook (`public int $value { get; }`, `public string $name { get; }`) is no longer reported as `PhanClassContainsAbstractMethod`: the built-in readonly `$name` and `$value` of the enum implement the `get` hook, as they do in PHP 8.4+. A `set` hook, and `$value` on an enum that is not backed, are still reported.
- `$this->prop` in a trait or class that declares its own private property `prop` is no longer reported as `PhanAccessPropertyPrivate` for a private property `prop` of another class when `$this` has been narrowed to that class (`assert($this instanceof Base)` in a trait whose using class extends `Base`): PHP accesses the property of the trait or class in scope. A read or write of `$this->prop` after such a narrowing in a trait or class that does not have `prop` is still reported.
- `$this` in a closure or arrow function that is not `static`, declared in a static method (also nested in another such closure), is no longer reported as `PhanUndeclaredThis`: the closure has no `$this` when it is created, but `Closure::call()`, `Closure::bind()` or `bindTo()` can bind it to an object later, as in `return $b->call(fn() => $this->name);`. `$this` is an `object` of an unknown class there (unless `@phan-closure-scope` gives one). Still reported: `$this` in a `static function` or `static fn`, `$this` in the static method itself, and `$this` in a closure in a global function or in the global scope.
- A variable that is first assigned in the body of a `for` loop whose condition is true for the initial value of its loop variable is no longer `PhanPossiblyUndeclaredVariable` after the loop: in `for ($i = 0; $i < 4; $i++) { $code[] = 0; } return $code;`, the body runs at least once. This applies when the only init expression assigns an integer or float literal to a variable and the only condition compares that variable with an integer or float literal (`<`, `<=`, `>`, `>=`, `==`, `!=`, and `!==` when the values differ; not `===`), and the initial value is a whole number of at most 2**53 in size (`0`, `0.0`; not `1.5`). A loop with an unknown bound (`$i < $n`), one that never runs (`$i < 0`), an init that is not a literal (`$i = f()`, `$i = -1`), several condition expressions or no init is reported as before, and so is a variable that the body assigns only after a `break` or `continue` or only in an `if`.
- `$this->prop++`, `++$this->prop`, `$this->prop--` and `--$this->prop` (also on a static property) give an `int` when the type of the operand is not known there or is `int` or `null`, instead of `float|int`: an untyped property that is only assigned `0` and incremented in another method is no longer `float|int`, so `$this->n % 10` is no longer reported as `PhanTypeInvalidModuloOperand`. `null--` stays `null` (`?int`). A property that is also assigned a float is still `float|int`, and `$this->prop += 1` is unchanged.
- Reading `$a[$k]` in `empty($a[$k])` or `isset($a[$k])` to narrow the type of `$a` in the branches no longer reports issues that the read itself does not report: `if (empty($a[$k]))` with a nullable `$k` no longer reports `PhanTypeMismatchDimFetchNullable` (as `return empty($a[$k]);` does not), and the narrowing that a condition such as `empty($a[$k])`, `is_string($a[$k])` or `!empty($a[$k])` applies to `$a[$k]` is no longer reported as `PhanTypeMismatchDimAssignment` ("When appending to a value of type ...") or `PhanTypeArraySuspicious`. A read of `$a[$k]` outside of `isset()` and `empty()`, and an assignment `$a[$k] = $v` with an invalid index, are reported as before.
- `implode()` and `join()` no longer report `PhanTypeMismatchArgumentInternal` or `PhanParamSpecial2` ("... takes string[]") for an array whose elements are `null`, `bool`, `int`, `float`, `string` or of an unknown type (`mixed`): `implode(",", ['a', $b, 'c'])` with a `?string` `$b` or a `list<?string>` is valid, as `implode()` converts each piece to a string itself (`null` becomes `''`), with or without `strict_types`. An array with an element that is an array or an object without `__toString()` is reported as before.
- UseReturnValuePlugin: a call of a function or method with the return type `never` (or `exit()`) that is the body of an arrow function is no longer reported as `PhanUseReturnValueOfNever`: the body of an arrow function is an implicit return, and `static fn () => fail()` or `static fn () => exit(1)` is the only way to write an arrow function that never returns. A value used in the body (`fn () => foo(fail())`, `fn () => fail() + 1`) and an explicit `return fail();` are reported as before.
- With `strict_property_checking`, an assignment of a value of more than one type that includes `static` to a property of the class, such as `static::$instance ??= new static()`, `$this->client ??= new static()` or `self::$x = $cond ? new static() : null` for a `?self` or `?ClassName` property, no longer reports `PhanPartialTypeMismatchProperty` ("static is incompatible"): `static` in a class is resolved to that class, as it already was for an assignment of a single type. `static` assigned to a property of an unrelated class, and other incompatible types such as `static::$instance ??= new stdClass()`, are reported as before. A `null|static` value assigned to a property that is not nullable is now reported as `PhanPossiblyNullTypeMismatchProperty` ("null is incompatible") instead.
- `isset($this->prop)`, `isset($obj->prop)`, `isset($obj?->prop)`, `isset(self::$prop)` and `$this->prop ?? $default` on a typed property declared without a default value are no longer reported as `PhanRedundantCondition` or `PhanCoalescingNeverNull`: the property is uninitialized until it is first assigned (or after `unset()`), and `isset()` is then false. A typed property with a default, a promoted constructor property, a property with a `get` hook, the `name` and `value` of an enum case, a property of an internal class, and a property that was assigned or narrowed earlier in the same scope (`$this->prop = new X(); if (isset($this->prop))`) are reported as before.
- `new static(...)` and `new self(...)` in a method of a trait are no longer reported as `PhanUndeclaredMethod` for `__construct` of the trait when no class that uses the trait declares a constructor (or no class uses it): they create an instance of the class that uses the trait, which has a constructor (an implicit one accepts any arguments). `new static(...)` and `new self(...)` in a class are checked against its constructor as before.
- A read of `$this->name` (or `$obj->name`) guarded by `property_exists($this, 'name')`, such as `if (property_exists($this, 'name')) { return $this->name; }`, `property_exists($this, 'name') ? $this->name : $default`, `property_exists($this, 'name') && $this->name` or `if (!property_exists($this, 'name')) { return; }` before it, is no longer reported as `PhanUndeclaredProperty`: the property is declared by a class that uses the trait, by a subclass, or is a dynamic property. `property_exists()` is recorded like `method_exists()` already was. A read outside the guard, of another property (the name is case-sensitive), or after `!property_exists()`, and an assignment to the property, are reported as before.
- `array_pad($values, 3, null)` with an input whose element types are not known (an untyped value, `array` or `mixed`) now gives `array` instead of `array<int,null>`, so `[$a, $b, $c] = array_pad($values, 3, null); return $a * $b + $c;` no longer reports `PhanTypeInvalidRightOperandOfNumericOp` or `PhanTypeInvalidRightOperandOfAdd` ("right operand of * is null"): the result contains the elements of the input, followed by the pad value only if the input is shorter. An input with known element types (`array_pad($list_of_int, 3, null)` gives `array<int,null>|list<int>`) and `array_pad([], 3, null)` (all `null`) are inferred as before.
- An operand of type `?mixed` of `&`, `|`, `^`, `<<` and `>>` (and `&=`, `|=`, `^=`, `<<=`, `>>=`) is no longer reported as `PhanTypeInvalidLeftOperandOfBitwiseOp`, `PhanTypeInvalidRightOperandOfBitwiseOp`, `PhanTypeInvalidLeftOperandOfIntegerOp` or `PhanTypeInvalidRightOperandOfIntegerOp`, as an operand of type `mixed` already was not: `?mixed` is the same set of values. This is the type of an untyped parameter with the default `null`, and of an untyped parameter of a method that overrides one, as in `if ($flags & self::GET_EXTENDED)` in `getMultiByKey($key, $flags = 0)` of a class that implements an interface with `$flags = null`. Operands of type `null`, `array`, `?array`, `?int` and objects are reported as before.
- A method declared in a trait that has the same name as a non-abstract method of a trait it uses, such as `trait CartDefault { use ListingDefault; public function getIconUrl(): string {...} }`, is no longer reported as `PhanParamSignatureMismatch`, `PhanParamSignatureRealMismatchTooFewParameters` or another signature mismatch with the used trait's method when a class using the trait implements an interface declaring the method: the method replaces the trait's method and PHP does not check their signatures, staticness or visibility. A replacement of an abstract trait method, and of a method a parent class got from a trait, are still checked
- `new $class(...)` where `$class` is a `class-string<T>` of an abstract class `T` no longer checks the arguments against the constructor of `T` (`PhanParamTooFew`, `PhanTypeMismatchArgument`, ...): `T` cannot be instantiated, so `$class` names a subclass, which may declare a constructor with any signature. The arguments are checked as before when the constructor of `T` is `abstract`, `final` or declared in an interface (PHP requires a compatible constructor in every subclass then), for a `class-string` of a class that is not abstract, and for `new T(...)`, `new static(...)` and `new self(...)`.
- `extract($options)` (also with `EXTR_IF_EXISTS` or a prefix) of an array shape with an optional key, such as `array{separator?: string}`, no longer makes a variable that was defined before it possibly undeclared: `$separator = 'default'; extract($options); return $separator;` is no longer reported as `PhanPossiblyUndeclaredVariable`, as the variable keeps its value when the key is absent. Its type is the union of the previous type and the type of the field (`'default'|string`). A variable that was not defined before, or only possibly defined, is reported as before, and a required key replaces the type of the variable as before.
- `$this::class` (and `$obj::class` for an object whose class is not final) in a class that is not final is `class-string<TheClass>`, as `static::class` is, no longer the literal name of the class: an array lookup such as `self::MAP[$this::class]` with the names of the subclasses as keys is no longer reported as `PhanTypeInvalidDimOffset` and typed `null` (which led to e.g. `PhanTypeMismatchReturnReal`). In a final class or an enum it is still the literal name.
- A function or method without a declared return type that returns `null` on one path and a value of an unknown type on another is no longer inferred to return only `null`: `if (!$a) { return null; } return $this->magicCall($a);` (or a call to a method that is declared later in the file) made each use of the result report `PhanNonClassMethodCall Call to method ... on non-class type null`, `PhanTypeMismatchArgument ... of type null` or `PhanTypeSuspiciousStringExpression`. The result is now `mixed|null`. A function whose returns are all `null` is still reported.
- A property without a declared or documented type whose only analyzed assignment so far is `null` is no longer read as `null` through `$this` in other methods, as a property with a default value of `null` already was not: `$this->conn = null;` in the constructor and `$this->conn = new Conn();` in a method declared later in the file (or an assignment of a value of an unknown type) reported `PhanNonClassMethodCall Call to method ... on non-class type null` or `PhanTypeSuspiciousStringExpression`, depending on the order of the methods. A read after `$this->conn = null;` in the same scope is still reported.
- A callable array whose object is nullable, such as `call_user_func_array([$m, 'listAll'], $args)` with `$m` of type `?MemC`, is no longer reported as `PhanTypeMismatchArgumentInternalReal` ("takes callable"): only a `null` object proves that the array is not callable. `[null, 'method']` and `[1, 'method']` are still reported.
- A strict `in_array()` that is false against a literal array containing `null`, `false` or `true` now removes them from the needle's type, as `$m !== null` does: after `if (in_array($m, ['x', null], true)) { return; }` (or inside `if (!in_array(...))`) a `?string` `$m` is `string`, so `$map[$m]` is no longer reported as `PhanTypeMismatchDimFetchNullable` (and an argument as `PhanTypeMismatchArgumentNullable`). Previously only the string, int and float literals were removed. A loose `in_array()`, a haystack without `null` and a haystack that is not a literal array are not narrowed.
- An assignment to a typed property of a value whose type is known only from phpdoc, such as `$this->circle = $w->shape;` with an untyped property `@var Shape` (reported as "of type \Shape (no real type)"), or of a value whose real type may be the property's type at runtime (a real `Shape` assigned to a `Circle` property, a real `int` to a `string` property without `strict_types`), is now reported as `PhanTypeMismatchProperty` instead of `PhanTypeMismatchPropertyReal`, as argument and return type mismatches already were. A real `stdClass` assigned to a `Circle` property and a real `int` to a `string` property under `strict_types` are still reported as `Real`.
- With `strict_property_checking`, an assignment to a property without a declared type (no native type, `@var`, `@property` or typed `set` hook), including a dynamic property, is no longer checked against the type that Phan inferred from its default value and from the other assignments analyzed so far: `private $items = [];` followed by `$this->items = array_merge($this->items, $more);` reported `PhanPartialTypeMismatchProperty ... but \Holder->items is array{} (list<mixed> is incompatible)`, and a second `switch` case assigning another class reported the class of the first (also `PhanPossiblyNullTypeMismatchProperty` and `PhanPossiblyFalseTypeMismatchProperty`). The check without `strict_property_checking` already ignored such properties.
- A `mixed` value is `mixed` again after `$m ?: $default`, instead of `''|'0'|0|0.0|array{}|false|mixed`, and `empty($row['k'])` on a `mixed` `$row` no longer turns `$row` into an array shape with a falsey `k` (as `if (!$row['k'])` already did not): with strict type checking, later uses of the value reported e.g. `PhanPartialTypeMismatchProperty Assigning $u of type ''|'0'|0|0.0|array{}|false|mixed to property but ... is string (array{} is incompatible)`. Values with a declared type and the type inside the falsey branch are not affected.
- With `redundant_condition_detection`, `PhanTypeMismatchDimFetch` is no longer reported for `isset($s['x'])` or `empty($s['x'])` on a string `$s`: PHP evaluates these without an error (`isset()` is false, `empty()` is true). A plain read `$s['x']` is still reported, and so is `isset($o['x'])` on an object that is not an `ArrayAccess`, which throws.
- With `redundant_condition_detection`, `PhanTypeArraySuspicious` is no longer reported for `isset($v['x'])` or `empty($v['x'])` when `$v` is null, a scalar, nullable, possibly undefined or an `object` of an unknown class (e.g. `isset($s[0])` on a `?string`, or on an `int`): PHP evaluates these without an error. It is still reported when every type of `$v` is a class that is not an `ArrayAccess`, which throws an `Error`. An offset used as the key, such as the `$i['x']` in `isset($a[$i['x']])`, is an ordinary read and is checked as one again.
- `PhanPluginEmptyStatementPossiblyNonThrowingTryBody` (`EmptyStatementListPlugin`) is no longer reported for a `try` body with a `(string)` cast of a value that is of unknown type or may be an object, e.g. `try { return (string) $stream; } catch (\Exception $e) { ... }`: `__toString()` may throw, and casting an object without `__toString()` throws an `Error`. A `(string)` cast is still treated as unable to throw only when its operand contains no variable or static property and its type cannot be an object, e.g. `(string) \PHP_INT_SIZE`.
- An array shape's key stays required when the shape is merged with non-empty arrays that are not shapes, e.g. after `$a = [$x]; if ($c) { $a = f(); $a[] = null; }`: since 6.1.0-dev the key became optional (`array{0?:T}`), so the merged type looked possibly empty and `PhanPossiblyUndeclaredVariable` was reported for a variable set in a `foreach` over it, and `array_pop()` on it was typed as possibly null. The key still becomes optional when the other arrays may be empty.

Maintenance:
- Add `internal/check_signature_map_against_reflection.php` and `internal/update_signature_map_from_reflection.php`, which compare the signature map of each PHP version with Reflection and update it (run with each PHP version from 8.1 to the newest in order), and `internal/lib/SignatureReflectionCheckPlugin.php`, which compares the signatures that Phan loads from the map, the bundled stubs and Reflection
- The PHPUnit test suite runs in a third of the time: the file tests collect PHP's reference cycles once the heap has grown by 64 MB instead of after every test ([#5626](https://github.com/phan/phan/issues/5626))
- Remove the unmaintained Code Climate engine (`plugins/codeclimate/`): its Dockerfile built on PHP 8.0 with php-ast 1.0.16 and could no longer install Phan's dependencies, and no image is published for it. The `codeclimate` output format is unaffected
- The unit tests of `lazy_inherited_methods` capture the messages of its verify mode (`PHAN_LAZY_INHERIT_VERIFY: ...`) instead of printing them in the middle of the PHPUnit progress output, and check the text of the violation they test. Tests can set `CLI::$stderr_printer` to a closure that receives what `CLI::printToStderr()` would print.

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
