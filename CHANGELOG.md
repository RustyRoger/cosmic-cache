# Changelog

All notable changes to Cosmic Cache are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.2.0] — 2026-12-31

### Added

- **Object-cache Redis connection hardening** (SEC-3/OC-4, D-3): password/ACL
  (`COSMIC_CACHE_REDIS_USERNAME`/`PASSWORD`), TLS (`COSMIC_CACHE_REDIS_TLS`),
  database selection (`COSMIC_CACHE_REDIS_DATABASE`) and `OPT_READ_TIMEOUT`
  support via constants/environment variables in `wp-config.php`; UI exposes
  host/port/database/timeout with a masked password indicator (secrets are
  never stored in settings or baked into the drop-in).
- **Object-cache key format v2** (OC-3/OC-11, SEC-4, D-8): URL-encoded group/key
  components with an unambiguous layout (`prefix:<blog_id>:<group>:<key>`,
  global `prefix:g:...`), glob-escaped SCAN patterns, versioned default prefix
  derived from `DB_NAME` + `table_prefix`, and upgrade flushing of the old/1.1.x
  namespaces on regeneration.

### Removed

- **CSS/JS minification and Delay JS removed** from the stable pipeline
  (`minify_css`, `minify_js`, `delay_js`, `delay_js_exclude` keys and UI):
  regex minifiers corrupted valid JS/CSS (OP-1/OP-6) and Delay JS executed
  inline dependencies early / no-op'd when combined with Defer JS
  (OP-3/OP-4). HTML minification (`minify_html`) now only strips plain
  comments and collapses inter-tag whitespace to a single space, preserving
  text/attribute whitespace and inline separation (OP-5).

### Fixed

- **CI/CD workflow hardening**: integration tests resolve the Redis container
  dynamically (Docker Compose names) and include `sendfile.sh`; release ships
  only after the full CI gate; wordpress.org deploy/assets are opt-in via the
  `ENABLE_WPORG_DEPLOY` repository variable; `composer.lock` is tracked; unit
  test bootstrap creates its temp roots so clean CI checkouts pass; integration
  scripts avoid SIGPIPE from `grep -q` under `pipefail`; `wp cosmic
  critical-css` uses `--page-url` to avoid colliding with WP-CLI's global
  `--url`.
- **Admin layout, grouping and stale warning visibility** (UI-L4, UI-L5,
  UI-L6): settings tabs group related controls in native `<fieldset>`/
  `<legend>` sections with shorter delivery help text, the Tools tab no
  longer repeats a "Tools" h2, the stale Critical CSS warning renders as an
  inline WordPress `notice-warning`, and the settings table column width is
  responsive below 782px instead of a fixed 240px.
- **Admin notices and feedback design system** (UI-M7, UI-M8): AJAX/tool
  results reuse WordPress `notice-*` classes and dashicons instead of
  hardcoded hex colors, so contrast follows the admin color scheme and
  forced-colors mode; blocking conditions render as `notice-error`, risks as
  `notice-warning`; the notice prefix is translatable, duplicate messages are
  deduplicated, and the global object-cache warning is not repeated on the
  Object Cache tab where the inline notice already explains the problem.
- **Admin tab labels and helper i18n** (UI-M4, UI-M5, F-16): tab labels are
  literal `__()` strings extracted into the POT with Italian translations;
  field helpers no longer re-translate already-translated view strings;
  JavaScript UI strings are localized from PHP and covered by POT checks.
- **Admin form labels and accessibility semantics** (UI-H1, UI-L1, UI-L2):
  every settings control has a unique id, an explicit `<label for>`, and
  `aria-describedby` pointing at its help text; checkbox labels are now the
  short setting name instead of the long description; the active tab sets
  `aria-current="page"`; the Redis password row shows a textual configured/not
  configured state naming `COSMIC_CACHE_REDIS_PASSWORD` instead of a fake
  disabled input.
- **Admin Tools debug/no-JS and notice header check** (F-12, F-13, F-18,
  F-19): the debug log viewer reads only a bounded tail window instead of
  loading the whole file, shows how to enable/disable logging (`wp cosmic
  debug on|off` or `COSMIC_CACHE_DEBUG`), and the Tools tab explains the
  WP-CLI fallback in `<noscript>`; the advanced-cache marker check reads
  only the file header instead of the full generated drop-in.
- **Admin AJAX feedback and confirmations** (UI-M1, UI-M9, UI-M10, UI-L3,
  F-15): the result live region stays in the DOM, messages are rendered with
  DOM/textContent instead of HTML, HTTP/network/invalid-JSON failures are
  reported distinctly, action buttons are disabled with `aria-busy` while a
  request is in flight, the spinner follows the real request, and "Purge all"
  asks for localized confirmation; all JS strings are localized from PHP.
- **Purge/admin count messages** (UI-M6, F-06): "Purge URL(s)" now
  distinguishes processed URLs from cache files removed and lists URLs with no
  cached files; purge and write-failure messages use singular/plural forms and
  locale-formatted numbers.
- **Admin bar Clear cache** (UI-H3, F-14): replaced the nonce-guarded GET
  link with a confirmed POST form to `admin-post.php` and a PRG redirect with
  a one-shot success/error notice; GET requests and invalid nonces never
  purge, and refreshing the page no longer repeats the wipe.
- **Admin Tools preload feedback** (F-05, F-11, F-17): the AJAX "Preload
  now" action reports explicit reasons (`disabled`, `locked`,
  `bypass_user_agent`, `no_urls`, `up_to_date`, `completed`, `in_progress`)
  instead of a misleading 0/0 success; the Tools button is disabled while
  the page cache is off and warns when `bypass_user_agents` would also block
  the preloader user agent; admin-triggered runs process a bounded batch of
  10 URLs and leave the rest to the scheduled drain so the request stays
  short.
- **Critical CSS admin flow** (UI-H2, UI-M2, UI-M3, F-07, F-08): draft review
  is rendered by one shared server-side helper (read-only CSS preview,
  warnings, over-cap state, Apply/Discard and Revert) so it survives reload
  and AJAX Generate identically; Apply backs up only after a successful save,
  Revert consumes the backup, and each action triggers a single page-cache
  purge; the stale flag is cleared only when the snippet content changes (not
  on enabled/exclude toggles); Apply/Discard/Revert ask for confirmation when
  the settings form has unsaved edits and Discard/Revert confirm explicitly.
- **Admin settings and configuration consistency** (F-01, F-02, F-03, F-04,
  F-09, F-10): admin saves compile the candidate runtime config before
  persisting and keep the previous option with an error notice when
  `config.php` cannot be written; settings feedback is rendered via the
  Settings API; `cache_headers=false` now disables `Cache-Control`,
  `Last-Modified`, `ETag` and `304` responses and no longer purges HTML when
  toggled; `cdn_url` is normalized to a validated origin and invalid CDN/
  sitemap URLs are rejected with an error while keeping the previous value;
  boolean fields accept explicit truthy/falsy tokens instead of PHP's
  string-to-bool cast; malformed regex patterns are reported with a warning
  while remaining fail-open at runtime.
- **Page cache serving and HTTP semantics** (PC-13, PC-25, PC-26, PC-27):
  `deflate` is no longer treated as a gzip alias, q-values and encoding aliases
  are negotiated correctly, `expire_variants()` removes all `.vary-*` siblings,
  conditional requests implement RFC 9110 weak/list/`*` `If-None-Match`,
  `If-None-Match` precedence over `If-Modified-Since` and inclusive IMS
  comparison, and an empty `Vary:` header is no longer emitted.
- **Page cache keys, purge and invalidation** (PC-4, PC-9, PC-10, PC-12, PC-17,
  PC-19, PC-20, PC-22, PC-24): array query values are either canonicalized in
  the key or bypassed on the hot path instead of colliding; cookie/login vary
  components are encoded canonically and logged-in cookies are selected
  deterministically; host keys keep explicit ports and accept IPv6 literals;
  purge normalizes trailing slashes, removes `.vary-*` siblings of pagination
  and query variants, captures old permalinks and term archives before
  slug/taxonomy changes or deletion, adds hooks for upgrader, user profiles,
  widget options and comment edits/deletion, and exposes filterable pagination
  limits; `cosmic_cache_is_cacheable` receives the native capture decision and
  can override it.
- **Page cache storage and preloader** (PC-3, PC-11, PC-14, PC-15, PC-16,
  PC-23, PC-28): `Disk::store()` validates compression results and removes
  stale variants on failure; variant publication is coherent and guarded by a
  generation counter so in-flight renders cannot repopulate a purged entry;
  the preloader drops ineligible URLs from the queue, explores all nested
  sitemaps breadth-first, parses multi-agent robots groups, empty specific
  groups and `*`/`$` wildcards, uses an atomic `flock` lock, a dedicated drain
  cron event and an interval-aware queue TTL, and the fallback crawl follows
  links up to depth 2 even when the homepage is already fresh.

- **Object-cache lifecycle and detection** (OC-7, OC-9/QA-5/QA-12/LC-12,
  OC-10, OC-12/SEC-5, OC-13): regeneration flushes the selected backend's
  current/legacy prefixes (APCu included, Redis untouched for APCu); deactivate
  and uninstall flush the active Cosmic namespace before removing the drop-in;
  failed generation sets an admin notice/transient; drop-in detection reads the
  baked backend/config by marker instead of substring matching (APCu drop-in
  no longer reported as Redis), Redis version probes use configured connection
  settings with a bounded timeout, APCu requires `apcu_enabled()`, benchmark
  keys use a short TTL with verified cleanup, and backend failover is reported
  as failure.
- **Object-cache semantics and parity** (OC-1, OC-5, OC-6, OC-14, OC-15,
  OC-2/D-1): `wp_cache_get()` reports `$found` correctly for `false`/`null`/
  misses; counters use atomic TTL-preserving Lua with zero clamping; `replace()`
  is atomic (`SET XX`); flush failures return `false`; request-scoped runtime
  cache with `$force` support and cached allowed-class filtering; Redis
  multiple writes are batched; `flush_group()` deletes SCAN batches as it goes;
  object cloning on write/read; TTL enforced for in-process/non-persistent
  entries; `wp_cache_delete_multiple()`, `supports('delete_multiple')`,
  `wp_cache_close()` returning `true`, `wp_cache_reset()` reset, and cache key
  validation added; standard `unserialize()` with optional
  `cosmic_cache_object_cache_allowed_classes` filter.
- **Optimization pipeline hardening**: DeferJS preserves script execution
  order, exact attribute names and inline bodies/newlines (OP-2); LazyLoad
  preserves HTML entities, skips `<picture>` and uses native lazy iframes
  (OP-8); `remove_query_strings` preserves entities and page links (OP-9);
  CDN rewriting replaces exact attributes, protects raw-text blocks and
  handles scheme-relative URLs/srcset data URIs (OP-10); Combine preserves
  defer/execution semantics, CSS media/root url/`@import` and GC/purge of
  bundles (OP-7/OP-11/OP-14); Critical CSS escapes the snippet, skips
  alternate stylesheets and uses a CSP-safe loader (OP-15); the critical CSS
  generator preserves cascade order and modern at-rules, fixes html/body
  matching and enforces same-origin TLS fetches/limits (OP-12/OP-13/SEC-6).
- **WooCommerce invalidation** (LC-7): product and shop pages are purged on
  WooCommerce CRUD create/update hooks, stock quantity/status changes,
  variation saves (including the parent product) and trash events,
  replacing the non-existent `woocommerce_product_object_updated` hook.
- **Release and i18n gates** (QA-14, QA-15): tokenizer-based POT extraction
  handles concatenated literals, PHP escapes, contexts and plural forms, reads
  the version from the plugin header and supports `--check`; `bin/verify-release.sh`
  enforces coherence across the plugin header, `COSMIC_CACHE_VERSION`,
  `readme.txt`, CHANGELOG and POT for both GitHub and wordpress.org releases;
  release builds run PHPStan/PHPCS before packaging; the wordpress.org
  readme/assets workflow deploys only when the push touches `readme.txt` or
  `.wordpress-org/`.

## [1.1.4] — 2026-10-16

### Fixed

- **Static posts page (`page_for_posts`) never purged**: with a static front
  page, publishing a post invalidated only `home_url('/')` — never the actual
  article listing. `post_urls()` now includes the posts page with its pretty
  (`/page/N/`) and query (`?paged=N`) pagination variants.
- **Scheduled (WP-Cron) publishing never purged**: `future → publish` fires no
  `save_post`, only the status transition, which was handled for unpublishing
  only. `transition_post_status` now purges in both directions, with
  `future_to_publish` / `publish_future_post` as a cron-safety net.
- **Pretty pagination siblings left stale**: each `/page/N/` (and
  `/comment-page-N/`) is a separate cache file; `purge_url()` now expands them
  for any purged URL, so manual/CLI purges cover pagination too.
- **Custom taxonomies and CPT archives**: invalidation looped only over
  `category`/`post_tag` and never purged the post-type archive; it now covers
  every taxonomy of the post type plus `get_post_type_archive_link()`.
- **Reading-settings and Customizer changes**: `show_on_front` /
  `page_on_front` / `page_for_posts` / `sticky_posts` and
  `customize_save_after` (which previously never purged) now trigger a full
  purge; media edits (`edit_attachment`) invalidate the parent post.
  8 new unit tests; PHPStan/PHPCS green.

## [1.1.3] — 2026-09-09

### Fixed

- **Release packaging**: `bin/build.sh` omitted `dropins/`, so every admin
  zip upload installed a plugin that could not generate its drop-ins at
  activation (PHP warnings as "unexpected output" + missing drop-in
  notice) — including the v1.1.2 zip. The templates ship again, the build
  fails closed when a runtime file is missing from the zip, and the
  release workflow asserts the zip contents. New `PackagingTest` pins the
  runtime file list.
- **Silent activation I/O**: template reads (`write_advanced_cache()`,
  object-cache generator, `source()`) and `wp-config.php` reads/writes no
  longer emit warnings on failure — incomplete uploads or unwritable files
  now surface as clean admin notices (new `advanced_cache_write_failed`
  message) instead of "unexpected output" during activation.
- **Browser caching without mod_expires**: image/CSS/JS caching relied
  solely on `ExpiresByType`, so hosts without `mod_expires` (common on
  shared hosting) served them with no cache headers at all — Lighthouse
  "Use efficient cache lifetimes" flagged megabytes. The `.htaccess` block
  now adds a `mod_headers` `FilesMatch` fallback with the same TTLs
  (CSS/JS 1 year immutable, content images 1 month non-immutable).

## [1.1.2] — 2026-09-09

### Added

- **Release automation**: new `release.yml` workflow — pushing a `v*` tag
  runs a version-coherence guard (tag vs plugin header vs `readme.txt`
  Stable tag vs CHANGELOG section, blocking on mismatch), rebuilds
  `cosmic-cache.zip` from scratch and publishes the GitHub Release with
  notes extracted from the CHANGELOG section.

## [1.1.1] — 2026-09-09

### Added

- **Critical CSS generator (heuristic, manual-only)**: new opt-in
  `CriticalGenerator` + `CssParser` (zero dependencies, no browser, no SaaS)
  that analyzes the homepage stylesheets, matches selectors against the
  above-the-fold DOM (header/nav/hero + bounded body prefix) and saves a
  draft with metrics (rules kept/dropped, bytes, warnings) for human review.
  Conservative by design: pseudos, attribute selectors and anything unjudged
  are kept; print-only rules dropped. Budgets: 5 URLs, 1 MB CSS, 20 s, 30 KB
  inline cap (force to override). Generate from the Optimization tab
  (AJAX, ext-dom required with graceful message) or
  `wp cosmic critical-css [--url=..] [--apply] [--force]`; Apply backs up
  for one-click revert and reuses the stale/provenance tracking below.
  A `cosmic_cache_critical_provider` filter lets VPS owners plug a
  headless-Chromium result in. 10 unit tests.

## [1.1.0] — 2026-09-09

### Added

- **Critical CSS staleness tracking**: the pasted snippet is now flagged as
  possibly stale when the theme switches, a plugin/theme update installs,
  the Customizer saves, or Elementor regenerates styles (`switch_theme`,
  `upgrader_process_complete`, `customize_save_after`,
  `elementor/editor/after_save`). An admin notice links to the Optimization
  tab while the feature is in use; saving a fresh snippet clears the flag
  and records provenance (hash, date, theme/version) shown under the
  Critical CSS fields. Fail-open throughout: nothing is ever auto-disabled.
  4 unit tests.

### Fixed

- Saving optimization or CDN settings now purges the page cache: the purge
  key list (`SettingsPage::html_purge_keys()`) covers the whole HTML
  pipeline (minify/combine/defer/delay/critical/lazyload, excludes lists,
  `remove_emoji`, `dns_prefetch`, `remove_query_strings`) and the CDN
  rewrite, not just the page-cache keys. Previously a new critical snippet
  (or combine/defer change) left old HTML on disk until TTL/purge.

### Documentation

- `COMPARISON.md` aligned to 1.0.3: server-assisted body delivery via
  X-Sendfile / X-Accel-Redirect marked as implemented (opt-in, requires a
  server module/location); "Remove unused CSS" stays an honest `✗` — the
  local-heuristic approach was rejected to keep the no-SaaS / fail-open
  guarantee.
- Repo hygiene: English README/CHANGELOG, LICENSE, CONTRIBUTING,
  SECURITY.md; CI update; integration-test fixes (byte-identical trap
  restore, portable temp dir); README updates.

## [1.0.3] — 2026-08-17

### Added

- **Server-assisted body delivery (X-Sendfile / X-Accel-Redirect)**: new
  `serve_method` option (default `php`). With `x-sendfile` (Apache
  `mod_xsendfile`) or `x-accel-redirect` (Nginx, `internal` location
  `/cosmic-cache/`) the drop-in still computes the key/TTL/encoding but the
  header releases the bytes to the web server (zero-copy). Unknown values and
  paths outside the cache root fall back to `readfile()` (fail-open); the
  server configuration stays the operator's responsibility (FAQ in
  readme.txt). 4 unit tests + integration script `tests/integration/sendfile.sh`.

## [1.0.2] — 2026-08-17

### Added

- **Delay JS**: opt-in optimization (`delay_js`) that turns classic scripts
  into delayed loading (scroll/mousedown/touchstart/keydown, with a 3s
  fallback). Ignores JSON-LD/JSON, `async`/`defer`/`module`, inline scripts
  and scripts in `delay_js_exclude`. Stage
  `cosmic_cache_html_stage_delayjs`, 4 unit tests, i18n strings.
- **Critical CSS**: opt-in optimization (`critical_css_enabled`) that injects
  critical CSS inline before the first stylesheet and loads the full sheet via
  `rel="preload"` + `onload` swap with a `<noscript>` fallback. Respects
  existing `preload`/`onload` headers, `media != all` and
  `critical_css_exclude`. New helper `cosmic_field_textarea`, 5 unit tests,
  i18n strings.
- **`COMPARISON.md`**: documentation comparison matrix (2026 data) with
  WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest
  Cache, FlyingPress, Cache Enabler and Hummingbird, plus an honest "where
  Cosmic Cache stands" section and live benchmarks.

### Verification

- Pipeline updated: `cleanup → combine → criticalcss → minify → defer →
  delayjs → lazyload → cdn`.
- Empirical checks closed on the live container (WP 7.0.2): homepage
  byte-identical with X-Cache HIT; REST post-save purge (block editor) and
  REST posts; uninstall without leftovers (drop-in, cache dir, `WP_CACHE`
  marker, options, cron); expired TTL treated as a miss and file regenerated;
  disk cap with oldest-first eviction.
- `ab -n 500 -c 10` in-container benchmark: uncached 173 req/s (~58 ms) vs
  cached hit 13 826 req/s (~0.7 ms) — ~80x; pre-boot serve confirmed
  (0.07–0.13 ms).

## [1.0.1] — 2026-08-17

### Fixed

- Settings persistence: saving one tab of the admin page no longer resets the
  settings of the other tabs. `SettingsPage::sanitize()` now merges POST input
  onto saved values instead of restarting from defaults (regression test in
  `AdminTest`).
- Removal of the `example.com` placeholders from the plugin header and
  translation file headers (no reference site available yet).

### Improved

- Complete Italian localization (`cosmic-cache-it_IT.po`/`.mo`, 129 strings):
  the panel follows the site locale automatically; English stays the primary
  language. `build.sh` compiles every `.po` and removes orphaned `.mo` files.
- `ttl` default raised to 86400 s (24h): purge events already handle
  invalidation and the serve-time TTL removes expired files.
- Field descriptions rewritten (EN + IT): TTL expiry, query whitelist,
  gzip/brotli costs, CSS/JS combine risks, lazy-load, Redis configuration.
- Numeric fields with `min`/`max`/`step` constraints in the markup (`ttl`,
  `preload_interval`, `object_cache_port`).

## [1.0.0] — 2026-08-15

Initial release. Implements the full pipeline described in the project spec.

### Page cache (hot path)

- `advanced-cache.php` drop-in compiled from source, serving pages from disk
  before WordPress boots.
- Fail-open dispatch: any hot-path error lets WordPress start.
- `Content-Encoding` negotiation with precompressed gzip/brotli variants.
- `ETag`/`Last-Modified` with 304 and correct HEAD handling.
- Serve-time TTL: an expired file is removed (all variants) and treated as a
  miss.
- Variation for mobile, cookies and logged-in users (`.vary-<hash>`).
- Two-level bypass (hot path + capture) with query whitelist.

### Storage and integrity

- Atomic writes (`flock` + rename) and per-run GC budget.
- Disk cap (50 000 entries) with oldest-first eviction and orphaned `.tmp`
  sweep.
- `config.php` invalidated via `opcache_invalidate()` on every rewrite.
- Complete purge on post/terms/comments including paginated variants,
  tag/author/date archives and paginated home.
- Symlink-safe `delete_tree()`.

### Object cache (optional)

- `object-cache.php` drop-in on APCu, Redis and Memcached.
- Prefix-scoped flush (never a global `apcu_clear_cache()`).
- `incr`/`decr` read-modify-write, `replace`/`exists`, backend aliasing as
  `wp_object_cache`.

### Services

- Preloader with persistent transient queue, bounded batch, overlap lock
  (stale timeout), `robots.txt` support (User-agent groups, prefix-match) and
  `stored` metrics based on real disk writes.
- Drawtime asset optimization (combine, defer, lazy-load, CDN).
- `wp cosmic` CLI (purge, preload), admin bar, cleanup cron.

### Security

- `ABSPATH` and minimum PHP version guards also in compiled code.
- SSRF guard in the preloader sitemap crawl.
- Permission verification (capability/user) in destructive CLI commands.

### Tests

- 160+ unit test suite with a WordPress-less bootstrap (WP stubs).
- Regressions for hot path, purge, storage, preloader and hardening.
- End-to-end integration suite (smoke/extended/deactivate) verified on a real
  podman container from a wiped volume.
- Lint on all PHP files; PHP 8.0–8.5 CI matrix.

### Packaging and quality

- `readme.txt`, `CHANGELOG.md` and `languages/cosmic-cache.pot` (124 strings)
  generated by `bin/extract-pot.php` without wp-cli.
- `bin/build.sh` produces `cosmic-cache.zip` (runtime only; no tests/dev).
- PHPStan level 5 (official WP/Woo/CLI stubs) and PHPCS (hygiene gate) green.
- Separate CI jobs: 8.0–8.5 matrix, static analysis, integration (docker) and
  zip build on `v*` tags.

### Pre-release hardening (2026-08-15)

- Integration suite bootstrap: idempotent `tests/integration/bootstrap.sh`
  (installs WP, activates the plugin, opts in `enabled:true`, seeds a post,
  purges), wired into the `integration` CI job before smoke.
- Fixes from the clean-container run: warm-up/retry in `smoke.sh` and
  `extended.sh` for the opcache race after `config.php` recompilation.
- `Debug.log` now honors `COSMIC_CACHE_DIR` (no longer hardcoded).
- CLI: `wp cosmic purge`/`preload` require confirmation (`WP_CLI::confirm()`)
  without `--yes` when an authenticated user exists.
- `cosmic_cache_write_failures` counter capped at 1000 and reset on every
  successful store.
- `Accept-Encoding` with q-values (`br;q=0`): a variant disabled by the client
  is never served.
- Browser caching of versioned static files (`?ver=`): `mod_expires`/
  `mod_headers` block written into the root `.htaccess` (idempotent
  install/remove, follows the `enabled` flag), with Nginx FAQ snippet.
  Resolves the Lighthouse "Use efficient cache lifetimes" audit flagged on the
  live container.

[Unreleased]: https://github.com/RustyRoger/cosmic-cache/compare/v1.2.0...HEAD
[1.2.0]: https://github.com/RustyRoger/cosmic-cache/compare/v1.1.4...v1.2.0
[1.1.4]: https://github.com/RustyRoger/cosmic-cache/compare/v1.1.3...v1.1.4
[1.1.3]: https://github.com/RustyRoger/cosmic-cache/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/RustyRoger/cosmic-cache/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/RustyRoger/cosmic-cache/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/RustyRoger/cosmic-cache/compare/v1.0.3...v1.1.0
[1.0.3]: https://github.com/RustyRoger/cosmic-cache/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/RustyRoger/cosmic-cache/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/RustyRoger/cosmic-cache/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/RustyRoger/cosmic-cache/releases/tag/v1.0.0
