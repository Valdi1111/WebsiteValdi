# Books Bundle (`BooksBundle`) — Feature Guide

The **`BooksBundle`** serves `books.<domain>`. It is a personal **EPUB library and reader**: `.epub` files live in folders on disk (one or more **libraries**), the admin registers them in the database, groups them in **shelves** that mirror the folders, and every user reads them in the browser with a **foliate-js** reader that keeps per-user **progress**, **bookmarks** and **notes/highlights** on the server.

---

## 1. Feature Overview

| Feature | Details |
| :--- | :--- |
| **Libraries** | Folders on disk registered in the `library` table. The frontend always works on library `1` |
| **Book registration** | The admin picks `.epub` files found on disk that are not registered yet, in a folder tree or newest first. The server reads the metadata (every creator and contributor with its role, series, dates) and finds the cover in the file itself; the browser only sends the path |
| **Metadata refresh** | `books:metadata:refresh` reads every registered book again from its file and shows what changes, with a dry run (§4.7) |
| **Shelves** | A shelf is a folder of the library with a name. Books are attached by path; the sub-folders of a shelf become sections of its page. The books in no shelf are a pseudo-shelf, "Not in shelves" |
| **Library views** | All books (search, sort, reading-status and shelf filters on the server, infinite scroll), the shelves index, one page per shelf; Plex-like cards whose size a slider sets; live refresh through Mercure |
| **Covers** | Found in the EPUB package (four rules, raster images only), checked by their bytes, resized to WebP and cached by LiipImagine; the URL changes when the cover changes; `books:covers:warmup` generates the cached images ahead of time (§4.8) |
| **Reader** | foliate-js in the browser. The file is read with HTTP `Range` requests, never downloaded whole. Paginated (one or two columns) or continuous scroll |
| **Reading settings** | Font, size, line spacing, justification, width, column gap, layout, forced colours. Stored per browser (localStorage) |
| **Page slider and "Go to page"** | A slider in the footer scrolls through the book, a click on "12 of 345 · 3%" asks for a page, and "Back to page N" returns to where the reader was (§5.4) |
| **Progress** | Per user: CFI, location, fraction, last read. Saved 800 ms after each page turn and when the page is hidden |
| **Missing files** | A book whose `.epub` is gone, or whose library folder cannot be reached (a disk not mounted), says so in the reader and in the detail drawer; admins look for all of them with **Check files** (§4.9) |
| **Bookmarks and notes** | Per user and CFI-based: bookmarks with a ribbon in the page, highlights in five colours with an optional comment |
| **Search and TOC** | Full-text search with matches outlined in the page; table of contents as a tree |
| **EPUB editor** | Admins edit the files inside a book on the server, like Sigil: a working copy of the `.epub`, files read and written with their ETag, a preview with the reader theme that follows the cursor (§6.7), files added, deleted, renamed or moved with their references (§6.10), reformat and an English spell check (§6.14, §6.15), "Save" rebuilds the `.epub` (first entry `mimetype`, a `.bak` of the book as it was) and reads its metadata again (§6) |
| **File manager** | `/files`: the CoreBundle file manager on the library folder (this is where EPUB files are uploaded) |
| **PWA** | Web App Manifest with shortcuts to All books, Shelves and Not in shelves |

### Site map

| URL | Page | What it shows |
| :--- | :--- | :--- |
| `/` | — | Redirects to `/library/all` |
| `/library/all` | `pages/LibraryAll.jsx` | Every book of the library, searched, filtered and sorted; the ones read most recently first by default (§4.6) |
| `/library/shelves` | `pages/LibraryShelves.jsx` | The shelves index, "Not in shelves" first (§4.6) |
| `/library/shelves/:shelfId` | `pages/LibraryShelf.jsx` | One shelf, its books in one section per sub-folder; `none` for the books in no shelf, by folder (§4.6) |
| `/library/not-in-shelves` | — | Redirects to `/library/shelves/none` (the former page, kept for bookmarks) |
| `/books/:bookId` | `pages/BookId.jsx` | The reader (§5) |
| `/books/:bookId/edit` | `pages/BookEdit.jsx` | The EPUB editor, books admins only (§6.6) |
| `/files` | CoreBundle `FileManager` | File manager of library 1 (§7) |
| anything else | `NotFoundComponent` | "Back Home" to `/library/all` |

The library pages share `MainLayout` (CoreBundle `PageLayout`): a navbar with **All books**, **Shelves**, **Files**, and an avatar menu with Profile, Users (only `ROLE_ADMIN`), the dark/light theme switch and Sign out. `MainLayout` also mounts the book detail drawer and the **Add books** drawer, which the pages open from their toolbar (`BookAddContext`). The reader uses `BookLayout`, a full-height page without navbar.

The admin actions are shown only to `ROLE_ADMIN_BOOKS` (`useIsBooksAdmin`, from the roles of `GET /api/me`, inherited ones included): **Add books**, **Edit EPUB**, **Recreate** and **Delete** of a book (card menu and detail drawer; Edit EPUB also in the reader's header), **Add shelf**, **Create shelf**, **Edit** and **Delete** of a shelf, and write actions in the file manager (§7). The server checks the role on every action anyway.

---

## 2. Configuration

| Item | Where | Meaning |
| :--- | :--- | :--- |
| `books.domain_name` | `config/packages/books.yaml` (`books.%domain_name%`) | Host of every route of the bundle (`config/routing.yaml`, `host:`); also the Twig global `books_domain_name` |
| Libraries | `library` table (no API, no admin page: rows are inserted by hand) | `name` and `base_path` (absolute folder on disk), both unique. Paths of books are stored relative to `base_path` |
| Cover thumbnails | `config/packages/liip_imagine.yaml` | Filter sets `books_thumb` (300×450, WebP q75) and `books_cover` (600×900, WebP q80), both read through the `books.book_cover_loader` data loader (§4.5) |
| Real-time updates | Mercure hub (`config/packages/mercure.yaml`, shared) | Private updates on the topics of `Model/Channel` (§4.4) |
| `.env` | `###> books-bundle ###` block | Empty: `BOOKS_EPUBCHECK_JAR` and `BOOKS_EPUBCHECK_JAVA` (EPUBCheck, §6.13) have their defaults in `config/packages/epubcheck.yaml`, set them in `.env.local` only to move them |
| PHP extensions | `composer.json` | `zip` (the EPUB archive), `dom` and `libxml` (the package document), `fileinfo` (the format check of the covers). No library reads the EPUB files: the bundle has its own reader (§4.2) |

**Roles** (stored in the `role` table, created by migrations `Version20250928113435` / `Version20250928115849`): `ROLE_USER_BOOKS` (implies `ROLE_USER`) opens the site, lists and reads books, keeps the user's own progress, bookmarks and notes, and browses, previews and downloads files in the file manager; `ROLE_ADMIN_BOOKS` (implies `ROLE_USER_BOOKS`) adds, re-reads, edits (§6) and removes books, manages shelves, and performs write actions in the file manager (§7).

---

## 3. Data Model

| Entity (table) | Key | Content |
| :--- | :--- | :--- |
| `Library` (`library`) | `id` | `name`, `base_path`, `created`; `getFilesystem()` returns a Flysystem filesystem rooted at `base_path`, only read today (find-new, shelf folders), with the CoreBundle `SharedFolderAdapter` of the shared folders. Shelves are ordered by name. |
| `Shelf` (`shelf`) | `id` | `name`, `path` (a folder of the library, e.g. `/Overlord`), `library`. `name` and `path` are unique **across all libraries**. Books ordered by `url`. |
| `Book` (`book`) | `id` | `url` (path of the file relative to the library root, leading `/`), `created`, `shelf` (nullable, `SET NULL` when the shelf is deleted), `library` |
| `BookMetadata` (`book_metadata`) | `book_id` (1:1) | Read **on the server** from the package document of the file (§4.2): `identifier`, `title`, `creator` (the authors as one text, for the lists), `creators` (JSON: every creator and contributor as `{name, role, file_as, kind}`), `publisher`, `language`, `rights`, `publication` (`DATE`), `modified` (`DATETIME`, UTC wall clock), `series`, `series_index` (`DECIMAL(6,2)`), `cover` (bool), `cover_path` (zip entry of the cover image), `cover_version` (CRC-32 of that entry, in hex). Every column but `cover` is nullable |
| `BookProgress` (`book_progress`) | `book_id` + `user_id` | `position` (EPUB CFI of the last location), `current`/`total` (location counters), `fraction` (0–1), `last_read`, and the anchor of the position: `text` (up to 64 characters from it), `prefix`, `section_href` (§5.9) |
| `BookBookmark` (`book_bookmark`) | `id` | `book`, `user`, `cfi`, `label`, `chapter`, `fraction`, `created`, and its anchor: `text` (up to 64 characters from the bookmarked point), `prefix`, `suffix`, `section_href` (§5.9) |
| `BookEditSession` (`book_edit_session`) | `book_id` (1:1, `ON DELETE CASCADE`) | A book open in the EPUB editor (§6.1): `user` who opened it (`SET NULL`), the fingerprint of the `.epub` (`source_size`, `source_mtime`, `source_sha1`), `entries` (JSON: the files of the working copy as they are now, in zip order, `{name, sha1, size, original?}`: the sha1 and size each had at the last save, and its name then when it was renamed since; §6.1), `removed` (JSON, null for none: the names of the last save whose file was deleted since), `dirty`, `created`, `updated`, `last_saved` (null until the first Save). Unidirectional, so lists of books never load it |
| `BookNote` (`book_note`) | `id` | `book`, `user`, `cfi` (range CFI of the highlighted text), `text` (the highlighted text), `note` (the user's comment, optional), `color` (default `#ffeb3b`), `chapter`, `created`, and its anchor: `prefix`, `suffix` (32 characters around the highlight), `section_href` (§5.9) |

Deleting a `Book` cascades to its metadata, progress, bookmarks and notes (ORM `cascade: remove` and `ON DELETE CASCADE`); the `.epub` file on disk is **never** touched.

Migration `Version20261212160000` adds the new columns and turns the old text dates (as epubjs stored them in the browser) into `DATE` / `DATETIME`. The conversion runs in PHP, one row at a time, because MySQL in strict mode would abort a whole `UPDATE` on the first impossible date. It follows the date rules of §4.2, and whatever does not parse (Calibre's `0101-01-01` included) becomes `NULL`. `creators`, `series`, `series_index`, `cover_path` and `cover_version` stay empty until `books:metadata:refresh` (§4.7) reads the files again.

Serializer groups:

- `book:list` (library lists): id, url, created, shelf_id, library_id, the metadata title/creator/series/series_index/cover and the **current user's** progress only. `CollectionBookProgressNormalizer` picks it from the collection indexed by `user_id`. `BookNormalizer` adds `edit_dirty` (§6.5).
- `book:metadata`: every metadata field. `publication` is a day (`"Y-m-d"`, so no time zone can move it), `modified` an RFC 3339 date-time in UTC and `series_index` a string such as `"1.00"`. `cover_path` and `cover_version` are not serialized.
- `book:bookmark` and `book:note`.

`BookMetadataNormalizer` adds `cover_url` when the context carries `BookMetadataNormalizer::FILTER_TYPE`. It is a LiipImagine URL of the `books_thumb` or `books_cover` filter, followed by `?v=<cover_version>` when the version is known, or `null` without a cover. `BookCoverUrlGenerator` builds it, for the shelves index too.

---

## 4. Library and Shelves

### 4.1 Libraries

`GET /api/libraries` returns every library ordered by name. Every other route is nested under `/api/libraries/{library}`: `#[ResolveEntityFromRoute(setter: 'setLibrary')]` (CoreBundle) resolves the `{library}` id once per controller and `404`s when it does not exist.

### 4.2 Registering books

Books are **not** discovered automatically: the admin registers them one by one.

1. `GET /books/find-new` (admin) walks the whole library with Flysystem (`LIST_DEEP`), keeps the `*.epub` files (any letter case of the extension) and removes the `url`s already registered in this library. It answers a flat list sorted by path, `{files: [{path, folder, file, size, modified, shelf}]}`: `folder` is the file's folder (`/` at the root), `size` its size in bytes, `modified` its modification time (the file's mtime, RFC 3339 in UTC: for a downloaded file, usually when it was downloaded), and `shelf` (`{id, name}` or `null`) the shelf it will join, the one of its first-level folder as below. The drawer builds the folder tree and the "Recent" list from it (§4.6).
2. The browser sends `POST /books` (admin) with only `{url}` for each chosen file (§4.6). The body is bound to `BookAddInput` with `#[MapRequestPayload]`: `url` is required, at most 255 characters long and must end in `.epub` (any letter case), else the answer is `422` with the validation errors. Then the controller:
   - normalizes the path with `BookFileLocator` (§5.1) and checks that the file exists in the library: `400` for a path that could leave the library, `404` for a missing file, `503` when the library folder cannot be reached (§4.9);
   - answers `409` when this library already has a book with that `url`;
   - creates the `Book` in the current library. If the path has at least two segments (`/Folder/file.epub`), it gets the shelf **of this library** whose `path` is `/Folder` (`null` when there is none);
   - has `BookMetadataUpdater` read the metadata and the cover from the file (see below). The answer is `422` when the file is not a readable EPUB: not a zip, no `META-INF/container.xml`, a missing or malformed package document, or an entry above the size cap;
   - creates an empty `BookProgress` for the admin, publishes a Mercure `book:add` update (§4.4) and returns `{id, shelf_id}`.

`PUT /books/{book}` (admin, "Recreate") takes no body. It checks that the book belongs to the `{library}` of the URL (`404` otherwise), reads the metadata and the cover from the file again with the same updater (same `400`/`404`/`422`/`503` answers), always removes the cached LiipImagine thumbnails of the book and publishes `book:recreate`.

`DELETE /books/{book}` (admin) checks the library in the same way. It removes the row (and, by cascade, every user's progress, bookmarks and notes) and the cached thumbnails, then publishes `book:remove`. The file stays on disk and shows up again in "find new".

**How the file is read** (`Service/Epub/`, `Model/Epub/`). The browser no longer opens the file for any of this:

- `EpubArchive` opens the `.epub` read-only with `ZipArchive`. Entries are read whole, so every read is capped: an entry declaring more than 8 MB uncompressed (32 MB for a cover image) is refused before it is inflated. Entry names are matched exactly, then without regard to letter case, since some EPUBs reference their files with a different case.
- `EpubPackageReader` finds the package document (OPF) through `META-INF/container.xml`: the first `rootfile` of type `application/oebps-package+xml`, else the first `rootfile`. It parses the document with DOM, with network access and entity substitution off and a UTF-8 BOM dropped. The manifest, the guide and the metadata are read with namespace-aware XPath. Package elements are matched by local name, so EPUB 2 files without a namespace also work.
- `EpubMetadataExtractor` picks the values with the rules below. Every Dublin Core element may appear more than once, so the rules choose the right one instead of the first.
- `BookMetadataUpdater` writes the result into `BookMetadata`, creating it when missing. It is the one place used by "Add book", "Recreate" and `books:metadata:refresh`, and it returns the fields that changed. It removes the cached thumbnails when the cover entry or its CRC changed, or always for a "Recreate".

| Field | Rule |
| :--- | :--- |
| `identifier` | The `dc:identifier` named by the `unique-identifier` of the package, else the first |
| `title` | The `dc:title` refined with `title-type` `main`, else the first |
| `creators` | Every `dc:creator` with its role and file-as, from the EPUB 3 refinements or the EPUB 2 `opf:role` / `opf:file-as` attributes (whatever the package version: some EPUB 3 files still use `opf:role`), sorted by `display-seq` when the file gives it. Then every `dc:contributor` (translators, editors, illustrators are often there) except the book producer `bkp`, which Calibre adds for itself. Each entry is `{name, role, file_as, kind}`, with `kind` `creator` or `contributor`. An exact repetition (same name, role and kind) is kept once |
| `creator` (authors) | The `dc:creator`s with the `aut` role or, when none has it, the `dc:creator`s without a role, joined with ", ". Contributors never count. Deduplicated: the same name twice (case and spaces aside) is kept once, and a name that is already a whole part of another one (split on "and", "&", ";") is dropped, e.g. "Kurone Mishima" next to "Natsume Akatsuki and Kurone Mishima"; a comma is not a separator ("Surname, Name") and a substring is not a part. Empty when the book names no author |
| `publication` | The `dc:date` with `opf:event="publication"`, else the first `dc:date` without an event. A date tagged with another event is never used: EPUB 2 files often carry only a modification date. The day is kept **as written**, without converting the time zone, so `2021-04-20T00:00:00+09:00` stays the 20th. `2021-3-5` is padded and a year alone becomes 1 January. Years before 1000 (Calibre writes `0101-01-01` for an unknown date) and impossible dates are dropped |
| `modified` | The `dcterms:modified` meta, else the `dc:date` with `opf:event="modification"`. It is converted to UTC: a value without a time zone is read as UTC, and a date without a time is midnight UTC |
| `publisher`, `language`, `rights` | The first |
| `series`, `series_index` | `belongs-to-collection` of `collection-type` `series` (or without a type) with its `group-position` (EPUB 3), else `calibre:series` and `calibre:series_index`. The index is kept only when it is a number from 0 to below 10000; `1.0` and `1` are the same volume |
| cover | §4.5 |

Texts have their whitespace collapsed and are cut to 255 characters.

### 4.3 Shelves

A shelf is a **folder** of the library with a display name. Shelves are managed only by the admin:

| Route | Behaviour |
| :--- | :--- |
| `GET /shelves` | The shelves index: `{shelves: [...], not_in_shelves: {...}}`, the shelves by name, each a `ShelfSummary` `{id, name, path, books_count, read_count, reading_count, folders_count, last_read, last_added, cover_url}`, and the same summary for the books in no shelf (`id`, `name`, `path` null). Counts and progress are the current user's (`read`: fraction 1, `reading`: between 0 and 1); `last_read` ignores a progress at the very start (the row "Add book" creates for the admin); `cover_url` is the thumbnail of the first book, by path, that has a cover; `folders_count` counts the sub-folders that hold books (below the library root for the books in no shelf). One query reads one row per book, without hydrating them (`BookRepository::shelfStatistics()`), and `ShelfSummaryBuilder` aggregates them |
| `POST /shelves` `{path, name}` (`ShelfInput`) | Creates the shelf and immediately attaches every book of the library whose `url` starts with `path/` (`%` and `_` escaped). The folder must be at the root of the library, since new books get the shelf of their first-level folder (a shelf on `/A/B` would never get them, and would take its books from the shelf of `/A`). The path is normalized like a book path; `400` for one that could leave the library or a deeper folder, `404` for a folder that does not exist, `409` when the folder or the name already has a shelf, `422` for an empty path or name |
| `PUT /shelves/{shelf}` `{name}` (`ShelfEditInput`) | Renames it (the path cannot change); `409` when another shelf has the name |
| `DELETE /shelves/{shelf}` | Deletes it; its books go back to "not in shelves" (`shelf_id` `SET NULL`) |
| `GET /shelves/{shelf}/books?withSubShelves=1` | Books of the shelf by path, with their metadata in the same query. With `withSubShelves` (default `true`) they are grouped by the **first folder below the shelf path** (`BookFolderGrouper`): `{shelf: {id, name, path}, groups: [{name, folder, books}], books_count}`. The books right in the shelf folder make the first group, named after the shelf; the sub-folders follow in natural order ("Part 2" before "Part 10"); empty groups are left out |

The edit, delete and books routes answer `404` for a shelf of another library.

New books are attached to a shelf only when they are added (§4.2); moving a file on disk does not update `url` or `shelf`.

### 4.4 Lists and real-time updates

| Route | Order | Notes |
| :--- | :--- | :--- |
| `GET /books/all` | See below; by default the books read most recently first | One page: `{books, books_count, total_count}` |
| `GET /books/not-in-shelves` | `url` ascending | Every book without a shelf, grouped by first-level folder like a shelf (the books at the library root first, group name `null`, folder `/`): `{groups, books_count}` |
| `GET /shelves/{shelf}/books` | `url` ascending | §4.3 |

`GET /books/all` binds its query string to `BookListQuery` (`#[MapQueryString]`; `400` for an invalid value):

| Parameter | Values (default) | Effect |
| :--- | :--- | :--- |
| `limit`, `offset` | 1–100 (20), ≥ 0 (0) | The page |
| `q` | up to 255 characters | Words (at most 8) searched in the title, the authors, the series and the path; every word must match one of them (`LIKE`, so the column collation decides about letter case and accents) |
| `sort` | `recent` (default), `added`, `title`, `author`, `series`, `progress`, `path` | `recent`: `COALESCE(progress.last_read, book.created)`, the books read most recently first, then the newest. `title`, `author` and `series` put the books without one last, then order by series and volume. `progress` orders by the fraction, then as `recent` |
| `order` | `asc`, `desc` | The direction of the main key; without it, `desc` for `recent`, `added` and `progress`, `asc` for the others. The book id breaks ties, so pages never overlap |
| `status` | `unread`, `reading`, `read` | The current user's fraction: none or 0, between 0 and 1, 1 |
| `shelf` | a shelf id, or `none` (not empty) | The books of that shelf, or the books in no shelf |

`books_count` counts the matching books and `total_count` the whole library. The progress is joined on the current user in the join condition (`WITH bp.user = :user`), so every user sees every book; the metadata is fetched in the same query.

The pages subscribe to private updates on these topics. The cookie that authorizes them is the one cookie of the whole site, set when the page loads and renewed by the pages: `BooksTopicProvider` puts two URI templates in it, `…/library/{list}` and `…/library/shelves/{id}`, which cover every list of every library for `ROLE_USER_BOOKS` (see the [CoreBundle Mercure guide](../CoreBundle/src/Service/Mercure/README.md); the templates need Mercure 0.x or the 0.x compatibility of Mercure 1.x). The list routes no longer set it.

| Topic (`Model/Channel`) | Published on |
| :--- | :--- |
| `…/library/all` | every `book:add`, `book:recreate`, `book:remove` |
| `…/library/not-in-shelves` | the same, for books without a shelf |
| `…/library/shelves/{id}` | the same, for books of that shelf |
| `…/library/shelves` | covered by the cookie, but nothing publishes on it (the index listens to `…/library/all`) |

The updates are sent by `BookUpdatePublisher` (`Service/BookUpdatePublisher.php`) for add, "Recreate", delete and `books:metadata:refresh`. Each one goes to "All books" plus the book's shelf topic, or "Not in shelves" when it has no shelf. The payload is `{action, book}` with the book normalized as in the lists (`book:remove` carries only `{id}`). The publisher uses the CoreBundle `QuickHub` (short timeouts), so a hub that hangs does not hold the request. `IndexController` adds the Mercure discovery `Link` header to the SPA page and sets the site's Mercure cookie.

The pages subscribe with `useMercureTopic` (a wrapper of the CoreBundle `useMercureSubscription`): a connection the hub refuses is renewed and opened again, and after a reconnection the page reloads its list, since updates may have been missed.

### 4.5 Covers

- **Finding the cover**: when the metadata are read (§4.2), `EpubMetadataExtractor::findCover()` tries these rules in order:
  1. the manifest item with the `cover-image` property (EPUB 3);
  2. the manifest item named by `<meta name="cover">`, by id or, a common mistake, by href (EPUB 2);
  3. the first `<img>` / `<image>` of the page the EPUB 2 guide marks as `cover`, found with a regular expression because cover pages are often not well-formed XML;
  4. a manifest image with "cover" in its id or file name.

  A rule whose image is missing from the archive, or is not a raster image (JPEG, PNG, GIF or WebP by its declared media type, or by its extension when the manifest declares none), is skipped. SVG covers are never used: they would need their own sanitising, and thumbnails need a raster image. The entry name is stored in `cover_path` and its CRC-32 (from the zip directory) in `cover_version`; `cover` is true when there is an entry.
- **Measured on dev** (2026-12-12, with a read-only prototype of these rules): they find the cover of all 846 registered books (`cover-image` 528, `<meta name="cover">` 316, guide page 1, file name 1). The previous reader (`kiwilan/php-ebook` plus a workaround of its own, both removed) found 844. Over all 1781 `.epub` files on the dev disk, 1761 covers are found; the other 20 files have no image (5) or no image declared as a cover (15).
- **Serving it**: `BookCoverLoader` (`Service/BookCoverLoader.php`) is a LiipImagine **binary loader** (`books.book_cover_loader`). The "path" it receives is the **book id**. It locates the file with `BookFileLocator` (§5.1) and reads the stored `cover_path` entry. When no entry is stored, or the entry is gone from a file that changed since, it runs the cover rules again. It then checks the real bytes with `finfo`: only JPEG, PNG, GIF and WebP are served, with their real MIME type, whatever the manifest declared; anything else is not loadable.
- **Thumbnails** are generated and cached by LiipImagine on first request. The cache is keyed by book id, so `cover_url` carries `?v=<cover_version>` (§3): a changed cover gets a new URL and the browser does not show its old copy. The cache is removed by "Recreate" (always), by `books:metadata:refresh` (when the cover entry or its CRC changed) and by delete. `books:covers:warmup` generates it ahead of time (§4.8).
- `GET /books/{book}/cover` returns the **original** cover image (no resize) with its real MIME type and `X-Content-Type-Options: nosniff`. It answers `404` without a cover, or when the cover is not one of the four formats; `404` or `503` when the file of the book cannot be read (§4.9).

### 4.6 In the site (library pages)

The library pages put their header in `BooksToolbar` (`components/library/list/`), in the style of the site's table toolbars: the title with its count tag (`Total` or `Filtered: x / y`), the admin buttons on the right (icon only on a phone), and below them the controls of the list, which wrap on a phone. The pages scroll inside the layout, with 24 px of padding on a desktop and 10 px on a phone.

**Grids and card size.** The book grids (`CardGrid`) fill the page width with as many columns as fit, each at least as wide as the **cover size slider** sets (90–240 px; 240 because the thumbnails are 300 px wide), so the cards grow a little and leave no gap at the right. The value is kept per browser (localStorage `books.cardSize`) once the slider has moved, and every grid of the page follows it; until then 105 px on a phone (three columns) and 150 px on larger screens. The slider is in the toolbar on a desktop, and in the "Filters" popover on a phone.

**All books** (`pages/LibraryAll.jsx`, `useBookList`):

- The toolbar has the search box (title, authors, series, path; sent 300 ms after the last key), the sort (Recently read, Recently added, Title, Author, Series, Progress, File path) with a button that reverses its direction, and **Filters**: the reading status (All, Unread, Reading, Read) and the shelf (any shelf, "Not in shelves" or one shelf, searchable). Everything is applied by the server (§4.4) and kept in the URL (`?q=&sort=&order=&status=&shelf=`), so the back button and a reload keep it. The active filters show as closable tags under the toolbar, with "Clear all"; clearing keeps the sort.
- The books load 20 at a time with **infinite scroll**: an `IntersectionObserver` on a marker after the grid loads the next page 600 px before the end, and a "Load more" button stays as a fallback. One request runs at a time. A change of search, sort or filter starts over from the first page, and nothing more loads until it has answered, so the books of two searches never mix; an answer to older parameters is ignored, and if the first page fails the list is emptied and the error shown. A page that fails stops the automatic loading, with a warning above the grid and "Try again" below it, so an error never turns into a loop of requests.
- Values of the URL that the server would refuse (a hand-edited `?sort=foo`) are ignored, as the controls show.
- Empty states: "The library has no books yet" (with **Add books** for the admins), or "No book matches the search and filters" with a button that clears them.
- Admins get **Check files** (§4.9) and **Add books** in the toolbar.
- The page listens to the `…/library/all` topic once the first page has loaded; the `book:*` updates reload every page loaded so far with the current parameters, once they stop for half a second (adding ten books reloads once). Beyond 100 books the reload is split into requests of 100, the largest page the server accepts.
- The search boxes (here and in the shelves index) keep their own text and send it after a pause: the URL, which react-router updates in a transition, never rewrites what is being typed.

**Book card** (`components/library/item/BookCard.jsx`), after Plex's posters:

| Element | Behaviour |
| :--- | :--- |
| Cover (or a text cover with title and author when the book has none, or its thumbnail fails) | A link to the reader `/books/{id}`; thumbnails load lazily |
| Bar at the bottom of the cover | The reading progress, while the book is started and not finished |
| Green check at the top right | The book is read (fraction 1) |
| **File missing** at the top left | The last **Check files** did not find the `.epub` (§4.9) |
| Hover (devices with a mouse) | Dims the cover and shows an open-book "read" sign, the **info** button (bottom left: the detail drawer) and the **⋮** menu (bottom right) |
| Title and secondary line | The title on two lines at most; the authors (or the series), or inside a shelf the volume number ("Vol. 3") when the book has one |
| ⋮ menu | **Read**, **Details**, **Mark as read** / **Mark as unread** (`PUT …/mark-read` / `mark-unread`: the progress goes to the end or the start, the saved position is cleared; the card updates at once), **Go to shelf** (not inside a shelf, only when the book has one), **Download**, then for the admins **Recreate** and **Delete** (confirmations shared with the detail drawer, `useBookActions`). On touch devices the ⋮ button sits next to the title, since there is no hover |

Marking a book read no longer happens by tapping its percentage: it is a menu entry, since it clears the saved position.

**Book detail drawer** (`components/library/detail/`): one drawer on the right for the whole page (`BookDetailProvider`, mounted by `MainLayout` around each library page; the cards open it with `openBookDetail(id)`, from the info button on the cover or **Details** in their menu). It is the CoreBundle detail drawer shared with the anime pages (`@CoreBundle/components/detail/DetailDrawer`): about 900 px wide on a desktop and resizable from its edge, the whole width on a phone. One book at a time: opening another book replaces the shown one; moving to another page (the browser's back and forward buttons) closes it. After Recreate, a failed reload keeps the detail shown, with a warning above it.

- **Header** (`BookDetail`): the book icon and the title ("About this book" until it has loaded), then the actions as small buttons with icon and text: **Read** (opens the reader), **Download** (the `.epub` in a new tab), and for the admins **Recreate** and **Delete** (the same confirmations as the card menu). After Recreate the detail loads again (the cover URL changes when the cover changed); after Delete the drawer closes. On a phone the buttons go on a row under the title. A skeleton shows while the book loads, and an error box when it cannot be loaded. When the file of the book cannot be read, a tag and a message say why, and only **Delete** still works (§4.9).
- **Cover**: a 2:3 box on the left (centred above the rest on a phone). Until the thumbnail (`books_cover`, 600×900 at most) has loaded, a spinner with "Loading cover…" covers the box: the first request of a thumbnail that is not cached yet makes LiipImagine read the EPUB and resize the cover, which can take a second or two. A click opens the original image (`GET …/cover`) in a full-screen preview with zoom and rotation. A book without a cover (`cover_url` is null) shows the "missing cover" picture, without a preview. A thumbnail that fails to load is replaced by the same picture; a click still opens the preview of the original image.
- **Descriptions**: the authors (`creator`), the series with the volume number when the book has one (`"1.00"` shows as "Overlord #1"); one row each for **Illustration**, **Translation** and **Editing** (MARC roles `ill`, `trl`, `edt`), and **Other contributors** for everybody else, each name with its role code in brackets when it has one (the `dc:creator`s with the `aut` role or without a role are the authors, not repeated); publisher and language; the publication date as a day ("25 Mar 2021") and the modified date with the time ("25 Mar 2021 14:30", in the browser's time zone). A value the book does not have shows "-".
- **File** section: the path and the identifier (one line, copyable) and the rights.

**Add books** (`components/library/add/BookAddDrawer.jsx`, admins): the **Add books** button of All books, or of a shelf page, opens a drawer on the right (720 px on a desktop, resizable from its edge; the whole width on a phone). From a shelf it shows only the new files below the shelf's folder, with a closable tag that shows the whole library again. At each opening `GET …/find-new` lists the unregistered files (§4.2); a skeleton shows while it loads, an error box when it fails, and an empty state when every file is registered.

- **Folders**: an antd `Tree`, checkable and virtual, of the folders at every depth, each with the number of new files below it; the first-level folders also show the shelf their files will join, or "No shelf". Folders and files are in natural order ("Vol 2" before "Vol 10"). Checking a folder checks every file shown below it.
- **Recent**: the files newest first, by modification time, grouped by day (Today, Yesterday, then the date), each with its folder, time and size; checking a day checks its files. This is the view for "the files I just downloaded".
- One search box filters both views (every word must appear in the path), and one selection is shared by both: changing view or search keeps it.
- The footer shows how many files are checked (with "Clear"), **Cancel** and **Add**. The browser sends `POST …/books` `{url}` three files at a time, with the progress in the footer; the server reads each file (§4.2), the browser downloads nothing. The added files leave the list and the selection. When all succeed the drawer closes with a toast; otherwise it stays open with the failed files still checked and a box listing each one with the server's reason, so **Add** retries only them. There is no upload here: new files are uploaded with the file manager (`/files`) first.

**Shelves index** (`pages/LibraryShelves.jsx`): one row per shelf (`ShelfRow`) in as many columns as fit (one on a phone), each a link to its page with the cover of its first book, the name, "12 books · 2 folders", and a bar with what the user has read ("3 read · 1 reading", or "Not started"). **Not in shelves** comes first, with an inbox icon, while some books have no shelf. The toolbar has a search on the name and folder, the order (Name, Recently read, Recently added, Most books), both applied in the browser and kept in the URL (`?q=&sort=`), and **Add shelf** for the admins: a modal with the folder (CoreBundle `FileManagerTreeSelect`, only the folders at the root of the library) and a name that follows the folder's name until it is edited; after `POST …/shelves` it opens the new shelf. The page listens to `…/library/all` and reloads the counts after the book updates.

**Shelf page** (`pages/LibraryShelf.jsx`, `/library/shelves/{id}` or `/library/shelves/none`):

- The header has a back button to the index, the shelf name with its book count and folder, and for the admins **Add books** (the new files of the shelf's folder), **Edit** (only the name; the folder is read-only) and **Delete** (confirmation, then back to the index; the books go to "Not in shelves"). On a phone **Add books** keeps only its icon and Edit and Delete go to a ⋮ menu.
- The books are shown in **one section per folder** (`BookGroupSections`): the shelf folder first, then its sub-folders. With one folder there is no header; with more, a row of chips at the top jumps to a section and each header folds its section. The order inside the folders (Volume: the series numbers, else the file names in natural order; Title; Recently read; Recently added) is applied in the browser and kept in `?sort=`; the cover size slider is the shared one. The cards show the volume number and no "Go to shelf".
- **Not in shelves** (`none`) shows the books in no shelf by first-level folder ("Library root" for the files at the root), with a header for each folder even when there is only one. Each folder offers **Create shelf** to the admins: the "Add shelf" modal with that folder and its name filled in; the page reloads after it, and the books of the new shelf leave it.
- A shelf that does not exist (or was deleted) shows a "Shelf not found" page with a way back.
- The page listens to the Mercure topic of its shelf, or of "Not in shelves", and reloads on `book:*` updates.
- Books cannot be moved between shelves from the UI: membership follows the path (§4.3).

### 4.7 Refreshing the metadata (`books:metadata:refresh`)

`php bin/console books:metadata:refresh [--book=ID] [--dry-run]` reads the metadata and the cover of every registered book (all libraries, by id) from its file again, as "Recreate" does. With `--book` it reads only that book; an unknown id is an error.

- For each book that changes it prints a `Field / Before / After` table (values cut at 70 characters). The fields are those of `BookMetadataUpdater::FIELDS`; the cover shows as `entry (crc)`.
- `--dry-run` writes nothing: no database change, no thumbnail removed, no Mercure update.
- Without it, the changes are flushed in batches of 50, each batch followed by a `book:recreate` update per changed book (§4.4). Thumbnails are removed only for the books whose cover entry or CRC changed, while "Recreate" always removes them.
- A file that cannot be read (missing, outside the library, not a readable EPUB) does not stop the others. It is listed in an error table at the end, and the command then exits with a failure code. The last line counts the books read, changed, unchanged and in error.

**Deploy use.** The command is not part of `scripts/website-deploy.sh`: run it by hand after the deploy that brings migration `Version20261212160000`:

1. `php bin/console books:metadata:refresh --dry-run --env=prod`: the check on the real production data, without copying them to dev;
2. `php bin/console books:metadata:refresh --env=prod`.

The first run lists almost every book, because the migration leaves `creators`, `series`, `cover_path` and `cover_version` empty. Every book with a cover shows a cover change, so its thumbnails are removed and generated again on the next view. Measured with the command itself on the dev library (2026-12-12, 846 books, after the migration):

| Field | Books changed | Why |
| :--- | :--- | :--- |
| `cover` | 846 | Cover entry and version stored for the first time; books 853 and 886 get a cover they did not have |
| `creators` | 835 | New column (the other 11 books have no `dc:creator`) |
| `creator` | 66 | 47 stored the illustrator instead of the author; 18 gain a second name the file tags as author (in all of them the illustrator, e.g. "Kumo Kagyu, Noboru Kannatuki": a mistake of the file that no rule can tell, to fix in the file); 1 file changed after its registration. Before the deduplication 17 more books got a repeated name ("Natsume Akatsuki and Kurone Mishima, Kurone Mishima") |
| `identifier` | 85 | 84 become the package's `unique-identifier`, 1 file changed |
| `modified` | 220 | 211 EPUB 2 books get it from their `opf:event="modification"` date, 9 files changed |
| `publication` | 84 | 82 EPUB 2 books whose only date is a modification date lose it (epubjs had stored it as the publication date; the date stays in `modified`), 2 files changed |
| `series` / `series_index` | 40 / 38 | New columns; 2 series have no volume number in the file |
| `title`, `rights`, `publisher`, `language` | 2, 2, 1, 1 | Whitespace collapsed, and the file changed after its registration |

Counted on the output of the real run (the `creator` row against the epubjs values, after the deduplication). It took about 6 s for the 846 books, with no error; a second run changed nothing. Empty strings stored by epubjs become `NULL` without being reported as changes.

Until the command runs, covers keep working: the loader runs the cover rules again whenever it loads a cover, and the thumbnail URLs have no `?v=`. The book detail shows no series and no contributors, and the authors, identifiers and dates are still the ones epubjs stored (dates as converted by the migration).

Since the first run removes the thumbnails of every book with a cover, the library pages are slow on their next view while LiipImagine generates them again, one request per card. `books:covers:warmup` (§4.8) generates them ahead of time.

### 4.8 Generating the cover images ahead of time (`books:covers:warmup`)

`php bin/console books:covers:warmup [--filter=books_thumb|books_cover]… [--book=ID] [--force]` generates the cached cover images of every book whose metadata declare a cover (`book_metadata.cover`, all libraries, by id), so that the library pages do not generate them on their first view. With `--book` it does only that book; an unknown id, or a book without a cover, is an error.

- **Filters**: both by default, `books_thumb` (300×450, the cards) then `books_cover` (600×900, the detail drawer). `--filter` keeps only the ones given, and can be repeated; an unknown name is refused before anything is generated (exit code `2`).
- **Already cached** images are left alone and counted apart. `--force` generates them again.
- Each image goes through LiipImagine's `FilterService::warmUpCache()`, so it is exactly what the first request of the page would have produced: the same loader (§4.5), the same filter, the same file under `public/media/cache/<filter>/<book id>`.
- A cover that cannot be loaded, resized or written (a missing file, bytes that are not one of the four formats) does not stop the others. It is listed in an error table at the end, and the command then exits with a failure code. The last line counts the books, the images generated, those already cached and the errors.
- The entity manager is cleared every 50 books, since the loader loads each book.

**Who can run it.** The command reads the `.epub` files and writes the images in `public/media/cache/<filter>/`, as whoever runs it:

- the library files must be readable: the PHP-FPM user and the members of `condivisi` can (shared folder, `docs/SERVER_SETUP_AND_DEPLOY.md` §4.2);
- the cache folders must be writable. They belong to whoever created them first: PHP-FPM at the first image a page asks for, or a user who ran this command or `liip:imagine:cache:resolve` before (on production they are `davide:www-data 2775`, checked 2026-12-13). Their group is always `www-data`: `scripts/setup-server.sh` (§16) gives the project folder the `www-data` group, setgid and default ACLs with `rwx` for the group. So the PHP-FPM user and every member of `www-data`, the deploy user included, can write in them. Being in `condivisi` does not help here.

PHP-FPM can still remove the images of another user ("Recreate", delete, a refresh that changes a cover): removing a file needs write access to its folder, not to the file. A user that cannot write gets every image listed as an error, and nothing else happens. On production, run one of these:

```bash
# as the deploy user, a member of www-data
php bin/console books:covers:warmup --env=prod
# or as PHP-FPM
sudo -u www-data php bin/console books:covers:warmup --env=prod
```

Measured on dev (2026-12-13, 846 books with a cover): the 816 `books_cover` images missing were generated in about 2.5 minutes, the 846 cached `books_thumb` were skipped, with no error.

### 4.9 Missing files and unreachable libraries

A registered book is a row with the path of a file, and the file can go away: moved, renamed or deleted outside the site, or on a disk that is not mounted. `BookFileLocator` (§5.1) tells the two apart, because the answer to the second is never to delete the book:

| | When | Exception | Answer | `file_status` |
| :--- | :--- | :--- | :--- | :--- |
| Missing file | The library folder is there, the file is not | `BookFileNotFoundException` | `404` | `missing` |
| Library unreachable | The library folder does not exist, cannot be read, or is **empty**: the mount point of a disk that is not mounted is an empty folder | `LibraryUnavailableException` (a subclass) | `503` | `library_unavailable` |

- **Where**: the file routes (§5.1), the cover, "Add book" and "Recreate" (§4.2), and the EPUB editor (§6). The answer is written by `BookProblemTrait`, as a problem body whose `detail` is for the user: the message of a thrown `HttpException` is not shown in production, only the text of its status.
- **Logs**: `BookFileLocator` logs an unreachable library as an error, wherever it is found (the site answers it without failing, so nothing else would). A missing file is not logged.
- **`file_status`** (`available`, `missing` or `library_unavailable`, `Model/BookFileStatus`) is in `GET …/books/{book}` and `GET …/books/{book}/metadata`: one look at the disk for the one book asked. The controller passes it to `BookNormalizer` through the serializer context; the lists do not have it, since they would look at the disk once per book.
- **Reader**: instead of the book, a page says what happened (§5.2).
- **Detail drawer**: a tag next to the title (**File missing** or **Library unavailable**) and a message with **Check again**. Read, Download, Edit EPUB and Recreate are disabled. **Delete** stays: for a file gone for good it is how the book leaves the library. It also deletes every reader's position, bookmarks and notes, so when the library is unreachable the message says not to do it, and the confirmation repeats it.
- **Check files** (admins; the toolbar of All books, of a shelf page and of "Not in shelves"; in the menu of a shelf page on a phone): `GET …/books/file-status` looks for the file of every registered book (`BookRepository::getFilePaths()` reads ids and paths only, then each file is looked up by the same rule as when it is served, so a link that leaves the library counts as missing; no walk of the folder) and answers `{library_available, missing: [ids]}`. A message says how many books have no file (on a shelf page, how many of that shelf and how many in the whole library), and their cards show **File missing** until the page is left or checked again (`useFileCheck`). When the library is unreachable the message says so and no card is marked.

---

## 5. Reader

### 5.1 Serving the file (backend)

`GET /api/libraries/{library}/books/{book}/book.epub` (alias `/epub`) goes through `serveEpub()`:

1. The route first checks that the book belongs to the `{library}` of the URL (`404` otherwise) and uses its stored `url`.
2. `BookFileLocator::locate()` (`Service/BookFileLocator.php`) normalizes the path: it refuses an empty path, a `\`, a NUL byte and any **whole** `.` or `..` segment (`400`), drops empty segments and gives it the form of `Book::$url` (leading `/`). A name that merely contains dots, such as `I see.. Dragon summoning.epub`, is accepted; before, any `..` in the path was refused, so such a file could be neither added nor read.
3. It resolves the real path of `base_path` + path: `404` when it is not an existing file, `400` when it lies outside the library `base_path` (symlinks are resolved, so a link pointing outside is refused). When the file is not there, it also looks at the library folder: gone, unreadable or empty means that the library cannot be reached, `503` (§4.9).
4. Returns a `BinaryFileResponse` (`Content-Disposition: inline`), which answers `HEAD` and `Range` requests with `206 Partial Content`, and exposes `Content-Range`, `Accept-Ranges` and `Content-Length`.

The same locator checks the path of `POST /books` (§4.2) and finds the file for `BookMetadataUpdater` and `BookCoverLoader`. A book file is served only through its book id: no books route serves a library file by its path (the admin-only `GET /epub/{path}` that did, for the metadata once read in the browser, is gone). The file manager (`/files`, §7) is a separate tool that works on any file of the library folder.

### 5.2 Loading the book (frontend)

`BookId.jsx`:

1. Loads in parallel `GET …/books/{id}` (title, saved progress, `file_status`), `GET …/bookmarks` and `GET …/notes`. When `file_status` is not `available` it stops here.
2. Creates a `<foliate-view>` element and builds the book with foliate's `makeBook()` from **`utils/httpRangeReader.js`**:
   - a `HEAD` request reads `Content-Length` (required) and `Content-Type`;
   - it returns a Blob-like object `{name, type, size, slice(start, end)}` whose `slice().arrayBuffer()` reads the bytes with `Range: bytes=…` requests, in aligned **256 KB chunks** kept in a cache of 32 chunks (~8 MB, evicted in insertion order);
   - foliate's zip loader (vendored zip.js, `BlobReader`) reads the central directory from the end of the file and inflates single entries on demand, so only the parts of the EPUB that are displayed are downloaded.
3. `view.open(book)`, reads the TOC, applies layout and styles, goes to the saved CFI (or the start), draws bookmarks and notes, hides the spinner. foliate only logs a section it cannot load: when the wanted one is damaged, the reader opens the next one that can be displayed. When the server stops answering while the saved position is looked for, the book does not open: a section not received looks like one without the text (§5.9), and the book would open near the position and save that place over it.
4. On unmount or book change: `view.close()` and removal of the element.

**A book that does not open** shows a page in place of the reader (`components/books/BookOpenError.jsx`) with what happened and **Back to the library**:

| Case | Recognised by |
| :--- | :--- |
| The file is missing | `file_status`, or a `404` of the file |
| The library cannot be reached (**Try again**) | `file_status`, or a `503` of the file |
| Book not found | `404` of `GET …/books/{id}` |
| This book cannot be opened | An error of foliate (not a zip, no package document), or no page that can be displayed |
| The book could not be loaded (**Try again**) | Any other failed request (`FileRequestError` of the range reader has the HTTP status) |

Nothing is saved for such a book: a position is only saved once foliate has reported it (§5.7).

foliate chooses its renderer: `foliate-fxl` for fixed-layout (`pre-paginated`) books, `foliate-paginator` otherwise. Layout attributes and theme CSS apply only to the paginator. Search (`view.search`), CFIs (`view.getCFI`, `goTo`), progress (`relocate` events) and the overlayer (highlights, search outlines) come from foliate; links inside the book are followed by foliate itself (internal → `goTo`, external → new tab). Not used: text-to-speech, footnote pop-ups, dictionary, history (back/forward), media overlays.

### 5.3 Layout and settings

The gear button opens the settings drawer. Values are stored in **localStorage** (un-namespaced keys, see `components/books/BookConstants.js`), so they are per browser, not per user or per book. `BookLayout` is the only writer: `SETTING_DEFAULTS` (in `BookConstants.js`) gives every setting its default and its type, values are stored as plain strings (`true`/`false`, numbers, font and layout keys) and parsed back to that type on load (`loadSettings()` and `parseSetting()` of `components/books/bookSettings.js`), so the rest of the app only sees booleans, numbers and strings, identical on the first visit and after a reload. A missing or invalid stored value falls back to the default; a cleared number input is ignored. The EPUB editor's previews read the settings with the same functions (§6.7), never the keys themselves.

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

- Footer: the page turns at the two ends, `{current} of {total} · {percentage}`, the slider, the current chapter. Under 768 px the slider has a row of its own above the rest, and the chapter is hidden. Header: contents button, book title, settings button. No fullscreen, no button back to the library.
- **Page numbers** are foliate locations: 1 location = 1500 bytes of the sections in the reading order, whatever the font and the window. The number shown is the one of the start of the screen, so with large screens some numbers never show, and with small ones several screens share a number. The percentage is where the screen ends (100% on the last one).
- **Slider** (`displays/BookSlider.jsx`): follows the page turns; while it is dragged a tooltip shows the percentage, and the book jumps when it is released. During a drag the book ignores the pointer, since its iframe would keep the mouse events for itself.
- **Go to page**: a click on the page number opens a small popover with a number field (Enter or **Go**). The jump (`utils/bookPages.js`) does not use foliate's `goToFraction()`, which can land a screen or more away: it chooses the screen once the section is laid out and the number of its screens is known, so the page shown is the one typed whenever a screen starts in that page, else the screen that contains its start (a lower number). In the continuous scroll the end of a section cannot reach the top of the window, so its last pages show a lower number. After the jump the paginated layouts keep to the text of the screen, so another font size or window does not move it away (a screen with nothing on it is kept by its place in the section).
- **Back to page N** (`displays/BookJumpBack.jsx`): after a jump with the slider or to a page, a small button above the footer returns to the exact position left (its CFI), since the new one is saved by itself. After several jumps it is still the page the first one left. It goes away once used, dismissed, or after three page turns.
- **Right-to-left books** (`page-progression-direction="rtl"`): the next page is on the left, so the left button, the ← key and a swipe to the right go forward, and the slider goes from right to left.
- Keyboard: ← / → turn pages (also with the focus on the slider), Esc cancels paragraph-pick mode and clears the selection (ignored inside inputs).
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
| **Search** | Full-text search over the whole book, results with chapter and highlighted excerpt; a click jumps to the match; foliate outlines the matches in the page. The "Current chapter" option only caps the results at 50 (see §9) |

### 5.6 Bookmarks and notes

**Bookmarks** (`{cfi, label, chapter, fraction, text, prefix, section_href}` → `POST …/bookmarks`, the last three being the anchor of §5.9) are created in three ways:

1. **Current View**: CFI of the current location, label = chapter or `Page N`; the anchor is taken at the first visible character of the page.
2. **Pick Paragraph** mode (a banner asks to tap a paragraph) or **Alt+click** at any time on a `p`, `li`, `h1`–`h6` or `blockquote`: the CFI of the paragraph's first visible character, label = its first 65 characters.
3. **Bookmark Exact Selection** in the selection menu.

Each bookmark is drawn as a red ribbon next to its first character (`utils/bookOverlayer.js`); clicking the ribbon offers **Remove Bookmark**.

**Selection menu**: selecting text (mouse or touch) shows a floating toolbar with five colour swatches (yellow, green, blue, pink, orange: one tap creates a highlight without comment), **Add Note** (opens the note modal), **Bookmark Exact Selection**, **Copy**, **Translate** (Google Translate to Italian in a new tab) and close.

**Notes** (`{cfi, text, note, color, chapter, prefix, suffix, section_href}` → `POST …/notes`; the Notes tab lists them in reading order, by CFI) are drawn with foliate's `Overlayer.highlight` in their colour. Clicking a highlight opens the note modal: quoted text, colour, comment, **Save** (`PUT …/notes/{id}` with `{note, color}`; an empty comment clears it) and **Delete**. Annotations are drawn once they have been checked against the book (§5.9), then again when a section gets its overlayer (the view's `create-overlay` event) and after every section load.

On the backend every bookmark and note belongs to one user: the list routes return only the current user's rows, and edit/delete refuse rows of another user or another book (`403`).

### 5.7 Progress

Every foliate `relocate` event updates the chapter, the location (`current/total`), the CFI and the anchor of the first visible character (§5.9). Once loading is over, each change is saved (only a location that foliate reported for the open book, never the one read from the server: a book that did not open leaves the saved position, its anchor and `last_read` as they are) **800 ms** later with `PUT …/books/{id}/position` `{position: CFI, current, total, fraction, update, text, prefix, section_href}`; pending changes are also flushed on unmount and on `pagehide` (a `fetch` with `keepalive`). The backend creates the user's `BookProgress` when missing and moves `last_read` (which orders "All books") only when `update` is true. The position is read once when the book opens (§5.9: if its text moved the reader goes where the text is now, and if it is gone, or the CFI no longer resolves, to the saved fraction); there is no live sync between devices. "Mark read" and "Mark unread" clear the position and its anchor.

### 5.8 Images

Clicking an image (`<img>` or SVG `<image>`) opens it in antd's image preview with two extra actions: copy to the clipboard (converted to PNG when needed) and download (named after the `alt` text).


### 5.9 Anchors: finding bookmarks, notes and the position again

A CFI is a path of element indexes. When the book is edited before a bookmark, a note or the saved position, or its sections are reordered, the same CFI points to other text, and foliate never reports it: a CFI whose nodes are gone lands on the nearest one. So each of them also keeps a quote of its text, like a W3C Web Annotation `TextQuoteSelector`, and the href of its section (`TextAnchorTrait`):

| | Exact text | Context |
| :--- | :--- | :--- |
| Note | `text`, the highlighted text | `prefix` and `suffix`, 32 characters on each side |
| Bookmark | `text`, up to 64 characters from the bookmarked point | `prefix`, 32 characters before |
| Position | `text`, up to 64 characters from the first visible character | `prefix`, 32 characters before |

When the book opens, `utils/textAnchor.js` checks each one against the documents of the book (each section parsed at most once):

1. If the CFI still points to its text (the whole highlight for a note, the start of the following text for a point), nothing changes.
2. Otherwise the text is searched in its section (by `section_href`, which survives a reordering of the spine), then in the other sections. Among several occurrences, the best match of prefix and suffix wins, then the one nearest to where the old CFI landed.
3. Found: the reader saves the new CFI and anchor (`PUT …/notes/{id}`, `PUT …/bookmarks/{id}`), and goes to it for the position. Not found: the bookmark or note is shown in its list with **Text not found** and is not drawn (jumping to it opens its section); the position falls back to the saved fraction.

Text is compared without any whitespace and in Unicode NFC, so reformatting the XHTML (line breaks, indentation, non-breaking spaces) changes nothing; a change to the words themselves makes the anchor lost.

Rows saved before anchors existed get theirs the first time they are found in place. Bookmarks without text but with a `«…»` label (Pick Paragraph, selection) are searched by the text of their label. Measured with a test harness on a real book (2026-12-12): unchanged book, paragraphs inserted before, whitespace reformatted, spine reordered and text rewritten all gave the expected result, in a few milliseconds; on a second book with a 459,000-character section, a point anchor takes under 1 ms. There is no JavaScript test runner in the project: these checks are not part of the suite.

---

## 6. EPUB Editor

Admins (`ROLE_ADMIN_BOOKS`) edit the files inside a registered book, like Sigil: the `.epub` is extracted into a **working copy** on the server, the editor reads and writes the files of that copy, and **Save** rebuilds the `.epub` from it. The design and the steps still to come are in `plans/EPUB_EDITOR_PLAN.md` (a local file, not committed).

### 6.1 Working copy and session

- **Folder**: `var/share/{env}/books-editor/{bookId}/content/` (`%kernel.share_dir%`, `EpubWorkspace`). It is outside the library, so Samba, Plex and "find new" never see it, and deploys keep it (`website-deploy.sh` clears `var/cache` only).
- **Session**: one `BookEditSession` row per open book (§3). The folder is the copy; the row says who opened it, the fingerprint of the `.epub` when it was extracted or last saved, the entries, the removed names, and `dirty`.
- **Entries**: the files of the working copy as they are **now**, in zip order. Every path asked from outside is looked up in this list (§6.2). Each entry has the sha1 and size of its content at the last save (or the extraction), its baseline. A file renamed or moved since keeps its name at the last save in `original`; a file added since has no baseline (sha1 `""`, size `-1`). The names of the last save whose file was deleted since (not renamed) are in `removed`, even when another file took the name: the `.epub` still has the deleted one. A **change** is then a file whose content differs from its baseline or that was added, a renamed file, or a removed name: the state's `modified_count`, Save, Close and the dirty flag all count them (`EpubWorkingCopy::getChangeCount()`, `hasChanges()`). A file renamed back to its original name, or added under a new name and deleted again, is no change. The list changes only under the lock: at the opening, in the file operations (§6.10) and at a Save.
- **Lock**: every operation that changes something (open, state, write, the changes of the tools and the file operations, save, discard, close) takes a `symfony/lock` lock `books_editor_{id}`. A lock cannot span the requests of a whole session, so the row is the session.
- **Open** (`POST …/editor`, `BookEditor::open()`): an existing session is taken up again. A row without its folder, or a folder without its row, is set right: the folder is extracted again from the file. Before extracting:
  - a book whose `META-INF/encryption.xml` lists an algorithm other than font obfuscation (IDPF `http://www.idpf.org/2008/embedding`, Adobe `http://ns.adobe.com/pdf/enc#RC`) is **DRM** and is refused (`422`);
  - the extraction (`EpubWorkspace::extract()`) refuses unsafe entry names (not UTF-8, absolute, `.`/`..`/empty segments, backslash, NUL, a drive letter), the same name twice, a name used both as a file and as a folder, zip-encrypted entries, more than 10,000 entries or more than 1 GB once extracted, and stops an entry that is larger than its zip header says. It writes into `content.extracting/` and renames it to `content/` only when everything went well.
  - Names that are not UTF-8 and lack the zip's UTF-8 flag are read by libzip as CP437 and arrive in UTF-8.
- **State** (`GET …/editor`): the files of the copy in Sigil's virtual groups (`EpubTreeBuilder`): Text (in spine order, then the text files outside the spine), Styles, Images, Fonts, Audio, Video, the package document and the NCX apart, Misc (`mimetype`, `META-INF/*`, anything else). Each file has its media type (from the manifest, else from its extension), size, manifest id, spine index and `linear`, and three flags:
  - `text`: it opens in the code editor (`.xhtml`, `.html`, `.css`, `.opf`, `.ncx`, `.xml`, `.svg`, `.js`, `.txt`, `.smil`, or a text media type; never `mimetype`);
  - `modified`: it differs from the last save in any way: its content (its sha1 differs from its baseline), added, or renamed;
  - `obfuscated`: a font listed in `encryption.xml`.

  And `added`, `original` (its name at the last save when renamed or moved), `nav` (the navigation document of an EPUB 3), `cover` (the cover image: `cover-image`, or EPUB 2's `<meta name="cover">`). The size is the file's as it is now.

  Files the manifest does not list are in Misc with `in_manifest: false`. The state also tells:
  - `source_changed`: the `.epub` no longer has the session's size or mtime, for example after it was replaced through the file manager (a Save compares its sha1 too; hashing the whole book at every state would cost too much on the Raspberry Pi);
  - `package_error`: `container.xml` or the package document no longer parses;
  - `without_anchor`: the bookmarks, notes and saved positions of every user that have no text anchor (§5.9);
  - `removed`: the names of the last save deleted since;
  - `default_folders`: where a new file of each group goes (§6.10).

  A session marked `dirty` with no change left (contents written back, files renamed back, added files deleted again) is set clean again, and `book:recreate` is published so the library cards lose their sign.

### 6.2 Reading and writing files

- **Paths**: every `{path}` is looked up in the session's list of entries, never joined to a folder. The lookup tries the exact name, then the same name in Unicode NFC (an href written on another system), then a single entry with the same name in another letter case. A path the book does not have is `404`, so nothing outside the copy can be read or written. The route decodes the URL, so an href like `Chapter%20%C3%BC.xhtml` resolves too.
- **Read** (`GET …/editor/files/{path}`): the content as it is, in a plain `Response` (not a `BinaryFileResponse`: in production that goes through `X-Accel-Redirect` and Caddy, which may not keep these headers). The response carries:
  - the media type;
  - `Content-Security-Policy: default-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'none'; object-src 'none'; form-action 'none'`, kept even when the URL is opened by hand (on dev the Symfony profiler adds a nonce and `'unsafe-inline'` to `script-src` for its toolbar);
  - `X-Content-Type-Options: nosniff`;
  - `Cache-Control: no-cache` and the sha1 of the content as `ETag` (`304` while it is unchanged). Caddy's compression turns the ETag into `"<sha1>-zstd"` (or `-gzip`, `-br`) and the browser sends that back: the server and the editor compare the sha1 alone.
  - Files larger than 64 MB are refused (`422`): they are served whole from memory.
- **Write** (`PUT …/editor/files/{path}`, `{content}` in `EditorFileInput`, the ETag the file was loaded with in `If-Match`):
  - Without `If-Match` the answer is `428`. When the file changed since, for example saved from another tab, it is `409` with `reason: etag_mismatch`.
  - Only text files (`422` otherwise), at most 8 MB.
  - The file is written to a temporary file and renamed over the old one. The answer is the new ETag.
  - The session becomes `dirty` with one `UPDATE` of the flag and the time only, so two files saved at the same moment never overwrite each other's state. The first change also publishes `book:recreate`, so the library cards show "unsaved changes" (§6.5).

### 6.3 Save

`POST …/editor/save` (`{overwrite}` in `EditorSaveInput`, default false), `BookEditor::save()`, under the lock:

1. **File changed on disk**: if the `.epub` no longer has the session's fingerprint (size, mtime, sha1), the answer is `409` with `reason: source_changed`, unless `overwrite` is true. With no change in the copy (§6.1) and the `.epub` as it was, nothing is written: the answer has `saved: false` and the warning "Nothing to save".
2. **Package**: `container.xml` and the package document of the copy must still parse, else `422` and nothing is written.
3. **Rebuild** (`EpubPacker`): a new zip next to the book, named `.<name>.epub.editor-tmp` (not `.epub`, so "find new" ignores it).
   - Its first entry is `mimetype`, stored, without extra field, holding exactly `application/epub+zip` (whatever the copy holds). Then come `META-INF/container.xml` and every other entry in the order of the entries: a renamed file at its old place under its new name, the added files after the ones the book had, the deleted ones gone.
   - JPEG, PNG, GIF, WebP, WOFF and WOFF2 files are stored as they are; everything else is deflated.
   - The new file is checked before it replaces anything: the raw local header of its first entry, libzip's consistency check (`CHECKCONS`), and its entry names.
   - An unchanged copy gives back the same entries, in the same order, with the same bytes.
4. **Replace**: the first Save of a session first **copies** the book to `<name>.epub.bak`, the book as it was before the session. Then one atomic `rename()` puts the new file in place, in mode `0664` (the shared folder's setgid and default ACLs give it its group).
   - Later Saves of the same session keep that `.bak`. A new session (after Discard or Close) replaces it at its first Save.
   - A Save with `overwrite` over a file replaced on disk also copies that file to `.bak` first: it would be lost otherwise.
   - The `.bak` is a copy: an existing `.bak` that another user owns (made by hand, copied over Samba) gets the new content but keeps its owner and mode, since only its owner may change them. A new `.bak` and the new `.epub` belong to `www-data`, with the folder's group (setgid) and mode `0664`.
   - The `.bak` is visible in the file manager and over Samba: renaming it back restores the book.
5. **After**: the session gets the new fingerprint and entries (the snapshot: no original names, the current sha1 and size), no removed names, and is clean, saved first so that nothing that fails later makes the next Save see a changed file. Then:
   - the anchors of the bookmarks, notes and saved positions of every user whose `section_href` names a renamed or moved file name its new path (§6.10): only now, so that a Discard leaves them as they were;
   - the metadata and the cover are read again from the new file, as "Recreate" does (§4.2); the thumbnails are dropped when the cover changed;
   - `book:recreate` is published.

   Any error there (anchors, metadata, cover, database) comes back in `warnings`, and a hub error is only logged. Neither undoes the Save.

Saving changes text before the CFIs of the progress, bookmarks and notes of every user. The reader finds the ones that have a text anchor again (§5.9); `without_anchor` counts the others.

### 6.4 Discard, Close, and deleting the book

- **Discard** (`DELETE …/editor`): removes the working copy and the session. The `.epub` and its `.bak` stay as they are. A session that had changes publishes `book:recreate`, so the "unsaved changes" sign goes away.
- **Close** (`POST …/editor/close`): removes the session only when it has no change (§6.1: no file changed, added, renamed or deleted, whatever the `dirty` flag says), so working copies do not pile up on the Raspberry Pi's disk. A session with changes stays until it is saved or discarded. The answer is `{closed}`.
- **Deleting the book** (`DELETE /books/{book}`): its session row goes with it (cascade), and the controller removes the working copy.

### 6.5 "Unsaved changes" in the library

`BookNormalizer` adds `edit_dirty` to every book serialized in the `book:list` group: whether the book has a session with changes not saved into its file. It reads the ids of those books once per request (`BookEditSessionRepository::findDirtyBookIds()`), so a list of hundreds of books costs one query. The writes, file operations, Saves, Discards and states that change the flag publish `book:recreate`, and the open library pages reload the card.

### 6.6 The editor page

`/books/:bookId/edit` (`pages/BookEdit.jsx`, books admins only: other users get a 403 page). It opens from **Edit EPUB** in the ⋮ menu of a card, in the header of the book detail drawer, and in the reader's header (a pencil button), all shown to admins only.

- **Opening**: the page opens the editor on the server (§6.1) and shows the first text file of the spine. A book that cannot be opened (DRM, unsafe zip) shows the server's reason.
- **Header**:
  - the title, and a status line: how many changes are not saved into the `.epub` (files changed, added, renamed or deleted), "writing…" while a buffer is being written, and the time of the last Save;
  - **Save** (disabled while there is nothing to save: no changed file, no buffer being written, the `.epub` as it was), **Discard changes**, **Close** (the arrow on the left closes too).

  Banners tell when the `.epub` changed on disk (`source_changed`) and when the package document does not parse (`package_error`: Save would be refused).
- **Book Browser** (`components/editor/BookBrowser.jsx`), on the left in a resizable panel, in a drawer ("Files") on phones and narrow windows. It shows the virtual groups of §6.1 with their counts (Misc collapsed), the file names (the full path in the tooltip), and the signs: changed (orange dot), `new`, `renamed` (the old name in its tooltip), the cover (picture icon), obfuscated font (lock), not in the manifest (warning), `non-linear`. A click opens the file in a tab. Its toolbar, its menu per file and the drag and drop of the spine are the file operations (§6.10); the files deleted since the last save are listed under the tree. In its **Select** mode, **Merge…** merges the pages checked (§6.18).
- **Tabs**: one per open file, closable; a closed tab writes its buffer first. The label shows a spinner while the buffer is being written, an orange dot for a file changed since it was opened or saved, a red dot after a conflict or a failed write.
  - **Text files** (`TextFileEditor.jsx`) open in the shared CoreBundle `CodeEditor` (CodeMirror 6, also used by the file manager):
    - the grammar comes from the extension: `.xhtml`/`.html` with the HTML grammar (edited as text, never parsed as HTML), `.opf`/`.ncx`/`.svg`/`.smil`/`.xml` with XML, `.css` with CSS;
    - the theme follows the site's, long lines wrap, search (Ctrl+F) takes regular expressions, and the undo history is per tab;
    - the buffer is written into the working copy 1 s after the typing stops, on Ctrl+S, before Save and Close, and when its tab closes. One write is in flight at a time, each sending the ETag the previous one returned, so the editor never conflicts with itself;
    - a `409` stops the writes of that file until **Reload** (take the server's version, dropping this tab's changes) or **Overwrite** (write this tab's version over it);
    - a file whose bytes are not UTF-8 opens read-only;
    - Windows line breaks (`\r\n`) and a byte order mark are kept: CodeMirror works with `\n`, each write puts them back.
  - **Other files** (`MediaFileView.jsx`): an image on a checkerboard (a click opens it full screen), audio and video with their player, and for every file its path, media type, size, manifest id and the obfuscation note.
- **Save** writes the pending buffers, reads the state again, and asks for a confirmation. The confirmation tells how many files change and that the `.bak` is written (first Save of the session). It also warns when readers have bookmarks, notes or positions without a text anchor (`without_anchor`). A `409` `source_changed` asks whether to overwrite the file. The server's warnings (metadata not read again) show as toasts.
- **Discard changes** asks for a confirmation, removes the working copy (§6.4) and leaves the page.
- **Close** writes the pending buffers and leaves the page. When changes are left to save, a message says so, and the session stays: the card shows "Unsaved changes" (§6.5) until a Save or a Discard.
- **Leaving otherwise**: while a buffer is not written yet, the browser asks before closing or reloading the tab. Whichever way the page is left (browser Back, a link, closing the tab), it asks the server to close the session (`navigator.sendBeacon` when the tab goes away, after writing the pending buffers when the page is left inside the site). The server removes it only if nothing is left to save (§6.4), so clean working copies do not stay behind.

The library cards of a book open in the editor with changes to save show an **Unsaved changes** sign at the top left of the cover (`edit_dirty`, §6.5). Back in the library, the card updates through Mercure.

### 6.7 Preview

- **The page** (`components/editor/PreviewPane.jsx`), like Sigil's Preview: on the right of the editor, in a resizable panel (**Preview** hides or shows it; on phones it opens as a panel at the bottom). It shows the last XHTML, HTML or SVG file shown in a tab, so editing a style sheet keeps its page in view.
  - An iframe loads `GET …/editor/preview/{path}`: the same as `/files/{path}` (§6.2), except that a font listed in `encryption.xml` comes **de-obfuscated** (`EpubFontObfuscation`, the algorithms of foliate and Sigil: IDPF with the SHA-1 of the unique identifier without white space over the first 1040 bytes, Adobe with the UUID of the first identifier ending with one over 1024 bytes). On disk the font stays obfuscated.
  - The route is a path prefix, so the page's relative URLs (style sheets, images, fonts) resolve to it too.
  - XHTML is served as `application/xhtml+xml`: a page that is not well-formed shows the browser's XML error, with its line and column.
  - The iframe is sandboxed without scripts (`sandbox="allow-same-origin"`, so the editor can still read its scroll position), and the route's CSP forbids scripts and plugins anyway.
  - It reloads after each write into the working copy, keeping its scroll position. `Cache-Control: no-cache` and the ETags make the browser ask again for the page and its style sheets, answered `304` while unchanged.
  - Browser extensions that restyle pages (dark mode) also restyle the preview (an info icon says so).
  - **Reader theme** (a switch in its header, off by default): the page as the reader shows it. After each load, the reader's style sheet (§5.3, `buildBookThemeCss()`: the site's light or dark colours, then this browser's reader settings: font, size, line spacing, justification, the "Force" options) is added to the page's document as the reader adds it to each section (`injectStylesheetToDoc()`), and the iframe takes the reader's background. The settings are read with `loadSettings()` (§5.3) and again when the reader changes them in another tab (the `storage` event). The layout settings (columns, width, gap) belong to foliate's paginator and do not apply to one page. A page without `<head>` (an SVG image) gets no theme. Switching it off loads the page again, without it.
  - **Sync** (a switch in its header, on by default), like Sigil's: the preview follows the cursor of the page's tab, and a click in the preview moves the cursor.
    - Elements are matched by their **position in document order** (`components/editor/elementIndex.js`): the n-th start tag of the text (the `OpenTag` and `SelfClosingTag` nodes of CodeMirror's syntax tree: comments, processing instructions and the content of `<style>` and `<script>` hold none) is the n-th element of the page in the iframe (`getElementsByTagName("*")`, without the reader theme's `<style>`). A path of child indexes, as Sigil uses, would not do: the HTML grammar of the editor reads `<a id="x"/>` and `<div/>` as start tags that stay open (HTML ignores the slash of an element that is not void), so the elements after them end up inside them in the syntax tree, while the XML parser of the preview closes them at once. Each match also compares the tag names (in any letter case: a page served as HTML has them in upper case), so a count shifted by a CDATA section (text for the HTML grammar, tags included) moves nothing. After a self-closed `<script/>`, `<style/>` or `<textarea/>`, the HTML grammar reads the rest of the page as their text: the elements after it are not counted, so the sync stops there (and the spell check, §6.15, sees no text after it).
    - **Editor → preview**: 0.25 s after the cursor stops in the tab of the previewed page on another element (the last start tag at or before the cursor), the preview scrolls that element to its middle when it is out of view, and outlines it for a moment. After a reload (each write), the page goes back to its scroll position, then to that element if the position does not show it. An element that is not drawn (in `<head>`, hidden) is replaced by its nearest drawn ancestor.
    - **Preview → editor**: the page adds a click listener to the iframe's document (the sandbox runs no script of the book; the listener is the editor's). A click shows the page's tab and puts the cursor on the start tag of the element clicked (a tab still loading gets it once its editor is there). Links still work: a page reached by a link inside the preview is not synced, since the cursor of a tab only speaks about its own page.
    - Nothing is synced while the page is not well-formed (the iframe shows the browser's XML error) or not parsed that far in time (0.1 s). Only the page preview syncs, not the whole book. Safari is not tested: WebKit is reported to block events in a sandboxed same-origin iframe (bug 218086).
  - The two switches are remembered by the browser (localStorage `books.editor.previewReaderTheme`, `books.editor.previewSync`; `components/editor/editorPrefs.js`).
- **The whole book** (`components/editor/BookPreviewDrawer.jsx`, **Book preview**): the book in foliate, as the reader shows it, in a drawer on the right, with page buttons, the arrow keys, and the chapter, section and percentage at the bottom.
  - Its loader reads the files as they are (`/files/{path}`): foliate reads `encryption.xml` and de-obfuscates the fonts itself, so it must not get them de-obfuscated twice.
  - **Reader theme**: the same switch as the page preview's, in its header. On, the book gets the reader's style sheet as in the reader: foliate's `renderer.setStyles()`, and the `<style>` added to each section once loaded. Switching it, or a change of the reader settings in another tab, builds the preview again at the section shown.
  - It is built again at each opening (pending writes first), at the section of the page shown in the preview: after an edit a CFI points elsewhere, a section does not.
  - As in the reader, foliate shows each section in an iframe that allows scripts: a book's own scripts run here, unlike in the page preview.

### 6.8 Tools built on the editor

The tools of the following sections (well-formedness and Mend, file operations, find and replace, metadata and table of contents, EPUBCheck, reports, the backup, split and merge) share these pieces, so each one adds files of its own rather than growing the editor's:

- **Server**:
  - one controller per tool, extending `AbstractBookEditorController` (the library check and the mapping of the editor's exceptions to HTTP answers, `handle()`: a JSON body `{title, status, detail}` with the exception's message, the book's file named there by its file name only (`EpubArchive` gives its absolute path, for the logs of the library scan and the reader), answered by the controller because Symfony's error page replaces the message by the status text without debug, so in production), under the same `/api/libraries/{library}/books/{book}/editor` prefix with a route name prefix of its own (attributes are not inherited: each controller repeats them);
  - `BookEditor::change($book, $operation, $change)`: a change made on the server over several files, under the book's lock. `$change` gets the working copy and its package, and writes through `EpubWorkingCopy::write()`. The answer is `{result, changed: [{path, etag}], added, renamed: [{from, to}], deleted, state}`: what `$change` returned, the files it wrote with their new ETag (under their new name when renamed), the files it added, renamed and deleted (§6.10), and the state. A change of the list of entries is stored into the session, even when `$change` throws. When something was written or the list changed, the session is dirty and the library pages are told once, as for a write (§6.2);
  - `BookEditor::inspect($book, $read)`: reads the working copy without changing it (the problems of the whole book, the matches of a search), without the lock, as a read;
  - `EpubText`: the text of a file as the editor page shows it (`\n` line breaks, no byte order mark), and `encode()` to write it back with the file's byte order mark and line breaks. Bytes that are not UTF-8 have no text: a tool leaves such a file as it is, as the page shows it read-only;
  - `EpubTreeBuilder::isTextEntry()`: the files a tool may rewrite (text files, never `mimetype`);
  - `EpubXmlFile`: an XML file (package document, NCX, nav) loaded with DOM to be changed, with XPath prefixes for its namespaces. DOM rewrites a whole file (quotes, `<a />`, character references), so `save()` writes only when the document really changed, keeps the file's own lines wherever DOM's say the same in another form (`OriginalLines`, as Mend does, §6.9: a Sigil package document keeps its `<item ... />` lines around a new item), and puts back the file's own XML declaration, byte order mark, line breaks and final line break. The bytes are UTF-8 whatever the declaration says (`EpubText` checked them): they are parsed as UTF-8, and a declaration naming another encoding (`ISO-8859-1`, `us-ascii`) is written with `utf-8`, so the file reads back as it was written. The lines are kept only when the text reads back as the very same document. A file that is not UTF-8 or not well-formed is refused (`EditorException`). An XHTML page with named entities (`&nbsp;`) does not load without its DTD: changes to pages are better made on the text, attribute by attribute;
  - `EpubPackage::relativeHref($fromDir, $toPath)`: the href from one file to another as books write them (relative, each segment URL-encoded), the inverse of `resolveHref()`. When its first segment has a colon, `./` goes first (`./ch:1.xhtml`): readers would take `ch:` for a URL scheme.
  - `EpubReferences::plan()`: the byte edits of references for any change of where they point (the rename's, the split's and the merge's, §6.10 and §6.18).
- **Page** (`pages/BookEdit.jsx`):
  - the tools read `EditorContext` (`useEditor()`): the state, `flushAll()`, `runChange()`, `openAt()`, `openPanel()`, the tab shown (`activePath`) and `getView(path)`, the CodeMirror view of an open text file (null while its tab is closed or loading): its cursor and its text, for the tools that work at the cursor;
  - `runChange(request)` writes the pending tabs first, so the server works on what the user sees, then sends the request. The tabs of renamed files then follow them (a new tab under the new path), those of deleted files close without writing anything (`drop()` first), the open tabs of the changed files reload (`reload()` of their buffer), and the state and the preview are refreshed. When the request fails, the server may have written some files before it stopped (a disk error halfway through Mend), and the error does not say which: every open tab with nothing pending reloads, a tab typed in meanwhile is written at once (with its ETag: where the server changed the file, the conflict banner shows), and the state and the preview are refreshed. A `reload()` that finds the file as the tab has it (same ETag, nothing typed) changes nothing, so the tabs of files the server did not touch keep their cursor and undo history;
  - `openAt(path, {line, column})` opens a file and puts the cursor there. Lines and columns count from 1, the column in characters of the line as the editor shows it (a tool that gets byte offsets converts them);
  - a tool opens from the **Tools** menu of the header, and shows its results either in the panel under the tabs (`panels`, one at a time, closable; a drawer from the bottom on phones) or in a drawer of its own;
  - `ProblemList` (`components/editor/ProblemList.jsx`) lists problems (severity, file, line, message): a click opens the file at that line;
  - the tools call their routes through `api.editor().request(bookId, method, path, data)`.

### 6.9 Well-formedness and Mend

- **While typing** (`components/editor/xmlLint.js`): the XHTML files (`.xhtml`, `.html`, `.htm`) and the other XML-based files (`.opf`, `.ncx`, `.svg`, `.smil`, `.xml`) get a CodeMirror linter. 0.5 s after the typing stops, the browser's own XML parser (`DOMParser`, `application/xhtml+xml` for XHTML, `application/xml` otherwise) reads the text, and its error is underlined at its line and column, with a marker in the gutter. Nothing goes to the server. The browsers word the error differently: Chrome and Safari write "error on line 3 at column 7: …" (where the parser stopped), Firefox "Line Number 3, Column 7" (at the start of the markup); anything else goes on line 1.
- **On the server** (`XmlWellFormednessChecker`; `GET …/editor/problems`, `BookWellFormedness::problems()` through `BookEditor::inspect()`): every XML-based text file of the working copy, in spine order, then zip order.
  - The text is `EpubText`'s, parsed as UTF-8 whatever the XML declaration says (`Dom\XMLDocument`, `LIBXML_NONET`). No DTD and no external entity is ever loaded: no `LIBXML_DTDLOAD` or `LIBXML_NOENT`, and an entity loader that loads nothing while the check runs.
  - Not well-formed: libxml's first fatal error (the next ones follow from it, and the browsers show the first one too) and its other errors, mostly namespaces (`epub:type` without `xmlns:epub`), which the readers' XML parsers refuse as well. Its warnings are listed, but leave the file well-formed.
  - **Named entities**: XML knows only `&amp;` `&lt;` `&gt;` `&quot;` `&apos;`. A file whose DOCTYPE has an XHTML public identifier (EPUB 2's `-//W3C//DTD XHTML 1.1//EN`, XHTML 1.0, XHTML plus MathML) may use XHTML's (`&nbsp;`, `&mdash;`…): the browsers know them for those DOCTYPEs, and since the DTD is not read XML cannot tell they are undeclared (libxml only reports them). Any other name is an error there. Anywhere else (EPUB 3's `<!DOCTYPE html>` or `about:legacy-compat`, the NCX's or SVG's DOCTYPE, no DOCTYPE) every named entity but the five is an error, as in a browser.
  - **Lines and columns** are the editor's: from 1, the column in UTF-16 units of the line, as CodeMirror counts. libxml counts lines on that text (a byte order mark is not a column, `\r\n` is one line break) and columns in characters, at the place where it stopped (after the faulty markup); the column is converted, which matters after a character outside the BMP (an emoji, a rare CJK ideograph: one character, two units). The tests check accented, CJK and astral characters, a byte order mark on line 1 and a CRLF file.
  - A file that is not UTF-8, or larger than 8 MB, is not checked: it is listed in `skipped`.
  - A few checks of the package document fall out of its parse: a manifest item whose file the book does not have (remote resources aside), a spine `itemref` or the spine's `toc` naming no manifest item. They are at the line of the element, without a column.

  The answer: `{problems: [{path, line, column, severity, message, source}], checked, not_well_formed: [{path, etag, mendable}], skipped: [{path, reason}]}`. `source` is `XML` or `package`; `etag` is the sha1 of the file that was checked; `mendable` says it is XHTML.
- **Problems panel** (`components/editor/ProblemsPanel.jsx`, the `problems` panel, **Tools → Check well-formedness**): it writes the pending tabs, asks the server, and lists the problems in a `ProblemList` (a click opens the file at the line). It has **Check again**, how many files are not well-formed or not checked (the reasons in a tooltip), and **Mend N file(s)…** for the XHTML files that are not well-formed.
- **Save**: after the pending writes the page asks for the problems too. When files are not well-formed, the confirmation says how many and names the first three, with **Show the problems** (the panel opens with that result, nothing is saved) next to **Save anyway**. As in Sigil, a Save is never refused for it, and a check that fails warns of nothing.
- **Mend** (`XhtmlMender`), like Sigil's, repairs an XHTML file that is not well-formed: it reads it as a browser reads HTML (PHP 8.5's HTML5 parser, `Dom\HTMLDocument::createFromString()`, as Sigil uses Gumbo) and writes the tree back as XML. That closes what is left open, quotes the attributes, escapes a bare `&` or `<`, drops a repeated attribute, adds a missing `<head>` or `<body>` and lower-cases the tag names. Around the parser, so that a book's XHTML comes through:
  - the prolog (XML declaration, DOCTYPE, comments before `<html>`) is kept as it is when it is well-formed XML, a declaration naming another encoding getting `utf-8` (what the editor writes). Otherwise it is rebuilt: a UTF-8 declaration and the DOCTYPE the parser read;
  - before the parse, `<a id="x"/>`, `<div/>`, `<title/>`, `<script src="…"/>` become `<a id="x"></a>`…: HTML ignores the `/` of an element that is not void, so the rest of the page would end up inside it. `<br></br>` (a void element followed by its own end tag) becomes `<br/>`: HTML reads `</br>` as a second `<br>`. A line break right after `<pre>` or `<textarea>` is doubled, since HTML drops one. A CDATA section outside SVG and MathML becomes its escaped text (HTML would make it a comment). This pass is a regular expression: when PCRE's JIT runs out of stack on it (thousands of attributes in one tag), it runs again without JIT, and a file PCRE still stops on is refused with the reason (parsed as it is, an `<a/>` could take the rest of the page in);
  - a processing instruction (`<?dp n="12" folio="3"?>`), which HTML reads as a comment, comes back as it was, when it is one in XML (a `?` before `>`, not the `xml` target). A `<tr>` or a `<col>` written directly in a `<table>`, which HTML puts in a `<tbody>` or a `<colgroup>` of its own, comes out without it when the file has no `<tbody>` (`<colgroup>`) anywhere;
  - the `xmlns` attributes of the XHTML elements are dropped, since the serializer declares the namespace itself, and `xmlns:epub` is added when `epub:type` is used without it. `epub:type`, `xml:lang`, inline SVG (with `xlink:href`, `viewBox`…) and MathML come out as they went in;
  - `<style>` and `<script>` (raw text for HTML) keep their source when it is valid XML text (its escapes, a `/*<![CDATA[*/` wrapper); otherwise it is read as XML would and escaped, `>` left as it is;
  - the white space HTML moves (between `<html>` and `<head>`, after `</body>`) goes back where it was;
  - in the lines Mend writes, void elements are `<br/>`, a no-break space is `&#160;` (it cannot be seen in the editor otherwise), and every other named entity or character reference is its character (`&mdash;` → `—`, `&#233;` → `é`); `&amp;` and `&lt;` stay. `--` in a comment becomes `- -`, and control characters are dropped;
  - **the file's own lines are kept** wherever the mended line says the same in another form, so the result and its diff show the repairs only. Without this, a Calibre or Sigil page would differ on almost every line (`<br class="calibre1" />`, `&nbsp;`). The lines are matched in order with Myers' diff (`LineDiff`, the common start and end first) on a key where these forms are one (`OriginalLines`, also used for every XML file the editor changes on the server, §6.8), each only where the file's own form is well-formed:
    - `" />"` and `"/>"` ending an empty element;
    - `&gt;` and `>` (not after `]]`);
    - a character reference and its character (not the five XML escapes, nor a character XML forbids);
    - an XHTML named entity and its character, under an XHTML DOCTYPE only: under `<!DOCTYPE html>`, `&nbsp;` is the error being repaired and comes out as `&#160;`.

    The file's line is written for every matched pair, Mend's line everywhere else. When the two texts differ by more than 500 inserted or deleted lines, or when the result is not well-formed, Mend's text is used as it is. The 500 bounds the diff only (`LineDiff`: about 8 MB of rows at most, whatever the file's length). Mend itself needs about 22 times the size of the file (the DOM, its serialisation, the lines of both texts): about 180 MB for an 8 MB file, the largest a tool reads, under the `memory_limit` of 4 GB that `scripts/setup-server.sh` sets.

  **Limits**: HTML's rules are applied, not a guess at what was meant. An inline element closed by the wrong end tag (`<p><i>text</p>`) is closed there and opened again around what follows, as a browser shows it. An unknown prefix (`ibooks:…` without its `xmlns:`) or an internal DTD subset is not repaired, and an attribute in camel case that HTML does not know on SVG (it knows `viewBox`, `preserveAspectRatio`…) comes out in lower case. A file with prefixed elements (`<svg:svg>`, `<m:math>`; `epub:` ones aside) is refused with its reason: HTML would read them as unknown elements and lower-case their names (`viewbox`, `lineargradient`), well-formed but broken. The result is checked again, and a file Mend cannot make well-formed is left as it is, with the reason. So is a file nested so deep that the HTML serializer runs out of PHP's stack (tens of thousands of elements): Mend gives its text back as it was, and the reason is the file's own first error. Mend touches XHTML files only, and only those that are not well-formed: a well-formed file stays as it is, byte for byte.
- **Mend's diff** (`components/editor/MendModal.jsx`), from the panel (every XHTML file that is not well-formed) or **Tools → Mend `<file>`…** (the file shown):
  - the pending tabs are written once, then each file's preview is asked when it is first shown: `POST …/editor/mend/preview` `{paths}` (`EditorMendPreviewInput`; none: every XHTML file that is not well-formed) writes nothing and answers `{files: [{path, etag, original, mended}], skipped: [{path, reason}]}`, the texts as the editor shows them;
  - the diff is the unified view of `@codemirror/merge` in a read-only `CodeEditor`: Mend's text, what it removes in red above what it writes in green, the unchanged stretches folded. A box per file leaves it out;
  - **Apply** goes through `runChange()` (tabs written first, the tabs of the mended files reloaded after): `POST …/editor/mend` `{files: [{path, etag}]}` (`EditorMendInput`) mends each file again on the server and writes it through `BookEditor::change()`, only when its sha1 is still the one of the preview (or of the check, for a file not looked at). The others come back in `skipped` ("changed since Mend was previewed"). The byte order mark and `\r\n` line breaks are kept (`EpubText::encode()`). The answer is `change()`'s: `{result: {mended, skipped}, changed, state}`.

### 6.10 File operations

Sigil's file operations, in the Book Browser (`components/editor/BookBrowser.jsx`, the dialogs in `FileOperations.jsx`) and on the server (`BookFileOperations`, `ApiBookEditorFilesController`). Each one is a change of `BookEditor::change()` (§6.8): under the book's lock, the new list of entries stored into the session (§6.1), and the answer tells the page what was written, added, renamed and deleted, so `runChange()` moves or closes the tabs. Everything is checked before anything is changed, and the package document is kept in step: manifest, spine, guide, cover marks. The package document must parse (`422` otherwise).

- **Names** given by the user (`EpubWorkingCopy::checkNewName()`): the rules of the extraction (§6.1, `EpubWorkspace::nameProblem()`, shared), the characters the OCF specification forbids (control characters, C0 and C1 (U+0080 to U+009F), `" * : < > ? \ |`, a name ending with `.`), not `mimetype` nor in `META-INF/`, no entry with the same name by the lookup's rules (exact, NFC, other letter case: the hrefs of the book could designate either), and no file and folder with one name in any letter case (`Images/COVER.JPG/a.png` beside the file `Images/cover.jpg`: one name on a case-insensitive file system). A file may take its own name in another letter case, but not a name inside itself (`a.xhtml/b.xhtml`) nor the name of one of its folders. A new folder that differs from an existing one only by letter case (`oebps/Text/` beside `OEBPS/`) is allowed: on a case-insensitive system the two are one folder, and the files in it still have names of their own. Names are stored in NFC. At most 10,000 files and 1 GB, as for the extraction.
- **Add files** (`POST …/add`, multipart: `files[]`, `paths[]` in the same order, `after`): the toolbar's **Add files…** lists the files chosen or dropped, each with its path in the book, editable: by default the folder where the book keeps files of that kind (the state's `default_folders`: the folder of the first file of the group in the manifest, the first page of the spine for Text, else `<folder of the package document>/Text`, `Styles`, `Images`, `Fonts`, `Audio`, `Video`, `Misc`, as Sigil lays a book out).
  - Pages (`.xhtml`, `.html`), style sheets, images, fonts, audio, video, `.js`, `.txt`, `.xml`, `.smil`; not another `.opf` or `.ncx`, nor an unknown extension.
  - At most 20 files at once (PHP's `max_file_uploads`, which drops the others without a word: the server compares them with the paths), 64 MB each (the size the editor serves whole), 250 MB together in the dialog (PHP's `post_max_size` is 260 MB on the servers; beyond it the request arrives empty).
  - Two files of one upload with one name in any letter case, or a file and a folder with one name whichever comes first (`a.png` and `a.png/b.png`), are refused before anything is added.
  - Each file gets a manifest item: an id made from its file name as Sigil does (`cover.jpg`, `x1.xhtml` when it starts with a digit, `_1` added when taken in the package document), its href relative to the package document, its media type from its extension (`application/xhtml+xml` for every page; for an EPUB 2, `application/x-font-ttf`, `application/vnd.ms-opentype`, `application/font-woff`), no `properties`. A page also gets an itemref, after the page shown in the editor when it is in the spine, else at the end.
- **New XHTML file** (`POST …/add/xhtml` `{path, after}`): a page named `Section0001.xhtml` (the first free number) in the Text folder, editable, from a minimal template: EPUB 3 `<!DOCTYPE html>` with `xmlns:epub`, EPUB 2 XHTML 1.1; in the language of the book (`dc:language`), titled with its file name. It opens in a tab.
- **Delete** (`POST …/delete` `{paths}`), from the file's menu or several at once (**Select** shows check boxes):
  - the dialog first writes the pending tabs and asks `POST …/delete/preview`, which changes nothing: the references the other files still have to the files (links, images, style sheets, `@import`, entries of the NCX and of the nav's table of contents; not the package document, the nav's landmarks and `encryption.xml`, which the delete updates), each a link to its file at its line. They are left as they are: the delete goes on when confirmed (**Delete anyway**);
  - the delete removes the files, their manifest items, their itemrefs, the guide references and the nav's landmarks to them, EPUB 2's `<meta name="cover">` naming them (EPUB 3's `cover-image` goes with the item), the spine's `toc` when it is the NCX, and their entry in `encryption.xml` (the file goes when nothing is left in it). A nav that does not load leaves its landmarks, with a warning;
  - refused: `mimetype`, `META-INF/container.xml` and `encryption.xml`, the package document; the navigation document of an EPUB 3 (the book must have one: change its content instead) and the NCX of an EPUB 2 (its table of contents). The NCX of an EPUB 3 is optional, for older reading systems, and may go. The page disables what the server refuses. A delete that would take the last pages of the spine is refused too, by the preview and the delete (Save would write a spine with nothing to read; itemrefs of pages without a file count for neither side); a spine that had no page already does not stop the delete of other files.
  - The files leave the working copy at once, with their folders left empty (so that a file may take their name). Until the Save, Discard brings them back.
- **Spine** (`PUT …/spine` `{spine: [{path, linear}]}`, the whole spine in its new order): the pages of the spine are dragged to another place of the Text group (a mouse; on phones **Move up** and **Move down** in the menu), and the menu adds a page to the spine (at the end), removes one, or makes it linear or not. The itemrefs already there are moved, keeping their `id` and `properties`; `linear="no"` is written or removed. Only pages of the manifest (XHTML or SVG), once each, at least one; a page already in the spine stays whatever its media type (a cover page declared `text/x-oeb1-document`: the page sends the whole spine at each change). The itemrefs the page does not show, so cannot send (naming no manifest item, or a manifest item without a file), stay where they are: after the itemref before them that stays in the spine, else first. A page twice in the spine keeps one itemref.
- **Set as cover** (`PUT …/cover` `{path}`, on an image of the manifest): EPUB 3's `cover-image` moves to it, and `<meta name="cover" content="<id>">` names it when the book has one, or is an EPUB 2. The library reads the new cover at the Save (§6.3).
- **Rename and move** (`POST …/rename` `{renames: [{from, to}]}`): the dialog writes the pending tabs, takes the whole path in the book (another folder moves the file) and, 0.4 s after the typing stops, asks `POST …/rename/preview`, which writes nothing: the files whose references change and how many, and the files that are not well-formed.
  - Refused: `mimetype`, the files of `META-INF/`, the package document (`container.xml` names it), a new name that cannot be used (above), another kind of extension (`.xhtml`, `.html` and `.htm` are one kind, `.jpg` and `.jpeg` another), two files to one name. Since the references are written first, each new name is also checked on disk before anything is written (`EpubWorkingCopy::checkRenameOnDisk()`): nothing left in the working copy's folder under that name, no file where one of its folders must go.
  - **References updated** (`EpubReferences`, `EpubLinks`): in every XHTML, SVG, SMIL, NCX and package file, the attributes `href`, `src`, `xlink:href` (any `*:href`), `poster`, `data` and each URL of `srcset`, the `href` of `<?xml-stylesheet?>`, the `url()` of `<style>` and `style` attributes; in the CSS files `url()` and `@import`; the `URI` of `encryption.xml` (from the root of the book, so an obfuscated font stays one). CSS is read outside its comments and strings (a `"/*"` in `content` starts no comment), with its escapes (`url(a\)b.png)` names `a)b.png`; the whole escaped value is replaced). A reference counts when it resolves (§6.2's lookup) to the renamed file. In a file that moves to another folder, its own relative references are written again from the new folder. Links inside the same file (`#note`), to a site or to `data:` are not references. The fragment (and query) is kept as written; the path is written with `relativeHref()`.
  - **Not seen**, so left as they are: the strings of CSS `image-set()` (`image-set("a.png" 1x)`; a `url()` in it is seen), the `cite`, `longdesc` and old `background` attributes, `<meta http-equiv="refresh">`, links built by scripts; in a `style` attribute, a `/*` inside a CSS string written with `&quot;` still starts a comment.
  - **Byte for byte**: the references are found in the bytes of each file with patterns (start tags outside comments, CDATA sections and `<script>`; CSS outside comments), and only the bytes of each href are replaced, so the rest of the file stays as it was: byte order mark, mixed line breaks, `&nbsp;`, the quotes and spacing of each tag. The new href is escaped for its place: `&amp;`, `&lt;` and the attribute's quote in XML (`&apos;` in a single-quoted attribute); in CSS, quotes, parentheses and white space percent-encoded where they would end the URL, and `&`, `<`, `>` too inside a `<style>`.
  - **Well-formed first**: the patterns are only sure in a well-formed file, and a broken tag (`<a href=x.xhtml>`) may hide a reference from them. So the rename is refused while an XML file involved is not well-formed (§6.9's checker; CSS is not checked): a file to change, a file that moves, or a file whose bytes name a renamed file (its file name as it is, URL-encoded or XML-escaped, in any letter case) even where no reference was found. A file whose links the patterns cannot read (PCRE's limits) and that names a renamed file is refused the same way. The answer is `422` with `not_well_formed: [{path, line, message}]`, and the dialog lists them, each a link to its line. A file that is not UTF-8 is not read: its links are left as they are, and the dialog says so.
  - The open tabs follow their files (§6.8), and **the anchors** of the readers' bookmarks, notes and positions (`section_href`, §5.9) follow at the next Save: one `UPDATE` per table with a `CASE` giving each old name its new one (`BookEditSessionRepository::renameSectionHrefs()`), so that files whose names were exchanged, or renamed one after the other, each get the right one. The old value matched is the name at the last save and its form as foliate stores it (`decodeURI` of the manifest href: `#` and `?` stay encoded); a book whose old manifest href named the file in another form (another letter case, an encoded reserved character) keeps its anchors' old `section_href`, which the reader then searches in every section. A new name longer than the 255 characters of `section_href` (a path may have 1024 bytes) is left out of the `CASE`, since under MySQL's strict mode one value too long fails the whole `UPDATE`: its anchors keep the old name, and the Save names the file in a warning (the others follow).

Answers: the changes answer as `change()`, `{result, changed, added, renamed, deleted, state}`, with `result` `{added}` (add), `{deleted, warnings}` (delete), `{renamed, files: [{path, references}]}` (rename), `{spine}`, `{cover}`. The previews answer `{files, references: [{path, line, href, target}], skipped}` (delete) and `{renames, files, not_well_formed, skipped}` (rename). Errors: `404` a file the book does not have, `422` a refusal with its reason.

### 6.11 Find and replace

Like Sigil's, over the files of the working copy, with a dry run before anything changes. **Tools → Find and replace** or **Ctrl+Shift+F** opens it in the panel under the tabs (`components/editor/FindReplacePanel.jsx`; a drawer from the bottom on phones). The server side is `ApiBookEditorSearchController`, `BookFindReplace` and `EpubSearchPattern`.

- **Scopes** ("look in"): the current file (the tab shown, a text file), all HTML files (the Text group of the Book Browser), all CSS files, the OPF, the NCX, all text files. Only text files are searched (`EpubTreeBuilder::isTextEntry()`), in the order of the Book Browser: the Text files in spine order, then the styles, the package document and the NCX, Misc. Without a package that parses, the OPF and the NCX are found by their extension.
- **Patterns**:
  - **normal** finds the text as typed; **regex** takes a PCRE expression as it is, without delimiters. PCRE2 is Sigil's engine too, so its expressions mean the same;
  - always `u` (UTF-8; `\w`, `\b` and case folding for every alphabet) and `m` (`^` and `$` at each line, as in the editor's own Ctrl+F: a book is searched line by line far more often than as a whole);
  - as with Sigil's modes, Normal starts case insensitive and Regex case sensitive: switching the mode sets **Case sensitive**, which can then be changed (the API takes `case_sensitive` as sent, false by default);
  - options: **Case sensitive** (off: `i`), **Whole words** (a match may not start or end inside a word; an edge of the match that is not a word character, like the `<` of `<p`, may touch anything, as CodeMirror's "by word". The expression is put between word edges, its start-of-pattern options like `(*UCP)` kept first and a `\Q` left open closed; an expression ending in a `#` comment of extended mode `(?x)` cannot be wrapped and is refused, with no offset), and in regex mode **Dot matches newline** (`s`) and Sigil's **Minimal match** (`U`: the quantifiers are lazy, and a `?` after one makes it greedy);
  - the pattern sees the text as the editor shows it (`EpubText`: `\n` line breaks, no byte order mark). Files that are not UTF-8 are not searched, as the editor shows them read-only.
- **Replacement**: literal in normal mode. In regex mode `$1`, `\1`, `${1}` and `${name}` are the groups (`$0` and `\0` the whole match; two digits at most, as in `preg_replace`; a group that did not match is empty), `\n` and `\t` a line break and a tab, `\\` and `\$` a backslash and a dollar; any other backslash stays as it is. Sigil's case changes (`\U`, `\L`) and replace functions are not there.
- **Invalid pattern**: compiled before any file is read, with PHP's warning caught, so the answer is a `422` with PCRE's message and offset ("The regular expression is not valid: missing closing parenthesis at offset 11."), never a warning turned into a 500. A regex ending with a lone backslash, and the control character U+0001 (the delimiter used inside), are refused the same way.
- **Dry run** (`POST …/editor/search`, `EditorSearchInput`): the page writes its pending tabs first, so the search sees what the user sees. The answer:
  - `matches`: the first 1000, each `{path, index, line, column, before, match, after, replacement}`. `index` numbers the matches of a file from 0; `line` and `column` count from 1, the column in UTF-16 code units of the line (as CodeMirror and `openAt` count: an emoji counts 2). `before` and `after` are up to 40 characters of the match's line, `match` and `replacement` are cut at 200 characters ("…"); everything is cut on whole characters;
  - `total` (every match of the scope) and `capped` (the rows do not list them all);
  - `files`: each file with matches, `{path, etag, count}`, those past the cap too. The ETag is the sha1 of the bytes searched, as in §6.2;
  - `searched`, and `skipped`: `{path, reason, message}` for `not_utf8`, `too_large` (over 8 MB), `unreadable`, `missing`, and `error` when PCRE stops on that file (backtrack or recursion limit): its rows are dropped, the other files are searched. A run that stops on PCRE's JIT stack (`<p>((?!</p>).)*</p>` on a paragraph of 20 KB, a book written in one line) is made again without JIT, which has no such stack, before it counts as an error.
- **The panel**: the form on top (find, replace, Normal or Regex, the scope, the options, **Find**, **Replace all**), the summary ("6 matches in 3 files", the skipped files in a popover), then the table: file, line and column, the match struck through and its replacement, with the text around it (line breaks shown as `↵`).
  - A click on a row opens the file at the match (`openAt`). Unticked rows are not replaced: the button then reads "Replace N".
  - When the form changes after a search, Replace is disabled until **Find** runs again, so it always does what the table shows.
  - The form is kept while the panel is closed (per book, until the page is reloaded); the results are not.
- **Replace** (`POST …/editor/replace`, `EditorReplaceInput`: `{search, files: [{path, etag, skip}]}`): after a confirmation, through `runChange()`. The pending tabs are written first, and the open tabs of the changed files reload after: that is how the replacements reach the open buffers (they lose their undo history). On the server, `BookEditor::change()` under the book's lock:
  1. every file listed is read and compared with the ETag of the search. A file changed or gone since is a `409` `etag_mismatch` that names them all (the page then searches again); a file that cannot be replaced (not a text file, not UTF-8, PCRE stops, larger than 8 MB once replaced) is a `422`;
  2. the matches are found again and numbered as the search numbered them (same bytes, same pattern), and those in `skip` stay as they are. Matches past the cap are replaced too: they were counted, not listed;
  3. only then are the files written, with their byte order mark and line breaks (`EpubText::encode()`). A file whose text does not change is not written, so a replace that changes nothing leaves the session clean.

  It is **all or nothing**: nothing is written when one file conflicts or fails, since a Replace that stopped halfway would leave the book half changed, with no way back but Discard. The answer is `{result: {replaced, files: [{path, replaced}]}, changed, state}`; the page shows how many matches were replaced, then searches again to show what is left.

- **Saved searches** (in the panel, browser side only): **Save search…** keeps the form under a name: the search, the replacement, the mode, the scope and the options.
  - They live in this browser's `localStorage` (`books.editor.savedSearches`), private to it (not on the server, nor on the user's other devices). The list is the same for every book.
  - A name already used is replaced after a confirmation.
  - The list next to **Find** fills the form with a saved search. Replace then waits for **Find**, as after any change of the form. The list shows the saved search the form holds, and the button next to it deletes that one.
  - A value of `localStorage` that does not parse, or entries of another shape (an unknown scope), are left out, so they never break the panel. Another tab's changes show at once (the `storage` event).
  - One search at a time: saved searches are not run in a row.

### 6.12 Metadata and table of contents

Two tools of the **Tools** menu, each in a drawer on the right (`components/editor/MetadataDrawer.jsx`, `TocDrawer.jsx`). Both read the working copy when they open, after writing the pending tabs, and write through `runChange()`, so the open tabs of the files they change reload. A change is written into the working copy only: **Save** puts it into the `.epub` (§6.3), and the library reads the metadata again then.

**Metadata** (`EpubMetadataEditor`, `GET`/`PUT …/editor/metadata`):

- **Read** as the library reads them at Save (`EpubMetadataExtractor`), but whole (not cut to 255 characters, every contributor, Calibre's book producer included): the main title (`title-type` `main`, else the first); the creators and the contributors with their role (a MARC relator code) and file-as, from `opf:role`/`opf:file-as` (also in EPUB 3 files) or from `refines` metas, in `display-seq` order; the languages; publisher, publication date (the `dc:date` with `opf:event` `publication`, else the first without an event), description, subjects, identifiers (with `opf:scheme`), rights; the series (`belongs-to-collection` of type `series` with its `group-position`, else `calibre:series` and `calibre:series_index`); `dcterms:modified`.
- **Each element keeps its identity**: the lists come with the `index` of each element among the elements of its name, and the answer carries the sha1 of the package document (`etag`). The `PUT` sends them back: an entry with an index changes its element in place (its other attributes and refinements stay), an entry without one is a new element, an element not sent back is removed with the metas that refine it. A package document changed since it was read (in its tab) is a `409` `etag_mismatch`: the indexes only mean something for the file they were read from. Publisher, description and rights are one field each: the form edits the first element of that name (for the date, the one read as the publication date) and leaves the others, so a book with two `dc:description` (one per `xml:lang`) shows the second one after the first is cleared.
- **Only what changed is written**, in the form the element already has: an `opf:role` attribute stays an attribute, a `role` refinement stays a refinement (both are updated when an element has both); an element with neither gets refinements in EPUB 3 (an `id` is added to it) and `opf:` attributes in EPUB 2. Unknown metas, other titles and other refinements are left alone, and sending everything back unchanged writes nothing.
- **Layout**: a new element is indented like the element before it, after the element (and its refinements) of the entry before it, or after the last element of its kind, else after the last Dublin Core element; a removed one leaves no empty line. A new order moves the elements with their refinements; in a book that orders its creators with `display-seq`, the elements stay and the numbers change (only when the order the library would read differs). New metas are written without a prefix where the package uses a default namespace (`createElementNS()` would write `<opf:meta>` in Calibre's files, which declare `xmlns:opf` on `<metadata>`); a book without an `opf` prefix gets `xmlns:opf` on its root for its first `opf:` attribute.
- **Trimmed as the drawer trims**: the values are compared and written without the white space around them as JavaScript's `trim()` takes it (also `U+3000`, no-break spaces, `U+FEFF`, `U+2028`; `EpubXmlNodes::trim()`), so a form saved untouched writes nothing, and a name or a value that is only white space is refused (`422`).
- **Series**: each form the book has is kept up to date (both when it has both). A new series is a `belongs-to-collection` with `collection-type` `series` and `group-position` in EPUB 3, `calibre:series` and `calibre:series_index` in EPUB 2, which has none of its own. A `calibre:series_index` without its `calibre:series` is removed then: readers take the first index they find, and would give the new series that volume.
- **Formats** (a W3CDTF date of a day that exists, with hours to 23, minutes and seconds to 59 and a time zone within ±14:00; a language tag, a relator code, a volume from 0 to 9999 with at most two decimals) are checked only on the values that change (`422`): books carry values such as `en_US`, and keeping them must not refuse the other changes. Title, at least one language and one identifier are required.
- **Identifiers**: the one the package names as `unique-identifier` (else the first, as the font obfuscation takes it) cannot be removed. When the book has obfuscated fonts (§6.7), a change that would alter their key is refused (`422`): the IDPF key comes from the unique identifier, the Adobe key from the first identifier ending with a UUID, so removing, changing or reordering those is checked by computing the keys again. The drawer shows these identifiers locked. Changing the unique identifier of a book without obfuscated fonts is allowed (reading systems then see another book), and the `dtb:uid` of the NCX, which repeats it, takes the new value in the same write (EPUBCheck reports an NCX whose `dtb:uid` differs; none is added to an NCX without one). An NCX that cannot be loaded refuses that change (`422`), not the others.
- **`dcterms:modified`**: in EPUB 3, a write that changes something sets it to the current time (UTC, to the second), created if missing. The specification asks for it at every change of the publication (with the unique identifier it tells the releases apart), and the library reads its `modified` date from it at the next Save. EPUB 2 has no such meta and gets none. Only the metadata tool sets it: the other changes of the editor (pages, table of contents) do not, and the right place for that would be Save.
- **The drawer**: title, creators (name, role with the common relator codes, file-as; up, down, remove) and languages first, then publication (publisher, date, description, subjects, rights), series, identifiers (scheme in EPUB 2 only; the unique and the font-key ones marked) and contributors. A `409` offers to read the metadata again. After a write the editor's header shows the new title.

**Table of contents** (`EpubTocEditor`, `EpubXhtmlPage`):

- **Where**: the nav is the manifest item with the `nav` property, its table of contents the `<nav epub:type="toc">` (`epub:type` read as a list of tokens) and its list the first `<ol>` in it, also inside a wrapper (`<nav><div><ol>`); the NCX is the spine's `toc` item, else the manifest item of type `application/x-dtbncx+xml`. Never by file name. `GET …/toc` reads the entries from the nav, else from the NCX (EPUB 2), as a flat list `{title, path, fragment, depth, missing}`: `path` is the entry name of the target resolved against the file that links to it, `fragment` the id in it. An entry without a link (`<span>`) or pointing outside the book has no path, and must get one before a Save. A nav or NCX that cannot be loaded (not well-formed, named entities with an HTML5 DOCTYPE) is reported with its error, and stops a write.
- **Generate from headings** (`POST …/toc/generate`, nothing written): the headings `h1`–`h6` of the XHTML pages of the spine, in spine order, with their level, text (as a reader shows it: white space collapsed, `<br/>` as a space, ruby annotations left out; the `alt` of an image heading), id, and the id each heading without one would get (`toc-1`, `toc-2`… not used in its page). The nav is left out (its headings are the table of contents' own), headings with Sigil's class `sigil_not_in_toc` come unchecked, and the pages that cannot be read (not UTF-8, not well-formed) are skipped and listed. In the drawer each heading has a checkbox, and a level sets the deepest heading taken; **Use these headings** puts them into the tree below (a jump from `h1` to `h3` is one level deeper), replacing its entries, and nothing is written before Save.
- **Ids added to headings**: an entry made from a heading without an id carries `heading_index` (its position among the headings of its page) and `heading_text`. At Save the page is read again: the heading must still be there with the same text (else `422`, generate again), and ` id="…"` is inserted right after `<hN` in the bytes of the page, so every other byte stays (byte order mark, line breaks, `&nbsp;`). To find that start tag, the bytes are scanned in one pass (comments, CDATA sections, processing instructions and the DOCTYPE skipped) and the n-th `<hN` is matched with the n-th heading DOM finds, by level and id; a page where they do not agree is refused rather than changed at the wrong place. DOM reads a copy of the page whose named entities are written as numbers (libxml refuses them without the DTD, or drops them under an XHTML 1.1 DOCTYPE); that copy is never written. An id already used in the page, or given twice, is refused.
- **Write** (`PUT …/toc`, `{etag, entries}`): every entry is checked first (a title, a file, a depth of 1 for the first and at most one more than the entry before), then the pages, the nav and the NCX are built in memory, and only then written, so a refusal writes nothing. In the nav only the list of the toc nav is replaced, where it is (its heading, a wrapper, the landmarks and page-list navs and the rest of the file stay), indented like the old list (a file on one line gets a list on one line). In the NCX the `navPoint`s of the `navMap` are written again with `playOrder` from 1 and ids `navPoint-N` that no other element of the file uses; its `navInfo`/`navLabel`, the `pageList` and the `navList`s stay, and `dtb:depth` says the new depth. The hrefs are relative to each file (`EpubPackage::relativeHref()`), with the fragment. A target the book does not have is written as it was read. The lists are written again from the entries: each title as plain text (ruby, `<span>`, `<br/>` in a label are lost, and the `GET` warns about such titles), and the attributes of the old `<li>`, `<a>`, nested `<ol>` (`class`, `epub:type`, `hidden`) and NCX `navPoint` (`class`) are not kept. A nav or NCX changed since the table of contents was read is a `409` `etag_mismatch` (the etag is the sha1 of both).
- **Not done here**: creating a nav or an NCX the book lacks needs the file operations of another tool. A book with only one of them gets that one written and a warning; a book with neither is refused. The `playOrder` of a `pageList` is not renumbered, so it may repeat numbers of the `navMap` (reading systems ignore them).
- **The drawer**: the entries as a tree (antd `Tree`): drag and drop, add after or as a sub-entry, move up and down, one level up or down (with the sub-entries), remove (with the sub-entries, after a confirmation). The selected entry has its title, its file (the pages of the book) and its position in the file: the ids of the page (`GET …/toc/anchors/{path}`, the tag and the beginning of the text of each, at most 5,000), or the top of the file; a pending new id shows as such. Entries without a target or pointing to a missing file are marked. A `409` offers to read the table of contents again.

### 6.13 EPUBCheck

**Run EPUBCheck** in the Tools menu checks the working copy with [EPUBCheck](https://github.com/w3c/epubcheck), the W3C's validator, and lists its problems in the **EPUBCheck** panel. EPUBCheck is a Java program that takes from seconds to minutes, so a run is a job of the `books_editor` Messenger queue, made by a worker; the page asks for it every few seconds while it is queued or running (not once it is stale, nor once the book is no longer open in the editor). Server setup (Java, the pinned release, the worker): [`docs/SERVER_SETUP_AND_DEPLOY.md` §2.8](../../docs/SERVER_SETUP_AND_DEPLOY.md#28-epubcheck-epub-editor).

- **Start** (`POST …/editor/epubcheck`, `BookEpubChecker::start()`): `422` "EPUBCheck is not installed on the server" when the jar or Java is missing, `404` when the book is not open in the editor. Otherwise the run is written as `queued` and `RunEpubCheckMessage` (book id and run id) is dispatched, only once the run is stored (a write that fails answers an error and queues nothing). A run already queued or running is answered as it is, so a double click or a second tab starts nothing more. The page writes its pending tabs first (`flushAll()`), so EPUBCheck checks what the user sees.
- **The run** (`RunEpubCheckMessageHandler` → `BookEpubChecker::run()`, on the worker):
  - it goes on only if the message is still the book's current run and the run is still `queued`: a run replaced since, or a message delivered twice, does nothing. A `symfony/lock` lock `books_editor_epubcheck_{id}`, held for the whole run, keeps two runs of the same book from overlapping, whatever the number of workers;
  - the working copy is read like the other tools (`BookEditor::inspect()`) and **packed as Save would write it** (`EpubPacker`) into `epubcheck-<run>/book.epub` next to the working copy. EPUBCheck's own expanded mode (`--mode exp`) is not used: it would zip the folder itself, with whatever files it finds there (a write in progress, files no longer in the session's entries), its own entry order and the copy's `mimetype` file as it is, while Save writes `mimetype` first, stored and exact, then the session's entries in their order. That folder is removed after the run, and the folders of earlier runs at the start of the next one (one that cannot be removed fails that run);
  - `JavaEpubCheckRunner` runs `java -Xmx1g -XX:+UseSerialGC -XX:+ExitOnOutOfMemoryError -Djava.awt.headless=true -jar <jar> book.epub --json report.json --locale en --quiet` in that folder: 1 GB of heap at most on the Raspberry Pi, English messages whatever the server's locale, the report in a file, the paths of the report relative to the folder (no server path in it). It is stopped after 10 minutes. The exit code is not the result (EPUBCheck exits with 1 when the book has errors): a run worked when it wrote a report that reads. Otherwise the run failed, with the reason: the time limit, Java out of memory, or the last lines Java printed;
  - nothing of a run is thrown back to Messenger (the transport has no retry): a failure is stored as the run's `error`, and **Run again** starts a new run;
  - a working copy discarded during the run ends it without a trace: the run's files are never written into a book folder that is gone.
- **Stored** in `var/share/{env}/books-editor/{id}/epubcheck.json`, next to `content/` and not inside it: it lives as long as the working copy and goes away with it (Discard, Close, the book deleted). So it survives a reload of the page only while the working copy has changes to save: leaving or reloading the page closes a session with nothing to save (§6.4), and a run still queued or running then ends without a trace. It holds one run: its id, status (`queued`, `running`, `done`, `failed`), times, error, EPUBCheck's version, the counts, the problems, and a snapshot of the checked files (name, size, mtime, sha1). The web request and the worker both change it under a short lock (`books_editor_epubcheck_status_{id}`), written to a temporary file then renamed.
- **Status** (`GET …/editor/epubcheck`): `{available, status, queued_at, started_at, finished_at, stale, error, version, counts: {error, warning, info}, problems, changed}`, status `none` before the first run.
  - `stale`: queued for more than 15 minutes (no worker took it) or running for more than 15 minutes (its worker was killed: a Supervisor stop or restart waits for the run). A stale run may be replaced by a new one.
  - `changed` (a finished run only): whether the files of the working copy differ from the ones checked. A file with the size and mtime it had, written before the second of the snapshot, is not read; any other is compared by sha1 (mtimes count whole seconds). A different list of files counts as changed. The snapshot is taken before the packing, so a change written during the run shows as changed, never the other way round.
- **Problems** (`EpubCheckProblemMapper`), the shape of `ProblemList` (§6.8), one row per location:
  - `severity`: FATAL and ERROR are `error`, WARNING `warning`, INFO (and USAGE, not asked for) `info`; `source` is EPUBCheck's message ID (`RSC-005`), the key of its documentation;
  - `path`: EPUBCheck makes its paths from URLs, so a name with a space arrives as `%20`: it is looked up as it is, then decoded, with the working copy's own lookup (NFC, letter case, §6.2). The `.epub` itself (container-level messages) is the whole book (`path` null); another path the book does not have is the whole book too, with the path at the start of the message;
  - `line` and `column` count from 1, null when EPUBCheck has none (-1). EPUBCheck's columns count the characters of the line (Java's UTF-16 units, as CodeMirror's), after the byte order mark, and its lines treat `\r\n` as one break, as the editor does. An XML parser reports where it stood, often at the end of a start tag rather than at its `<`; CSS positions are those of the construct;
  - EPUBCheck lists at most 25 locations per message: the others become one more row of the book ("N more occurrence(s) not listed by EPUBCheck") and count in the totals;
  - sorted by severity, then file (the whole book first), line and column.
- **Only the last run is kept**: "Run EPUBCheck" replaces the results of the previous one (the panel keeps showing them until the new run is done, as long as it stays open).
- **The panel** (`components/editor/EpubCheckPanel.jsx`): the status line (queued since… and for how long, "waiting for a worker of the books_editor queue"; running since…; checked at… with EPUBCheck's version and the counts; failed, with the reason), a warning for a stale run, "Results older than the latest changes" when `changed` (asked again after each write, when the editor's state changes), **Run again** (disabled while a run is on its way, unless it is stale), and the problems in a `ProblemList`: a click opens the file at the line. While a new run is on its way, the problems of the last finished one stay in view. Without EPUBCheck on the server, the panel says so and Run is disabled (the `422` of a start carries its reason in its body, as the `409`s do: Symfony's error answer has only "Unprocessable Content" without debug).
- **Configuration**: `BOOKS_EPUBCHECK_JAR` (default `/opt/epubcheck/epubcheck.jar`) and `BOOKS_EPUBCHECK_JAVA` (default `/usr/bin/java`; a bare name is looked up in the `PATH`), defaults in `config/packages/epubcheck.yaml`; the `books_editor` transport in `config/packages/messenger.yaml` (in memory for the tests).
- **Development** has no worker: a run stays queued, and the panel says since when. `php bin/console messenger:consume books_editor --limit=1` makes it (only this queue: `core_async` may hold real emails).

### 6.14 Reformat

**Tools → Reformat `<file>`** (or **Shift+Alt+F**, as in VS Code) indents the markup of the file shown again, as Sigil's "Reformat" (`components/editor/reformat.js`). It is done in the browser, as **one edit of the tab's buffer**: the autosave writes it (§6.6), and Ctrl+Z undoes it. Only the lines between the first and the last difference change, so the cursor stays where it was.

- **Formatters**, chosen in the editor plan and loaded on demand in a chunk of their own (`editor-reformat`): pages (`.xhtml`, `.html`, `.htm`) with js-beautify's HTML printer, which keeps the syntax of each tag (self-closed tags stay XML, which Prettier's HTML printer does not); style sheets with js-beautify's CSS printer; the package document, the NCX, SVG, SMIL and other XML with xml-formatter. Only the library files of js-beautify are imported (`js/lib/beautify-html.js`, `beautify-css.js`), not its command line.
- **Options**: the indentation the file already uses (a tab when most indented lines start with one, else the smallest indentation in spaces, 2 when nothing is indented), no line wrapping (the editor wraps long lines), at most one empty line kept in a page (two in a style sheet), the final line break as the file had it. `<head>` and `<body>` are not indented inside `<html>`, as books write them. js-beautify writes `<br />`: a file that never puts a space before `/>` keeps `<br/>`.
- **Only a well-formed file** (the browser's XML parser, as the lint of §6.9): a page that is not is refused with "mend it first".
- **Checked before it is applied**: a formatter must never change what a reader shows, so the result is compared with the original, and a result that differs is refused with the reason (the file is left as it is):
  - pages: the result must parse, with the same elements, attributes (in any order), comments and processing instructions, and the same text as a reader lays it out: white space collapsed and trimmed at the edges of each block (`<p>`, `<div>`, headings, lists, tables, `<br>`…), so that the line breaks and indentation a formatter puts between blocks change nothing, while a space added or removed between two inline elements (`<span>a</span> <span>b</span>`) is a difference. Exact text, every space of it, inside `<pre>`, `<textarea>`, `<style>`, `<script>`, an `xml:space="preserve"` element, and the elements the book's CSS gives a white space that is kept (`white-space: pre`, `pre-wrap`, `pre-line`, `break-spaces`, `preserve…`, or `white-space-collapse` with one of these). An element of the list of blocks is laid out inline when the book's CSS says so (`display: inline…`, `contents`, `ruby…`, `run-in`), and in the body `<script>`, `<style>`, `<link>` and `<meta>` count as inline (they are not shown, and the white space around them is). The rules are read from the style sheets the page links to and those they `@import` (from their tabs, or the working copy), its `<style>` blocks (and their `@import`s) and `style` attributes; each selector of a list is matched alone with `Element.matches()`, a pseudo-element for its element. A rule whose selector the browser cannot check (a namespace prefix such as `[epub|type~="x"]`), or a style sheet that cannot be read, refuses the page: the check must not pass because it could not look. In SVG, only text that is not white space counts outside `<text>`, `<tspan>`, `<textPath>`, since it is not drawn;
  - XML files: the same elements, attributes, comments, processing instructions and DOCTYPE, and the same text, the white space between elements aside (except under `xml:space="preserve"`, and inside the `<text>`, `<tspan>` and `<textPath>` of an SVG image, where it is drawn);
  - style sheets: the same text once each run of white space is one space and the spaces around `{ } ; , > ~`, and around the colon of each declaration (not in a selector, where `a :hover` and `a:hover` differ), are gone.
- **Measured** before it was built (2026-12-19), on 198 files of 40 books of the dev library: every page (79), style sheet (47), package document and NCX (72) passes the check (the first version of the check refused 29 style sheets for the space js-beautify adds after a declaration's colon, hence that rule). Pages with a `white-space: pre-line` class on a block of paragraphs, or that are not well-formed, are refused. The review then found what the first check let through, now refused: runs of spaces in kept text (`pre-wrap` code, a poem's indentation, `xml:space`), `li { display: inline }`, a `<script>` between two words, a selector list with a namespace prefix, `white-space: preserve`, `<tspan>`s of an SVG image put on lines of their own; the 198 files still pass.
- **Not done**: one file at a time (no "all pages"), no diff before applying (Ctrl+Z is the way back), and no indent size of its own to choose.

### 6.15 Spell check

**Tools → Spell check: on/off (English)** underlines the misspelled words of the pages (`.xhtml`, `.html`, `.htm`) in the code editor (`components/editor/spellcheck.js`). The switch is remembered by the browser (`books.editor.spellcheck`, off by default) and works only for a book whose language (`dc:language`, as the library read it at the last Save; the Metadata drawer updates it) is English: for another language the menu says so, disabled.

- **Not the browser's**: the editor plan wanted the browser's own spell check first (`spellcheck` on CodeMirror's content). Tried in Chrome on the dev site (2026-12-19), with `EditorView.contentAttributes` set in the build: the attribute is there, but Chrome underlines nothing inside CodeMirror, neither the words already there nor those typed, while a plain `contenteditable` with the same text and styles is checked. (A `spellcheck` attribute set by hand on the DOM does not even stay: the editor component reconfigures CodeMirror at each render, and CodeMirror sets `spellcheck="false"` again.)
- **The editor's own check**: nspell (MIT) with the English (United States) Hunspell dictionary of `dictionary-en` (MIT and BSD; "colour" is underlined), loaded on demand: nspell in a chunk of its own (`editor-spellcheck`), the `.aff` and `.dic` files as assets of the build (`@dictionary-en` alias in `webpack.config.js`: the package exports only its Node loader). The Italian dictionaries (`dictionary-it`) are GPL-3.0 and cannot be shipped with the site, so English only. Loading takes about 0.1 s; a load that fails is tried again after 30 s, not at each keystroke.
- **What is checked**: only the text of the page, the `Text` nodes of CodeMirror's syntax tree (never tag names, attributes, comments, entities, `<style>` or `<script>`), and only the lines CodeMirror draws, again after each change, scroll and new syntax tree (the grammar arrives after the editor). A word is a run of letters with the apostrophes inside it (`’` is read as `'`, so "don’t" is a word); a word of one letter is not checked. A word cut by an inline tag or an entity (`<b>H</b>ello`, `caf&eacute;`) is checked as its pieces. The dictionary knows capitalized forms of its words, not names.
- **A misspelled word** is underlined (a red wavy line). Hovering it shows up to six suggestions of the dictionary (a click replaces the word, with `’` kept when the word had it) and **Ignore "…" in this book**: the ignored words (character and place names) are kept by the browser for each book (`books.editor.spellIgnore.<bookId>`), case-insensitively.
- **Not done**: other languages, a per-user dictionary on the server, a list of all the misspelled words of the book.

### 6.16 Reports

**Tools → Reports…** opens the **Reports** panel under the tabs (`components/editor/ReportsPanel.jsx`; a drawer from the bottom on phones), like Sigil's reports: broken links, unused files, unused CSS classes and the classes no selector mentions, one tab each. The server side is `ApiBookEditorReportsController`, `BookReports`, `EpubCss`, `EpubPageMarkup` and `EpubTextPositions`.

- **Reading** (`GET …/editor/reports`, `BookReports::reports()` through `BookEditor::inspect()`): the working copy is read once, without the lock and without changing anything. The panel writes its pending tabs first, so the reports see what the user sees; **Check again** reads the book again.
  - The references of every file come from `EpubReferences::scan()` (§6.10): each one resolved to its entry, or to none when the book has no such file.
  - Every XML file but the package document and the files of `META-INF/` is checked for well-formedness (§6.9's checker). Every page is also read with `EpubPageMarkup`: its ids (`id`, `xml:id`, the `name` of an `<a>`, which old books link to), the words of its `class` attributes, its links to itself (`#note`, which `EpubLinks` leaves out), the content of its `<style>` elements, and whether a `<script>` has code in it. The pages are the XHTML files, the SVG images, and every item of the spine but images, fonts, audio and video (a page named `ch1.xml` and declared `application/xml` is one). These are patterns like `EpubLinks`'s (start tags outside comments, CDATA sections, processing instructions, the DOCTYPE, `<script>` and `<style>`), only sure in a well-formed file: what a file that is not well-formed gives counts as unsure (below).
  - A file that is not UTF-8, larger than 8 MB, or that PCRE's limits stop is not read, and neither is an XML file that declares entities of its own (`<!ENTITY>` in an internal DTD subset: they may stand for anything in its attributes, which neither the patterns nor their decoding know), nor a page of the spine in a format that is not XML. Each is listed (`skipped`), and the panel shows how many with the reasons in a tooltip, and how many XML files are not well-formed.
  - **Lines and columns** are the editor's (`EpubTextPositions`, from the byte offsets of what was found): from 1, a byte order mark is no column, `\r\n`, a lone `\r` and `\n` are each one line break, the column counts UTF-16 units (an emoji is two). Only the rows kept (1,000 per list) are placed, in the order of their file, each column counted from the one before on its line: a page of megabytes written on one line costs one pass. A click on a row opens the file there (`openAt`).
- **Broken links** (a `ProblemList`):
  - a reference whose file the book does not have (in pages, the NCX, the nav, SVG, SMIL, style sheets, the package document's manifest and guide, `encryption.xml`): "the book has no file …";
  - a `#fragment` that no element of its page has, links of a page to itself (`#note`, an SVG `<use xlink:href="#a"/>`) included. Only the fragments of XHTML and SVG pages are ids: those of images, audio and video (media fragments) are not checked, nor `#top` (the top of the page in a browser), an empty `#`, nor what is not an id (an EPUB CFI `#epubcfi(…)`, `#xpointer(…)`, `#svgView(…)`, `#t=10`). The fragment is percent-decoded first;
  - a fragment whose page could not be read or is not well-formed is **not checked**, never broken: it is listed apart, as a warning;
  - links to sites, `mailto:` and `data:` are no references. At most 1,000 rows of each list (`total` counts them all).
- **Unused files**: the files nothing uses.
  - The uses start from the package document: the pages of the spine, the NCX (the spine's `toc`, or any item of type `application/x-dtbncx+xml`), the nav, the cover image (`cover-image`, or EPUB 2's `<meta name="cover">`), the hrefs of the guide, the `<link>`s of the package, an item named as the `handler` of a `<bindings>` media type, the spine's `page-map`. From each file used, every file it refers to is used too (links, images, style sheets, `@import`, `url()` and so fonts, the entries of the NCX and of the nav with its landmarks, SMIL's text and audio), and so are the items its manifest item names as `fallback`, `fallback-style` or `media-overlay` (the SMIL of a read-aloud book).
  - So a file used only by unused files is unused too: an orphan page and the image only it shows are both listed, the image with "Only used by: orphan.xhtml". A file's link to itself is no use.
  - **Maybe used**: some uses are no references the patterns see (§6.10: the strings of `image-set()`, `<body background>`, `longdesc`, `cite`, `<math altimg>`, `<param value>`, a script that loads a file by its name). So a file nothing refers to whose name is in the bytes of a used text file (pages, style sheets, the NCX, SVG, SMIL, scripts…; not the package document, nor `META-INF`) is listed apart as maybe used (`maybe_used`, with the files that name it in `mentioned_by`), and never offered for deletion. Its name is looked for as a rename looks for it (`EpubReferences`): the file name as it is, in NFD, URL-encoded, XML-escaped, in any letter case.
  - **No use**: the manifest (every file is in it), `encryption.xml`. A font that only an unused CSS rule names still counts as used: the reports do not read which rules apply.
  - Never listed: `mimetype`, the files of `META-INF/`, the package document. Listed with the others: the files the manifest does not list, the scripts.
  - **Unsure**: when a used file could not be read (above: not UTF-8, too large, entities of its own, a page of the spine in another format) or is not well-formed, it may refer to any file, so no file is sure to be unused; so it is when `META-INF/container.xml` names other renditions, whose uses are not followed (only the first one is). The list is shown, but no file is offered for deletion, and the panel names the files to repair (Mend, §6.9) or to convert. A file that is not read but unused itself leaves the list sure: what it refers to is unused all the same. Without a package document that parses there is no spine, and no list.
  - **Scripts**: a book with `.js` files gets a warning: a script may build the names of the files it loads, which no report sees (a name it holds as it is makes its file maybe used, above).
  - **Delete**: the rows have boxes (while the list is sure; the maybe used files have none), and **Delete selected…** opens the delete of the file operations (§6.10): its dialog lists the references other files still have to them, then deletes them with their manifest items, itemrefs, guide references, landmarks, cover marks and `encryption.xml` entries. Once they are gone the panel checks the book again.
- **Unused classes**: the classes that the selectors of the style sheets and of the `<style>` elements mention, and that no page (XHTML or SVG) uses in a `class` attribute (its words split at ASCII white space, as browsers split it), one row per class and file, at its first mention. A class only inside `:not()` is listed too: no page uses it.
- **Undefined classes**: the classes the pages use that no selector mentions, one row per class and page, with how many times. They are only reported: the pages are never changed.
  - When a page could not be read or is not well-formed, the classes are unsure (a warning names the pages). Scripts may set classes too: a warning, for the script files and for the pages with an inline `<script>` that has code in it (`inline_scripts`).
  - Style sheets CSS reads with errors are listed under the unused classes, at the line of each error.
- **The CSS reader** (`EpubCss`, of its own: no library reads CSS byte for byte with offsets), as CSS reads it (CSS Syntax):
  - comments, strings and escapes: a `{` or a `,` in a string (`content: "{"`) or a comment is not markup, `.a\:b` is the class `a:b`, `.\31 0` the class `10`, an escaped dot (`#a\.b`) is no class; an unquoted `url()` is one token, whatever it holds (`url(data:image/svg+xml;utf8,<svg>…{…}…</svg>)`);
  - the blocks of `@media`, `@supports`, `@document`, `@container` and `@layer` hold rules, read as the top level is; the other at-rules (`@font-face`, `@page`, `@keyframes`, `@counter-style`…) have no selectors and their block is skipped whole; `@import`, `@charset` and `@namespace` end at their `;`; `<!--` and `-->` at the top level and a byte order mark are skipped;
  - a selector list is split at its commas outside parentheses, brackets and strings. A class inside a functional pseudo-class (`:not()`, `:is()`, `:where()`, `:has()`, `:nth-child(2n of .a)`…) is mentioned but not **required**: the selector may match an element without it. `[class~=x]` and `[class="x y"]` mention their words, never require them; the other attribute selectors on `class` (`[class^=x]`) mention nothing;
  - what CSS reads as an error is read as CSS reads it, as far as it goes, and is a problem: a comment, a string, a block or a parenthesis not closed at the end, a string cut by a line break, a `}` that closes no block. Rules nested in a rule (CSS nesting) are read as part of its declarations.
- **Remove unused rules** (`components/editor/CssCleanupModal.jsx`), from **Remove N unused rule(s)…** in the unused classes tab (disabled while the classes are unsure, or when nothing would go; `removable_rules` in the report):
  - a rule goes when **every** selector of its list requires a class no page uses (`.big, .never2` stays while `big` is used; `p:not(.never)` stays), also inside `@media`, `@supports`…; a `@media`, `@supports`, `@document` or `@container` block it leaves empty goes too (one that still holds a comment stays, and so does `@layer`, whose block also orders the cascade). Nothing before the last `@import` or `@namespace` of a style sheet goes: CSS ignores those after a rule, and removing the rules before one would make it apply. Only the style sheets are cleaned, never the `<style>` elements of the pages, nor a style sheet CSS reads with errors or that could not be read (listed with the reason);
  - **byte for byte**: only the bytes of what goes are removed. Rules that follow each other with only white space between them go as one stretch, and a stretch alone on its lines goes with them, the spaces before it and its line break (`\r\n`, `\r` or `\n`) included. The byte order mark, the comments, the line breaks of everything else (mixed ones too) and the spacing of the rules that stay are as they were;
  - the pending tabs are written once, then **one** preview for every style sheet: `POST …/editor/reports/css-cleanup/preview` writes nothing and answers `{files: [{path, etag, cleaned_etag, original, cleaned, removed: [{selector, line}]}], skipped: [{path, reason}], scripts}`, the texts as the editor shows them; `cleaned_etag` is the sha1 of the bytes it would write, `scripts` the script files and the pages with an inline script, about which the modal warns (a script may set classes). The modal lists the style sheets (a box each, how many rules go) and shows the rules removed and the diff of the selected one (the unified view of `@codemirror/merge`, as Mend's);
  - **Apply** goes through `runChange()`: `POST …/editor/reports/css-cleanup` `{files: [{path, etag, cleaned_etag}]}` (`EditorCssCleanupInput`) reads the pages again and cleans each style sheet again through `BookEditor::change()`, written only when its sha1 is still the preview's and the bytes it would write are still those the preview showed (a page changed since may use one of its classes again); the others come back in `skipped` ("changed since the cleanup was previewed"). The answer is `change()`'s: `{result: {cleaned: [{path, removed}], skipped}, changed, state}`;
  - both are refused (`422`, with the reason) while a page (an item of the spine in another format too) cannot be read or is not well-formed: its classes are not known, and a rule it uses would go. Then nothing is written.
- **Overlap with EPUBCheck** (§6.13), which also reports missing resources and fragments: the reports are instant and need no Java job, and they also check the links of a page to itself and say what they could not check.

### 6.17 Backup (.bak): compare and restore

The first Save of an editor session copies the book to `<name>.epub.bak` next to it (§6.3): the book as it was before that Save. It is the editor's one checkpoint: there are no others, and none is made by hand, since the production disk is a Raspberry Pi's. **Tools → Compare with backup (.bak)…** opens it in a drawer on the right (`components/editor/BackupDrawer.jsx`). The server side is `ApiBookEditorBackupController` and `BookBackup`, for a book open in the editor only (`404` otherwise, as the other tools).

- **Reading the .bak**: it is a zip from anywhere (made by hand, copied over Samba), so it is read as the extraction reads a book (§6.1). It is opened with `EpubArchive` (read-only, every read capped at the size its header declares), and its entries are checked first:
  - safe names (`EpubWorkspace::checkEntryName()`), no name twice, no file and folder with one name;
  - no zip-encrypted entry, at most 10,000 entries and 1 GB;
  - a link must lead to a file of the library, as for the book itself.

  A `.bak` that fails a check, or that is not a zip, is a `422` with the reason. Every path asked from outside is looked up in its list of names with the working copy's lookup (§6.2: exact, NFC, a single match in another letter case), never given to the zip. `mimetype` is left out on both sides: a Save always writes its own (§6.3).
- **Comparison** (`GET …/editor/backup`): the pending tabs are written first (`flushAll()`). The answer is `{exists, name, size, modified, files: [{path, backup_path, status, size, backup_size, text}], identical}`:
  - `exists` is false when the book has no `.bak` yet, and `modified` is when the `.bak` was written (UTC);
  - each file of the `.bak` is paired with the file of the working copy that has its name by the lookup, one to one: exact names first, then NFC and letter case among the files not paired yet. A `.bak` with both `a.css` and `A.css` never pairs both with one file;
  - a pair with the same size and the same CRC-32 is identical (the `.bak`'s CRC as its zip records it, so nothing of the `.bak` is inflated to compare). The others are listed: `changed` (in both, other bytes), `only_backup` (in the `.bak` only), `only_copy` (in the working copy only);
  - `path` is the name in the working copy (in the `.bak` for `only_backup`), `backup_path` the name in the `.bak` (null for `only_copy`). `text` says the diff can be shown (`EpubTreeBuilder::isTextEntry()`);
  - the order is the `.bak`'s zip order, then the files only in the working copy in its order. `identical` counts the pairs left out.
- **A file of the .bak** (`GET …/editor/backup/files/{path}`): its bytes, with the headers of `/files/{path}` (§6.2): the media type (from the `.bak`'s own package document, else from the extension), the CSP, `nosniff`, `no-cache`, the sha1 as `ETag` (`304` while unchanged). Files larger than 64 MB are refused (`422`), and a name the `.bak` does not have is `404`.
- **The drawer**:
  - the `.bak`'s name, size and date, and what it is. When the session has not saved yet, it says that the session's first Save replaces this `.bak` with the `.epub` as it is now. A book without a `.bak` says it is written at the first Save of an editor session;
  - the files that differ, each with its status, and a filter by status with the counts;
  - a click on a file shows it:
    - a text file in both: the unified diff of `@codemirror/merge` in a read-only `CodeEditor`, as Mend's (§6.9). It shows the working copy's text, with what the `.bak` has instead in red above what the working copy has instead in green, the unchanged stretches folded;
    - a text file on one side only: its text;
    - any other file, or bytes that are not UTF-8: the sizes. The texts are decoded as the editor decodes them (UTF-8, no byte order mark, `\n` line breaks);
  - **Open in a tab** opens the working copy's file in the editor.
- **Restore** (`POST …/editor/backup/restore`, `EditorRestoreInput`: `{paths}` or `{all: true}`, one or the other): **Restore this file…** on a file of the `.bak`, **Restore the whole book…** in the drawer's header, both after a confirmation, through `runChange()`. The open tabs of the files written reload and those of the files deleted close, then the comparison is read again. On the server it is a change of `BookEditor::change()` (§6.8), under the book's lock:
  - a file in both gets the `.bak`'s bytes, under its name in the working copy, unless it already has them. Written back to its bytes of the last save, it is no change any more (its baseline, §6.1);
  - a file in both that the session renamed is deleted and added back under its name in the `.bak` (next item) instead: written in place, it would keep its original name, and a Save would take it for a rename and move the readers' anchors (§5.9) with it. Two chapters swapped by renames and restored are the book as it was, with nothing to save;
  - a file only in the `.bak` is added back under its name there. The names are checked with the extraction's rules against the files that stay, not with those of a new name (§6.10), since the book may have what the user may not add (`META-INF/encryption.xml`, a `:` in a name). When the name is one the session deleted (a removed name, §6.1) and the `.epub` still has the session's fingerprint, the file takes back its baseline from the `.epub` (`EpubWorkingCopy::reclaimRemovedName()`). Put back as it was, it is no change either; with other bytes it is one changed file, not a deleted one and an added one. When the `.epub` changed on disk, the file stays an added one and its name a removed one: a Save writes it all the same;
  - with `all`, every file that differs and every file only in the `.bak`, and the files only in the working copy are deleted: the working copy holds the `.bak`'s files with the `.bak`'s bytes, under the `.bak`'s names (a pair matched by NFC or letter case only is deleted and added back too; restored alone, such a file keeps its name in the working copy). The files added back go at the end of the zip order;
  - everything is checked before anything is changed: each path (a file of the `.bak`, else `404`), the size of each file (64 MB at most), the names added (on disk too, as a rename: a folder whose files are all deleted first may become a file), the limits of a working copy (10,000 files, 1 GB), and the bytes: every file to write is read once and checked against the size and CRC its zip records, one at a time, so a damaged entry changes nothing. Only a disk error while writing stops a restore halfway, as any change of the editor (§6.8): what was restored before it stays, and the state tells;
  - nothing touches the package document. A file restored alone that the manifest no longer lists (it was deleted with its item, §6.10) comes back outside the manifest, and the Book Browser flags it (Misc, `in_manifest: false`). Restoring the package document too, or the whole book, brings its item back. The same goes for an obfuscated font and `encryption.xml`;
  - the answer is `change()`'s: `{result: {restored, added, deleted}, changed, added, renamed, deleted, state}`.

  Like every change of the editor, it is in the working copy only: **Save** writes it into the `.epub`, and **Discard changes** drops it with every other unsaved change. A Save after a whole-book restore gives the `.bak`'s files with the `.bak`'s bytes. The `.bak` stays until the first Save of a later session replaces it.

### 6.18 Split and merge

Sigil's **Split at Cursor** and **Merge** (`BookSplitMerge`, `ApiBookEditorSplitMergeController`, the dialogs in `components/editor/SplitMerge.jsx`). Each one is a change of `BookEditor::change()` (§6.8), with a preview first that writes nothing. Pages and references are changed as text, so every other byte of each file stays as it was.

- **Split at cursor** (**Tools → Split at cursor…**, on an XHTML page of the manifest; not the nav):
  - **The requests**: the dialog writes the pending tabs and asks `POST …/split/preview` `{path, line, column}`, which answers `{path, etag, new_path, line, column, reopened, moved_ids, files, not_well_formed, skipped}`. Its `files` are the other files whose references change: not the two parts, which are written whole. **Split** sends `POST …/split` `{path, etag, line, column}` with the preview's `etag` (`409` when the page changed since: the dialog then asks a new preview).
  - **The cursor**: lines and columns count from 1, the column in UTF-16 units of the line, as CodeMirror counts. The server converts them to a byte offset:
    - it skips the byte order mark and reads `\r\n`, `\r` and `\n` as line breaks, as `EpubText` does;
    - a character outside the BMP counts 2, and a column between its two units means "before it";
    - a line or a column the page does not have is refused.
  - **The two parts**: the text before the cursor stays in the page, which keeps its name and its place in the spine. The rest goes into a new page `<name>_<n>.<extension>` in the same folder, with the first free n from 1, checked as any new name (§6.10).
    - Its manifest item goes right after the page's, with an id made from its file name as new files get one.
    - Its itemref goes right after the page's, non-linear when the page is.
  - **The cut is made in the bytes** (`XhtmlTokenizer`, `XhtmlPageStructure`):
    - a cursor inside a tag, a comment, a CDATA section, a processing instruction or a reference moves to the start of it, and the preview gives the new line and column;
    - the cut must be in the body, with an element or text on each side. The elements still open at the cut do not count: the first part would only have them, empty;
    - the elements open at the cut are closed at the end of the first part, in reverse order. They are opened again at the start of the second part by copying their start tags without their `id` (and without the `name` of an `<a>`), so no id is there twice;
    - the second part is the page's bytes up to `<body` (XML declaration, DOCTYPE, `<html>`, the whole `<head>`), then the `<body>` start tag without its id, the reopened tags, and the rest;
    - when no element is open at the cut (between the elements of the body itself), the white space at the cut is dropped. The first part then gets a line break before `</body>`, the second one after `<body>`;
    - line breaks are the page's (`\r\n` when it has any), and its byte order mark goes into both parts.
  - **Anchors and references**:
    - an id, or the name of an `<a name="…">` (EPUB 2 books link to those), belongs to the part where its start tag is;
    - in every file, a reference to the page whose fragment names an id that moved now points to the new page, with its fragment kept. That includes the nav's table of contents and landmarks, the NCX and the guide (in the package document, changed with DOM as its manifest and spine are);
    - a link without a fragment stays: it leads to the start of the page, which kept the name;
    - inside the page, a `#id` link of the first part to an id that moved becomes `<new page>#id`, and a `#id` link of the second part to an id that stayed becomes `<page>#id`. `EpubLinks::findSameDocument()` finds these links in attributes only: a CSS `url(#…)` names SVG paint servers and filters, which must stay in their document;
    - both parts are checked for well-formedness before anything is written.
  - **Manifest properties**:
    - of the page's `mathml`, `scripted`, `svg` and `switch`, each part keeps those it still needs: an `<svg>`, `<math>`, `<script>` or `<epub:switch>` in it. The new page counts the head it copies (a `<script>` there gives `scripted` to both parts) and the reopened elements;
    - a property whose element the page does not have at all (`scripted` for a form or an `onclick`) gives no hint of where it is needed: both parts keep it;
    - the new page also gets `remote-resources` when the page had it, and no other property.
- **Merge** (in the Book Browser's **Select** mode, **Merge…** for 2 or more checked pages):
  - **The requests**: `POST …/merge/preview` `{paths}` answers `{path, pages: [{path, etag, part_id, id_added}], warnings: [{path, message}], notes: [{path, message}], duplicate_ids: [{id, path, line}], files, not_well_formed, skipped}`. **Merge** sends `POST …/merge` `{files: [{path, etag}]}` with the preview's ETags (`409` for a page changed since: the dialog then asks a new preview).
  - **Pages**: XHTML pages of the spine only (not the nav), at least two, merged in spine order into the first one.
    - The content of each other body goes before the first page's `</body>`, each part on a line of its own, with the white space around the parts dropped.
    - The parts are copied byte for byte, except their line breaks, which become the first page's: a file that mixed them would have them all rewritten at its next write from the editor.
    - Their `<head>`s are dropped.
    - A first page whose body is `<body/>` is refused: it has no end tag to write before.
  - **Part ids**: each part gets an id on the first element child of its body: the id it has, else a new `section-N` used in none of the pages, inserted as ` id="…"` right after the tag name. A body without an element child is refused: a link to it would have nowhere to point.
  - **Warnings** (in the preview, nothing refused). A merged page:
    - links other style sheets than the first page. They are compared resolved, so an href from another folder to the same sheet is the same sheet;
    - has `<style>` blocks or scripts in its head that the first page does not have;
    - has attributes on its `<body>` (`class`, `epub:type`, `style`…; not its id), which are lost;
    - has another `lang`, `xml:lang` or `dir` on its `<html>`.
  - **Namespaces**: a prefix that a merged page declares on its `<html>` or `<body>` (which go) and uses in its body, but that the first page does not declare on its own, is declared on the first page's `<html>`: ` xmlns:prefix="…"` inserted before the `>` of its start tag, every other byte kept. The preview lists each one in `notes`.
  - **Refused**: an id (or an `<a name="…">`) of the bodies in more than one page, since its links would become ambiguous.
    - The first page's `<body>` id counts; a merged `<body>`'s does not, since that body goes.
    - The dialog lists each occurrence as a link to its line.
  - **Also refused, in the preview**, since the first page would not be well-formed:
    - a named entity of a merged body that the first page's DOCTYPE does not allow (§6.9): any but XML's five (`&amp;` `&lt;` `&gt;` `&quot;` `&apos;`) under `<!DOCTYPE html>`, any but XHTML's under an XHTML DOCTYPE. The message names the entity, the page and the line; writing the character itself (Find and replace) lets the merge go on;
    - a prefix that a merged page binds to another namespace than the first page does.
  - **References**:
    - a reference to a merged page without a fragment, or to the id of its `<body>`, becomes `<first page>#<part id>`;
    - one with a fragment becomes `<first page>#fragment`;
    - a merged page of another folder has its own relative references written again from the first page's folder, as a move does;
    - that is in every file: the nav's table of contents and landmarks, the NCX, and the guide of the package document (changed with DOM, as its manifest and spine are). So merging chapter 1 into the title page keeps its `bodymatter` landmark and its `text` guide reference, which point to the part;
    - a guide reference or a landmark that then says what another one says (the same type and the same target, fragment included) is removed: only exact repeats go;
    - links to a place of the same page stay valid, since the ids are unique, and stay `#fragment`s. A merged page's link to the id of its own `<body>`, which goes, becomes `#<part id>`;
    - `encryption.xml` is left to the removal.
  - **Removal**: the merged pages then leave the book as a delete removes them (`BookFileOperations::removeEntries()`, §6.10): the files, their manifest items and their itemrefs. No guide reference or landmark points to them any more (see the references above).
    - The first page's manifest item gets the `mathml`, `scripted`, `svg`, `switch` and `remote-resources` properties of the merged pages.
    - The merged page must be well-formed and at most 8 MB, the largest text file the editor reads.
- **Well-formed first**, as for the rename (§6.10):
  - the pages must be UTF-8 and well-formed, else `422` with `not_well_formed`;
  - so must every XML file whose links change, or whose bytes name one of the pages: the preview lists them in `not_well_formed`, and the change is a `422`;
  - everything is checked before anything is written. The package document is loaded and changed in memory before too (a package document the editor cannot write, not UTF-8 for one, refuses the change with nothing written), and written last. A split adds the new page first, so that a failure on disk leaves the book as it was.
- **The editor page**:
  - both dialogs write the pending tabs and show the preview: for a split, the new name, where the cut moved, the elements reopened and the files whose references change; for a merge, the order, the part ids, the warnings, the notes (the prefixes declared on the first page), and the duplicate ids and files not well-formed as links to their line;
  - a page changed since the preview (`409`) brings a message and a new preview, so the button works again;
  - they apply through `runChange()`: the tab of the page split or merged into reloads, the tabs of the merged pages close, and the new page appears in the Book Browser;
  - a notification then suggests generating the table of contents again (§6.12), with a button that opens it.
- **Readers' anchors** (§5.9) are not updated.
  - The `section_href` of a bookmark, note or position keeps naming the page it was in. The reader searches its text in that section, then in the others, so text that moved into a new page or into another page is found again.
  - After a merge, the `section_href` of a merged page names a file that is gone: the first lookup misses, and the search of the other sections finds the text.
- **References in general**: `EpubReferences::plan()` is the rename's plan made general. A function maps each reference (its file, its target, its fragment) to a new target and fragment. The rename (`planRename()`), the split and the merge use it.

---

## 7. File Manager

`ApiFilesController` mounts the shared CoreBundle `FileManagerTrait` on `/api/libraries/{library}/files/*`, rooted at the library `base_path`.

- **Read** (`ROLE_USER_BOOKS`, the class-level guard): every books user can browse folders and files, inspect metadata, preview, download and read text files (`GET /folders`, `/files`, `/info`, `/meta`, `/direct`, `/preview`, `/text`, `/icons`).
- **Write** (`ROLE_ADMIN_BOOKS`): `ApiFilesController::getFileManagerWriteRole()` returns `ROLE_ADMIN_BOOKS`, which `FileManagerTrait` enforces as the first step of all 10 write actions (`POST /make-folder`, `/make-file`, `/text`, `/rename-folder`, `/rename-file`, `/copy`, `/move`, `/delete-folder`, `/delete-file`, `/upload`). Controllers that do not override `getFileManagerWriteRole()` keep the default (`null`, writable by anyone who can open their file manager).
- **UI**: the `/files` route (`App.jsx`) passes `readOnly={!isBooksAdmin}` (via `useIsBooksAdmin`) to CoreBundle's `FileManager`, hiding add/upload, edit, copy/cut/paste, rename and delete actions for non-admins (and while `/api/me` is loading). Open, preview, download, refresh and parent-folder navigation stay available to everyone.

---

## 8. App Shell and PWA

- `IndexController::index` (`/{path}`, lowest priority, everything except `api/`) renders `templates/index.html.twig`: the `books` Encore entry in an empty `#root`, plus the manifest link.
- `GET /manifest` returns the Web App Manifest: name "Books Valdi", standalone display, portrait, `web+booksvaldi` protocol handler, and three shortcuts (All books, Shelves, Not in shelves at `/library/shelves/none`).

---

## 9. Known Limitations and Oddities

Found by reading the code (2026-12-11, updated on 2026-12-12 for the server-side metadata); the frontend ones were not reproduced in a browser.

**Backend**

- Libraries have no API or admin page, and the frontend hard-wires library `1` (`App.jsx`); `GET /api/libraries` has no caller.
- Only the file routes (`/books/{book}/book.epub`, `/books/{book}/epub`), "Recreate", delete and the shelf edit, delete and books routes check that the book or shelf belongs to the `{library}` of the URL. The other book routes (`GET /books/{book}`, `/metadata`, `/cover`, mark read/unread, position, bookmarks, notes) do not.
- Shelf `name` and `path` are unique across all libraries, so two libraries cannot both have a shelf with the same name or the same folder path.
- The `409` of `POST /books` comes from a query, not from a unique index on (`library_id`, `url`): two requests for the same file at the same moment can both register it.
- Renaming or moving a file on disk breaks its book (`url` is not updated, there is no rescan); the old row keeps working only if the file comes back. The site says so (§4.9), but does not look for the file under its new name.
- An unreachable library is recognised by its folder being gone, unreadable or empty (§4.9). A mount point with something else in it (a file written there while the disk was not mounted) looks like a library whose books are all missing.
- Books registered before the server-side reader keep the values epubjs stored until `books:metadata:refresh` runs (§4.7). epubjs kept only the **first** element of each field; measured on the 846 books of the dev library (2026-12-12):
  - 47 books store an illustrator as `creator`, because the author is not the first `dc:creator`;
  - 18 books whose file tags two different people as authors keep one;
  - in 84 books the stored `identifier` is not the package's `unique-identifier`.

  The server-side extractor fixes all three (§4.2).
- No cover is found for 20 of the 1781 `.epub` files on the dev disk (§4.5). A last rule such as "the first image of the first page of the spine" would cover them, but it would pick a logo in some books, so it is not used.
- Covers are raster images only: a book whose only cover is an SVG has no cover. The `cover` flag follows the media type the manifest declares, and the real bytes are checked only when the cover is served. A cover declared as an image whose bytes are not JPEG, PNG, GIF or WebP is flagged, but its thumbnail and `GET /books/{book}/cover` answer `404`.
- Mercure topic IRIs hard-code `https://books.valdi.ovh/…` (they are identifiers, so they also work on dev); nobody publishes on `…/library/shelves`: creating, renaming or deleting a shelf refreshes only the page that did it.
- The search of "All books" uses `LIKE` on four columns: fine for a personal library of a few thousand books, not indexed. Search, sort and filters of the shelves index and of a shelf page run in the browser, on the whole list.
- "Mark as read" / "Mark as unread" publish nothing: a list sorted or filtered by progress keeps the card where it was until it reloads.
- The "Recent" view of "Add books" sorts by the file's mtime: a file copied with its original date (`cp -p`, `rsync -a`, some unzip tools) shows at its original date, not when it arrived.
- `Book::getBookBookmark()` / `getBookNote()` call `get($userId)` on collections not indexed by user (unused); `Library::addBook()` / `removeBook()` actually handle shelves.
- EPUB editor (§6): font obfuscation is kept as it is in the file: the Metadata drawer refuses a change that would change the fonts' key (§6.12), but an identifier changed by hand in the package document is not checked, and the fonts then no longer de-obfuscate. A text file that is not UTF-8 opens read-only, and its links are neither listed nor updated by a delete or a rename (§6.10). A delete leaves the references to the files it removes (listed first). A rename leaves the references its patterns do not see (§6.10: the strings of `image-set()`, `cite`, `longdesc`...), and the readers' anchors of a file whose new path is longer than 255 characters (a warning of the Save), and does not change the table of contents' labels. The manifest `properties` of a new page (`svg`, `scripted`, `mathml`) are left for the author to add. The Metadata drawer edits the first publisher, description and rights only, and a table of contents written by the TOC drawer loses the markup of its titles and the attributes of its lists (§6.12). A working copy whose folder is removed by hand is extracted again from the file at the next open, losing its changes. The reports (§6.16) read links, ids and classes with patterns, so a page that is not well-formed makes the unused files and classes unsure; a file named where no pattern sees a reference (`image-set()`, `longdesc`, a script) is only "maybe used", but a name a script builds is not seen, nor which CSS rules apply (a font named only by an unused rule counts as used). Of a book with several renditions only the first is followed, and its unused files are unsure. Rules nested in a rule (CSS nesting) are read as declarations of their parent. The cleanup removes rules from the style sheets only, never from the `<style>` elements of the pages. The `.bak` is the only checkpoint, and the first Save of each session replaces it (§6.17). A file restored from it alone does not get its manifest item back, and the files a whole-book restore adds back go at the end of the zip order. Two files are compared by size and CRC-32, not byte for byte.
- Well-formedness and Mend (§6.9): elements nested deeper than libxml's limit of 256 levels ("Excessive depth in document: 256") make a file not well-formed for the check, and Mend cannot repair it. Every tool loads XML with that limit: `LIBXML_PARSEHUGE` would lift it, but also libxml's guard against entity amplification. Mend changes some valid markup it cannot tell from the parser's work: when the file has a `<tbody>` (`<colgroup>`) somewhere, every `<tr>` (`<col>`) written directly in a `<table>` gets one too, and a processing instruction inside `<title>` or `<textarea>` becomes text, as HTML reads it.
- Changing the content of an EPUB can invalidate the CFIs stored for progress, bookmarks and notes. Its stored metadata, cover version and cached thumbnails also stay as they were until "Recreate" or `books:metadata:refresh`; the cover loader reads the cover again on its own only when the stored entry is gone from the file.

**Frontend**

- Search "Current chapter" still searches the whole book (only capped at 50 results); the radio re-runs the search with the previous option.
- The TOC never highlights the current chapter (it selects by `chapter.id`, which is never set).
- Range reader: the cache is FIFO although its comment says LRU; a `200` answer is accepted as a chunk; the top-level object has no `arrayBuffer()` (latent issue for small zips with a comment).
- A bookmark and a highlight on the exact same selection share the overlay key, so one hides the other.
- Anchors (§5.9) find text that moved, not text that changed: a fixed typo inside a highlight makes it lost. A Current View bookmark on a page without text (an illustration) has no text to check.
- A lost bookmark or note is searched again at every open, in every section of the book (each parsed once, read through the range reader): a cost that grows with the book until it is deleted.
- Pick mode outlines only `h1`–`h3` while the click accepts `h1`–`h6`; the font dropdown preview uses ids (`sans_serif`) as font families; switching to/from continuous scroll changes the wheel behaviour only at the next section.
- **File missing** on a card is the answer of the last **Check files**: a file put back in its place, or a "Recreate" after it, does not clear it before the next check.
- Unused files: `displays/BookSection.jsx`, `styles/iframe.css`.
- The Translate action is fixed to Italian (`tl=it`).

---

## 10. API Summary

All routes are on `books.<domain>`; except `/manifest`, `/api/libraries` and the SPA catch-all they are prefixed with `/api/libraries/{library}`. "Admin" = `ROLE_ADMIN_BOOKS`, the rest needs `ROLE_USER_BOOKS`.

| Method | Path | Role | Purpose |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/libraries` | user | All libraries (unused by the UI) |
| `GET` | `/books/all?limit&offset&q&sort&order&status&shelf` | user | One page of the library, searched, filtered and sorted (`BookListQuery`, §4.4): `{books, books_count, total_count}` |
| `GET` | `/books/not-in-shelves` | user | Books without a shelf, grouped by first-level folder: `{groups, books_count}` |
| `GET` | `/books/find-new` | admin | Unregistered `.epub` files, a flat list with folder, size, mtime and the shelf they will join (§4.2) |
| `GET` | `/books/file-status` | admin | "Check files": `{library_available, missing: [ids]}`, the registered books whose file is missing; none when the library cannot be reached (§4.9) |
| `POST` | `/books` | admin | Register a book `{url}`: the server reads its metadata and cover (§4.2). `400` bad path, `404` missing file, `409` already registered, `422` invalid body or unreadable EPUB, `503` library unreachable |
| `GET` | `/books/{book}` | user | Book with metadata (cover URL `books_cover`), progress and `file_status` (§4.9) |
| `PUT` | `/books/{book}` | admin | "Recreate": read metadata and cover from the file again, no body. `404` for a book of another library; `400`/`404`/`422`/`503` from the file as for `POST` |
| `DELETE` | `/books/{book}` | admin | Unregister (file kept); `404` for a book of another library |
| `GET` | `/books/{book}/metadata` | user | All metadata fields, with creators, series and cover URL `books_cover`, and `file_status` (§4.9) |
| `GET` | `/books/{book}/cover` | user | Original cover image, real MIME type, `nosniff` (§4.5); `404` or `503` without the file (§4.9) |
| `GET`/`HEAD` | `/books/{book}/book.epub`, `/books/{book}/epub` | user | The file, with `Range` support; `404` for a book of another library (§5.1) or a missing file, `503` library unreachable (§4.9) |
| `PUT` | `/books/{book}/mark-read`, `/mark-unread` | user | Fraction 1 / 0, position and its anchor cleared |
| `PUT` | `/books/{book}/position` | user | Save progress `{position, current, total, fraction, update, text, prefix, section_href}` (`PositionInput`) |
| `GET`/`POST` | `/books/{book}/bookmarks` | user | List / add the user's bookmarks (`BookmarkInput`, with the anchor) |
| `PUT`/`DELETE` | `/books/{book}/bookmarks/{bookmark}` | user | Move own bookmark or complete its anchor (`BookmarkUpdateInput`, null fields unchanged) / delete it |
| `GET`/`POST` | `/books/{book}/notes` | user | List / add the user's notes (`NoteInput`, with the anchor) |
| `PUT`/`DELETE` | `/books/{book}/notes/{note}` | user | Edit own note: comment, colour, or new CFI and anchor (`NoteUpdateInput`, null fields unchanged) / delete it |
| `GET` | `/shelves` | user | The shelves index with counts, progress and covers, plus "not in shelves" (§4.3) |
| `POST` | `/shelves` | admin | Create `{path, name}` and attach the books under it; `400`, `404`, `409`, `422` (§4.3) |
| `PUT`/`DELETE` | `/shelves/{shelf}` | admin | Rename (`409` for a name in use) / delete; `404` for a shelf of another library |
| `GET` | `/shelves/{shelf}/books?withSubShelves` | user | Books grouped by sub-folder: `{shelf, groups, books_count}` |
| `POST` | `/books/{book}/editor` | admin | Open the EPUB editor: extract the book into a working copy, or take up its session; answers the state (§6.1). `422` DRM or unsafe zip, `404` missing file, `503` library unreachable |
| `GET` | `/books/{book}/editor` | admin | State of the session: files by group, modified, `source_changed`, `package_error`, `without_anchor`; `404` when not open |
| `DELETE` | `/books/{book}/editor` | admin | Discard changes: remove the working copy and the session (§6.4) |
| `POST` | `/books/{book}/editor/close` | admin | Remove the session if it has nothing to save: `{closed}` |
| `POST` | `/books/{book}/editor/save` | admin | Rebuild the `.epub` from the working copy `{overwrite}`: `{state, warnings, saved}`; `409` `source_changed`, `422` broken package (§6.3) |
| `GET` | `/books/{book}/editor/files/{path}` | admin | A file of the working copy, its media type, CSP, `nosniff`, `no-cache`, `ETag` (§6.2) |
| `GET` | `/books/{book}/editor/preview/{path}` | admin | The same for the preview iframe, obfuscated fonts de-obfuscated (§6.7) |
| `PUT` | `/books/{book}/editor/files/{path}` | admin | Write a text file `{content}` with `If-Match`: `{etag}`; `428` without it, `409` `etag_mismatch`, `422` not a text file |
| `GET` | `/books/{book}/editor/problems` | admin | Well-formedness of every XML-based file, and a few package checks (§6.9): `{problems, checked, not_well_formed, skipped}` |
| `POST` | `/books/{book}/editor/mend/preview` | admin | Mend's preview `{paths}` (none: every XHTML file not well-formed), nothing written: `{files: [{path, etag, original, mended}], skipped}` |
| `POST` | `/books/{book}/editor/mend` | admin | Mend written `{files: [{path, etag}]}`, only for the files still as previewed: `{result: {mended, skipped}, changed, state}` |
| `POST` | `/books/{book}/editor/add` | admin | Add files (multipart `files[]`, `paths[]`, `after`): manifest items, pages in the spine (§6.10): `{result: {added}, changed, added, renamed, deleted, state}`; `422` a name or a kind refused, files that did not arrive |
| `POST` | `/books/{book}/editor/add/xhtml` | admin | A new page from a template of the book's version `{path, after}`: `{result: {added}, ...}` |
| `POST` | `/books/{book}/editor/delete/preview` | admin | What deleting `{paths}` leaves, nothing changed: `{files, references: [{path, line, href, target}], skipped}` |
| `POST` | `/books/{book}/editor/delete` | admin | Delete `{paths}` with their manifest items, itemrefs, guide, landmarks, cover marks: `{result: {deleted, warnings}, ...}`; `422` a file the book needs |
| `POST` | `/books/{book}/editor/rename/preview` | admin | What renaming `{renames: [{from, to}]}` changes, nothing written: `{renames, files: [{path, references}], not_well_formed, skipped}` |
| `POST` | `/books/{book}/editor/rename` | admin | Rename or move with every reference updated: `{result: {renamed, files}, ...}`; `422` with `not_well_formed` |
| `PUT` | `/books/{book}/editor/spine` | admin | The spine in its new order `{spine: [{path, linear}]}`: `{result: {spine}, ...}` |
| `PUT` | `/books/{book}/editor/cover` | admin | The image `{path}` becomes the cover: `{result: {cover}, ...}` |
| `POST` | `/books/{book}/editor/split/preview` | admin | What splitting `{path, line, column}` at the cursor would do, nothing written: `{path, etag, new_path, line, column, reopened, moved_ids, files, not_well_formed, skipped}`; `422` with `not_well_formed` for a page not well-formed or not UTF-8 (§6.18) |
| `POST` | `/books/{book}/editor/split` | admin | Split `{path, etag, line, column}`: `{result: {path, new_path, files}, changed, added, renamed, deleted, state}`; `409` `etag_mismatch`, `422` a cursor where nothing can be cut, or with `not_well_formed` |
| `POST` | `/books/{book}/editor/merge/preview` | admin | What merging `{paths}` would do, nothing written: `{path, pages: [{path, etag, part_id, id_added}], warnings, notes, duplicate_ids, files, not_well_formed, skipped}`; `422` an entity the first page cannot use, a prefix bound to two namespaces |
| `POST` | `/books/{book}/editor/merge` | admin | Merge `{files: [{path, etag}]}` into the first in spine order: `{result: {path, merged, files, warnings}, changed, deleted, ...}`; `409` `etag_mismatch`, `422` ids in more than one page, an entity the first page cannot use, a prefix bound to two namespaces, or with `not_well_formed` |
| `POST` | `/books/{book}/editor/search` | admin | Find and replace dry run `{find, replace, regex, scope, path, case_sensitive, dot_all, minimal, whole_words}` (`EditorSearchInput`): `{matches, total, capped, files, searched, skipped}`; `422` invalid pattern, or a current file that is not text (§6.11) |
| `POST` | `/books/{book}/editor/replace` | admin | Replace, all or nothing `{search, files: [{path, etag, skip}]}` (`EditorReplaceInput`): `{result: {replaced, files}, changed, state}`; `409` `etag_mismatch` a file changed since the search, `422` invalid pattern or a file that cannot be replaced |
| `GET` | `/books/{book}/editor/metadata` | admin | The metadata of the package document of the working copy, with the index of each element and the `etag` of the file (§6.12) |
| `PUT` | `/books/{book}/editor/metadata` | admin | Write them (`EditorMetadataInput`): `{result, changed, state}`; `409` `etag_mismatch`, `422` a format, the unique identifier removed, a font key changed, the unique identifier changed while the NCX that repeats it cannot be loaded, a package that does not parse |
| `GET` | `/books/{book}/editor/toc` | admin | The table of contents from the nav (or the NCX): `{etag, source, nav, ncx, entries, warnings}` (§6.12) |
| `POST` | `/books/{book}/editor/toc/generate` | admin | The headings h1–h6 of the spine's pages as a proposal, nothing written: `{headings, skipped}` |
| `GET` | `/books/{book}/editor/toc/anchors/{path}` | admin | The ids of a page (tag, beginning of the text), to choose a target: `{path, anchors, truncated}` |
| `PUT` | `/books/{book}/editor/toc` | admin | Write the nav and the NCX, and the ids of the headings (`EditorTocInput`): `{result: {toc, ids_added, warnings}, changed, state}`; `409` `etag_mismatch`, `422` an entry, a heading that changed, a book with neither nav nor NCX |
| `POST` | `/books/{book}/editor/epubcheck` | admin | Queue an EPUBCheck run of the working copy, or answer the one queued or running: `202` with the run, as `GET` answers it (§6.13). `404` not open in the editor, `422` EPUBCheck not installed |
| `GET` | `/books/{book}/editor/epubcheck` | admin | The EPUBCheck run: `{available, status, queued_at, started_at, finished_at, stale, error, version, counts, problems, changed}`, status `none` before the first (§6.13) |
| `GET` | `/books/{book}/editor/reports` | admin | The reports of the working copy (§6.16): `{links: {broken, not_checked}, files: {available, reason, certain, unused, maybe_used, unread}, classes: {unused, undefined, defined, used, certain, unread, style_problems, removable_rules}, scripts, inline_scripts, skipped, not_well_formed, checked}` |
| `POST` | `/books/{book}/editor/reports/css-cleanup/preview` | admin | The style sheets without their unused rules, nothing written: `{files: [{path, etag, cleaned_etag, original, cleaned, removed: [{selector, line}]}], skipped, scripts}`; `422` while a page cannot be read or is not well-formed |
| `POST` | `/books/{book}/editor/reports/css-cleanup` | admin | The unused rules removed `{files: [{path, etag, cleaned_etag}]}` (`EditorCssCleanupInput`), only from the style sheets still as previewed and whose cleanup is still the one shown: `{result: {cleaned, skipped}, changed, state}`; `422` as the preview |
| `GET` | `/books/{book}/editor/backup` | admin | The `.bak` against the working copy (§6.17): `{exists, name, size, modified, files: [{path, backup_path, status, size, backup_size, text}], identical}`; `404` not open in the editor, `422` a `.bak` that cannot be read safely |
| `GET` | `/books/{book}/editor/backup/files/{path}` | admin | A file of the `.bak` as it is, with the headers of `/files/{path}` (media type, CSP, `nosniff`, `no-cache`, `ETag`); `404` a name the `.bak` does not have |
| `POST` | `/books/{book}/editor/backup/restore` | admin | Restore `{paths}` or `{all: true}` (`EditorRestoreInput`) into the working copy: `{result: {restored, added, deleted}, changed, added, renamed, deleted, state}`; `404` a path the `.bak` does not have, `422` no `.bak`, a `.bak` that cannot be read safely, a file too large, a name or a limit refused |
| `GET` / `POST` | `/files/*` | user (read) / admin (write) | CoreBundle file manager on the library folder (§7) |
| `GET` | `/manifest` | user | PWA manifest |

Console: `books:metadata:refresh [--book=ID] [--dry-run]` reads the books again from their files (§4.7).

---

## 11. Testing

`php bin/phpunit tests/BooksBundle` runs without a database, like the rest of the suite. EPUB files are built on the fly in a temporary folder by `tests/BooksBundle/Epub/EpubFixture.php` (a real zip, `mimetype` first, the package document wherever the test puts it).

| Test | Covers |
| :--- | :--- |
| `Service/Epub/EpubMetadataExtractorTest` | Every extraction rule of §4.2 on EPUB 2 and EPUB 3 fixtures (refines and `opf:` attributes in both versions, `display-seq`, `unique-identifier`, title types, dates with events, series and collections, the four cover rules, raster-only covers, URL-encoded and dangling hrefs, BOM, OPF in a folder or at the root), the date parsers (partial, unpadded, impossible and Calibre dates, time zones), and unreadable files (no container, malformed or empty OPF, oversized entries) |
| `Model/Epub/EpubArchiveTest`, `EpubPackageTest` | Size cap, case-insensitive lookup, CRC; href resolution |
| `Service/BookFileLocatorTest` | `..` / `.` segments, backslashes, NUL bytes, links leading out of the library, names with two dots; a library folder gone or empty told apart from a missing file, `status()`, `findMissing()` |
| `Service/BookMetadataUpdaterTest` | Filling new metadata, no change on a second read (dates and JSON as Doctrine and MySQL give them back), `preview()` changing nothing, thumbnails removed only when the cover changes or on "Recreate" |
| `Service/BookCoverLoaderTest` | Bytes checked whatever the manifest declares (a PNG declared as JPEG, a non-image) |
| `Service/BookUpdatePublisherTest` | Mercure topics and payloads |
| `Service/BooksTopicProviderTest` | The two URI templates of the site's Mercure cookie, the role, and that they cover every list topic |
| `Command/BooksMetadataRefreshCommandTest` | `--dry-run` writes and publishes nothing, a bad file does not stop the others and makes the command fail, `--book` |
| `Command/BooksCoversWarmupCommandTest` | Both filters by default in id order, `--filter` (repeated, unknown refused), cached images counted apart, `--force`, a broken cover does not stop the others and makes the command fail, `--book` (unknown, no cover), the entity manager cleared every 50 books |
| `Controller/ApiBooksAddControllerTest` | "Add book" (400, 404, 409, 422, 503, success with the shelf of the library), "Recreate", the file routes and the library check, `BookAddInput` validation. The actions are called directly: a `WebTestCase` would need a database for `#[MapEntity]` |
| `Controller/ApiBooksFileStatusTest` | "Check files" (the missing ids, none when the library folder is gone or empty, admins only, the route not taken for a book), `file_status` of a single book in the reader's and the drawer's routes, the cover's `404` and `503` with their message |
| `Entity/BookMetadataTest` | `modified` stored in UTC, `publication` serialized as `Y-m-d` |
| `Controller/ApiBooksAnnotationsControllerTest` | Bookmarks, notes and position with their anchors (§5.9): add, move, ownership checks, `update: false`, mark read/unread clearing the anchor |
| `Model/Api/AnnotationInputValidationTest` | The five DTOs of bookmarks, notes and position: boundaries, colours, fractions, lengths |
| `Entity/TextAnchorTest` | Anchor fields and their serialization (`section_href`, no `section_index`), snake_case input |
| `Repository/BookProgressRepositoryTest`, `BookNoteRepositoryTest`, `BookBookmarkRepositoryTest` | The progress lookup's and the note and bookmark lists' DQL compile against the mapping |
| `Repository/BookRepositoryTest` | The "All books" query for every sort and direction, with every status, shelf and search filter: the three queries (page, filtered count, library count), the ORDER BY with the id tie-break, the user in the join condition and never in the WHERE (also in the compiled SQL), the bound parameters, escaped `%` / `_` / `\` in the search, the 8-word cap, no Doctrine deprecation; the shelf, "not in shelves", shelf-statistics, books-with-a-cover and file-paths queries compile. The repository keeps string literals out of its DQL, since compiling one would need a database connection |
| `Model/Api/BookListQueryTest` | `BookListQuery` validation (limits, order, shelf id or `none`, no trailing line break), `terms()`, `direction()`, `isFiltered()`; binding through the real `RequestPayloadValueResolver` with the attribute of the controller: defaults on an empty query string, strings to ints and enums, `400` for invalid values |
| `Service/BookFolderGrouperTest` | Groups of a shelf and of the library root: root group first, natural order, no empty group, deeper paths, books outside the base folder |
| `Service/ShelfSummaryBuilderTest` | Shelf summaries: counts, `last_read` ignoring a progress at the start, `last_added`, the cover of the first book that has one, folder counts, empty shelves, order kept; `BookCoverUrlGenerator` |
| `Controller/ApiBooksFindNewTest` | `find-new` on a temporary library: the flat list, registered and non-EPUB files left out, `.EPUB` kept, folders, the shelf of the first-level folder, size and mtime in RFC 3339 UTC |
| `Service/Editor/EpubWorkspaceTest` | Extraction: zip order, sizes and sha1, a second extraction replacing the first, unsafe names, a file and a folder with one name, zip-encrypted entries, too many or too large entries (nothing left behind), CP437 names; the working copy's name lookup (exact, NFC, other case, never an unknown name), atomic writes, modified files, snapshots, the read cap |
| `Service/Editor/EpubPackerTest` | An unchanged copy rebuilt with the same entries, order and bytes; `mimetype` first, stored, exact, checked on the raw bytes (also from a bad original); stored versus deflated entries; `.bak` and `0664`; no temporary file left after a failure; the check refusing a deflated `mimetype` or other entries |
| `Service/Editor/EpubTreeBuilderTest` | The spine read with `linear`; Sigil's groups and order; files outside the manifest; a copy without a readable package; obfuscated fonts and DRM in `encryption.xml` |
| `Service/Editor/EpubWorkingCopyListTest` | The list of entries through add, remove and rename (§6.1): place in zip order, baseline, first original name, renamed back, removed names (an added file leaves none, a renamed one its original, a name taken by another file stays removed), the change count, what one change did, the written names following a rename, the snapshot; every rule of a new name (the extraction's, OCF characters with the C1 controls and letters beyond ASCII accepted, `META-INF`, collisions exact, NFC and in another case, file and folder in any letter case, a folder in another case allowed, a renamed file inside itself or named as its folder); the disk checked before a rename (a stray file or folder); the tree's `added`, `original`, `nav`, `cover` and real size; the default folders |
| `Service/Editor/BookFileOperationsTest` | The file operations (§6.10) on an EPUB 2 (`FileOperationsBook`: guide, meta cover, NCX, byte order mark and mixed line breaks, `&nbsp;`, URL-encoded and XML-escaped names) and an EPUB 3: rename and move with every reference (OPF, guide, NCX, XHTML, `srcset`, `<style>`, `style`, CSS `url()` quoted or not, `@import`, `<?xml-stylesheet?>`, CSS escapes and a `"/*"` string, `encryption.xml`), fragments, the moved file's own links, byte for byte, names with `& ' ( )` escaped for each place, the preview, the refusal while a file is not well-formed (one to change, one whose broken tag hides the reference, a page that moves), the renames refused, also those that would fail on disk, before any reference is written (preview too); delete with its preview (the references left, not the landmarks that go), manifest, spine, guide, meta cover, landmarks, the NCX of an EPUB 3 and the `toc`, `encryption.xml`, the files refused, the last pages of the spine refused (not in a spine already without pages); add (ids, media types, itemrefs after a page), the limits, a file and a folder with one name in either order, new pages of both versions; spine order and linear, a page of another media type already in the spine, the itemrefs the page cannot send kept in place; the cover of both versions. Through Save: the zip's entries and order, `mimetype` first, the session's list reset, the anchors renamed at Save only (not at Discard), a failure as a warning; undone operations leaving nothing to save or close; the list stored when a change fails halfway |
| `Model/Epub/EpubLinksTest` | The references of a page (nothing from the DOCTYPE, `<script>`, comments, CDATA, links to the page itself, sites, mail or `data:`; `srcset`, `style`, `xlink:href`, `poster`, `data`, queries and fragments), of a style sheet (escapes, strings holding `/*`, values of hundreds of KB with and without PCRE's JIT) and of `encryption.xml`, `<?xml-stylesheet?>`, a pattern failure not taken for "no reference", the links to places of the page itself (`findSameDocument()`: attributes only, not a bare `#` nor a CSS `url(#…)`), and a new href escaped for each place |
| `Controller/ApiBookEditorFilesControllerTest`, `Model/Api/EditorAddFilesInputTest` | The file operation routes: paths and methods, what each passes on, the upload (files and paths matched, a file that did not arrive), `422` with `not_well_formed`, another library's book, the bodies' validation; the multipart body bound by the real resolver |
| `Service/Editor/BookEditorTest` | Open (taken up again, row or folder set right, DRM refused), read with ETag and NFC names, writes (`etag_mismatch`, text only, `mimetype` never, one Mercure update for the first change), Save (rebuilt file, first `.bak` only, metadata read again, `source_changed` unless overwrite, a broken package leaving the book untouched, a failing hub), Discard, Close, a change written back |
| `Model/Epub/EpubFontObfuscationTest` | IDPF and Adobe de-obfuscation (key from the unique identifier without white space, or the first UUID identifier; only the first 1040 / 1024 bytes), nothing changed without a key or for another algorithm |
| `Controller/ApiBookEditorControllerTest` | Another library's book, the exceptions as `400`/`404`/`409` (with its reason)/`422`/`503`, a `422` naming the book's file without the server's folders (an `EpubArchive` message), `428` without `If-Match`, ETag parsing, file headers (media type, CSP, `nosniff`, `no-cache`, `ETag`) and `304` |
| `Model/Epub/EpubTextTest`, `Service/Editor/BookEditorTest` (`change()`, `inspect()`) | The text of a file for the changes made on the server (§6.8): `\n` and no byte order mark, both put back by `encode()`, no text for bytes that are not UTF-8; a change over several files answers the files written with their ETags, marks the session and tells the library once, a change that writes nothing leaves the session as it was, and both need a session |
| `Service/Editor/XmlWellFormednessCheckerTest`, `XhtmlMenderTest`, `LineDiffTest` | The check (§6.9): libxml's first fatal error and namespace errors, named entities only under an XHTML DOCTYPE, lines and columns in the editor's units (accented, CJK and astral characters, a byte order mark, CRLF), no DTD or external entity loaded and libxml's settings restored, libxml's depth limit; Mend: what it keeps (prolog, namespaces, `epub:type`, SVG, MathML, `<style>`, `<br></br>`, processing instructions, the line break after `<pre>` and `<textarea>`, a table without `<tbody>` or `<colgroup>`), what it repairs and what it refuses (also a text PCRE stops on without JIT; one past JIT's stack prepared again without it), a nesting too deep for the serializer not an error, the file's own lines kept where they are equivalent; the line diff against a brute-force longest common subsequence |
| `Service/Editor/BookWellFormednessTest`, `Controller/ApiBookEditorProblemsControllerTest` | The problems of a whole book and the package checks, Mend's preview, Mend written only for the files still as previewed (byte order mark and CRLF kept), the routes |
| `Model/Epub/EpubXmlFileTest` | XML files changed on the server: written only when they changed, with their declaration, byte order mark, line breaks and final line break, and their own lines but those the change rewrites (`" />"`, character references); files that are not UTF-8 or not well-formed refused; a declaration naming another encoding read as UTF-8 and written with `utf-8` (not written when unchanged); `relativeHref()` the inverse of `resolveHref()`, with `./` before a first segment with a colon |
| `Model/Epub/EpubSearchPatternTest` | Normal mode as typed, case folding, regex groups and escapes in the replacement (unmatched group empty), `^`/`$` per line, dot-all, minimal match, whole words, invalid patterns as an `EditorException` with PCRE's message and no warning, a lone trailing backslash, the U+0001 delimiter, whole words around `\Q…`, `(*ANYCRLF)` and the refused `(?x)` comment, a run PCRE stops, a run past JIT's stack made again without JIT, empty matches |
| `Service/Editor/BookFindReplaceTest` | The dry run on the real workspace (spine order, lines, UTF-16 columns, context cut on whole characters, ETags, the cap with every match counted), each scope also without a package that parses, case/regex/dot-all, Replace through `change()` with groups, unticked matches, byte order mark and CRLF kept, no write when nothing changes, all or nothing on a `409` or a file that cannot be replaced, files that are not UTF-8 or over 8 MB skipped, an invalid pattern refused before any file is read |
| `Controller/ApiBookEditorSearchControllerTest` | Another library's book, the JSON answers, `409` with its reason, `404`/`422`, an invalid pattern as a `422` through the real service, the bodies bound by the real `RequestPayloadValueResolver` (snake_case, scope, nested files with skip; `422` for what the DTOs refuse) |
| `Service/Editor/EpubMetadataEditorTest`, `EpubTocEditorTest`, `Model/Epub/EpubXhtmlPageTest` | The metadata written in place (§6.12: EPUB 2 attributes and EPUB 3 refines, creators reordered with their refinements, unknown metadata kept, `dcterms:modified`, the unique identifier and the fonts' key protected, a new unique identifier in the NCX's `dtb:uid` or refused when the NCX cannot be loaded, values trimmed as JavaScript trims them so an untouched form writes nothing, dates that exist, a series index without its series removed) on `MetadataBooks`; the table of contents read from the nav (its list also inside a wrapper, titles with markup reported) or the NCX, generated from the headings, written to both, heading ids added by a text edit (byte order mark, CRLF and `&nbsp;` kept, no duplicate id) on `TocBooks` |
| `Controller/ApiBookEditorMetadataTocControllerTest`, `Model/Api/EditorMetadataTocInputTest` | The metadata and table of contents routes on a working copy, `409` on a changed package document, the NCX in `changed` with the package document when the unique identifier changes, the bodies bound by the real `RequestPayloadValueResolver` (names and values that are only white space, `U+3000` included, refused) |
| EPUBCheck (§6.13), without Java or EPUBCheck | `Model/EpubCheck/EpubCheckReportTest` (the report of EPUBCheck 5.4.0, `Service/Editor/EpubCheck/epubcheck-5.4.0-report.json`), `EpubCheckProblemMapperTest` (paths, severities, the counted occurrences, the order), `JavaEpubCheckRunnerTest` (a shell script in place of Java: the command, a report whatever the exit code, out of memory, no report, the time limit, nothing installed), `BookEpubCheckerTest` (start, the handler with a fake runner: queued, running, done, failed, time limit, a run folder that cannot be created, an earlier one that cannot be removed, a run that cannot be stored, stale runs replaced, replaced or repeated messages, a working copy discarded, `changed`), `Message/RunEpubCheckMessageRoutingTest` (the message goes to the `books_editor` queue), `Controller/ApiBookEditorEpubCheckControllerTest` (`202`, `404`, `422` with its reason) |
| `Service/Editor/BookReportsTest` | The reports on `ReportsBook` (EPUB 3) and `FileOperationsBook` (EPUB 2): broken links (a missing file, a fragment the page lacks, a link of a page to itself, an `<a name>`; `#top`, an EPUB CFI, a site, comments and scripts left out) at the editor's line and column (byte order mark, CRLF, an emoji), fragments of a page not well-formed not checked, the cap; unused files (spine, nav, NCX by its media type, cover, guide, fallback, media overlay and its audio, a font through `@import`, `<meta name="cover">` and the spine's `toc` in EPUB 2; a file used only by unused files, a link to itself no use; `mimetype`, `META-INF` and the package document never listed), unsure when a used file is not UTF-8, not well-formed or declares entities of its own, when a spine item cannot be read and when the book has other renditions, sure when only an unused one is not read, none without a package that parses; maybe used when a used file names it without a reference (`image-set()`, `longdesc`, a script, in any letter case); a spine item in XML read as a page (its classes, its fragments); unused and undefined classes (style sheets, `<style>`, `@media`, `:not()`, selector lists, SVG), unsure with a page not read, style sheets read with errors at their line; the scripts, inline ones too. The cleanup: the preview writes nothing and names the scripts, only the style sheets still as previewed and whose cleanup is the one shown are written (never a `<style>`), byte order mark and CRLF and lone CR kept byte for byte, nothing while a page is not well-formed or a spine item cannot be read, the rules a spine item in XML uses kept, a style sheet read with errors left as it is |
| `Model/Epub/EpubCssTest` | The CSS reader: rules and their offsets, selector lists split at top-level commas, escaped class names (`\:`, `\31 0`, `\0`, non-ASCII, `--`), what is no class (an escaped dot, a number, an attribute value, strings, comments), strings and comments holding `{`, `}` and `,`, an unquoted `url()` holding braces, functional pseudo-classes mentioning without requiring, `[class~=x]`, `@media`/`@supports` nested, `@font-face`/`@page`/`@keyframes` without selectors, `<!--`/`-->` and a byte order mark, the errors CSS reads, nothing refused. The removal: byte for byte (byte order mark, comment, CRLF, mixed line breaks, the first and the last rule), neighbours as one stretch, blocks left empty removed (nested; not with a comment, not `@layer`, not one empty already), the rules that stay (`:not()`, `:is()`, a selector of the list without unused classes, attribute selectors, no selector, anything before the last `@import` or `@namespace`) |
| `Model/Epub/EpubPageMarkupTest` | The ids (`id`, `xml:id`, `<a name>`), class words and their offsets (a character reference for a space), links to itself (`href`, `xlink:href`, white space before `#`), `<style>` ranges and their CDATA markers blanked to the same length, inline scripts with code (not empty ones); nothing from comments, CDATA, scripts or the DOCTYPE; `EpubTextPositions` (byte order mark, CRLF, lone CR, an emoji, past the end; positions along a long line asked in order and shuffled) |
| `Controller/ApiBookEditorReportsControllerTest` | The routes, the answers passed through, another library's book and no session `404`; the cleanup routes, a refused cleanup as a `422` with its reason, `EditorCssCleanupInput` validation (`cleaned_etag` required) |
| `Service/Editor/BookBackupTest` | The `.bak` (§6.17) on `EditorBook` with the real editor: no `.bak` yet; the three statuses and the identical files (same size, other bytes: changed), `mimetype` left out; names paired by the lookup one to one (another letter case, NFD, `a.css` and `A.css`); a `.bak` refused for unsafe or absolute names, a file and a folder with one name, a name twice, an encrypted entry, too many entries, or not a zip; one file by the lookup with the media type of the `.bak`'s package, `404`s; a file restored to its bytes of the last save is no change (and a second restore writes nothing); a file deleted in the session comes back with its baseline from the `.epub` (no change), with other bytes as one changed file, as an added file when the `.epub` changed on disk; `META-INF/encryption.xml` and a name with `:` restored, outside the manifest; a stray file on disk refusing the restore before anything is written; the 10,000-file limit; a damaged entry (CRC) refusing the restore before anything is changed; files renamed in the session (two chapters swapped, a file renamed onto a deleted name) coming back without a rename, alone under the `.bak`'s name; a folder of files deleted first becoming a file, not with a stray file in it; the whole book restored in an unsaved session (renamed, deleted, added and changed files: nothing left to save), and restored after a Save, then saved: the `.epub` has the `.bak`'s files with the `.bak`'s bytes, and the `.bak` stays |
| `Controller/ApiBookEditorBackupControllerTest` | The `.bak` routes: paths and methods, the answers passed on, a file of the `.bak` with the headers of the working copy's files and `304` (also with a proxy's ETag), `404`/`422` with their message, another library's book; the restore body bound by the real `RequestPayloadValueResolver` (paths or all, one or the other; `422` for neither, both, an empty path, a path that is not a string) |
| `Service/Editor/BookSplitMergeTest` | Split and merge (§6.18) on `SplitMergeBook`, an EPUB 3 with a nav (table of contents and landmarks), an NCX, a guide, a page with a byte order mark and `\r\n`, and a page in another folder. Split in nested elements: closed and opened again without their ids, byte for byte. Also: an emoji before the cursor; the links of the other files, the nav, the NCX and the guide with moved and unmoved fragments; `#id` links in both parts; the manifest item, itemref (non-linear) and `svg` property of the new page, and a guide reference that follows its id. `scripted` with a `<script>` in the first part (that part only), in the head (both parts), or none (both parts). A cursor inside a tag, a comment, a reference or an astral character. A cut between elements of the body, and the next free name. Refused: the head, nothing before, nothing after, a line or column past the end, the nav, a style sheet, not UTF-8, not well-formed, a changed ETag, a file naming the page that is not well-formed (nothing written). Merge in spine order of a page of another folder: the part id added, links with and without a fragment and to the `<body>`'s id, the moved page's own links (`#n3` kept, `#<body id>` to the part), manifest and spine after it, the guide and the landmark following it, the property passed on, the head warnings. An id kept and `\r\n` taken from the first page; guide references and landmarks that end up saying the same dropped. A prefix the first page lacks declared on its `<html>` (a note); a prefix bound to two namespaces and `&nbsp;` under `<!DOCTYPE html>` refused, `&nbsp;` merged under an XHTML 1.1 DOCTYPE. A package document that is not UTF-8: split and merge refused with nothing written. Ids in more than one page listed with their lines and refused. Refused: one page, twice the same, the nav, a page out of the spine, a body without an element, a style sheet, a changed ETag, a page not well-formed. The cursor converted to a byte offset and back (byte order mark, `\r\n`, a lone `\r`, an astral character, past the end) |
| `Model/Epub/XhtmlPageStructureTest` | The tokens of a page (DOCTYPE with an internal subset, markup in comments and CDATA sections, a `>` in an attribute value, references, a prefixed empty element), attributes removed byte for byte, the body, its anchors (ids, `<a name>`), its first child, the head's style sheets, `<style>` and scripts. A cut: the open elements, content on each side, moved out of a reference or a comment, not in the body. Markup that cannot be read |
| `Controller/ApiBookEditorSplitMergeControllerTest` | The split and merge routes: paths and methods, what each passes on, `422` with `not_well_formed`, `409` with its reason, `404`, another library's book. The bodies bound by the real `RequestPayloadValueResolver`, and what the DTOs refuse (no ETag, line or column 0, a single page) |
| `Normalizer/BookNormalizerTest`, `Repository/BookEditSessionRepositoryTest` | `edit_dirty` in `book:list` only, one query per list; `file_status` only when the controller gives it; the session DQL (flag-only update, dirty ids, annotations without anchor per kind, the anchors of renamed files in one `CASE` update per table, a new name too long for the column left out and named) compiling without deprecation |
| `Controller/ApiShelvesControllerTest` | Add (`400`, `404`, both `409`s, normalized path and trimmed name, books attached), edit and delete (`409`, `404` for another library), the grouped books, the index, and the JSON of the real serializer (with `edit_dirty`) |
| `Controller/ApiFilesControllerTest` | Reflection sweep of every non-GET action of `FileManagerTrait`: Books refuses `ROLE_USER_BOOKS` without `ROLE_ADMIN_BOOKS` and leaves the disk untouched, allows `ROLE_ADMIN_BOOKS` to write and `ROLE_USER_BOOKS` to read; Anime series, Anime films and Videos remain writable for their regular user roles |

The tools that run in the browser only have no automated test (the project has no JavaScript test runner): the preview's reader theme and sync (§6.7), Reformat (§6.14) and the spell check (§6.15) were tried in Chrome on the dev site. Reformat's check was also run under Node with jsdom on the 198 files of §6.14.

`tests/CoreBundle/Doctrine/MigrationsTransactionalModeTest` checks that migration `Version20261212160000` (DDL plus row updates) is not transactional, nor `Version20261213120000` (the `removed` column of the editor sessions).
