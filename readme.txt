=== Cosmic Cache ===
Contributors: cosmiccache
Tags: cache, page cache, performance, optimization, cdn
Requires at least: 6.0
Tested up to: 7.1.3
Requires PHP: 8.0
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Serve pages from disk before WordPress boots, with optional object cache, asset optimization and CDN rewrite. Pure PHP, zero dependencies.

== Description ==

Cosmic Cache is a performance-oriented caching plugin:

* **Pre-boot page cache** — the `advanced-cache.php` drop-in serves pages
  from disk before WordPress is loaded (fail-open hot path).
* **Optional object cache** — `object-cache.php` drop-in on Redis or APCu
  with namespaced keys, auth/TLS support and prefix-scoped flush.
* **Asset optimization** — combine, defer, lazy-load, CDN rewrite and more,
  applied at drawtime.
* **Automatic cleanup** — serve-time TTL, disk-cap GC with oldest-first
  eviction, purge on post/term/comment events.
* **Preloader** — background warm-up with a persistent queue, overlap lock
  and `robots.txt` support.

No runtime dependencies: a self-contained plugin in pure PHP.

== Installation ==

1. Upload the `cosmic-cache` folder to `wp-content/plugins/` or use
   "Upload plugin" with the zip file.
2. Activate the plugin. Activation writes `wp-content/advanced-cache.php`
   as a Cosmic Cache-controlled drop-in.
3. Configure the cache in `Settings → Cosmic Cache`. Caching starts on
   the first request.

== Frequently Asked Questions ==

= The site goes blank after activation? =

The hot path is fail-open: any error lets WordPress start normally.
Make sure `wp-content` is writable by the PHP user.

= How do I clear the cache? =

From the admin bar with the "Purge cache" button, or:

    wp cosmic purge all

= I use Nginx: why might the cache be served directly? =

The plugin protects the cache root with `.htaccess`/`web.config`
(Apache/IIS), but Nginx does not read those files. Add a rule to your
site's `server {}` block that denies access to the cache root (while
leaving only the combined `.css`/`.js` assets public):

    location ~ ^/wp-content/cache/cosmic/ {
        location ~ \.(css|js)$ { }
        deny all;
    }

If you set a custom cache root with `COSMIC_CACHE_DIR`, adjust the path
accordingly.

= How do I offload the cached page body (X-Sendfile / X-Accel-Redirect)? =

The "Body delivery" setting chooses who sends the cached page bytes. By
default ("PHP") the drop-in uses `readfile()`. With "X-Sendfile"
(Apache) or "X-Accel-Redirect" (Nginx) the drop-in still computes the
cache key, TTL expiry and compression variant, but lets the web server
send the file from disk (zero-copy), freeing the PHP worker earlier.

WARNING: this is an **opt-in** choice that requires a configured server.
If the module (Apache) or location (Nginx) is missing, the server will
not deliver the file: the response has an empty body and, on Apache
without mod_xsendfile, the `X-Sendfile` header is exposed to the client.
Unlike the rest of the plugin, this mode is NOT fail-open in that case.
Enable it only if you can configure the web server; otherwise leave
"PHP" (no header is ever sent). Unknown values and paths outside the
cache root fall back to `readfile()` automatically.

Apache + mod_xsendfile (enable the module; the absolute path to the file
is sent in the header):

    # enable with: a2enmod xsendfile
    # if the cache root is outside the document root:
    XSendFilePath /path/to/wp-content/cache

Nginx (internal location mapping the cache root to a private URI):

    location /cosmic-cache/ {
        alias /path/to/wp-content/cache/cosmic/;
        internal;
    }

    # if you use a custom COSMIC_CACHE_DIR, use that path as the alias.
    # The location stays internal: never reachable from external requests,
    # so the cached .html/.gz/.br files are not downloadable.

= How do I warm the cache? =

    wp cosmic preload

The preloader respects `robots.txt`, configured exclusions and resumes
from a persistent queue on the next tick.

== Changelog ==

= 1.2.0 =
* CI/CD: integration covers sendfile and resolves Redis container dynamically;
  releases wait for the full CI gate; wordpress.org deploy is opt-in via the
  ENABLE_WPORG_DEPLOY variable; composer.lock is tracked; tests avoid
  clean-checkout and SIGPIPE failures; critical-css uses --page-url.
* Settings tabs group related fields in native fieldsets, the stale Critical
  CSS warning is a WordPress notice, and table columns adapt to mobile.
* Admin notices use WordPress notice severities/classes (errors for blocking
  issues, warnings for risks), a translatable prefix and deduplication.
* Tab labels and admin JavaScript strings are extracted/translated; field
  helpers no longer double-translate view strings.
* Admin form controls have explicit labels, descriptions and unique ids;
  tabs expose aria-current and the Redis password row shows textual state.
* Tools debug log reads only the last 100 lines without loading the whole
  file, explains how to toggle debug with WP-CLI/constant, and offers a
  noscript WP-CLI hint; notice drop-in detection reads only the header.
* Admin AJAX actions: accessible live-region feedback without HTML injection,
  explicit HTTP/network errors, busy buttons, and a confirmation for Purge all.
* Purge URL(s) reports processed URLs separately from cache files removed and
  flags URLs with no cached files; count messages use plural forms.
* Admin bar "Clear cache" is now a confirmed POST with redirect and one-shot
  feedback notice; refreshing the page no longer purges again.
* Admin Tools preload: explicit skip reasons (cache off, lock busy, bypass UA
  pattern matching the preloader), disabled button when the cache is off, and
  a bounded admin batch (10 URLs) with background drain for the rest.
* Critical CSS review flow: shared server-side draft preview with warnings and
  over-cap state, safe one-click revert that consumes the backup, single purge
  per action, stale flag cleared only on snippet edits, and confirmations
  before losing unsaved edits or discarding/reverting.
* Admin settings consistency: saves keep option and compiled config coherent
  (compile-first with error feedback), `cache_headers=false` disables all
  browser/CDN caching headers and 304 responses without purging HTML, CDN and
  sitemap URLs are validated, boolean fields parse explicit tokens, and
  malformed regex patterns are reported fail-open.
* Security and lifecycle hardening across settings, WP_CACHE, drop-in ownership,
  symlink/cache-root containment, preloader SSRF, Critical CSS fetching, and
  Redis credentials/TLS (kept in wp-config.php, never in settings).
* Page cache: RFC 9110 conditional requests, correct encoding negotiation,
  safe query/vary keys (array params, cookies, ports/IPv6), complete purge
  variants and extra invalidation hooks, coherent variant publication guarded
  by a cache generation, and robust preloader queue/locks/robots/sitemap/crawl.
* Object cache: key format v2 with legacy namespace flush, atomic counters,
  request-scoped runtime cache, complete API parity, standard `unserialize()`
  with optional class filter, and honest backend detection/failover.
* Optimization: removed unsafe CSS/JS minifiers and Delay JS; hardened DeferJS,
  LazyLoad, Combine, CDN rewrite, Critical CSS generator and conservative HTML
  minification.
* WooCommerce: purge products/shop on real CRUD, stock and variation hooks.
* Release/i18n: tokenizer-based POT extraction with plurals, contexts and
  `--check`, unified version/POT release guard for GitHub and wordpress.org,
  full release static gates and asset-only wordpress.org updates.

= 1.1.4 =
* Fix: the static posts page, scheduled (cron) publishing and pretty `/page/N/`
  pagination could stay stale after a new post — invalidation now covers them,
  plus CPT/taxonomy archives, reading-settings, Customizer and media edits.

= 1.1.3 =
* Fix: the release zip omitted `dropins/`, so admin uploads (including
  1.1.2) could not generate drop-ins at activation; the build now fails
  closed on missing runtime files. Activation file errors surface as clean
  admin notices instead of "unexpected output".
* Fix: browser caching relied solely on `mod_expires`, so images/CSS/JS
  had no cache headers on hosts without it; the `.htaccess` block now has
  a `mod_headers` fallback with the same TTLs.

= 1.1.2 =
* Release automation (GitHub workflow with version guard).

= 1.1.1 =
* New opt-in critical CSS generator (heuristic, no browser, no SaaS):
  "Generate from homepage" in Optimization, or `wp cosmic critical-css`.
  Drafts are reviewed before Apply and never applied automatically; the
  previous snippet is kept for one-click revert.
* Fix: the Optimization tab printed settings source as text from the
  lazy-load fields on (missing PHP tags).

= 1.1.0 =
* The pasted Critical CSS is now flagged as possibly stale when the theme
  or plugins change (admin notice with link to the Optimization tab);
  snippet provenance (hash, date, theme) is shown under the fields.
* Saving optimization or CDN settings now purges the page cache, so new
  HTML is rebuilt on the next visit.

= 1.0.3 =
* New opt-in "Body delivery" option: X-Sendfile (Apache) or X-Accel-Redirect
  (Nginx) to send cached page bytes from the web server (zero-copy).
  Fail-open for unknown values and paths outside the cache root; requires
  the configured module/location (FAQ). `tests/integration/sendfile.sh`.

= 1.0.2 =
* New opt-in (experimental) optimizations: JavaScript delay (Delay JS)
  and inline critical CSS (Critical CSS).
* `COMPARISON.md` comparison matrix with the major caching plugins.
* Full empirical verification: byte-identical, REST/block-editor purge,
  uninstall, expired TTL and disk capacity limit.

= 1.0.1 =
* Fix: saving one tab no longer resets the settings of the other tabs.
* Complete Italian localization (EN remains the main language).
* Rewritten field descriptions and `ttl` default set to 24h.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.0 =
Removed CSS/JS minification and Delay JS settings; check custom optimization
configuration after updating. Existing object-cache and page-cache namespaces
are regenerated/flushed automatically on upgrade. No action required for
default installs.

= 1.1.3 =
Reinstall from this zip if 1.1.2 activation reported a missing drop-in;
otherwise no action required.

= 1.1.2 =
No action required; release automation only.

= 1.1.1 =
No action required; the generator is opt-in and drafts are never applied
automatically.

= 1.1.0 =
Saving optimization settings now purges the cache once (pages re-warm on
next visit). The staleness notice appears only if Critical CSS is in use.

= 1.0.3 =
No action required; the new "Body delivery" option is disabled (PHP) by
default.

= 1.0.2 =
No action required; the new optimizations are disabled by default.

= 1.0.1 =
Fixes persistence across tabs of the admin page; no action required.

= 1.0.0 =
First version.
