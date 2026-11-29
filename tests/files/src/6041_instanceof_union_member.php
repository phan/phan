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
