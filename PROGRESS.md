# Progress

Last updated: 2026-12-28. Version 0.1.0, database schema 1.5.0.

The plugin is usable from start to finish: add a series, upload and manage chapters,
sell access to them, and read them with synced progress. It is **not released**:
several integrations have not been tried against live services.

## Phases

| Phase | Status |
|---|---|
| 1. Foundation | Done |
| 2. Upload, images and storage | Done; remote storage untested with live accounts |
| 3. Reader, API, sync and SEO | Done; checked with Yoast SEO and Rank Math active |
| 4. Community and monetization | Library, takedown, view counts, coins and membership done; early access not started |
| 5. Performance and release | Tests exist; CI, benchmarks and packaging not started |

## Done

**Publishing**
- Drag-and-drop upload page with file checks, progress and recent uploads
- Long webtoon strips sliced into full-width pages instead of being shrunk
- Chapter manager: edit, schedule, lock, delete, bulk actions, search and filters
- Scanlators limited to their own series and upload jobs; only editors can lock or take down
- Permanent deletion of a series also removes chapters, images and reader data
- Settings page with a storage connection test
- Uninstall keeps data by default, or removes it completely when asked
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
- Classic and block themes, using the theme's own header, footer, colors and buttons

**Paid chapters**
- Coin wallet with an append-only ledger; every change runs under a per-user lock
- Coin packs as WooCommerce products; coins follow payment, refunds and cancellations
- Coins open one chapter or a membership; coins page, unlock panel and profile adjustments
- Private, uncached page list for buyers; locked images at unguessable addresses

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
| `coins-integration.php` | 32, with WooCommerce active |
| `reader-window.mjs` | Page geometry |
| `reader-browser.mjs`, `reader-paged-browser.mjs`, `reader-controls-browser.mjs` | 36, 46, 56 |
| `reader-state-browser.mjs` | 53 |
| `library-browser.mjs` | 32 |

Browser suites run in Chromium and WebKit. Run at most two at once: more can overload
a local server and cause timeouts that are not plugin faults.

### Manual compatibility checks, 2026-12-28

Not covered by the automated suites. Themes, SEO plugins, permalinks and uninstalling were
checked on a separate throwaway WordPress 7.2; phones and WooCommerce on the development site.

| Area | Result |
|---|---|
| BuddyX, Twenty Twenty-Five, Twenty Twenty-Four, Twenty Twenty-Three, Ipsum | Pass at desktop and phone width |
| Yoast SEO 29.1, Rank Math 1.0.285 | Titles, descriptions, canonical, robots, sharing tags and chapter sitemaps correct |
| Plain permalinks | Pass |
| Emulated iPhone 14 (WebKit) and Pixel 7 (Chromium) | Reading, tapping, settings, page turns and Continue pass |
| Uninstall, keeping or deleting data | Pass, including reinstalling afterwards |
| WooCommerce 11.4.1, checkout with cash on delivery | Buying, unlocking, joining and repeated simultaneous clicks pass |

Not tried: real phones, real card payments, live S3, R2 or Bunny accounts, and other
classic themes such as Astra, Kadence or GeneratePress.

## Known limits

- Refunding coins that were already spent leaves the reader with a negative balance. What they
  unlocked, and any membership, stays open.
- Deleting a user does not remove their coin history.
- Someone who paid can copy or share the images of a chapter.
- On S3, R2 and Bunny, locking does not move images of chapters uploaded before schema 1.5.0.
- Pages of an uploaded chapter cannot be replaced or reordered; delete and upload it again.
- Switching storage does not move existing chapters.
- Guest progress is not moved to an account at login. This is deliberate, for shared devices.
- Readers cannot remove a series from Continue reading.
- View counts can be inflated by a determined visitor; do not base payments on them.
- A full uninstall leaves cover images in the Media Library and files on remote storage.
- Action Scheduler is not in the repository. Without `composer install`, WP-Cron is used.

## Next

1. Try live S3, R2 and Bunny accounts, a real card payment and refund, real phones, and more classic themes.
2. Early access: locked chapters that become free on a date.
3. Page replacement and storage migration tools.
4. CI, performance benchmarks and a release package.

Design history is in [BUILD_NOTES.md](BUILD_NOTES.md). See also [API.md](API.md),
[READER.md](READER.md) and [STATE_SYNC.md](STATE_SYNC.md).
