<?php
namespace {
// An include of an optional file that is the first statement of an `if` checking that the same path exists:
// no PhanMissingRequireFile (the two forms of Laravel's public/index.php, with literal paths).
if (file_exists($maintenance = __DIR__ . '/6167_missing_maintenance.php')) {
    require $maintenance;
}
if (file_exists(__DIR__ . '/6167_missing_a.php')) {
    require __DIR__ . '/6167_missing_a.php';
}
if (\is_file(__DIR__ . '/6167_missing_b.php')) {
    include_once __DIR__ . '/6167_missing_b.php';
}
if (is_readable($local = __FILE__ . '.6167_missing_c.php')) {
    include $local;
}
function guarded_6167(): void {
    if (file_exists(__DIR__ . "/6167_missing_d.php")) {
        require_once __DIR__ . '/6167_missing_d.php';
    }
}

// Everything else is still reported.
require __DIR__ . '/6167_missing_unguarded.php';
if (file_exists(__DIR__ . '/6167_missing_other.php')) {
    require __DIR__ . '/6167_missing_different.php';
}
if (file_exists(__DIR__ . '/6167_missing_e.php')) {
    echo "exists\n";
} else {
    require __DIR__ . '/6167_missing_e.php';
}
if (!file_exists(__DIR__ . '/6167_missing_f.php')) {
    require __DIR__ . '/6167_missing_f.php';
}
function early_return_6167(): void {
    if (!file_exists(__DIR__ . '/6167_missing_g.php')) {
        return;
    }
    require __DIR__ . '/6167_missing_g.php';
}
function short_circuit_6167(bool $flag): mixed {
    !file_exists(__DIR__ . '/6167_missing_h.php') || require __DIR__ . '/6167_missing_h.php';
    file_exists(__DIR__ . '/6167_missing_i.php') && require __DIR__ . '/6167_missing_i.php';
    if ($flag && file_exists(__DIR__ . '/6167_missing_j.php')) {
        require __DIR__ . '/6167_missing_j.php';
    }
    return file_exists(__DIR__ . '/6167_missing_k.php') ? require __DIR__ . '/6167_missing_k.php' : [];
}
if (file_exists(__DIR__ . '/6167_missing_l.php')) {
    $cb = function (): void {
        require __DIR__ . '/6167_missing_l.php';
    };
    $cb();
}
if (file_exists(__DIR__ . '/6167_missing_m.php')) {
    if (PHP_OS !== '') {
        require __DIR__ . '/6167_missing_m.php';
    }
}
if (file_exists(filename: __DIR__ . '/6167_missing_n.php')) {
    require __DIR__ . '/6167_missing_n.php';
}
// Form (b) with the include not the first statement, or with the variable assigned again before the include
if (file_exists($o = __DIR__ . '/6167_missing_o.php')) {
    echo "loading\n";
    require $o;
}
if (file_exists($p = __FILE__)) {
    $p = __DIR__ . '/6167_missing_p.php';
    require $p;
}
// Variables, constants and class constants in the path
function variable_6167(): void {
    $q = __DIR__ . '/6167_missing_q.php';
    if (file_exists($q)) {
        require $q;
    }
}
const PATH_6167 = __DIR__ . '/6167_missing_s.php';
if (file_exists(PATH_6167)) {
    require PATH_6167;
}
class Loader6167 {
    const PATH = __DIR__ . '/6167_missing_t.php';
    /** @var string */
    public $path = __DIR__ . '/6167_missing_u.php';
    public function load(): void {
        if (file_exists(static::PATH)) {
            require self::PATH;
        }
        if (file_exists(self::PATH)) {
            require self::PATH;
        }
        $this->path = __FILE__;
        if (file_exists($this->path)) {
            $this->path = __DIR__ . '/6167_missing_u.php';
            require $this->path;
        }
    }
}
}

namespace NS6167 {
    function file_exists(string $p): bool { return $p !== ''; }
    // Still reported: this calls NS6167\file_exists()
    if (file_exists(__DIR__ . '/6167_missing_v.php')) {
        require __DIR__ . '/6167_missing_v.php';
    }
    if (\file_exists(__DIR__ . '/6167_missing_w.php')) {
        require __DIR__ . '/6167_missing_w.php';
    }
}

