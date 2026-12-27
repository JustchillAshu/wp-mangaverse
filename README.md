# WP-Mangaverse

A manga, manhwa and webtoon reading platform for WordPress. Upload chapters as ZIP or CBZ files and readers get a series catalog, series pages and a fast full-screen reader that works with any theme.

**This is a passion project**, built in my free time out of love for manga, manhwa and webtoons. Ideas, feedback and bug reports are welcome in the [issues](https://github.com/JustchillAshu/wp-mangaverse/issues).

![Version](https://img.shields.io/badge/version-0.1.0-orange) ![WordPress](https://img.shields.io/badge/WordPress-6.2%2B-21759b) ![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4) ![License](https://img.shields.io/badge/license-GPL--2.0--or--later-green)

> **Status: in development, not ready for production.** Reading, uploading and progress sync work. Paid chapters, a settings screen and a public upload form are not built yet. See the [roadmap](#roadmap).

| Series page | Reader |
|---|---|
| ![Series page with cover, details and chapter list](docs/series.jpg) | ![Vertical reader with the settings panel open](docs/reader.jpg) |

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Publishing your first series](#publishing-your-first-series)
- [Roles](#roles)
- [Configuration](#configuration)
- [Importing from Madara](#importing-from-madara)
- [REST API](#rest-api)
- [Development](#development)
- [Roadmap](#roadmap)

## Features

**Reader**
- Vertical webtoon scrolling, single page and double page modes
- Left-to-right and right-to-left reading
- Dark, light and sepia themes, brightness, image fit, fullscreen and auto-scroll
- Loads only the images near the screen, so very long chapters stay light on phones
- Controls hide while reading; keyboard shortcuts and touch swipes supported

**Progress and bookmarks**
- Guests: saved on their device
- Logged-in readers: synced to their account, with offline retry and a choice when two devices disagree

**Publishing**
- Bulk upload of `.zip` and `.cbz` chapters (`.rar` if PHP's rar extension is installed)
- Background processing with image conversion to WebP or AVIF
- Draft, scheduled, published and private chapters
- Genres, tags, authors, artists, status and type for each series

**Storage**
- Local uploads folder, Amazon S3 and S3-compatible services, Cloudflare R2 or Bunny Storage

**SEO**
- A title and canonical URL for every chapter
- Chapters included in the WordPress sitemap, with sitemap providers for Yoast SEO and Rank Math
- Social sharing tags and schema.org data
- Locked, empty and unpublished chapters are kept out of search engines

## Requirements

| | |
|---|---|
| WordPress | 6.2 or later |
| PHP | 8.1 or later, with the `zip` extension and either Imagick or GD |
| Composer | Recommended, to install Action Scheduler |

## Installation

```bash
cd wp-content/plugins
git clone https://github.com/JustchillAshu/wp-mangaverse.git
cd wp-mangaverse
composer install --no-dev
```

Then activate **WP-Mangaverse** under **Plugins** in wp-admin.

Without `composer install` the plugin still runs, using WP-Cron for background jobs instead of Action Scheduler.

> This repository uses Git's SHA-256 object format, so cloning needs Git 2.29 or later.

## Publishing your first series

1. Go to **Manga → Add New Series**. Add a title, description, cover image and genres, then publish.
2. Put the chapter's page images in a `.zip` or `.cbz` file, named in reading order: `001.png`, `002.png` and so on.
3. Go to **Manga → Bulk Upload**, choose the series, enter the chapter number and select the file.
4. Set the status to **published**. The default is draft, which readers can't see.
5. Click **Stage & Enqueue**. The chapter appears once its job is done.

| Page | Address |
|---|---|
| All series | `/manga/` |
| One series | `/manga/{series}/` |
| Chapter | `/manga/{series}/{chapter}/` |

If these show a 404, open **Settings → Permalinks** and click **Save Changes**.

## Roles

| Can | Reader | Scanlator | Editor | Administrator |
|---|:-:|:-:|:-:|:-:|
| Read public chapters, sync progress | ✓ | ✓ | ✓ | ✓ |
| Create series and upload chapters | | ✓ | ✓ | ✓ |
| Edit other people's series | | | ✓ | ✓ |

The plugin adds the **Scanlator** role when activated.

> **Known issue:** Scanlators can currently upload chapters to series they don't own. Only give this role to people you trust until it is fixed.

## Configuration

There is no settings screen yet. Change settings with WP-CLI, for example to use Cloudflare R2:

```bash
wp eval '\WP_Mangaverse\Settings::instance()->update( [
  "storage_driver" => "r2",
  "r2_account_id"  => "your-account-id",
  "s3_bucket"      => "your-bucket",
  "s3_key"         => "your-access-key",
  "s3_secret"      => "your-secret",
] );'
```

| Setting | Default | Purpose |
|---|---|---|
| `storage_driver` | `local` | `local`, `s3`, `r2` or `bunny` |
| `s3_endpoint`, `s3_region`, `s3_bucket`, `s3_key`, `s3_secret` | empty (region `auto`) | S3-compatible storage |
| `r2_account_id` | empty | Cloudflare R2 account |
| `bunny_storage_zone`, `bunny_api_key`, `bunny_region`, `bunny_cdn_url` | empty (region `de`) | Bunny Storage |
| `image_format` | `webp` | `webp`, `avif` or `original` |
| `image_quality` | `82` | Compression quality |
| `image_max_dimension` | `2560` | Largest image side, in pixels |
| `queue_batch_size` | `5` | Upload jobs handled per batch |

Credentials are stored in the WordPress database, so never commit them. The remote storage drivers have not been tested against live accounts yet.

To turn off the plugin's social sharing tags:

```php
add_filter( 'wp_mangaverse_output_social_tags', '__return_false' );
```

They are already skipped when Yoast SEO, Rank Math, All in One SEO or SEOPress is active.

## Importing from Madara

Preview first, then import. Series and chapters that were already imported are skipped, so it is safe to run again.

```bash
wp mangaverse import-madara --dry-run
wp mangaverse import-madara
wp mangaverse madara-status
```

Run `wp help mangaverse import-madara` for all options. Back up your site before importing.

## REST API

Public, read-only routes under `/wp-json/wp-mangaverse/v1`:

| Route | Returns |
|---|---|
| `GET /series/{id}/chapters` | Published chapters, paginated |
| `GET /series/{id}/chapters/{slug}` | One chapter by slug |
| `GET /chapters/{id}` | One chapter |
| `GET /chapters/{id}/navigation` | Previous and next chapter |
| `GET /chapters/{id}/pages` | Page images; `403` if the chapter is locked |

Logged-in readers also have private history and bookmark routes. See [API.md](API.md) and [STATE_SYNC.md](STATE_SYNC.md).

## Development

```text
assets/src/       Reader source (JavaScript and CSS)
assets/build/     Files the plugin loads; series.css is edited here directly
includes/         PHP classes, namespace WP_Mangaverse
templates/        Catalog, series and reader pages
tests/            PHP and browser checks
```

After editing anything in `assets/src/reader/`, rebuild with:

```bash
node scripts/build-reader.mjs
```

**Tests**

```bash
# No WordPress needed
php tests/chapter-api.php
php tests/scheduler.php
node tests/reader-window.mjs

# From the WordPress root, on a development site only: these add and remove test data
wp eval-file wp-content/plugins/wp-mangaverse/tests/chapter-api-integration.php
wp eval-file wp-content/plugins/wp-mangaverse/tests/chapter-list-integration.php
wp eval-file wp-content/plugins/wp-mangaverse/tests/chapter-seo-integration.php
```

The `tests/*-browser.mjs` suites need [Playwright](https://playwright.dev/) with Chromium and WebKit. They currently run only on Windows, through a `tools\wp.cmd` WP-CLI launcher in the WordPress root that is not part of this repository.

**More documentation:** [Reader](READER.md) · [Chapter list](CHAPTER_LIST.md) · [Progress](PROGRESS.md) · [Build notes](BUILD_NOTES.md)

## Roadmap

- [x] Series, chapters and database foundation
- [x] Bulk upload and image processing
- [x] Vertical and paged reader
- [x] Progress, history and bookmark sync
- [x] Chapter SEO, sitemaps and social tags
- [ ] Limit Scanlators to their own series
- [ ] Settings screen
- [ ] Live testing of remote storage, Yoast SEO and Rank Math
- [ ] Coin unlocks and early access for paid chapters
- [ ] Reader library and takedown tools
- [ ] Continuous integration, performance benchmarks and release packages

## License

[GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html). The artwork in the screenshots is placeholder art made for this project.
