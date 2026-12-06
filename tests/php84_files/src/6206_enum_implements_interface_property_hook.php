<?php

namespace NS6206;

interface HasIntValue {
    public int $value { get; }
}

interface HasStringValueAndName {
    public string $value { get; }
    public string $name { get; }
}

interface HasName {
    public string $name { get; }
}

interface HasWideValue {
    public int|string $value { get; }
}

interface HasValueSet {
    public int $value { set; }
}

interface HasValueGetSet {
    public int $value { get; set; }
}

// Valid: the built-in readonly $value and $name implement the get hooks.
enum IntEnum: int implements HasIntValue {
    case A = 0;
}

enum StringEnum: string implements HasStringValueAndName {
    case A = 'a';
}

enum PureEnumWithName implements HasName {
    case A;
}

// Valid: a get-only property is covariant.
enum WideEnum: int implements HasWideValue {
    case A = 0;
}

// Invalid: a pure enum has no $value.
enum PureEnumWithValue implements HasIntValue {
    case A;
}

// Invalid: the built-in $value is readonly, so it cannot implement a set hook.
enum SetEnum: int implements HasValueSet {
    case A = 0;
}

enum GetSetEnum: int implements HasValueGetSet {
    case A = 0;
}

// Invalid: the type of $value is int, not string. (Not reported yet)
enum MismatchedEnum: int implements HasStringValueAndName {
    case A = 0;
}

var_dump(IntEnum::A->value, StringEnum::A->value, StringEnum::A->name, PureEnumWithName::A->name, WideEnum::A->value);
