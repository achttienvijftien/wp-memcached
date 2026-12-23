# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Persistent memcached connections with a tuned client (TCP_NODELAY, ketama hashing, 500ms connect timeout, overridable via `WP_MEMCACHED_CONNECT_TIMEOUT` or the `wp_memcached/client_options` filter, pre-registered via the `$wp_filter` global since the drop-in constructs before plugins load), configured once per php-fpm worker instead of a new TCP connection per request. The server list and the options are part of the persistent id, so a config change gets a fresh handle without a php-fpm restart and installs sharing a php-fpm pool never share a differently configured handle. Note for multi-server bucket configurations only: ketama changes key placement, so a rolling deploy mixes distributions; single-server setups (all current consumers) are unaffected.
- Modern batch cache API: `wp_cache_get_multiple()`, `wp_cache_set_multiple()`, `wp_cache_add_multiple()`, `wp_cache_delete_multiple()`, `wp_cache_flush_runtime()` and `wp_cache_supports()`. WordPress core's batch primes (meta, posts, terms, options) now read from memcached in a single getMulti round trip instead of the per-key compat fallback loop. Batch writes go through `set()` one key at a time, as ext-memcached's setMulti loops per key internally as well, so every key reports its own result and a failed write behaves exactly like a failed `wp_cache_set()`. A forced `wp_cache_get_multiple()` also evicts runtime values the server no longer has, and `wp_cache_flush_runtime()` also clears the per-operation debug log so long-running WP-CLI commands keep releasing it.
- GitHub Actions CI: phpcs, PHPStan and the wp-env test suite run on every push and pull request.
- PHPStan static analysis at level 6 with the WordPress extension, zero errors; run with `composer analyse`.
- Test suite (PHPUnit) with a real memcached server: unit tests for the cache class and `wp_cache_*` functions, plus integration tests running the drop-in as the live object cache inside WordPress via `@wordpress/env`. Run with `pnpm test`.

### Changed

- `WP_Object_Cache::$cache_hits` and `$cache_misses` are now public, matching WordPress core's `WP_Object_Cache` shape so diagnostics tools such as Query Monitor can read them.
- Bring the drop-in to the `achttienvijftien/building-techniques` coding standard (behavior-neutral): full docblocks, strict comparisons, explicit boolean precedence, no error silencing. phpcs now reports zero violations.
- Native return types on all `WP_Object_Cache` methods; parameters stay untyped on purpose since WordPress core calls them with mixed values. `flush()` now returns a real boolean instead of an int.
- The per-operation debug log (`group_ops`) is only recorded when debugging is enabled via `WP_MEMCACHED_DEBUG` or `WP_DEBUG`, removing per-request logging overhead in production. Stats counters are unaffected.

### Fixed

- `wp_cache_set_multi()` ignored its `$expire` and `$group` arguments (they were reassigned to their defaults in the delegation call), so caller-supplied expirations were silently dropped.
- `get_multi()` was broken on ext-memcached 3.x: it used the removed three-argument `getMulti()` signature (`ArgumentCountError` on every call, verified on 3.4.0) and would crash on any cache miss via an `array_combine()` size mismatch; it also resolved the server bucket from a stale loop variable. Misses now return `false` per key and fetched values land in the runtime cache.
- Values cached with an expiration above 30 days were never served: memcached reads such a number as a Unix timestamp, so e.g. a one-year transient expired the moment it was stored. Expirations above 30 days are now converted to a real future timestamp in `add()`, `set()`, `replace()`, `set_multi()` and `set_multiple()`.
- Stored empty values (`[]`, `0`, `'0'`, `''` and `-1`) were returned as `false`, so WordPress treated them as cache misses and queried the database again on every request, e.g. for posts without meta or terms. `get()` and `get_multiple()` now decide a hit from memcached's result instead of the value and return stored values unchanged; a server failure in `get()` now reports `$found` as false instead of true.

### Removed

- Unused `WP_Object_Cache::$cache_enabled` property.

## [1.1.1] - 2026-12-15

### Changed

- Bump `composer/installers` constraint from `^1.8 || ^2.0` to `^2.4.0` (path traversal fix, GHSA-cq4x-wmwc-7frq)

## [1.1.0] - 2024-12-05

### Changed

- Add `^2.0` to `composer/installers` constraint

## [1.0.0] - 2024-05-16

### Fixed

- Format code according to PHPCS results (still a lot of errors and warnings remaining)
- Fix PHP 8.2 dynamic properties deprecation warnings

### Added

- Add Composer file
- Add code styling tools

### Changed

- Rebrand plugin

## 0.1.7

- Improved escaping in debug output ported from [Memcached plugin](https://wordpress.org/plugins/memcached/) (props
  @batmoo).
- Fixed PHP notice when no Memcached server:port manuqally specified.

## 0.1.6

- Corrected documentation
- Corrected stats collection (props @johnbillion)

## 0.1.5

- Added support for PHP 7+ by changing to `__construct` and pre-initializing stats

## 0.1.3

- Added support for WP_CACHE_KEY_SALT allowing multiple sites to use the same Memcached server.

## 0.1.2

- Allows graceful fallback to database object cache in WordPress 3.7+ for users without PECL Memcached available.
- Fixes warning due to replace() call, as it does not take a compression argument in Memcached.

## 0.1.1

- Fixes a problem with the get_option() function and the return value of wp_cache_get() on Linux

## 0.1

- Initial release

[unreleased]: https://github.com/achttienvijftien/wp-memcached/compare/1.1.1...main

[1.1.1]: https://github.com/achttienvijftien/wp-memcached/compare/1.1.0...1.1.1

[1.1.0]: https://github.com/achttienvijftien/wp-memcached/compare/1.0.0...1.1.0

[1.0.0]: https://github.com/achttienvijftien/wp-memcached/compare/0.1.7...1.0.0
