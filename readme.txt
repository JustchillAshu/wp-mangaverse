=== WP-Mangaverse ===
Contributors: mangaverse
Tags: manga, manhwa, webtoon, reader, comic
Requires at least: 6.2
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Theme-agnostic manga & manhwa reading platform: series CPT, normalized chapter storage, virtualized webtoon reader, cloud storage offload.

== Description ==

WP-Mangaverse turns any WordPress site into a high-performance manga/manhwa reading platform without locking you into a theme.

* Theme-agnostic reader island (works with FSE block themes, Astra, Kadence, GeneratePress, custom themes)
* Webtoon vertical reader with DOM virtualization — 150-slice chapters stay under mobile Safari memory limits
* Horizontal paged reader (RTL/LTR) and double-page spread mode with smart cover detection
* Hybrid database: series CPT for SEO + normalized custom tables for chapters/pages
* Storage drivers: Local, Cloudflare R2, AWS S3-compatible, BunnyCDN
* ZIP/CBZ bulk upload processed in the background
* Reading progress and bookmarks, synced for logged-in readers
* Chapter titles, canonical URLs, sitemaps and social sharing tags

This plugin is in development. Paid chapters and a settings screen are planned but not available yet.

== Installation ==

1. Upload the `wp-mangaverse` folder to `/wp-content/plugins/`.
2. Activate the plugin through the 'Plugins' screen.
3. Create a series under Manga → Add New Series.
4. Add chapters under Manga → Bulk Upload and set their status to published.

== Changelog ==

= 0.1.0 =
* Initial scaffold: schema, CPT/taxonomies, rewrites, capability matrix.
