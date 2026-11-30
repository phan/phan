<?php
// Template types that are inferred through the bound of another template type,
// and template types whose bound allows null.
namespace NS6068;

class Item {}
class Special extends Item {}

/**
 * @template T of Item
 * @template TList of array<T>
 * @param TList $items
 * @return list<T>
 */
function firstOfEach(array $items): array {
    return array_values($items);
}

/** @param list<Special> $specials */
function useFirstOfEach(array $specials): void {
    $result = firstOfEach($specials);
    '@phan-debug-var $result';
}

/**
 * @template T of array<string,int>|null
 * @param T $value
 */
function nullableBound($value): int {
    if ($value === null) {
        return 0;
    }
    return count(array_filter($value)) + takesArray($value);
}

/** @param array<string,int> $a */
function takesArray(array $a): int {
    return count($a);
}

/**
 * @template T of Item
 * @param T $value
 */
function nonNullBound($value): string {
    return takesString($value);  // should warn: Item is not a string
}

function takesString(string $s): string {
    return $s;
}

/** @return \Generator<int> */
function &refGenerator(bool $b): \Generator {
    if ($b) {
        return;  // not a reference returned: the generator yields references
    }
    $x = 1;
    yield $x;
}

function &notAGenerator(): ?array {
    return null;  // should warn
}
