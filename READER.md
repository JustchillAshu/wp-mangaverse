# Manga and webtoon reader

The reader loads chapter metadata and its public page manifest through the API.
It supports the chapter links on the series page, nested pretty chapter URLs and
query-string REST routing. PHP resolves the public series/chapter first and sends
403 for locked chapters or 404 for unavailable chapters. Hidden titles and image
URLs are not embedded in those error pages. The public reader needs no nonce.

## Rendering

- Zero-gap, fit-width vertical slices with intrinsic aspect-ratio placeholders.
- IntersectionObserver and passive scroll notifications schedule viewport updates
  through requestAnimationFrame. ResizeObserver updates layout measurements.
- Normally five actual images are mounted: the current region plus a buffer.
  Very short slices adapt the window to fill the viewport; image count depends
  on viewport geometry rather than total chapter length.
- Offscreen images have handlers/source removed and are detached. Placeholders
  retain scroll geometry. Measured offsets avoid accumulated fractional rounding.
- Page jump selector, current-page indicator, chapter heading and back-to-series
  link. Jumps refresh geometry to handle resize/rotation races in WebKit.
- Loading, empty, locked, unavailable, network and image-failure states. Network
  requests time out after 20 seconds; recoverable failures provide retry buttons.
- HTTP(S)-only page URLs, finite positive dimensions, ordered unique indices and
  a 5000-page manifest bound. Titles/messages use text nodes or PHP escaping.
- Browser pagehide aborts requests and disconnects observers/animation loops;
  the browser owns disposal of the bounded DOM snapshot. bfcache restore reloads.

Assets are scoped to the isolated reader and use file timestamps for cache
versions. Source is vanilla JavaScript/CSS in `assets/src/reader/`; generated
copies in `assets/build/` are included for deployment. The three assets total
approximately 45 KB unminified (40 KB JavaScript), without a framework runtime.
Minification and the original runtime-size target remain release optimization work.

## Controls and chapter transitions

Dark, light and sepia palettes are available, plus 20–100% brightness. Warm tint
and dimming use lightweight overlays on mounted slices rather than image filters.
Fit width or fit page changes vertical width; paged fit page contains the image,
while paged fit width allows scrolling within each panel. Mode changes select
the normal fit for that mode and retain the logical page position.

Fullscreen uses the browser Fullscreen API and is hidden when unsupported;
failures produce an accessible message. Auto-scroll is vertical-only, with a
10–200 pixels/second speed control. It stops at the end, on wheel/touch input,
page jumps, mode changes, image errors, tab hiding and page exit.

Chapter links appear in the toolbar and at the bottom. With JavaScript, they
replace the current chapter inside the reader and preserve mode, direction and
fit. The URL/title and Back/Forward history update; images/placeholders from the
previous chapter are removed rather than accumulating. Links retain normal hrefs
for fallback and modified clicks. The public navigation API provides neighbors;
if it fails, pages remain readable and a retry control is shown without stale links.

**Continue to next chapter (vertical)** is opt-in. It advances only after reading
or auto-scrolling reaches the document end and an unlocked published next chapter
exists. A newly loaded short chapter is not skipped automatically merely because
it fits in the viewport. Appearance, brightness, speed and continuation preference
are retained in sessionStorage when available. Reading progress and bookmarks
now persist locally and sync to the signed-in account; resume is explicit. See
[STATE_SYNC.md](STATE_SYNC.md). Locked chapters still expose no page images.

Shortcuts ignore focused controls and modifier keys: F toggles fullscreen; Space
toggles vertical auto-scroll; Home/End jump to first/last page; Page Up/Down step
through pages/spreads; [ / ] select previous/next chapter. Paged arrows/swipes
continue to follow the selected reading direction. Help is available in the UI.

## Paged modes

Select **Single page** or **Double page** in the toolbar. Logical page order stays
ascending; RTL places the earlier page on the right and reverses arrow/swipe
navigation. Buttons retain their logical previous/next meaning. Keyboard arrows
do not hijack focused form controls. Only the current one or two images are
mounted, and paged images fit inside the viewport below the toolbar.

Spread grouping keeps the first page alone by default; uncheck **First page
alone** to pair it. Landscape pages (`width > height`) always occupy a full
spread. Adjacent portraits pair without dropping or repeating pages, including
odd trailing pages. This is a dimension-based heuristic, not semantic cover
recognition; the cover toggle provides an override.

Below 768 CSS pixels, double-page mode shows one page at a time and restores
spreads when widened. Page jumps select the containing spread. Switching modes
preserves the current page or its containing spread; vertical virtualization
resumes when returning to vertical mode. Preferences are not persisted yet.

## Build and checks

From the WordPress public root:

```text
node wp-content/plugins/wp-mangaverse/scripts/build-reader.mjs
node wp-content/plugins/wp-mangaverse/tests/reader-window.mjs
node wp-content/plugins/wp-mangaverse/tests/reader-browser.mjs
node wp-content/plugins/wp-mangaverse/tests/reader-paged-browser.mjs
node wp-content/plugins/wp-mangaverse/tests/reader-controls-browser.mjs
node wp-content/plugins/wp-mangaverse/tests/reader-state-browser.mjs
```

Browser checks require Playwright and its Chromium/WebKit browsers, plus this
running Local site and `tools\wp.cmd`. The harness resolves a project-installed
Playwright first, then the Windows global npm location. Verified here with
Playwright 1.59.1. It creates an owned temporary series, four chapters, 500 page
rows and a tiny PNG; cleanup runs in finally blocks. No protected media is used.

Verified on 2026-12-26: **36 browser checks pass** across desktop Chromium and
WebKit starting at a mobile viewport. Coverage includes 500-page image bounds,
forward/backward jumps, resize, slice seams, pretty/query routing, API/image
retries, short slices, empty/locked/private states and JavaScript errors. Geometry
checks cover bounds, resize and short slices. Existing API (27) and chapter-list
(22) integration checks remain green.
The paged suite adds **46 Chromium/WebKit browser checks** for single/spread
navigation, RTL visual order and arrows/swipes, focused selects, covers, panorama
isolation, final-page boundaries, mobile resize fallback, mode transitions,
nonzero image bounds and actual pixel decoding. Spread geometry checks also
verify no lost/duplicate pages across mixed portrait/landscape chapters.
The controls suite adds **56 Chromium/WebKit checks** for palettes, shading, fit,
fullscreen, auto-scroll/manual interruption, shortcuts, bounded chapter swaps,
history, opt-in continuation/locked gates, native long-to-short navigation,
navigation failures/retry and locked in-reader transitions. Updated API integration
coverage passes 36 checks. Fixtures use separate URLs per chapter to match ingestion.
All **38 PHP files** pass PHP 8.1 syntax checks; built JavaScript syntax checks
pass. Fixture cleanup was independently confirmed in the database.

These are functional DOM/geometry checks with tiny image fixtures. Physical
iPhone/Safari RAM, GPU memory and full-resolution-image stress benchmarks remain
Phase 5 work; a five-image DOM bound is not a measured memory-budget guarantee.

## Still planned

Saved progress/history/bookmarks are implemented and covered by **53 state checks**.
Chapter SEO/sitemaps remain Phase 3 work. Monetization and image-access
enforcement remain Phase 4; deferred Phase 2 packaging/cloud checks are unchanged.
