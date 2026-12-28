# Progress

Last updated: 2026-12-28. Version 0.1.0, database schema 1.4.0.

The plugin is usable from start to finish: add a series, upload chapters, manage
them, and read them with synced progress. It is **not released**: paid chapters are
missing and several integrations have not been tried against live services.

## Phases

| Phase | Status |
|---|---|
| 1. Foundation | Done |
| 2. Upload, images and storage | Done; remote storage untested with live accounts |
| 3. Reader, API, sync and SEO | Done; Yoast SEO and Rank Math untested while active |
| 4. Community and monetization | Library, takedown state and view counts done; payments and image protection not started |
| 5. Performance and release | Tests exist; CI, benchmarks and packaging not started |

## Done

**Publishing**
- Drag-and-drop upload page with file checks, progress and recent uploads
- Long webtoon strips sliced into full-width pages instead of being shrunk
- Chapter manager: edit, schedule, lock, delete, bulk actions, search and filters
- Scanlators limited to their own series and upload jobs; only editors can lock or take down
- Permanent deletion of a series also removes chapters, images and reader data
- Settings page with a storage connection test
- Demo importer: five original series with 25 chapters
- Madara importer with dry run

**Reading**
- Vertical, single and double page reader with a hiding toolbar and settings panel
- Progress and bookmarks for guests (on the device) and accounts (synced, with conflict choice)
- Library page, block and shortcode; Continue button on series pages
- Theme page transitions are turned off in the reader, because opening a saved page during one crashed WebKit

**Finding series**
- Catalog and genre, tag, author, artist, status and type pages with search, filters, sorting and column settings
- Latest, popular and new series blocks, shortcode and homepage pattern
- Anonymous view counts with daily totals, kept for 60 days
- Chapter titles, canonical URLs, sitemaps, social tags and structured data

## Tests

Last run 2026-12-28; all pass.

| Suite | Checks |
|---|---|
| `chapter-api.php`, `chapter-api-schema.php`, `scheduler.php` | 34, 14, 7 |
| `chapter-api-integration.php` | 36 |
| `chapter-list-integration.php` | 22 |
| `chapter-seo-integration.php` | 41 |
| `chapter-manager-integration.php` | 19 |
| `upload-permissions-integration.php` | 7 |
| `long-strip-integration.php` | 11 |
| `settings-integration.php` | 10 |
| `catalog-integration.php` | 10 |
| `series-list-integration.php` | 12 |
| `series-cleanup-integration.php` | 9 |
| `reader-window.mjs` | Page geometry |
| `reader-browser.mjs`, `reader-paged-browser.mjs`, `reader-controls-browser.mjs` | 36, 46, 56 |
| `reader-state-browser.mjs` | 53 |
| `library-browser.mjs` | 32 |

Browser suites run in Chromium and WebKit. Run at most two at once: more can overload
a local server and cause timeouts that are not plugin faults.

## Known limits

- Locked chapters cannot be opened by anyone, because there is no way to pay yet.
- Pages of an uploaded chapter cannot be replaced or reordered; delete and upload it again.
- Switching storage does not move existing chapters.
- Guest progress is not moved to an account at login. This is deliberate, for shared devices.
- Readers cannot remove a series from Continue reading.
- View counts can be inflated by a determined visitor; do not base payments on them.
- Action Scheduler is not in the repository. Without `composer install`, WP-Cron is used.

## Next

1. Try S3, R2, Bunny, Yoast SEO, Rank Math, other themes and real phones.
2. Decide how coins are paid for, then build unlocks and early access.
3. Page replacement and storage migration tools.
4. CI, performance benchmarks and a release package.

Design history is in [BUILD_NOTES.md](BUILD_NOTES.md). See also [API.md](API.md),
[READER.md](READER.md) and [STATE_SYNC.md](STATE_SYNC.md).
