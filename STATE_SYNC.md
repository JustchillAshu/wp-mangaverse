# Reading progress, history and bookmarks

The reader saves progress locally and offers **Resume saved reading** rather than
jumping automatically on load. Resume works across chapters and in all reader
modes. Bookmarks can be labelled, opened and removed from the reader toolbar.
Labels render as text. The bookmark list includes chapters in the current series
and has a Load more control for authenticated collections.

## Identity and caching

Guest state is device-only. Account state is stored under a separate localStorage
key per user and series; guest bookmarks/progress are never silently imported.
An uncached admin-ajax session bootstrap supplies the current identity and REST
nonce. Reader HTML contains only its bootstrap URL, with no embedded account ID
or nonce. Personal REST responses, including authentication errors, use
`Cache-Control: private, no-store` and vary by Cookie/Authorization. Public chapter
responses remain user-independent and retain their existing cache policy.

Cookie authentication/REST nonces and application-password authentication are
handled by WordPress core; endpoints additionally require the `read` capability.
Every database operation uses the authenticated user ID, ignoring supplied user
IDs. Expired-nonce refresh retries once. If the account changes, pending data is
not uploaded to the new account; the UI clears the previous account view and
Retry sync opens the correct account cache. A failed identity bootstrap uses a
separate per-tab offline scope, which is not automatically uploaded to an account.

## API

Base: `/wp-json/wp-mangaverse/v1`.

| Route | Methods | Purpose |
|---|---|---|
| `/me/history` | GET | Own visible history, paginated |
| `/me/history/{series_id}` | GET, PUT | Read or conditionally update series progress |
| `/me/bookmarks` | GET, POST | List own bookmarks; add/update a page bookmark |
| `/me/bookmarks/{chapter_id}/{page_index}` | DELETE | Idempotently remove own bookmark |

Collection parameters: optional `series_id`, `page` (default 1), `per_page`
(1–100, default 50). Headers include X-WP-Total and X-WP-TotalPages. Out-of-range
pages return 400. Unavailable/locked/password-protected content is excluded.

History PUT requires `chapter_id`, actual `page_index` and `expected_revision`.
Optional `scroll_percentage` is 0–100 **within that page**; paged modes use zero.
New history uses revision 0. Updates atomically increment the stored revision
only when the supplied revision matches. A stale write returns **409** with the
current owner-scoped state, preserving the newer save. No client-clock ordering
is required. Missing or withdrawn history returns `{unavailable:true,revision:N}`
(zero when absent), without inaccessible chapter details. Its revision allows a
new valid chapter to replace an old withdrawn position.

Bookmark POST requires `chapter_id`, actual `page_index`, optional `label`
(maximum 100 characters, validated and sanitized). The unique user/chapter/page
key makes retries idempotent. DELETE always scopes to the current user and is
idempotent even when the bookmark is already absent. State writes require a
published, unlocked chapter under a public, unprotected manga series and a real
page; cross-series history writes are rejected.

## Offline behavior and conflicts

Progress changes are buffered locally, then synchronized on a throttled timer
(about 1.5 seconds, with 5-second retry scheduling). Bookmark operations are queued
and coalesced per chapter/page. Reconnect and Retry sync replay pending work;
page exit makes a best-effort keepalive flush. Network calls time out after 12
seconds. Pending changes survive reload when storage is available.

If cloud history changed, the reader asks **Keep this device position** or
**Use synced position**. An interrupted connection after a server write can also
require this choice because the acknowledgement was lost. Choosing synced
progress does not discard queued bookmark operations. If storage is blocked,
reading and in-memory bookmarks still work, with a warning that offline changes
may be lost on close. Guest bookmarks are limited to 100 per series. Corrupted
cache records are discarded/validated without stopping the reader.

## Schema and verification

Database version **1.3.0** adds `history.revision BIGINT UNSIGNED DEFAULT 1` through
dbDelta. Existing table names/content remain in place; deferred scheduler/cloud
packaging is unchanged. No coin/unlock storage is used for reading state.

Run from the public root:

```text
node wp-content/plugins/wp-mangaverse/scripts/build-reader.mjs
node wp-content/plugins/wp-mangaverse/tests/reader-state-browser.mjs
```

Verified on 2026-12-26: **53 reading-state checks pass**, combining actual HTTP
permission/ownership/revision tests and Chromium/WebKit reader checks. Coverage
includes missing/invalid nonces, read capability, cross-account isolation,
concurrent updates, real-page validation, label bounds/sanitization, private cache
headers, withdrawn history replacement, guest resume, offline replay, explicit
conflict choices, account changes and blocked device storage. Temporary users,
cookies, series, history, bookmarks and images are scoped to test fixtures and
removed afterward. Test credentials are not committed.
All **38 PHP files** pass PHP 8.1 syntax checks. Existing public chapter API
integration checks pass 36/36, the series list passes 22/22, reader geometry/spread
checks pass, and the prior vertical/paged/control browser suites remain green
(36, 46 and 56 checks respectively).
