# Third-party notices

The scripts, tests and documentation in this repository are under the
[Apache License 2.0](LICENSE), except
[`patches/phpredis-6.3.0-config.w32.patch`](patches/phpredis-6.3.0-config.w32.patch),
which changes PhpRedis's own `config.w32` and is under the PHP License 3.01 like the
file it changes.

The DLLs that the build produces are made from the third-party code below. Each
release zip carries these licence texts in its `licenses` folder, and this file as
`THIRD-PARTY-NOTICES.txt`.

| Component | Version | Ends up in | Licence | Licence file in the zip |
| --- | --- | --- | --- | --- |
| [PhpRedis](https://github.com/phpredis/phpredis) | 6.3.0 | `php_redis.dll` | PHP License 3.01 | `licenses/phpredis-LICENSE.txt` |
| [liblzf](http://software.schmorp.de/pkg/liblzf.html) (PhpRedis's submodule, [nemequ/liblzf](https://github.com/nemequ/liblzf)) | commit `fb25820` | `php_redis.dll` | BSD 2-clause (or GPL-2.0-or-later, at the user's choice) | `licenses/liblzf-LICENSE.txt` |
| [LZ4](https://github.com/lz4/lz4) library (`lib/lz4.c`, `lib/lz4hc.c`) | 1.11.1 | `php_redis.dll` | BSD 2-clause | `licenses/lz4-LICENSE.txt` |
| [Zstandard](https://github.com/facebook/zstd) (static `libzstd_a.lib` from the PHP SDK dependencies) | 1.6.0 | `php_redis.dll` | BSD 3-clause or GPL-2.0, at the user's choice | `licenses/zstd-LICENSE.txt`, `licenses/zstd-COPYING.txt` |
| [igbinary](https://github.com/igbinary/igbinary) (only in the zips with igbinary) | 3.2.17RC1 | `php_igbinary.dll` | BSD 3-clause | `licenses/igbinary-COPYING.txt` |
| PHP headers and import library (devel pack) | 8.5.x | every DLL | PHP License 3.01 | `licenses/phpredis-LICENSE.txt` (same text) |

## PHP License acknowledgement

The PHP License 3.01 asks binary redistributions to carry this line:

> This product includes PHP software, freely available from
> <http://www.php.net/software/>.

## No warranty

These DLLs are provided "as is", without warranties or conditions of any kind, and without
liability for any damage they cause (sections 7 and 8 of the Apache License 2.0, and the
disclaimers in each licence above). No claim is made that they are suitable for production
or any other particular use; whether and where you use them is your decision and your
responsibility.

## Names and trademarks

This is an independent build. It is not made, endorsed or supported by the PhpRedis,
igbinary, PHP, LZ4 or Zstandard projects, or by Redis Ltd. "Redis" is a trademark of
Redis Ltd.; "PHP" is a trademark of The PHP Group. The names are used here only to
say what the files are built from.
