<?php

namespace NS6015;

use NS6015\Levels\LogLevel;
use NS6015\Levels\Unused;

// The value of a class constant as a doc type (`self::MODE_*`, `LogLevel::*`, `value-of<self::NAMES>`) is read as mixed:
// the constants are not known when doc comments are parsed. That is not reported as incompatible with the real type,
// which is the type that is used, and the class counts as a reference to its use statement.

final class Formatter {
    public const MODE_A = 1;
    public const MODE_B = 2;
    public const NAMES = ['a', 'b'];

    /** @var LogLevel::*|null */
    private ?string $level = null;

    /** @param self::MODE_* $mode */
    public function mode(int $mode): void {
        '@phan-debug-var $mode';
    }
    /** @param value-of<self::NAMES> $name */
    public function name(string $name): void {
        '@phan-debug-var $name';
    }
    /** @phpstan-param value-of<self::NAMES>|LogLevel::* $level */
    public function level(string $level): void {
        $this->level = $level;
    }
    /** @return self::MODE_* */
    public function returnsMode(): int {
        return self::MODE_A;
    }
    /** @return array<string, LogLevel::*> */
    public function levels(): array {
        return ['a' => (string)$this->level];
    }
    /** @param self::MODE_* $mode without a real type, it is mixed */
    public function untyped($mode): void {
        '@phan-debug-var $mode';
    }
    // Still reported: types that are written and that do not fit the real type.
    /** @param mixed $mode */
    public function mixedParam(int $mode): int {
        return $mode;
    }
    /**
     * @param string $mode
     * @return string
     */
    public function wrong(int $mode): int {
        return $mode;
    }
}
(new Formatter())->mode('not an int');

// A class constant in a part of a type: the rest of the type is checked and used.
final class Shapes {
    public const MODE = 1;
    /** @param array{mode: self::MODE, id: int} $options */
    public function shape(array $options): int {
        '@phan-debug-var $options';
        return $options['id'];
    }
    /** @return array{mode: self::MODE, name: string} */
    public function returnsShape(): array {
        return ['mode' => self::MODE, 'name' => 'x'];
    }
    /**
     * A type on several lines.
     * @phpstan-param self::MODE
     *                |int $mode
     */
    public function continued(int $mode): int {
        return $mode;
    }
    /**
     * The name of the parameter is $callback, and not $v.
     * @param callable(self::MODE $v): int $callback
     * @param string $v still reported
     */
    public function callableParam(callable $callback, int $v): int {
        return $callback($v);
    }
    /**
     * The annotation that is used is the one of Phan, which does not fit: still reported.
     * @phpstan-param self::MODE $mode
     * @phan-param string $mode
     * @phpstan-return self::MODE
     * @phan-return string
     */
    public function overridden(int $mode): int {
        return $mode;
    }
}
(new Shapes())->shape(['mode' => 1, 'id' => 'not an int']);
$shape = (new Shapes())->returnsShape();
'@phan-debug-var $shape';

final class More {
    public const MODE = 1;
    public const MAP = ['a' => 1];
    /** @param (self::MODE|int) $mode in parentheses */
    public function parenthesized(int $mode): int {
        return $mode;
    }
    /**
     * key-of is read as array-key|null, and is used.
     * @param key-of<self::MAP> $key
     */
    public function keyOf(mixed $key): void {
        '@phan-debug-var $key';
    }
    /**
     * Example: @param self::MODE $mode is text, and the annotation below is the one that is reported.
     * @param string $mode
     */
    public function prose(int $mode): int {
        return $mode;
    }
    /**
     * The real return type of the annotation does not change what the return type is documented with.
     * @return self::MODE
     * @phan-real-return int
     */
    public function realReturn() {
        return self::MODE;
    }
    /**
     * The annotations of PHPStan are not used when one of them is not read and there is a template type of PHPStan:
     * the plain annotation is the one that is reported.
     * @param string $mode
     * @phpstan-template T
     * @phpstan-param self::MODE $mode
     * @phpstan-return (T is numeric-string ? string : T)
     */
    public function discarded(int $mode) {
        return $mode;
    }
}
(new More())->keyOf(new \stdClass());

final class Selected {
    public const MODE = 1;
    public const MAP = ['a' => 'x'];
    public const NAMES = ['b'];
    public const OPTIONS = ['count' => 1];
    /**
     * An annotation of PHPStan that is not read: the plain annotation is the one that is used, and it is reported.
     * @param string $mode
     * @phpstan-param self::MODE|NotAClassOrAlias6015 $mode
     * @return string
     * @phpstan-return self::MODE | ($mode is int ? int : string)
     */
    public function rejected(int $mode): int {
        return $mode;
    }
    /**
     * An intersection type: the array shape is used.
     * @param self::OPTIONS&array{count: int} $options
     */
    public function intersection(array $options): int {
        '@phan-debug-var $options';
        return $options['count'];
    }
    /** @param value-of<self::MAP|self::NAMES> $name */
    public function valueOfUnion(string $name): string {
        return $name;
    }
}

/** @template T */
abstract class Generic {
    public const MODE = 1;
    /** @return T|self::MODE */
    public function either(): int {
        return self::MODE;
    }
    /** @return ($flag is true ? self::MODE : int) the type of a branch of a conditional return type */
    public function conditional(bool $flag): int {
        return $flag ? self::MODE : 0;
    }
    /** @return ($flag is self::MODE ? string : string) still reported: the class constant is in the condition */
    public function conditionOnly(int $flag): int {
        return $flag;
    }
}
final class Conditionals {
    public const MODE = 1;
    public const NAMES = ['a'];
    /** @return ($flag is array{mode: self::MODE|int} ? string : string) still reported: the class constant is in the condition */
    public function shapeInCondition($flag): int {
        return (int)$flag;
    }
    /** @return ($flag is true ? int|self::MODE : value-of<self::NAMES>) one of several types of a branch */
    public function unionInBranch(bool $flag): int|string {
        return $flag ? self::MODE : 'a';
    }
    /** @phpstan-return ($flag is true ? self::MODE : int) */
    public function phpstanConditional(bool $flag): int {
        return $flag ? self::MODE : 0;
    }
    /** @return ($flag is true ? array{mode: self::MODE} : array{id: int}) the array shapes are used */
    public function shapesInBranches(bool $flag): array {
        return $flag ? ['mode' => self::MODE] : ['id' => 1];
    }
}
$shapes = (new Conditionals())->shapesInBranches(true);
'@phan-debug-var $shapes';
/** @extends Generic<int> */
final class Specialized extends Generic {
}

// The other types of an annotation with a class constant are still checked.
final class OtherMembers {
    public const MODE = 1;
    /**
     * @param self::MODE|string $mode string does not fit: reported
     * @return self::MODE|string
     */
    public function wrongMember(int $mode): int {
        return $mode;
    }
    /**
     * @param self::MODE|int $mode
     * @return self::MODE|int
     */
    public function rightMember(int|string $mode): int|string {
        '@phan-debug-var $mode';
        return $mode;
    }
}

final class Nulls {
    public const MODE = 1;
    public const NAMES = ['a'];
    /**
     * @param self::MODE|null $mode null does not fit: reported
     * @return self::MODE|null
     */
    public function explicitNull(int $mode): int {
        return $mode;
    }
    /**
     * @param self::MODE|?int|?string $mode
     * @return value-of<self::NAMES>|int
     */
    public function nullableStyles(int|string|null $mode): int|string|null {
        return $mode;
    }
    /**
     * @param value-of<(self::NAMES)> $name
     * @return value-of<(self::NAMES|self::NAMES)>
     */
    public function grouped(string $name): string {
        return $name;
    }
    /** @param value-of<self::NAMES> $name not null */
    public function valueOf($name): void {
        '@phan-debug-var $name';
    }
}
