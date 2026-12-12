# Books Bundle (`BooksBundle`) — Feature Guide

The **`BooksBundle`** serves `books.<domain>`. It is a personal **EPUB library and reader**: `.epub` files live in folders on disk (one or more **libraries**), the admin registers them in the database, groups them in **shelves** that mirror the folders, and every user reads them in the browser with a **foliate-js** reader that keeps per-user **progress**, **bookmarks** and **notes/highlights** on the server.

---

## 1. Feature Overview

| Feature | Details |
| :--- | :--- |
| **Libraries** | Folders on disk registered in the `library` table. The frontend always works on library `1` |
| **Book registration** | The admin picks `.epub` files found on disk that are not registered yet. Metadata are read in the browser, the cover is detected on the server |
| **Shelves** | A shelf is a folder of the library with a name. Books are attached by path; the sub-folders of a shelf become tabs |
| **Library views** | All books (recently read first), Shelves, Not in shelves; pages of 20 with "load more"; live refresh through Mercure |
| **Covers** | Extracted from the EPUB, resized to WebP and cached by LiipImagine |
| **Reader** | foliate-js in the browser. The file is read with HTTP `Range` requests, never downloaded whole. Paginated (one or two columns) or continuous scroll |
| **Reading settings** | Font, size, line spacing, justification, width, column gap, layout, forced colours. Stored per browser (localStorage) |
| **Progress** | Per user: CFI, location, fraction, last read. Saved 800 ms after each page turn and when the page is hidden |
| **Bookmarks and notes** | Per user and CFI-based: bookmarks with a ribbon in the page, highlights in five colours with an optional comment |
| **Search and TOC** | Full-text search with matches outlined in the page; table of contents as a tree |
| **File manager** | `/files`: the CoreBundle file manager on the library folder (this is where EPUB files are uploaded) |
| **PWA** | Web App Manifest with shortcuts to the three library views |

### Site map

| URL | Page | What it shows |
| :--- | :--- | :--- |
| `/` | — | Redirects to `/library/all` |
| `/library/all` | `pages/LibraryAll.jsx` | Every book of the library, the ones read most recently first (§4.6) |
| `/library/not-in-shelves` | `pages/LibraryNotInShelves.jsx` | Books without a shelf, by path (§4.6) |
| `/library/shelves/:shelfId?` | `pages/LibraryShelvesId.jsx` | Shelf list on the left, the selected shelf's books in tabs (§4.6) |
| `/books/:bookId` | `pages/BookId.jsx` | The reader (§5) |
| `/files` | CoreBundle `FileManager` | File manager of library 1 (§6) |
| anything else | `NotFoundComponent` | "Back Home" to `/library/all` |

The library pages share `MainLayout` (CoreBundle `PageLayout`): a navbar with **All books**, **Shelves**, **Not in shelves**, **Files**, and an avatar menu with Profile, Users (only `ROLE_ADMIN`), **Add book**, the dark/light theme switch and Sign out. The reader uses `BookLayout`, a full-height page without navbar.

The UI is **not role-aware**: "Add book", "Recreate", "Delete" and the shelf buttons are shown to every user, and a user without `ROLE_ADMIN_BOOKS` gets the backend's error toast.

---

## 2. Configuration

| Item | Where | Meaning |
| :--- | :--- | :--- |
| `books.domain_name` | `config/packages/books.yaml` (`books.%domain_name%`) | Host of every route of the bundle (`config/routing.yaml`, `host:`); also the Twig global `books_domain_name` |
| Libraries | `library` table (no API, no admin page: rows are inserted by hand) | `name` and `base_path` (absolute folder on disk), both unique. Paths of books are stored relative to `base_path` |
| Cover thumbnails | `config/packages/liip_imagine.yaml` | Filter sets `books_thumb` (300×450, WebP q75) and `books_cover` (600×900, WebP q80), both read through the `books.book_cover_loader` data loader (§4.5) |
| Real-time updates | Mercure hub (`config/packages/mercure.yaml`, shared) | Private updates on the topics of `Model/Channel` (§4.4) |
| `.env` | `###> books-bundle ###` block | Empty: the bundle has no environment variables |

**Roles** (stored in the `role` table, created by migrations `Version20250928113435` / `Version20250928115849`): `ROLE_USER_BOOKS` (implies `ROLE_USER`) opens the site, lists and reads books and keeps the user's own progress, bookmarks and notes; `ROLE_ADMIN_BOOKS` (implies `ROLE_USER_BOOKS`) adds, re-reads and removes books, manages shelves and can open any `.epub` of a library by path.

---

## 3. Data Model

| Entity (table) | Key | Content |
| :--- | :--- | :--- |
| `Library` (`library`) | `id` | `name`, `base_path`, `created`; `getFilesystem()` returns a Flysystem local adapter rooted at `base_path`. Shelves are ordered by name. |
| `Shelf` (`shelf`) | `id` | `name`, `path` (a folder of the library, e.g. `/Overlord`), `library`. `name` and `path` are unique **across all libraries**. Books ordered by `url`. |
| `Book` (`book`) | `id` | `url` (path of the file relative to the library root, leading `/`), `created`, `shelf` (nullable, `SET NULL` when the shelf is deleted), `library` |
| `BookMetadata` (`book_metadata`) | `book_id` (1:1) | `identifier`, `title`, `creator`, `publisher`, `language`, `rights`, `publication`, `modified` (all strings, extracted **in the browser** by epubjs, §4.2), `cover` (bool, computed **on the server**) |
| `BookProgress` (`book_progress`) | `book_id` + `user_id` | `position` (EPUB CFI of the last location), `current`/`total` (location counters), `fraction` (0–1), `last_read` |
| `BookBookmark` (`book_bookmark`) | `id` | `book`, `user`, `cfi`, `label`, `chapter`, `fraction`, `created` |
| `BookNote` (`book_note`) | `id` | `book`, `user`, `cfi` (range CFI of the highlighted text), `text` (the highlighted text), `note` (the user's comment, optional), `color` (default `#ffeb3b`), `chapter`, `section_index`, `created` |

Deleting a `Book` cascades to its metadata, progress, bookmarks and notes (ORM `cascade: remove` and `ON DELETE CASCADE`); the `.epub` file on disk is **never** touched.

Serializer groups: `book:list` (library lists: id, url, created, shelf_id, library_id, the metadata title/creator/cover and the **current user's** progress only — `CollectionBookProgressNormalizer` picks it from the collection indexed by `user_id`), `book:metadata` (all metadata fields), `book:bookmark`, `book:note`. `BookMetadataNormalizer` adds `cover_url` (a LiipImagine URL of the `books_thumb` or `books_cover` filter, or `null` without a cover) when the context carries `BookMetadataNormalizer::FILTER_TYPE`.

---

## 4. Library and Shelves

### 4.1 Libraries

`GET /api/libraries` returns every library ordered by name. Every other route is nested under `/api/libraries/{library}`: `#[ResolveEntityFromRoute(setter: 'setLibrary')]` (CoreBundle) resolves the `{library}` id once per controller and `404`s when it does not exist.

### 4.2 Registering books

Books are **not** discovered automatically: the admin registers them one by one.

1. `GET /books/find-new` (admin) walks the whole library with Flysystem (`LIST_DEEP`), keeps the `*.epub` files and removes the `url`s already in the `book` table. The result is grouped by **first-level folder** (`/` for files at the root): `{ "/": [...], "Overlord": [{path, file}, ...] }`, sorted by path.
2. The browser downloads each chosen file through `GET /epub/{path}` (admin, §5.1), reads its OPF with **epubjs** (not foliate) and sends the metadata (§4.6).
3. `POST /books` (admin) with `{url, book_metadata}`:
   - creates the `Book` in the current library;
   - if the path has at least two segments (`/Folder/file.epub`), assigns the shelf whose `path` is `/Folder` (looked up across all libraries, `null` when there is none);
   - opens the file with `EbookLoader` (`kiwilan/php-ebook`) only to know whether it has a cover, denormalizes `book_metadata` into `BookMetadata`, creates an empty `BookProgress` for the admin;
   - publishes a Mercure `book:add` update (§4.4) and returns `{id, shelf_id}`.

`PUT /books/{book}` (admin, "re-read" of a book) takes a fresh `book_metadata`, overwrites the stored fields, recomputes the cover flag, removes the cached LiipImagine thumbnails of the book and publishes `book:recreate`.

`DELETE /books/{book}` (admin) removes the row (and, by cascade, every user's progress, bookmarks and notes), the cached thumbnails, and publishes `book:remove`. The file stays on disk and shows up again in "find new".

### 4.3 Shelves

A shelf is a **folder** of the library with a display name. Shelves are managed only by the admin:

| Route | Behaviour |
| :--- | :--- |
| `GET /shelves` | Shelves of the library, ordered by name |
| `POST /shelves` `{path, name}` | Creates the shelf and immediately attaches every book of the library whose `url` starts with `path/` |
| `PUT /shelves/{shelf}` `{name}` | Renames it (the path cannot change) |
| `DELETE /shelves/{shelf}` | Deletes it; its books go back to "not in shelves" (`shelf_id` `SET NULL`) |
| `GET /shelves/{shelf}/books?withSubShelves=1` | Books of the shelf. With `withSubShelves` (default `true`) they are grouped by the **first folder below the shelf path**: `{sub_shelves: [{name, folder, books}], books_count}` — the first group is the shelf root itself |

New books are attached to a shelf only when they are added (§4.2); moving a file on disk does not update `url` or `shelf`.

### 4.4 Lists and real-time updates

| Route | Order | Notes |
| :--- | :--- | :--- |
| `GET /books/all?limit=&offset=` | `COALESCE(progress.last_read, book.created)` descending, then id descending: the books read most recently first, then the newest | Returns `{books, books_count}` |
| `GET /books/not-in-shelves?limit=&offset=` | `url` ascending | Books without a shelf |
| `GET /shelves/{shelf}/books` | `url` ascending | §4.3 |

Every list route also calls `Mercure\Authorization::setCookie()` for its topic, so the page can subscribe to private updates:

| Topic (`Model/Channel`) | Published on |
| :--- | :--- |
| `…/library/all` | every `book:add`, `book:recreate`, `book:remove` |
| `…/library/not-in-shelves` | the same, for books without a shelf |
| `…/library/shelves/{id}` | the same, for books of that shelf |
| `…/library/shelves` | cookie set by `GET /shelves`, but nothing publishes on it |

The payload is `{action, book}` with the book normalized as in the lists (`book:remove` carries only `{id}`). `IndexController` adds the Mercure discovery `Link` header to the SPA page.

### 4.5 Covers

- `EbookLoader` (`Model/EbookLoader.php`) reads the `.epub` with `kiwilan/php-ebook` and finds the cover from the OPF: the manifest item with `properties="cover-image"` (EPUB 3) or the item whose id is the `<meta name="cover">` content (EPUB 2). The `href` is made relative to the OPF folder and matched (by suffix) against the image entries of the archive.
- `BookCoverLoader` (`Service/BookCoverLoader.php`) is a LiipImagine **binary loader** (`books.book_cover_loader`): the "path" it receives is the **book id**; it opens the file, extracts the cover bytes and returns them with a `jpeg`/`png` MIME type (anything else is announced as `image/jpeg`). Thumbnails are generated and cached by LiipImagine on first request.
- `GET /books/{book}/cover` returns the **original** cover image (no resize), `404` without a cover.

### 4.6 In the site (library pages)

**All books / Not in shelves** (two near-identical pages): a grid of 165 px cards. The first request loads 20 books; the last cell of the grid is a "…" card that loads the next 20 (`hasMore = books_count > 20 × page`). There is no filter, sort or search. Each page opens an `EventSource` on the Mercure hub (`MERCURE_HUB_URL` from `base.html.twig`) for its topic and, on any `book:*` event, reloads every page loaded so far.

**Book card** (`components/library/item/*`):

| Element | Action |
| :--- | :--- |
| Cover (or a text cover with title and author when the book has none) | Opens the reader `/books/{id}` |
| Percentage (from `book_progress.fraction`) | Click → `PUT …/mark-read` (fraction 1, position cleared); the card shows a check |
| Check icon (fraction = 1) | Click → `PUT …/mark-unread` (fraction 0, position cleared) |
| Info icon | `ItemInfo` modal: `GET …/metadata` → cover, title, author, path, publisher, language, publication and modified dates, identifier, rights; title-bar buttons open the original cover and the `.epub` in a new tab |
| "…" menu | **Go to shelf** (hidden inside a shelf, disabled without one), **Recreate** (confirm → re-read metadata, §4.2), **Delete** (confirm → `DELETE`, §4.2). The list updates through Mercure, not locally |

**Add book** (`BookAddModal`, from the avatar menu): `GET …/find-new` shows the unregistered files in one collapsible panel per first-level folder, with a checkbox per file. On **Add**, for each selected file the browser opens it with **epubjs** from `GET …/epub/{path}` (the whole file is downloaded), reads the OPF metadata (`identifier, title, creator, publisher, language, rights, publication date, modified date`) and sends `POST …/books`. The same epubjs read is used by **Recreate** (`PUT …/books/{id}`). There is no upload in this modal: new files are uploaded with the file manager (`/files`) first.

**Shelves** (`LibraryShelvesId` + `components/library/shelves/*`):

- A collapsible sider lists the shelves (links to `/library/shelves/{id}`) with an **Add shelf** floating button: a modal with a **Path** picked from the library folder tree (CoreBundle `FileManagerTreeSelect`) and a **Name**; after `POST …/shelves` it navigates to the new shelf.
- The selected shelf shows one **tab per sub-folder group** returned by `GET …/shelves/{id}/books` (the shelf root first), each with a count badge and a grid of book cards. Without a shelf in the URL the content area is empty.
- Tab-bar buttons: collapse the sider, **Edit shelf** (only the name; the path is read-only), **Delete shelf** (confirm, then back to `/library/shelves`).
- The page subscribes to the shelf's Mercure topic and reloads its content on `book:*` events.
- Books cannot be moved between shelves from the UI: membership follows the path (§4.3).

---

## 5. Reader

### 5.1 Serving the file (backend)

`GET /api/libraries/{library}/books/{book}/book.epub` (alias `/epub`) and the admin-only `GET /api/libraries/{library}/epub/{path}` go through `serveEpub()`:

1. URL-decodes the path and strips leading slashes; rejects `..`, `\` and NUL bytes (`400`).
2. Checks existence through the library's Flysystem adapter (`404`; Flysystem's own traversal check → `400`).
3. Resolves `realpath()` and refuses anything outside the library `base_path` (symlinks included).
4. Returns a `BinaryFileResponse` (`Content-Disposition: inline`), which answers `HEAD` and `Range` requests with `206 Partial Content`, and exposes `Content-Range`, `Accept-Ranges` and `Content-Length`.

### 5.2 Loading the book (frontend)

`BookId.jsx`:

1. Loads in parallel `GET …/books/{id}` (title, saved progress), `GET …/bookmarks` and `GET …/notes`.
2. Creates a `<foliate-view>` element and builds the book with foliate's `makeBook()` from **`utils/httpRangeReader.js`**:
   - a `HEAD` request reads `Content-Length` (required) and `Content-Type`;
   - it returns a Blob-like object `{name, type, size, slice(start, end)}` whose `slice().arrayBuffer()` reads the bytes with `Range: bytes=…` requests, in aligned **256 KB chunks** kept in a cache of 32 chunks (~8 MB, evicted in insertion order);
   - foliate's zip loader (vendored zip.js, `BlobReader`) reads the central directory from the end of the file and inflates single entries on demand, so only the parts of the EPUB that are displayed are downloaded.
3. `view.open(book)`, reads the TOC, applies layout and styles, goes to the saved CFI (or the start), draws bookmarks and notes, hides the spinner.
4. On unmount or book change: `view.close()` and removal of the element.

foliate chooses its renderer: `foliate-fxl` for fixed-layout (`pre-paginated`) books, `foliate-paginator` otherwise. Layout attributes and theme CSS apply only to the paginator. Search (`view.search`), CFIs (`view.getCFI`, `goTo`), progress (`relocate` events) and the overlayer (highlights, search outlines) come from foliate; links inside the book are followed by foliate itself (internal → `goTo`, external → new tab). Not used: text-to-speech, footnote pop-ups, dictionary, history (back/forward), media overlays.

### 5.3 Layout and settings

The gear button opens the settings drawer. Values are stored in **localStorage** (un-namespaced keys, see `components/books/BookConstants.js`), so they are per browser, not per user or per book.

| Setting | Values (default) | Effect |
| :--- | :--- | :--- |
| Layout | Automatic 1–2 columns (default), Single column, Two columns, Continuous scroll | Paginator `flow`, `max-column-count`, `max-inline-size` |
| Width | 500–3000 px (1700) | Max width of the page and of each column |
| Column gap | 0–25 % (4) | Paginator `gap` |
| Font | Serif (default), Sans-serif, Calibri, Monospace, System-ui | `font-family` |
| Font size | 6–30 px (19) | `font-size` |
| Line spacing | ≥ 1, step 0.05 (1.4) | `line-height` (always `!important`) |
| Justify text | on | `text-align: justify` or `left` (always `!important`) |
| Force font / Force font size / Force color | on | Adds `!important` rules that override the book's own CSS (`p, span, div, li` for the size) |
| `update-last-read` | `true`, no UI | Sent as `update` with the position (§5.7) |

**Theme CSS** (`utils/bookThemeCss.js`): one stylesheet built from the settings and the antd theme tokens (background, text and link colours of the site's light/dark theme) is applied both through foliate's `renderer.setStyles()` and as a `<style id="epub-dynamic-theme">` appended to every loaded section document, on every section load and on every settings or theme change. The reader follows the site theme and has no switch of its own.

### 5.4 Navigation

- Footer: previous / next buttons, `{current} of {total}` (foliate locations: 1 location ≈ 1500 bytes of a section), the current chapter (hidden under 768 px). Header: contents button, book title, settings button. No percentage, no fullscreen, no button back to the library.
- Keyboard: ← / → turn pages, Esc cancels paragraph-pick mode and clears the selection (ignored inside inputs).
- Mouse wheel: one page per wheel event in the paginated layouts.
- Touch: horizontal swipe longer than 10 % of the width (and with less than 10 % vertical movement) turns the page, unless text is selected.
- The mouse cursor hides after 3 s without movement over the page.

### 5.5 Contents drawer

The left header button opens a drawer with four tabs:

| Tab | Content |
| :--- | :--- |
| **TOC** | Tree of `book.toc`, expanded; a click goes to the entry and closes the drawer |
| **Notes** | Colour dot, chapter, quoted text, comment and date; click to jump, edit (opens the note modal) or delete |
| **Bookmarks** | **Pick Paragraph** (enters pick mode), **Current View** (bookmarks the current location); the list shows label, percentage, chapter and date; click to jump, delete with a confirmation |
| **Search** | Full-text search over the whole book, results with chapter and highlighted excerpt; a click jumps to the match; foliate outlines the matches in the page. The "Current chapter" option only caps the results at 50 (see §8) |

### 5.6 Bookmarks and notes

**Bookmarks** (`{cfi, label, chapter, fraction}` → `POST …/bookmarks`) are created in three ways:

1. **Current View**: CFI of the current location, label = chapter or `Page N`.
2. **Pick Paragraph** mode (a banner asks to tap a paragraph) or **Alt+click** at any time on a `p`, `li`, `h1`–`h6` or `blockquote`: the CFI of the paragraph's first visible character, label = its first 65 characters.
3. **Bookmark Exact Selection** in the selection menu.

Each bookmark is drawn as a red ribbon next to its first character (`utils/bookOverlayer.js`); clicking the ribbon offers **Remove Bookmark**.

**Selection menu**: selecting text (mouse or touch) shows a floating toolbar with five colour swatches (yellow, green, blue, pink, orange: one tap creates a highlight without comment), **Add Note** (opens the note modal), **Bookmark Exact Selection**, **Copy**, **Translate** (Google Translate to Italian in a new tab) and close.

**Notes** (`{cfi, text, note, color, chapter, sectionIndex}` → `POST …/notes`) are drawn with foliate's `Overlayer.highlight` in their colour. Clicking a highlight opens the note modal: quoted text, colour, comment, **Save** (`PUT …/notes/{id}` with `{note, color}`) and **Delete**. Annotations are redrawn after every section load.

On the backend every bookmark and note belongs to one user: the list routes return only the current user's rows, and edit/delete refuse rows of another user or another book (`403`).

### 5.7 Progress

Every foliate `relocate` event updates the chapter, the location (`current/total`) and the CFI. Once loading is over, each change is saved **800 ms** later with `PUT …/books/{id}/position` `{position: CFI, current, total, fraction, update}`; pending changes are also flushed on unmount and on `pagehide` (a `fetch` with `keepalive`). The backend creates the user's `BookProgress` when missing and moves `last_read` (which orders "All books") only when `update` is true. The position is read once when the book opens: there is no live sync between devices.

### 5.8 Images

Clicking an image (`<img>` or SVG `<image>`) opens it in antd's image preview with two extra actions: copy to the clipboard (converted to PNG when needed) and download (named after the `alt` text).

---

## 6. File Manager

`ApiFilesController` mounts the shared CoreBundle `FileManagerTrait` on `/api/libraries/{library}/files/*`, rooted at the library `base_path`: browse folders and files, metadata, direct download/preview, read and write text files (`/text`), create, rename, copy, move, delete and upload. The class requires `ROLE_USER_BOOKS`; the trait actions only add `ROLE_USER`, so **every books user can also change files** (see §8).

---

## 7. App Shell and PWA

- `IndexController::index` (`/{path}`, lowest priority, everything except `api/`) renders `templates/index.html.twig`: the `books` Encore entry in an empty `#root`, plus the manifest link.
- `GET /manifest` returns the Web App Manifest: name "Books Valdi", standalone display, portrait, `web+booksvaldi` protocol handler, and three shortcuts (All books, Shelves, Not in shelves).

---

## 8. Known Limitations and Oddities

Found by reading the code (2026-12-11); the frontend ones were not reproduced in a browser.

**Backend**

- Libraries have no API or admin page, and the frontend hard-wires library `1` (`App.jsx`); `GET /api/libraries` has no caller.
- Book, bookmark, note and shelf routes do not check that the entity belongs to the `{library}` of the URL.
- **Lists are effectively single-user**: `BookRepository::books()` joins progress with `bp.user = :user OR bp.user IS NULL`, so a book that has progress rows only for *other* users (e.g. the admin, who gets one when adding it) is missing from "All books" and "Not in shelves" of everyone else. Shelf lists do not have this filter.
- When a book is added, its shelf is looked up by path across all libraries; shelf `name` and `path` are unique across libraries.
- Renaming or moving a file on disk breaks its book (`url` is not updated, there is no rescan); the old row keeps working only if the file comes back.
- File-manager write actions (upload, rename, move, delete, text save) are allowed to every books user, not only to admins.
- Metadata are read in the browser with epubjs, which downloads the whole file; the server opens the same file with `kiwilan/php-ebook` only for the cover.
- epubjs keeps only the **first** element of each field. Measured on the 846 books of the dev library (2026-12-12):
  - 47 books store an illustrator as `creator`, because the author is not the first `dc:creator`;
  - 36 books with two authors keep one;
  - in 84 books the stored `identifier` is not the package's `unique-identifier`.
- `kiwilan/php-ebook` alone finds the cover of 453 books out of 846; the `EbookLoader` workaround brings this to 844.
- `BookCoverLoader` announces every cover that is not `jpg`/`png` as `image/jpeg`.
- Mercure topic IRIs hard-code `https://books.valdi.ovh/…` (they are identifiers, so they also work on dev); `GET /shelves` sets a cookie for a topic nobody publishes on.
- `Book::getBookBookmark()` / `getBookNote()` call `get($userId)` on collections not indexed by user (unused); `Library::addBook()` / `removeBook()` actually handle shelves.
- `books:test` (`BookTestCommand`) is a debug command that prints the books whose cover cannot be found in library 1; it contains commented-out experiments.
- Italian comments remain in `ApiBooksController` (`TODO funzione per publish…`) and `BookTestCommand`.
- Changing the content of an EPUB can invalidate the CFIs stored for progress, bookmarks and notes.

**Frontend**

- First visit: default settings are stored as booleans/numbers but compared with `'true'`, so the "force" and "justify" options read as off until the page is reloaded, and `update` is sent as `false`.
- Defaults differ between `BookLayout` and the controls (gap 4 vs 6, width 1700 vs 1400, font size 19 vs 18).
- Search "Current chapter" still searches the whole book (only capped at 50 results); the radio re-runs the search with the previous option.
- The TOC never highlights the current chapter (it selects by `chapter.id`, which is never set).
- **The first shelf cannot be created**: `ShelfAddModal` returns silently when no shelf is selected.
- The shelf page's Mercure handler keeps the first shelf it was opened with.
- After an error, the **Add** button of "Add book" keeps spinning.
- Range reader: the cache is FIFO although its comment says LRU; a `200` answer is accepted as a chunk; the top-level object has no `arrayBuffer()` (latent issue for small zips with a comment).
- A bookmark and a highlight on the exact same selection share the overlay key, so one hides the other.
- Pick mode outlines only `h1`–`h3` while the click accepts `h1`–`h6`; the font dropdown preview uses ids (`sans_serif`) as font families; switching to/from continuous scroll changes the wheel behaviour only at the next section.
- Unused files: `displays/BookPercentage.jsx`, `displays/BookSection.jsx`, `styles/iframe.css`; the `create-overlayer` listener in `BookId.jsx` never fires.
- The Translate action is fixed to Italian (`tl=it`).

---

## 9. API Summary

All routes are on `books.<domain>`; except `/manifest`, `/api/libraries` and the SPA catch-all they are prefixed with `/api/libraries/{library}`. "Admin" = `ROLE_ADMIN_BOOKS`, the rest needs `ROLE_USER_BOOKS`.

| Method | Path | Role | Purpose |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/libraries` | user | All libraries (unused by the UI) |
| `GET` | `/books/all?limit&offset` | user | Library list, recently read first (§4.4) |
| `GET` | `/books/not-in-shelves?limit&offset` | user | Books without a shelf |
| `GET` | `/books/find-new` | admin | Unregistered `.epub` files by folder (§4.2) |
| `POST` | `/books` | admin | Register a book `{url, book_metadata}` |
| `GET` | `/books/{book}` | user | Book with metadata (cover URL `books_cover`) and progress |
| `PUT` | `/books/{book}` | admin | Re-read metadata and cover `{book_metadata}` |
| `DELETE` | `/books/{book}` | admin | Unregister (file kept) |
| `GET` | `/books/{book}/metadata` | user | All metadata fields |
| `GET` | `/books/{book}/cover` | user | Original cover image |
| `GET`/`HEAD` | `/books/{book}/book.epub`, `/books/{book}/epub` | user | The file, with `Range` support (§5.1) |
| `GET` | `/epub/{path}` | admin | Any `.epub` of the library by path |
| `PUT` | `/books/{book}/mark-read`, `/mark-unread` | user | Fraction 1 / 0, position cleared |
| `PUT` | `/books/{book}/position` | user | Save progress `{position, current, total, fraction, update}` |
| `GET`/`POST` | `/books/{book}/bookmarks` | user | List / add the user's bookmarks |
| `DELETE` | `/books/{book}/bookmarks/{bookmark}` | user | Delete own bookmark |
| `GET`/`POST` | `/books/{book}/notes` | user | List / add the user's notes |
| `PUT`/`DELETE` | `/books/{book}/notes/{note}` | user | Edit `{note, color}` / delete own note |
| `GET` | `/shelves` | user | Shelves of the library |
| `POST` | `/shelves` | admin | Create `{path, name}` and attach the books under it |
| `PUT`/`DELETE` | `/shelves/{shelf}` | admin | Rename / delete |
| `GET` | `/shelves/{shelf}/books?withSubShelves` | user | Books grouped by sub-folder |
| various | `/files/*` | user | CoreBundle file manager on the library folder (§6) |
| `GET` | `/manifest` | user | PWA manifest |

---

## 10. Testing

There are no tests for this bundle yet (no `tests/BooksBundle`).
