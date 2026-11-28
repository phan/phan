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
