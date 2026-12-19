<?php

declare(strict_types=1);

namespace Phan\Language;

use AssertionError;
use ast\flags;
use Closure;
use Error;
use Generator;
use InvalidArgumentException;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Debug\Frame;
use Phan\Exception\EmptyFQSENException;
use Phan\Exception\FQSENException;
use Phan\Exception\InvalidFQSENException;
use Phan\Exception\IssueException;
use Phan\Exception\RecursionDepthException;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Element\Comment\Builder;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\Type\ArrayKeyType;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\AssociativeArrayType;
use Phan\Language\Type\BoolType;
use Phan\Language\Type\CallableArrayType;
use Phan\Language\Type\CallableDeclarationType;
use Phan\Language\Type\CallableObjectType;
use Phan\Language\Type\CallableStringType;
use Phan\Language\Type\CallableType;
use Phan\Language\Type\ClassStringType;
use Phan\Language\Type\ClosureDeclarationParameter;
use Phan\Language\Type\ClosureDeclarationType;
use Phan\Language\Type\ClosureType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\FloatType;
use Phan\Language\Type\FunctionLikeDeclarationType;
use Phan\Language\Type\GenericArrayTemplateKeyType;
use Phan\Language\Type\GenericArrayType;
use Phan\Language\Type\GenericIterableType;
use Phan\Language\Type\KeyOfType;
use Phan\Language\Type\GenericMultiArrayType;
use Phan\Language\Type\GenericMultiType;
use Phan\Language\Type\IntersectionType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\IntRangeType;
use Phan\Language\Type\IterableType;
use Phan\Language\Type\ListType;
use Phan\Language\Type\LiteralFloatType;
use Phan\Language\Type\LiteralIntType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NativeType;
use Phan\Language\Type\NeverType;
use Phan\Language\Type\NonEmptyAssociativeArrayType;
use Phan\Language\Type\NonEmptyGenericArrayType;
use Phan\Language\Type\NonEmptyListType;
use Phan\Language\Type\NonEmptyMixedType;
use Phan\Language\Type\NonEmptyStringType;
use Phan\Language\Type\NonFalsyStringType;
use Phan\Language\Type\NonNullMixedType;
use Phan\Language\Type\NegativeIntType;
use Phan\Language\Type\NonZeroIntType;
use Phan\Language\Type\PositiveIntType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ObjectType;
use Phan\Language\Type\ResourceType;
use Phan\Language\Type\ScalarRawType;
use Phan\Language\Type\ScalarType;
use Phan\Language\Type\SelfType;
use Phan\Language\Type\StdClassShapeType;
use Phan\Language\Type\StaticType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TemplateType;
use Phan\Language\Type\ValueOfType;
use Phan\Language\Type\TrueType;
use Phan\Language\Type\VoidType;
use Phan\Library\StringUtil;
use Phan\Library\Tuple5;
use ReflectionMethod;
use Stringable;

use function count;
use function explode;
use function in_array;
use function ltrim;
use function preg_match;
use function strcasecmp;
use function stripos;
use function strtolower;
use function substr;
use function trim;

/**
 * The base class for all of Phan's types.
 * A plain Type represents a class instance.
 * Separate subclasses exist for NativeType, ArrayType, ScalarType, TemplateType, etc.
 *
 * All instances of Type are interned, and can be compared using `===`, since Type
 * objects representing the same type will always be the same class instance.
 *
 * @phan-file-suppress PhanPartialTypeMismatchArgumentInternal
 * @phan-file-suppress PhanSuspiciousTruthyString
 * phpcs:disable Generic.NamingConventions.UpperCaseConstantName
 * @phan-pure types/union types are immutable, but technically not pure (some methods cause issues to be emitted with Issue::maybeEmit()).
 *            However, it's useful to treat them as if they were pure, to warn about not using return types.
 *
 * NOTE: In Phan 5, several type casting checks were merged in a backwards incompatible way.
 *
 */
class Type implements Stringable
{
    use \Phan\Memoize;

    /**
     * @var string
     * A legal type identifier (e.g. 'int' or 'DateTime')
     */
    public const simple_type_regex =
        '(\??)(?:\\\\?[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:-[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)+|\\\\?[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:\\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)*(?:::[a-zA-Z_*\x7f-\xff][a-zA-Z0-9_*\x7f-\xff]*)?)';

    public const simple_noncapturing_type_regex =
        '\\\\?(?:[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:-[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)+|[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:\\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)*(?:::[a-zA-Z_*\x7f-\xff][a-zA-Z0-9_*\x7f-\xff]*)?)';

    /**
     * @var string
     * A legal type identifier (e.g. 'int' or 'DateTime')
     */
    public const simple_type_regex_or_this =
        '(\??)(\\\\?[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:-[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)+|\\\\?[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:\\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)*(?:::[a-zA-Z_*\x7f-\xff][a-zA-Z0-9_*\x7f-\xff]*)?|\$this)';

    public const shape_key_regex =
        '(?:(?:[-.\/^;$%*+_a-zA-Z0-9\x7f-\xff]|\\\\(?:[nrt\\\\]|x[0-9a-fA-F]{2}))+|' . self::quoted_shape_key_regex . ')\??';

    /**
     * A key of an array shape in quotes, as PHPStan and Psalm write a key that is not an identifier: `array{'bot-name': string, "a b"?: int}`.
     * (Without the characters that separate the parts of a type. `{` and `}` in a key are written as `\x7b` and `\x7d`
     * before the doc comment is parsed: `'{DAV:}displayname'`. See Comment\Builder::withForeignTypeSyntaxNormalized())
     * @internal
     */
    public const quoted_shape_key_regex = '(?:\'(?:[^\'"\\\\\n,{}<>()|&]|\\\\x7[bd])*\'|"(?:[^\'"\\\\\n,{}<>()|&]|\\\\x7[bd])*")';

    /**
     * `, ...` at the end of an array shape that can have other keys (`array{a: int, ...}`, `array{a: int, ...<string, mixed>}`)
     * @internal
     */
    public const unsealed_shape_suffix_regex = '(?:\s*,\s*\.\.\.(?:\s*<[^<>{}]*>)?)?';

    /**
     * A literal integer or string.
     *
     * Note that string literals can only contain a whitelist of characters.
     * Comment\Builder::withForeignTypeSyntaxNormalized() writes the other characters of a literal in a doc comment as `\xNN`.
     * NOTE: The / is escaped
     */
    public const noncapturing_literal_regex =
        '\??(?:-?(?:(?:0|[1-9][0-9]*)(?:\.[0-9]+)?)|\'(?:[- ,.\/?:;"!#$%^&*_+=a-zA-Z0-9_\x80-\xff]|\\\\(?:[\'\\\\]|x[0-9a-fA-F]{2}))*\'|"(?:[- ,.\/?:;!#%^*_+=a-zA-Z0-9_\x80-\xff])*")';
        // '\??(?:-?(?:0|[1-9][0-9]*)|\'(?:[a-zA-Z0-9_])*\')';

    /**
     * @var string
     * A legal array entry in an array shape (e.g. 'field:string[]')
     *
     * @suppress PhanUnreferencedPublicClassConstant
     */
    public const array_shape_entry_regex_noncapturing =
        '(?:' . self::shape_key_regex . '\s*:(?!:))?\s*(?:' . self::simple_noncapturing_type_regex . '=?)';

    /**
     * @var string
     * A legal type identifier matching a type optionally with a []
     * indicating that it's a generic typed array (e.g. 'int[]',
     * 'string' or 'Set<DateTime>' or 'array{field:string}')
     *
     * https://www.debuggex.com/ is useful for a visual description of these regexes
     */
    public const type_regex =
        '('
        . '(?:\??\((?-1)(?:\s*[|&]\s*(?-1))*\)|'  // Recursion: "?(T)" or "(T)" with brackets. Also allow parsing (a|b) within brackets.
        . '(?:'
          . '\??(?:pure-)?(?:\\\\?Closure|callable)(\((?:[^()]|(?-1))*\))'  // `Closure(...)` can have matching pairs of () inside `...`, recursively
          . '(?:\s*:\s*'  // optional return type, can be ":T" or ":(T1|T2)" or ": ?(T1|T2)"
            . '(?:'
              . self::simple_noncapturing_type_regex . '|'  // Forbid ambiguity in `Closure():int[]` by disallowing complex return types without '()'. Always parse that as `(Closure():int)[]`.
              . '\((?-2)(?:\s*[|&]\s*(?-2))*\)'
            . ')'
          . ')?'
        . ')|'
        . self::noncapturing_literal_regex . '|'
        . '(' . self::simple_type_regex . ')'  // ?T or T.
        . '(?:'
          . '<'
            . '('
              . '(?-5)(?:\s*[|&]\s*(?-5))*'
              . '(?:\s*,\s*'
                . '(?-5)(?:\s*[|&]\s*(?-5))*'
              . ')*'
            . ')'
          . '>'
          . '|'
          . '\{\s*('  // Expect either '{' or '<', after a word token.
            . '(?:' . self::shape_key_regex . '\s*:(?!:))?\s*(?-6)(?:\s*[|&]\s*(?-6))*=?'  // {shape_key_regex:<type_regex>}
            . '(?:,(?:\s*' . self::shape_key_regex . '\s*:(?!:))?\s*(?-6)(?:\s*[|&]\s*(?-6))*=?)*'  // {shape_key_regex:<type_regex>}
            . self::unsealed_shape_suffix_regex
          . ')?\s*\})?'
        . ')'
        . '(?:\[\])*'
      . ')';

    /**
     * @var string
     * A legal type identifier matching a type optionally with a []
     * indicating that it's a generic typed array (e.g. 'int[]' or '$this[]',
     * 'string' or 'Set<DateTime>' or 'array<int>' or 'array<int|string>')
     *
     * https://www.debuggex.com/ is useful for a visual description of these regexes
     */
    public const type_regex_or_this =
        '('
        . '('
          . '(?:'
            . '\??\((?-1)(?:\s*[|&]\s*(?-1))*\)|'  // Recursion: "?(T)" or "(T)" with brackets. Also allow parsing (a|b) within brackets.
            . '(?:'
              . '\??(?:pure-)?(?:\\\\?Closure|callable)(\((?:[^()]|(?-1))*\))'  // `Closure(...)` can have matching pairs of () inside `...`, recursively
              . '(?:\s*:\s*'  // optional return type, can be ":T" or ":(T1|T2)"
                . '(?:'
                  . self::simple_noncapturing_type_regex . '|'  // Forbid ambiguity in `Closure():int[]` by disallowing complex return types without '()'. Always parse that as `(Closure():int)[]`.
                  . '\((?-2)(?:\s*[|&]\s*(?-2))*\)'  // Complicated return types can be placed within ().
                . ')'
              . ')?'
            . ')|'
            . self::noncapturing_literal_regex . '|'
            . '(' . self::simple_type_regex_or_this . ')'  // 3 patterns
            . '(?:<'
              . '('
                . '(?-6)(?:\s*[|&]\s*(?-6))*'  // We use relative references instead of named references so that more than one one type_regex can be used in a regex.
                . '(?:\s*,\s*'
                  . '(?-6)(?:\s*[|&]\s*(?-6))*'
                . ')*'
              . ')'
              . '>'
              . '|'
              . '(\{)\s*('  // Expect either '{' or '<', after a word token. Match '{' to disambiguate 'array{}'
                . '(?:' . self::shape_key_regex . '\s*:(?!:))?\s*(?-8)(?:\s*[|&]\s*(?-8))*=?'  // {shape_key_regex:<type_regex>}
                . '(?:,(?:\s*' . self::shape_key_regex . '\s*:(?!:))?\s*(?-8)(?:\s*[|&]\s*(?-8))*=?)*'  // {shape_key_regex:<type_regex>}
                . self::unsealed_shape_suffix_regex
              . ')?\s*\})?'
            . ')'
          . '(?:\[\])*'
        . ')'
       . ')';

    /**
     * @var array<string,bool> - For checking if a string is an internal type. This is used for case-insensitive lookup.
     */
    public const _internal_type_set = [
        'associative-array' => true,
        'array'           => true,
        'array-key'       => true,
        'bool'            => true,
        'callable'        => true,
        'callable-array'  => true,
        'callable-object' => true,
        'callable-string' => true,
        'class-string'    => true,
        'false'           => true,
        'float'           => true,
        'int'             => true,
        'int-range'       => true,
        'iterable'        => true,
        'list'            => true,
        'lowercase-string' => true,
        'key-of'         => true,
        'mixed'           => true,
        'non-empty-array' => true,
        'non-empty-associative-array' => true,
        'non-empty-mixed' => true,
        'non-null-mixed' => true,
        'non-empty-list'  => true,
        'non-empty-string' => true,
        'non-empty-lowercase-string' => true,
        'non-falsy-string' => true,
        'non-zero-int'    => true,
        'positive-int'    => true,
        'negative-int'    => true,
        'null'            => true,
        'numeric-string' => true,
        'object'          => true,
        'phan-intersection-type' => true,
        'resource'        => true,
        'scalar'          => true,
        'static'          => true,
        'string'          => true,
        'true'            => true,
        'void'            => true,
        'never'           => true,
        'no-return'       => true,
        'never-return'    => true,
        'never-returns'   => true,
        'value-of'        => true,
    ];

    /**
     * These can currently be used in phpdoc but not real types.
     * This is a subset of self::_internal_type_set
     *
     * https://secure.php.net/manual/en/reserved.other-reserved-words.php
     * > The following list of words have had soft reservations placed on them.
     * > Whilst they may still be used as class, interface, and trait names (as well as in namespaces),
     * > usage of them is highly discouraged since they may be used in future versions of PHP.
     *
     * (numeric not supported yet)
     */
    public const _soft_internal_type_set = [
        'resource'  => true,
        'scalar'    => true,
        'true'      => true,
    ];

    // Distinguish between multiple ways types can be created.
    // e.g. integer and resource are phpdoc types, but they aren't actual types.

    /** For types created from a type in an AST node, e.g. `int $x` */
    public const FROM_NODE = 0;

    /** For types copied from another type, e.g. `$x = $y` gets types from $y */
    public const FROM_TYPE = 1;

    /** For types copied from phpdoc, e.g. `(at)param integer $x` */
    public const FROM_PHPDOC = 2;

    /**
     * To distinguish NativeType subclasses and classes with the same name.
     * Overridden in some subclasses but not others.
     */
    public const KEY_PREFIX = '';

    /** To normalize combinations of union types */
    public const _bit_false    = (1 << 0);
    public const _bit_true     = (1 << 1);
    public const _bit_bool_combination = self::_bit_false | self::_bit_true;
    public const _bit_nullable = (1 << 2);

    /**
     * @var string
     * The namespace of this type such as '' (for internal types such as 'int')
     * or '\' or '\Phan\Language'
     */
    protected $namespace = null;

    /**
     * @var string
     * The name of this type such as 'int' or 'MyClass'
     */
    protected $name = '';

    /**
     * @var list<UnionType>
     * A possibly empty list of concrete types that
     * act as parameters to this type if it is a templated
     * type.
     */
    protected $template_parameter_type_list = [];

    /**
     * @var bool
     * True if this type is nullable, else false
     */
    protected $is_nullable = false;

    /**
     * @var array<string,Type> - Maps a key to a Type or subclass of Type
     */
    private static $canonical_object_map = [];

    /**
     * @var ?string the progress state of the app. Used to clear memoizations for Type instances not in canonical_object_map.
     * TODO: Look into WeakMap and garbage collection
     */
    protected static $current_progress_state = null;

    /**
     * @param string $namespace
     * The (optional) namespace of the type such as '\'
     * or '\Phan\Language'.
     * This should not be the empty string.
     *
     * @param string $name
     * The name of the type such as 'int' or 'MyClass'
     *
     * @param list<UnionType> $template_parameter_type_list
     * A (possibly empty) list of template parameter types
     *
     * @param bool $is_nullable
     * True if this type can be null, false if it cannot
     * be null.
     */
    protected function __construct(
        string $namespace,
        string $name,
        $template_parameter_type_list,
        bool $is_nullable
    ) {
        $this->namespace = $namespace;
        $this->name = $name;
        $this->template_parameter_type_list = $template_parameter_type_list;
        $this->is_nullable = $is_nullable;
    }

    // Override two magic methods to ensure that Type isn't being cloned accidentally.
    // (It has previously been accidentally cloned in unit tests by phpunit (global_state helper),
    //  which saves and restores some static properties)

    /**
     * @throws Error this should not be called accidentally
     * @suppress PhanPluginRemoveDebugCall deliberate output before uncatchable Error
     * @return never
     */
    public function __wakeup()
    {
        \debug_print_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS);
        throw new Error("Cannot unserialize Type '$this'");
    }

    /**
     * @param array<mixed,mixed> $data
     * @throws Error this should not be called accidentally
     * @suppress PhanPluginRemoveDebugCall deliberate output before uncatchable Error
     * @suppress PhanUnusedPublicNoOverrideMethodParameter
     * @return never
     */
    public function __unserialize(array $data): void
    {
        \debug_print_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS);
        throw new Error("Cannot unserialize Type '$this'");
    }

    /** @throws Error this should not be called accidentally */
    public function __clone()
    {
        throw new Error("Cannot clone Type '$this'");
    }

    /**
     * @param string $namespace
     * The (optional) namespace of the type such as '\'
     * or '\Phan\Language'.
     *
     * @param string $type_name
     * The name of the type such as 'int' or 'MyClass'
     *
     * @param list<UnionType> $template_parameter_type_list
     * A (possibly empty) list of template parameter types
     *
     * @param bool $is_nullable
     * True if this type can be null, false if it cannot
     * be null.
     *
     * @param int $source
     * Type::FROM_NODE, Type::FROM_TYPE, or Type::FROM_PHPDOC
     * (E.g. outside of phpdoc, "integer" would be a class name)
     *
     * @return Type
     * A single canonical instance of the given type.
     *
     * @suppress PhanThrowTypeAbsent
     *
     * Overridden in some subclasses but not others.
     */
    protected static function make(
        string $namespace,
        string $type_name,
        array $template_parameter_type_list,
        bool $is_nullable,
        int $source
    ): Type {

        $namespace = \trim($namespace);

        if ('\\' === $namespace && $source) {
            $type_name = self::canonicalNameFromName($type_name);
        }

        // If this looks like a generic type string, explicitly
        // make it as such
        $pos = \strrpos($type_name, '[]');
        if ($pos > 0) {
            return GenericArrayType::fromElementType(Type::make(
                $namespace,
                substr($type_name, 0, $pos),
                $template_parameter_type_list,
                false,
                $source
            ), $is_nullable, GenericArrayType::KEY_MIXED);
        }

        if ($namespace === '') {
            throw new InvalidFQSENException("Namespace cannot be empty", $type_name);
        }

        if ('\\' !== $namespace[0]) {
            throw new InvalidFQSENException("Namespace must be fully qualified", "$namespace\\$type_name");
        }

        if ($type_name === '') {
            throw new EmptyFQSENException("Type name cannot be empty", \rtrim($namespace, "\\") . "\\");
        }

        if (str_contains($type_name, '|')) {
            throw new InvalidFQSENException("Type name '$type_name' may not contain a pipe", $type_name);
        }

        // Create a canonical representation of the
        // namespace and name
        if ('\\' === $namespace && $source === Type::FROM_PHPDOC) {
            $type_name = self::canonicalNameFromName($type_name);
        }

        // Make sure we only ever create exactly one
        // object for any unique type
        $key = ($is_nullable ? '?' : '') . static::KEY_PREFIX . $namespace . '\\' . $type_name;

        if ($template_parameter_type_list) {
            $template_parameter_strings = [];
            $template_type_ids = '';
            foreach ($template_parameter_type_list as $union_type) {
                $template_parameter_strings[] = $union_type->__toString();
                // A template type's string representation omits its variance and bound,
                // so `@template T` and `@template-covariant T` (or `@template T of Foo`) both print as `T`.
                // Include the identity of each TemplateType instance (which are never freed)
                // so that e.g. a function's `Box<T>` is not the same object as a class's `Box<T>`.
                $template_type_ids .= ';' . self::templateTypeKeyOfUnionType($union_type);
            }
            $key .= '<' . \implode(',', $template_parameter_strings) . '>';
            if (\trim($template_type_ids, ';') !== '') {
                $key .= '#' . $template_type_ids;
            }
        }

        $key = strtolower($key);

        $value = self::$canonical_object_map[$key] ?? null;
        if (!$value) {
            if ($namespace === '\\') {
                switch (strtolower($type_name)) {
                    case 'closure':
                        $value = new ClosureType(
                            '\\',
                            'Closure',
                            $template_parameter_type_list,
                            $is_nullable
                        );
                        break;
                    case 'callable':
                        $value = new CallableType(
                            '\\',
                            'callable',
                            $template_parameter_type_list,
                            $is_nullable
                        );
                        break;
                    case 'callable-object':
                        $value = new CallableObjectType(
                            $is_nullable
                        );
                        break;
                    case 'callable-string':
                        $value = new CallableStringType(
                            $is_nullable
                        );
                        break;
                    case 'callable-array':
                        $value = new CallableArrayType(
                            '\\',
                            'callable-array',
                            $template_parameter_type_list,
                            $is_nullable
                        );
                        break;
                    case 'lowercase-string':
                    case 'numeric-string':  // TODO: Actually support numeric-string
                        $value = StringType::instance($is_nullable);
                        break;
                    case 'class-string':
                        $value = new ClassStringType(
                            '\\',
                            'class-string',
                            $template_parameter_type_list,
                            $is_nullable
                        );
                        break;
                    case 'key-of':
                        $value = new KeyOfType(
                            '\\',
                            'key-of',
                            $template_parameter_type_list,
                            $is_nullable
                        );
                        break;
                    case 'int-range':
                        $value = new IntRangeType(
                            '\\',
                            'int-range',
                            $template_parameter_type_list,
                            $is_nullable
                        );
                        break;
                    case 'list':
                        $value = self::parseListTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, false);
                        break;
                    case 'associative-array':
                        $value = self::parseGenericArrayTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, false, true);
                        break;
                    case 'non-empty-associative-array':
                        $value = self::parseGenericArrayTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, true, true);
                        break;
                    case 'non-empty-array':
                        $value = self::parseGenericArrayTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, true, false);
                        break;
                    case 'non-empty-list':
                        $value = self::parseListTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, true);
                        break;
                    case 'non-empty-string':
                    case 'non-empty-lowercase-string':
                        $value = new NonEmptyStringType($is_nullable);
                        break;
                    case 'non-falsy-string':
                        $value = new NonFalsyStringType($is_nullable);
                        break;
                    case 'non-zero-int':
                        $value = new NonZeroIntType($is_nullable);
                        break;
                    case 'positive-int':
                        $value = new PositiveIntType($is_nullable);
                        break;
                    case 'negative-int':
                        $value = new NegativeIntType($is_nullable);
                        break;
                    case 'self':
                        $value = new SelfType($is_nullable);
                        break;
                    case 'static':
                        if (!$template_parameter_type_list) {
                            // Share the cache entry with StaticType::instance(), whichever is created first (e.g. for `\static`).
                            // `static<T>` in phpdoc keeps its template parameters.
                            $value = new StaticType('\\', 'static', [], $is_nullable);
                        }
                        break;
                    case 'value-of':
                        $value = new ValueOfType(
                            '\\',
                            'value-of',
                            $template_parameter_type_list,
                            $is_nullable
                        );
                        break;
                }
            }
            if (!$value) {
                $value = new static(
                    $namespace,
                    $type_name,
                    $template_parameter_type_list,
                    $is_nullable
                );
            }
            self::$canonical_object_map[$key] = $value;
        }
        return $value;
    }

    /**
     * Returns the part of the key of Type::make() for a template argument that identifies its template types,
     * or the empty string if it has none.
     *
     * A template type's string representation omits its variance and bound (`@template T` and `@template-covariant T`
     * both print as `T`), so this key has the identity of each TemplateType instance (which are never freed),
     * in the structure of the type. The keys of the types of a union (and of the parts of an intersection)
     * are sorted, as the string representation of the union is, so that `Inner<T>|Other<T>` and `Other<T>|Inner<T>`
     * have the same key, but `Inner<T1>|Other<T2>` and `Inner<T2>|Other<T1>` do not.
     *
     * This does not use hasTemplateTypeRecursive(), which is false for some types that contain template types
     * (e.g. `class-string<Inner<T>>`).
     */
    private static function templateTypeKeyOfUnionType(UnionType $union_type): string
    {
        $keys = [];
        $has_template_type = false;
        foreach ($union_type->getTypeSet() as $type) {
            $key = self::templateTypeKeyOfType($type);
            if ($key === null) {
                $keys[] = $type->__toString();
            } else {
                $keys[] = $key;
                $has_template_type = true;
            }
        }
        if (!$has_template_type) {
            return '';
        }
        \sort($keys, \SORT_STRING);
        return \implode('|', $keys);
    }

    /**
     * Returns the key of $type that identifies the template types in it (see templateTypeKeyOfUnionType()),
     * or null if it has none.
     */
    private static function templateTypeKeyOfType(Type $type): ?string
    {
        if ($type instanceof TemplateType) {
            return $type->__toString() . '#' . \spl_object_id($type);
        }
        if ($type instanceof IntersectionType) {
            $keys = [];
            $has_template_type = false;
            foreach ($type->getTypeParts() as $part) {
                $key = self::templateTypeKeyOfType($part);
                if ($key === null) {
                    $keys[] = $part->__toString();
                } else {
                    $keys[] = $key;
                    $has_template_type = true;
                }
            }
            if (!$has_template_type) {
                return null;
            }
            \sort($keys, \SORT_STRING);
            return '(' . \implode('&', $keys) . ')';
        }
        if ($type instanceof ArrayShapeType || $type instanceof StdClassShapeType) {
            $keys = [];
            foreach ($type->getFieldTypes() as $field_key => $field_type) {
                $key = self::templateTypeKeyOfUnionType($field_type);
                if ($key !== '') {
                    $keys[$field_key] = $field_key . ':' . $key;
                }
            }
            if (!$keys) {
                return null;
            }
            \ksort($keys);
            $children = \implode(',', $keys);
        } elseif ($type instanceof GenericArrayType) {
            // Including list<T>, non-empty-array<K,T>, etc.
            $children = (self::templateTypeKeyOfType($type->genericArrayElementType()) ?? '');
            if ($type instanceof GenericArrayTemplateKeyType) {
                $children = self::templateTypeKeyOfUnionType($type->getTemplateKeyUnionType()) . ';' . $children;
            }
            if (\trim($children, ';') === '') {
                return null;
            }
        } elseif ($type instanceof GenericIterableType) {
            $children = self::templateTypeKeyOfUnionType($type->getKeyUnionType()) . ';' . self::templateTypeKeyOfUnionType($type->getElementUnionType());
            if ($children === ';') {
                return null;
            }
        } elseif ($type instanceof FunctionLikeDeclarationType) {
            $children = '';
            foreach ($type->getClosureParameterList() as $param) {
                $children .= self::templateTypeKeyOfUnionType($param->getNonVariadicUnionType()) . ';';
            }
            $children .= self::templateTypeKeyOfUnionType($type->getUnionType());
            if (\trim($children, ';') === '') {
                return null;
            }
        } else {
            // Any other type: the template parameters of `Box<T>`, `class-string<T>`, `key-of<T>`, `static<T>`, etc.
            $children = '';
            foreach ($type->template_parameter_type_list as $template_union_type) {
                $children .= self::templateTypeKeyOfUnionType($template_union_type) . ';';
            }
            if (\trim($children, ';') === '') {
                // A type that this does not know about might have template types elsewhere:
                // use the template types that getTypesRecursively() finds, sorted so that the order of a union does not matter.
                // (If it finds none, this type has the key of its string representation, as before.)
                $ids = [];
                foreach ($type->getTypesRecursively() as $inner_type) {
                    if ($inner_type instanceof TemplateType) {
                        $ids[] = \spl_object_id($inner_type);
                    }
                }
                if (!$ids) {
                    return null;
                }
                \sort($ids);
                $children = 'ids:' . \implode(',', $ids);
            }
        }
        return $type->__toString() . '{' . $children . '}';
    }

    /**
     * Call this before forking and analysis phase, when in daemon mode.
     * This may hurt performance.
     *
     * It's important to clear asExpandedTypes(),
     * as the parent classes may have changed since the last parse attempt.
     *
     * This gets called immediately after the parse phase but before the analysis phase.
     */
    public static function clearAllMemoizations(): void
    {
        // Clear anything that has memoized state
        foreach (self::$canonical_object_map as $type) {
            $type->memoizeFlushAll();
        }
    }

    /**
     * Handle the current analysis state changing to parse, analyze, method, etc.
     * Clear any memoizations of expanded types.
     */
    public static function handleChangeCurrentProgressState(?string $state): void
    {
        self::$current_progress_state = $state;
    }

    /**
     * Memoize the result of $fn(), saving the result
     * with key $key.
     *
     * @template T
     *
     * @param string $key
     * The key to use for storing the result of the
     * computation.
     *
     * @param Closure():T $fn
     * A function to compute only once for the given
     * $key.
     *
     * @return T
     * The result of the given computation is returned.
     *
     * This replaces Memoize::memoize.
     * @suppress PhanPartialTypeMismatchReturn
     */
    public function memoize(string $key, Closure $fn)
    {
        if (($this->memoized_data['current_progress_state'] ?? null) !== self::$current_progress_state) {
            $this->memoized_data = [
                'current_progress_state' => self::$current_progress_state,
                $key => $fn(),
            ];
        } elseif (!\array_key_exists($key, $this->memoized_data)) {
            $this->memoized_data[$key] = $fn();
        }

        return $this->memoized_data[$key];
    }

    /**
     * Returns the value memoized for $key in the current progress state, or null if there is none.
     *
     * If the progress state changed since the values were memoized, they are discarded first,
     * so the caller can compute the value and store it with `$this->memoized_data[$key] = $value`.
     * This is equivalent to memoize() without allocating a closure,
     * and must only be used for values that are never null.
     *
     * @phan-hardcode-return-type
     */
    final protected function getMemoizedForCurrentState(string $key): mixed
    {
        if (($this->memoized_data['current_progress_state'] ?? null) !== self::$current_progress_state) {
            $this->memoized_data = ['current_progress_state' => self::$current_progress_state];
        }
        return $this->memoized_data[$key] ?? null;
    }

    /**
     * Constructs a type based on the input type and the provided mapping
     * from template type identifiers to concrete union types.
     *
     * @param Type $type
     * The base type of this generic type referencing a
     * generic class
     *
     * @param list<UnionType> $template_parameter_type_list
     * A map from a template type identifier to a
     * concrete union type
     * @phan-side-effect-free
     */
    public static function fromType(
        Type $type,
        array $template_parameter_type_list
    ): Type {
        return self::make(
            $type->getNamespace(),
            $type->getName(),
            $template_parameter_type_list,
            $type->is_nullable,
            Type::FROM_TYPE
        );
    }

    /**
     * @return Type
     * Get a type for the given object. Equivalent to Type::fromObject($object)->asNonLiteralType()
     * @phan-side-effect-free
     */
    public static function nonLiteralFromObject(mixed $object): Type
    {
        static $type_map = null;
        if ($type_map === null) {
            $type_map = [
                'integer' => IntType::instance(false),
                'boolean' => BoolType::instance(false),
                'double'  => FloatType::instance(false),
                'string'  => StringType::instance(false),
                'object'  => ObjectType::instance(false),
                'NULL'    => NullType::instance(false),
                'array'   => ArrayType::instance(false),
                'resource' => ResourceType::instance(false),  // For inferring the type of constants STDIN, etc.
            ];
        }
        // gettype(2) doesn't return 'int', it returns 'integer', so use FROM_PHPDOC
        return $type_map[\gettype($object)];
    }

    /**
     * Get a type for the given object
     * @param mixed $object
     * @throws AssertionError if the type was unexpected
     * @phan-side-effect-free
     */
    public static function fromObject(mixed $object): Type
    {
        switch (\gettype($object)) {
            case 'integer':
                return LiteralIntType::instanceForValue($object, false);
            case 'string':
                return LiteralStringType::instanceForValue($object, false);
            case 'NULL':
                return NullType::instance(false);
            case 'double':
                return LiteralFloatType::instanceForValue($object, false);
            case 'object':
                // @phan-suppress-next-line PhanThrowTypeMismatchForCall
                return Type::fromFullyQualifiedString('\\' . \get_class($object));
            case 'boolean':
                return $object ? TrueType::instance(false) : FalseType::instance(false);
            case 'array':
                return ArrayType::instance(false);
            case 'resource':
                return ResourceType::instance(false);  // For inferring the type of constants STDIN, etc.
            default:
                throw new \AssertionError("Unknown type " . \gettype($object));
        }
    }

    /**
     * Get a type for the given object.
     * If $object is an array, return an ArrayShapeType (with nested fields) instead of an ArrayType
     * @param mixed $object
     * @throws AssertionError if the type was unexpected
     * @phan-side-effect-free
     */
    public static function fromObjectExtended(mixed $object): Type
    {
        if (\is_array($object)) {
            return self::fromArray($object);
        }
        return self::fromObject($object);
    }

    /**
     * Get a type for the given array as an array shape, recursively.
     * @param array<mixed,mixed> $array
     * @throws AssertionError if the type was unexpected
     * @phan-side-effect-free
     */
    public static function fromArray(array $array): ArrayShapeType
    {
        return ArrayShapeType::fromFieldTypes(
            \array_map(
                /**
                 * @param mixed $value
                 */
                static function (mixed $value): UnionType {
                    // TODO: Look into how this is used and add real equivalent?
                    return self::fromObjectExtended($value)->asPHPDocUnionType();
                },
                $array
            ),
            false
        );
    }

    /**
     * @param string $type_name
     * The name of the internal type such as 'int'
     *
     * @param bool $is_nullable
     * Set to true if the type should be nullable, else pass
     * false
     *
     * @param int $source Type::FROM_*
     *
     * @param ?CodeBase $code_base
     *
     * @param ?Context $context
     *
     * @param list<UnionType> $template_parameter_type_list used for static, etc. @phan-mandatory-param
     *
     * @return Type
     * Get a type for the given type name
     *
     * @throws AssertionError if the type was unexpected
     * @phan-side-effect-free
     */
    public static function fromInternalTypeName(
        string $type_name,
        bool $is_nullable,
        int $source,
        ?CodeBase $code_base,
        ?Context $context,
        array $template_parameter_type_list = []
    ): Type {
        // If this is a generic type (like int[]), return
        // a generic of internal types.
        //
        // When there's a nullability operator such as in
        // `?int[]`, it applies to the array rather than
        // the int
        if (false !== ($pos = \strrpos($type_name, '[]'))) {
            return GenericArrayType::fromElementType(
                self::fromInternalTypeName(
                    substr($type_name, 0, $pos),
                    false,
                    $source,
                    $code_base,
                    $context,
                    $template_parameter_type_list
                ),
                $is_nullable,
                GenericArrayType::KEY_MIXED
            );
        }
        if (count($template_parameter_type_list) > 0) {
            switch (\strtolower($type_name)) {
                case 'array':
                case 'non-empty-array':
                    return self::parseGenericArrayTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, $type_name === 'non-empty-array', false);
                case 'associative-array':
                case 'non-empty-associative-array':
                    return self::parseGenericArrayTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, $type_name === 'non-empty-array', true);
                case 'list':
                case 'non-empty-list':
                    return self::parseListTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, $type_name === 'non-empty-list');
                case 'iterable':
                    return self::parseGenericIterableTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable);
                case 'class-string':
                    return self::parseClassStringTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable);
                case 'phan-intersection-type':
                    // phan-intersection-type<A, B, C> is an alias for A&B&C for parsing simplicity
                    return self::parseIntersectionTypeFromTemplateParameterList($template_parameter_type_list, $is_nullable, $code_base, $context);
                case 'key-of':
                case 'value-of':
                    return self::make('\\', $type_name, $template_parameter_type_list, $is_nullable, $source);
                case 'int-range':
                case 'int':
                    // `int<1, 10>`, `int<0, max>`, `int<min, -1>` of PHPStan and Psalm
                    return IntRangeType::fromIntTemplateParameterTypeList($template_parameter_type_list, $is_nullable, $source);
            }
        }


        $type_name = self::canonicalNameFromName($type_name);

        switch (strtolower($type_name)) {
            case 'array':
                return ArrayType::instance($is_nullable);
            case 'array-key':
                return ArrayKeyType::instance($is_nullable);
            case 'key-of':
                return ArrayKeyType::instance($is_nullable);
            case 'associative-array':
                return AssociativeArrayType::fromElementType(MixedType::instance(false), $is_nullable, GenericArrayType::KEY_MIXED);
            case 'bool':
                return BoolType::instance($is_nullable);
            case 'callable':
                return CallableType::instance($is_nullable);
            case 'callable-array':
                return CallableArrayType::instance($is_nullable);
            case 'callable-object':
                return CallableObjectType::instance($is_nullable);
            case 'callable-string':
                return CallableStringType::instance($is_nullable);
            case 'class-string':
                return ClassStringType::instance($is_nullable);
            case 'closure':
                return ClosureType::instance($is_nullable);
            case 'false':
                return FalseType::instance($is_nullable);
            case 'float':
                return FloatType::instance($is_nullable);
            case 'int':
                return IntType::instance($is_nullable);
            case 'int-range':
                return IntType::instance($is_nullable);
            case 'list':
                return ListType::fromElementType(MixedType::instance(false), $is_nullable);
            case 'phan-intersection-type': // There are no template arguments.
            case 'mixed':
                return MixedType::instance($is_nullable);
            case 'non-empty-mixed':
                return NonEmptyMixedType::instance($is_nullable);
            case 'non-null-mixed':
                return NonNullMixedType::instance($is_nullable);
            case 'non-empty-array':
                return NonEmptyGenericArrayType::fromElementType(MixedType::instance(false), $is_nullable, GenericArrayType::KEY_MIXED);
            case 'non-empty-associative-array':
                return NonEmptyAssociativeArrayType::fromElementType(MixedType::instance(false), $is_nullable, GenericArrayType::KEY_MIXED);
            case 'non-empty-list':
                return NonEmptyListType::fromElementType(MixedType::instance(false), $is_nullable);
            case 'non-empty-lowercase-string':
            case 'non-empty-string':
                return NonEmptyStringType::instance($is_nullable);
            case 'non-falsy-string':
                return NonFalsyStringType::instance($is_nullable);
            case 'non-zero-int':
                return NonZeroIntType::instance($is_nullable);
            case 'positive-int':
                return PositiveIntType::instance($is_nullable);
            case 'negative-int':
                return NegativeIntType::instance($is_nullable);
            case 'null':
                return NullType::instance($is_nullable);
            case 'object':
                return ObjectType::instance($is_nullable);
            case 'resource':
                return ResourceType::instance($is_nullable);
            case 'scalar':
                return ScalarRawType::instance($is_nullable);
            case 'value-of':
                return MixedType::instance($is_nullable);
            case 'string':
            case 'lowercase-string':
            case 'numeric-string':
                return StringType::instance($is_nullable);
            case 'true':
                return TrueType::instance($is_nullable);
            case 'void':
                return VoidType::instance(false);
            case 'never':
            case 'no-return':
            case 'never-return':
            case 'never-returns':
                return NeverType::instance(false);
            case 'iterable':
                return IterableType::instance($is_nullable);
            case 'static':
            case '$this':
                return StaticType::instanceWithTemplateTypeList($is_nullable, $template_parameter_type_list);
        }

        if (str_starts_with($type_name, '?')) {
            return self::fromInternalTypeName(substr($type_name, 1), true, $source, $code_base, $context, $template_parameter_type_list);
        }
        throw new AssertionError("No internal type with name $type_name");
    }

    /**
     * @param string $namespace
     * A fully qualified namespace
     *
     * @param string $type_name
     * The name of the type
     *
     * @return Type
     * A type representing the given namespace and type
     * name.
     *
     * @param bool $is_nullable
     * True if this type can be null, false if it cannot
     * be null.
     * @phan-side-effect-free
     */
    public static function fromNamespaceAndName(
        string $namespace,
        string $type_name,
        bool $is_nullable
    ): Type {
        return self::make($namespace, $type_name, [], $is_nullable, Type::FROM_NODE);
    }

    /**
     * Converts the reflection type to a string that Phan can understand
     * @phan-side-effect-free
     */
    public static function stringFromReflectionType(
        ?\ReflectionType $reflection_type
    ): string {
        if (!$reflection_type) {
            return '';
        }
        if ($reflection_type instanceof \ReflectionNamedType) {
            $reflection_type_string = $reflection_type->getName();
            if ($reflection_type->allowsNull()) {
                if ($reflection_type_string === 'mixed') {
                    return 'mixed';
                }
                return "?" . $reflection_type_string;
            }
            return $reflection_type_string;
        }
        return (string)$reflection_type;
    }

    /**
     * @param string $fully_qualified_string
     * A fully qualified type name
     *
     *
     * @return Type
     * The type with that fully qualified type name (cached for efficiency)
     *
     * @throws InvalidArgumentException if type name was invalid
     *
     * @throws FQSENException
     * @phan-side-effect-free
     */
    public static function fromFullyQualifiedString(
        string $fully_qualified_string
    ): Type {
        static $type_cache = [];
        return $type_cache[$fully_qualified_string] ?? ($type_cache[$fully_qualified_string] = self::fromFullyQualifiedStringInner($fully_qualified_string));
    }

    /**
     * Extracts the parts of this Type from the passed in fully qualified type name.
     * Callers should ensure that the type regex accepts $fully_qualified_string
     *
     * @throws InvalidArgumentException if namespace is missing from something that should have a namespace
     *
     * @throws FQSENException
     */
    protected static function fromFullyQualifiedStringInner(
        string $fully_qualified_string
    ): Type {
        if ($fully_qualified_string === '') {
            throw new InvalidArgumentException("Type cannot be empty");
        }
        if (str_contains($fully_qualified_string, '"')) {
            $fully_qualified_string = self::normalizeDoubleQuotedLiterals($fully_qualified_string);
        }
        while (str_ends_with($fully_qualified_string, ')')) {
            if ($fully_qualified_string[0] === '?') {
                $fully_qualified_string = '?' . substr($fully_qualified_string, 2, -1);
            } else {
                $fully_qualified_string = substr($fully_qualified_string, 1, -1);
            }
        }
        if (str_ends_with($fully_qualified_string, '[]')) {
            if ($fully_qualified_string[0] === '?') {
                $is_nullable = true;
                $fully_qualified_substring = substr($fully_qualified_string, 1, -2);
            } else {
                $is_nullable = false;
                $fully_qualified_substring = substr($fully_qualified_string, 0, -2);
            }
            return GenericArrayType::fromElementType(
                Type::fromFullyQualifiedString($fully_qualified_substring),
                $is_nullable,
                GenericArrayType::KEY_MIXED
            );
        }
        // (After the brackets were removed, as in fromStringInContext(): `(non-negative-int)`)
        $foreign_type = self::typeFromForeignDocSyntax(ltrim($fully_qualified_string, '?'), $fully_qualified_string[0] === '?');
        if ($foreign_type instanceof Type) {
            return $foreign_type;
        }
        if (\is_string($foreign_type)) {
            $fully_qualified_string = ($fully_qualified_string[0] === '?' ? '?' : '') . $foreign_type;
        }

        $tuple = self::typeStringComponents($fully_qualified_string);

        $namespace = $tuple->_0;
        $type_name = $tuple->_1;
        $template_parameter_type_name_list = $tuple->_2;
        $is_nullable = $tuple->_3;
        $shape_components = $tuple->_4;
        if (\preg_match('/^(' . self::noncapturing_literal_regex . ')$/D', $type_name)) {
            return self::fromEscapedLiteralScalar($type_name);
        }
        if (\is_array($shape_components)) {
            // `list{int, string}` and `non-empty-array{a: int}` of PHPStan and Psalm are read as array shapes.
            if (\strcasecmp($type_name, 'array') === 0 || self::isOtherArrayShapeName($type_name)) {
                $is_unsealed = isset($shape_components[self::UNSEALED_SHAPE_KEY]);
                $field_components = $shape_components;
                unset($field_components[self::UNSEALED_SHAPE_KEY]);
                $shape_type = ArrayShapeType::fromFieldTypes(
                    self::shapeComponentStringsToTypes($field_components, new Context(), Type::FROM_NODE),
                    $is_nullable
                );
                return $is_unsealed ? self::unsealedArrayShapeType($shape_type, $is_nullable) : $shape_type;
            }
            if (\strcasecmp($type_name, 'stdClass') === 0) {
                return StdClassShapeType::fromFieldTypes(
                    self::shapeComponentStringsToTypes($shape_components, new Context(), Type::FROM_NODE),
                    $is_nullable
                );
            }
            if ($type_name === 'Closure' || $type_name === 'callable') {
                return self::fromFullyQualifiedFunctionLike($type_name === 'Closure', $shape_components, $is_nullable);
            }
        }

        if (str_contains($type_name, '-') && !self::isInternalTypeString($type_name, Type::FROM_PHPDOC)) {
            // A pseudo-type with a `-` in its name that was not read above: a class name cannot contain `-`.
            return MixedType::instance($is_nullable);
        }

        // Map the names of the types to actual types in the
        // template parameter type list
        $template_parameter_type_list = self::createTemplateParameterTypeList($template_parameter_type_name_list);

        if (!$namespace) {
            return self::fromInternalTypeName(
                $type_name,
                $is_nullable,
                Type::FROM_NODE,
                null,
                null,
                $template_parameter_type_list
            );
        }

        if (!str_starts_with($namespace, '\\')) {
            $namespace = '\\' . $namespace;
        }

        if ($type_name === '') {
            throw new EmptyFQSENException("Type was not fully qualified", $fully_qualified_string);
        }
        if ($namespace === '') {
            throw new InvalidFQSENException("Type was not fully qualified", $fully_qualified_string);
        }

        return self::make(
            $namespace,
            $type_name,
            $template_parameter_type_list,
            $is_nullable,
            Type::FROM_NODE
        );
    }

    /**
     * Turns the literal strings in double quotes of a type string into literals in single quotes: `"UTF-8"|null` is `'UTF-8'|null`.
     * (A `"` inside of a literal in single quotes is left alone. A literal in double quotes cannot contain `'` or `\\`, so nothing needs to be escaped)
     *
     * This is done before the type string is split up, so that the code that splits it only has to know one kind of quote.
     */
    public static function normalizeDoubleQuotedLiterals(string $type_string): string
    {
        $length = \strlen($type_string);
        $result = '';
        for ($i = 0; $i < $length; $i++) {
            $c = $type_string[$i];
            if ($c === "'") {
                // Copy the literal in single quotes, with its escapes
                $end = $i + 1;
                while ($end < $length && $type_string[$end] !== "'") {
                    $end += $type_string[$end] === '\\' ? 2 : 1;
                }
                $result .= \substr($type_string, $i, $end - $i + 1);
                $i = $end;
            } elseif ($c === '"') {
                $end = \strpos($type_string, '"', $i + 1);
                if ($end === false) {
                    return $result . \substr($type_string, $i);
                }
                // (A comma is written as an escape: the type string is split at commas, and the parts are trimmed)
                $result .= "'" . \str_replace(',', '\\x2c', \substr($type_string, $i + 1, $end - $i - 1)) . "'";
                $i = $end;
            } else {
                $result .= $c;
            }
        }
        return $result;
    }

    /**
     * Handles the types of PHPStan and Psalm doc comments that Phan has no type of its own for.
     *
     * @param string $type_string a type without `?`, as written in a doc comment
     * @return Type|string|null the type, another spelling of the type that Phan parses, or null if this is not one of these types
     */
    private static function typeFromForeignDocSyntax(string $type_string, bool $is_nullable): Type|string|null
    {
        if (str_contains($type_string, '::') && \preg_match('/^(key|value)-of\s*<\s*\(?\s*(?:\\\\?[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\\\\]*::[a-zA-Z_*\x7f-\xff][a-zA-Z0-9_*\x7f-\xff]*\s*\|?\s*)+\)?\s*>$/Di', $type_string, $of_match)) {
            // `value-of<self::NAMES>`, `value-of<self::A|self::B>`: one of the values of a class constant, which is not known here.
            // (And not `mixed|null`, which `value-of<mixed>` is: null is not one of the values unless the constant has it)
            // `key-of<self::MAP>`: one of its keys, which is an int or a string (and not null, which `key-of<mixed>` has).
            return \strtolower($of_match[1]) === 'key' ? ArrayKeyType::instance($is_nullable) : MixedType::instance($is_nullable);
        }
        if (str_contains($type_string, '::')) {
            // `Foo::BAR`, `self::BAR`, `Foo::TYPE_*`: the value of a class constant, or of one of several.
            // The constants are not known while doc comments are parsed, so this is any value.
            // (The rest of a type that contains it, such as the key type of `array<string, self::A|self::B>`, is still used)
            if (\preg_match('/^\\\\?[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:\\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)*::[a-zA-Z_*\x7f-\xff][a-zA-Z0-9_*\x7f-\xff]*$/D', $type_string)) {
                return MixedType::instance($is_nullable);
            }
            if (!str_contains($type_string, '-')) {
                return null;
            }
            // (`int-mask-of<self::FLAG_*>` is read below)
        }
        if (!str_contains($type_string, '-')) {
            if (\strncasecmp($type_string, '__benevolent<', 13) === 0) {
                // `__benevolent<int|false>` of PHPStan, which Comment\Builder::withForeignTypeSyntaxNormalized() writes as `(int|false)`
                // in a doc comment. (Elsewhere, any type)
                return MixedType::instance($is_nullable);
            }
            // (In lower case only: `Number` can be a class)
            if ($type_string === 'number') {
                // An int or a float, of PHPDoc
                $types = [IntType::instance(false), FloatType::instance(false)];
            } elseif ($type_string === 'numeric') {
                // An int, a float or a numeric string, of PHPStan and Psalm
                $types = [IntType::instance(false), FloatType::instance(false), StringType::instance(false)];
            } else {
                return null;
            }
            if ($is_nullable) {
                $types[] = NullType::instance(false);
            }
            return GenericMultiType::fromTypeSet($types);
        }
        $type_arguments_offset = \strpos($type_string, '<');
        if ($type_arguments_offset !== false
            && \in_array(\strtolower(\substr($type_string, 0, $type_arguments_offset)), ['interface-string', 'trait-string', 'enum-string'], true)
        ) {
            // `interface-string<Countable>`
            return 'class-string' . \substr($type_string, $type_arguments_offset);
        }
        switch (\strtolower($type_string)) {
            case 'non-negative-int':
                $types = [LiteralIntType::instanceForValue(0, false), PositiveIntType::instance(false)];
                break;
            case 'non-positive-int':
                $types = [LiteralIntType::instanceForValue(0, false), NegativeIntType::instance(false)];
                break;
            case 'truthy-string':
                return 'non-falsy-string';
            case 'literal-string':
                return 'string';
            case 'non-empty-literal-string':
                return 'non-empty-string';
            case 'interface-string':
            case 'trait-string':
            case 'enum-string':
                // The name of an interface, a trait or an enum, of PHPStan and Psalm
                return 'class-string';
            case 'closed-resource':
                // A resource that was closed, of PHPStan and Psalm (`is_resource()` is false for it, which Phan does not know)
                return 'resource';
            case 'finite-float':
                // A float that is not INF, -INF or NAN, of PHPStan
                return 'float';
            default:
                return self::typeFromUnknownPseudoType($type_string, $is_nullable);
        }
        if ($is_nullable) {
            $types[] = NullType::instance(false);
        }
        return GenericMultiType::fromTypeSet($types);
    }

    /**
     * The type that Phan reads for a pseudo-type with a `-` in its name that Phan has no type of its own for,
     * such as `view-string` (Larastan), `html-escaped-string`, `non-empty-uppercase-string`, `literal-int`, `int-mask<1, 2, 4>` and
     * `properties-of<Foo>` (PHPStan and Psalm).
     *
     * A class name cannot contain `-`, so such a name is never a class. It is read as the type that its last part names,
     * which is the type that the tools that define these types use for them (`view-string` is a `string`, `pure-callable` is a `callable`),
     * or as `mixed` if the last part is not the name of a type. Its type arguments, if any, are not used (`view-string<Foo>` is a `string`).
     *
     * @param string $type_string a type without `?` that has a `-` in its name, as written in a doc comment
     * @return Type|string|null the type, another spelling of the type that Phan parses, or null if this is not such a type
     *         (a type that Phan knows, such as `int-range<1, 10>`, or text that is not a type)
     */
    private static function typeFromUnknownPseudoType(string $type_string, bool $is_nullable): Type|string|null
    {
        if (!\preg_match('/^\\\\?([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:-[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)+)(?=$|[<{(])/D', $type_string, $match)) {
            return null;
        }
        $name = \strtolower($match[1]);
        if (\array_key_exists($name, self::_internal_type_set)) {
            return null;
        }
        $rest = \substr($type_string, \strlen($match[0]));
        switch ($name) {
            case 'pure-callable':
            case 'pure-closure':
                // Psalm: a callable or a closure without side effects. (`pure-callable(int): int` has the types of its parameters and of its result)
                if ($rest !== '' && $rest[0] === '(') {
                    // (`pure-Closure(...)` is `\Closure(...)`, which is not a class in the namespace)
                    return ($name === 'pure-closure' ? '\\' : '') . \substr($type_string, \strlen($match[0]) - \strlen($name) + 5);
                }
                return $name === 'pure-closure' ? '\\Closure' : 'callable';
            case 'int-mask':
                // `int-mask<1, 2, 4>`: 0 or a combination of these flags, of PHPStan and Psalm
                return self::intMaskType($rest, $is_nullable);
            case 'int-mask-of':
                // `int-mask-of<Foo::FLAG_*>`: the constants are not known while doc comments are parsed.
                return 'int';
            case 'class-string-map':
            case 'properties-of':
            case 'public-properties-of':
            case 'protected-properties-of':
            case 'private-properties-of':
                // Psalm: an array of objects by their class names, and an array of the values of the properties of an object
                return 'array';
            case 'model-property':
                // Larastan: the name of a property of a model
                return 'string';
            case 'stringable-object':
                // Psalm: an object with a `__toString()` method
                return '\\Stringable';
        }
        $last_part = \substr($name, (int)\strrpos($name, '-') + 1);
        switch ($last_part) {
            case 'string':
                if (\str_starts_with($name, 'non-empty-')) {
                    // `non-empty-uppercase-string`
                    return 'non-empty-string';
                }
                if (\str_starts_with($name, 'non-falsy-') || \str_starts_with($name, 'truthy-')) {
                    return 'non-falsy-string';
                }
                return 'string';
            case 'array':
            case 'list':
                return \str_starts_with($name, 'non-empty-') ? 'non-empty-' . $last_part : $last_part;
            case 'int':
            case 'float':
            case 'bool':
            case 'scalar':
            case 'callable':
            case 'resource':
            case 'object':
            case 'iterable':
            case 'mixed':
                return $last_part;
            case 'closure':
                return '\\Closure';
        }
        return MixedType::instance($is_nullable);
    }

    /**
     * The values of `int-mask<1, 2, 4>`: 0 and the combinations of these flags (`0|1|2|3|4|5|6|7`), or `int` if there would be too many of them.
     * @param string $type_arguments the type arguments, as written in the doc comment (`<1, 2, 4>`)
     */
    private static function intMaskType(string $type_arguments, bool $is_nullable): Type|string
    {
        if (!\preg_match('/^<\s*((?:0|[1-9][0-9]{0,5})(?:\s*,\s*(?:0|[1-9][0-9]{0,5}))*)\s*>$/D', $type_arguments, $match)) {
            return 'int';
        }
        $values = [0 => true];
        foreach (\explode(',', $match[1]) as $flag) {
            $flag = (int)$flag;
            foreach ($values as $value => $_) {
                $values[$value | $flag] = true;
            }
            if (count($values) > self::MAX_INT_MASK_VALUES) {
                return 'int';
            }
        }
        \ksort($values);
        $types = [];
        foreach ($values as $value => $_) {
            $types[] = LiteralIntType::instanceForValue($value, false);
        }
        if ($is_nullable) {
            $types[] = NullType::instance(false);
        }
        return GenericMultiType::fromTypeSet($types);
    }

    /**
     * The names with a `-` of the types of PHPStan, Psalm and Larastan that Phan reads (with a type of its own or a wider type),
     * other than the names in `_internal_type_set`. A name that is not one of these and is close to one of them is reported as a typo
     * (`non-emtpy-string`), instead of being read silently as the type that its last part names.
     * The values are the names as they are usually written.
     */
    private const KNOWN_FOREIGN_PSEUDO_TYPE_NAMES = [
        // Read with a type of Phan, or as another spelling of one (typeFromForeignDocSyntax())
        'non-negative-int' => 'non-negative-int',
        'non-positive-int' => 'non-positive-int',
        'truthy-string' => 'truthy-string',
        'literal-string' => 'literal-string',
        'non-empty-literal-string' => 'non-empty-literal-string',
        'non-empty-numeric-string' => 'non-empty-numeric-string',
        'interface-string' => 'interface-string',
        'trait-string' => 'trait-string',
        'enum-string' => 'enum-string',
        'closed-resource' => 'closed-resource',
        'finite-float' => 'finite-float',
        'int-mask' => 'int-mask',
        'int-mask-of' => 'int-mask-of',
        'class-string-map' => 'class-string-map',
        'properties-of' => 'properties-of',
        'public-properties-of' => 'public-properties-of',
        'protected-properties-of' => 'protected-properties-of',
        'private-properties-of' => 'private-properties-of',
        'model-property' => 'model-property',
        'stringable-object' => 'stringable-object',
        'pure-callable' => 'pure-callable',
        'pure-closure' => 'pure-Closure',
        // Read as the type that the last part of the name names (typeFromUnknownPseudoType())
        'view-string' => 'view-string',
        'html-escaped-string' => 'html-escaped-string',
        'uppercase-string' => 'uppercase-string',
        'non-empty-uppercase-string' => 'non-empty-uppercase-string',
        'decimal-int-string' => 'decimal-int-string',
        'non-decimal-int-string' => 'non-decimal-int-string',
        'literal-int' => 'literal-int',
        'non-empty-scalar' => 'non-empty-scalar',
        'empty-scalar' => 'empty-scalar',
        'open-resource' => 'open-resource',
        'template-type' => 'template-type',
    ];

    /**
     * While Comment\Builder parses a line of a doc comment, the names that warnAboutMisspelledPseudoType() would report,
     * with the type that they are read as and the suggestion. (null when they are reported directly)
     * @var ?list<array{0:string,1:string,2:string}>
     * @internal
     */
    public static $misspelled_pseudo_type_reports = null;

    /**
     * Reports `non-emtpy-string`, `postive-int`, `clas-string<Foo>`: a name with a `-` that is not the name of a type
     * that Phan reads, but is close to one. (A name that is not close to one, such as the name of a type of another tool, is not reported)
     * This is only called for the names with a `-` that typeFromForeignDocSyntax() reads.
     *
     * @param Type|string $type the type that the name is read as, or its spelling
     */
    private static function warnAboutMisspelledPseudoType(CodeBase $code_base, Context $context, string $type_string, Type|string $type): void
    {
        if (!\preg_match('/^\\\\?([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:-[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)+)(?=$|[<{(])/D', $type_string, $match)) {
            return;
        }
        $name = \strtolower($match[1]);
        if (\array_key_exists($name, self::_internal_type_set) || \array_key_exists($name, self::KNOWN_FOREIGN_PSEUDO_TYPE_NAMES)) {
            return;
        }
        static $known_names = null;
        if ($known_names === null) {
            $known_names = self::KNOWN_FOREIGN_PSEUDO_TYPE_NAMES;
            foreach (self::_internal_type_set as $internal_name => $_) {
                if (\str_contains($internal_name, '-') && $internal_name !== 'phan-intersection-type') {
                    $known_names[$internal_name] = $internal_name;
                }
            }
        }
        $suggestions = IssueFixSuggester::getSuggestionsForStringSet($name, $known_names);
        if (!$suggestions) {
            return;
        }
        $type_string = \is_string($type) ? $type : $type->__toString();
        $suggestion = \implode(' or ', \array_values($suggestions));
        if (\is_array(self::$misspelled_pseudo_type_reports)) {
            // Comment\Builder reports it at the line of the annotation, unless the issue is suppressed by the doc comment.
            self::$misspelled_pseudo_type_reports[] = [$match[1], $type_string, $suggestion];
            return;
        }
        Issue::maybeEmit(
            $code_base,
            $context,
            Issue::CommentUnknownPseudoType,
            $context->getLineNumberStart(),
            $match[1],
            $type_string,
            $suggestion
        );
    }

    /**
     * The type string with its quoted strings removed: `template-type<Foo, Bar, 'T'>` is `template-type<Foo, Bar, >`
     */
    private static function withoutQuotedStrings(string $type_string): string
    {
        return \preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"[^"]*"/', '', $type_string) ?? $type_string;
    }

    /** The most values that `int-mask<...>` is read as before it is read as `int` */
    private const MAX_INT_MASK_VALUES = 32;

    /**
     * Whether this is the name of a type other than `array` that can have the fields of an array shape: `list{int, string}`, `non-empty-array{a: int}`
     */
    private static function isOtherArrayShapeName(string $type_name): bool
    {
        switch (\strtolower($type_name)) {
            case 'list':
            case 'non-empty-list':
            case 'non-empty-array':
                return true;
            default:
                return false;
        }
    }

    private static function fromEscapedLiteralScalar(string $escaped_literal): ScalarType
    {
        $is_nullable = $escaped_literal[0] === '?';
        if ($is_nullable) {
            $escaped_literal = substr($escaped_literal, 1);
        }
        if ($escaped_literal[0] === "'") {
            return LiteralStringType::fromEscapedString($escaped_literal, $is_nullable);
        }
        $value = \filter_var($escaped_literal, \FILTER_VALIDATE_INT);
        if (\is_int($value)) {
            return LiteralIntType::instanceForValue($value, $is_nullable);
        }
        $value = \filter_var($escaped_literal, \FILTER_VALIDATE_FLOAT);
        if (\is_float($value)) {
            return LiteralFloatType::instanceForValue($value, $is_nullable);
        }
        return FloatType::instance($is_nullable);
    }

    /**
     * @param list<string> $template_parameter_type_name_list
     * @return list<UnionType>
     */
    private static function createTemplateParameterTypeList(array $template_parameter_type_name_list): array
    {
        return \array_map(static function (string $type_name): UnionType {
            return UnionType::fromFullyQualifiedPHPDocString($type_name);
        }, $template_parameter_type_name_list);
    }

    /**
     * @param bool $is_closure_type
     * @param list<string> $shape_components
     * @param bool $is_nullable
     * @throws AssertionError if creating a closure/callable from the arguments failed
     */
    private static function fromFullyQualifiedFunctionLike(
        bool $is_closure_type,
        array $shape_components,
        bool $is_nullable
    ): FunctionLikeDeclarationType {
        if (!$shape_components) {
            // The literal int '0' is a valid union type, but it's falsey, so check the count instead.
            // shouldn't happen
            throw new AssertionError("Expected at least one component of a closure phpdoc type");
        }
        $return_type = \array_pop($shape_components);
        if ($return_type[0] === '(' && str_ends_with($return_type, ')')) {
            // TODO: Maybe catch that in UnionType parsing instead
            $return_type = substr($return_type, 1, -1);
        }
        $params = self::closureParamComponentStringsToParams($shape_components, new Context(), Type::FROM_NODE);
        $return_type = UnionType::fromStringInContext($return_type, new Context(), Type::FROM_NODE);

        if ($is_closure_type) {
            return new ClosureDeclarationType(new Context(), $params, $return_type, false, $is_nullable);
        } else {
            return new CallableDeclarationType(new Context(), $params, $return_type, false, $is_nullable);
        }
    }
    /**
     * @param list<UnionType> $template_parameter_type_list
     * @param bool $is_nullable
     */
    private static function parseGenericArrayTypeFromTemplateParameterList(
        array $template_parameter_type_list,
        bool $is_nullable,
        bool $always_has_elements,
        bool $is_associative
    ): ArrayType {
        $make = static function (Type $element_type, int $key_type) use ($is_nullable, $always_has_elements, $is_associative): ArrayType {
            if ($always_has_elements) {
                if ($is_associative) {
                    return NonEmptyAssociativeArrayType::fromElementType($element_type, $is_nullable, $key_type);
                }
                return NonEmptyGenericArrayType::fromElementType($element_type, $is_nullable, $key_type);
            }
            if ($is_associative) {
                return AssociativeArrayType::fromElementType($element_type, $is_nullable, $key_type);
            }
            return GenericArrayType::fromElementType($element_type, $is_nullable, $key_type);
        };
        $template_count = count($template_parameter_type_list);
        if ($template_count > 2) {
            if ($always_has_elements || $is_associative) {
                return $make(MixedType::instance(false), GenericArrayType::KEY_MIXED);
            }
            return ArrayType::instance($is_nullable);
        }
        // array<T> or array<key, T>
        // TODO support associative-array?
        $types = $template_parameter_type_list[$template_count - 1]->getTypeSet();
        if ($template_count === 2) {
            if (count($types) === 1 && $template_parameter_type_list[0]->hasTemplateType()) {
                return GenericArrayTemplateKeyType::fromTemplateAndElementType(
                    \reset($types),
                    $is_nullable,
                    $template_parameter_type_list[0]
                );
            }
            $key_type = GenericArrayType::keyTypeFromUnionTypeValues($template_parameter_type_list[0]);
        } else {
            $key_type = GenericArrayType::KEY_MIXED;
        }

        if (count($types) === 1) {
            return $make(\reset($types), $key_type);
        } elseif (count($types) > 1) {
            return new GenericMultiArrayType(
                $types,
                $is_nullable,
                $key_type,
                $always_has_elements,
                false,
                $is_associative
            );
        }
        if ($always_has_elements || $is_associative) {
            return $make(MixedType::instance(false), $key_type);
        }
        return ArrayType::instance($is_nullable);
    }

    /**
     * @param list<UnionType> $template_parameter_type_list
     * @param bool $is_nullable
     */
    private static function parseListTypeFromTemplateParameterList(
        array $template_parameter_type_list,
        bool $is_nullable,
        bool $always_has_elements
    ): ArrayType {
        $template_count = count($template_parameter_type_list);
        if ($template_count !== 1) {
            if ($always_has_elements) {
                return NonEmptyListType::fromElementType(
                    MixedType::instance(false),
                    $is_nullable
                );
            }
            return ListType::fromElementType(
                MixedType::instance(false),
                $is_nullable
            );
        }
        // array<T> or array<key, T>
        $types = $template_parameter_type_list[$template_count - 1]->getTypeSet();
        if (count($types) === 1) {
            if ($always_has_elements) {
                return NonEmptyListType::fromElementType(
                    \reset($types),
                    $is_nullable
                );
            }
            return ListType::fromElementType(
                \reset($types),
                $is_nullable
            );
        } elseif (count($types) > 1) {
            return new GenericMultiArrayType(
                $types,
                $is_nullable,
                GenericArrayType::KEY_INT,
                $always_has_elements,
                true
            );
        }
        if ($always_has_elements) {
            return NonEmptyListType::fromElementType(
                MixedType::instance(false),
                $is_nullable
            );
        }
        return ListType::fromElementType(
            MixedType::instance(false),
            $is_nullable
        );
    }

    /**
     * @param list<UnionType> $template_parameter_type_list
     * @param bool $is_nullable
     */
    private static function parseGenericIterableTypeFromTemplateParameterList(
        array $template_parameter_type_list,
        bool $is_nullable
    ): Type {
        $template_count = count($template_parameter_type_list);
        if ($template_count <= 2) {  // iterable<T> or iterable<key, T>
            // TODO: Warn about unparseable type or throw if more arguments are seen?
            $key_union_type = ($template_count === 2)
                ? $template_parameter_type_list[0]
                : UnionType::empty();
            $value_union_type = $template_parameter_type_list[$template_count - 1];
            return GenericIterableType::fromKeyAndValueTypes($key_union_type, $value_union_type, $is_nullable);
        }
        return IterableType::instance($is_nullable);
    }

    /**
     * @param list<UnionType> $template_parameter_type_list
     * @param bool $is_nullable
     */
    private static function parseIntersectionTypeFromTemplateParameterList(
        array $template_parameter_type_list,
        bool $is_nullable,
        ?CodeBase $code_base,
        ?Context $context
    ): Type {
        $result = IntersectionType::createFromTypes($template_parameter_type_list, $code_base, $context, true);
        return $is_nullable ? $result->withIsNullable(true) : $result;
    }


    /**
     * @param list<UnionType> $template_parameter_type_list
     * @param bool $is_nullable
     */
    private static function parseClassStringTypeFromTemplateParameterList(
        array $template_parameter_type_list,
        bool $is_nullable
    ): Type {
        $template_count = count($template_parameter_type_list);
        if ($template_count === 1) {
            return new ClassStringType(
                '\\',
                'class-string',
                $template_parameter_type_list,
                $is_nullable
            );
        }
        return ClassStringType::instance($is_nullable);
    }

    /**
     * @param string $string
     * A string representing a type
     *
     * @param Context $context
     * The context in which the type string was
     * found
     *
     * @param int $source
     * Type::FROM_NODE, Type::FROM_TYPE, or Type::FROM_PHPDOC
     *
     * @param ?CodeBase $code_base @phan-mandatory-param
     * May be provided to resolve 'parent' in the context
     * (e.g. if parsing complex phpdoc).
     * Unnecessary in most use cases.
     *
     * @return Type
     * Parse a type from the given string
     *
     * @suppress PhanThrowTypeAbsent, PhanThrowTypeAbsentForCall
     * @phan-side-effect-free
     */
    public static function fromStringInContext(
        string $string,
        Context $context,
        int $source,
        ?CodeBase $code_base = null
    ): Type {
        if ($string === '') {
            throw new EmptyFQSENException("Type cannot be empty", '');
        }
        if (str_contains($string, '"')) {
            $string = self::normalizeDoubleQuotedLiterals($string);
        }
        while (str_ends_with($string, ')')) {
            if ($string[0] === '?') {
                if ($string[1] !== '(') {
                    // Account for the Closure(params...):return syntax
                    break;
                }
                $string = '?' . substr($string, 2, -1);
            } else {
                if ($string[0] !== '(') {
                    break;
                }
                $string = substr($string, 1, -1);
            }
        }

        if (str_ends_with($string, '[]')) {
            if ($string[0] === '?') {
                $is_nullable = true;
                $substring = substr($string, 1, -2);
            } else {
                $is_nullable = false;
                $substring = substr($string, 0, -2);
            }
            if ($substring === '') {
                return ArrayType::instance($is_nullable);
            }
            $types = UnionType::fromStringInContext(
                $substring,
                $context,
                $source,
                $code_base
            );

            $type_set = $types->getTypeSet();
            if (count($type_set) === 1) {
                return GenericArrayType::fromElementType(
                    \reset($type_set),
                    $is_nullable,
                    GenericArrayType::KEY_MIXED
                );
            } else {
                return new GenericMultiArrayType(
                    $type_set,
                    $is_nullable,
                    GenericArrayType::KEY_MIXED
                );
            }
        }

        // If our scope has a generic type identifier defined on it
        // that matches the type string, return that type.
        $trim_string = ltrim($string, '?');
        if ($source === Type::FROM_PHPDOC) {
            $foreign_type = self::typeFromForeignDocSyntax($trim_string, str_starts_with($string, '?'));
            if ($foreign_type !== null
                && \str_contains($trim_string, '::')
                && \preg_match_all('/(?<![\\\\a-zA-Z0-9_\x7f-\xff])([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\\\\]*)::/', $trim_string, $class_matches)
            ) {
                // `LogLevel::*`, `value-of<Level::NAMES>`, `int-mask-of<Flags::*>`: the class is referred to, which counts for its `use` statement.
                foreach ($class_matches[1] as $class_name) {
                    if ($context->hasNamespaceMapFor(\ast\flags\USE_NORMAL, $class_name)) {
                        $context->getNamespaceMapFor(\ast\flags\USE_NORMAL, $class_name);
                    }
                }
            }
            if ($foreign_type !== null && $code_base !== null && \str_contains($trim_string, '-')) {
                self::warnAboutMisspelledPseudoType($code_base, $context, $trim_string, $foreign_type);
            }
            if ($foreign_type !== null
                && \str_contains($trim_string, '<')
                && \preg_match('/^\\\\?(?:(?:public-|protected-|private-)?properties-of|model-property|class-string-map|template-type)\s*</i', $trim_string)
                && \preg_match_all('/(?<![\\\\a-zA-Z0-9_\x7f-\xff$-])([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)(?![a-zA-Z0-9_\x7f-\xff\\\\-]|::)/', self::withoutQuotedStrings(\substr($trim_string, (int)\strpos($trim_string, '<'))), $class_matches)
            ) {
                // `properties-of<Model>`, `model-property<Model>`: the type arguments are not used, but the classes in them are referred to,
                // which counts for their `use` statements. (A template type or a key in quotes is not looked up)
                foreach ($class_matches[1] as $class_name) {
                    if (!$context->getScope()->hasTemplateType($class_name) && $context->hasNamespaceMapFor(\ast\flags\USE_NORMAL, $class_name)) {
                        $context->getNamespaceMapFor(\ast\flags\USE_NORMAL, $class_name);
                    }
                }
            }
            if ($foreign_type instanceof Type) {
                return $foreign_type;
            }
            if (\is_string($foreign_type)) {
                // Another spelling of a type that Phan has: parse that one.
                $string = (str_starts_with($string, '?') ? '?' : '') . $foreign_type;
                $trim_string = $foreign_type;
            }
        }
        if ($source === Type::FROM_PHPDOC) {
            if ($context->getScope()->hasTemplateType($trim_string)) {
                return $context->getScope()->getTemplateType(ltrim($string, '?'))->withIsNullable(
                    str_starts_with($string, '?')
                );
            }
        }
        $alias_type = $context->getTypeAlias($trim_string);
        if ($alias_type instanceof Type) {
            if ($source === Type::FROM_PHPDOC) {
                // (`?Alias` is nullable; `Alias` is as nullable as the type that it stands for)
                return str_starts_with($string, '?') ? $alias_type->withIsNullable(true) : $alias_type;
            }
            if ($code_base) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TypeAliasUsedOutsideComment,
                    $context->getLineNumberStart(),
                    $trim_string,
                    $alias_type
                );
            }
        }

        // Extract the namespace, type and parameter type name list
        $tuple = self::typeStringComponents($string);

        $namespace = $tuple->_0;
        $type_name = $tuple->_1;
        $template_parameter_type_name_list = $tuple->_2;
        $is_nullable = $tuple->_3;
        $shape_components = $tuple->_4;


        if (\preg_match('/^(' . self::noncapturing_literal_regex . ')$/D', $type_name)) {
            return self::fromEscapedLiteralScalar($type_name);
        }

        if (\is_array($shape_components)) {
            // `list{int, string}` and `non-empty-array{a: int}` of PHPStan and Psalm are read as array shapes.
            if (\strcasecmp($type_name, 'array') === 0 || self::isOtherArrayShapeName($type_name)) {
                $is_unsealed = isset($shape_components[self::UNSEALED_SHAPE_KEY]);
                $field_components = $shape_components;
                unset($field_components[self::UNSEALED_SHAPE_KEY]);
                $shape_type = ArrayShapeType::fromFieldTypes(
                    self::shapeComponentStringsToTypes($field_components, $context, $source, $code_base),
                    $is_nullable
                );
                return $is_unsealed ? self::unsealedArrayShapeType($shape_type, $is_nullable) : $shape_type;
            }
            if (\strcasecmp($type_name, 'stdClass') === 0) {
                return StdClassShapeType::fromFieldTypes(
                    self::shapeComponentStringsToTypes($shape_components, $context, $source, $code_base),
                    $is_nullable
                );
            }
            if ($type_name === 'Closure' || $type_name === 'callable') {
                if ($type_name === 'Closure' && $code_base !== null) {
                    self::checkClosureString($code_base, $context, $string);
                }
                return self::fromFunctionLikeInContext($type_name === 'Closure', $shape_components, $context, $source, $is_nullable);
            }
        }

        if (str_contains($type_name, '-') && !self::isInternalTypeString($type_name, $source)) {
            // A pseudo-type with a `-` in its name that was not read above (`\Foo\view-string`, or not in a doc comment).
            // A class name cannot contain `-`.
            return MixedType::instance($is_nullable);
        }

        // Map the names of the types to actual types in the
        // template parameter type list
        // (Most types have no template parameters, so skip creating the closure for those)
        $template_parameter_type_list = $template_parameter_type_name_list ?
            \array_map(static function (string $type_name) use ($code_base, $context, $source): UnionType {
                return UnionType::fromStringInContext($type_name, $context, $source, $code_base);
            }, $template_parameter_type_name_list) : [];

        // @var bool
        // True if this type name if of the form 'C[]'
        $is_generic_array_type =
            self::isGenericArrayString($type_name);

        // If this is a generic array type, get the name of
        // the type of each element
        $non_generic_array_type_name = $type_name;
        if ($is_generic_array_type
           && false !== ($pos = \strrpos($type_name, '[]'))
        ) {
            $non_generic_array_type_name =
                substr($type_name, 0, $pos);
        }

        // Check to see if the type name is mapped via
        // a using clause.
        //
        // Gotta check this before checking for native types
        // because there are monsters out there that will
        // remap the names via things like `use \Foo\String`.
        $non_generic_partially_qualified_array_type_name =
            $non_generic_array_type_name;
        if ($namespace) {
            $non_generic_partially_qualified_array_type_name =
                $namespace . '\\' . $non_generic_partially_qualified_array_type_name;
        }

        if ($is_generic_array_type && false !== \strrpos($non_generic_array_type_name, '[]')) {
            return GenericArrayType::fromElementType(
                Type::fromStringInContext(
                    $non_generic_partially_qualified_array_type_name,
                    $context,
                    $source,
                    $code_base
                ),
                $is_nullable,
                GenericArrayType::KEY_MIXED
            );
        }
        if (!str_starts_with($non_generic_partially_qualified_array_type_name, '\\') && $context->hasNamespaceMapFor(
            \ast\flags\USE_NORMAL,
            $non_generic_partially_qualified_array_type_name
        )) {
            $fqsen =
                $context->getNamespaceMapFor(
                    \ast\flags\USE_NORMAL,
                    $non_generic_partially_qualified_array_type_name
                );

            if ($is_generic_array_type) {
                return GenericArrayType::fromElementType(
                    Type::make(
                        $fqsen->getNamespace(),
                        $fqsen->getName(),
                        $template_parameter_type_list,
                        false,
                        $source
                    ),
                    $is_nullable,
                    GenericArrayType::KEY_MIXED
                );
            }

            return Type::make(
                $fqsen->getNamespace(),
                $fqsen->getName(),
                $template_parameter_type_list,
                $is_nullable,
                $source
            );
        }

        // If this was a fully qualified type, we're all
        // set
        if ($namespace && $namespace[0] === '\\') {
            return self::make(
                $namespace,
                $type_name,
                $template_parameter_type_list,
                $is_nullable,
                $source
            );
        }

        if (self::isInternalTypeString($type_name, $source)) {
            return self::fromInternalTypeName($type_name, $is_nullable, $source, $code_base, $context, $template_parameter_type_list);
        }

        // Things like `self[]` or `$this[]`
        if ($is_generic_array_type
            && self::isSelfTypeString($non_generic_array_type_name)
            && $context->isInClassScope()
        ) {
            // The element type can be nullable.
            // Independently, the array of elements can also be nullable.
            if (stripos($non_generic_array_type_name, 'parent') !== false) {
                // Will throw if $code_base is null or there is no parent type
                $element_type = self::maybeFindParentType($non_generic_array_type_name[0] === '?', $context, $code_base);
            } else {
                // Equivalent to getClassFQSEN()->asType() but slightly faster (this is frequently used)
                $element_type = self::fromFullyQualifiedString(
                    $context->getClassFQSEN()->__toString()
                );
            }

            return GenericArrayType::fromElementType(
                $element_type,
                $is_nullable,
                GenericArrayType::KEY_MIXED
            );
        }

        // If this is a type referencing the current class
        // in scope such as 'self' or 'static', return that whether or not this is in a class
        // (but not NS\self which is an invalid class name)
        if (self::isSelfTypeString($type_name) && !$namespace) {
            if (stripos($type_name, 'parent') !== false) {
                // Will throw if $code_base is null or there is no parent type
                return self::maybeFindParentType($is_nullable, $context, $code_base);
            }
            if ($source === self::FROM_PHPDOC && $context->getScope()->isInTraitScope()) {
                return SelfType::instanceWithTemplateTypeList($is_nullable, $template_parameter_type_list);
            }
            if (!$context->isInClassScope()) {
                if (strcasecmp($type_name, 'static') === 0) {
                    return StaticType::instance($is_nullable);
                }
                return SelfType::instance($is_nullable);
            }
            // Equivalent to getClassFQSEN()->asType()->withIsNullable but slightly faster (this is frequently used)
            $fqsen = $context->getClassFQSEN();
            return self::make(
                $fqsen->getNamespace(),
                $fqsen->getName(),
                $template_parameter_type_list,
                $is_nullable,
                $source
            );
        }

        // Merge the current namespace with the given relative
        // namespace
        $context_namespace = $context->getNamespace();
        if ($context_namespace) {
            if ($namespace) {
                $namespace = \rtrim($context_namespace, '\\') . '\\' . $namespace;
            } else {
                $namespace = $context_namespace;
            }
        } else {
            $namespace = '\\' . $namespace;
        }

        // Attach the context's namespace to the type name
        return self::make(
            $namespace,
            $type_name,
            $template_parameter_type_list,
            $is_nullable,
            $source
        );
    }


    private static function checkClosureString(
        CodeBase $code_base,
        Context $context,
        string $string
    ): void {
        // Note: Because of the regex, the namespace should be either empty or '\\'
        if (preg_match('/^\??\\\\/', $string) > 0) {
            // This is fully qualified
            return;
        }
        // This check is probably redundant, we can't parse
        if ($context->hasNamespaceMapFor(
            \ast\flags\USE_NORMAL,
            'Closure'
        )) {
            $fqsen = $context->getNamespaceMapFor(
                \ast\flags\USE_NORMAL,
                'Closure'
            );
            $namespace = $fqsen->getNamespace();
        } else {
            $namespace = $context->getNamespace();
        }
        if (($namespace ?: '\\') !== '\\') {
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::CommentAmbiguousClosure,
                $context->getLineNumberStart(),
                $string,
                $namespace . '\\Closure'
            );
        }
    }
    private static function maybeFindParentType(bool $is_nullable, Context $context, ?CodeBase $code_base = null): Type
    {
        if ($code_base === null) {
            return NonNullMixedType::instance($is_nullable);
        }
        try {
            $parent_type = UnionTypeVisitor::findParentType($context, $code_base);
        } catch (IssueException $e) {
            // E.g. `@return parent` outside of a class
            Issue::maybeEmitInstance($code_base, $context, $e->getIssueInstance());
            return NonNullMixedType::instance($is_nullable);
        }
        if (!$parent_type) {
            return NonNullMixedType::instance($is_nullable);
        }

        return $parent_type->withIsNullable($is_nullable);
    }

    /**
     * @param bool $is_closure_type
     * @param list<string> $shape_components
     * @param Context $context
     * @param int $source
     * @param bool $is_nullable
     * @throws AssertionError if the components were somehow invalid
     */
    private static function fromFunctionLikeInContext(
        bool $is_closure_type,
        array $shape_components,
        Context $context,
        int $source,
        bool $is_nullable
    ): FunctionLikeDeclarationType {
        $return_type = \array_pop($shape_components);
        if (!StringUtil::isNonZeroLengthString($return_type)) {
            throw new AssertionError("Expected a return type");
        }
        if ($return_type[0] === '(' && str_ends_with($return_type, ')')) {
            $return_type = substr($return_type, 1, -1);
        }
        $params = self::closureParamComponentStringsToParams($shape_components, $context, $source);
        $return = UnionType::fromStringInContext($return_type, $context, $source);
        if ($is_closure_type) {
            return new ClosureDeclarationType($context, $params, $return, false, $is_nullable);
        } else {
            return new CallableDeclarationType($context, $params, $return, false, $is_nullable);
        }
    }

    /**
     * @param array<string|int,string> $shape_components Maps field keys (integers or strings) to the corresponding type representations
     * @param Context $context
     * @param int $source
     * @param ?CodeBase $code_base for resolving 'parent'
     * @return array<string|int,UnionType> The types for the representations of types, in the given $context
     */
    private static function shapeComponentStringsToTypes(array $shape_components, Context $context, int $source, ?CodeBase $code_base = null): array
    {
        $result = [];
        foreach ($shape_components as $key => $component_string) {
            // The `?` of an optional field is looked for before the key is unescaped: `foo\x3f` is the required key `foo?`.
            $is_optional_key = \is_string($key) && str_ends_with($key, '?');
            if ($is_optional_key) {
                $key = substr($key, 0, -1);
            }
            if (\is_string($key) && str_contains($key, '\\')) {
                $key = ArrayShapeType::unescapeKey($key);
            }
            if ($is_optional_key) {
                if (str_ends_with($component_string, '=')) {
                    $component_string = substr($component_string, 0, -1);
                }
                $result[$key] = UnionType::fromStringInContext($component_string, $context, $source, $code_base)->withIsPossiblyUndefined(true);
            } elseif (str_ends_with($component_string, '=')) {
                $component_string = substr($component_string, 0, -1);
                $result[$key] = UnionType::fromStringInContext($component_string, $context, $source, $code_base)->withIsPossiblyUndefined(true);
            } else {
                $result[$key] = UnionType::fromStringInContext($component_string, $context, $source, $code_base);
            }
        }
        return $result;
    }

    /**
     * @var int the number of parameters of closure types in doc comments that were left out because Phan could not parse them,
     * e.g. the parameter of `callable(int-mask<1, 2>): void`.
     * Used to tell whether all of a type was understood.
     * @internal
     */
    public static $unparsed_closure_param_count = 0;

    /**
     * @param list<string> $param_components Maps field keys (integers or strings) to the corresponding type representations
     * @param Context $context
     * @param int $source
     * @return list<ClosureDeclarationParameter> The representations of parameters of the closure, in the given $context
     *
     * @see Comment::magicParamFromMagicMethodParamString() - This is similar but has minor differences, such as references
     */
    private static function closureParamComponentStringsToParams(array $param_components, Context $context, int $source): array
    {
        $result = [];
        foreach ($param_components as $param_string) {
            if ($param_string === '') {
                // TODO: warn
                continue;
            }
            $param_match = [];
            if (self::pregMatch('/^(' . UnionType::union_type_regex . ')?\s*(&\s*)?(?:(\.\.\.)\s*)?(?:\$' . Builder::WORD_REGEX . ')?((?:\s*=.*)?)$/', $param_string, $param_match)) {
                // Note: a closure declaration can be by reference, unlike (at)method
                $union_type_string = $param_match[1] ?: 'mixed';
                $union_type = UnionType::fromStringInContext(
                    $union_type_string,
                    $context,
                    $source
                );
                $is_reference = $param_match[15] !== '';
                $is_variadic = $param_match[16] === '...';
                $default_str = $param_match[18];
                $has_default_value = $default_str !== '';
                if ($has_default_value) {
                    $default_value_repr = trim(explode('=', $default_str, 2)[1]);
                    if (strcasecmp($default_value_repr, 'null') === 0) {
                        $union_type = $union_type->nullableClone();
                    }
                }
                $var_name = $param_match[17];
                $result[] = new ClosureDeclarationParameter($union_type, $is_variadic, $is_reference, $has_default_value, $var_name);
            } else {
                // TODO: warn
                self::$unparsed_closure_param_count++;
            }
        }
        return $result;
    }

    /**
     * @var ?UnionType of [$this]
     */
    protected $singleton_union_type;

    /**
     * @var ?UnionType of [$this] with an identical real type set
     */
    protected $singleton_real_union_type;

    /**
     * @return UnionType
     * A UnionType representing this and only this type (from phpdoc or real types)
     * @see asRealUnionType() if you are certain this is the real type of the expression.
     * @suppress PhanAccessReadOnlyProperty
     */
    public function asPHPDocUnionType(): UnionType
    {
        // return new UnionType([$this]);
        // Memoize the set of types. The constructed UnionType object can be modified later, so it isn't memoized.
        return $this->singleton_union_type ?? ($this->singleton_union_type = new UnionType([$this], true, []));
    }

    /**
     * @return UnionType
     * A UnionType representing this and only this type
     * @suppress PhanAccessReadOnlyProperty
     */
    public function asRealUnionType(): UnionType
    {
        // return new UnionType([$this]);
        // Memoize the set of types. The constructed UnionType object can be modified later, so it isn't memoized.
        return $this->singleton_real_union_type ?? ($this->singleton_real_union_type = $this->computeRealUnionType());
    }

    private function computeRealUnionType(): UnionType
    {
        $type_set = [$this];
        return new UnionType($type_set, true, $type_set);
    }

    /**
     * @return FQSEN
     * A fully-qualified structural element name derived
     * from this type
     *
     * @see FullyQualifiedClassName::fromType() for a method that always returns FullyQualifiedClassName
     */
    public function asFQSEN(): FQSEN
    {
        // Note: some subclasses, such as CallableType, return different subtypes of FQSEN
        return FullyQualifiedClassName::fromType($this);
    }

    /**
     * Implementation of FullyQualifiedClassName::fromType(), memoized on $type for the current progress state.
     * (The preferred name used by asFQSENString() only differs in case, so it always maps to the same FQSEN)
     *
     * @throws FQSENException if $type->asFQSENString() is not a valid class name
     */
    final public static function fullyQualifiedClassNameFromType(Type $type): FullyQualifiedClassName
    {
        return $type->getMemoizedForCurrentState(__METHOD__)
            ?? ($type->memoized_data[__METHOD__] = FullyQualifiedClassName::fromFullyQualifiedString($type->asFQSENString()));
    }

    /**
     * @return string
     * The name associated with this type
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return string
     * The namespace associated with this type
     */
    public function getNamespace(): string
    {
        return $this->namespace;
    }

    /**
     * Is this nullable?
     *
     * E.g. returns true for `?array`, `null`, `mixed`, etc.
     */
    public function isNullable(): bool
    {
        return $this->is_nullable;
    }

    /**
     * Is this nullable in a way that Phan would emit warnings about nullable?
     *
     * E.g. returns true for `?array`, `null`, `?mixed` (but not `mixed`), etc.
     *
     * Currently, the only difference between this and isNullable() is for `?mixed` vs `mixed`
     */
    public function isNullableLabeled(): bool
    {
        return $this->is_nullable;
    }

    /**
     * Returns true if this has some possibly falsey values
     */
    public function isPossiblyFalsey(): bool
    {
        return $this->is_nullable;
    }

    /**
     * Returns true if this is guaranteed to be falsey
     */
    public function isAlwaysFalsey(): bool
    {
        return false;  // overridden in FalseType and NullType, as well as literal scalar types
    }

    /**
     * Returns true if this is possibly truthy.
     */
    public function isPossiblyTruthy(): bool
    {
        return true;  // overridden in various types. This base class (Type) is implicitly the type of an object, which is always truthy.
    }

    /**
     * Returns true if this is guaranteed to be truthy.
     *
     * Overridden in various types.
     *
     * This base class (Type) is type of an object with a known FQSEN,
     * which is always truthy.
     */
    public function isAlwaysTruthy(): bool
    {
        return !$this->is_nullable;
    }

    /**
     * Returns true for types such as `mixed`, `bool`, `false`
     */
    public function isPossiblyFalse(): bool
    {
        return false;
    }

    /**
     * Returns true for non-nullable `FalseType`
     */
    public function isAlwaysFalse(): bool
    {
        return false;  // overridden in FalseType
    }

    /**
     * Returns true if this could include the type `true`
     * (e.g. for `mixed`, `bool`, etc.)
     */
    public function isPossiblyTrue(): bool
    {
        return false;
    }

    /**
     * Returns true for non-nullable `TrueType`
     */
    public function isAlwaysTrue(): bool
    {
        return false;
    }

    /**
     * Returns true for FalseType, TrueType, and BoolType
     */
    public function isInBoolFamily(): bool
    {
        return false;
    }

    /**
     * Returns true if this type may satisfy `is_numeric()`
     */
    public function isPossiblyNumeric(): bool
    {
        return false;
    }

    /**
     * @param bool $is_nullable
     * Set to true if the type should be nullable, else pass
     * false
     *
     * @return Type
     * A new type that is a copy of this type but with the
     * given nullability value.
     */
    public function withIsNullable(bool $is_nullable): Type
    {
        if ($is_nullable === $this->is_nullable) {
            return $this;
        }
        return static::make(
            $this->namespace,
            $this->name,
            $this->template_parameter_type_list,
            $is_nullable,
            Type::FROM_TYPE
        );
    }

    /**
     * Returns this type with any falsey types (e.g. false, null, 0, '') removed.
     *
     * Overridden by BoolType, etc.
     * @see self::isAlwaysFalsey()
     */
    public function asNonFalseyType(): Type
    {
        // Overridden by BoolType subclass to return TrueType
        return $this->withIsNullable(false);
    }

    /**
     * Returns this type with any truthy types removed.
     *
     * Overridden by BoolType, etc.
     * @see self::isAlwaysTruthy()
     */
    public function asNonTruthyType(): Type
    {
        // Overridden by ScalarType, BoolType, etc.
        return NullType::instance(false);
    }

    /**
     * Returns this type with the type `false` removed.
     *
     * Overridden by BoolType, etc.
     * @see self::isAlwaysFalse()
     */
    public function asNonFalseType(): Type
    {
        return $this;
    }

    /**
     * Returns this type with the type `true` removed.
     *
     * Overridden by BoolType, etc.
     * @see self::isAlwaysTrue()
     */
    public function asNonTrueType(): Type
    {
        return $this;
    }

    /**
     * @return bool
     * True if this is a native type (like int, string, etc.)
     */
    public function isNativeType(): bool
    {
        return false;
    }

    /**
     * @return bool
     * True if this is a native type or an array of native types
     * (like int, string, bool[], etc.),
     */
    public static function isInternalTypeString(string $original_type_name, int $source): bool
    {
        $type_name = \str_replace('[]', '', strtolower($original_type_name));
        if ($source === Type::FROM_PHPDOC) {
            $type_name = self::canonicalNameFromName($type_name);  // Have to convert boolean[] to bool
        }
        if (!\array_key_exists($type_name, self::_internal_type_set)) {
            return $original_type_name === '$this';  // This is the only case-sensitive check.
        }
        // All values of $type_name exist as a valid phpdoc type, but some don't exist as real types.
        if ($source === Type::FROM_NODE && \array_key_exists($type_name, self::_soft_internal_type_set)) {
            return false;
        }
        return true;
    }

    /**
     * @return bool
     * True if this type is a type referencing the
     * class context in which it exists such as 'static'
     * or 'self'.
     */
    public function isSelfType(): bool
    {
        // TODO: Ensure that this is always a SelfType instance
        return $this->namespace === '\\' && self::isSelfTypeString($this->name);
    }

    /**
     * @return bool
     * True if this type is a type referencing the
     * class context 'static'.
     * Overridden in the subclass StaticType
     */
    public function isStaticType(): bool
    {
        return false;
    }

    /**
     * Returns true if this has any instance of `static` or `self`.
     * This is overridden in subclasses such as `SelfType` and `IterableType`
     * This includes the template arguments of this type: `Builder<static>` and `Builder<$this>`.
     */
    public function hasStaticOrSelfTypesRecursive(CodeBase $code_base): bool
    {
        foreach ($this->template_parameter_type_list as $union_type) {
            foreach ($union_type->getTypeSet() as $type) {
                if ($type->hasStaticOrSelfTypesRecursive($code_base)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param string $type_string
     * A string defining a type such as 'self' or 'int'.
     *
     * @return bool
     * True if the given type references the class context
     * in which it exists such as 'self' or 'parent'
     *
     * @phan-side-effect-free
     */
    public static function isSelfTypeString(
        string $type_string
    ): bool {
        // Note: While 'self' and 'parent' are case-insensitive, '$this' is case-sensitive
        // Not sure if that should extend to phpdoc.
        return \preg_match('/^\\\\?([sS][eE][lL][fF]|[pP][aA][rR][eE][nN][tT]|\$this)$/D', $type_string) > 0;
    }

    /**
     * @param string $type_string
     * A string defining a type such as 'static' or 'int'.
     *
     * @return bool
     * True if the given type references the class context
     * in which it exists is '$this' or 'static'
     *
     * @phan-side-effect-free
     */
    public static function isStaticTypeString(
        string $type_string
    ): bool {
        // Note: While 'self' and 'parent' are case-insensitive, '$this' is case-sensitive
        // Not sure if that should extend to phpdoc.
        return \preg_match('/^\\\\?([sS][tT][aA][tT][iI][cC]|\\$this)$/D', $type_string) > 0;
    }

    /**
     * @return bool
     * True if this type is scalar.
     */
    public function isScalar(): bool
    {
        return false;  // Overridden in subclass ScalarType
    }

    /**
     * @return bool
     * True if this type is a printable scalar.
     * @internal
     */
    public function isPrintableScalar(): bool
    {
        return false;  // Overridden in subclass ScalarType
    }

    /**
     * @return bool
     * True if this type is a valid operand for a bitwise operator ('|', '&', or '^').
     * @internal
     */
    public function isValidBitwiseOperand(): bool
    {
        return false;  // Overridden in subclasses
    }

    /**
     * @return bool
     * True if this type is a callable or a Closure.
     * @unused-param $code_base
     */
    public function isCallable(CodeBase $code_base): bool
    {
        if (static::class !== self::class) {
            // Overridden in other subclasses
            return false;
        }
        $fqsen = FullyQualifiedClassName::fromType($this);
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return false;
        }
        $class = $code_base->getClassByFQSEN($fqsen);
        return $class->hasMethodWithName($code_base, '__invoke', true);
    }

    /**
     * @return bool
     * True if this type is an object (or the phpdoc `object`)
     */
    public function isObject(): bool
    {
        return true;  // Overridden in various subclasses
    }

    /**
     * Returns this type (or a subtype) converted to a type of an expression satisfying is_object(expr)
     * Returns null if Phan cannot cast this type to an object type.
     */
    public function asObjectType(): ?Type
    {
        return $this->withIsNullable(false);
    }

    /**
     * @return bool
     * True if this type has an object with a known fqsen (and not the phpdoc `object` or a template)
     */
    public function isObjectWithKnownFQSEN(): bool
    {
        return true;  // Overridden in various subclasses
    }

    /**
     * @return bool
     * True if this type has an object with a known fqsen (and not the phpdoc `object` or a template)
     *
     * This differs from isObjectWithKnownFQSEN for intersection types.
     */
    public function hasObjectWithKnownFQSEN(): bool
    {
        return $this->isObjectWithKnownFQSEN();  // Overridden in IntersectionType
    }

    /**
     * @return bool
     * True if this type is possibly an object (or the phpdoc `object`)
     * This is the same as isObject(), except that it returns true for the exact class of IterableType.
     */
    public function isPossiblyObject(): bool
    {
        return true;  // Overridden in various subclasses
    }

    /**
     * Check if this type can possibly cast to the declared type, ignoring nullability of this type
     *
     * Precondition: This is either non-nullable or the type NullType/VoidType
     * @unused-param $context
     */
    public function canCastToDeclaredType(CodeBase $code_base, Context $context, Type $other): bool
    {
        if ($other->isPossiblyObject() && $this->canPossiblyCastToClass($code_base, $other->withIsNullable(false))) {
            return true;
        }
        return $this->canCastToType($other, $code_base);
    }
    /**
     * Check if there is any way this type or a subclass could cast to $other.
     * (does not check for mixed)
     */
    public function canPossiblyCastToClass(CodeBase $code_base, Type $other): bool
    {
        if (!$this->isPossiblyObject()) {
            return false;
        }
        if ($other instanceof IterableType && !$this->isPossiblyIterable($code_base)) {
            return false;
        }
        // Check if either side is something we don't know about, e.g. `object`, `iterable`, etc.
        if (!$this->isObjectWithKnownFQSEN()) {
            return true;
        }
        if (!$other->isObjectWithKnownFQSEN()) {
            return true;
        }

        if ($other->asExpandedTypes($code_base)->hasType($this) || $this->asExpandedTypes($code_base)->hasType($other)) {
            // This is a subtype of $other, or vice-versa
            return true;
        }
        $this_fqsen = FullyQualifiedClassName::fromType($this);
        if (!$code_base->hasClassWithFQSEN($this_fqsen)) {
            return true;
        }
        $this_class = $code_base->getClassByFQSEN($this_fqsen);

        $other_fqsen = FullyQualifiedClassName::fromType($other);
        if (!$code_base->hasClassWithFQSEN($other_fqsen)) {
            return true;
        }
        $other_class = $code_base->getClassByFQSEN($other_fqsen);

        if ($this_class->isFinal() || $other_class->isFinal()) {
            // If at least one class is final (and the other is a trait/interface), we already confirmed there's nothing in common.
            return false;
        }
        if (($this_class->isClass() || $this->isThrowableInterface()) &&
            ($other_class->isClass() || $other->isThrowableInterface())) {
            // So now we have two classes or interfaces that are only implemented by a sealed set of classes.
            // We already know that their expanded types don't overlap from checking asExpandedTypes, so there's no possible common subtype.
            return false;
        }

        return true;
    }

    /**
     * @return bool
     * True if this type is iterable. Checks ancestor types.
     * Called by UnionType->hasTraversable()
     */
    public function isIterable(CodeBase $code_base): bool
    {
        foreach ($this->asExpandedTypes($code_base)->getTypeSet() as $part) {
            if ($part->name === 'Traversable' && $part->namespace === '\\') {
                return true;
            }
        }
        return false;  // Overridden in subclass IterableType (with subclass ArrayType)
    }

    /**
     * @return bool
     * True if this type is possibly iterable. Checks ancestor types and checks for final types.
     * Called by UnionType->hasTraversable()
     */
    public function isPossiblyIterable(CodeBase $code_base): bool
    {
        if ($this->isIterable($code_base)) {
            return true;
        }
        if (!$this->isPossiblyObject()) {
            return false;
        }
        if (!$this->isObjectWithKnownFQSEN()) {
            return true;
        }
        $fqsen = FullyQualifiedClassName::fromType($this);
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return true;
        }
        $class = $code_base->getClassByFQSEN($fqsen);
        return !$class->isFinal();
    }

    /**
     * Convert this to a subtype that satisfies is_iterable(), or returns null
     * @see UnionType::iterableTypesStrictCast
     */
    public function asIterable(CodeBase $code_base): ?Type
    {
        if ($this->isIterable($code_base)) {
            return $this->withIsNullable(false);
        }
        return null;
    }

    /**
     * @return bool
     * True if this type is array-like (is of type array, is
     * a generic array, or implements ArrayAccess).
     */
    public function isArrayLike(CodeBase $code_base): bool
    {
        // includes both nullable and non-nullable ArrayAccess/array
        // (Overridden by ArrayType)
        return $this->isArrayAccess($code_base);
    }

    /**
     * @return bool
     * True if this is a generic type such as 'int[]' or 'string[]'.
     * Currently, this is the same as `$type instanceof GenericArrayInterface`
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isGenericArray(): bool
    {
        return false;  // Overridden in GenericArrayType and ArrayShapeType
    }

    /**
     * @return bool - Returns true if this is `\ArrayAccess` or a subtype (nullable or not)
     */
    public function isArrayAccess(CodeBase $code_base): bool
    {
        foreach ($this->asExpandedTypes($code_base)->getTypeSet() as $part) {
            if (strcasecmp($part->name, 'ArrayAccess') === 0 && $part->namespace === '\\') {
                return true;
            }
        }
        return false;  // Overridden in subclass IterableType (with subclass ArrayType)
    }

    /**
     * Returns true if is_countable() is satisfied for the non-null version of this type.
     * e.g. returns true for `?ArrayObject`, `int[]`, '\Countable', and `array`.
     * Returns false for `iterable`, `mixed`, `\BaseClass`, etc.
     */
    public function isCountable(CodeBase $code_base): bool
    {
        if (!$this->isObjectWithKnownFQSEN()) {
            return false;
        }
        foreach ($this->asExpandedTypes($code_base)->getTypeSet() as $type) {
            if ($type->name === 'Countable' && $type->namespace === '\\') {
                return true;
            }
        }
        return false;
    }

    /**
     * Is this an array or ArrayAccess, or a subtype of those?
     * E.g. returns true for `\ArrayObject`, `array<int,string>`, etc.
     */
    public function isArrayOrArrayAccessSubType(CodeBase $code_base): bool
    {
        return $this->isArrayAccess($code_base);
    }

    /**
     * @return bool - Returns true if this is \Traversable (nullable or not)
     */
    public function isTraversable(CodeBase $code_base): bool
    {
        foreach ($this->asExpandedTypes($code_base)->getTypeSet() as $type) {
            if ($type->name === 'Traversable' && $type->namespace === '\\') {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool - Returns true if this is \Generator (nullable or not)
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isGenerator(): bool
    {
        return (\strcasecmp($this->getName(), 'Generator') === 0
            && $this->getNamespace() === '\\');
    }

    /**
     * @param string $type_name
     * A non-namespaced type name like 'int[]'
     *
     * @return bool
     * True if this is a generic type such as 'int[]' or
     * 'string[]'.
     */
    private static function isGenericArrayString(string $type_name): bool
    {
        if (\strrpos($type_name, '[]') !== false) {
            return $type_name !== '[]';
        }
        return false;
    }

    /**
     * @return ?UnionType returns the iterable key's union type, if this is a subtype of iterable. null otherwise.
     */
    public function iterableKeyUnionType(CodeBase $code_base): ?UnionType
    {
        if ($this->namespace === '\\') {
            // This is in the global namespace
            $name = strtolower($this->name);
            if ($name === 'traversable' || $name === 'iterator') {
                return $this->keyTypeOfTraversable();
            }
            // TODO: Abstract this out for all internal classes
            if ($name === 'generator') {
                return $this->keyTypeOfGenerator();
            }
            // TODO: If this is a subclass of iterator, look up the signature of MyClass->key()
        }
        if (!$this->isObjectWithKnownFQSEN()) {
            // e.g. `value-of<T>`
            return null;
        }

        $fqsen = FullyQualifiedClassName::fromType($this);
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        $method_result = $this->iterableKeyUnionTypeFromMethods($code_base, $fqsen);
        $traversable_type = $this->getInstantiatedTraversableAncestorType($code_base, $fqsen);
        if ($traversable_type) {
            $result = $traversable_type->keyTypeOfTraversable();
            // (If this is mixed, e.g. for a parent class without template parameter types, the methods of the class are used)
            if ($result && !$result->isEmpty() && !$result->hasMixedOrNonEmptyMixedType()) {
                return self::moreSpecificIterableType($code_base, $result, $method_result);
            }
        }
        return $method_result;
    }

    /**
     * @return ?UnionType the type of the keys of this type from the methods of its class (`getIterator()`, `key()`)
     */
    private function iterableKeyUnionTypeFromMethods(CodeBase $code_base, FullyQualifiedClassName $fqsen): ?UnionType
    {
        static $iterator_fqsen;
        static $iterator_aggregate_fqsen;
        static $traversable_fqsen;
        if ($iterator_fqsen === null) {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $iterator_fqsen = Type::fromFullyQualifiedString('\Iterator');
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $iterator_aggregate_fqsen = Type::fromFullyQualifiedString('\IteratorAggregate');
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $traversable_fqsen = Type::fromFullyQualifiedString('\Traversable');
        }
        $expanded_types = $this->asExpandedTypes($code_base);
        if (!$expanded_types->hasTypeWithFQSEN($traversable_fqsen)) {
            // foreach over an object that is not a Traversable gives the names of its accessible properties.
            // Unless the class is final, the object can be of a subclass that is a Traversable with keys of any type.
            $string_type = StringType::instance(false);
            return $code_base->getClassByFQSEN($fqsen)->isFinal() ? $string_type->asRealUnionType() : $string_type->asPHPDocUnionType();
        }
        $iterator_type = $this;
        $is_real_iterator_type = true;
        // Given an IteratorAggregate implementation with getIterator, determine the class of the Iterator if possible.
        if ($expanded_types->hasTypeWithFQSEN($iterator_aggregate_fqsen)) {
            $class = $code_base->getClassByFQSEN($fqsen);
            if (!$class->hasMethodWithName($code_base, 'getIterator', true)) {
                // Should be impossible
                return null;
            }
            // Find the class of the iterator
            $method = $class->getMethodByName($code_base, 'getIterator');
            $method_type = $method->getUnionType();
            if ($method_type->hasTemplateTypeRecursive()) {
                $method_type = $method_type->withTemplateParameterTypeMap(
                    $iterator_type->getTemplateParameterTypeMap($code_base)
                );
            }
            $new_expanded_types = null;
            // TODO: Support getIterator returning a union type with more than one type.
            // Be sure to keep guarding against infinite recursion, e.g. analyzing getIterator returning another IteratorAggregate or subclass.
            foreach ($method_type->getTypeSet() as $iterator_type) {
                if ($iterator_type->isObjectWithKnownFQSEN()) {
                    $new_fqsen = FullyQualifiedClassName::fromType($iterator_type);
                    if (!$code_base->hasClassWithFQSEN($new_fqsen)) {
                        continue;
                    }
                    $new_expanded_types = $iterator_type->asExpandedTypes($code_base);
                    $fqsen = $new_fqsen;
                    break;
                }
            }
            if (!$new_expanded_types || !$iterator_type) {
                return null;
            }
            // The class of the iterator may come from the phpdoc return type of getIterator() only
            // (e.g. `@return MyIterator` on `getIterator(): \Traversable` or on `getIterator(): MyIterator|\ArrayIterator`):
            // the real types of its methods are then not real here.
            $real_method_type = $method_type->getRealUnionType();
            $is_real_iterator_type = $real_method_type->typeCount() === 1 && $real_method_type->hasTypeWithFQSEN($iterator_type);
            if ($iterator_type->getNamespace() === '\\') {
                $inner_name = strtolower($iterator_type->getName());
                if ($inner_name === 'traversable' || $inner_name === 'iterator') {
                    return $iterator_type->keyTypeOfTraversable();
                }
                // TODO: Abstract this out for all internal classes
                if ($inner_name === 'generator') {
                    return $iterator_type->keyTypeOfGenerator();
                }
            }
            $expanded_types = $new_expanded_types;
        }
        // Given an Iterator, return the type of the key
        if ($expanded_types->hasTypeWithFQSEN($iterator_fqsen)) {
            $class = $code_base->getClassByFQSEN($fqsen);
            if (!$class->hasMethodWithName($code_base, 'key', true)) {
                // Should be impossible
                return null;
            }
            $method = $class->getMethodByName($code_base, 'key');
            $result = $method->getUnionType();
            if (!$is_real_iterator_type) {
                $result = $result->eraseRealTypeSet();
            }
            if ($result->hasTemplateTypeRecursive()) {
                $result = $result->withTemplateParameterTypeMap(
                    $iterator_type->getTemplateParameterTypeMap($code_base)
                );
            }
            $template_key_type = $iterator_type->keyTypeOfTraversable();
            if ($template_key_type instanceof UnionType && !$template_key_type->isEmpty()) {
                // Don't call asRealUnionType() - preserve template types with their constraints
                return $template_key_type;
            }
            if ($class->isPHPInternal() && $result->containsNullable() && !$result->hasMixedOrNonEmptyMixedType()) {
                // The key() of an internal iterator such as ArrayIterator (`int|string|null`) is null only when the iterator
                // is not valid(), which is never the case for the keys of an iteration.
                // (Not for a key() declared as mixed: an IteratorIterator has the keys of the iterator that it wraps,
                // and a generator may yield a null key.)
                $non_null_result = $result->nonNullableClone();
                if (!$non_null_result->isEmpty()) {
                    return $non_null_result;
                }
            }
            return $result;
        }
        // A Traversable that is neither an Iterator nor an IteratorAggregate (e.g. an interface that extends only Traversable)
        return null;
    }

    /**
     * @return ?UnionType returns the iterable value's union type if this is a subtype of iterable, null otherwise.
     *
     * This is overridden by the array subclasses
     */
    public function iterableValueUnionType(CodeBase $code_base): ?UnionType
    {
        if ($this->namespace === '\\') {
            // This is in the global namespace
            $name = strtolower($this->getName());
            if ($name === 'traversable' || $name === 'iterator') {
                return $this->valueTypeOfTraversable();
            }
            // TODO: Abstract this out for all internal classes
            if ($name === 'generator') {
                return $this->valueTypeOfGenerator();
            }
            // TODO: If this is a subclass of iterator, look up the signature of MyClass->current()
        }
        if (!$this->isObjectWithKnownFQSEN()) {
            // e.g. `value-of<T>`
            return null;
        }
        $fqsen = FullyQualifiedClassName::fromType($this);
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        $method_result = $this->iterableValueUnionTypeFromMethods($code_base, $fqsen);
        $traversable_type = $this->getInstantiatedTraversableAncestorType($code_base, $fqsen);
        if ($traversable_type) {
            $result = $traversable_type->valueTypeOfTraversable();
            // (If this is mixed, e.g. for a parent class without template parameter types, the methods of the class are used)
            if ($result && !$result->isEmpty() && !$result->hasMixedOrNonEmptyMixedType()) {
                return self::moreSpecificIterableType($code_base, $result, $method_result);
            }
        }
        return $method_result;
    }

    /**
     * @return ?UnionType the type of the values of this type from the methods of its class (`getIterator()`, `current()`)
     */
    private function iterableValueUnionTypeFromMethods(CodeBase $code_base, FullyQualifiedClassName $fqsen): ?UnionType
    {
        static $iterator_fqsen;
        static $iterator_aggregate_fqsen;
        if ($iterator_fqsen === null) {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $iterator_fqsen = Type::fromFullyQualifiedString('\Iterator');
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $iterator_aggregate_fqsen = Type::fromFullyQualifiedString('\IteratorAggregate');
        }
        $expanded_types = $this->asExpandedTypes($code_base);
        $iterator_type = $this;
        $is_real_iterator_type = true;
        // Given an IteratorAggregate implementation with getIterator, determine the class of the Iterator if possible.
        if ($expanded_types->hasTypeWithFQSEN($iterator_aggregate_fqsen)) {
            $class = $code_base->getClassByFQSEN($fqsen);
            if (!$class->hasMethodWithName($code_base, 'getIterator', true)) {
                // Should be impossible
                return null;
            }
            // Find the class of the iterator
            $method = $class->getMethodByName($code_base, 'getIterator');
            $method_type = $method->getUnionType();
            if ($method_type->hasTemplateTypeRecursive()) {
                $method_type = $method_type->withTemplateParameterTypeMap(
                    $iterator_type->getTemplateParameterTypeMap($code_base)
                );
            }
            $new_expanded_types = null;
            // TODO: Support getIterator returning a union type with more than one type.
            // Be sure to keep guarding against infinite recursion, e.g. analyzing getIterator returning another IteratorAggregate or subclass.
            foreach ($method_type->getTypeSet() as $iterator_type) {
                if ($iterator_type->isObjectWithKnownFQSEN()) {
                    $new_fqsen = FullyQualifiedClassName::fromType($iterator_type);
                    if (!$code_base->hasClassWithFQSEN($new_fqsen)) {
                        continue;
                    }
                    $new_expanded_types = $iterator_type->asExpandedTypes($code_base);
                    $fqsen = $new_fqsen;
                    break;
                }
            }
            if (!$new_expanded_types || !$iterator_type) {
                return null;
            }
            // The class of the iterator may come from the phpdoc return type of getIterator() only
            // (e.g. `@return MyIterator` on `getIterator(): \Traversable` or on `getIterator(): MyIterator|\ArrayIterator`):
            // the real types of its methods are then not real here.
            $real_method_type = $method_type->getRealUnionType();
            $is_real_iterator_type = $real_method_type->typeCount() === 1 && $real_method_type->hasTypeWithFQSEN($iterator_type);
            if ($iterator_type->getNamespace() === '\\') {
                $inner_name = strtolower($iterator_type->getName());
                if ($inner_name === 'traversable' || $inner_name === 'iterator') {
                    return $iterator_type->valueTypeOfTraversable();
                }
                // TODO: Abstract this out for all internal classes
                if ($inner_name === 'generator') {
                    return $iterator_type->valueTypeOfGenerator();
                }
            }
            $expanded_types = $new_expanded_types;
        }
        // Given an Iterator, return the type of the value (from ->current())
        if ($expanded_types->hasTypeWithFQSEN($iterator_fqsen)) {
            $class = $code_base->getClassByFQSEN($fqsen);

            // First, try to get the value type from the @implements Iterator<TKey, TValue> annotation
            // This is more accurate than using valueTypeOfTraversable() which assumes positional mapping
            $iterator_interface_fqsen = FullyQualifiedClassName::fromType($iterator_fqsen);
            $iterator_interface_type_option = $class->getInterfaceType($iterator_interface_fqsen);
            if ($iterator_interface_type_option->isDefined()) {
                $iterator_interface_type = $iterator_interface_type_option->get();
                // Get the template parameters from the @implements annotation
                // e.g., for @implements Iterator<int, TObject>, get [int, TObject]
                $interface_template_params = $iterator_interface_type->getTemplateParameterTypeList();
                if (count($interface_template_params) >= 2) {
                    // The second parameter (index 1) is the value type
                    $value_type = $interface_template_params[1];

                    // If it contains template types (like TObject), resolve them to concrete types
                    if ($value_type->hasTemplateTypeRecursive()) {
                        $value_type = $value_type->withTemplateParameterTypeMap(
                            $iterator_type->getTemplateParameterTypeMap($code_base)
                        );
                    }

                    return $is_real_iterator_type ? $value_type->asRealUnionType() : $value_type->eraseRealTypeSet();
                }
            }

            // Fallback to the old method if @implements annotation isn't available
            if (!$class->hasMethodWithName($code_base, 'current', true)) {
                // Should be impossible
                return null;
            }
            $method = $class->getMethodByName($code_base, 'current');
            $result = $method->getUnionType();
            if (!$is_real_iterator_type) {
                $result = $result->eraseRealTypeSet();
            }
            if ($result->hasStaticType()) {
                // e.g. SimpleXMLElement::current() returns an instance of the class of the iterated object.
                $result = $result->withStaticResolvedTo($iterator_type->withIsNullable(false));
            }
            if ($result->hasTemplateTypeRecursive()) {
                $result = $result->withTemplateParameterTypeMap(
                    $iterator_type->getTemplateParameterTypeMap($code_base)
                );
            }
            $template_value_type = $iterator_type->valueTypeOfTraversable();
            if ($template_value_type instanceof UnionType && !$template_value_type->isEmpty()) {
                // Don't call asRealUnionType() - preserve template types with their constraints
                // This allows T (with constraint "of object") to remain as T instead of becoming mixed
                return $template_value_type;
            }
            return $result;
        }
        return null;
    }

    /**
     * Returns the type of the keys or values from the `(at)extends` and `(at)implements` annotations of the ancestors ($annotation_type),
     * unless the methods of the class declare a more specific one ($method_type), e.g. `current(): Dog` in a subclass of a class
     * with `(at)implements Iterator<int, Animal>`.
     */
    private static function moreSpecificIterableType(CodeBase $code_base, UnionType $annotation_type, ?UnionType $method_type): UnionType
    {
        if ($method_type && !$method_type->isEmpty() && !$method_type->hasMixedOrNonEmptyMixedType() && !$method_type->hasTemplateTypeRecursive() &&
            $method_type->isStrictSubtypeOf($code_base, $annotation_type)) {
            return $method_type;
        }
        return $annotation_type;
    }

    /**
     * Returns the type `\Iterator<K, V>`, `\IteratorAggregate<K, V>` or `\Traversable<K, V>` that the class of this type
     * inherits through the `(at)extends` and `(at)implements` annotations of its ancestors
     * (e.g. `(at)extends ArrayCollection<string, Item>` on this class, `(at)implements Collection<TKey, T>` on ArrayCollection
     * and `(at)extends IteratorAggregate<TKey, T>` on Collection), with the template types of this type mapped.
     * Returns null if no such ancestor with template parameter types is found,
     * or if the class itself implements `\Iterator` or `\IteratorAggregate` with template parameter types (that is checked elsewhere).
     * (An interface with `(at)extends Traversable<K, V>` has no methods that give the types)
     */
    private function getInstantiatedTraversableAncestorType(CodeBase $code_base, FullyQualifiedClassName $fqsen): ?Type
    {
        static $ancestor_fqsens = null;
        // @phan-suppress-next-line PhanThrowTypeAbsentForCall
        $ancestor_fqsens ??= \array_map(static fn(string $name): FullyQualifiedClassName => FullyQualifiedClassName::fromFullyQualifiedString($name), ['\Iterator', '\IteratorAggregate', '\Traversable']);
        $class = $code_base->getClassByFQSEN($fqsen);
        if ($class->isPHPInternal()) {
            return null;
        }
        // The template types of a generic class without template parameter types (`ArrayCollection`) are mixed
        $template_parameter_type_map = $class->getTemplateTypeMap() ? $this->getTemplateParameterTypeMap($code_base) : [];
        foreach ($ancestor_fqsens as $ancestor_fqsen) {
            $visited = [];
            $ancestor_type = $class->getInstantiatedAncestorType($code_base, $ancestor_fqsen, $template_parameter_type_map, $visited, true);
            // (`Traversable<V>` gives the value type only)
            $count = $ancestor_type ? \count($ancestor_type->template_parameter_type_list) : 0;
            if ($ancestor_type && ($count === 2 || $count === 1)) {
                return $ancestor_type;
            }
        }
        return null;
    }

    // TODO: Use a template-based abstraction so that this boilerplate can be removed
    private function keyTypeOfTraversable(): ?UnionType
    {
        $template_type_list = $this->template_parameter_type_list;
        if (count($template_type_list) === 2) {
            return $template_type_list[0];
        }
        return null;
    }

    private function valueTypeOfTraversable(): ?UnionType
    {
        $template_type_list = $this->template_parameter_type_list;
        $count = count($template_type_list);
        if ($count >= 1 && $count <= 2) {
            return $template_type_list[$count - 1];
        }
        return null;
    }


    private function keyTypeOfGenerator(): ?UnionType
    {
        $template_type_list = $this->template_parameter_type_list;
        if (count($template_type_list) >= 2 && count($template_type_list) <= 4) {
            return $template_type_list[0];
        }
        return null;
    }

    private function valueTypeOfGenerator(): ?UnionType
    {
        $template_type_list = $this->template_parameter_type_list;
        if (count($template_type_list) >= 2 && count($template_type_list) <= 4) {
            return $template_type_list[1];
        } elseif (count($template_type_list) === 1) {
            return $template_type_list[0];
        }
        return null;
    }

    /**
     * @param int $key_type
     * Corresponds to the type of the array keys. Set this to a GenericArrayType::KEY_* constant.
     *
     * @return Type
     * Get a new type which is the generic array version of
     * this type. For instance, 'int' will produce 'int[]'.
     *
     * As a special case to reduce false positives, 'array' (with no known types) will produce 'array'
     *
     * Overridden in subclasses
     */
    public function asGenericArrayType(int $key_type): Type
    {
        return GenericArrayType::fromElementType($this, false, $key_type);
    }

    /**
     * @return bool
     * True if this type has any template parameter types
     * @suppress PhanUnreferencedPublicMethod potentially used in the future
     *           TODO: Would need to override this in ArrayShapeType, GenericArrayType
     */
    public function hasTemplateParameterTypes(): bool
    {
        return count($this->template_parameter_type_list) > 0;
    }

    /**
     * @return list<UnionType>
     * The set of types filling in template parameter types defined
     * on the class specified by this type.
     */
    public function getTemplateParameterTypeList(): array
    {
        return $this->template_parameter_type_list;
    }

    /**
     * @param CodeBase $code_base
     * The code base to look up classes against
     *
     * @param bool $omit_missing
     * If the type is missing some type parameters expected by the class,
     * omit them in the result instead of returning the mixed type.
     *
     * @return array<string,UnionType>
     * A map from template type identifier to a concrete type
     */
    public function getTemplateParameterTypeMap(CodeBase $code_base, bool $omit_missing = false): array
    {
        $key = __METHOD__ . ($omit_missing ? '!' : '');
        return $this->getMemoizedForCurrentState($key) ?? ($this->memoized_data[$key] = $this->computeTemplateParameterTypeMap($code_base, $omit_missing));
    }

    /**
     * Like getTemplateParameterTypeMap(), but a template type without a template argument and without a default is
     * its bound (`(at)template T of Model`) instead of `mixed`, if the bound does not refer to template types.
     * (For the types that a class without template arguments for its parent inherits from it.)
     *
     * @return array<string,UnionType>
     */
    public function getTemplateParameterTypeMapWithBounds(CodeBase $code_base): array
    {
        $map = $this->getTemplateParameterTypeMap($code_base);
        if (!$map) {
            return $map;
        }
        $count = \count($this->template_parameter_type_list);
        if ($count >= \count($map)) {
            return $map;
        }
        $class = $code_base->getClassByFQSEN(FullyQualifiedClassName::fromType($this));
        $template_type_map = $class->getTemplateTypeMap();
        $default_map = $class->getTemplateTypeDefaultMap();
        $i = 0;
        foreach ($template_type_map as $identifier => $template_type) {
            if ($i++ < $count || isset($default_map[$identifier]) || !isset($map[$identifier])) {
                continue;
            }
            $bound = $template_type->getBoundUnionType();
            if ($bound && !$bound->isEmpty() && !$bound->hasTemplateTypeRecursive()) {
                $map[$identifier] = $bound;
            }
        }
        return $map;
    }

    /**
     * @return array<string,UnionType>
     * A map from template type identifier to a concrete type (see getTemplateParameterTypeMap())
     */
    private function computeTemplateParameterTypeMap(CodeBase $code_base, bool $omit_missing): array
    {
        if (!$this->isObjectWithKnownFQSEN()) {
            return [];
        }
        $fqsen = FullyQualifiedClassName::fromType($this);

        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return [];
        }

        $class = $code_base->getClassByFQSEN($fqsen);

        $template_parameter_type_list =
            $this->template_parameter_type_list;

        $map = [];
        $template_type_default_map = $class->getTemplateTypeDefaultMap();
        foreach (\array_keys($class->getTemplateTypeMap()) as $i => $identifier) {
            if (isset($template_parameter_type_list[$i])) {
                $map[$identifier] = $template_parameter_type_list[$i];
            } elseif (!$omit_missing && isset($template_type_default_map[$identifier])) {
                // `(at)template T of Base = Impl`: the default may refer to the template types before it (`(at)template TValue = TKey`)
                // (Not when omitting the missing template types: those are not known yet, e.g. for `new Foo(...)`, which infers them)
                $default = $template_type_default_map[$identifier];
                // (A template type before it without a type leaves it without a type: `(at)template U = T|string`)
                $map[$identifier] = $map && $default->hasTemplateTypeRecursive() ? $default->withTemplateParameterTypeMapKeepingUnknownMembers($map) : $default;
            } elseif (!$omit_missing) {
                $map[$identifier] = MixedType::instance(false)->asPHPDocUnionType();
            }
        }

        return $map;
    }

    /**
     * Expands class types to all inherited classes, returning a superset of this type.
     * This method is usually used when deciding whether a type can cast to another type.
     *
     * The exact rules are somewhat idiosyncratic. For example:
     *
     * - Native types are not expanded.
     * - Classes are expanded to a list of their ancestors, interfaces and traits,
     *   and may additionally gain the `string` or `iterable` native types:
     *     - `Foo` → `Foo`
     *     - `None` → `None|Option`
     *     - `Some` → `Some|Option`
     *     - `MyException` → `MyException|Exception|Stringable|Throwable|string`
     *     - `ArrayIterator` → `ArrayAccess|ArrayIterator|Countable|Iterator|SeekableIterator|Serializable|Traversable|iterable`
     * - Generic arrays and iterables are expanded based on their element types (but do not gain
     *   the non-generic `array` type, and the element key types are not handled) [see GenericArrayType]
     *     - `Foo[]` → `Foo[]`
     *     - `Some[]` → `Some[]|Option[]`
     * - Generic classes are expanded based on their own types (and not element types).
     *   When $preserving_template is false, they also gain a non-generic version of each type.
     *     - `Option<Foo>` → `Option|Option<Foo>`              [when $preserving_template = false]
     *     - `Option<Foo>` → `Option<Foo>`                     [when $preserving_template = true]
     *     - `Some<int>` → `Some|Some<int>|Option|Option<int>` [when $preserving_template = false]
     *     - `Some<int>` → `Some<int>|Option<int>`             [when $preserving_template = true]
     *     - `None` → `None|Option|Option<never>`              [when $preserving_template = false]
     *     - `None` → `None|Option<never>`                     [when $preserving_template = true]
     * - Other types have weird custom rules. Don't say we didn't warn you.
     *
     * The returned type set is internally ordered so that child types appear before parent types,
     * and (when $preserving_template is false) non-generic types appear before generic types,
     * to give more intuitive results when iterating over it and using the first type that matches.
     *
     * @param CodeBase $code_base
     * The code base to use in order to find super classes, etc.
     *
     * @param int $recursion_depth
     * This thing has a tendency to run-away on me. This tracks
     * how bad I messed up by seeing how far the expanded types
     * go
     *
     * @param bool $preserving_template
     * If false (this is the default), for any generic class type, also add a non-generic version
     * of it (similar to `$union_type->withUnionType($union_type->eraseTemplatesRecursive())`).
     * This is useful because some parts of Phan don't know what to do with generic types.
     * If true, do not do that.
     *
     * @return UnionType
     *
     * TODO: Add equivalent to preserve the real type
     */
    public function asExpandedTypes(
        CodeBase $code_base,
        int $recursion_depth = 0,
        bool $preserving_template = false
    ): UnionType {
        if (($this->memoized_data['current_progress_state'] ?? null) === self::$current_progress_state) {
            $memoized = $this->memoized_data[$preserving_template ? 'expanded_types_preserving_template' : 'expanded_types'] ?? null;
            if (\is_object($memoized)) {
                return $memoized;
            }
        } else {
            $this->memoized_data = ['current_progress_state' => self::$current_progress_state];
        }

        // We're going to assume that if the type hierarchy
        // is taller than some value we probably messed up
        // and should bail out.
        if ($recursion_depth >= 24) {
            throw new RecursionDepthException("Recursion has gotten out of hand: " . Frame::getExpandedTypesDetails());
        }

        // Guard against recursion such as `class X extends Y{} class Y extends X{}`.
        $this->memoized_data['expanded_types_preserving_template'] = $this->asPHPDocUnionType();
        $this->memoized_data['expanded_types'] = $this->asPHPDocUnionType();

        $this->memoized_data['expanded_types_preserving_template'] =
            $this->computeExpandedTypesPreservingTemplate($code_base, $recursion_depth);
        $this->memoized_data['expanded_types'] = $this->memoized_data['expanded_types_preserving_template']
            ->asMappedListUnionType(/** @return list<Type> */ static function (Type $t): array {
                return [$t->eraseTemplatesRecursive(), $t];
            });

        return $this->memoized_data[$preserving_template ? 'expanded_types_preserving_template' : 'expanded_types'];
    }

    /**
     * See `asExpandedTypes(..., preserving_template: true)`.
     */
    public function asExpandedTypesPreservingTemplate(
        CodeBase $code_base,
        int $recursion_depth = 0
    ): UnionType {
        return $this->asExpandedTypes($code_base, $recursion_depth, true);
    }

    protected function computeExpandedTypesPreservingTemplate(CodeBase $code_base, int $recursion_depth): UnionType
    {
        $union_type_builder = new UnionTypeBuilder();

        // Walk up the class tree, adding every parent (and interface / trait)
        // with the same template parameters (mapped in case their number or order changes).

        $class_fqsen = $this->asFQSEN();
        if (!($class_fqsen instanceof FullyQualifiedClassName)) {
            return $this->asPHPDocUnionType();
        }
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return $this->asPHPDocUnionType();
        }
        $clazz = $code_base->getClassByFQSEN($class_fqsen);

        // This class (after alias was resolved)
        $union_type_builder->addType(
            self::fromType($clazz->getFQSEN()->asType(), $this->template_parameter_type_list)
        );

        // Parent class
        $parent_type = $clazz->getParentTypeOption();
        if ($parent_type->isDefined()) {
            $union_type_builder->addUnionType(
                $parent_type->get()->withTemplateParameterTypeMap($this->getTemplateParameterTypeMap($code_base))
                    ->asExpandedTypesPreservingTemplate($code_base, $recursion_depth + 1)
            );
        }

        // Interfaces and traits
        $additional_union_type = $clazz->getAdditionalTypes();
        if ($additional_union_type !== null) {
            foreach ($additional_union_type->getTypeSet() as $extra_type) {
                $union_type_builder->addUnionType(
                    $extra_type->withTemplateParameterTypeMap($this->getTemplateParameterTypeMap($code_base))
                        ->asExpandedTypesPreservingTemplate($code_base, $recursion_depth + 1)
                );
            }
        }

        // The classes and interfaces of the (at)require-extends and (at)require-implements of a trait:
        // only their subclasses can use the trait, so $this, self and static in the trait are instances of them.
        // (ClassInheritanceAnalyzer checks that the classes using the trait really are, without these types)
        if ($clazz->isTrait()) {
            foreach ([...$clazz->getRequiredExtendsFQSENList(), ...$clazz->getRequiredImplementsFQSENList()] as $required_fqsen) {
                $union_type_builder->addUnionType(
                    $required_fqsen->asType()->asExpandedTypesPreservingTemplate($code_base, $recursion_depth + 1)
                );
            }
        }

        // Class aliases
        // (If enable_class_alias_support is false, this will do nothing)
        $fqsen_aliases = $code_base->getClassAliasesByFQSEN($clazz->getFQSEN());
        foreach ($fqsen_aliases as $alias_fqsen_record) {
            $alias_fqsen = $alias_fqsen_record->alias_fqsen;
            $union_type_builder->addType(
                self::fromType($alias_fqsen->asType(), $this->template_parameter_type_list)
            );
        }

        return $union_type_builder->getPHPDocUnionType()->withIsNullable($this->is_nullable);
    }

    /**
     * @param Type[] $target_type_set 1 or more types
     * @return bool
     * True if this Type can be cast to the given Type cleanly.
     * This is overridden by ArrayShapeType to allow array{a:string,b:stdClass} to cast to string[]|stdClass[]
     */
    public function canCastToAnyTypeInSet(array $target_type_set, CodeBase $code_base): bool
    {
        foreach ($target_type_set as $target_type) {
            if ($this->canCastToType($target_type, $code_base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Type[] $target_type_set 1 or more types
     * @return bool
     * True if this Type can be cast to the given Type cleanly, ignoring permissive config settings.
     * This is overridden by ArrayShapeType to allow array{a:string,b:stdClass} to cast to string[]|stdClass[]
     */
    public function canCastToAnyTypeInSetWithoutConfig(array $target_type_set, CodeBase $code_base): bool
    {
        foreach ($target_type_set as $target_type) {
            if ($this->canCastToTypeWithoutConfig($target_type, $code_base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Type[] $target_type_set 1 or more types
     * @param CodeBase $code_base
     * @return bool
     * True if this Type can be cast to the given set of types cleanly.
     * This is overridden by ArrayShapeType to allow array{a:string,b:stdClass} to cast to string[]|stdClass[]
     */
    public function isSubtypeOfAnyTypeInSet(array $target_type_set, CodeBase $code_base): bool
    {
        foreach ($target_type_set as $target_type) {
            if ($this->isSubtypeOf($target_type, $code_base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool
     * True if this Type can be cast to the given Type
     * cleanly (accounting for templates)
     */
    public function canCastToType(Type $type, CodeBase $code_base): bool
    {
        // Check to see if we have an exact object match
        if ($this === $type) {
            return true;
        }
        if (in_array($type, $this->asExpandedTypes($code_base)->getTypeSet(), true)) {
            return true;
        }

        if ($type instanceof MixedType) {
            // This is not NullType; it has to be truthy to cast to non-empty-mixed.
            return \get_class($type) !== NonEmptyMixedType::class || $this->isPossiblyTruthy();
        }

        // A nullable type cannot cast to a non-nullable type
        if ($this->is_nullable && !$type->is_nullable) {
            // If this is nullable, but that isn't, and we've
            // configured nulls to cast as anything (or as arrays), ignore
            // the nullable part.
            if (Config::get_null_casts_as_any_type()) {
                return $this->withIsNullable(false)->canCastToType($type, $code_base);
            } elseif (Config::get_null_casts_as_array() && $type->isArrayLike($code_base)) {
                return $this->withIsNullable(false)->canCastToType($type, $code_base);
            } else {
                return false;
            }
        }

        // Get a non-null version of the type we're comparing
        // against.
        if ($type->is_nullable) {
            $type = $type->withIsNullable(false);

            // Check one more time to see if the types are equal
            if ($this === $type) {
                return true;
            }
        }

        // Test to see if we can cast to the non-nullable version
        // of the target type.
        return $this->canCastToNonNullableTypeHandlingTemplates($type, $code_base);
    }

    /**
     * @return bool
     * True if this Type can be cast to the given Type
     * cleanly without config settings.
     *
     * Overrides handle MixedType and subclasses
     */
    public function canCastToTypeWithoutConfig(Type $type, CodeBase $code_base): bool
    {
        // Check to see if we have an exact object match
        if ($this === $type) {
            return true;
        }
        if (in_array($type, $this->asExpandedTypes($code_base)->getTypeSet(), true)) {
            return true;
        }

        if ($type instanceof MixedType) {
            if ($type instanceof NonEmptyMixedType) {
                return $this->isPossiblyTruthy();
            } elseif ($type instanceof NonNullMixedType) {
                return !$this->isNullable();
            }
            return true;
        }

        if ($this->is_nullable) {
            // A nullable type cannot cast to a non-nullable type.
            if (!$type->isNullable()) {
                return false;
            }
        }

        // Get a non-null version of the type we're comparing
        // against.
        if ($type->is_nullable) {
            $type = $type->withIsNullable(false);

            // Check one more time to see if the types are equal
            if ($this === $type) {
                return true;
            }
        }

        // Test to see if we can cast to the non-nullable version
        // of the target type.
        return $this->canCastToNonNullableTypeWithoutConfig($type, $code_base);
    }

    /**
     * @param Type $type
     * A Type which is not nullable. This constraint is not
     * enforced, so be careful.
     *
     * @return bool
     * True if this not nullable Type can be cast to the given Type
     * cleanly
     */
    protected function canCastToNonNullableType(Type $type, CodeBase $code_base): bool
    {
        if ($type instanceof IntersectionType) {
            // The caller already checked nullability. Compare the non-null source with each part (?Book can cast to ?(Model&Ownable)).
            $source = $this->withIsNullable(false);
            return self::matchesAllOtherTypeParts(static function (Type $part) use ($source, $code_base): bool {
                return $source->canCastToNonNullableType($part, $code_base);
            }, $type);
        }
        // can't cast native types (includes iterable or array) to object. ObjectType overrides this function.
        if ($type instanceof ObjectType) {
            if (!$this->isPossiblyObject()) {
                return false;
            }
            if ($type instanceof CallableObjectType) {
                return $this->isCallable($code_base);
            }

            return true;
        }
        if (in_array($type, $this->asExpandedTypes($code_base)->getTypeSet(), true)) {
            return true;
        }

        if ($type instanceof FunctionLikeDeclarationType && static::class === Type::class) {
            $function = $this->asFunctionInterfaceOrNull($code_base, new Context(), false);
            if (!$function) {
                return false;
            }
            return $function->asFunctionLikeDeclarationType()->canCastToType($type, $code_base);
        }

        if (!($type instanceof NativeType)) {
            return false;
        }
        if ($type instanceof CallableType) {
            return $this->isCallable($code_base);
        }

        if ($type instanceof MixedType) {
            // This is not NullType; it has to be truthy to cast to non-empty-mixed.
            return \get_class($type) !== NonEmptyMixedType::class || $this->isPossiblyTruthy();
        }

        // Check for allowable type conversions from object types to native types
        if ($type::NAME === 'iterable') {
            // Check if Traversable objects (and subtypes) can cast to iterable
            if ($this->isObjectWithKnownFQSEN() && $this->isIterable($code_base)) {
                // Allow Traversable to cast to iterable<string>, allow Traversable<K, V> to cast to iterable
                if (count($this->template_parameter_type_list) === 0 || !($type instanceof GenericIterableType)) {
                    return true;
                }
                return $this->canCastTraversableToIterable($type, $code_base);
            }
        } elseif (\get_class($type) === CallableType::class) {
            return $this->namespace === '\\' && $this->name === 'Closure';
        }
        return false;
    }

    /**
     * Returns true if this type (the only type part) made $matcher_callback return true for all parts of $other
     * @param Closure(Type): bool $matcher_callback
     * @param Type $other (can be IntersectionType)
     */
    public static function matchesAllOtherTypeParts(Closure $matcher_callback, Type $other): bool
    {
        if ($other instanceof IntersectionType) {
            foreach ($other->type_parts as $other_part) {
                if (!$matcher_callback($other_part)) {
                    return false;
                }
            }
            return true;
        }
        return $matcher_callback($other);
    }

    /**
     * Returns true if this type (the only type part) matches $matcher_callback
     * (true for all parts)
     *
     * Overridden in IntersectionType
     *
     * @param Closure(Type): bool $matcher_callback
     * @suppress PhanUnreferencedPublicMethod
     */
    public function allTypePartsMatchCallback(Closure $matcher_callback): bool
    {
        return $matcher_callback($this);
    }

    /**
     * Returns true if this type (the only type part) matches $matcher_callback
     * (true for at least one part)
     *
     * Overridden in IntersectionType
     *
     * @param Closure(Type): bool $matcher_callback
     */
    public function anyTypePartsMatchCallback(Closure $matcher_callback): bool
    {
        return $matcher_callback($this);
    }

    /**
     * @param Type $type
     * A Type which is not nullable. This constraint is not
     * enforced, so be careful.
     *
     * @return bool
     * True if this Type can be cast to the given Type
     * cleanly, ignoring permissive config casting rules
     */
    protected function canCastToNonNullableTypeWithoutConfig(Type $type, CodeBase $code_base): bool
    {
        if ($type instanceof IntersectionType) {
            // The caller already checked nullability. Compare the non-null source with each part (?Book can cast to ?(Model&Ownable)).
            $source = $this->withIsNullable(false);
            return self::matchesAllOtherTypeParts(static function (Type $part) use ($source, $code_base): bool {
                return $source->canCastToNonNullableTypeWithoutConfig($part, $code_base);
            }, $type);
        }

        // TODO: Expand $this when checking against $type
        // can't cast native types (includes iterable or array) to object. ObjectType overrides this function.
        if ($type instanceof ObjectType) {
            if (!$this->isPossiblyObject()) {
                return false;
            }
            if ($type instanceof CallableObjectType) {
                return $this->isCallable($code_base);
            }

            return true;
        }

        if (in_array($type, $this->asExpandedTypes($code_base)->getTypeSet(), true)) {
            return true;
        }

        if ($type instanceof FunctionLikeDeclarationType && static::class === Type::class) {
            $function = $this->asFunctionInterfaceOrNull($code_base, new Context(), false);
            if (!$function) {
                return false;
            }
            return $function->asFunctionLikeDeclarationType()->canCastToTypeWithoutConfig($type, $code_base);
        }

        if (!($type instanceof NativeType)) {
            return false;
        }

        if ($type instanceof MixedType) {
            // This is not NullType; it has to be truthy to cast to non-empty-mixed.
            return \get_class($type) !== NonEmptyMixedType::class || $this->isPossiblyTruthy();
        }
        if ($type instanceof CallableType) {
            return $this->isCallable($code_base);
        }

        // Check for allowable type conversions from object types to native types
        if ($type::NAME === 'iterable') {
            if ($this->namespace === '\\' && in_array($this->name, ['Generator', 'Traversable', 'Iterator'], true)) {
                if (count($this->template_parameter_type_list) === 0 || !($type instanceof GenericIterableType)) {
                    return true;
                }
                return $this->canCastTraversableToIterable($type, $code_base);
            }
        } elseif (\get_class($type) === CallableType::class) {
            return $this->namespace === '\\' && $this->name === 'Closure';
        }
        return false;
    }

    /**
     * @param Type $type
     * A Type which is not nullable. This constraint is not
     * enforced, so be careful.
     *
     * @return bool
     * True if this Type can be cast to the given Type
     * cleanly, accounting for template types.
     */
    protected function canCastToNonNullableTypeHandlingTemplates(Type $type, CodeBase $code_base): bool
    {
        if ($this->isObjectWithKnownFQSEN() && $type->isObjectWithKnownFQSEN()) {
            foreach ($this->asExpandedTypesPreservingTemplate($code_base)->getTypeSet() as $part) {
                if (!$part->isObjectWithKnownFQSEN()) {
                    continue;
                }
                if ($part->name === $type->name && $part->namespace === $type->namespace) {
                    return $part->canTemplateTypesCast($type->template_parameter_type_list, $code_base);
                }
            }
        }
        if ($this->canCastToNonNullableType($type, $code_base)) {
            return true;
        }
        return false;
    }

    /**
     * Checks if this non-null type has any subtypes of a given class type
     */
    public function isSubclassOf(Type $type, Codebase $code_base): bool
    {
        return $this->asExpandedTypes($code_base)->hasType($type);
    }

    /**
     * @return bool
     * True if this Type is a subtype of the other type.
     */
    public function isSubtypeOf(Type $type, CodeBase $code_base): bool
    {
        // Check to see if we have an exact object match
        if ($this === $type) {
            return true;
        }
        if (in_array($type, $this->asExpandedTypes($code_base)->getTypeSet(), true)) {
            return true;
        }

        $other_is_nullable = $type->isNullable();
        // A nullable type is not a subtype of a non-nullable type
        if ($this->isNullable() && !$other_is_nullable) {
            return false;
        }

        if ($type instanceof MixedType) {
            // e.g. ?int is a subtype of mixed, but ?int is not a subtype of non-empty-mixed/non-null-mixed
            // (check isNullable first)
            // This is not NullType; it has to be truthy to cast to non-empty-mixed.
            return \get_class($type) !== NonEmptyMixedType::class || $this->isPossiblyTruthy();
        }

        // Get a non-null version of the type we're comparing
        // against.
        if ($other_is_nullable) {
            $type = $type->withIsNullable(false);

            // Check one more time to see if the types are equal
            if ($this === $type) {
                return true;
            }
        }

        // Test to see if we are a subtype of the non-nullable version
        // of the target type.
        return $this->isSubtypeOfNonNullableType($type, $code_base);
    }

    /**
     * Returns true if this can cast to the non-nullable version of the target type
     *
     * This is overridden in subclasses such as MixedType.
     * (All types are sub-types of mixed, but mixed isn't a subtype of those types)
     *
     * TODO: Override everywhere else
     */
    protected function isSubtypeOfNonNullableType(Type $type, CodeBase $code_base): bool
    {
        return $this->canCastToNonNullableType($type, $code_base);
    }

    /**
     * @param list<UnionType> $other_template_parameter_type_list
     */
    private function canTemplateTypesCast(array $other_template_parameter_type_list, CodeBase $code_base): bool
    {
        foreach ($this->template_parameter_type_list as $i => $param) {
            $other_param = $other_template_parameter_type_list[$i] ?? null;
            if ($other_param !== null) {
                if (!$param->canCastToUnionType($other_param, $code_base)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Precondition: $this represents \Traversable, \Iterator, or \Generator
     */
    private function canCastTraversableToIterable(GenericIterableType $type, CodeBase $code_base): bool
    {
        $template_types = $this->template_parameter_type_list;
        $count = count($template_types);
        $name = $this->name;
        if ($name === 'Traversable' || $name === 'Iterator') {
            // Phan supports Traversable<TValue> and Traversable<TKey, TValue>
            if ($count > 2 || $count < 1) {
                // No idea what this means, assume it passes.
                return true;
            }
            if (!$this->template_parameter_type_list[$count - 1]->canCastToUnionType($type->getElementUnionType(), $code_base)) {
                return false;
            }
            if ($count === 2) {
                if (!$this->template_parameter_type_list[0]->canCastToUnionType($type->getKeyUnionType(), $code_base)) {
                    return false;
                }
            }
            return true;
        } elseif ($name === 'Generator') {
            // Phan partially supports the following syntaxes for PHP doc comments
            // 1. Generator<TValue>
            // 2. Generator<TKey, TValue>
            // 3. Generator<TKey, TValue, TYield>
            // 4. Generator<TKey, TValue, TYield, TReturn> (PHP generators can return a final value, but HHVM cannot)

            // TODO: Handle casting Generator to a Generator with a different number of template parameters
            if ($count > 4 || $count < 1) {
                // No idea what this means, assume it passes
                return true;
            }

            if (!$this->template_parameter_type_list[\min(1, $count - 1)]->canCastToUnionType($type->getElementUnionType(), $code_base)) {
                return false;
            }
            if ($count >= 2) {
                if (!$this->template_parameter_type_list[0]->canCastToUnionType($type->getKeyUnionType(), $code_base)) {
                    return false;
                }
            }
            return true;
        }
        // TODO: Check for template parameters, cast those
        return true;
    }

    /**
     * @param UnionType $union_type
     * A union type to compare against. Resolve it before checking.
     *
     * @param Context $context
     * The context in which this type exists.
     *
     * @param CodeBase $code_base
     * The code base in which both this and the given union
     * types exist.
     *
     * @return bool
     * True if each type within this union type can cast
     * to the given union type.
     *
     * @see StaticType::isExclusivelyNarrowedFormOrEquivalentTo() for how it resolves static.
     * TODO: Refactor.
     *
     * @see UnionType::isExclusivelyNarrowedFormOrEquivalentTo() for a check on union types as a whole.
     */
    public function isExclusivelyNarrowedFormOrEquivalentTo(
        UnionType $union_type,
        Context $context,
        CodeBase $code_base
    ): bool {

        // Special rule: anything can cast to nothing
        // and nothing can cast to anything
        if ($union_type->isEmpty()) {
            return true;
        }

        // Check to see if the other union type contains this
        if ($union_type->hasType($this)) {
            return true;
        }
        if ($this->isNullable() && !$union_type->containsNullable()) {
            // e.g. can't cast ?int to int, mixed to non-null-mixed, etc.
            return false;
        }
        $this_resolved = $this->withStaticResolvedInContext($context);
        // TODO: Allow casting MyClass<TemplateType> to MyClass (Without the template?


        // TODO: Need to resolve expanded union types (parents, interfaces) of classes *before* this is called.

        // Test to see if this (or any ancestor types) can cast to the given union type.
        $expanded_types = $this_resolved->asExpandedTypes($code_base);
        foreach ($expanded_types->getTypeSet() as $type) {
            if ($type->isSubtypeOfAnyTypeInSet($union_type->getTypeSet(), $code_base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return Type
     * Either this or 'static' resolved in the given context.
     */
    public function withStaticResolvedInContext(
        Context $context
    ): Type {
        if ($this->template_parameter_type_list) {
            return $this->withStaticResolvedInContextTemplate($context);
        }
        return $this;
    }

    /**
     * @return Type
     * Either this or 'self' (but not 'static') resolved in the given context, also where it is nested in this type,
     * e.g. in `array<self>`, `array{v:self}`, `Closure(self):static` or `Box<self>`.
     *
     * `self` is the class that declares a method (or the class that uses the trait declaring it),
     * while `static` is the class of the object: for an inherited method they are resolved in different contexts.
     */
    public function withSelfResolvedInContext(Context $context): Type
    {
        if (!$this->template_parameter_type_list) {
            return $this;
        }
        $new_template_parameter_type_list = [];
        foreach ($this->template_parameter_type_list as $t) {
            $new_template_parameter_type_list[] = $t->withSelfResolvedInContext($context);
        }
        if ($new_template_parameter_type_list === $this->template_parameter_type_list) {
            return $this;
        }
        return self::fromType($this, $new_template_parameter_type_list);
    }

    /**
     * @var array<string,bool> maps subclasses of Type to whether they inherit Type::withStaticResolvedInContext() unchanged
     */
    private static $inherits_static_resolution_in_context = [];

    /**
     * Returns true if withStaticResolvedInContext() returns $this for every Context.
     *
     * This is the case when this has no template parameter types
     * and its class does not override withStaticResolvedInContext().
     * (Subclasses that override withStaticResolvedInContext() may override this to return false directly.)
     */
    public function isStaticResolutionNoOp(): bool
    {
        if ($this->template_parameter_type_list) {
            return false;
        }
        return self::$inherits_static_resolution_in_context[static::class] ??=
            (new ReflectionMethod(static::class, 'withStaticResolvedInContext'))->getDeclaringClass()->getName() === self::class;
    }

    private function withStaticResolvedInContextTemplate(
        Context $context
    ): Type {
        $new_template_parameter_type_list = [];
        foreach ($this->template_parameter_type_list as $t) {
            $new_template_parameter_type_list[] = $t->withStaticResolvedInContext($context);
        }
        if ($new_template_parameter_type_list === $this->template_parameter_type_list) {
            return $this;
        }
        return self::fromType($this, $new_template_parameter_type_list);
    }

    /**
     * @return Type
     * Either this or 'static' resolved to the given type.
     */
    public function withStaticResolvedTo(
        Type $static_type
    ): Type {
        if ($this->template_parameter_type_list) {
            return $this->withStaticResolvedToTemplate($static_type);
        }
        return $this;
    }

    private function withStaticResolvedToTemplate(
        Type $static_type
    ): Type {
        $new_template_parameter_type_list = [];
        foreach ($this->template_parameter_type_list as $t) {
            $new_template_parameter_type_list[] = $t->withStaticResolvedTo($static_type);
        }
        if ($new_template_parameter_type_list === $this->template_parameter_type_list) {
            return $this;
        }
        return self::fromType($this, $new_template_parameter_type_list);
    }

    /**
     * @return string
     * A string representation of this type in FQSEN form.
     */
    public function asFQSENString(): string
    {
        $namespace = $this->namespace;
        $name = $this->name;
        if ($namespace) {
            if ($preferred = FullyQualifiedClassName::lookupPreferredName($namespace, $name)) {
                $name = $preferred;
            }
        } else {
            return $name;
        }

        if ('\\' === $namespace) {
            return '\\' . $name;
        }

        return "{$namespace}\\{$name}";
    }

    /**
     * @return string
     * A human readable representation of this type
     * (This is frequently called, so prefer efficient operations)
     */
    public function __toString(): string
    {
        $string = $this->getMemoizedForCurrentState(__METHOD__);
        if ($string === null) {
            $string = $this->asFQSENString();

            if (count($this->template_parameter_type_list) > 0) {
                $string .= $this->templateParameterTypeListAsString();
            }

            if ($this->is_nullable) {
                $string = '?' . $string;
            }

            $this->memoized_data[__METHOD__] = $string;
        }
        return $string;
    }

    /**
     * Returns a string representation suitable for error messages.
     * For most types this is identical to __toString(), but literal types
     * override this to return the base type name (e.g., "int" instead of "0").
     */
    public function toErrorMessageString(): string
    {
        return (string)$this;
    }

    /**
     * Gets the part of the Type string for the template parameters.
     * Precondition: $this->template_parameter_string is not null.
     */
    final protected function templateParameterTypeListAsString(): string
    {
        $parts = [];
        foreach ($this->template_parameter_type_list as $type) {
            $parts[] = $type->__toString();
        }
        return '<' . \implode(',', $parts) . '>';
    }

    private const CANONICAL_NAME_MAP = [
        'boolean'  => 'bool',
        'callback' => 'callable',
        'closure'  => 'Closure',
        'double'   => 'float',
        'integer'  => 'int',
    ];

    /**
     * @param string $name
     * Any type name
     *
     * @return string
     * A canonical name for the given type name
     *
     * @phan-side-effect-free
     */
    public static function canonicalNameFromName(
        string $name
    ): string {
        return self::CANONICAL_NAME_MAP[strtolower($name)] ?? $name;
    }

    /**
     * @param string $type_string
     * Any type string such as 'int' or 'Set<int>'
     *
     * @return Tuple5<string,string,list<string>,bool,?array<string|int,string>>
     * A 5-tuple with the following types:
     * 0: the namespace
     * 1: the type name.
     * 2: The template parameters, if any
     * 3: Whether or not the type is nullable
     * 4: The shape components, if any. Null unless this is an array shape type string such as 'array{field:int}'
     *
     * NOTE: callers must check for the generic array symbol in the type name or for type names beginning with 'array{' (case-insensitive)
     *
     * NOTE: callers must not mutate the result.
     */
    private static function typeStringComponents(
        string $type_string
    ): Tuple5 {
        // This doesn't depend on any configs; the result can be safely cached.
        static $cache = [];
        return $cache[$type_string] ?? ($cache[$type_string] = self::typeStringComponentsInner($type_string));
    }

    /**
     * preg_match() for a pattern with a type in it, which is applied to the text of a doc comment.
     *
     * The stack of the JIT compiler of PCRE is too small for a very long type with nested parts, such as the array shapes
     * and object shapes of several thousand characters in the doc comments that are generated for an API (stripe/stripe-php).
     * preg_match() returns false then. The interpreter of PCRE has no such limit, so the match is tried again with it.
     *
     * @param string $pattern a pattern with `/` or `@` as its delimiter
     * @param array<int|string,string> $match the groups of the match, as for preg_match()
     * @param int $offset where in $subject the match starts, as for preg_match()
     * @internal
     */
    public static function pregMatch(string $pattern, string $subject, array &$match, int $offset = 0): int|false
    {
        $result = \preg_match($pattern, $subject, $match, 0, $offset);
        if ($result === false && \preg_last_error() === \PREG_JIT_STACKLIMIT_ERROR) {
            $result = \preg_match($pattern[0] . '(*NO_JIT)' . \substr($pattern, 1), $subject, $match, 0, $offset);
        }
        return $result;
    }

    /**
     * @return Tuple5<string,string,list<string>,bool,?array<string|int,string>>
     * A 5-tuple with the following types (for a type string that may contain array shape, closure, or template uses):
     * 0: the namespace
     * 1: the type name.
     * 2: The template parameters, if any
     * 3: Whether or not the type is nullable
     * 4: The shape components, if any. Null unless this is an array shape type string such as 'array{field:int}'
     */
    private static function typeStringComponentsInner(
        string $type_string
    ): Tuple5 {
        // Check to see if we have template parameter types
        $template_parameter_type_name_list = [];
        $shape_components = null;

        $match = [];
        $is_nullable = false;
        $match_result = self::pregMatch('/^' . self::type_regex_or_this . '$/', $type_string, $match);
        if (!$match_result && \strpbrk($type_string, '<>{}()&| ') !== false) {
            // Not a type that can be read, and not the name of a class: a class name is not made of this text.
            // (`mixed`, like other types that Phan does not understand)
            return new Tuple5('', 'mixed', [], false, null);
        }
        if ($match_result) {
            $closure_components = $match[3] ?? '';
            if ($closure_components !== '') {
                return self::closureTypeStringComponents($type_string, $closure_components);
            }
            if (!isset($match[2])) {
                // Parse '(X)' as 'X'
                return self::typeStringComponents(substr($match[1], 1, -1));
            } elseif (!isset($match[4])) {
                if (str_ends_with($type_string, ')')) {
                    // Parse '?(X[]) as '?X[]'
                    return self::typeStringComponents('?' . substr($match[2], 2, -1));
                } else {
                    return new Tuple5(
                        '',
                        (string)$match[0],
                        [],
                        false,
                        null
                    );
                }
            }
            $type_string = $match[4];

            // Rip out the nullability indicator if it
            // exists and note its nullability
            $is_nullable = ($match[5] ?? '') === '?';
            if ($is_nullable) {
                $type_string = substr($type_string, 1);
            }

            if (($match[8] ?? '') !== '') {
                $shape_components = self::extractShapeComponents($match[9] ?? '');  // will be empty array for 'array{}'
            } else {
                // Recursively parse this
                $template_parameter_type_name_list = ($match[7] ?? '') !== ''
                    ? self::extractNameList($match[7])
                    : [];
            }
        }

        // Determine if the type name is fully qualified
        // (as specified by a leading backslash).
        $is_fully_qualified = ( str_starts_with($type_string, '\\') );

        $fq_class_name_elements = \array_filter(\explode('\\', $type_string));

        $class_name =
            (string)\array_pop($fq_class_name_elements);

        $namespace = ($is_fully_qualified ? '\\' : '')
            . \implode('\\', \array_filter(
                $fq_class_name_elements
            ));

        return new Tuple5(
            $namespace,
            $class_name,
            $template_parameter_type_name_list,
            $is_nullable,
            $shape_components
        );
    }

    /**
     * @return Tuple5<string,string,list<string>,bool,?array<string|int,string>>
     * A 5-tuple with the following types (for a type string of a callable/closure):
     * 0: the namespace
     * 1: the type name.
     * 2: The template parameters, if any
     * 3: Whether or not the type is nullable
     * 4: The shape components, if any. Null unless this is an array shape type string such as 'array{field:int}'
     */
    private static function closureTypeStringComponents(string $type_string, string $inner): Tuple5
    {
        $parts = self::closureParams(\trim(substr($inner, 1, -1)));
        // TODO: parse params, same as @method

        // Parse the optional return type for this closure
        $i = \strpos($type_string, $inner) + \strlen($inner);
        $colon_index = \strpos($type_string, ':', $i);

        if ($colon_index !== false) {
            $return_type_string = \ltrim(substr($type_string, $colon_index + 1));
        } else {
            $return_type_string = 'void';
        }
        $parts[] = $return_type_string;

        return new Tuple5(
            '\\',
            preg_match('/^\??(?:pure-)?callable/i', $type_string) > 0 ? 'callable' : 'Closure',
            [],
            $type_string[0] === '?',
            $parts
        );
    }

    /**
     * @return list<string>
     */
    private static function closureParams(string $arg_list): array
    {
        // Special check if param list has 0 params.
        if ($arg_list === '') {
            return [];
        }
        return \array_map('trim', self::extractNameList($arg_list));
    }

    /**
     * The key of extractShapeComponents() for an array shape that can have other keys (`array{a: int, ...}`).
     * (Not a key that can be written in a doc comment)
     */
    private const UNSEALED_SHAPE_KEY = "\0unsealed";

    /**
     * An array shape that can have other keys is the array shape or any array: the fields that are listed have their types,
     * and any other offset is not an invalid one.
     */
    private static function unsealedArrayShapeType(ArrayShapeType $shape_type, bool $is_nullable): Type
    {
        return GenericMultiType::fromTypeSet([
            $shape_type,
            GenericArrayType::fromElementType(MixedType::instance(false), $is_nullable, GenericArrayType::KEY_MIXED),
        ]);
    }

    /**
     * @return array<string|int,string> maps field name to field type.
     */
    private static function extractShapeComponents(string $shape_component_string): array
    {
        $result = [];
        // `array{a: int, ...}` and `array{a: int, ...<string, mixed>}`: the array can have other keys.
        if (str_contains($shape_component_string, '...') && preg_match('/^(.*?)\s*,\s*\.\.\.(?:\s*<[^<>{}]*>)?\s*$/sD', $shape_component_string, $parts)) {
            $shape_component_string = $parts[1];
            $result[self::UNSEALED_SHAPE_KEY] = 'mixed';
        }
        foreach (self::extractNameList($shape_component_string) as $shape_component) {
            // Because these can be nested, there may be more than one ':'. Only consider the first.
            // (Not the `::` of a class constant in a shape without keys: `array{Kind::A, Kind::B}`)
            if (preg_match('/^(' . self::shape_key_regex . ')\s*:(?!:)\s*(.*)$/D', $shape_component, $parts)) {
                $field_name = $parts[1];
                if ($field_name[0] === "'" || $field_name[0] === '"') {
                    // `'bot-name'?: string`: the key as Phan writes it, with the characters that are not allowed in a key escaped.
                    $is_optional = \substr($field_name, -1) === '?';
                    $field_name = \substr($field_name, 1, $is_optional ? -2 : -1);
                    if (\str_contains($field_name, '\\')) {
                        // `'{DAV:}displayname'` was written as `'\x7bDAV:\x7ddisplayname'` to parse it
                        $field_name = \str_replace(['\\x7b', '\\x7d'], ['{', '}'], $field_name);
                    }
                    $field_name = ArrayShapeType::escapeKey($field_name) . ($is_optional ? '?' : '');
                }
                $field_value = \trim($parts[2]);
                if ($field_value === '') {
                    continue;
                }
                $result[$field_name] = $field_value;
            } else {
                $shape_component = \trim($shape_component);
                if ($shape_component === '') {
                    continue;
                }
                $result[] = $shape_component;
            }
        }
        return $result;
    }

    /**
     * Extracts the inner parts of a template name list (i.e. within <>) or a shape component list (i.e. within {})
     * @return list<string>
     */
    private static function extractNameList(string $list_string): array
    {
        $results = [];
        $prev_parts = [];
        $delta = 0;
        foreach (\explode(',', $list_string) as $result) {
            $result = \trim($result);
            $open_bracket_count = \substr_count($result, '<') + \substr_count($result, '{') + \substr_count($result, '(');
            $close_bracket_count = \substr_count($result, '>') + \substr_count($result, '}') + \substr_count($result, ')');
            if (count($prev_parts) > 0) {
                $prev_parts[] = $result;
                $delta += $open_bracket_count - $close_bracket_count;
                if ($delta <= 0) {
                    if ($delta === 0) {
                        $results[] = \implode(',', $prev_parts);
                    }  // ignore unparsable data such as "<T,T2>>" or "T, T2{}}"
                    $prev_parts = [];
                    $delta = 0;
                }
                continue;
            }
            if ($open_bracket_count === 0) {
                $results[] = $result;
                continue;
            }
            $delta = $open_bracket_count - $close_bracket_count;
            if ($delta === 0) {
                $results[] = $result;
            } elseif ($delta > 0) {
                $prev_parts[] = $result;
            }  // otherwise ignore unparsable data such as ">" (should be impossible)

            // e.g. we're breaking up T1<T2<X,Y>> into "T1<T2<X" and "Y>>"
        }
        if (str_contains($list_string, "'")) {
            return self::joinQuotedStrings($results);
        }
        return $results;
    }

    /**
     * @return int the number of single quotes that start or end a string literal in this part of a type: not the `\'` in `'it\'s'`.
     */
    private static function countUnescapedQuotes(string $part): int
    {
        return \str_contains($part, "\\'")
            ? (int)\preg_match_all('/\\\\.|(\')/', $part, $matches, \PREG_UNMATCHED_AS_NULL) - \count(\array_filter($matches[1], '\is_null'))
            : \substr_count($part, "'");
    }

    /**
     * Heuristic to handle literal commas in single quoted strings inside of templates/array shapes.
     *
     * @param list<string> $results
     * @return list<string>
     */
    private static function joinQuotedStrings(array $results): array
    {
        // Preserve the original count: This will change if results are combined.
        $N = count($results);
        // Iterate by offset (manually) to avoid unexpected behavior of unset of subsequent elements in foreach
        for ($i = 0; $i < $N;) {
            $part = $results[$i];
            if (self::countUnescapedQuotes($part) % 2 === 0) {
                $i++;
                continue;
            }
            // This has an odd number of single quotes. Combine it with other parts until the total number of single quotes is even, or throw.
            for ($j = $i + 1; $j < $N; $j++) {
                $other = $results[$j];
                unset($results[$j]);
                $results[$i] .= ",$other";
                if (self::countUnescapedQuotes($other) % 2 !== 0) {
                    $i = $j + 1;
                    continue 2;
                }
            }
            throw new InvalidArgumentException("Unmatched \"'\" of $part in " . \implode(',', $results));
        }
        return \array_values($results);
    }

    /**
     * Helper function for internal use by UnionType.
     * Overridden by subclasses.
     */
    public function getNormalizationFlags(): int
    {
        return $this->is_nullable ? self::_bit_nullable : 0;
    }

    /**
     * Returns true if this contains any array shape type instances
     * or literal type instances that could be normalized to
     * regular generic array types or scalar types.
     */
    public function hasArrayShapeOrLiteralTypeInstances(): bool
    {
        return false;
    }

    /**
     * Returns true if this contains any array shape type instances
     * that could be normalized to regular generic array types.
     */
    public function hasArrayShapeTypeInstances(): bool
    {
        return false;
    }

    /**
     * Used to check if this type can be replaced by more specific types, for non-quick mode
     *
     * @internal
     */
    public function shouldBeReplacedBySpecificTypes(): bool
    {
        // Could check for final classes such as stdClass here, but not much of a reason to.
        return true;
    }

    /**
     * Converts this type to one where array shapes are flattened to generic arrays, and literal scalars are converted to the general type for that scalar.
     *
     * E.g. converts the type `array{0:2}` to `array<int,int>`
     *
     * This is overridden by subclasses.
     *
     * @return Type[]
     */
    public function withFlattenedArrayShapeOrLiteralTypeInstances(): array
    {
        return [$this];
    }

    /**
     * Converts this type to one where array shapes are flattened to generic arrays, and literal scalars are converted to the general type for that scalar.
     *
     * E.g. converts the type `array{0:array{key:float}>}` to `array<int,array{key:float}>`
     *
     * This is overridden by subclasses.
     *
     * @return Type[]
     * @suppress PhanUnreferencedPublicMethod added for convenience (the only override is ArrayShapeType)
     */
    public function withFlattenedTopLevelArrayShapeTypeInstances(): array
    {
        return [$this];
    }

    /**
     * Overridden in subclasses such as LiteralIntType
     */
    public function asNonLiteralType(): Type
    {
        return $this;
    }

    /**
     * Returns true if this is a potentially valid operand for a numeric operator.
     * Callers should also check if this is nullable.
     */
    public function isValidNumericOperand(): bool
    {
        return false;
    }

    /**
     * Returns true if this contains a type that is definitely nullable or a non-object.
     * e.g. returns true for false, array, int
     *      returns false for callable, object, iterable, T, etc.
     */
    public function isDefiniteNonObjectType(): bool
    {
        return false;
    }

    /**
     * Returns true if this contains a type that is definitely non-callable
     * e.g. returns true for false, array, int
     *      returns false for callable, array, object, iterable, T, etc.
     * @unused-param $code_base
     */
    public function isDefiniteNonCallableType(CodeBase $code_base): bool
    {
        if (static::class !== self::class) {
            // Overridden in other subclasses
            return false;
        }
        $fqsen = FullyQualifiedClassName::fromType($this);
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return false;
        }
        $class = $code_base->getClassByFQSEN($fqsen);
        return $class->isFinal() && !$class->hasMethodWithName($code_base, '__invoke', true);
    }

    /**
     * Check if this type can satisfy a comparison (<, <=, >, >=)
     * @param int|string|float|bool|null $scalar
     * @param int $flags (e.g. \ast\flags\BINARY_IS_SMALLER)
     * @internal
     * @suppress PhanUnusedPublicMethodParameter
     */
    public function canSatisfyComparison($scalar, int $flags): bool
    {
        return true;
    }

    /**
     * Perform the binary operation corresponding to $flags on $a OP $b
     * @param array|int|string|float|bool|null $a
     * @param int|string|float|bool|null $b
     * @param int $flags
     * @internal
     * @phan-side-effect-free
     */
    public static function performComparison(array|bool|float|int|null|string $a, bool|float|int|null|string $b, int $flags): bool
    {
        switch ($flags) {
            case flags\BINARY_IS_GREATER:
                return $a > $b;
            case flags\BINARY_IS_GREATER_OR_EQUAL:
                return $a >= $b;
            case flags\BINARY_IS_SMALLER:
                return $a < $b;
            case flags\BINARY_IS_SMALLER_OR_EQUAL:
                return $a <= $b;
        }
        throw new AssertionError("Impossible flag $flags");
    }

    /**
     * Returns the type after an expression such as `++$x`
     */
    public function getTypeAfterIncOrDec(): UnionType
    {
        if ($this->is_nullable) {
            // ++null is 1
            return UnionType::of([$this->withIsNullable(false), IntType::instance(false)], []);
        }
        // ++$obj; doesn't change the object.
        return $this->asPHPDocUnionType();
    }

    /**
     * Returns the Type for \Traversable
     *
     * @suppress PhanThrowTypeAbsentForCall
     * @phan-side-effect-free
     */
    public static function traversableInstance(): Type
    {
        static $instance = null;
        return $instance ?? ($instance = Type::fromFullyQualifiedString('\Traversable'));
    }

    /**
     * Returns the Type for \Throwable
     *
     * @suppress PhanThrowTypeAbsentForCall
     * @phan-side-effect-free
     */
    public static function throwableInstance(): Type
    {
        static $instance = null;
        return $instance ?? ($instance = Type::fromFullyQualifiedString('\Throwable'));
    }

    /**
     * Returns the Type for \Countable
     *
     * @suppress PhanThrowTypeAbsentForCall
     * @phan-side-effect-free
     */
    public static function countableInstance(): Type
    {
        static $instance = null;
        return $instance ?? ($instance = Type::fromFullyQualifiedString('\Countable'));
    }

    /**
     * Returns true if this is `MyNs\MyClass<T..>` when $type is `MyNs\MyClass`
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isTemplateSubtypeOf(Type $type): bool
    {
        if ($this->name !== $type->name || $this->namespace !== $type->namespace) {
            return false;
        }
        return \count($this->template_parameter_type_list) > 0;
    }

    /**
     * Returns true for `T` and `T[]` and `\MyClass<T>`, but not `\MyClass<\OtherClass>`
     *
     * Overridden in subclasses.
     */
    public function hasTemplateTypeRecursive(): bool
    {
        foreach ($this->template_parameter_type_list as $type) {
            if ($type->hasTemplateTypeRecursive()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Convert `\MyClass<T>` and `\MyClass<\OtherClass>` to just `\MyClass`.
     *
     * TODO: Override in subclasses such as generic arrays, generic iterables, and array shapes.
     */
    public function eraseTemplatesRecursive(): Type
    {
        if (!$this->template_parameter_type_list) {
            return $this;
        }
        return static::fromType($this, []);
    }

    /**
     * @param array<string,UnionType> $template_parameter_type_map
     * A map from template type identifiers to concrete types
     *
     * @return UnionType
     * This UnionType with any template types contained herein
     * mapped to concrete types defined in the given map.
     *
     * Overridden in subclasses
     */
    public function withTemplateParameterTypeMap(
        array $template_parameter_type_map
    ): UnionType {
        if (!$template_parameter_type_map) {
            return $this->asPHPDocUnionType();
        }
        if (!$this->template_parameter_type_list) {
            return $this->asPHPDocUnionType();
        }
        $new_type_list = [];
        foreach ($this->template_parameter_type_list as $type) {
            // A type argument that has a template type with an unknown type is unknown (empty), not the remaining types: `Box<T|null>`
            $new_type_list[] = $type->withTemplateParameterTypeMapKeepingUnknownMembers($template_parameter_type_map);
        }
        if ($new_type_list === $this->template_parameter_type_list) {
            return $this->asPHPDocUnionType();
        }
        return self::fromType($this, $new_type_list)->asPHPDocUnionType();
    }

    /**
     * Precondition: Callers should check isObjectWithKnownFQSEN
     */
    public function hasSameNamespaceAndName(Type $type): bool
    {
        return $this->name === $type->name && $this->namespace === $type->namespace;
    }

    /**
     * @param CodeBase $code_base may be used for resolving inheritance
     * @param TemplateType $template_type the template type that this union type is being searched for
     *
     * @return ?Closure(UnionType, Context):UnionType a closure to determine the union type(s) that are in the same position(s) as the template type.
     * This is overridden in subclasses.
     */
    public function getTemplateTypeExtractorClosure(CodeBase $code_base, TemplateType $template_type): ?Closure
    {
        if (!$this->template_parameter_type_list) {
            return null;
        }
        if (!$this->isObjectWithKnownFQSEN()) {
            return null;
        }
        $closure = null;
        foreach ($this->template_parameter_type_list as $i => $actual_template_union_type) {
            $inner_extractor_closure = $actual_template_union_type->getTemplateTypeExtractorClosure($code_base, $template_type);
            if (!$inner_extractor_closure) {
                continue;
            }
            $closure = TemplateType::combineParameterClosures(
                $closure,
                function (UnionType $type, Context $context) use ($code_base, $inner_extractor_closure, $i): UnionType {
                    $result = UnionType::empty();
                    foreach ($type->getTypeSet() as $inner_type) {
                        if ($inner_type->isObjectWithKnownFQSEN()
                            && (strcasecmp($inner_type->name, $this->name) !== 0 || strcasecmp($inner_type->namespace, $this->namespace) !== 0)) {
                            // A subclass or implementer (`Sub` with `(at)extends Box<int>` for `Box<T>`) is converted to
                            // the type of this class it inherits from, with the template arguments of its declaration.
                            // (Not when that type has no template arguments but $inner_type does, e.g. `Iterator` for `Generator<int, Foo>`)
                            $ancestor_type = $this->getInstantiatedAncestorTypeOf($code_base, $inner_type);
                            if ($ancestor_type && ($ancestor_type->template_parameter_type_list || !$inner_type->template_parameter_type_list)) {
                                $inner_type = $ancestor_type;
                            }
                        }
                        $replacement_type = $inner_type->template_parameter_type_list[$i] ?? null;
                        if (!$replacement_type && $inner_type->isObjectWithKnownFQSEN()
                            && strcasecmp($inner_type->name, $this->name) === 0 && strcasecmp($inner_type->namespace, $this->namespace) === 0) {
                            // A type of this class without a template argument for this position (`Box` for `Box<T>`) gives the
                            // template type its default, else its bound, else mixed.
                            $replacement_type = \array_values($inner_type->getTemplateParameterTypeMapWithBounds($code_base))[$i] ?? null;
                        }
                        if ($replacement_type) {
                            $result = $result->withUnionType($inner_extractor_closure($replacement_type, $context));
                        }
                    }
                    return $result;
                }
            );
        }

        return $closure;
    }

    /**
     * Returns the type of the class of this type that the class of $type inherits from (through any number of
     * parent classes and interfaces), with the template parameter types of the `(at)extends` and `(at)implements`
     * annotations on the way mapped (`Box<float>` for `Sub` with `(at)extends Box<float>`), or null if the class of
     * $type does not have the class of this type as an ancestor.
     */
    private function getInstantiatedAncestorTypeOf(CodeBase $code_base, Type $type): ?Type
    {
        $fqsen = FullyQualifiedClassName::fromType($this);
        $type_fqsen = FullyQualifiedClassName::fromType($type);
        if (!$code_base->hasClassWithFQSEN($fqsen) || !$code_base->hasClassWithFQSEN($type_fqsen)) {
            return null;
        }
        $visited = [];
        return $code_base->getClassByFQSEN($type_fqsen)->getInstantiatedAncestorType(
            $code_base,
            $code_base->getClassByFQSEN($fqsen)->getFQSEN(),
            $type->getTemplateParameterTypeMapWithBounds($code_base),
            $visited,
            false,
            true
        );
    }

    /**
     * Returns the function interface that would be used if this type were a callable, or null.
     *
     * @param CodeBase $code_base the code base in which the function interface is found
     * @param Context $context the context where the function interface is referenced (for emitting issues) @phan-unused-param
     */
    public function asFunctionInterfaceOrNull(CodeBase $code_base, Context $context, bool $warn = true): ?FunctionInterface
    {
        if (static::class !== self::class) {
            // Overridden in other subclasses
            return null;
        }
        $fqsen = FullyQualifiedClassName::fromType($this);
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        $class = $code_base->getClassByFQSEN($fqsen);
        if (!$class->hasMethodWithName($code_base, '__invoke', true)) {
            if ($warn) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::UndeclaredInvokeInCallable,
                    $context->getLineNumberStart(),
                    '__invoke',
                    $fqsen
                );
            }
            return null;
        }
        return $class->getMethodByName($code_base, '__invoke');
    }

    /**
     * Gets the inner Types in this Type (or subclass of Type) that can refer to classes.
     *
     * For a regular Type, that's the Type.
     *
     * @return Generator<mixed,Type>
     *
     * TODO: Also support template types
     */
    public function getReferencedClasses(): Generator
    {
        yield $this;
    }

    /**
     * Returns true if this type or a parent type can be used in a signature.
     * Returns false for template types, resources, etc.
     */
    public function canUseInRealSignature(): bool
    {
        return true;
    }

    /**
     * Returns the corresponding type that would be used in a signature
     */
    public function asSignatureType(): Type
    {
        if ($this->template_parameter_type_list) {
            return self::fromType($this, []);
        }
        return $this;
    }

    /**
     * Convert this to a subtype that satisfies is_callable(), or return null
     */
    public function asCallableType(CodeBase $code_base): ?Type
    {
        if ($this->isCallable($code_base)) {
            return $this->withIsNullable(false);
        }
        return null;
    }

    /**
     * Convert this to a subtype that satisfies is_array(), or returns null
     * @see UnionType::arrayTypesStrictCast
     */
    public function asArrayType(): ?Type
    {
        return null;
    }

    /**
     * Convert this to a subtype that satisfies is_scalar(), or returns null
     */
    public function asScalarType(): ?Type
    {
        return null;
    }

    /**
     * callers should use UnionType->hasAnyTypeOverlap() and UnionType->hasAnyWeakTypeOverlap() instead.
     * Overridden in subclasses
     * @internal
     */
    public function weaklyOverlaps(Type $other, CodeBase $code_base): bool
    {
        // TODO: Finish implementing, check if types are compatible when both are non-null, check for object vs non-object
        return ($this->isPossiblyFalsey() && $other->isPossiblyFalsey()) ||
            $this->canCastToDeclaredType($code_base, new Context(), $other);
    }

    /**
     * Returns a type where all referenced union types (e.g. in generic arrays) have real type sets removed.
     * Overridden in subclasses
     * @phan-pure
     */
    public function withErasedUnionTypes(): Type
    {
        return $this;
    }

    /**
     * Returns a generator that yields all types and subtypes in the phpdoc type set.
     *
     * For example, for the type `MyClass<T[]>`, 3 types will be generated: `MyClass<T[]>` `T[]`, and `T`.
     * This does not deduplicate types.
     *
     * @return Generator<Type>
     */
    public function getTypesRecursively(): Generator
    {
        yield $this;
        foreach ($this->template_parameter_type_list as $template_union_type) {
            yield from $template_union_type->getTypesRecursively();
        }
    }

    /**
     * Emit an issue and return true if this type contains an impossible intersection type
     */
    public function checkImpossibleCombination(CodeBase $code_base, Context $context): bool
    {
        $result = false;
        foreach ($this->getTypesRecursively() as $part) {
            if ($part instanceof IntersectionType) {
                if ($part->checkImpossibleCombination($code_base, $context)) {
                    $result = true;
                }
            }
        }
        return $result;
    }

    /**
     * Returns true if this is referring to the throwable interface exactly
     */
    public function isThrowableInterface(): bool
    {
        return $this->name === 'Throwable' && $this->namespace === '\\';
    }
}
