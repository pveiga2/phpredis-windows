<?php
// Self-check of a fresh build, run by build-phpredis.ps1 with the official
// php.exe of the same flavour:
//   php -n -d extension_dir=<ext> -d extension=igbinary -d extension=redis selfcheck.php <nts|ts> <redis version> <igbinary version>
//   php -n -d extension_dir=<ext> -d extension=redis selfcheck.php <nts|ts> <redis version> -
// "-" as igbinary version = the php_redis.dll built without igbinary: it must
// load on its own and must not offer the igbinary serializer.
// Needs no Redis server. Exit code 0 = all checks passed.

$flavour = $argv[1] ?? '';
$wantRedis = $argv[2] ?? '';
$wantIgbinary = $argv[3] ?? '';
$withIgbinary = $wantIgbinary !== '-';
$failed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $failed;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'ok    ' : 'FAIL  '), $what, $detail !== '' ? " ($detail)" : '', PHP_EOL;
}

echo 'PHP ', PHP_VERSION, ', ', PHP_ZTS ? 'thread-safe' : 'NTS', ', ', PHP_OS_FAMILY, ' ', PHP_INT_SIZE * 8, '-bit', PHP_EOL;

check('thread safety matches the flavour', ($flavour === 'ts') === (bool) PHP_ZTS, $flavour);
check('redis loaded', extension_loaded('redis'));
if ($withIgbinary) {
    check('igbinary loaded', extension_loaded('igbinary'));
} else {
    check('igbinary not loaded (build without igbinary)', !extension_loaded('igbinary'));
}
if (!extension_loaded('redis') || ($withIgbinary && !extension_loaded('igbinary'))) {
    exit(1);
}
check('redis version', phpversion('redis') === $wantRedis, phpversion('redis'));
if ($withIgbinary) {
    check('igbinary version', phpversion('igbinary') === $wantIgbinary, phpversion('igbinary'));
}

// What the build switched on, as PhpRedis reports it (same as php --ri redis).
ob_start();
(new ReflectionExtension('redis'))->info();
$info = strip_tags(ob_get_clean());
preg_match('/Available serializers\s*=>\s*(.+)/', $info, $s);
preg_match('/Available compression\s*=>\s*(.+)/', $info, $c);
$serializers = array_map('trim', explode(',', $s[1] ?? ''));
$compression = array_map('trim', explode(',', $c[1] ?? ''));
check('serializer php', in_array('php', $serializers, true), implode(', ', $serializers));
if ($withIgbinary) {
    check('serializer igbinary', in_array('igbinary', $serializers, true), implode(', ', $serializers));
} else {
    check('no serializer igbinary', !in_array('igbinary', $serializers, true), implode(', ', $serializers));
}
foreach (['lzf', 'zstd', 'lz4'] as $name) {
    check("compression $name", in_array($name, $compression, true), implode(', ', $compression));
}
foreach (['COMPRESSION_LZF', 'COMPRESSION_ZSTD', 'COMPRESSION_LZ4'] as $const) {
    check("Redis::$const defined", defined("Redis::$const"));
}
check($withIgbinary ? 'Redis::SERIALIZER_IGBINARY defined' : 'Redis::SERIALIZER_IGBINARY not defined', defined('Redis::SERIALIZER_IGBINARY') === $withIgbinary);
// PhpRedis's own session handler (session.save_handler = redis).
ob_start();
(new ReflectionExtension('session'))->info();
$sessionInfo = strip_tags(ob_get_clean());
preg_match('/Registered save handlers\s*=>\s*(.+)/', $sessionInfo, $h);
check('session save handler "redis" registered', in_array('redis', preg_split('/\s+/', trim($h[1] ?? '')), true), trim($h[1] ?? ''));

// igbinary round trip through the DLL's own functions.
if ($withIgbinary) {
    $value = ['id' => 42, 'name' => "Caf\u{e9} \u{1F600}", 'tags' => ['a', 'b'], 'when' => 1734567890.5, 'nested' => ['x' => null, 'y' => true]];
    $packed = igbinary_serialize($value);
    check('igbinary round trip', igbinary_unserialize($packed) === $value, strlen($packed) . ' bytes vs ' . strlen(serialize($value)) . ' with serialize()');
}

exit($failed === 0 ? 0 : 1);
