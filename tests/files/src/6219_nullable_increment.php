<?php

namespace NS6219;

class Uploader {
    const MAX = 3;

    public ?int $count = null;
    public ?float $ratio = null;
    public ?array $list = null;

    public function upload(string $name, ?int $retry = 1): void {
        if ($retry <= self::MAX) {
            $this->upload($name, $retry++);
        }
    }

    public function incrementProperties(): void {
        $this->count++;
        ++$this->count;
        $this->ratio++;
        $this->list++;  // still reported: array
    }

    public function decrementProperties(): void {
        $this->count--;  // still reported: null-- has no effect and warns since PHP 8.3
    }
}

function test_params(?int $i, ?float $f, ?string $s, ?bool $b, ?array $a, ?\stdClass $o): void {
    $i++;
    '@phan-debug-var $i';
    ++$f;
    '@phan-debug-var $f';
    $s++;
    // still reported
    $b++;
    $a++;
    $o++;
}

function test_decrement(?int $i, ?float $f): void {
    // still reported: null-- has no effect and warns since PHP 8.3
    $i--;
    --$f;
}

function test_variables(bool $flag): void {
    $x = $flag ? 2 : null;
    $x++;
    '@phan-debug-var $x';
    $y = null;
    $y++;
    '@phan-debug-var $y';
    $z = $flag ? [] : null;
    $z++;  // still reported
}
