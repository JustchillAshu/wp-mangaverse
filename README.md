# WP-Mangaverse

A manga, manhwa and webtoon reading platform for WordPress. Upload chapters as ZIP or CBZ files and readers get a series catalog, series pages and a fast full-screen reader that works with any theme.

**This is a passion project**, built in my free time out of love for manga, manhwa and webtoons. Ideas, feedback and bug reports are welcome in the [issues](https://github.com/JustchillAshu/wp-mangaverse/issues).

![Version](https://img.shields.io/badge/version-0.1.0-orange) ![WordPress](https://img.shields.io/badge/WordPress-6.2%2B-21759b) ![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4) ![License](https://img.shields.io/badge/license-GPL--2.0--or--later-green)

> **Status: in development.** Reading, uploading, managing chapters, the reader library, homepage sections and paid chapters all work. A few things still need testing on live services. See the [roadmap](#roadmap).

| Catalog | Series page |
|---|---|
| ![Catalog with search, filters and cover grid](docs/catalog.jpg) | ![Series page with cover, details and buttons](docs/series.jpg) |
| **Reader** | **Upload page** |
| ![Vertical reader with the settings panel open](docs/reader.jpg) | ![Upload page with drag and drop and accepted files](docs/upload.jpg) |

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Publishing your first series](#publishing-your-first-series)
- [Homepage and library](#homepage-and-library)
- [Paid chapters](#paid-chapters)
- [Roles](#roles)
- [Settings](#settings)
- [Importing from Madara](#importing-from-madara)
- [REST API](#rest-api)
- [Development](#development)
- [Roadmap](#roadmap)

## Features

**Catalog and homepage**
- Cover grid with search, genre, type and status filters, and sorting by update, popularity, date or title
- Choose how many series and columns to show on computers and phones
- "Latest updates", "Popular series" and "New series" sections for any page
- Uses your theme's fonts, colors and buttons

**Reader**
- Vertical webtoon scrolling, single page and double page modes, left-to-right or right-to-left
- Dark, light and sepia themes, brightness, image fit, fullscreen and auto-scroll
- Loads only the images near the screen, so very long chapters stay light on phones
- Controls hide while reading; keyboard shortcuts and touch swipes supported

**Reader library**
- "Continue reading" and bookmarks, opening at the exact page
- Guests: saved on their device, no account needed
- Logged-in readers: synced to their account, with offline retry and a choice when two devices disagree

**Publishing**
- Drag-and-drop upload of `.zip` and `.cbz` chapters (`.rar` if PHP's rar extension is installed)
- Background processing with conversion to WebP or AVIF
- Long webtoon strips are split into full-width pages automatically
- Chapter manager to edit, schedule, lock and delete chapters, one by one or in bulk
- Demo importer with five original illustrated series

**Coins and membership**
- Readers buy coins with WooCommerce and spend them on single chapters or a membership
- Coins follow the order: added once paid, taken back on refunds and cancellations
- Images of locked chapters are kept at unguessable addresses

**Storage**
- This server, Amazon S3 and compatible services, Cloudflare R2 or Bunny Storage, with a built-in connection test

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
| WooCommerce | Optional, to sell coins |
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

**Just want to look around?** Go to **Manga → Settings → Demo content** and click **Add demo content**. You can remove it again in the same place.

1. Go to **Manga → Add New Series**. Add a title, description, cover image and genres, then publish.
2. Put the chapter's page images in a `.zip` or `.cbz` file, named in reading order: `001.jpg`, `002.jpg` and so on. JPG, PNG, WebP, AVIF and GIF images are accepted.
3. Go to **Manga → Bulk Upload**, drop the file, choose the series and check the chapter number.
4. Click **Upload chapter**. It appears on your site once it has been processed.
5. Change, schedule, lock or delete it later under **Manga → Chapters**.

| Page | Address |
|---|---|
| All series | `/manga/` |
| One series | `/manga/{series}/` |
| Chapter | `/manga/{series}/{chapter}/` |

If these show a 404, open **Settings → Permalinks** and click **Save Changes**.

> Deleting a series **permanently** also deletes its chapters, images, bookmarks and reading progress. Moving it to the trash does not, but WordPress empties the trash after 30 days.

## Homepage and library

**Homepage:** create a page, insert the **Manga homepage** pattern, and select the page under **Settings → Reading**. Each section is also available as the **Manga series** block or a shortcode:

```text
[mangaverse_series source="popular" period="week" count="6" columns="6" genre="fantasy" title="Hot this week"]
```

`source` is `updated`, `popular` or `newest`. `period` is `week`, `month` or `all` and applies to `popular`.

A view counts after five seconds of reading, once per chapter every 12 hours on each device. Only totals are stored, nothing about the reader.

**Reader library:** go to **Manga → Settings → Reader library** and choose **Create a new page for me**, or add the **Manga library** block or `[mangaverse_library]` to a page of your own.

## Paid chapters

1. Install WooCommerce and connect a payment method.
2. In **Manga → Settings → Coins and membership**, click **Add coin packs** and check their prices. Any product with a **Manga coins** amount works as a pack.
3. Set the membership price in coins and its length. A price of 0 turns membership off.
4. Choose **Create a new page for me** as the coins page, or use the **Manga coins** block or `[mangaverse_coins]`.
5. Lock chapters under **Manga → Chapters** and set a price. A price of 0 means members only.

Memberships end by themselves and never renew automatically. Administrators can add or remove coins on a user's profile page.

> Locking moves images to a secret folder only when they are stored on this server. With S3, R2 or Bunny, chapters uploaded before this feature should be uploaded again before you lock them.

## Roles

| Can | Reader | Scanlator | Editor | Administrator |
|---|:-:|:-:|:-:|:-:|
| Read public chapters, use the library | ✓ | ✓ | ✓ | ✓ |
| Create series, upload and manage chapters | | Own series | ✓ | ✓ |
| Lock chapters, take chapters down (private) | | | ✓ | ✓ |
| Change settings, add demo content | | | | ✓ |

The plugin adds the **Scanlator** role when activated.

## Settings

Everything is under **Manga → Settings**:

| Section | What you can change |
|---|---|
| Series catalog | Series per page, columns on computers and phones |
| Reader library | Which page holds the library |
| Coins and membership | Coin packs, membership price and length, coins page |
| Page images | Format (WebP, AVIF, original), quality, largest size, chapters processed per run |
| Where images are stored | This server, Amazon S3, Cloudflare R2 or Bunny |
| If you delete this plugin | Whether your series and chapters are deleted too (off by default) |

**Save and test storage** saves, opens and deletes a small file, and explains what is wrong if that fails.

- **Cloudflare R2** needs a public address, such as a custom domain connected to the bucket. Its files cannot be read without one.
- **Bunny** needs the storage zone password (not the account API key) and a pull zone address.
- Switching storage only affects new uploads. Existing chapters stay where they are.
- Credentials are stored in the WordPress database. Never commit them.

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

Public routes under `/wp-json/wp-mangaverse/v1`:

| Route | Purpose |
|---|---|
| `GET /series/{id}/chapters` | Published chapters, paginated |
| `GET /series/{id}/chapters/{slug}` | One chapter by slug |
| `GET /chapters/{id}` | One chapter |
| `GET /chapters/{id}/navigation` | Previous and next chapter |
| `GET /chapters/{id}/pages` | Page images; `403` if the chapter is locked |
| `GET /library/chapters?ids=1,2` | Display details for up to 100 chapters |
| `POST /chapters/{id}/view` | Counts one anonymous view |

Logged-in readers also have private history and bookmark routes. See [API.md](API.md) and [STATE_SYNC.md](STATE_SYNC.md).

## Development

```text
assets/src/reader/  Reader source (JavaScript and CSS)
assets/build/       Files the plugin loads; everything except reader* is edited here directly
assets/demo/        Demo artwork, drawn by scripts/build-demo.mjs
includes/           PHP classes, namespace WP_Mangaverse
templates/          Catalog, series and reader pages
tests/              PHP and browser checks
```

After editing anything in `assets/src/reader/`, rebuild with:

```bash
node scripts/build-reader.mjs
```

**Tests**

```bash
# No WordPress needed
php tests/chapter-api.php
php tests/chapter-api-schema.php
php tests/scheduler.php
node tests/reader-window.mjs

# From the WordPress root, on a development site only: these add and remove test data
for test in wp-content/plugins/wp-mangaverse/tests/*-integration.php; do wp eval-file "$test"; done
```

The `tests/*-browser.mjs` suites need [Playwright](https://playwright.dev/) with Chromium and WebKit. They currently run only on Windows, through a `tools\wp.cmd` WP-CLI launcher in the WordPress root that is not part of this repository.

**More documentation:** [Reader](READER.md) · [Chapter list](CHAPTER_LIST.md) · [Progress](PROGRESS.md) · [Build notes](BUILD_NOTES.md)

## Roadmap

- [x] Series, chapters, bulk upload and image processing
- [x] Vertical and paged reader
- [x] Progress, bookmarks and reader library
- [x] Chapter SEO, sitemaps and social tags
- [x] Chapter manager and settings page
- [x] Catalog filters, homepage sections and view counts
- [x] Checked with WordPress's default block themes, Yoast SEO and Rank Math
- [x] Coins, chapter unlocks and membership with WooCommerce
- [ ] Live testing with S3, R2 and Bunny, real card payments, and on real phones
- [ ] Early access: locked chapters that become free on a date
- [ ] Replacing or reordering pages in an uploaded chapter
- [ ] Moving existing chapters between storage services
- [ ] Continuous integration, performance benchmarks and release packages

## License

[GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html). The demo series and their artwork are original to this project.
