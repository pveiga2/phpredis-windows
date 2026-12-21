# Security Policy

## Supported versions

Only the [latest release](https://github.com/pveiga2/phpredis-windows/releases/latest) is supported. A new release is built when PhpRedis, igbinary, LZ4 or Zstandard publish a security fix. Older releases get no fixes: update to the latest one.

## What to report where

| Problem in | Report to |
|---|---|
| PhpRedis itself (`php_redis.dll` behaviour, its commands, sessions, serializers, compression) | Upstream [PhpRedis](https://github.com/phpredis/phpredis/security). This repository builds the official PECL source with one build-file patch and does not change its C code. |
| igbinary itself | Upstream [igbinary](https://github.com/igbinary/igbinary/security). |
| PHP itself | The [PHP project](https://github.com/php/php-src/security). |
| The Windows build: the build script, the `config.w32` patch, the pinned inputs in `toolchain/`, the tests or the published files | This repository, as described below. |

If you are not sure which one it is, report it here.

## Reporting a vulnerability

Report it privately with GitHub's [private vulnerability reporting](https://github.com/pveiga2/phpredis-windows/security/advisories/new) (Security tab > Report a vulnerability). This is the only reporting channel. Please do not open a public issue or pull request for a vulnerability.

Include the release version, PHP version and flavour (NTS or TS), Windows version, the steps to reproduce and what an attacker gains. Replies and fixes happen in the private advisory. Once a fixed release is out, the advisory is published.
