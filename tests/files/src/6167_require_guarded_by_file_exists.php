<?php
namespace {
// An include of an optional file is only reached where the code checked that the same path exists:
// no PhanMissingRequireFile for the include itself.
if (file_exists($maintenance = __DIR__ . '/6167_missing_maintenance.php')) {
    require $maintenance;
}
if (file_exists(__DIR__ . '/6167_missing_a.php')) {
    require __DIR__ . '/6167_missing_a.php';
}

function guarded_6167(bool $flag, int $i): array {
    $local = __DIR__ . '/6167_missing_local.php';
    if ($flag && is_file($local)) {
        include_once $local;
    } elseif (is_readable(__DIR__ . '/6167_missing_b.php')) {
        include __DIR__ . '/6167_missing_b.php';
    }
    is_readable(__DIR__ . '/6167_missing_c.php') && require_once __DIR__ . '/6167_missing_c.php';
    if ($i > 0) {
        if (!file_exists(__DIR__ . '/6167_missing_d.php')) {
            throw new RuntimeException('missing');
        }
        require __DIR__ . '/6167_missing_d.php';
    }
    foreach ([1, 2] as $_) {
        if (!\file_exists(__DIR__ . '/6167_missing_e.php') || $flag) {
            continue;
        }
        if ($i > 1) {
            require __DIR__ . '/6167_missing_e.php';
        }
    }
    $config = __DIR__ . '/6167_missing_config.php';
    return file_exists($config) ? require $config : [];
}

function early_return_6167(): void {
    if (!file_exists(__DIR__ . '/6167_missing_f.php')) {
        return;
    }
    require __DIR__ . '/6167_missing_f.php';
}

// These must still be reported.
function reported_6167(bool $flag, string $unknown): mixed {
    require __DIR__ . '/6167_missing_unguarded.php';
    if (file_exists(__DIR__ . '/6167_missing_other.php')) {
        require __DIR__ . '/6167_missing_different.php';
    }
    if (file_exists(__DIR__ . '/6167_missing_g.php')) {
        echo "exists\n";
    } else {
        require __DIR__ . '/6167_missing_g.php';
    }
    if (!file_exists(__DIR__ . '/6167_missing_h.php')) {
        require __DIR__ . '/6167_missing_h.php';
    }
    if (file_exists($unknown)) {
        require __DIR__ . '/6167_missing_i.php';
    }
    if (file_exists(__DIR__ . '/6167_missing_j.php')) {
        $cb = function (): void {
            require __DIR__ . '/6167_missing_j.php';
        };
        $cb();
    }
    if ($flag || file_exists(__DIR__ . '/6167_missing_k.php')) {
        require __DIR__ . '/6167_missing_k.php';
    }
    // The path of this include cannot be resolved: not checked, as before
    if (file_exists($unknown)) {
        require $unknown;
    }
    return file_exists(__DIR__ . '/6167_missing_l.php') ? [] : require __DIR__ . '/6167_missing_l.php';
}

function more_6167(string $param): void {
    !file_exists(__DIR__ . '/6167_missing_m.php') || require __DIR__ . '/6167_missing_m.php';
    if (is_file(filename: __DIR__ . '/6167_missing_n.php')) {
        require __DIR__ . '/6167_missing_n.php';
    }
    $once = __DIR__ . '/6167_missing_o.php';
    if (!file_exists($once)) {
        return;
    }
    require $once;
    // The path cannot be resolved: not checked
    if (file_exists($param)) {
        require $param;
    }
}

// Still reported: the variable of the check is assigned again before the include
function reassigned_6167(): void {
    $p = __FILE__;
    if (!file_exists($p)) {
        return;
    }
    $p = __DIR__ . '/6167_missing_p.php';
    require $p;
}

function reassigned_in_branch_6167(): void {
    $f = __FILE__;
    if (file_exists($f)) {
        $f = __DIR__ . '/6167_missing_q.php';
        require $f;
    }
}

// In the global scope, a variable that the file assigns once outside of the check may have another value
// at the check (from the file that includes this one): still reported
$t = __FILE__;
if (file_exists($t)) {
    $t = __DIR__ . '/6167_missing_r.php';
    require $t;
}
$cfg = __DIR__ . '/6167_missing_s.php';
$config_6167 = file_exists($cfg) ? require $cfg : [];

// Still reported: a property, a static property or an array element may have another value at the include
class Loader6167 {
    /** @var string */
    public $path = __DIR__ . '/6167_missing_x.php';
    /** @var string */
    public static $static_path = __DIR__ . '/6167_missing_y.php';
    /** @var array{file:string} */
    public $paths = ['file' => __DIR__ . '/6167_missing_z.php'];

    public function load(): void {
        if (file_exists($this->path)) {
            $this->path = __DIR__ . '/6167_missing_x.php';
            require $this->path;
        }
        if (file_exists(self::$static_path)) {
            self::$static_path = __DIR__ . '/6167_missing_y.php';
            require self::$static_path;
        }
        $paths = ['file' => __DIR__ . '/6167_missing_z.php'];
        if (file_exists($paths['file'])) {
            require $paths['file'];
        }
    }
}

// Still reported: `goto` can skip the check
function goto_6167(): void {
    goto load;
    if (!file_exists(__DIR__ . '/6167_missing_goto.php')) {
        return;
    }
    load:
    require __DIR__ . '/6167_missing_goto.php';
}
}

namespace NS6167 {
    function file_exists(string $p): bool { return $p !== ''; }
    function ns_6167(): void {
        // Still reported: this calls NS6167\file_exists()
        if (file_exists(__DIR__ . '/6167_missing_t.php')) {
            require __DIR__ . '/6167_missing_t.php';
        }
        if (\file_exists(__DIR__ . '/6167_missing_u.php')) {
            require __DIR__ . '/6167_missing_u.php';
        }
    }
}

namespace NS6167b {
    use function file_exists as path_exists;
    use function NS6167\file_exists;
    function alias_6167(): void {
        if (path_exists(__DIR__ . '/6167_missing_v.php')) {
            require __DIR__ . '/6167_missing_v.php';
        }
        // Still reported: this calls NS6167\file_exists()
        if (file_exists(__DIR__ . '/6167_missing_w.php')) {
            require __DIR__ . '/6167_missing_w.php';
        }
    }
}
