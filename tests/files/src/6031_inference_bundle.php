<?php

// 1. A declared parameter type is not replaced by the type of its default value
// when a caller omits the argument.
class Entry6031 {
    /** @param array $content */
    public function updateEntry(array $content = []): void {
        $s = trim($content['html'] ?? '');
        if ($s !== '') {
            echo strlen($content['html']);  // no PhanTypeInvalidDimOffset
        }
    }

    public function nullableDefault(?string $s = null): void {
        echo strlen($s);  // still reported: $s may be null
    }

    public function intDefault(int $n = 0): void {
        echo strlen($n);  // still reported: int is not a string
    }

    public function undeclaredDefault($u = 'x'): void {
        echo intdiv($u, 2);  // still reported: the default 'x' is not an int
    }
}
function caller6031(Entry6031 $e): void {
    $e->updateEntry();
    $e->nullableDefault();
    $e->intDefault();
    $e->undeclaredDefault();
}

// 2. !empty($x['k']) narrows the element of a list or generic array, as if ($x['k']) does.
/** @param list<?string> $data */
function emptyList6031(array $data): void {
    if (!empty($data[5])) {
        json_decode($data[5], true);
    }
    if (!empty($data[1])) {
        echo intdiv($data[1], 2);  // still reported: a string is not an int
    }
}
/** @param array<string,?string> $d */
function emptyGeneric6031(array $d): void {
    if (!empty($d['k'])) {
        echo strlen($d['k']);
    }
    if (empty($d['early'])) {
        return;
    }
    echo strlen($d['early']);
}
/** @param array<string,array<string,?string>> $a */
function emptyNested6031(array $a): void {
    if (!empty($a['x']['y'])) {
        echo strlen($a['x']['y']);
    }
}
class EmptyProperty6031 {
    /** @var array<string,?string> */
    public array $arr = [];

    public function check(): void {
        if (!empty($this->arr['k'])) {
            echo strlen($this->arr['k']);
        }
    }
}
/** @param list<int> $l */
function emptyStillReported6031(array $l, mixed $m, string $s): void {
    if (!empty($l[0])) {
        echo strlen($l[0]);  // still reported: an int is not a string
    }
    if (!empty($m['k'])) {
        '@phan-debug-var $m';  // mixed is not narrowed
    }
    if (!empty($s['x'])) {
        echo $s;
    }
}

// 3. array_merge($shape, $untyped) can contain other keys and other values.
function mergeUntyped6031(array $details): void {
    $details = array_merge(['class' => 'Foo', 'factory' => ['a', 'b']], $details);
    echo $details['alias'];
}
function mergeChecked6031($obj, $optKey): void {
    $options = ['attr' => null, 'option.attr' => null, 'option.label' => null];
    if (\is_array($optKey)) {
        $options = array_merge($options, $optKey);
    }
    if ($options['attr'] !== null) {
        $obj->{$options['option.attr']} = $options['attr'];
    }
}
/** @param array{x:int} $s2 */
function mergeShapes6031(array $s2, array $untyped): void {
    $shape = ['class' => 'Foo', 'n' => 1];
    $a = array_merge($shape, $s2);
    echo $a['missing'];  // still reported: both shapes are known
    $b = array_merge($shape, ['n' => 'str']);
    echo intdiv($b['n'], 2);  // still reported: 'str' overrides 1
    $c = array_replace($shape, $untyped);
    '@phan-debug-var $c';
    $d = array_merge($shape, $untyped, ['n' => 'str']);
    '@phan-debug-var $d';
}

// 4. mixed + mixed may be an array.
function addMixed6031($options = [], mixed $cfg = []): array {
    return $options + $cfg + ['timeout' => 30];
}
function addMixedUnset6031(mixed $a, mixed $b): array {
    $merged = $a + $b;
    unset($merged['k']);
    return $merged;
}
function addAssignMixed6031(mixed $a, mixed $b): void {
    $a += $b;
    '@phan-debug-var $a';
}
function addNumeric6031(int $i, mixed $m, float $f): void {
    $x = $i + $m;
    $y = $f + $m;
    '@phan-debug-var $x';
    '@phan-debug-var $y';
    $z = [] + 5;  // still reported
    echo count($z);
}
function addListDefaults6031(string $address): string {
    [$local, $domain] = explode('@', $address, 2) + ['', ''];
    return $local . $domain . json_encode([1, 2] + [3, 4]);  // still reported: PhanUselessBinaryAddRight
}

// 5. A variable assigned in a match arm is defined in that arm.
class Status6031 { public int $id = 1; }
function findStatus6031(): ?Status6031 { return new Status6031(); }
function match6031(string $t): void {
    [$obj, $id] = match ($t) {
        'a' => [$post = findStatus6031(), $post?->id],
        'b' => [$undefinedInArm6031, null],  // still reported, once
        'c' => [$k6031['x'] = 1, $k6031],
        'd' => $undefinedInArm6031b,  // still reported, once
        default => [null, null],
    };
    var_dump($obj, $id);
}

// 2b. !empty() on a nested optional field of an array shape (Nextcloud's AppManager)
/** @return array{id:string,activity?:array{settings?:list<non-empty-string>,filters?:list<non-empty-string>}}|null */
function getInfo6031() { return null; }
function emptyNestedShape6031(): void {
    $info = getInfo6031();
    if (!empty($info['activity'])) {
        if (!empty($info['activity']['filters'])) {
            foreach ($info['activity']['filters'] as $f) { echo $f; }
        }
        if (!empty($info['activity']['settings'])) {
            foreach ($info['activity']['settings'] as $f) { echo $f; }
        }
        echo count($info['activity']['missing']);  // still reported
    }
}

// Review round 1: match arms only count assignments that are unconditional and evaluated before the read.
function matchOrder6031(string $t, bool $flag, ?int $z): array {
    $a = match ($t) { 'a' => [$read6031, $read6031 = 1], default => null };  // still reported
    $b = match ($t) { 'a' => [$z ?? ($coalesce6031 = 1), $coalesce6031], default => null };  // still reported
    $c = match ($t) { 'a' => [($first6031 = $z) && $flag, $first6031], default => null };
    return [$a, $b, $c];
}
// array_merge(): values of integer-keyed later arguments do not overwrite string-keyed fields,
// and an optional field stays optional.
/**
 * @param list<int> $items
 * @param array{x?:string} $opt
 * @param array<string,int> $byName
 */
function mergeIntKeys6031(array $items, array $opt, array $byName): void {
    $m = array_merge(['name' => 'hello'], $items);
    echo intdiv($m['name'], 2);  // still reported: 'hello' is not overwritten by an int
    $n = array_merge($opt, $byName);
    '@phan-debug-var $n';
}

// Review round 2: only node kinds known to evaluate all of their children count as unconditional.
class Chain6031 {
    public function next(): ?Chain6031 { return null; }
    public function consume(int $x): int { return $x; }
}
function matchConditional6031(string $t, ?int $z, ?Chain6031 $obj): array {
    $a = match ($t) { 'a' => [($key6031 = 'key') => $key6031], default => null };  // the key is evaluated first
    $b = match ($t) { 'a' => [$z ??= ($coalesceAssign6031 = 1), $coalesceAssign6031], default => null };  // still reported
    $c = match ($t) { 'a' => [$obj?->next()->consume($chain6031 = 1), $chain6031], default => null };  // still reported
    return [$a, $b, $c];
}
/**
 * @template TInt6031 of int
 * @template TAny6031
 * @param TInt6031 $i
 * @param TAny6031 $any
 */
function addTemplate6031($i, $any, mixed $m): void {
    $x = $i + $m;
    $y = $any + $m;
    '@phan-debug-var $x';
    '@phan-debug-var $y';
}
/** @param list<int> $items */
function mergeIntKeyField6031(array $items): void {
    $m = array_merge(['name' => 'hello', 0 => 1], $items);
    echo intdiv($m['name'], 2);  // still reported: 'hello'
}

// Review round 3: everything in a receiver chain with `?->`, other than the innermost receiver, is conditional.
class Nullsafe6031 {
    public function next(): ?Nullsafe6031 { return null; }
    public function foo(): int { return 1; }
    public static function consume(int $x): int { return $x; }
}
function matchNullsafeChain6031(string $t, ?Nullsafe6031 $obj): array {
    $a = match ($t) { 'a' => [$obj?->{($dynName6031 = 'foo')}(), $dynName6031], default => null };  // still reported
    $b = match ($t) { 'a' => [$obj?->next()::consume($staticArg6031 = 1), $staticArg6031], default => null };  // still reported
    return [$a, $b];
}
/**
 * @param array<string,int> $byName6031
 * @param array<string,string> $extras6031
 */
function mergeStringKeyedLater6031(array $byName6031, array $extras6031): void {
    $m = array_merge(['name' => 'hello', 5 => 'kept'], $byName6031);
    echo intdiv($m[0], 2);  // still reported: 'kept', renumbered to 0
    $r = array_merge_recursive(['tags' => ['default']], $extras6031);
    '@phan-debug-var $r';
}

// Review round 4: array_merge_recursive() with an optional field, and the integer-keyed prefix of array_merge().
/**
 * @param array{x?:string} $optional6031
 * @param array<string,int> $ints6031
 * @param list<int> $list6031
 */
function mergeRound4_6031(array $optional6031, array $ints6031, array $list6031): void {
    $r = array_merge_recursive($optional6031, $ints6031);
    '@phan-debug-var $r';
    $m = array_merge(['name' => 'hello', 0 => 'kept'], $list6031);
    echo intdiv($m[0], 2);  // still reported: always 'kept'
    echo strlen($m[5]);  // still reported: an element of the list
}

/** @param array<int,int> $later */
function replaceKeepsIntKeys6031(array $later): void {
    // array_replace() does not renumber: the key -5 stays, so reading it is not an invalid offset.
    $r = array_replace(['name' => 'hello', -5 => 'kept'], $later);
    '@phan-debug-var $r';
    echo $r[-5];
}

// Review round 5: assignments in the offsets of assignment targets do not count.
function matchTargetOffset6031(string $t): mixed {
    return match ($t) { 'a' => ([$target6031[$offset6031 = 0]] = [$offset6031]), default => null };  // still reported
}
/**
 * @param array<string,array<string,int>> $nested6031
 */
function mergeRecursiveNested6031(array $nested6031): void {
    $m = array_merge_recursive(['cfg' => ['x' => 'hello']], $nested6031);
    '@phan-debug-var $m';
    $n = array_replace_recursive(['cfg' => ['x' => 'hello']], $nested6031);
    '@phan-debug-var $n';
}
/**
 * @param non-empty-list<string> $defaults6031
 * @param array<string,array{0:int}> $overrides6031
 */
function mergeShapeValues6031(array $defaults6031, array $overrides6031): void {
    $m = array_merge(['config' => $defaults6031], $overrides6031);
    $c = $m['config'][0];
    '@phan-debug-var $c';
}
/**
 * @param list<int> $intItems6031
 */
function mergeIntOnlyMiddle6031(array $intItems6031): void {
    $m = array_merge(['values' => ['one', 'two']], $intItems6031, ['name' => 'str']);
    echo intdiv($m['values'], 2);  // still reported: the shape of 'values' is kept
}

function matchTargetProperty6031(string $t, stdClass $obj): void {
    // PHP evaluates the right-hand side before the property name of a destructuring target: $x is read before it is assigned.
    $r = match ($t) {
        'a' => ([$obj->{$x = 'foo'}] = [$x]),
        default => null,
    };
    var_dump($r);
}
