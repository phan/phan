<?php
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
