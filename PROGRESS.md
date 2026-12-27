# Implementation status — 2026-12-26

This status is synchronized with the 2026-12-26 update in BUILD_NOTES.md and
Rev 4 of MANGA_MANHWA_PLUGIN_SPEC.md.

## Latest confirmed status

Saved reading progress, history and bookmark sync are **complete and tested**.
The complete plugin remains **in development**. Chapter indexing, sitemaps,
social tags and structured data were added 2026-12-27.

| Phase | Status |
|---|---|
| 1 — Foundation | Implemented |
| 2 — Ingestion/storage | Mostly implemented; remaining packaging/verification deferred by user |
| 3 — Reader/API/state | Implemented and tested; live Yoast/Rank Math checks deferred |
| 4 — Monetization/community/protection | Not complete |
| 5 — Performance/release | Not complete; automated test coverage is growing |

Latest verification: **53 reading-state checks and 36 real API integration
checks passed**; all **38 PHP files passed PHP 8.1 syntax checks**. Existing
vertical/paged/control browser suites passed 36/46/56 checks, and the chapter
list passed 22 checks. Database queries confirmed **zero remaining reader
fixtures and zero temporary test users**. Schema version: **1.3.0**.

Earlier file counts below are historical milestone results.

## Implemented

- Chapter indexing and sitemaps (2026-12-27): published, unlocked chapters with pages
  are indexable, with their own title and canonical URL; all others are `noindex`.
  `Core/Sitemaps.php` adds them to the WordPress sitemap and supplies Yoast SEO and
  Rank Math providers. `Frontend/SocialMeta.php` adds sharing tags and schema.org data to series and chapters.
  **41 integration checks pass** (`tests/chapter-seo-integration.php`).
  The Yoast/Rank Math providers were checked against those plugins' interfaces only,
  not with either plugin active.
- Non-Latin chapter slugs resolve in every encoding used by links, REST calls and
  browser history (`Chapters::by_slug()`).

- Saved progress/history and labelled bookmark sync implemented. Guests use
  device-only state; authenticated accounts use owner-scoped private REST APIs,
  revision-based conflict checks, offline queues and explicit resume/conflict UI.
  Nonces come from an uncached session bootstrap, not reader HTML. Account changes
  never upload another account's pending cache. **53 state checks pass** across
  real HTTP auth tests and Chromium/WebKit. Schema **1.3.0** adds a history revision
  column. See [STATE_SYNC.md](STATE_SYNC.md).

- Reader controls and chapter navigation implemented: dark/light/sepia, dimming,
  fit modes, fullscreen, interruptible auto-scroll, shortcuts, previous/next links
  and opt-in vertical continuation. In-reader chapter swaps preserve mode/direction
  and browser history while replacing old images/placeholders. Navigation is a
  public cache-safe API route with series/status checks and locked metadata gates.
  **56 controls browser checks pass** across Chromium/WebKit; API integration
  coverage is now **36 checks**. See [READER.md](READER.md) and [API.md](API.md).

- Single-page RTL/LTR and double-page spread modes implemented, with direction
  controls, cover override, full-width panoramas, page buttons/arrows/swipes and
  mobile single-page fallback. Mode/resize changes retain reading position.
  **46 Chromium/WebKit paging checks pass**; spread geometry checks cover mixed
  layouts, odd page counts and complete page coverage. See [READER.md](READER.md).

- Vertical webtoon reader implemented: API loading, zero-gap aspect-ratio
  placeholders, viewport image windowing, page jumps/progress and error retries.
  Locked/private server states, pretty/query URLs and responsive assets included.
  **36 Chromium/WebKit browser checks pass** with 500-page fixtures; geometry
  checks pass; existing API/list integration checks remain green. See [READER.md](READER.md).
  All 37 PHP files pass PHP 8.1 syntax checks; reader fixtures are cleaned up.

- Series chapter list implemented in `Frontend/ChapterList.php` and the series
  template: 50 chapters per page, newest first, reader links, lock/coin labels,
  accessible previous/next navigation and scoped responsive CSS. Reuses API
  visibility rules without JavaScript or internal HTTP requests. Empty/error and
  invalid-page states are handled. **22 integration checks pass**, including
  real frontend HTTP rendering, style loading and title escaping.
  API regression remains 27/27; all 35 PHP files pass PHP 8.1 syntax checks;
  zero list fixtures remain. See [CHAPTER_LIST.md](CHAPTER_LIST.md).

- Phase 1 foundation and six content tables plus the durable jobs table.
- Phase 2 storage drivers, optimization, ingestion queue and bulk upload.
- Madara importer and WP-CLI commands, including dry-run support.
- Release sweep batching and next-release one-off scheduling.
- Schema 1.3.0 uses `{$wpdb->prefix}mangaverse_*`; ownership-checked legacy
  migration prevents collisions with Madara's `manga_*` tables.
- Phase 3 chapter API implemented: paginated chapter lists, metadata by ID or
  series/slug, and unlocked page manifests. Published-series visibility, locked
  content restrictions, driver resolution and database failure handling included.
  See [API.md](API.md). Live WordPress/SQL integration verification now passes.
- Scheduler loader and dispatch fallback: only call Action Scheduler after
  initialization; scope duplicate checks and cancellation to `wp-mangaverse`;
  use WP-Cron when scheduling returns zero or throws.

## Scheduler packaging decision

Use Action Scheduler's supported shared loader rather than prefixing its classes
and functions. Its version negotiation selects a shared installed copy across
plugins. Load `vendor/woocommerce/action-scheduler/action-scheduler.php` from the
main plugin before `plugins_loaded`. Durable plugin jobs remain independent of
the trigger backend. This changes the original plan's prefixed-library approach.

Source: https://actionscheduler.org/usage/

Composer now declares Action Scheduler 3.9.3 and records dependencies in
composer.lock. **The dependency is not bundled yet:** Composer could not write
the downloaded archive, and a temporary-location download could not connect to
GitHub. No escalation was requested. Run `composer install --no-dev --prefer-dist`
in this directory in an environment with download access, then verify the loader
inside WordPress before distributing a release. Check the selected library's
WordPress compatibility before claiming the original WP 6.2 minimum.

## Verification

Chapter API review: **33 endpoint checks + 14 WordPress schema checks pass
on PHP 8.1.29 and PHP 8.5.4**; **27 real WordPress/SQL integration checks pass**.
All **33 PHP files** pass PHP 8.1 syntax checks;
scheduler regression checks remain green (7/7 on PHP 8.1). The 28-file count
below records the earlier scheduler milestone.

Run `php tests/scheduler.php` for standalone dispatch regression checks. These
exercise initialization, success, duplicates, rejected actions, exceptions and
forced WP-Cron. They do not replace real WordPress/DB ingestion testing.

Verified on 2026-12-26: **7/7 scheduler checks pass on PHP 8.1.29 and PHP 8.5.4**;
all **28 PHP files pass PHP 8.1 syntax checks**. Composer validation passes with
root-version detection and exact dependency-pin warnings.

The installed CLI is PHP 8.5.4; the Local PHP 8.1.29 CLI is also available.
Earlier BUILD_NOTES smoke results are historical and have not been rerun.

Database connection resolved: use `tools\wp.cmd` from the public root for Local's
PHP 8.1.29 configuration and MySQL 8.0.16 on port 10060. The earlier failure used
the wrong CLI configuration. Local lacks mysqlcheck, but CLI database queries
and WordPress commands work. API review fixes cover parent-query error handling,
URL-generation failures and oversized integer validation.

## Remaining

1. Phase 3: live Yoast/Rank Math verification (deferred by user). Visual styling of the
   catalog, series page and reader toolbar.
2. **Deferred Phase 2:** finish scheduler dependency installation and runtime
   verification; verify remote drivers with live credentials and importer fixtures
   before release.
3. Phase 4: monetization, community library, takedown and MediaShield enforcement.
4. Phase 5: broaden existing integration/browser tests, physical-device/full-size
   image checks, CI, performance/asset-size optimization, benchmarks and packaging.

Vertical/paged readers, controls, navigation, state sync and chapter indexing work; integrations and release
checks remain planned. The plugin is not release-ready.
