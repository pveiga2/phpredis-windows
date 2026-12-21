<?php
/*
 * Redis web-app cache test page (local use only).
 *
 * Checks that a running Redis server and our PhpRedis build behave the way a
 * Laravel web app expects for caching and sessions: get/put, TTL and expiry,
 * atomic counters, locks (incl. Laravel's Lua release with packed owners),
 * transactions, pipelines, sets/sorted sets, SCAN, serializers and
 * compression, large values, throughput and PhpRedis native sessions.
 *
 * Safety: every key this page writes starts with "rbtest:" and lives in the
 * chosen test database (default 15). Cleanup deletes only rbtest:* keys in that
 * database. It never runs FLUSHDB, FLUSHALL or CONFIG.
 *
 * Serve with serve-phpinfo.bat (php -S 127.0.0.1:8085), then open
 * http://127.0.0.1:8085/redis-test.php
 */
declare(strict_types=1);

const PREFIX = 'rbtest:';
set_time_limit(180);

function h(mixed $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Refuse form posts from other web sites (the page listens on 127.0.0.1, but a
// page in your browser could still post to it).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (($site !== '' && $site !== 'same-origin' && $site !== 'none')
        || ($origin !== '' && $origin !== 'null' && parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '') !== $host)) {
        http_response_code(403);
        exit('Cross-site request refused.');
    }
}

// ------------------------------------------------------------ settings
$cfg = [
    'host' => trim((string)($_POST['host'] ?? '127.0.0.1')),
    'port' => (int)($_POST['port'] ?? 6379),
    'db' => (int)($_POST['db'] ?? 15),
    'password' => (string)($_POST['password'] ?? ''),
    'timeout' => (float)($_POST['timeout'] ?? 2.0),
    'iterations' => max(3, min(200, (int)($_POST['iterations'] ?? 20))),
    'zstd_level' => max(1, min(19, (int)($_POST['zstd_level'] ?? 3))),
    'zstd_levels' => array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,]+/', (string)($_POST['zstd_levels'] ?? '1,3'))), fn($l) => $l >= 1 && $l <= 19))) ?: [3],
    'keep' => isset($_POST['keep']),
    'sample_db' => ($_POST['sample_db'] ?? '') === '' ? -1 : max(-1, min(15, (int)$_POST['sample_db'])),
    'sample_pattern' => (string)($_POST['sample_pattern'] ?? '*') ?: '*',
    'sample_max' => max(1, min(2000, (int)($_POST['sample_max'] ?? 200))),
];
if ($cfg['port'] < 1 || $cfg['port'] > 65535) { $cfg['port'] = 6379; }
if ($cfg['db'] < 0 || $cfg['db'] > 15) { $cfg['db'] = 15; }
if ($cfg['timeout'] <= 0 || $cfg['timeout'] > 30) { $cfg['timeout'] = 2.0; }

$groups = [
    'server' => 'Connection and server',
    'basics' => 'Cache basics (get, put, many, forget)',
    'ttl' => 'Expiry (TTL)',
    'counters' => 'Atomic counters (increment, rate limiting)',
    'locks' => 'Locks (Cache::lock)',
    'tx' => 'Transactions and pipelines',
    'sets' => 'Sets, sorted sets and SCAN (cache tags)',
    'serial' => 'Benchmark: serializer × compression',
    'large' => 'Large values',
    'speed' => 'Throughput',
    'session' => 'PHP native sessions (PhpRedis save handler)',
];
$action = (string)($_POST['action'] ?? '');
$selected = $action === 'run' ? array_values(array_intersect(array_keys($groups), (array)($_POST['groups'] ?? []))) : array_keys($groups);

// ------------------------------------------------------------ helpers
final class Fail extends RuntimeException {}

function check(bool $cond, string $msg): void
{
    if (!$cond) { throw new Fail($msg); }
}

function rconnect(array $cfg, array $opts = []): Redis
{
    $r = new Redis();
    $r->connect($cfg['host'], $cfg['port'], $cfg['timeout'], null, 0, $cfg['timeout']);
    if ($cfg['password'] !== '') { $r->auth($cfg['password']); }
    $r->select($cfg['db']);
    foreach ($opts as $k => $v) {
        if (!$r->setOption($k, $v)) { throw new Fail("setOption($k) refused"); }
    }
    return $r;
}

/** Serializer and compression choices this PhpRedis build offers. */
function serializers(): array
{
    $s = ['php' => Redis::SERIALIZER_PHP];
    if (defined('Redis::SERIALIZER_IGBINARY')) { $s['igbinary'] = Redis::SERIALIZER_IGBINARY; }
    return $s;
}
function compressions(): array
{
    $c = ['none' => Redis::COMPRESSION_NONE];
    foreach (['lzf', 'lz4', 'zstd'] as $n) {
        $const = 'Redis::COMPRESSION_' . strtoupper($n);
        if (defined($const)) { $c[$n] = constant($const); }
    }
    return $c;
}
/** Benchmark combinations: name => [serializer, compression, level]. php + none is PhpRedis's default (the baseline). */
function codecs(array $zstdLevels): array
{
    $list = [];
    foreach (serializers() as $sName => $s) {
        foreach (compressions() as $cName => $c) {
            if ($cName === 'zstd') {
                foreach ($zstdLevels as $l) { $list["$sName + zstd-$l"] = [$s, $c, $l]; }
            } else {
                $list["$sName + $cName"] = [$s, $c, 0];
            }
        }
    }
    return $list;
}
function codecOpts(int $ser, int $comp, int $zstdLevel): array
{
    $o = [Redis::OPT_SERIALIZER => $ser, Redis::OPT_COMPRESSION => $comp];
    if (defined('Redis::COMPRESSION_ZSTD') && $comp === Redis::COMPRESSION_ZSTD) { $o[Redis::OPT_COMPRESSION_LEVEL] = $zstdLevel; }
    return $o;
}

function fmtBytes(int|float $b): string
{
    if ($b >= 1048576) { return sprintf('%.2f MB', $b / 1048576); }
    if ($b >= 1024) { return sprintf('%.1f KB', $b / 1024); }
    return $b . ' B';
}
function us(int $ns): string { return number_format($ns / 1000, 0) . ' µs'; }
function ms(int $ns): string { return number_format($ns / 1e6, 1) . ' ms'; }
function median(array $a): int { sort($a); $n = count($a); return (int)($n % 2 ? $a[intdiv($n, 2)] : ($a[$n / 2 - 1] + $a[$n / 2]) / 2); }

function cleanup(Redis $raw): int
{
    $raw->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);
    $n = 0;
    $it = null;
    while ($keys = $raw->scan($it, PREFIX . '*', 500)) {
        $n += (int)$raw->unlink($keys);
    }
    return $n;
}

/** A set of real values read from another database; benchmarked as one payload. */
final class SampleSet
{
    public function __construct(public array $values) {}
}

/**
 * Read up to $max string keys from $db (read only: SCAN, TYPE, GET) and turn the
 * stored bytes back into PHP values. Laravel without a PhpRedis serializer stores
 * serialize() output (numbers as plain text), so unserialize() recovers the value.
 * allowed_classes=false: no app classes are loaded and no magic methods run;
 * objects become __PHP_Incomplete_Class, which both serializers store by name.
 */
function sampleValues(array $cfg): array
{
    $src = rconnect(array_merge($cfg, ['db' => $cfg['sample_db']]));
    $src->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);
    $vals = [];
    $kinds = ['serialized' => 0, 'number' => 0, 'other string' => 0];
    $bytes = 0;
    $it = null;
    while (count($vals) < $cfg['sample_max'] && ($keys = $src->scan($it, $cfg['sample_pattern'], 200))) {
        foreach ($keys as $k) {
            if (count($vals) >= $cfg['sample_max']) { break; }
            if (str_starts_with($k, PREFIX) || $src->type($k) !== Redis::REDIS_STRING) { continue; }
            $b = $src->get($k);
            if (!is_string($b)) { continue; }
            $bytes += strlen($b);
            if (is_numeric($b)) { $vals[] = $b; $kinds['number']++; continue; }
            $v = @unserialize($b, ['allowed_classes' => false]);
            if ($v !== false || $b === 'b:0;') { $vals[] = $v; $kinds['serialized']++; }
            else { $vals[] = $b; $kinds['other string']++; }
        }
    }
    return [$vals, $kinds, $bytes];
}

/** Test payloads that look like what a Laravel app caches. */
class DemoModel
{
    public function __construct(
        public int $id = 0,
        public string $name = '',
        public string $email = '',
        public array $attributes = [],
        public ?string $updatedAt = null,
    ) {}
}
function payloads(): array
{
    mt_srand(42);
    $small = ['id' => 123, 'name' => 'Example Ltd', 'roles' => ['admin', 'editor'], 'active' => true, 'score' => 12.5, 'updated_at' => '2026-12-19T23:00:00Z',
        'settings' => ['locale' => 'de_DE', 'timezone' => 'Europe/Berlin', 'currency' => 'EUR', 'items_per_page' => 25, 'notifications' => ['mail' => true, 'sms' => false]],
        'permissions' => ['orders.view', 'orders.edit', 'customers.view', 'customers.edit', 'reports.view', 'invoices.view', 'invoices.create', 'products.view'],
        'menu' => [['label' => 'Dashboard', 'route' => 'dashboard'], ['label' => 'Orders', 'route' => 'orders.index'], ['label' => 'Customers', 'route' => 'customers.index'], ['label' => 'Reports', 'route' => 'reports.index']]];
    $rows = [];
    for ($i = 1; $i <= 200; $i++) {
        $rows[] = ['id' => $i, 'name' => 'Customer ' . $i, 'email' => "customer$i@example.com", 'city' => ['Lisboa', 'Porto', 'Berlin', 'Hamburg'][$i % 4],
            'balance' => mt_rand(0, 1000000) / 100, 'active' => (bool)($i % 3), 'created_at' => date('c', 1700000000 + $i * 3600)];
    }
    $models = [];
    for ($i = 1; $i <= 50; $i++) {
        $models[] = new DemoModel($i, 'User ' . $i, "user$i@example.com", ['locale' => 'de', 'theme' => 'dark', 'flags' => [1, 2, 3]], '2026-12-19 12:00:00');
    }
    $html = '';
    for ($i = 1; $i <= 3600; $i++) {
        $html .= '<tr class="row"><td>' . $i . '</td><td>Product ' . $i . '</td><td>' . number_format(mt_rand(100, 99999) / 100, 2) . " EUR</td><td><a href=\"/products/$i\">details</a></td></tr>\n";
    }
    return [
        'small array (~1 KB)' => $small,
        '200 DB rows (~30 KB)' => $rows,
        '50 model objects' => $models,
        'rendered HTML (~300 KB)' => $html,
    ];
}

// ------------------------------------------------------------ test runner
$results = [];   // group => list of [status, name, detail, ns]
$matrix = [];    // serializer/compression results
$serverInfo = null;
$fatal = null;

function t(string $group, string $name, callable $fn): void
{
    global $results;
    $t0 = hrtime(true);
    try {
        $r = $fn();
        [$status, $detail] = is_array($r) ? $r : ['pass', (string)$r];
    } catch (Fail $e) {
        [$status, $detail] = ['fail', $e->getMessage()];
    } catch (Throwable $e) {
        [$status, $detail] = ['fail', get_class($e) . ': ' . $e->getMessage()];
    }
    $results[$group][] = [$status, $name, $detail, hrtime(true) - $t0];
}

if ($action === 'run' || $action === 'cleanup') {
    try {
        $raw = rconnect($cfg);
    } catch (Throwable $e) {
        $fatal = "Could not connect to {$cfg['host']}:{$cfg['port']} (db {$cfg['db']}): " . $e->getMessage();
    }
}

if ($action === 'cleanup' && !$fatal) {
    $deleted = cleanup($raw);
    $results['cleanup'][] = ['pass', 'Delete rbtest:* keys', "$deleted key(s) deleted in database {$cfg['db']}", 0];
    $groups['cleanup'] = 'Cleanup';
}

if ($action === 'run' && !$fatal) {
    $p = PREFIX;
    $raw->del($p . 'probe');

    // ---------------------------------------------------- server
    if (in_array('server', $selected, true)) {
        t('server', 'Connect and PING', function () use ($cfg) {
            $t0 = hrtime(true);
            $r = rconnect($cfg);
            $conn = hrtime(true) - $t0;
            $t1 = hrtime(true);
            $pong = $r->ping();
            $rtt = hrtime(true) - $t1;
            check($pong === true || $pong === '+PONG' || $pong === 'PONG', 'unexpected PING reply: ' . var_export($pong, true));
            return 'connect ' . us($conn) . ', PING round trip ' . us($rtt);
        });
        t('server', 'Server info', function () use ($raw, &$serverInfo) {
            $serverInfo = $raw->info();
            check(is_array($serverInfo) && isset($serverInfo['redis_version']), 'INFO returned nothing');
            return ['info', 'Redis ' . $serverInfo['redis_version'] . ', ' . ($serverInfo['os'] ?? '?') . ', ' . ($serverInfo['arch_bits'] ?? '?') . '-bit, mode ' . ($serverInfo['redis_mode'] ?? '?') . ', up ' . ($serverInfo['uptime_in_days'] ?? '?') . ' day(s)'];
        });
        t('server', 'Memory limit and eviction policy', function () use (&$serverInfo) {
            $max = (int)($serverInfo['maxmemory'] ?? 0);
            $pol = (string)($serverInfo['maxmemory_policy'] ?? '?');
            $used = (string)($serverInfo['used_memory_human'] ?? '?');
            $d = "used $used, maxmemory " . ($max ? fmtBytes($max) : 'none') . ", policy $pol";
            if ($max === 0) { return ['warn', "$d. No memory limit: the cache can grow until the machine runs out of memory. Set maxmemory in redis.conf."]; }
            if ($pol === 'noeviction') { return ['warn', "$d. When memory is full, writes fail (cache put and session save errors) instead of evicting old keys."]; }
            if (str_starts_with($pol, 'allkeys')) { return ['warn', "$d. Any key can be evicted, including sessions stored in the same Redis. Consider volatile-lru, or a separate instance or database policy for sessions."]; }
            return ['info', $d];
        });
        t('server', 'Persistence', function () use ($raw) {
            $i = $raw->info('persistence');
            $d = 'RDB last save ' . ($i['rdb_last_bgsave_status'] ?? '?') . ', changes since save ' . ($i['rdb_changes_since_last_save'] ?? '?') . ', AOF ' . (($i['aof_enabled'] ?? '0') === '1' || ($i['aof_enabled'] ?? 0) === 1 ? 'on' : 'off');
            if (($i['rdb_last_bgsave_status'] ?? 'ok') !== 'ok') { return ['warn', "$d. The last background save failed: sessions would be lost on restart."]; }
            return ['info', $d];
        });
        t('server', 'Test database', function () use ($raw, $cfg) {
            $n = $raw->dbSize();
            $d = "database {$cfg['db']} holds $n key(s) before the run";
            if ($cfg['db'] === 0) { return ['warn', "$d. Database 0 is usually the app's own database; prefer 15 for tests."]; }
            return ['info', $d];
        });
    }

    // ---------------------------------------------------- basics
    if (in_array('basics', $selected, true)) {
        t('basics', 'put / get a string', function () use ($raw, $p) {
            check($raw->set($p . 'str', 'hello') === true, 'SET failed: ' . $raw->getLastError());
            check($raw->get($p . 'str') === 'hello', 'GET returned something else');
            return 'SET then GET returned the same value';
        });
        t('basics', 'Binary-safe values', function () use ($raw, $p) {
            $v = random_bytes(4096) . "\0\r\n\0";
            $raw->set($p . 'bin', $v);
            check($raw->get($p . 'bin') === $v, 'binary value changed in Redis');
            return '4 KB of random bytes incl. NUL and CRLF came back unchanged';
        });
        t('basics', 'Unicode text', function () use ($raw, $p) {
            $v = 'Olá, Grüße, Ελληνικά, 日本語, emoji 🚀';
            $raw->set($p . 'utf8', $v);
            check($raw->get($p . 'utf8') === $v, 'UTF-8 value changed');
            return 'UTF-8 text came back unchanged';
        });
        t('basics', 'Missing key', function () use ($raw, $p) {
            $v = $raw->get($p . 'does-not-exist');
            check($v === false, 'expected false for a missing key, got ' . var_export($v, true));
            return 'GET of a missing key returns false (Laravel turns it into null)';
        });
        t('basics', 'putMany / many (MSET / MGET)', function () use ($raw, $p) {
            $data = [];
            for ($i = 0; $i < 20; $i++) { $data[$p . "many:$i"] = "value $i"; }
            check($raw->mSet($data) === true, 'MSET failed');
            $keys = array_keys($data);
            $keys[] = $p . 'many:missing';
            $got = $raw->mGet($keys);
            check(count($got) === 21, 'MGET returned ' . count($got) . ' values');
            check(array_slice($got, 0, 20) === array_values($data), 'MGET values differ');
            check($got[20] === false, 'missing key in MGET is not false');
            return '20 keys written in one MSET, read back in one MGET; the missing key came back as false';
        });
        t('basics', 'forget (DEL / UNLINK) and has (EXISTS)', function () use ($raw, $p) {
            $raw->set($p . 'del1', 'x');
            $raw->set($p . 'del2', 'x');
            check((int)$raw->exists($p . 'del1') === 1, 'EXISTS should be 1');
            check((int)$raw->del($p . 'del1') === 1, 'DEL should delete 1 key');
            check((int)$raw->unlink($p . 'del2') === 1, 'UNLINK should delete 1 key');
            check((int)$raw->exists($p . 'del1', $p . 'del2') === 0, 'keys still exist');
            return 'DEL and UNLINK removed the keys';
        });
        t('basics', 'Cache::add (SET NX)', function () use ($raw, $p) {
            check($raw->set($p . 'add', 'first', ['nx', 'ex' => 60]) === true, 'first SET NX should succeed');
            check($raw->set($p . 'add', 'second', ['nx', 'ex' => 60]) === false, 'second SET NX should fail');
            check($raw->get($p . 'add') === 'first', 'value was overwritten');
            return 'only the first add() wins';
        });
    }

    // ---------------------------------------------------- ttl
    if (in_array('ttl', $selected, true)) {
        t('ttl', 'put with TTL (SETEX)', function () use ($raw, $p) {
            $raw->setex($p . 'ttl', 120, 'v');
            $ttl = $raw->ttl($p . 'ttl');
            check($ttl >= 118 && $ttl <= 120, "TTL is $ttl, expected about 120");
            return "TTL $ttl s";
        });
        t('ttl', 'Key expires on time', function () use ($raw, $p) {
            $raw->set($p . 'expire', 'v', ['px' => 700]);
            check($raw->get($p . 'expire') === 'v', 'value missing right after SET');
            usleep(1000000);
            check($raw->get($p . 'expire') === false, 'value still there after its TTL');
            return 'value with a 700 ms TTL was gone after 1 s';
        });
        t('ttl', 'forever (no TTL), EXPIRE and PERSIST', function () use ($raw, $p) {
            $raw->set($p . 'forever', 'v');
            check($raw->ttl($p . 'forever') === -1, 'key without TTL should report -1');
            $raw->expire($p . 'forever', 30);
            check($raw->ttl($p . 'forever') > 0, 'EXPIRE did not set a TTL');
            $raw->persist($p . 'forever');
            check($raw->ttl($p . 'forever') === -1, 'PERSIST did not remove the TTL');
            check($raw->ttl($p . 'nope') === -2, 'missing key should report -2');
            return 'TTL -1 without expiry, EXPIRE sets one, PERSIST removes it, -2 for a missing key';
        });
        t('ttl', 'Overwrite resets the TTL', function () use ($raw, $p) {
            $raw->setex($p . 'reset', 60, 'a');
            $raw->set($p . 'reset', 'b');
            check($raw->ttl($p . 'reset') === -1, 'plain SET should clear the TTL');
            return 'a plain SET clears the old TTL (Laravel always passes a TTL on put)';
        });
    }

    // ---------------------------------------------------- counters
    if (in_array('counters', $selected, true)) {
        t('counters', 'increment / decrement', function () use ($raw, $p) {
            check($raw->incr($p . 'cnt') === 1, 'INCR on a missing key should give 1');
            check($raw->incrBy($p . 'cnt', 5) === 6, 'INCRBY 5 should give 6');
            check($raw->decr($p . 'cnt') === 5, 'DECR should give 5');
            check(abs($raw->incrByFloat($p . 'cnt', 0.5) - 5.5) < 1e-9, 'INCRBYFLOAT should give 5.5');
            return '1, 6, 5, 5.5 as expected';
        });
        t('counters', 'Atomic under 1000 increments', function () use ($raw, $p) {
            $pipe = $raw->pipeline();
            for ($i = 0; $i < 1000; $i++) { $pipe->incr($p . 'atomic'); }
            $pipe->exec();
            check((int)$raw->get($p . 'atomic') === 1000, 'counter is ' . $raw->get($p . 'atomic'));
            return 'counter reached exactly 1000';
        });
        t('counters', 'Rate limiter pattern keeps its window', function () use ($raw, $p) {
            $k = $p . 'limiter';
            $raw->set($k, 0, ['nx', 'ex' => 60]);
            for ($i = 0; $i < 5; $i++) { $raw->incr($k); }
            $ttl = $raw->ttl($k);
            check((int)$raw->get($k) === 5, 'hits should be 5');
            check($ttl > 0 && $ttl <= 60, "INCR lost the window TTL ($ttl)");
            return "5 hits counted, window TTL still $ttl s";
        });
        t('counters', 'Numbers with a serializer (pack_ignore_numbers)', function () use ($cfg, $p) {
            $ser = serializers();
            $s = $ser['igbinary'] ?? $ser['php'];
            $name = isset($ser['igbinary']) ? 'igbinary' : 'php';
            $r = rconnect($cfg, [Redis::OPT_SERIALIZER => $s]);
            $r->set($p . 'num', 5);
            $plain = $r->incr($p . 'num');
            $r->clearLastError();
            if (!defined('Redis::OPT_PACK_IGNORE_NUMBERS')) {
                return ['info', "with $name, INCR on a serialized 5 gives " . var_export($plain, true) . '; this PhpRedis has no OPT_PACK_IGNORE_NUMBERS'];
            }
            $r->setOption(Redis::OPT_PACK_IGNORE_NUMBERS, true);
            $r->set($p . 'num2', 5);
            $ignored = $r->incr($p . 'num2');
            check($ignored === 6, 'with OPT_PACK_IGNORE_NUMBERS, INCR should give 6, got ' . var_export($ignored, true));
            $d = "$name: INCR on a stored 5 gives " . var_export($plain, true) . ' without pack_ignore_numbers, 6 with it';
            return $plain === 6 ? $d : ['info', "$d. Laravel's increment() stores numbers itself, but if the app puts a number and then increments it, this option matters."];
        });
    }

    // ---------------------------------------------------- locks
    if (in_array('locks', $selected, true)) {
        $release = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end";
        t('locks', 'Acquire (SET NX PX) and block a second owner', function () use ($raw, $p) {
            check($raw->set($p . 'lock', 'owner-a', ['nx', 'px' => 10000]) === true, 'first acquire failed');
            check($raw->set($p . 'lock', 'owner-b', ['nx', 'px' => 10000]) === false, 'second owner got the lock');
            $pttl = $raw->pttl($p . 'lock');
            check($pttl > 0 && $pttl <= 10000, "lock PTTL is $pttl");
            return "owner-a holds the lock, owner-b was refused, PTTL $pttl ms";
        });
        t('locks', 'Release only by the owner (Lua)', function () use ($raw, $p, $release) {
            $raw->set($p . 'lock2', 'owner-a', ['nx', 'px' => 10000]);
            $wrong = $raw->eval($release, [$p . 'lock2', 'owner-b'], 1);
            check($wrong === 0, 'wrong owner released the lock: ' . var_export($wrong, true) . ' ' . $raw->getLastError());
            $right = $raw->eval($release, [$p . 'lock2', 'owner-a'], 1);
            check($right === 1, 'owner could not release: ' . var_export($right, true) . ' ' . $raw->getLastError());
            return 'EVAL works; wrong owner got 0, right owner 1';
        });
        t('locks', 'Lock expires on its own', function () use ($raw, $p) {
            $raw->set($p . 'lock3', 'a', ['nx', 'px' => 500]);
            usleep(700000);
            check($raw->set($p . 'lock3', 'b', ['nx', 'px' => 500]) === true, 'lock did not expire');
            return 'a 500 ms lock could be taken again after 700 ms';
        });
        t('locks', 'Laravel-style release with serializer and compression', function () use ($cfg, $p, $release) {
            $ser = serializers();
            $comp = compressions();
            $sName = isset($ser['igbinary']) ? 'igbinary' : 'php';
            $cName = array_key_last($comp);
            $r = rconnect($cfg, codecOpts($ser[$sName], $comp[$cName], $cfg['zstd_level']));
            $owner = 'owner-' . bin2hex(random_bytes(8));
            check($r->set($p . 'lock4', $owner, ['nx', 'px' => 10000]) === true, 'acquire failed');
            check($r->get($p . 'lock4') === $owner, 'get() of the owner did not unpack');
            check(method_exists($r, '_pack'), 'this PhpRedis has no _pack()');
            $plain = $r->eval($release, [$p . 'lock4', $owner], 1);
            $packed = $r->eval($release, [$p . 'lock4', $r->_pack($owner)], 1);
            check($packed === 1, 'release with _pack(owner) failed: ' . var_export($packed, true));
            return "$sName + $cName: a plain owner string does not match (" . var_export($plain, true) . '), _pack(owner) releases it (1), as Laravel does';
        });
    }

    // ---------------------------------------------------- transactions
    if (in_array('tx', $selected, true)) {
        t('tx', 'MULTI / EXEC', function () use ($raw, $p) {
            $res = $raw->multi()->set($p . 'tx', '10')->incrBy($p . 'tx', 5)->get($p . 'tx')->exec();
            check($res === [true, 15, '15'], 'unexpected EXEC result: ' . json_encode($res));
            return 'three commands ran as one transaction: ' . json_encode($res);
        });
        t('tx', 'WATCH aborts on a concurrent change', function () use ($raw, $cfg, $p) {
            $raw->set($p . 'watch', 'a');
            $raw->watch($p . 'watch');
            $other = rconnect($cfg);
            $other->set($p . 'watch', 'changed');
            $res = $raw->multi()->set($p . 'watch', 'mine')->exec();
            check($res === false || $res === null, 'EXEC should abort, got ' . json_encode($res));
            check($raw->get($p . 'watch') === 'changed', 'the other client\'s write was lost');
            return 'EXEC returned ' . var_export($res, true) . ' and kept the other client\'s value';
        });
        t('tx', 'Pipeline of 500 commands', function () use ($raw, $p) {
            $pipe = $raw->pipeline();
            for ($i = 0; $i < 250; $i++) { $pipe->set($p . "pipe:$i", (string)$i); $pipe->get($p . "pipe:$i"); }
            $res = $pipe->exec();
            check(count($res) === 500, 'pipeline returned ' . count($res) . ' replies');
            check($res[1] === '0' && $res[499] === '249', 'pipeline replies out of order');
            return '500 replies in order';
        });
    }

    // ---------------------------------------------------- sets
    if (in_array('sets', $selected, true)) {
        t('sets', 'Sets (SADD / SMEMBERS / SREM)', function () use ($raw, $p) {
            check($raw->sAdd($p . 'set', 'a', 'b', 'c', 'a') === 3, 'SADD should add 3 unique members');
            $m = $raw->sMembers($p . 'set');
            sort($m);
            check($m === ['a', 'b', 'c'], 'SMEMBERS: ' . json_encode($m));
            check($raw->sRem($p . 'set', 'b') === 1, 'SREM failed');
            return 'unique members kept, SREM works';
        });
        t('sets', 'Sorted sets by expiry time (tag index)', function () use ($raw, $p) {
            $now = time();
            $raw->zAdd($p . 'tag', $now - 10, $p . 'expired', $now + 60, $p . 'live1', -1, $p . 'forever', $now + 120, $p . 'live2');
            $expired = $raw->zRangeByScore($p . 'tag', '0', (string)$now);
            check($expired === [$p . 'expired'], 'expired members: ' . json_encode($expired));
            check($raw->zRemRangeByScore($p . 'tag', '0', (string)$now) === 1, 'ZREMRANGEBYSCORE should remove 1');
            check($raw->zCard($p . 'tag') === 3, 'ZCARD should be 3');
            return 'found and pruned the expired entry, 3 left';
        });
        t('sets', 'SCAN finds keys by pattern', function () use ($raw, $p) {
            for ($i = 0; $i < 300; $i++) { $raw->set($p . "scan:$i", '1', ['ex' => 120]); }
            $raw->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);
            $found = [];
            $it = null;
            while ($keys = $raw->scan($it, $p . 'scan:*', 100)) { foreach ($keys as $k) { $found[$k] = true; } }
            check(count($found) === 300, 'SCAN found ' . count($found) . ' of 300 keys');
            return 'all 300 keys found with SCAN MATCH';
        });
    }

    // ---------------------------------------------------- serializers / compression
    if (in_array('serial', $selected, true)) {
        t('serial', 'Available in this PhpRedis build', function () {
            return ['info', 'PhpRedis ' . phpversion('redis') . (extension_loaded('igbinary') ? ', igbinary ' . phpversion('igbinary') : ', no igbinary')
                . '; serializers: ' . implode(', ', array_keys(serializers())) . '; compression: ' . implode(', ', array_keys(compressions()))];
        });
        $loads = payloads();
        if ($cfg['sample_db'] >= 0) {
            $sample = null;
            t('serial', "Real values from database {$cfg['sample_db']} (read only)", function () use ($cfg, &$sample) {
                [$vals, $kinds, $bytes] = sampleValues($cfg);
                if (!$vals) { return ['warn', "no string keys matching '{$cfg['sample_pattern']}' found; skipped"]; }
                $sample = $vals;
                $k = implode(', ', array_map(fn($n, $c) => "$c $n", array_keys($kinds), $kinds));
                return ['info', count($vals) . ' keys read (' . $k . '), ' . fmtBytes($bytes) . ' as stored there now. Nothing was written to that database.'];
            });
            if ($sample) { $loads['real sample: ' . count($sample) . " keys from db {$cfg['sample_db']}"] = new SampleSet($sample); }
        }
        $benchStart = hrtime(true);
        foreach (codecs($cfg['zstd_levels']) as $codec => [$s, $c, $lvl]) {
            t('serial', "Round trip: $codec", function () use ($cfg, $raw, $p, $s, $c, $lvl, $codec, $loads, &$matrix) {
                $r = rconnect($cfg, codecOpts($s, $c, $lvl ?: $cfg['zstd_level']));
                $notes = [];
                foreach ($loads as $label => $value) {
                    $set = $value instanceof SampleSet ? $value->values : [$value];
                    $base = $p . 'codec:' . str_replace(' ', '', $codec) . ':';
                    $w = $rd = $pk = $up = [];
                    $bad = 0;
                    for ($i = 0; $i < $cfg['iterations']; $i++) {
                        $tp = $tu = $tw = $tr = 0;
                        foreach ($set as $n => $v) {
                            // Client CPU only: serialize + compress, and back.
                            $t0 = hrtime(true);
                            $packed = $r->_pack($v);
                            $t1 = hrtime(true);
                            $r->_unpack($packed);
                            $t2 = hrtime(true);
                            // Full round trip through Redis.
                            $r->set($base . $n, $v);
                            $t3 = hrtime(true);
                            $back = $r->get($base . $n);
                            $t4 = hrtime(true);
                            $tp += $t1 - $t0; $tu += $t2 - $t1; $tw += $t3 - $t2; $tr += $t4 - $t3;
                            if ($i === 0 && $back != $v) { $bad++; }
                        }
                        $pk[] = $tp; $up[] = $tu; $w[] = $tw; $rd[] = $tr;
                    }
                    check($bad === 0, "$label: $bad value(s) came back different");
                    $size = 0;
                    $sp = $raw->pipeline();
                    foreach ($set as $n => $_) { $sp->strlen($base . $n); }
                    foreach ($sp->exec() as $len) { $size += (int)$len; }
                    $matrix[$label][$codec] = ['size' => $size, 'pack' => median($pk), 'unpack' => median($up), 'write' => median($w), 'read' => median($rd)];
                    $notes[] = "$label " . fmtBytes($size);
                }
                return 'equal after round trip; stored: ' . implode(', ', $notes);
            });
        }
        $benchSeconds = (hrtime(true) - $benchStart) / 1e9;
        t('serial', 'Reading with the wrong settings', function () use ($cfg, $p) {
            $ser = serializers();
            if (!isset($ser['igbinary'])) { return ['info', 'skipped, no igbinary']; }
            $a = rconnect($cfg, [Redis::OPT_SERIALIZER => $ser['igbinary']]);
            $a->set($p . 'mismatch', ['a' => 1]);
            $b = rconnect($cfg, [Redis::OPT_SERIALIZER => Redis::SERIALIZER_PHP]);
            $v = $b->get($p . 'mismatch');
            return ['info', 'a value written with igbinary and read with the php serializer comes back as ' . (is_string($v) ? 'raw bytes' : var_export($v, true))
                . '. Changing serializer or compression on a running application makes existing keys unreadable: clear the cache when switching.'];
        });
    }

    // ---------------------------------------------------- large values
    if (in_array('large', $selected, true)) {
        foreach ([1, 8] as $mb) {
            t('large', "$mb MB value", function () use ($raw, $p, $mb) {
                $v = random_bytes($mb * 1048576);
                $t0 = hrtime(true);
                check($raw->set($p . "large:$mb", $v, ['ex' => 60]) === true, 'SET failed: ' . $raw->getLastError());
                $t1 = hrtime(true);
                $back = $raw->get($p . "large:$mb");
                $t2 = hrtime(true);
                check($back === $v, 'value changed');
                return 'write ' . ms($t1 - $t0) . ', read ' . ms($t2 - $t1);
            });
        }
    }

    // ---------------------------------------------------- throughput
    if (in_array('speed', $selected, true)) {
        t('speed', '2000 × SET + GET, one at a time', function () use ($raw, $p) {
            $t0 = hrtime(true);
            for ($i = 0; $i < 2000; $i++) { $raw->set($p . 'speed', 'value'); $raw->get($p . 'speed'); }
            $ns = hrtime(true) - $t0;
            return ['info', number_format(4000 / ($ns / 1e9)) . ' commands/s (' . us(intdiv($ns, 4000)) . ' per command)'];
        });
        t('speed', '4000 commands in one pipeline', function () use ($raw, $p) {
            $t0 = hrtime(true);
            $pipe = $raw->pipeline();
            for ($i = 0; $i < 2000; $i++) { $pipe->set($p . "speedp:$i", 'value'); $pipe->get($p . "speedp:$i"); }
            $pipe->exec();
            $ns = hrtime(true) - $t0;
            return ['info', number_format(4000 / ($ns / 1e9)) . ' commands/s'];
        });
        t('speed', 'MGET of 100 keys', function () use ($raw, $p) {
            $keys = [];
            for ($i = 0; $i < 100; $i++) { $keys[] = $p . "speedp:$i"; }
            $t0 = hrtime(true);
            for ($i = 0; $i < 100; $i++) { $raw->mGet($keys); }
            return ['info', us(intdiv(hrtime(true) - $t0, 100)) . ' per MGET of 100 keys'];
        });
    }

    // ---------------------------------------------------- sessions
    if (in_array('session', $selected, true)) {
        t('session', 'Write and read a session', function () use ($cfg, $raw, $p) {
            check(session_status() !== PHP_SESSION_DISABLED, 'sessions are disabled');
            $path = 'tcp://' . $cfg['host'] . ':' . $cfg['port'] . '?database=' . $cfg['db'] . '&prefix=' . rawurlencode($p . 'sess:') . '&timeout=' . $cfg['timeout']
                . ($cfg['password'] !== '' ? '&auth=' . rawurlencode($cfg['password']) : '');
            ini_set('session.save_handler', 'redis');
            ini_set('session.save_path', $path);
            $locking = ini_set('redis.session.locking_enabled', '1') !== false;
            $opts = ['use_cookies' => 0, 'use_strict_mode' => 0, 'cache_limiter' => '', 'use_trans_sid' => 0];
            $id = 'rbtest' . bin2hex(random_bytes(12));
            session_id($id);
            check(session_start($opts), 'session_start failed');
            $_SESSION['user_id'] = 42;
            $_SESSION['cart'] = ['sku-1' => 2, 'sku-9' => 1];
            $lockSeen = (int)$raw->exists($p . 'sess:' . $id . '_LOCK') === 1;
            session_write_close();
            $stored = $raw->get($p . 'sess:' . $id);
            check(is_string($stored) && str_contains($stored, 'user_id'), 'session data not found in Redis');
            $ttl = $raw->ttl($p . 'sess:' . $id);
            $max = (int)ini_get('session.gc_maxlifetime');
            check($ttl > 0 && $ttl <= $max, "session TTL $ttl, expected up to $max");
            $_SESSION = [];
            session_id($id);
            session_start($opts + ['read_and_close' => true]);
            check(($_SESSION['user_id'] ?? null) === 42 && ($_SESSION['cart']['sku-1'] ?? null) === 2, 'session data did not come back');
            session_id($id);
            session_start($opts);
            session_destroy();
            check((int)$raw->exists($p . 'sess:' . $id) === 0, 'session_destroy did not delete the key');
            return "stored, TTL $ttl s (gc_maxlifetime $max), read back, destroyed; lock key while open: "
                . ($locking ? ($lockSeen ? 'yes' : 'no') : 'locking not configurable')
                . '. Laravel does not use this handler (it stores sessions through its cache store), so this matters only for plain PHP apps.';
        });
    }

    if (!$cfg['keep']) {
        $deleted = cleanup($raw);
        $results['cleanup'][] = ['info', 'Delete rbtest:* keys', "$deleted test key(s) deleted from database {$cfg['db']}", 0];
        $groups['cleanup'] = 'Cleanup';
    }
}

$counts = ['pass' => 0, 'fail' => 0, 'warn' => 0, 'info' => 0];
foreach ($results as $rows) { foreach ($rows as $row) { $counts[$row[0]]++; } }

// ------------------------------------------------------------ save run results
// Each test run is saved to ..\logs\redis-test\ (JSON + benchmark CSV) so it can be
// compared later. Only settings, test names, statuses, sizes and timings are saved:
// no cache values, no key names from the app, no password. Playground actions are not saved.
$savedTo = null;
$saveError = null;
if ($action === 'run') {
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'redis-test';
    $stamp = gmdate('Ymd-His') . 'Z';
    for ($n = 2; file_exists("$dir/$stamp.json"); $n++) { $stamp = gmdate('Ymd-His') . "Z-$n"; }
    $run = [
        'time_utc' => gmdate('c'),
        'php' => PHP_VERSION . (PHP_ZTS ? ' TS' : ' NTS') . ' ' . PHP_OS_FAMILY . ' ' . (PHP_INT_SIZE * 8) . '-bit',
        'phpredis' => phpversion('redis') ?: null,
        'igbinary' => phpversion('igbinary') ?: null,
        'settings' => [
            'host' => $cfg['host'], 'port' => $cfg['port'], 'db' => $cfg['db'], 'password_set' => $cfg['password'] !== '',
            'iterations' => $cfg['iterations'], 'zstd_levels' => $cfg['zstd_levels'], 'zstd_level' => $cfg['zstd_level'],
            'groups' => $selected, 'sample_db' => $cfg['sample_db'] >= 0 ? $cfg['sample_db'] : null,
            'sample_max' => $cfg['sample_max'], 'keep_keys' => $cfg['keep'],
        ],
        'error' => $fatal,
        'server' => $serverInfo ? array_intersect_key($serverInfo, array_flip(['redis_version', 'redis_build_id', 'os', 'arch_bits', 'redis_mode',
            'multiplexing_api', 'uptime_in_seconds', 'connected_clients', 'used_memory', 'used_memory_peak', 'maxmemory', 'maxmemory_policy',
            'mem_fragmentation_ratio', 'rdb_last_bgsave_status', 'aof_enabled'])) : null,
        'summary' => $counts,
        'benchmark_seconds' => isset($benchSeconds) ? round($benchSeconds, 2) : null,
        'results' => [],
        'benchmark' => [],
    ];
    foreach ($results as $g => $rows) {
        foreach ($rows as [$st, $name, $detail, $ns]) {
            $run['results'][] = ['group' => $g, 'status' => $st, 'test' => $name, 'detail' => $detail, 'ms' => round($ns / 1e6, 2)];
        }
    }
    $csv = "payload,codec,stored_bytes,pack_ns,unpack_ns,write_ns,read_ns\n";
    foreach ($matrix as $label => $rows) {
        foreach ($rows as $codec => $m) {
            $run['benchmark'][] = ['payload' => $label, 'codec' => $codec] + $m;
            $csv .= '"' . $label . '",' . $codec . ',' . $m['size'] . ',' . $m['pack'] . ',' . $m['unpack'] . ',' . $m['write'] . ',' . $m['read'] . "\n";
        }
    }
    try {
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) { throw new RuntimeException("cannot create $dir"); }
        $json = json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents("$dir/$stamp.json", $json . "\n") === false) { throw new RuntimeException("cannot write $dir\\$stamp.json"); }
        if ($matrix && file_put_contents("$dir/$stamp-benchmark.csv", $csv) === false) { throw new RuntimeException("cannot write the CSV"); }
        $savedTo = $dir . DIRECTORY_SEPARATOR . $stamp . '.json' . ($matrix ? ' (+ -benchmark.csv)' : '');
    } catch (Throwable $e) {
        $saveError = 'Could not save the results: ' . $e->getMessage();
    }
}

// ------------------------------------------------------------ playground
$play = null;
if ($action === 'play') {
    try {
        $ser = serializers() + ['none' => Redis::SERIALIZER_NONE];
        $comp = compressions();
        $sName = array_key_exists($_POST['p_ser'] ?? '', $ser) ? $_POST['p_ser'] : 'php';
        $cName = array_key_exists($_POST['p_comp'] ?? '', $comp) ? $_POST['p_comp'] : 'none';
        $key = PREFIX . 'play:' . preg_replace('/[^A-Za-z0-9:_\-.]/', '_', (string)($_POST['p_key'] ?? 'demo'));
        $text = (string)($_POST['p_value'] ?? '');
        $json = json_decode($text, true);
        $value = ($_POST['p_json'] ?? '') === '1' && json_last_error() === JSON_ERROR_NONE ? $json : $text;
        $ttl = (int)($_POST['p_ttl'] ?? 0);
        $r = rconnect($cfg, codecOpts($ser[$sName], $comp[$cName], $cfg['zstd_level']));
        $raw = rconnect($cfg);
        $op = (string)($_POST['p_op'] ?? 'set');
        if ($op === 'set') {
            $ok = $ttl > 0 ? $r->setex($key, $ttl, $value) : $r->set($key, $value);
            if (!$ok) { throw new RuntimeException('SET failed: ' . $r->getLastError()); }
        } elseif ($op === 'del') {
            $r->del($key);
        }
        $bytes = $raw->get($key);
        $play = [
            'key' => $key,
            'codec' => "$sName + $cName",
            'value' => $bytes === false ? null : $r->get($key),
            'raw' => $bytes,
            'ttl' => $raw->ttl($key),
        ];
    } catch (Throwable $e) {
        $play = ['error' => $e->getMessage()];
    }
}

// ------------------------------------------------------------ page
$sel = fn(string $name, string $cur, array $opts) => implode('', array_map(fn($o) => '<option' . ($o === $cur ? ' selected' : '') . '>' . h($o) . '</option>', $opts));
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Redis cache test</title>
<style>
 body { font: 14px/1.45 system-ui, sans-serif; margin: 0; background: #f6f7f9; color: #1d2330; }
 header { background: #1d2330; color: #fff; padding: 14px 24px; }
 header h1 { margin: 0; font-size: 18px; }
 header p { margin: 4px 0 0; color: #b8c0cc; font-size: 13px; }
 main { padding: 16px 24px 40px; max-width: 1200px; }
 section { background: #fff; border: 1px solid #dde1e7; border-radius: 8px; padding: 14px 16px; margin-bottom: 16px; }
 h2 { font-size: 15px; margin: 0 0 10px; }
 h3 { font-size: 13px; margin: 14px 0 6px; color: #4a5361; }
 label { margin-right: 14px; white-space: nowrap; }
 input[type=text], input[type=number], input[type=password], select, textarea { font: inherit; padding: 3px 6px; border: 1px solid #c4cad3; border-radius: 4px; }
 input[type=number] { width: 70px; }
 .groups label { display: inline-block; margin: 4px 14px 4px 0; }
 button { font: inherit; padding: 6px 14px; border-radius: 5px; border: 1px solid #2a5bd7; background: #2a5bd7; color: #fff; cursor: pointer; }
 button.secondary { background: #fff; color: #2a5bd7; }
 table { border-collapse: collapse; width: 100%; }
 th, td { text-align: left; padding: 5px 8px; border-bottom: 1px solid #eceff3; vertical-align: top; }
 th { font-weight: 600; color: #4a5361; font-size: 13px; }
 td.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
 .badge { display: inline-block; min-width: 38px; text-align: center; border-radius: 4px; padding: 1px 6px; font-size: 12px; font-weight: 600; }
 .pass { background: #dff3e4; color: #17622e; } .fail { background: #fbe0e0; color: #9b1c1c; }
 .warn { background: #fff1d6; color: #7a4d00; } .info { background: #e3ecfb; color: #234a8f; }
 .summary span { margin-right: 10px; }
 .error { background: #fbe0e0; color: #9b1c1c; padding: 10px 12px; border-radius: 6px; }
 code, pre { font-family: ui-monospace, Consolas, monospace; font-size: 12.5px; }
 pre { background: #f3f4f6; padding: 8px; border-radius: 5px; overflow: auto; max-height: 260px; margin: 6px 0; }
 .muted { color: #6b7380; }
 .best { font-weight: 700; }
</style>
</head>
<body>
<header>
 <h1>Redis web-app cache test</h1>
 <p>PHP <?= h(PHP_VERSION) ?> <?= PHP_ZTS ? 'TS' : 'NTS' ?> · PhpRedis <?= h(phpversion('redis') ?: 'not loaded') ?> · igbinary <?= h(phpversion('igbinary') ?: 'not loaded') ?> · keys use the prefix <code><?= h(PREFIX) ?></code> and are deleted after each run</p>
</header>
<main>
<?php if (!extension_loaded('redis')): ?>
 <p class="error">The redis extension is not loaded. Check php.ini.</p>
<?php endif; ?>

<form method="post">
<section>
 <h2>Server</h2>
 <label>Host <input type="text" name="host" value="<?= h($cfg['host']) ?>" size="14"></label>
 <label>Port <input type="number" name="port" value="<?= h($cfg['port']) ?>"></label>
 <label>Test database <input type="number" name="db" min="0" max="15" value="<?= h($cfg['db']) ?>"></label>
 <label>Password <input type="password" name="password" value="<?= h($cfg['password']) ?>" size="10" autocomplete="off"></label>
 <label>Timeout (s) <input type="number" name="timeout" step="0.5" value="<?= h($cfg['timeout']) ?>"></label>
 <p class="muted">Use a database your app doesn't use. 15 is the default here; Laravel uses 0 for default and 1 for cache unless configured otherwise.</p>
</section>

<section>
 <h2>Tests</h2>
 <div class="groups">
 <?php foreach ($groups as $k => $label): if ($k === 'cleanup') continue; ?>
  <label><input type="checkbox" name="groups[]" value="<?= h($k) ?>"<?= in_array($k, $selected, true) ? ' checked' : '' ?>> <?= h($label) ?></label>
 <?php endforeach; ?>
 </div>
 <p>
  <label>Timing iterations <input type="number" name="iterations" min="3" max="200" value="<?= h($cfg['iterations']) ?>"></label>
  <label>Zstd levels to benchmark <input type="text" name="zstd_levels" size="6" value="<?= h(implode(',', $cfg['zstd_levels'])) ?>"></label>
  <label>Zstd level for locks and playground <input type="number" name="zstd_level" min="1" max="19" value="<?= h($cfg['zstd_level']) ?>"></label>
  <br><label>Also benchmark real values from database <input type="number" name="sample_db" min="0" max="15" value="<?= $cfg['sample_db'] >= 0 ? h($cfg['sample_db']) : '' ?>" placeholder="off"></label>
  <label>keys matching <input type="text" name="sample_pattern" size="16" value="<?= h($cfg['sample_pattern']) ?>"></label>
  <label>at most <input type="number" name="sample_max" min="1" max="2000" value="<?= h($cfg['sample_max']) ?>"> keys</label>
  <span class="muted">(read only; copies go to the test database)</span>
  <br><label><input type="checkbox" name="keep"<?= $cfg['keep'] ? ' checked' : '' ?>> Keep test keys after the run</label>
 </p>
 <button name="action" value="run">Run tests</button>
 <button name="action" value="cleanup" class="secondary">Delete test keys</button>
 <span class="muted">A full run takes a few seconds.</span>
</section>

<?php if ($fatal): ?>
 <section><p class="error"><?= h($fatal) ?></p><?php if ($savedTo): ?><p class="muted">Saved to <code><?= h($savedTo) ?></code>.</p><?php endif; ?><p class="muted">Is the Redis service running? Check host, port and password.</p></section>
<?php endif; ?>

<?php if ($results): ?>
<section>
 <h2>Results</h2>
 <?php if ($savedTo): ?><p class="muted">Saved to <code><?= h($savedTo) ?></code> (sizes and timings only, no cache values).</p><?php endif; ?>
 <?php if ($saveError): ?><p class="error"><?= h($saveError) ?></p><?php endif; ?>
 <p class="summary">
  <span class="badge pass"><?= $counts['pass'] ?> passed</span>
  <span class="badge fail"><?= $counts['fail'] ?> failed</span>
  <span class="badge warn"><?= $counts['warn'] ?> warnings</span>
  <span class="badge info"><?= $counts['info'] ?> info</span>
 </p>
 <table>
 <?php foreach ($results as $g => $rows): ?>
  <tr><th colspan="4"><?= h($groups[$g] ?? $g) ?></th></tr>
  <?php foreach ($rows as [$st, $name, $detail, $ns]): ?>
  <tr><td><span class="badge <?= h($st) ?>"><?= h($st) ?></span></td><td><?= h($name) ?></td><td><?= h($detail) ?></td><td class="num muted"><?= $ns ? h(ms($ns)) : '' ?></td></tr>
  <?php endforeach; ?>
 <?php endforeach; ?>
 </table>
</section>
<?php endif; ?>

<?php if ($matrix):
    $codecNames = array_keys(reset($matrix));
    $baseName = 'php + none';
    // Totals per codec across all payloads.
    $tot = [];
    foreach ($codecNames as $cn) {
        foreach (['size', 'pack', 'unpack', 'write', 'read'] as $f) { $tot[$cn][$f] = array_sum(array_map(fn($rows) => $rows[$cn][$f], $matrix)); }
    }
    $pct = fn($v, $b) => $b ? sprintf('%d%%', round(100 * $v / $b)) : '';
    $csv = "payload,codec,stored_bytes,pack_ns,unpack_ns,write_ns,read_ns\n";
    foreach ($matrix as $label => $rows) { foreach ($rows as $cn => $m) { $csv .= '"' . $label . '",' . $cn . ',' . $m['size'] . ',' . $m['pack'] . ',' . $m['unpack'] . ',' . $m['write'] . ',' . $m['read'] . "\n"; } }
?>
<section>
 <h2>Benchmark: serializer × compression</h2>
 <p class="muted"><b><?= h($baseName) ?></b> is the baseline: it stores what PHP's serialize() makes, uncompressed, which is PhpRedis's default.
  Stored size is what Redis keeps (STRLEN), so it is also the Redis memory and network traffic per value.
  Pack / unpack is client CPU only (serialize + compress, and back). Write / read is the full round trip through Redis.
  All times are the median of <?= h($cfg['iterations']) ?> runs; the benchmark took <?= h(sprintf('%.1f', $benchSeconds ?? 0)) ?> s.
  Best value per payload in bold. Times on one PC with a local Redis are a guide, not numbers for any other server; sizes carry over exactly.</p>
 <h3>All payloads together</h3>
 <table>
  <tr><th>Serializer + compression</th><th class="num">Stored size</th><th class="num">vs baseline</th><th class="num">Pack</th><th class="num">Unpack</th><th class="num">Write</th><th class="num">Read</th><th class="num">Read vs baseline</th></tr>
  <?php $minS = min(array_column($tot, 'size')); $minR = min(array_column($tot, 'read'));
  foreach ($tot as $cn => $m): ?>
  <tr<?= $cn === $baseName ? ' style="background:#f3f6fb"' : '' ?>>
   <td><?= h($cn) ?><?= $cn === $baseName ? ' <span class="muted">(today)</span>' : '' ?></td>
   <td class="num<?= $m['size'] === $minS ? ' best' : '' ?>"><?= h(fmtBytes($m['size'])) ?></td>
   <td class="num"><?= h($pct($m['size'], $tot[$baseName]['size'] ?? 0)) ?></td>
   <td class="num"><?= h(us($m['pack'])) ?></td>
   <td class="num"><?= h(us($m['unpack'])) ?></td>
   <td class="num"><?= h(us($m['write'])) ?></td>
   <td class="num<?= $m['read'] === $minR ? ' best' : '' ?>"><?= h(us($m['read'])) ?></td>
   <td class="num"><?= h($pct($m['read'], $tot[$baseName]['read'] ?? 0)) ?></td>
  </tr>
  <?php endforeach; ?>
 </table>
 <h3>Per payload</h3>
 <table>
  <tr><th>Payload</th><th>Serializer + compression</th><th class="num">Stored size</th><th class="num">vs baseline</th><th class="num">Pack</th><th class="num">Unpack</th><th class="num">Write</th><th class="num">Read</th></tr>
  <?php foreach ($matrix as $label => $rows):
      $base = $rows[$baseName]['size'] ?? 0;
      $minSize = min(array_column($rows, 'size'));
      $minRead = min(array_column($rows, 'read'));
      $first = true;
      foreach ($rows as $codec => $m): ?>
  <tr<?= $codec === $baseName ? ' style="background:#f3f6fb"' : '' ?>>
   <td><?= $first ? h($label) : '' ?></td>
   <td><?= h($codec) ?></td>
   <td class="num<?= $m['size'] === $minSize ? ' best' : '' ?>"><?= h(fmtBytes($m['size'])) ?></td>
   <td class="num"><?= h($pct($m['size'], $base)) ?></td>
   <td class="num"><?= h(us($m['pack'])) ?></td>
   <td class="num"><?= h(us($m['unpack'])) ?></td>
   <td class="num"><?= h(us($m['write'])) ?></td>
   <td class="num<?= $m['read'] === $minRead ? ' best' : '' ?>"><?= h(us($m['read'])) ?></td>
  </tr>
  <?php $first = false; endforeach; endforeach; ?>
 </table>
 <details><summary>Raw numbers (CSV, nanoseconds) to copy</summary><pre><?= h($csv) ?></pre></details>
</section>
<?php endif; ?>

<section>
 <h2>Playground</h2>
 <p class="muted">Write and read one key (<code><?= h(PREFIX) ?>play:…</code>) with the serializer and compression you pick, and see the bytes Redis stores.</p>
 <p>
  <label>Key <code><?= h(PREFIX) ?>play:</code><input type="text" name="p_key" value="<?= h($_POST['p_key'] ?? 'demo') ?>" size="14"></label>
  <label>Serializer <select name="p_ser"><?= $sel('p_ser', (string)($_POST['p_ser'] ?? 'igbinary'), array_merge(array_keys(serializers()), ['none'])) ?></select></label>
  <label>Compression <select name="p_comp"><?= $sel('p_comp', (string)($_POST['p_comp'] ?? 'none'), array_keys(compressions())) ?></select></label>
  <label>TTL (s, 0 = none) <input type="number" name="p_ttl" value="<?= h($_POST['p_ttl'] ?? '300') ?>"></label>
 </p>
 <p><textarea name="p_value" rows="4" cols="90"><?= h($_POST['p_value'] ?? '{"user_id": 42, "name": "Example", "roles": ["admin", "editor"]}') ?></textarea><br>
  <label><input type="checkbox" name="p_json" value="1"<?= ($action !== 'play' || ($_POST['p_json'] ?? '') === '1') ? ' checked' : '' ?>> Store as a PHP array (decode the JSON first)</label></p>
 <button name="action" value="play" onclick="this.form.p_op.value='set'">Write and read back</button>
 <button name="action" value="play" class="secondary" onclick="this.form.p_op.value='get'">Read only</button>
 <button name="action" value="play" class="secondary" onclick="this.form.p_op.value='del'">Delete</button>
 <input type="hidden" name="p_op" value="set">
 <?php if ($play): ?>
  <?php if (isset($play['error'])): ?>
   <p class="error"><?= h($play['error']) ?></p>
  <?php else: ?>
   <table>
    <tr><th>Key</th><td><code><?= h($play['key']) ?></code></td></tr>
    <tr><th>Read with</th><td><?= h($play['codec']) ?></td></tr>
    <tr><th>TTL</th><td><?= h($play['ttl'] === -2 ? 'key does not exist' : ($play['ttl'] === -1 ? 'none' : $play['ttl'] . ' s')) ?></td></tr>
    <?php if ($play['raw'] !== false && $play['raw'] !== null): ?>
    <tr><th>Stored bytes</th><td><?= h(fmtBytes(strlen($play['raw']))) ?><pre><?= h(rtrim(chunk_split(bin2hex(substr($play['raw'], 0, 256)), 2, ' '))) ?><?= strlen($play['raw']) > 256 ? ' …' : '' ?></pre></td></tr>
    <tr><th>Value</th><td><pre><?= h(var_export($play['value'], true)) ?></pre></td></tr>
    <?php endif; ?>
   </table>
  <?php endif; ?>
 <?php endif; ?>
</section>
</form>
</main>
</body>
</html>
