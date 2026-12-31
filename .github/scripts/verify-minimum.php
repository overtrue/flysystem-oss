<?php
// Usage: php verify-minimum.php <package>=<expected version> [...]
$installed = json_decode(file_get_contents('vendor/composer/installed.json'), true);
$versions = [];
foreach ($installed['packages'] as $p) {
    $versions[$p['name']] = ltrim($p['version'], 'v');
}
$status = 0;
foreach (array_slice($argv, 1) as $arg) {
    [$package, $expected] = explode('=', $arg, 2);
    $actual = $versions[$package] ?? 'not installed';
    if ($actual === $expected) {
        echo "OK: $package installed minimum $actual\n";
    } else {
        fwrite(STDERR, "::error::$package: expected declared minimum $expected, installed $actual\n");
        $status = 1;
    }
}
exit($status);
