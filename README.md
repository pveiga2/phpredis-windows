# PhpRedis for Windows

Reproducible builds of [PhpRedis](https://github.com/phpredis/phpredis) (`php_redis.dll`)
and [igbinary](https://github.com/igbinary/igbinary) (`php_igbinary.dll`) for the official
[PHP for Windows](https://windows.php.net/download/) x64, in both flavours:

| Flavour | For | PHP zip it loads into |
| --- | --- | --- |
| NTS | nginx with php-cgi | `php-8.5.x-nts-Win32-vs17-x64.zip` |
| TS (thread-safe) | FrankenPHP | `php-8.5.x-Win32-vs17-x64.zip` |

The official PhpRedis Windows DLLs are built without igbinary and without compression.
These builds have both: serializers php, json and igbinary; compression LZF, LZ4 and Zstd.
LZ4 and Zstd are linked into `php_redis.dll`, so no extra DLLs are needed.

## What is pinned

Everything the build downloads is listed in [`toolchain/phpredis.lock`](toolchain/phpredis.lock)
with its SHA-256, and checked before use:

| Input | Version | From |
| --- | --- | --- |
| PHP (runtime and devel pack, NTS and TS) | 8.5.14, vs17 | windows.php.net |
| PHP SDK (php-sdk-binary-tools) | php-sdk-2.9.0, checked file by file | GitHub |
| PhpRedis | 6.3.0 | PECL |
| igbinary | 3.2.17RC1 | PECL |
| LZ4 (lz4.c, lz4hc.c) | 1.11.1 | GitHub release |
| libzstd (static) | 1.6.0, built by the PHP project for vs17 | PHP SDK deps |

PhpRedis's Windows build script (`config.w32`) has no switches for compression.
[`patches/phpredis-6.3.0-config.w32.patch`](patches/phpredis-6.3.0-config.w32.patch) adds
`--enable-redis-lzf`, `--enable-redis-lz4` and `--enable-redis-zstd`, and makes the
igbinary support link against a separately built `php_igbinary.dll`.

## Build tools (installed once)

PHP 8.5 for Windows is built with Visual Studio 2022 (cl.exe 19.44). An extension
must be built with a compiler PHP calls "vs17" (cl.exe 19.30 to 19.49), or PHP refuses
to load it. Install **Visual Studio 2022 Build Tools** with only the C++ x64 tools and a
Windows SDK. From an elevated command prompt, in the folder with
[`vs_BuildTools.exe`](https://aka.ms/vs/17/release/vs_BuildTools.exe):

```
vs_BuildTools.exe --passive --wait --norestart --nocache ^
  --add Microsoft.VisualStudio.Component.VC.Tools.x86.x64 ^
  --add Microsoft.VisualStudio.Component.Windows11SDK.26100
```

It goes into `C:\Program Files (x86)\Microsoft Visual Studio\2022\BuildTools`.
Nothing else is installed: the build script only checks that this compiler is there.

## Building

Double-click `build-phpredis.bat` (or run
`powershell -ExecutionPolicy Bypass -File .\scripts\build-phpredis.ps1 [-Flavour nts|ts]`).

The workspace is the folder that holds this checkout (for example `E:\redis_build`
for `E:\redis_build\phpredis-windows`). Its path must not contain spaces.

| Path in the workspace | What |
| --- | --- |
| `_cache\phpredis\` | Downloads, checked by SHA-256, reused by later runs |
| `toolchain\php-sdk-2.9.0-81b35618\` | The PHP SDK |
| `work\phpredis-6.3.0-php8.5.14\nts\`, `ts\` | Build trees and logs (`logs\`) |
| `work\phpredis-6.3.0-php8.5.14\dist\` | One folder and zip per flavour, `SHA256SUMS` |

Each zip holds `php_redis.dll`, `php_igbinary.dll`, `php.ini-snippet.txt`, `BUILDINFO.txt`
(versions of everything used) and the licences.

After building, each flavour is loaded into the official `php.exe` of the same flavour and
checked by [`scripts/selfcheck.php`](scripts/selfcheck.php): versions, thread safety,
igbinary serializer, the three compressors, the `redis` session handler and an igbinary
round trip. It needs no Redis server.

`/Brepro` is set for the compiler and linker, so the same inputs in the same folder give
the same DLL bytes.

## Using the DLLs

Copy `php_igbinary.dll` and `php_redis.dll` into PHP's `ext` folder and add, in this order:

```ini
extension=igbinary
extension=redis
```

## Tests against Redis

Two PHP scripts in `tests/` check the DLLs against a running Redis. Both are laid out for the local test PHP in `E:\redis_build\php` (PHP in `php-8.5.14-nts-Win32-vs17-x64\`, results in `logs\`).

- `redis-test.php`: interactive page, copied to `E:\redis_build\php\www\` and served with `php -S 127.0.0.1:8085`. It checks Laravel cache behaviour (get/put, TTL, counters, locks, transactions, sets, SCAN, sessions) and benchmarks php/igbinary with no compression, LZF, LZ4 and Zstd. It can also benchmark copies of real keys from another database without changing them. It writes only `rbtest:*` keys in a test database (default 15) and deletes them afterwards. Each run is saved to `logs\redis-test\` with sizes and timings only.
- `local-php\`: the local test PHP setup. `php.ini` goes into the PHP folder; it is `php.ini-production` with Laravel extensions, OPcache, UTC, errors to `logs\php-errors.log`, and our two DLLs loaded by full path from the build's `dist` folder. `serve-phpinfo.bat` goes into `E:\redis_build\php\` and `index.php` (phpinfo) into `www\`.
- `loadtest.php`: high-demand CLI test, copied to `E:\redis_build\php\bench\`. It starts its own temporary `redis-server.exe` on 127.0.0.1:6399 with no persistence, and refuses to run if that port is in use. It runs parallel `php.exe` workers and shuts that Redis down at the end. Results go to `logs\loadtest\`. Options: `--quick`, `--only=3,11`, `--port=`, `--redis-dir=`.

## Updating

Change versions only in `toolchain/phpredis.lock` (and the patch, if `config.w32` changed).
A newer PHP 8.5.x needs the new zip and devel-pack hashes from PHP's
[`sha256sum.txt`](https://windows.php.net/downloads/releases/sha256sum.txt).
PHP 8.6 is built with Visual Studio 2026 ("vs18") and needs those build tools instead.

## Status

Not built yet. No GitHub Actions: builds run locally only.
