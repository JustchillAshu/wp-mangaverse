# Chapter API

Base: `/wp-json/wp-mangaverse/v1`. All routes are read-only public GET endpoints;
no nonce is needed. Responses are user-independent, including for administrators.

This document describes public chapter routes. Authenticated history/bookmark
routes under `/me/` are documented in [STATE_SYNC.md](STATE_SYNC.md); those require
WordPress authentication and are private/no-store.

| Route | Result |
|---|---|
| `/series/{series_id}/chapters` | Published chapter metadata, paginated |
| `/chapters/{id}` | One chapter's metadata |
| `/series/{series_id}/chapters/{slug}` | Metadata by series ID and exact chapter slug |
| `/chapters/{id}/pages` | Ordered page manifest for an unlocked chapter |
| `/chapters/{id}/navigation` | Previous/next published chapter metadata or null |

Navigation uses DECIMAL chapter order within the same series. Draft, scheduled
and private chapters are skipped. First/last boundaries are null. Locked
neighbors remain discoverable metadata; no page URLs or user unlock state are
included. The parent-series visibility rules apply to this route too. Two indexed
neighbor lookups avoid downloading a full series chapter list for navigation.

List parameters: `page` (integer 1–2147483647, default 1), `per_page` (1–100, default 50),
`order` (`asc` or `desc`, default `asc`). Sorting uses the database's DECIMAL
chapter number, then ID. Headers `X-WP-Total` and `X-WP-TotalPages` describe the
collection. An empty collection returns `[]`; a page beyond the end returns 400.
IDs must fit a positive native PHP integer; overflowing IDs/pages are rejected.

Metadata fields: `id`, `series_id`, `chapter_number`, `volume_number`, `title`,
`slug`, `page_count`, `is_locked`, `coin_price`, `release_date`, `url`. Decimal
numbers remain strings (for example `"10.50"`). Release dates retain database UTC
DATETIME format or null. Reader URLs use the series permalink and chapter query
variable, which also works without pretty permalinks.

Example manifest:

```json
{
  "chapter_id": 12,
  "pages": [
    {
      "index": 1,
      "url": "https://example.com/wp-content/uploads/manga/4/12/001.webp",
      "mime_type": "image/webp",
      "width": 800,
      "height": 1200
    }
  ]
}
```

Indices retain their stored values and are sorted ascending. Object keys, driver
configuration, storage credentials and user state are not returned. URLs resolve
through the chapter's recorded storage driver; missing/unconfigured drivers
return 503 rather than silently falling back to unrelated local paths.

## Visibility and errors

- 400: invalid argument or out-of-range collection page.
- 404: missing chapter/series; draft, scheduled or private chapter; unpublished,
  password-protected or non-manga parent post. No admin preview on these routes.
- 403: locked chapter page manifest. Locked chapter metadata is discoverable.
  Unlock/member-specific page access is deferred to the monetization phase.
- 503: unavailable storage configuration or database query failure. SQL details
  and credentials are not included in the error payload.

Successes send `Cache-Control: public, max-age=0, must-revalidate`; they contain
no user-specific fields or signed URLs. Each request rechecks publication/locks.
External caches must honor revalidation. These REST checks do not protect direct
static image URLs; storage-side enforcement belongs to the deferred protection
phase. There are no per-request analytics writes or database schema changes.

## Verification

Latest navigation milestone: **34 standalone endpoint checks, 14 WordPress
schema checks and 36 real WordPress/SQL integration checks pass**. Integration
checks cover decimal ordering, boundaries, cross-series isolation, locked metadata
and hidden/password-protected parents. Earlier counts below record prior stages.

On 2026-12-26: **33 endpoint checks and 14 WordPress schema checks pass on both
PHP 8.1.29 and PHP 8.5.4**. **27 real WordPress/SQL integration checks pass** through
Local's WP-CLI on PHP 8.1.29, with temporary fixtures removed. All **33 PHP files**
pass PHP 8.1 syntax checks. An actual HTTP request also returns 400 for chapter ID
zero. Scheduler tests previously passed 7/7 after API integration.

```text
php tests/chapter-api.php
php tests/chapter-api-schema.php
php tests/scheduler.php
# From the WordPress public root:
tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/chapter-api-integration.php
```

Endpoint checks use in-memory WordPress/database/storage doubles. Schema checks
use this workspace's WordPress REST registration and schema-validation functions.
The integration suite exercises real SQL ordering, pagination, REST parameter
validation, local-driver manifests, locked/private visibility (including admin
requests), and fixture cleanup. It creates temporary series/chapter/page records
and removes them in a finally block. It does not create or fetch image files.

## Local CLI connection

The earlier database blocker is resolved. This site uses MySQL **8.0.16** on
port **10060**, supplied by Local's generated php.ini. The default system PHP
uses a different configuration and is unsuitable for bootstrapping this site.

Use `tools\wp.cmd` from the WordPress public root. It uses Local's PHP 8.1.29,
site php.ini, WP-CLI 2.10.0, MySQL executable path and port, with environment
changes limited to that command process. No wp-config.php changes were needed.
The launcher is specific to this site's Local ID/runtime; update it if those
change. Examples: `tools\wp.cmd plugin list` and
`tools\wp.cmd db query "SELECT 1"`.

Local's MySQL distribution lacks mysqlcheck, so `wp db check` is unavailable;
database queries and WordPress commands work. Cloud credentials/bucket access and
storage-side protection remain outside these local API checks.
