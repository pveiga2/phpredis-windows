<?php
/*
 * High-demand load test for our Redis build + PhpRedis (CLI).
 *
 *   php.exe -c <php.ini> loadtest.php [--quick] [--redis-dir=<folder with redis-server.exe>] [--port=6399]
 *
 * Starts its OWN temporary redis-server on 127.0.0.1:<port> (default 6399) with
 * no persistence, runs the scenarios below with parallel php.exe workers, saves
 * results to ..\logs\loadtest\<stamp>.json and .md, then shuts the server down.
 * It refuses to run if something already listens on that port, so it never
 * touches another Redis. Only sizes, counts and timings are saved.
 *
 * Scenarios: redis-benchmark baseline, Laravel-like cache mix per serializer and
 * compression (throughput, latency percentiles, Redis memory), scaling with
 * concurrency, lock correctness under contention, rate-limiter counting,
 * connection storm, eviction under maxmemory, BGSAVE under load, soak.
 */
declare(strict_types=1);

const PREFIX = 'lt:';
const DB = 15;

// ====================================================================== shared
function codecList(): array
{
    $c = ['php + none' => [Redis::SERIALIZER_PHP, Redis::COMPRESSION_NONE, 0]];
    $ig = defined('Redis::SERIALIZER_IGBINARY');
    if ($ig) { $c['igbinary + none'] = [Redis::SERIALIZER_IGBINARY, Redis::COMPRESSION_NONE, 0]; }
    $s = $ig ? Redis::SERIALIZER_IGBINARY : Redis::SERIALIZER_PHP;
    $sn = $ig ? 'igbinary' : 'php';
    if (defined('Redis::COMPRESSION_LZF')) { $c["$sn + lzf"] = [$s, Redis::COMPRESSION_LZF, 0]; }
    if (defined('Redis::COMPRESSION_LZ4')) { $c["$sn + lz4"] = [$s, Redis::COMPRESSION_LZ4, 0]; }
    if (defined('Redis::COMPRESSION_ZSTD')) {
        $c["$sn + zstd-1"] = [$s, Redis::COMPRESSION_ZSTD, 1];
        $c["php + zstd-1"] = [Redis::SERIALIZER_PHP, Redis::COMPRESSION_ZSTD, 1];
    }
    return $c;
}

function conn(array $a, ?array $codec = null): Redis
{
    $r = new Redis();
    $r->connect('127.0.0.1', (int)$a['port'], 5.0, null, 0, 10.0);
    $r->select(DB);
    if ($codec) {
        [$s, $c, $l] = $codec;
        $r->setOption(Redis::OPT_SERIALIZER, $s);
        $r->setOption(Redis::OPT_COMPRESSION, $c);
        if ($l) { $r->setOption(Redis::OPT_COMPRESSION_LEVEL, $l); }
    }
    return $r;
}

/** Laravel-like values: ~1 KB settings array, ~30 KB DB rows, ~300 KB rendered HTML. */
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
    $html = '';
    for ($i = 1; $i <= 3600; $i++) {
        $html .= '<tr class="row"><td>' . $i . '</td><td>Product ' . $i . '</td><td>' . number_format(mt_rand(100, 99999) / 100, 2) . " EUR</td><td><a href=\"/products/$i\">details</a></td></tr>\n";
    }
    return ['small' => $small, 'rows' => $rows, 'html' => $html];
}

/** Key class by weight: 70% small, 25% rows, 5% html. */
function pickClass(): string
{
    $x = mt_rand(1, 100);
    return $x <= 70 ? 'small' : ($x <= 95 ? 'rows' : 'html');
}

final class Stats
{
    public array $ops = [];
    public array $errors = [];
    public array $lat = [];      // reservoir sample of latencies (µs)
    public int $seen = 0;
    public array $windows = [];  // ops per second-window

    public function add(string $op, int $ns, float $start): void
    {
        $this->ops[$op] = ($this->ops[$op] ?? 0) + 1;
        $this->seen++;
        $us = intdiv($ns, 1000);
        if (count($this->lat) < 20000) { $this->lat[] = $us; }
        elseif (($j = mt_rand(0, $this->seen - 1)) < 20000) { $this->lat[$j] = $us; }
        $w = (int)(microtime(true) - $start);
        $this->windows[$w] = ($this->windows[$w] ?? 0) + 1;
    }

    public function err(string $msg): void
    {
        $msg = substr(preg_replace('/\s+/', ' ', $msg), 0, 120);
        $this->errors[$msg] = ($this->errors[$msg] ?? 0) + 1;
    }
}

// ====================================================================== worker
function worker(array $a): array
{
    $st = new Stats();
    while (microtime(true) < $a['start_at']) { usleep(2000); }
    $t0 = microtime(true);
    $end = $t0 + ($a['seconds'] ?? 0);
    $extra = [];
    try {
        switch ($a['kind']) {
            case 'mix':
                $codec = $a['codec'];
                $r = conn($a, $codec);
                $loads = payloads();
                mt_srand(random_int(1, 2147483647));   // payloads() fixed the seed; each worker needs its own key sequence
                $ks = (int)$a['keyspace'];
                $miss = 0;
                while (microtime(true) < $end) {
                    $x = mt_rand(1, 100);
                    $cls = pickClass();
                    // Fewer big keys than small ones: html 1/20, rows 1/4 of the keyspace.
                    $k = PREFIX . "c:$cls:" . mt_rand(1, $cls === 'html' ? max(1, intdiv($ks, 20)) : ($cls === 'rows' ? max(1, intdiv($ks, 4)) : $ks));
                    $s = hrtime(true);
                    try {
                        if ($x <= 80) {                       // Cache::remember: GET, on miss SET with TTL
                            $v = $r->get($k);
                            if ($v === false) { $miss++; $r->setex($k, 300, $loads[$cls]); $st->add('get-miss+set', hrtime(true) - $s, $t0); }
                            else { $st->add('get', hrtime(true) - $s, $t0); }
                        } elseif ($x <= 90) {                 // Cache::put
                            $r->setex($k, 300, $loads[$cls]);
                            $st->add('set', hrtime(true) - $s, $t0);
                        } elseif ($x <= 95) {                 // RateLimiter::hit
                            $rk = PREFIX . 'rl:' . mt_rand(1, 50);
                            $r->set($rk, 0, ['nx', 'ex' => 60]);
                            $r->incr($rk);
                            $st->add('incr', hrtime(true) - $s, $t0);
                        } elseif ($x <= 98) {                 // Cache::many
                            $keys = [];
                            for ($i = 0; $i < 10; $i++) { $keys[] = PREFIX . 'c:small:' . mt_rand(1, $ks); }
                            $r->mGet($keys);
                            $st->add('mget10', hrtime(true) - $s, $t0);
                        } else {                              // Cache::forget
                            $r->unlink($k);
                            $st->add('del', hrtime(true) - $s, $t0);
                        }
                    } catch (Throwable $e) {
                        $st->err($e->getMessage());
                        if (!$r->isConnected()) { $r = conn($a, $codec); }
                    }
                }
                $extra['misses'] = $miss;
                break;

            case 'fill':                                      // prefill keys for memory comparison
                $r = conn($a, $a['codec']);
                $loads = payloads();
                mt_srand((int)$a['seed']);
                $pipe = $r->pipeline();
                $n = 0;
                for ($i = $a['from']; $i < $a['to']; $i++) {
                    $cls = $i % 20 === 0 ? 'html' : ($i % 4 === 0 ? 'rows' : 'small');
                    $pipe->setex(PREFIX . "c:$cls:$i", 3600, $loads[$cls]);
                    if (++$n % 100 === 0) { $pipe->exec(); $pipe = $r->pipeline(); }
                }
                $pipe->exec();
                $st->ops['set'] = $n;
                break;

            case 'locks':                                     // mutual exclusion check
                $r = conn($a, $a['codec']);
                $rel = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end";
                $mine = [];
                $timeouts = 0;
                $owner = 'w' . getmypid() . '-' . bin2hex(random_bytes(4));
                while (microtime(true) < $end) {
                    $name = mt_rand(1, (int)$a['locks']);
                    $lk = PREFIX . "lock:$name";
                    $s = hrtime(true);
                    $got = false;
                    $deadline = microtime(true) + 2.0;
                    while (microtime(true) < $deadline) {
                        if ($r->set($lk, $owner, ['nx', 'px' => 5000])) { $got = true; break; }
                        usleep(500);
                    }
                    if (!$got) { $timeouts++; continue; }
                    $st->add('acquire', hrtime(true) - $s, $t0);
                    // Critical section: deliberately non-atomic read-modify-write.
                    $ck = PREFIX . "lockcount:$name";
                    $c = (int)$r->get($ck);
                    $r->set($ck, $c + 1);
                    $mine[$name] = ($mine[$name] ?? 0) + 1;
                    $ok = $r->eval($rel, [$lk, $r->_pack($owner)], 1);
                    if ($ok !== 1) { $st->err('release failed: ' . var_export($ok, true)); }
                }
                $extra['entered'] = $mine;
                $extra['timeouts'] = $timeouts;
                break;

            case 'ratelimit':
                $r = conn($a);
                $n = 0;
                while (microtime(true) < $end) {
                    $s = hrtime(true);
                    $r->set(PREFIX . 'rl:shared', 0, ['nx', 'ex' => 120]);
                    $r->incr(PREFIX . 'rl:shared');
                    $n++;
                    $st->add('hit', hrtime(true) - $s, $t0);
                }
                $extra['hits'] = $n;
                break;

            case 'conns':                                     // open many connections and hold them
                $held = [];
                $fail = 0;
                for ($i = 0; $i < $a['conns']; $i++) {
                    try {
                        $c = new Redis();
                        $c->connect('127.0.0.1', (int)$a['port'], 5.0, null, 0, 5.0);
                        $p = $c->ping();
                        if ($p === false) { throw new RuntimeException('PING failed'); }
                        $held[] = $c;
                    } catch (Throwable $e) {
                        $fail++;
                        $st->err($e->getMessage());
                    }
                }
                $extra['opened'] = count($held);
                $extra['failed'] = $fail;
                while (microtime(true) < $end) { usleep(50000); }
                $alive = 0;
                foreach ($held as $c) { try { if ($c->ping() !== false) { $alive++; } } catch (Throwable) {} }
                $extra['alive_at_end'] = $alive;
                break;

            case 'evict':                                     // write-heavy under maxmemory
                $r = conn($a, $a['codec']);
                $loads = payloads();
                mt_srand(random_int(1, 2147483647));
                $i = 0;
                while (microtime(true) < $end) {
                    $cls = mt_rand(1, 3) === 1 ? 'html' : 'rows';
                    $s = hrtime(true);
                    try {
                        $ok = $r->setex(PREFIX . "ev:{$a['id']}:" . ($i++), 3600, $loads[$cls]);
                        if ($ok) { $st->add('set', hrtime(true) - $s, $t0); }
                        else { $st->err((string)$r->getLastError()); $r->clearLastError(); }
                    } catch (Throwable $e) {
                        $st->err($e->getMessage());
                        if (!$r->isConnected()) { $r = conn($a, $a['codec']); }
                    }
                }
                break;
        }
    } catch (Throwable $e) {
        $st->err('worker: ' . $e->getMessage());
    }
    return ['ops' => $st->ops, 'errors' => $st->errors, 'lat' => $st->lat, 'windows' => $st->windows, 'elapsed' => microtime(true) - $t0, 'extra' => $extra];
}

if (($argv[1] ?? '') === 'worker') {
    $a = json_decode(base64_decode($argv[2]), true);
    if (isset($a['codec'])) { $a['codec'] = array_map('intval', $a['codec']); }
    echo json_encode(worker($a), JSON_INVALID_UTF8_SUBSTITUTE);
    exit(0);
}

// ====================================================================== driver
$opt = getopt('', ['quick', 'redis-dir:', 'port:', 'only:']);
$only = isset($opt['only']) ? array_map('intval', explode(',', (string)$opt['only'])) : null;   // e.g. --only=11 or --only=3,11
$quick = isset($opt['quick']);
$port = (int)($opt['port'] ?? 6399);
$win = PHP_OS_FAMILY === 'Windows';
$root = dirname(__DIR__);                                    // E:\redis_build\php
$redisDir = $opt['redis-dir'] ?? ($win ? dirname($root) . '\work\build-8.12.2\Redis-8.12.2-Windows-x64-msys2' : '/usr/bin');
$exe = $win ? '.exe' : '';
$serverExe = $redisDir . DIRECTORY_SEPARATOR . 'redis-server' . $exe;
$benchExe = $redisDir . DIRECTORY_SEPARATOR . 'redis-benchmark' . $exe;
$stamp = gmdate('Ymd-His') . 'Z';
$logDir = $root . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'loadtest';
$runDir = $logDir . DIRECTORY_SEPARATOR . $stamp;
@mkdir($runDir, 0777, true);
$D = fn(int $full, int $q) => $quick ? $q : $full;           // scenario seconds

/** Our MSYS2 redis-server treats "E:/x" on its command line as relative; give it /cygdrive/e/x. */
function msysPath(string $p): string
{
    $p = str_replace('\\', '/', $p);
    return PHP_OS_FAMILY === 'Windows' ? preg_replace_callback('~^([A-Za-z]):/~', fn($m) => '/cygdrive/' . strtolower($m[1]) . '/', $p) : $p;
}

function say(string $m): void { echo '[' . date('H:i:s') . "] $m\n"; flush(); }

function pct(array $lat, float $p): int
{
    if (!$lat) { return 0; }
    sort($lat);
    return $lat[min(count($lat) - 1, (int)floor($p / 100 * count($lat)))];
}

/** Start N workers at the same moment, wait for all, merge their stats. */
function runWorkers(array $base, int $n, ?callable $per = null): array
{
    global $runDir;
    $start = microtime(true) + 1.0 + $n * 0.15;   // php.exe start-up is slow on Windows
    $procs = [];
    for ($i = 0; $i < $n; $i++) {
        $a = $base + ['start_at' => $start, 'id' => $i];
        if ($per) { $a = $per($a, $i); }
        $cmd = [PHP_BINARY];
        if ($ini = php_ini_loaded_file()) { array_push($cmd, '-c', $ini); }
        array_push($cmd, __FILE__, 'worker', base64_encode(json_encode($a)));
        $pipes = [];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $runDir . DIRECTORY_SEPARATOR . 'worker-stderr.log', 'a']], $pipes);
        if (!is_resource($p)) { throw new RuntimeException('could not start worker'); }
        $procs[] = [$p, $pipes[1]];
    }
    $all = ['ops' => [], 'errors' => [], 'lat' => [], 'windows' => [], 'elapsed' => 0.0, 'extra' => [], 'crashed' => 0];
    foreach ($procs as [$p, $out]) {
        $json = stream_get_contents($out);
        fclose($out);
        proc_close($p);
        $w = json_decode((string)$json, true);
        if (!is_array($w)) { $all['crashed']++; continue; }
        foreach ($w['ops'] as $k => $v) { $all['ops'][$k] = ($all['ops'][$k] ?? 0) + $v; }
        foreach ($w['errors'] as $k => $v) { $all['errors'][$k] = ($all['errors'][$k] ?? 0) + $v; }
        foreach ($w['windows'] as $k => $v) { $all['windows'][$k] = ($all['windows'][$k] ?? 0) + $v; }
        array_push($all['lat'], ...$w['lat']);
        $all['elapsed'] = max($all['elapsed'], $w['elapsed']);
        $all['extra'][] = $w['extra'];
    }
    return $all;
}

function summarize(array $m): array
{
    $total = array_sum($m['ops']);
    ksort($m['windows']);
    return [
        'ops' => $total,
        'ops_per_s' => $m['elapsed'] > 0 ? (int)round($total / $m['elapsed']) : 0,
        'p50_us' => pct($m['lat'], 50), 'p95_us' => pct($m['lat'], 95), 'p99_us' => pct($m['lat'], 99), 'max_us' => $m['lat'] ? max($m['lat']) : 0,
        'by_op' => $m['ops'],
        'errors' => array_sum($m['errors']),
        'error_kinds' => $m['errors'],
        'crashed_workers' => $m['crashed'],
        'ops_per_s_windows' => array_values($m['windows']),
    ];
}

function info(Redis $r, string $sec = ''): array { return $sec ? $r->info($sec) : $r->info(); }

$report = ['time_utc' => gmdate('c'), 'quick' => $quick, 'php' => PHP_VERSION . (PHP_ZTS ? ' TS' : ' NTS') . ' ' . PHP_OS_FAMILY,
    'phpredis' => phpversion('redis'), 'igbinary' => phpversion('igbinary') ?: null, 'cpu_count' => (int)(getenv('NUMBER_OF_PROCESSORS') ?: 0) ?: null,
    'redis_exe' => $serverExe, 'port' => $port, 'scenarios' => []];
$save = function () use (&$report, $logDir, $stamp) {
    file_put_contents($logDir . DIRECTORY_SEPARATOR . "$stamp.json", json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};

// ---------------------------------------------------------------- server
$probe = @fsockopen('127.0.0.1', $port, $eno, $estr, 0.5);
if ($probe) { fclose($probe); fwrite(STDERR, "Something already listens on 127.0.0.1:$port. Refusing to run.\n"); exit(2); }
if (!is_file($serverExe)) { fwrite(STDERR, "redis-server not found: $serverExe\n"); exit(2); }
$dataDir = $runDir . DIRECTORY_SEPARATOR . 'redis-data';
@mkdir($dataDir, 0777, true);
$conf = $runDir . DIRECTORY_SEPARATOR . 'redis-loadtest.conf';
file_put_contents($conf, implode("\n", [
    'bind 127.0.0.1', "port $port", 'protected-mode yes', 'save ""', 'appendonly no', 'maxclients 10000',
    'dir ' . msysPath($dataDir), 'dbfilename loadtest.rdb', 'loglevel notice',
    'logfile ' . msysPath($runDir . '/redis-server.log'), 'daemonize no', '']));
say("Starting temporary Redis on 127.0.0.1:$port ($serverExe)");
$srv = proc_open([$serverExe, msysPath($conf)], [0 => ['pipe', 'r'], 1 => ['file', $runDir . DIRECTORY_SEPARATOR . 'redis-stdout.log', 'a'], 2 => ['file', $runDir . DIRECTORY_SEPARATOR . 'redis-stdout.log', 'a']], $srvPipes);
$admin = null;
for ($i = 0; $i < 50 && !$admin; $i++) {
    usleep(200000);
    try { $admin = conn(['port' => $port]); } catch (Throwable) { $admin = null; }
}
if (!$admin) { fwrite(STDERR, "Redis did not start; see $runDir\n"); proc_terminate($srv); exit(3); }
$si = info($admin);
$report['server'] = array_intersect_key($si, array_flip(['redis_version', 'redis_build_id', 'os', 'arch_bits', 'multiplexing_api', 'process_id']));
$a0 = ['port' => $port];

$scenario = function (string $name, callable $fn) use (&$report, $save, $only) {
    if ($only !== null && !in_array((int)$name, $only, true)) { return; }
    say("== $name");
    $t = microtime(true);
    try { $res = $fn(); } catch (Throwable $e) { $res = ['error' => get_class($e) . ': ' . $e->getMessage()]; }
    $res['seconds'] = round(microtime(true) - $t, 1);
    $report['scenarios'][$name] = $res;
    $save();
    say('   ' . substr(json_encode(array_diff_key($res, ['ops_per_s_windows' => 1, 'error_kinds' => 1, 'by_op' => 1, 'runs' => 1]), JSON_UNESCAPED_SLASHES), 0, 400));
};

try {
    // ------------------------------------------------------------ 1. redis-benchmark
    $scenario('1 redis-benchmark (server only, 50 clients)', function () use ($benchExe, $port, $quick) {
        if (!is_file($benchExe)) { return ['skipped' => 'redis-benchmark not found']; }
        $out = [];
        foreach (['no pipeline' => [], 'pipeline 16' => ['-P', '16']] as $label => $extra) {
            $cmd = array_merge([$benchExe, '-h', '127.0.0.1', '-p', (string)$port, '-c', '50', '-n', $quick ? '20000' : '200000', '-d', '1024', '-t', 'ping,set,get,incr,mset', '--csv'], $extra);
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
            $csv = stream_get_contents($pp[1]);
            stream_get_contents($pp[2]);
            proc_close($p);
            foreach (preg_split('/\r?\n/', trim($csv)) as $line) {
                $f = str_getcsv($line, ',', '"', '');
                if (count($f) >= 2 && is_numeric($f[1])) { $out[$label][$f[0]] = ['rps' => (float)$f[1], 'p50_ms' => isset($f[4]) ? (float)$f[4] : null, 'p99_ms' => isset($f[6]) ? (float)$f[6] : null]; }
            }
        }
        return $out;
    });

    // ------------------------------------------------------------ 2. memory per codec
    $codecs = codecList();
    $scenario('2 Redis memory for the same 8000 keys per codec', function () use ($admin, $a0, $codecs, $quick) {
        $res = [];
        $n = $quick ? 2000 : 8000;
        foreach ($codecs as $name => $c) {
            $admin->flushDb();
            usleep(200000);
            $before = (int)info($admin, 'memory')['used_memory'];
            $per = intdiv($n, 8);
            $m = runWorkers($a0 + ['kind' => 'fill', 'codec' => $c, 'seed' => 1], 8, fn($a, $i) => $a + ['from' => $i * $per, 'to' => ($i + 1) * $per]);
            $after = (int)info($admin, 'memory')['used_memory'];
            $res[$name] = ['keys' => (int)$admin->dbSize(), 'used_memory_mb' => round(($after - $before) / 1048576, 1), 'errors' => array_sum($m['errors'])];
        }
        $admin->flushDb();
        return $res;
    });

    // ------------------------------------------------------------ 3. cache mix per codec at 32 workers
    $mix = function (array $c, int $workers, int $secs) use ($a0, $admin) {
        $admin->flushDb();
        $m = runWorkers($a0 + ['kind' => 'mix', 'codec' => $c, 'seconds' => $secs, 'keyspace' => 2000], $workers);
        $s = summarize($m);
        $s['misses'] = array_sum(array_column($m['extra'], 'misses'));
        $mem = info($admin, 'memory');
        $s['redis_used_memory_mb'] = round((int)$mem['used_memory'] / 1048576, 1);
        $s['net_in_mb'] = null;
        return $s;
    };
    $scenario('3 Laravel cache mix, 32 workers, per codec', function () use ($codecs, $mix, $D) {
        $res = [];
        foreach ($codecs as $name => $c) { $res[$name] = $mix($c, 32, $D(12, 4)); }
        return ['runs' => $res, 'summary' => array_map(fn($r) => ['ops_per_s' => $r['ops_per_s'], 'p50_us' => $r['p50_us'], 'p99_us' => $r['p99_us'], 'errors' => $r['errors'], 'mem_mb' => $r['redis_used_memory_mb']], $res)];
    });

    // ------------------------------------------------------------ 4. scaling
    $scenario('4 Scaling with concurrency (1, 8, 64 workers)', function () use ($codecs, $mix, $D) {
        $res = [];
        $pick = array_intersect_key($codecs, array_flip(['php + none', 'igbinary + lz4', 'igbinary + zstd-1']));
        foreach ($pick as $name => $c) {
            foreach ([1, 8, 64] as $w) {
                $r = $mix($c, $w, $D(10, 3));
                $res["$name @ $w"] = ['ops_per_s' => $r['ops_per_s'], 'p50_us' => $r['p50_us'], 'p95_us' => $r['p95_us'], 'p99_us' => $r['p99_us'], 'errors' => $r['errors'], 'crashed' => $r['crashed_workers']];
            }
        }
        return $res;
    });

    // ------------------------------------------------------------ 5. locks
    $scenario('5 Lock correctness, 32 workers on 10 locks', function () use ($admin, $a0, $codecs, $D) {
        $admin->flushDb();
        $c = $codecs['igbinary + lz4'] ?? $codecs['php + none'];
        $m = runWorkers($a0 + ['kind' => 'locks', 'codec' => $c, 'seconds' => $D(15, 4), 'locks' => 10], 32);
        $entered = [];
        foreach ($m['extra'] as $e) { foreach ($e['entered'] ?? [] as $k => $v) { $entered[$k] = ($entered[$k] ?? 0) + $v; } }
        $raw = conn($a0, $c);
        $lost = 0;
        foreach ($entered as $k => $v) { $lost += $v - (int)$raw->get(PREFIX . "lockcount:$k"); }
        $s = summarize($m);
        return ['acquisitions' => array_sum($entered), 'lost_updates' => $lost, 'timeouts' => array_sum(array_column($m['extra'], 'timeouts')),
            'acquire_p50_us' => $s['p50_us'], 'acquire_p99_us' => $s['p99_us'], 'errors' => $s['errors'], 'error_kinds' => $s['error_kinds'], 'verdict' => $lost === 0 ? 'mutual exclusion held' : 'LOCK VIOLATION'];
    });

    // ------------------------------------------------------------ 6. rate limiter
    $scenario('6 Rate limiter counting, 32 workers on one key', function () use ($admin, $a0, $D) {
        $admin->flushDb();
        $m = runWorkers($a0 + ['kind' => 'ratelimit', 'seconds' => $D(8, 3)], 32);
        $hits = array_sum(array_column($m['extra'], 'hits'));
        $count = (int)conn($a0)->get(PREFIX . 'rl:shared');
        $s = summarize($m);
        return ['client_hits' => $hits, 'redis_count' => $count, 'verdict' => $hits === $count ? 'exact' : 'MISMATCH', 'ops_per_s' => $s['ops_per_s'], 'p99_us' => $s['p99_us'], 'errors' => $s['errors']];
    });

    // ------------------------------------------------------------ 7. connection storm
    $scenario('7 Connection storm (4000 connections held)', function () use ($admin, $a0, $D, $quick) {
        $workers = $quick ? 10 : 40;
        $m = runWorkers($a0 + ['kind' => 'conns', 'conns' => 100, 'seconds' => $D(8, 4)], $workers);
        $st = info($admin, 'stats');
        return ['attempted' => $workers * 100, 'opened' => array_sum(array_column($m['extra'], 'opened')), 'failed' => array_sum(array_column($m['extra'], 'failed')),
            'alive_at_end' => array_sum(array_column($m['extra'], 'alive_at_end')), 'rejected_connections' => (int)($st['rejected_connections'] ?? 0), 'error_kinds' => $m['errors'],
            'maxclients' => (int)($admin->rawCommand('CONFIG', 'GET', 'maxclients')[1] ?? 0)];
    });

    // ------------------------------------------------------------ 8. eviction
    $scenario('8 Eviction under maxmemory 256 MB', function () use ($admin, $a0, $codecs, $D) {
        $admin->flushDb();
        $res = [];
        foreach (['allkeys-lru', 'volatile-lru', 'noeviction'] as $pol) {
            $admin->flushDb();
            $admin->rawCommand('CONFIG', 'SET', 'maxmemory', '256mb');
            $admin->rawCommand('CONFIG', 'SET', 'maxmemory-policy', $pol);
            $admin->rawCommand('CONFIG', 'RESETSTAT');
            $m = runWorkers($a0 + ['kind' => 'evict', 'codec' => $codecs['php + none'], 'seconds' => $D(10, 3)], 16);
            $mem = info($admin, 'memory');
            $stats = info($admin, 'stats');
            $s = summarize($m);
            $res[$pol] = ['writes_ok' => $s['ops'], 'write_errors' => $s['errors'], 'error_kinds' => $s['error_kinds'], 'evicted_keys' => (int)$stats['evicted_keys'],
                'used_memory_mb' => round((int)$mem['used_memory'] / 1048576, 1), 'peak_mb' => round((int)$mem['used_memory_peak'] / 1048576, 1), 'p99_us' => $s['p99_us']];
        }
        $admin->rawCommand('CONFIG', 'SET', 'maxmemory', '0');
        $admin->rawCommand('CONFIG', 'SET', 'maxmemory-policy', 'noeviction');
        $admin->flushDb();
        return $res;
    });

    // ------------------------------------------------------------ 9. BGSAVE under load
    $scenario('9 BGSAVE during load (fork on Windows)', function () use ($admin, $a0, $codecs, $D, $runDir, $quick) {
        $admin->flushDb();
        $n = $quick ? 2000 : 10000;
        $per = intdiv($n, 8);
        runWorkers($a0 + ['kind' => 'fill', 'codec' => $codecs['php + none'], 'seed' => 2], 8, fn($a, $i) => $a + ['from' => $i * $per, 'to' => ($i + 1) * $per]);
        $dataMb = round((int)info($admin, 'memory')['used_memory'] / 1048576, 1);
        // Load before, then during a BGSAVE started from a child process timer.
        $secs = $D(12, 4);
        $base = $a0 + ['kind' => 'mix', 'codec' => $codecs['php + none'], 'seconds' => $secs, 'keyspace' => 2000];
        $before = summarize(runWorkers($base, 16));
        $bg = ['started' => false];
        $start = microtime(true);
        // Workers start ~1 s from now; trigger BGSAVE 2 s into the run from this process after spawning.
        $cmd = [PHP_BINARY];
        if ($ini = php_ini_loaded_file()) { array_push($cmd, '-c', $ini); }
        $trigger = $runDir . DIRECTORY_SEPARATOR . 'bgsave-trigger.php';
        $delayUs = (int)((1.0 + 16 * 0.15 + 3.0) * 1e6);   // runWorkers start offset for 16 workers + 3 s into the load
        file_put_contents($trigger, '<?php usleep(' . $delayUs . '); $r = new Redis(); $r->connect("127.0.0.1", ' . (int)$a0['port'] . '); $t = microtime(true); $ok = $r->bgSave();'
            . ' do { usleep(100000); $i = $r->info("persistence"); } while ((int)$i["rdb_bgsave_in_progress"] === 1 && microtime(true) - $t < 300);'
            . ' echo json_encode(["accepted" => $ok, "status" => $i["rdb_last_bgsave_status"], "seconds" => round(microtime(true) - $t, 2), "fork_usec" => (int)($r->info("stats")["latest_fork_usec"] ?? 0)]);');
        array_push($cmd, $trigger);
        $tp = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tpp);
        $during = summarize(runWorkers($base, 16));
        $bgOut = stream_get_contents($tpp[1]);
        stream_get_contents($tpp[2]);
        proc_close($tp);
        @unlink($trigger);
        $rdb = $runDir . DIRECTORY_SEPARATOR . 'redis-data' . DIRECTORY_SEPARATOR . 'loadtest.rdb';
        $rdbMb = is_file($rdb) ? round(filesize($rdb) / 1048576, 1) : null;
        @unlink($rdb);
        $admin->flushDb();
        return ['dataset_mb' => $dataMb, 'bgsave' => json_decode((string)$bgOut, true) ?: $bgOut, 'rdb_file_mb' => $rdbMb,
            'before' => ['ops_per_s' => $before['ops_per_s'], 'p99_us' => $before['p99_us'], 'max_us' => $before['max_us'], 'errors' => $before['errors']],
            'during' => ['ops_per_s' => $during['ops_per_s'], 'p99_us' => $during['p99_us'], 'max_us' => $during['max_us'], 'errors' => $during['errors'], 'windows' => $during['ops_per_s_windows']]];
    });

    // ------------------------------------------------------------ 10. soak
    $scenario('10 Soak: 32 workers, igbinary + lz4', function () use ($codecs, $mix, $D) {
        $c = $codecs['igbinary + lz4'] ?? $codecs['php + none'];
        $r = $mix($c, 32, $D(60, 6));
        return ['ops_per_s' => $r['ops_per_s'], 'p50_us' => $r['p50_us'], 'p99_us' => $r['p99_us'], 'max_us' => $r['max_us'], 'errors' => $r['errors'], 'crashed' => $r['crashed_workers'],
            'ops_per_s_windows' => $r['ops_per_s_windows'], 'mem_mb' => $r['redis_used_memory_mb']];
    });

    // ------------------------------------------------------------ 11. does a BGSAVE change speed?
    $scenario('11 Speed before and after BGSAVE', function () use ($admin, $a0, $codecs, $D, $benchExe, $port, $mix) {
        $c = $codecs['igbinary + lz4'] ?? $codecs['php + none'];
        $probe = function () use ($a0, $c, $mix, $D, $benchExe, $port, $admin) {
            $rl = summarize(runWorkers($a0 + ['kind' => 'ratelimit', 'seconds' => $D(6, 3)], 32));
            $admin->del(PREFIX . 'rl:shared');
            $mx = $mix($c, 32, $D(8, 3));
            $bench = null;
            if (is_file($benchExe)) {
                $p = proc_open([$benchExe, '-h', '127.0.0.1', '-p', (string)$port, '-c', '50', '-n', '100000', '-t', 'set,get', '--csv'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
                $csv = stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
                foreach (preg_split('/\r?\n/', trim($csv)) as $line) { $f = str_getcsv($line, ',', '"', ''); if (count($f) >= 2 && is_numeric($f[1])) { $bench[$f[0]] = (int)$f[1]; } }
            }
            return ['ratelimit_ops_per_s' => $rl['ops_per_s'], 'ratelimit_p99_us' => $rl['p99_us'], 'mix_ops_per_s' => $mx['ops_per_s'], 'mix_p99_us' => $mx['p99_us'], 'redis_benchmark_rps' => $bench];
        };
        $bg = function () use ($admin) {
            $t = microtime(true);
            $admin->bgSave();
            do { usleep(100000); $i = $admin->info('persistence'); } while ((int)$i['rdb_bgsave_in_progress'] === 1 && microtime(true) - $t < 120);
            return ['status' => $i['rdb_last_bgsave_status'], 'seconds' => round(microtime(true) - $t, 2), 'fork_usec' => (int)($admin->info('stats')['latest_fork_usec'] ?? 0)];
        };
        $admin->flushDb();
        $out = ['before_1' => $probe(), 'before_2' => $probe()];
        $out['bgsave_1'] = $bg();
        $out['after_1'] = $probe();
        $out['after_2'] = $probe();
        $out['bgsave_2'] = $bg();
        $out['after_3'] = $probe();
        $admin->flushDb();
        return $out;
    });
} finally {
    // ------------------------------------------------------------ stop the server we started
    try {
        $report['server_end'] = array_intersect_key(info($admin), array_flip(['used_memory_peak_human', 'total_commands_processed', 'total_connections_received', 'rejected_connections', 'evicted_keys', 'expired_keys', 'uptime_in_seconds']));
    } catch (Throwable) {}
    say('Stopping the temporary Redis');
    try { $admin->rawCommand('SHUTDOWN', 'NOSAVE'); } catch (Throwable) {}
    for ($i = 0; $i < 50 && (proc_get_status($srv)['running'] ?? false); $i++) { usleep(100000); }
    if (proc_get_status($srv)['running'] ?? false) { proc_terminate($srv); }
    proc_close($srv);
    $save();
    say("Saved $logDir" . DIRECTORY_SEPARATOR . "$stamp.json");
}
