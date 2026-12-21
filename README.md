# PhpRedis for Windows

Builds of [PhpRedis](https://github.com/phpredis/phpredis) (`php_redis.dll`) and
[igbinary](https://github.com/igbinary/igbinary) (`php_igbinary.dll`) for the official
[PHP for Windows](https://windows.php.net/download/) x64, with **igbinary and LZF, LZ4 and
Zstd compression switched on**. They are tested against the Redis for Windows builds from
[pveiga2/redis-windows](https://github.com/pveiga2/redis-windows).

> [!WARNING]
> **No warranty, no liability, no claim of fitness for production.** These builds and
> scripts are provided "as is", without warranties or conditions of any kind, and nobody
> who contributed to them accepts liability for any damage they cause, as set out in
> sections 7 and 8 of the [Apache License 2.0](LICENSE). Nothing in this repository says or
> implies that the DLLs are suitable for production or any other particular use. The tests
> described here are the maintainer's own checks, not a certification. Whether you use these
> builds, and where, is your decision and your responsibility. There is no support
> commitment.

This is an independent build, not made, endorsed or supported by the PhpRedis, igbinary or
PHP projects. It builds their unchanged PECL source; the only patch is to PhpRedis's Windows
build file, to switch the extra features on.

## What is different from the PECL DLLs

| | PECL `php_redis.dll` for Windows | This build |
| --- | --- | --- |
| Serializers | php | php, **igbinary** |
| Compression | none | **LZF, LZ4, Zstd** |
| Redis session handler | yes | yes |
| Extra DLLs needed at run time | none | only `php_igbinary.dll` (built here too); LZ4 and Zstd are linked in |
| Build inputs | | pinned and checked by SHA-256 in [`toolchain/phpredis.lock`](toolchain/phpredis.lock); anyone can rerun the build |

igbinary makes cached PHP values smaller and faster to (un)serialize, and compression
shrinks them further. On a synthetic Laravel-style cache load, igbinary with Zstd level 1
used about 89% less Redis memory than the default PHP serializer without compression and
gave about a third more throughput on one test PC. These numbers are not a promise for
your data or hardware; measure with your own (see [Tests against Redis](#tests-against-redis)).

The json and msgpack serializers are not included (PhpRedis's Windows build has no switch for them).

## Compatibility

| | |
| --- | --- |
| PhpRedis | 6.3.0 |
| igbinary | 3.2.17RC1 (the first PECL release that supports PHP 8.5; PECL marks it stable) |
| PHP | 8.5.x x64, official Windows builds (vs17). Checked with 8.5.14. |
| Flavours | NTS (`php-8.5.x-nts-Win32-vs17-x64.zip`, for example nginx or IIS with php-cgi) and TS (`php-8.5.x-Win32-vs17-x64.zip`, for example FrankenPHP or Apache) |
| Redis server | Tested with [Redis 8.12.2 for Windows](https://github.com/pveiga2/redis-windows/releases/tag/8.12.2) |

A DLL loads only into a PHP of the same minor version (8.5), flavour (NTS or TS) and
compiler (vs17). PHP refuses to load it otherwise.

## Downloads

Releases are tagged `<PhpRedis version>-php<PHP minor version>-r<build>`, for example
`6.3.0-php8.5-r1`. The DLLs load into any PHP of that minor version (8.5.x). The build
number goes up with every rebuild for the same pair, for example for a new igbinary, LZ4 or
Zstd, so a higher `r` is always newer. The release title and notes list every component's
version, and the DLLs report their own upstream versions (`php --ri redis`).

Releases are normally built by the [Manual Build](.github/workflows/manual-build.yml) workflow on a
GitHub-hosted Windows runner, with the same script and pinned inputs as a local build.
Each [release](https://github.com/pveiga2/phpredis-windows/releases) has:

| File | What |
| --- | --- |
| `php_redis-<redis>-igbinary-<igbinary>-8.5-nts-vs17-x64.zip` | NTS DLLs |
| `php_redis-<redis>-igbinary-<igbinary>-8.5-ts-vs17-x64.zip` | TS DLLs |
| `SHA256SUMS` | SHA-256 of both zips and every DLL in them |
| `SHA256SUMS.sig` | The maintainer's SSH signature of `SHA256SUMS` |

Each zip holds one folder, named like the zip, with `php_redis.dll`, `php_igbinary.dll`, `php.ini-snippet.txt`,
`BUILDINFO.txt` (exact versions of everything used, including the compiler),
`THIRD-PARTY-NOTICES.txt` and the licences in `licenses\`.

## Verifying a download

1. **Checksums.** In the folder with the downloads, in PowerShell:
   ```powershell
   Get-FileHash -Algorithm SHA256 .\php_redis-*.zip
   ```
   Compare each hash with its line in `SHA256SUMS`. On Linux or Git Bash:
   `sha256sum --check --ignore-missing SHA256SUMS`.
2. **Maintainer signature.** Verify `SHA256SUMS.sig` against the public SSH keys on the
   maintainer's GitHub profile. `ssh-keygen` comes with Windows 10 and later (OpenSSH
   client) and with Git for Windows. In Git Bash or Linux:
   ```bash
   curl -s https://github.com/pveiga2.keys | sed 's/^/pveiga2 /' > allowed_signers
   ssh-keygen -Y verify -f allowed_signers -I pveiga2 -n file -s SHA256SUMS.sig < SHA256SUMS
   ```
   It prints `Good "file" signature for pveiga2` when the file is genuine.
3. **Build provenance.** With the [GitHub CLI](https://cli.github.com/):
   ```
   gh attestation verify php_redis-<...>.zip --repo pveiga2/phpredis-windows
   ```
   This proves the file was built by this repository's Manual Build workflow, and from
   which commit. It works for both zips and the DLLs in them.

`BUILDINFO.txt` and the lock file say exactly what went in, so you can build the same
versions yourself (see [Building](#building)).

## Installing

1. Copy `php_igbinary.dll` and `php_redis.dll` into PHP's `ext` folder.
2. Add to `php.ini`, igbinary first:
   ```ini
   extension=igbinary
   extension=redis
   ```
3. Check: `php --ri redis` should list `Available serializers => php, igbinary`
   and `Available compression => lzf, zstd, lz4`.

Using igbinary or compression only needs the DLLs; nothing changes until your code or
framework asks for it. In Laravel, set it per connection in `config/database.php`:

```php
'redis' => [
    'client' => 'phpredis',
    'options' => [
        'serializer' => Redis::SERIALIZER_IGBINARY,
        'compression' => Redis::COMPRESSION_ZSTD,
        'compression_level' => 1,
    ],
    // 'default' => [...], 'cache' => [...]
],
```

Values written with one serializer or compression can't be read with another. When you
change these settings, flush the cache (or change its prefix), and expect logged-in users
to lose their sessions if sessions are in Redis.

## Building

You only need this to build the DLLs yourself.

### Build tools (installed once)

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

### What is pinned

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

### Running the build

Double-click `build-phpredis.bat` (or run
`powershell -ExecutionPolicy Bypass -File .\scripts\build-phpredis.ps1 [-Flavour nts|ts]`).
The first run downloads about 100 MB and takes about 10 minutes.

The workspace is the folder that holds this checkout (for example `D:\build` for
`D:\build\phpredis-windows`). Its path must not contain spaces.

| Path in the workspace | What |
| --- | --- |
| `_cache\phpredis\` | Downloads, checked by SHA-256, reused by later runs |
| `toolchain\php-sdk-2.9.0-81b35618\` | The PHP SDK |
| `work\phpredis-6.3.0-php8.5.14\nts\`, `ts\` | Build trees and logs (`logs\`) |
| `work\phpredis-6.3.0-php8.5.14\dist\` | One folder and zip per flavour, `SHA256SUMS` |

After building, each flavour is loaded into the official `php.exe` of the same flavour and
checked by [`scripts/selfcheck.php`](scripts/selfcheck.php): versions, thread safety,
igbinary serializer, the three compressors, the `redis` session handler and an igbinary
round trip. It needs no Redis server.

`/Brepro` is set for the compiler and linker, so the same inputs in the same folder give
the same DLL bytes.

## Tests against Redis

The scripts in [`tests/`](tests) check the DLLs against a running Redis.

- `smoke.php`: a quick CLI check (a few seconds). Every serializer and compressor round
  trip, counters and TTL, Laravel-style locks with the Lua release, MULTI/EXEC, pipelines,
  sets, hashes, and PHP sessions through the `redis` session handler. Exit code 0 when all
  pass. It writes only `smoke:*` keys and deletes them. The Manual Build workflow runs it
  for both flavours against the Redis for Windows release named in the workflow
  (`TEST_REDIS_*`, now 8.12.2). To run it yourself:
  `php.exe -d extension=igbinary -d extension=redis tests\smoke.php --port=6379 --db=15`

The other scripts expect a test PHP in `<workspace>\php` (the NTS PHP unpacked into
`php-8.5.14-nts-Win32-vs17-x64\`, results in `logs\`).

- `redis-test.php`: interactive page, copied to `<workspace>\php\www\` and served with `php -S 127.0.0.1:8085`. It checks Laravel cache behaviour (get/put, TTL, counters, locks, transactions, sets, SCAN, sessions) and benchmarks php and igbinary with no compression, LZF, LZ4 and Zstd. It can also benchmark copies of real keys from another database without changing them. It writes only `rbtest:*` keys in a test database (default 15) and deletes them afterwards. Each run is saved to `logs\redis-test\` with sizes and timings only.
- `local-php\`: the test PHP setup. `php.ini` goes into the PHP folder; it is `php.ini-production` with Laravel extensions, OPcache, UTC, errors to `logs\php-errors.log`, and our two DLLs loaded by full path from the build's `dist` folder. Its paths are written for a workspace at `E:\redis_build`; change them to yours. `serve-phpinfo.bat` goes into `<workspace>\php\` and `index.php` (phpinfo) into `www\`.
- `loadtest.php`: high-demand CLI test, copied to `<workspace>\php\bench\`. It starts its own temporary `redis-server.exe` on 127.0.0.1:6399 with no persistence, and refuses to run if that port is in use. It runs parallel `php.exe` workers and shuts that Redis down at the end. Results go to `logs\loadtest\`. Options: `--quick`, `--only=3,11`, `--port=`, `--redis-dir=` (the folder of an unzipped Redis for Windows release).

On CPUs with performance and efficiency cores, Windows may run a windowless
`redis-server` on the slow cores. For comparable speed numbers, start the test with
`start /affinity <mask>` limited to the performance cores.

## Updating

Change versions only in `toolchain/phpredis.lock` (and the patch, if `config.w32` changed).
A newer PHP 8.5.x needs the new zip and devel-pack hashes from PHP's
[`sha256sum.txt`](https://windows.php.net/downloads/releases/sha256sum.txt).
PHP 8.6 is built with Visual Studio 2026 ("vs18") and needs those build tools instead.

To build on GitHub instead of a PC, start **Actions > Manual Build > Run workflow**.
It never starts by itself. Without "Publish" it builds, self-checks and smoke-tests both
flavours and keeps the zips as a run artifact for 14 days. With "Publish" (only from
`main`) it also attests them and creates a release. It uses the `windows-2022` runner, because that image
has Visual Studio 2022; `windows-latest` has Visual Studio 2026, which PHP 8.5 refuses.
The exact compiler version can differ slightly from a local build's, and `BUILDINFO.txt`
records it. When a new Redis for Windows release comes out, update `TEST_REDIS_VERSION`,
`TEST_REDIS_ZIP` and `TEST_REDIS_SHA256` in the workflow.

## Licence and disclaimer

Provided "as is", with no warranty and no liability (see the warning at the top and
sections 7 and 8 of the licence). The scripts, tests and documentation here are under the [Apache License 2.0](LICENSE).
The patch and the built DLLs carry the licences of the code they come from; see
[THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md). Security issues: see [SECURITY.md](SECURITY.md).
