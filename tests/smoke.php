<?php
/*
 * Smoke test of the PhpRedis (and igbinary) DLLs against a running Redis (CLI).
 *
 *   php.exe -d extension=igbinary -d extension=redis smoke.php [--host=127.0.0.1] [--port=6379] [--db=15]
 *   php.exe -d extension=redis smoke.php --no-igbinary [...]
 *
 * --no-igbinary tests the php_redis.dll built without igbinary: it expects no
 * igbinary serializer and checks everything else with PHP's serializer.
 *
 * Takes a few seconds. Exit code 0 = every check passed, 1 = a check failed,
 * 2 = no connection. It writes only keys starting with "smoke:" in the chosen
 * database and deletes them at the end; it never flushes a database or
 * changes the server's configuration. The Manual Build workflow runs it with
 * every zip against the Redis for Windows release named there.
 */
declare(strict_types=1);

const PREFIX = 'smoke:';

// PHP refuses to start a session once output has been sent, even on the CLI:
// hold all output until the end.
ob_start();

$opt = getopt('', ['host:', 'port:', 'db:', 'no-igbinary']);
$host = (string)($opt['host'] ?? '127.0.0.1');
$port = (int)($opt['port'] ?? 6379);
$db = (int)($opt['db'] ?? 15);
$wantIgbinary = !isset($opt['no-igbinary']);
$failed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $failed;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'ok    ' : 'FAIL  '), $what, $detail !== '' ? " ($detail)" : '', PHP_EOL;
}

function connect(string $host, int $port, int $db, array $options = []): Redis
{
    $r = new Redis();
    $r->connect($host, $port, 5.0);
    $r->select($db);
    foreach ($options as $k => $v) {
        $r->setOption($k, $v);
    }
    return $r;
}

echo 'PHP ', PHP_VERSION, ', ', PHP_ZTS ? 'thread-safe' : 'NTS', ', ', PHP_OS_FAMILY, PHP_EOL;
if (!extension_loaded('redis')) {
    check('redis extension loaded', false);
    exit(1);
}
echo 'PhpRedis ', phpversion('redis'), ', igbinary ', phpversion('igbinary') ?: 'not loaded', PHP_EOL;

try {
    $admin = connect($host, $port, $db);
} catch (Throwable $e) {
    ob_end_flush();
    fwrite(STDERR, "Cannot connect to Redis at $host:$port: {$e->getMessage()}\n");
    exit(2);
}
$server = $admin->info('server');
echo 'Redis ', $server['redis_version'] ?? '?', ' on ', $server['os'] ?? '?', " at $host:$port, db $db", PHP_EOL, PHP_EOL;

// A Laravel-like cached value: nested arrays and an object, compressible text.
$value = [
    'user' => ['id' => 42, 'name' => 'Test User', 'roles' => ['admin', 'editor'], 'active' => true, 'score' => 3.25],
    'items' => array_map(fn($i) => ['id' => $i, 'title' => "Item $i", 'price' => $i * 1.5], range(1, 50)),
    'html' => str_repeat('<div class="row"><span>cached fragment</span></div>', 40),
    'when' => new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC')),
    'null' => null,
];

$codecs = ['php + none' => [Redis::SERIALIZER_PHP, Redis::COMPRESSION_NONE, 0]];
$hasIgbinary = defined('Redis::SERIALIZER_IGBINARY');
if ($wantIgbinary) {
    check('igbinary serializer available', $hasIgbinary);
} else {
    check('no igbinary serializer (build without igbinary)', !$hasIgbinary);
}
$compressors = ['lzf' => 'COMPRESSION_LZF', 'lz4' => 'COMPRESSION_LZ4', 'zstd' => 'COMPRESSION_ZSTD'];
foreach ($compressors as $name => $const) {
    $ok = defined("Redis::$const");
    check("$name compression available", $ok);
    if ($ok) {
        $codecs["php + $name"] = [Redis::SERIALIZER_PHP, constant("Redis::$const"), $name === 'zstd' ? 1 : 0];
    }
}
if ($hasIgbinary) {
    $codecs['igbinary + none'] = [Redis::SERIALIZER_IGBINARY, Redis::COMPRESSION_NONE, 0];
    foreach ($compressors as $name => $const) {
        if (defined("Redis::$const")) {
            $codecs["igbinary + $name"] = [Redis::SERIALIZER_IGBINARY, constant("Redis::$const"), $name === 'zstd' ? 1 : 0];
        }
    }
}

$sizes = [];
try {
    // ------------------------------------------------------------ every serializer and compressor
    foreach ($codecs as $name => [$serializer, $compression, $level]) {
        $options = [Redis::OPT_SERIALIZER => $serializer, Redis::OPT_COMPRESSION => $compression];
        if ($level) {
            $options[Redis::OPT_COMPRESSION_LEVEL] = $level;
        }
        $r = connect($host, $port, $db, $options);
        $key = PREFIX . 'codec:' . str_replace([' + ', ' '], ['-', ''], $name);
        $r->setEx($key, 60, $value);
        $back = $r->get($key);
        $sizes[$name] = $admin->strlen($key);
        check("$name: round trip", $back == $value, $sizes[$name] . ' bytes stored');
        $r->mSet([$key . ':a' => [1, 'a'], $key . ':b' => ['b' => 2]]);
        check("$name: mset/mget", $r->mGet([$key . ':a', $key . ':b']) == [[1, 'a'], ['b' => 2]]);
        check("$name: _pack/_unpack", $r->_unpack($r->_pack($value)) == $value);
        $r->close();
    }
    if (isset($sizes['php + none'], $sizes['igbinary + none'])) {
        check('igbinary stores less than php', $sizes['igbinary + none'] < $sizes['php + none'], "{$sizes['igbinary + none']} < {$sizes['php + none']}");
    }
    foreach (array_keys($compressors) as $name) {
        if (isset($sizes["php + $name"])) {
            check("$name compresses", $sizes["php + $name"] < $sizes['php + none'], "{$sizes["php + $name"]} < {$sizes['php + none']}");
        }
    }

    // A value written compressed must not read back as plain data without it.
    if (defined('Redis::COMPRESSION_ZSTD')) {
        $serializer = $hasIgbinary ? Redis::SERIALIZER_IGBINARY : Redis::SERIALIZER_PHP;
        $w = connect($host, $port, $db, [Redis::OPT_SERIALIZER => $serializer, Redis::OPT_COMPRESSION => Redis::COMPRESSION_ZSTD]);
        $w->set(PREFIX . 'mismatch', $value);
        $plain = connect($host, $port, $db, [Redis::OPT_SERIALIZER => $serializer]);
        check('compressed value is not readable without compression', !is_array($plain->get(PREFIX . 'mismatch')));
        $w->close();
        $plain->close();
    }

    // ------------------------------------------------------------ what Laravel's cache, locks and rate limiter use
    $r = connect($host, $port, $db, [Redis::OPT_SERIALIZER => $hasIgbinary ? Redis::SERIALIZER_IGBINARY : Redis::SERIALIZER_PHP]);
    $plain = connect($host, $port, $db);
    $plain->del(PREFIX . 'counter');
    check('incrBy', $plain->incrBy(PREFIX . 'counter', 5) === 5 && $plain->incr(PREFIX . 'counter') === 6);
    $plain->expire(PREFIX . 'counter', 30);
    $ttl = $plain->ttl(PREFIX . 'counter');
    check('expire/ttl', $ttl > 0 && $ttl <= 30, "ttl $ttl");

    $owner = bin2hex(random_bytes(8));
    check('lock: SET NX EX acquires', $plain->set(PREFIX . 'lock', $owner, ['nx', 'ex' => 10]) === true);
    check('lock: second SET NX fails', $plain->set(PREFIX . 'lock', 'other', ['nx', 'ex' => 10]) === false);
    $release = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end";
    check('lock: Lua release by owner', $plain->eval($release, [PREFIX . 'lock', $owner], 1) === 1);

    $tx = $r->multi()->set(PREFIX . 'tx', ['a' => 1])->get(PREFIX . 'tx')->exec();
    check('MULTI/EXEC', is_array($tx) && $tx[0] === true && $tx[1] == ['a' => 1]);
    $pipe = $r->pipeline()->set(PREFIX . 'pipe', [1, 2, 3])->get(PREFIX . 'pipe')->exec();
    check('pipeline', is_array($pipe) && $pipe[1] == [1, 2, 3]);

    $r->sAdd(PREFIX . 'tags', 'a', 'b', 'c');
    check('sets', $plain->sCard(PREFIX . 'tags') === 3);
    $r->hMSet(PREFIX . 'hash', ['f1' => ['x' => 1], 'f2' => 'two']);
    check('hashes', $r->hGetAll(PREFIX . 'hash') == ['f1' => ['x' => 1], 'f2' => 'two']);

    // ------------------------------------------------------------ PHP sessions through the redis session handler
    ini_set('session.save_handler', 'redis');
    ini_set('session.save_path', "tcp://$host:$port?database=$db&prefix=" . PREFIX . 'sess:');
    ini_set('session.use_cookies', '0');
    ini_set('session.use_strict_mode', '0');
    ini_set('session.cache_limiter', '');
    if (extension_loaded('igbinary')) {
        ini_set('session.serialize_handler', 'igbinary');   // igbinary registers this handler
    }
    $sid = bin2hex(random_bytes(16));
    session_id($sid);
    check('session: start', session_start());
    $_SESSION['user_id'] = 42;
    $_SESSION['cart'] = ['a' => 1, 'b' => 2];
    session_write_close();
    check('session: stored in Redis', $plain->exists(PREFIX . 'sess:' . $sid) === 1, 'handler ' . ini_get('session.serialize_handler'));
    $_SESSION = [];
    session_id($sid);
    session_start();
    check('session: read back', ($_SESSION['user_id'] ?? null) === 42 && ($_SESSION['cart'] ?? null) === ['a' => 1, 'b' => 2]);
    session_destroy();
    check('session: destroy', $plain->exists(PREFIX . 'sess:' . $sid) === 0);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    // ------------------------------------------------------------ clean up our keys only
    $it = null;
    $deleted = 0;
    do {
        $keys = $admin->scan($it, PREFIX . '*', 500);
        if ($keys) {
            $deleted += $admin->del($keys);
        }
    } while ($it > 0);
    echo PHP_EOL, "Deleted $deleted smoke test keys.", PHP_EOL;
}

echo $failed === 0 ? 'All checks passed.' : "$failed check(s) FAILED.", PHP_EOL;
ob_end_flush();
exit($failed === 0 ? 0 : 1);
