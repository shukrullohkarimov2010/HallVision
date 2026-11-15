<?php

declare(strict_types=1);

/**
 * `make init`: copies .env.example -> .env (if absent) and fills empty secrets.
 * Runs with the local PHP CLI.
 * Existing non-empty values are never overwritten.
 */
$root = dirname(__DIR__, 2);
$example = $root.'/.env.example';
$target = $root.'/.env';

if (! file_exists($target)) {
    copy($example, $target);
    echo ".env created from .env.example\n";
} else {
    // append keys that appeared in .env.example after .env was created
    $have = [];
    foreach (file($target, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        if (preg_match('/^([A-Z0-9_]+)=/', $l, $m)) {
            $have[$m[1]] = true;
        }
    }
    $add = [];
    foreach (file($example, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        if (preg_match('/^([A-Z0-9_]+)=/', $l, $m) && ! isset($have[$m[1]])) {
            $add[] = $l;
        }
    }
    if ($add) {
        file_put_contents($target, "\n".implode("\n", $add)."\n", FILE_APPEND);
    }
}

$b64url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
$alnum = static function (int $len): string {
    $chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
    }

    return $out;
};

$generators = [
    'APP_KEY' => static fn () => 'base64:'.base64_encode(random_bytes(32)),
    'DB_PASSWORD' => static fn () => $alnum(24),
    'REVERB_APP_KEY' => static fn () => $alnum(20),
    'REVERB_APP_SECRET' => static fn () => $alnum(32),
    'AWS_ACCESS_KEY_ID' => static fn () => 'hv'.$alnum(10),
    'AWS_SECRET_ACCESS_KEY' => static fn () => $alnum(32),
    'AI_SERVICE_KEY' => static fn () => bin2hex(random_bytes(24)),
    'METRICS_TOKEN' => static fn () => bin2hex(random_bytes(16)),
    'SUPERADMIN_EMAIL' => static fn () => 'admin@hallvision.local',
    'SUPERADMIN_PASSWORD' => static fn () => $alnum(16),
];

$lines = file($target, FILE_IGNORE_NEW_LINES) ?: [];
$values = [];
foreach ($lines as $line) {
    if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $m)) {
        $values[$m[1]] = $m[2];
    }
}

$updates = [];
foreach ($generators as $key => $gen) {
    if (($values[$key] ?? '') === '') {
        $updates[$key] = $gen();
    }
}

// VAPID (P-256) keys for Web Push
if (($values['VAPID_PUBLIC_KEY'] ?? '') === '' || ($values['VAPID_PRIVATE_KEY'] ?? '') === '') {
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if ($key !== false) {
        $ec = openssl_pkey_get_details($key)['ec'] ?? null;
        if ($ec) {
            $pad = static fn (string $v): string => str_pad($v, 32, "\0", STR_PAD_LEFT);
            $updates['VAPID_PUBLIC_KEY'] = $b64url("\x04".$pad($ec['x']).$pad($ec['y']));
            $updates['VAPID_PRIVATE_KEY'] = $b64url($pad($ec['d']));
        }
    }
}

foreach ($lines as $i => $line) {
    if (preg_match('/^([A-Z0-9_]+)=/', $line, $m) && isset($updates[$m[1]])) {
        $lines[$i] = $m[1].'='.$updates[$m[1]];
        unset($updates[$m[1]]);
    }
}
foreach ($updates as $k => $v) {
    $lines[] = $k.'='.$v;
}

file_put_contents($target, implode("\n", $lines)."\n");
if (is_dir($root.'/backend')) {
    copy($target, $root.'/backend/.env');
}
echo "secrets generated; .env copied to backend/.env\n";
