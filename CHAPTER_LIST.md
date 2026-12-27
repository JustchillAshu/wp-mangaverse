# Series chapter list

The series template renders published chapters without JavaScript. The
`Frontend/ChapterList.php` renderer shares the chapter API's visibility checks by
calling its collection method directly, without an HTTP round trip.

- Newest-first numeric order; 50 chapters per page.
- Reader links, chapter titles, lock labels and configured coin prices.
- `?chapter_page=2` pagination; previous/next links return to the chapter heading.
- Empty, unavailable and invalid-page states. Invalid pages link back to page 1.
- Unpublished and password-protected parents never expose chapter metadata.
- Scoped responsive CSS loads only on series pages, excluding the reader.

The reader itself remains a shell. Locked chapter links do not bypass API access
checks, and coin labels do not imply that payment/unlocking is implemented.

Run from the WordPress public root:

```text
tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/chapter-list-integration.php
```

On 2026-12-26, all **22 integration checks passed**, covering real SQL-backed
rendering, pagination and malformed page inputs, escaped titles, visibility,
lock labels and live frontend HTTP rendering/style loading. The suite creates
temporary series/chapter fixtures and removes them in a finally block.
The existing API integration suite still passes **27/27**, all **35 PHP files**
pass PHP 8.1 syntax checks, and a follow-up database query confirms zero remaining
list fixtures.
