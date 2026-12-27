# WP Mangaverse — Build Notes

Living build log for the manga/manhwa reader plugin. Spec of record:
`C:\Users\ashus\Local Sites\test-site\app\public\MANGA_MANHWA_PLUGIN_SPEC.md` (Rev 4).

Plugin root: `wp-content/plugins/wp-mangaverse/`
Text domain: `wp-mangaverse` · REST namespace: `wp-mangaverse/v1` · Namespace `WP_Mangaverse\` → `includes/` (PSR-4 via custom autoloader).

## Current update — 2026-12-26

Final sync milestone confirmed: **53 reading-state checks + 36 real API checks
pass; all 38 PHP files pass PHP 8.1 syntax checks**. Test fixtures/users are fully
removed. Saved progress and history/bookmark sync are complete; the complete
plugin is not release-ready. **Next: chapter SEO/sitemaps.** Phase 2's remaining
packaging/verification stays deferred; Phases 4–5 remain incomplete. See
[PROGRESS.md](PROGRESS.md) for the current phase summary.

### Phase 3 saved progress and history/bookmarks

Implemented guest local progress/bookmarks and authenticated owner-scoped REST
history/bookmark sync. Resume is explicit. Offline writes are buffered and retried;
stale progress revisions produce a choice instead of overwriting newer data.
Bookmarks are idempotent by user/chapter/page. Page and parent visibility checks
apply to state access; private state responses are no-store. An uncached AJAX
bootstrap supplies cookie-session identity/nonce without personal data in HTML.
Account changes rebind the cache safely and never upload another account's queue.

**53 reading-state checks pass** across actual HTTP authentication/ownership tests
and Chromium/WebKit. Includes concurrent writes, withdrawn-history replacement,
guest resume, offline replay, explicit conflicts, switched accounts and blocked
storage. Schema **1.3.0** adds a revision column to the existing history table;
table prefixes and deferred Phase 2 packaging are unchanged. See
[STATE_SYNC.md](STATE_SYNC.md). Next: chapter SEO/sitemaps.

### Phase 3 controls and chapter navigation

Added dark/light/sepia appearance, brightness overlays, fit modes, fullscreen,
interruptible vertical auto-scroll/speed and shortcut help. Previous/next links
use a public navigation endpoint with same-series DECIMAL ordering and published
status filtering. Null boundaries, hidden parents/chapters and locked metadata
are handled. No schema change or user-specific response was introduced.

In-reader chapter swaps replace the current DOM window and retain mode/direction,
fit and browser URL/history. Opt-in vertical continuation stops before locked
chapters and does not skip a newly loaded short chapter merely for fitting on
screen. Preference storage is optional sessionStorage; progress sync is still
pending. Page exit stops requests/observers/animation and leaves bounded snapshot
disposal to the browser. Test images now have separate URLs for separate chapters.

**56 controls browser checks pass** in Chromium and WebKit, alongside 36 vertical
and 46 paged browser checks. The API integration suite now passes **36 checks**;
standalone endpoint checks are 34 and schema checks 14. Native long-to-short
navigation, fullscreen, history, navigation errors and locked swaps are covered.
See [READER.md](READER.md). Saved progress and sync are now implemented; SEO remains.

### Phase 3 paged reader and spreads

Added single-page RTL/LTR and double-page modes. Spread grouping leaves the first
page alone by default (user override), isolates landscapes and handles odd final
pages. RTL reverses visual placement and arrow/swipe direction while preserving
logical order. Includes previous/next page buttons, jump-to-spread, narrow-screen
single-page fallback and mode/resize position retention. Paged mode mounts only
one or two images; vertical windowing resumes on mode change.

**46 Chromium/WebKit paged-browser checks pass**, including image dimensions and
pixel decoding. Geometry checks verify covers, panoramas, odd counts and no
missing/duplicate pages. Existing vertical browser regression checks pass 36/36.
Test PNG generation now writes valid RGB chunks/CRCs for consistent decoding in
both engines. Build copies are refreshed; no schema changes were needed.
See [READER.md](READER.md). Controls and chapter transitions are now implemented.

### Phase 3 vertical reader

Implemented the isolated vertical reader with public API loading, intrinsic
aspect-ratio placeholders, IntersectionObserver/scroll-driven windowing and
ResizeObserver geometry updates. Standard tall slices use five mounted images;
short slices expand only enough to fill the viewport. Offscreen images are
detached. Includes page jumps, progress, series link, loading/empty/error states,
API/image retries, locked/private server checks and pretty/query URL support.

Source/build assets and a dependency-free copy build are included. **36 browser
checks pass across Chromium and mobile-viewport WebKit** with 500-page fixtures;
geometry tests pass and API/list integration regressions pass 27/27 and 22/22.
WebKit resize and fractional-scroll jump issues found in testing were fixed.
All 37 PHP files pass PHP 8.1 syntax checks; JavaScript syntax checks pass and
fixture cleanup is confirmed in the database.
Physical-device/full-size-image memory benchmarks remain Phase 5 work.
See [READER.md](READER.md) for build/test commands and remaining reader features.

### Phase 3 series chapter list

Replaced the series-template placeholder with a server-rendered chapter list.
`Frontend/ChapterList.php` calls the chapter endpoint directly, sharing published
content and parent-series visibility rules. Newest-first numeric order, 50 rows
per page (`chapter_page` query parameter), reader links, locked/coin labels,
previous/next links and recoverable invalid-page states are implemented. Scoped
`assets/build/series.css` is enqueued on series pages only, excluding the reader.

**22 WordPress integration checks pass**, including live frontend HTTP checks for
template rendering, stylesheet loading and title escaping, plus pagination,
empty lists and unpublished/password-protected content. Temporary fixtures are
removed after testing. Vertical and paged readers are now implemented.

### Phase 3 chapter API

Implemented `API/RestController.php` and `API/Endpoints/Chapters.php`, wired to
`rest_api_init`. Public GET routes provide paginated published chapter metadata,
ID and series/slug lookup, and ordered unlocked page manifests. Password-protected
and unpublished content is hidden; locked manifests return 403. Storage/database
failures return 503. Public payloads contain no user state or storage credentials.
See [API.md](API.md) for routes, examples, errors and verification scope.

API verification: **33 endpoint checks + 14 WordPress schema checks pass on PHP
8.1.29 and PHP 8.5.4**; **27 real WordPress/SQL integration checks pass** and all
**33 PHP files** pass PHP 8.1 syntax checks. Scheduler
regression checks still pass 7/7 on PHP 8.1. Earlier 28-file counts below describe
the scheduler milestone before these API additions.

Database connectivity is resolved: Local's php.ini supplies MySQL port 10060.
Use the workspace `tools\wp.cmd` launcher (PHP 8.1.29, WP-CLI 2.10.0, MySQL 8.0.16).
Database queries, plugin commands and REST dispatch work; actual HTTP validation
returns 400 for ID zero. Local lacks mysqlcheck, so `wp db check` is unavailable.
Review fixes cover parent-query failures incorrectly becoming 404s, URL-generation
failures, and oversized ID/page validation. Integration fixtures were cleaned up.
Phase 2 remains deferred; chapter SEO/sitemaps remain pending in Phase 3.

This section supersedes older implementation status and environment claims below.
Phase 1 is implemented; Phase 2 is mostly implemented; Phase 3 has the chapter API,
series chapter list, vertical and paged readers. The plugin is not release-ready.

- Madara importer and WP-CLI commands, including dry-run, are implemented.
- Release sweep polish includes batched publication and next-release scheduling.
- Database version is **1.2.0**. Canonical tables are `{$wpdb->prefix}mangaverse_*`;
  ownership-checked migration preserves Madara's separate `manga_*` tables.
- Added the Action Scheduler loader and dependency/lockfile. The supported shared
  loader replaces the originally planned prefixed bundle. Scheduler duplicate
  checks and cancellation use the `wp-mangaverse` group. Dispatch waits for
  initialization and falls back to WP-Cron on rejected actions or exceptions.
- **Dependency installation remains blocked:** Composer could not write the
  archive and a temporary download could not connect to GitHub. The scheduler
  is not bundled yet. Run `composer install --no-dev --prefer-dist`, verify inside
  WordPress, and check WordPress minimum-version compatibility before release.

Verification: **28 PHP files pass PHP 8.1 syntax checks**; scheduler regression
tests pass **7/7 on both PHP 8.1.29 and PHP 8.5.4**. Composer validation passes with
root-version and exact-pin warnings. Current default CLI is PHP 8.5.4; Local's
PHP 8.1.29 CLI is available. Earlier smoke suites below have not been rerun.

Remaining: finish Phase 2 packaging/runtime checks, cloud-driver verification and
importer fixtures; implement sitemaps. Phases 4–5 remain outstanding.
See [PROGRESS.md](PROGRESS.md) for the current handoff.

---

## Environment

| Item | Value |
|---|---|
| Local stack | Local by Flywheel, PHP 8.1.29 CLI |
| PHP extensions | GD (WebP ✓ AVIF ✓), Imagick ✓, zip ✓, curl ✓, fileinfo ✓, zlib ✓ |
| Tooling | composer, wp-cli, node — all on PATH |
| Platform | Windows / PowerShell 5.1 (write temp test scripts to `C:\Users\ashus\AppData\Local\Temp\opencode\`; avoid inline `php -r`) |

---

## Phase 1 — Bootstrap & Core (COMPLETE, all smoke tests PASS)

### Files

| File | Purpose |
|---|---|
| `wp-mangaverse.php` | Plugin header, constants (`WP_MANGAVERSE_VERSION/FILE/DIR/URL`), bootstrap |
| `includes/Autoloader.php` | PSR-4 autoloader, `WP_Mangaverse\` → `includes/` |
| `includes/Plugin.php` | Lifecycle container: activation/deactivation, init hooks, component wiring |
| `includes/Core/PostTypes.php` | `manga_series` CPT with explicit capability map (`mangaverse_edit_series`), `map_meta_cap` |
| `includes/Core/Taxonomies.php` | 6 taxonomies: genre, tag, author, status, type, franchise. Slugs namespaced (`manga-genre`, `manga-tag`, `manga-author`, …) to avoid shadowing core `tag`/`author` rewrite rules. Default terms seeded via option `wp_mangaverse_default_terms_seeded` (WP has no `default_terms` arg) |
| `includes/Core/Capabilities.php` | Roles: Scanlator / Editor / Admin; option `wp_mangaverse_roles_version` (`1.0.0`) for idempotent upgrades |
| `includes/Core/RewriteRules.php` | Chapter rule `manga/{series}/{chapter}/` → `mangaverse_chapter` query var; pattern excludes `page$|feed$`; `remove()` does ownership-based cleanup; `maybe_flush()` admin self-heal |
| `includes/Database/Migrations.php` | 6 spec tables + internal `wp_manga_jobs` via dbDelta, `DB_VERSION='1.1.0'`, option `wp_mangaverse_db_version`, `maybe_upgrade()` on init |
| `templates/single-manga.php` | Series landing template |
| `templates/archive-manga.php` | Archive grid |
| `templates/reader-app.php` | Reader shell — isolated island with `data-rest=".../wp-mangaverse/v1"` + nonce |
| `uninstall.php` | Keep-data by default; wipes only when option `wp_mangaverse_delete_data_on_uninstall` is set |
| `composer.json`, `readme.txt` | Metadata / WP.org readme |

### Database schema (Phase 1)

`wp_manga_chapters` · `wp_manga_pages` · `wp_manga_history` · `wp_manga_bookmarks` · `wp_manga_unlocks` · `wp_manga_coin_ledger`

Key columns: `DECIMAL(6,2)` chapter numbers; `manga_pages.object_key` is **driver-relative** (no absolute URLs, no credentials in DB); `status` column (`draft|scheduled|published|private`).

### Gotchas hit & fixed during Phase 1

1. **Activation runs after `init`** → register components immediately + flush rewrite rules at end of activation.
2. **`WP_Rewrite::init()` never resets `extra_rules_top`**; `rewrite_rules()` merges permastruct rules into it (sticky within request) → deactivation must do ownership-based cleanup, not blind reset.
3. **Taxonomy rewrite slugs must be namespaced** (`manga-tag`, `manga-author`) — bare `tag`/`author` shadow core rules.
4. **dbDelta formatting**: `PRIMARY KEY  (id),` (two spaces) or dbDelta silently skips the key.
5. **WP has no `default_terms` taxonomy arg** → seed explicitly via option.

---

## Phase 2 — Ingestion & Storage (IN PROGRESS)

### 2.1 Settings + Storage core (DONE)

| File | Purpose |
|---|---|
| `includes/Settings.php` | Flat option `wp_mangaverse_settings` with typed defaults: storage driver, S3/R2/Bunny credentials, image pipeline (format/quality/max-dim), queue backend, preview pages. Lazy singleton, `get/set/update/all` |
| `includes/Storage/Contracts/StorageDriverInterface.php` | Driver contract: `id/label/is_configured/store/url/signed_url/exists/delete`. Drivers resolve **object keys → URLs**; credentials never persisted |
| `includes/Storage/StorageManager.php` | Driver registry + resolution. `current()` (settings-selected, falls back to `local` if unconfigured), `for_chapter_driver()` (per-row `storage_driver`), `normalize_key()` (strips traversal/`..`, collapses slashes) |
| `includes/Storage/Drivers/LocalDriver.php` | `wp-content/uploads/manga/{series}/{chapter}/…`. Path traversal contained via normalize + realpath prefix check |
| `includes/Storage/UrlSigner.php` | WP-salts HMAC signing (`_mv_exp` / `_mv_sig`) for drivers without native signed URLs; `verify_request()` for MediaShield gate (Phase 4) |

### 2.2 Remote drivers (DONE, awaiting live-credential verification)

| File | Purpose |
|---|---|
| `includes/Storage/Drivers/S3Driver.php` | Pure-PHP AWS SigV4 (no SDK). Covers S3, Wasabi, Backblaze B2 (S3 API), DigitalOcean Spaces. Native presigned GET URLs (query auth, `UNSIGNED-PAYLOAD`). Path-style + virtual-host addressing |
| `includes/Storage/Drivers/BunnyDriver.php` | BunnyCDN Storage API (`storage.bunnycdn.com/{zone}/{key}`, `AccessKey` header). URL uses pull-zone base (`bunny_cdn_url`) when set; falls back to UrlSigner for signed URLs |

Driver IDs: `local` · `s3` (generic endpoint) · `r2` (endpoint derived `https://{account}.r2.cloudflarestorage.com`, path-style forced) · `bunny`.

### 2.3 Image pipeline (DONE)

| File | Purpose |
|---|---|
| `includes/Media/CodecDetector.php` | Magic-byte sniffing (`jpeg/png/gif/webp/avif`), codec→MIME/extension map. Never trusts file extensions |
| `includes/Media/ImageOptimizer.php` | Imagick-first, GD fallback. Auto-orient, downscale to `image_max_dimension`, strip metadata, convert to `image_format` (`webp`/`avif`/`original`), quality control. Fast-copy path when codec + dimensions already match. Animated frames: first frame only. JPEG target flattens alpha on white. Returns `{path, format, mime, width, height, optimized, engine}` or `WP_Error` |

Verified on this stack: PNG→WebP (100×200 from 400×800 @ max 200), original-format GD resize, AVIF via Imagick, corrupt/missing errors, auto-mkdir, quality scaling, GD WebP path.

### 2.4 Archive extraction + durable job queue (DONE — AS bundling still pending)

| File | Purpose |
|---|---|
| `includes/Media/ArchiveExtractor.php` | `.zip`/`.cbz` (ZipArchive) + `.rar` when pecl rar exists. Streams entries into **plugin-generated filenames** (zip-slip/absolute-path/symlink entries structurally impossible), natural sort (`strnatcasecmp`: 1, 2, 10), skips `__MACOSX`, hidden/OS junk, non-image extensions. Entry-count (5000) + total-bytes (512 MiB) guards, both filterable |
| `includes/Media/IngestionQueue.php` | Durable queue in `wp_manga_jobs`; AS/WP-Cron act only as **triggers** (`wp_mangaverse_run_queue`), so job state/UI is identical on either backend. Atomic `UPDATE … WHERE status='queued'` claim prevents double-processing. Time-budgeted batches (`queue_batch_size`, 25s filterable), exponential retry backoff (1/2/4 min capped at 1h), progress throttle, cancel/retry/list APIs. Ingest pipeline: extract → CodecDetector re-check → ImageOptimizer → store via driver → `wp_manga_pages` rows → chapter finalize (`draft` until complete, so no empty published chapters). Failures compensate: page rows, chapter row, stored objects, temp dir. Fires `mangaverse_chapter_published`. Includes hourly release sweep (`wp_mangaverse_release_sweep`) flipping `scheduled → published` at `release_date` (UTC), and deactivation unschedules both hooks |

Migration `DB_VERSION` bumped `1.0.0 → 1.1.0` adding `wp_manga_jobs` (queue infrastructure, not spec content). No changes to the 6 spec tables.

> **Pending (2.4b):** bundle Action Scheduler into `vendor-prefixed/` (composer + strauss). Current detection uses standard `as_schedule_single_action`/`as_has_scheduled_action`; a prefixed bridge is needed at bundling time.

### 2.5 Admin bulk upload + job status (DONE)

| File | Purpose |
|---|---|
| `includes/Admin/BulkUploader.php` | Series-edit submenu (`Bulk Upload`, cap `mangaverse_upload_chapters`). Drag/no-JS-friendly form: series → chapter number → title/volume/status/release date → archive. `admin-post` handler validates everything server-side, stages archive in `uploads/manga-imports/` (`mv-{user}-{rand}.{ext}`), enqueues a job, cleans the staged file on enqueue failure. Vanilla-JS job table (5s auto-refresh) with progress, attempts, message, timestamps, Retry (failed/cancelled) and Cancel (queued) via `wp_ajax_mangaverse_queue_action` + `wp_ajax_mangaverse_jobs_list`, both nonce- and capability-gated |

Wiring: `Plugin::on_init()` registers the uploader. `BulkUploader` requires `WP_Mangaverse\Admin` autoload (PSR-4 dir `includes/Admin/`).

> **Bug caught & fixed:** an earlier edit accidentally replaced `includes/Plugin.php`'s `namespace WP_Mangaverse;` line with the `use WP_Mangaverse\Admin\BulkUploader;` import, so the class silently fell back to the global namespace and `plugins_loaded` failed with *"class WP_Mangaverse\Plugin not found"*. Restored the namespace declaration above the `use` block; debug script confirmed `declared=true autoload=true`.

### Verification status
- `php -l` clean on all files.
- Test harnesses in `C:\Users\ashus\AppData\Local\Temp\opencode\`:
  - `smoke.php` — 11 checks (Phase 1): **ALL PASS**
  - `activation.php` — 10 lifecycle checks: **ALL PASS**
  - `storage.php` — 25 checks: settings roundtrip, registry, `normalize_key`, LocalDriver store/exists/url/delete + traversal containment, S3 presign structure + independent SigV4 recomputation, R2 endpoint derivation, Bunny URLs, UrlSigner verify/expiry: **ALL PASS**
  - `media.php` — 16 checks: codec detection (5 formats + text/missing), PNG→WebP resize (Imagick), fast-copy path, GD original resize, AVIF conversion, corrupt/missing errors, auto-mkdir, quality scaling, GD WebP: **ALL PASS**
  - `ingestion.php` — 22 checks: schema v1.1.0 + jobs table, CBZ ingest end-to-end (natural order, WebP conversion, dimensions, object keys, stored files, temp cleanup), zip-slip/`__MACOSX`/junk skipping, duplicate-chapter requeue, cancel/retry APIs, missing-archive retry, status counts, release sweep (past due published + hook fired, future untouched), cron trigger: **ALL PASS**
  - `admin_bulk.php` — 4 checks: upload cap present on administrator, AJAX handlers (`mangaverse_queue_action`, `mangaverse_jobs_list`), `admin_post` handler, admin menu hook: **ALL PASS**
  - Regression after 2.5: `smoke.php` 11/11, `activation.php` 10/10, `storage.php` 25/25, `media.php` 16/16, `ingestion.php` 22/22 — **ALL PASS**

---

## Spec decisions carried forward (Rev 2)

- `DECIMAL(6,2)` chapter numbers (never FLOAT).
- `wp_manga_pages` is the **sole** page source; driver-relative `object_key`.
- 4 user tables: history, bookmarks, unlocks, coin_ledger.
- Per-chapter `status` (`draft|scheduled|published|private`).
- Bundled Action Scheduler (php-scoper-prefixed → `vendor-prefixed/`) **with** WP-Cron batching fallback; queue backend selectable via `queue_backend` setting.
- MediaShield signed URLs **off by default** (hotlink protection opt-in).
- Madara-site importer ships as a WP-CLI command with `--dry-run`.
- Buffered `view_count` writes (no per-request row lock contention).

---

## Next steps (Phase 2 remaining)

1. ~~2.1 Settings + LocalDriver + StorageManager~~ ✔
2. ~~2.2 S3/R2 SigV4 driver + BunnyCDN driver~~ ✔ (live-credential test pending)
3. ~~**2.3** `CodecDetector` + `ImageOptimizer`~~ ✔
4. ~~**2.4** `ArchiveExtractor` + `IngestionQueue` + jobs table + release sweep~~ ✔ (2.4b Action Scheduler bundling pending)
5. ~~**2.5** Admin bulk-upload page + job-status UI~~ ✔
6. **2.6 Implemented:** release sweep polish + Madara importer WP-CLI (`wp mangaverse import-madara --dry-run`); importer-fixture verification remains.
7. **2.4b Pending:** install and bundle Action Scheduler, then verify the shared loader inside WordPress. See the 2026-12-26 update above.
8. Then Phase 3 (reader REST API) → Phase 4 (users/coins/MediaShield) → Phase 5 (performance/testing/release).

---

*Last updated: 2026-12-26 — scheduler integration and regression checks added; dependency installation remains blocked. Older smoke-test results are historical.*
