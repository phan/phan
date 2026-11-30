<?php
interface JobA6041 { public function run(string $data): void; }
interface JobB6041 { public function run(): void; }
interface JobC6041 { public function other(): void; }
class BaseA6041 {}
class BaseB6041 {}
class SubB6041 extends BaseB6041 {}

function execJob6041(JobA6041|JobB6041 $job): void {
    if ($job instanceof JobB6041) {
        '@phan-debug-var $job';
        $job->run();
    } else {
        '@phan-debug-var $job';
        $job->run('x');
    }
}

function execJobEarlyReturn6041(JobA6041|JobB6041 $job): void {
    if (!$job instanceof JobB6041) {
        '@phan-debug-var $job';
        return;
    }
    '@phan-debug-var $job';
    $job->run();
}

// The asserted type is not a member of the union: the intersection is kept.
function onlyA6041(JobA6041 $job): void {
    if ($job instanceof JobB6041) {
        '@phan-debug-var $job';
    } else {
        '@phan-debug-var $job';
    }
}

function threeMembers6041(JobA6041|JobB6041|JobC6041 $job): void {
    if ($job instanceof JobB6041) {
        '@phan-debug-var $job';
        $job->run();
    }
}

function nullable6041(?JobA6041 $a, ?JobB6041 $b): void {
    $job = rand(0, 1) ? $a : $b;
    if ($job instanceof JobB6041) {
        '@phan-debug-var $job';
        $job->run();
    }
}

function classes6041(BaseA6041|BaseB6041 $x): void {
    if ($x instanceof BaseB6041) {
        '@phan-debug-var $x';
    }
}

// A subclass of the asserted type does not make the intersection redundant.
function subclass6041(JobA6041|SubB6041 $x): void {
    if ($x instanceof BaseB6041) {
        '@phan-debug-var $x';
    }
}

class Entity6041 {}
/** @template T of Entity6041 */
interface CreateHook6041 { public function process(Entity6041 $e, int $params): void; }
/** @template T of Entity6041 */
interface SaveHook6041 { public function process(Entity6041 $e): void; }

/** @return (CreateHook6041<Entity6041>|?SaveHook6041<Entity6041>)[] */
function hookList6041(): array { return []; }

// Generic union members: the asserted class with template parameters is already in the union.
function runHooks6041(Entity6041 $e): void {
    foreach (hookList6041() as $hook) {
        if ($hook instanceof SaveHook6041) {
            '@phan-debug-var $hook';
            $hook->process($e);
            continue;
        }
        '@phan-debug-var $hook';
        $hook->process($e, 1);
    }
}

interface Marker6041 {}
/** @template T */
class Box6041 {
    /** @return T */
    public function get() { throw new RuntimeException(); }
}

// An intersection that was already in the union is not dropped: Box6041<string> must stay.
/** @param (Marker6041&Box6041<string>)|Box6041<int> $x */
function existingIntersection6041(object $x): void {
    if ($x instanceof Box6041) {
        '@phan-debug-var $x';
        $v = $x->get();
        '@phan-debug-var $v';
        echo $v;
    }
}

// The created intersection `Marker6041&Box6041` is kept: a class extending Box6041<string> could implement Marker6041.
/** @param Marker6041|Box6041<int> $x */
function concreteTemplateArgument6041(object $x): void {
    if ($x instanceof Box6041) {
        '@phan-debug-var $x';
    }
}

// Box6041<mixed> is any Box6041: the intersection is dropped.
/** @param Marker6041|Box6041<mixed> $x */
function mixedTemplateArgument6041(object $x): void {
    if ($x instanceof Box6041) {
        '@phan-debug-var $x';
    }
}

// Constrained arguments are restrictions: the intersection is kept.
/** @param Marker6041|Box6041<non-null-mixed> $x */
function nonNullMixedTemplateArgument6041(object $x): void {
    if ($x instanceof Box6041) {
        '@phan-debug-var $x';
    }
}

/**
 * @template U
 * @param Marker6041|Box6041<U[]> $x
 * @param U $u
 */
function nestedTemplateArgument6041(object $x, $u): void {
    if ($x instanceof Box6041) {
        '@phan-debug-var $x';
    }
}

/**
 * @template U
 * @param Marker6041|Box6041<U> $x
 * @param U $u
 */
function topLevelTemplateArgument6041(object $x, $u): void {
    if ($x instanceof Box6041) {
        '@phan-debug-var $x';
    }
}
