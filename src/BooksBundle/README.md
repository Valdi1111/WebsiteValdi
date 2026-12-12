# Books Bundle (`BooksBundle`) — Feature Guide

The **`BooksBundle`** serves `books.<domain>`. It is a personal **EPUB library and reader**: `.epub` files live in folders on disk (one or more **libraries**), the admin registers them in the database, groups them in **shelves** that mirror the folders, and every user reads them in the browser with a **foliate-js** reader that keeps per-user **progress**, **bookmarks** and **notes/highlights** on the server.

---

## 1. Feature Overview

| Feature | Details |
| :--- | :--- |
| **Libraries** | Folders on disk registered in the `library` table. The frontend always works on library `1` |
| **Book registration** | The admin picks `.epub` files found on disk that are not registered yet. The server reads the metadata (every creator and contributor with its role, series, dates) and finds the cover in the file itself; the browser only sends the path |
| **Metadata refresh** | `books:metadata:refresh` reads every registered book again from its file and shows what changes, with a dry run (§4.7) |
| **Shelves** | A shelf is a folder of the library with a name. Books are attached by path; the sub-folders of a shelf become tabs |
| **Library views** | All books (recently read first), Shelves, Not in shelves; pages of 20 with "load more"; live refresh through Mercure |
| **Covers** | Found in the EPUB package (four rules, raster images only), checked by their bytes, resized to WebP and cached by LiipImagine; the URL changes when the cover changes |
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

The UI is **not role-aware**: "Add book", "Recreate", "Delete" (in the "…" menu and in the book detail drawer) and the shelf buttons are shown to every user, and a user without `ROLE_ADMIN_BOOKS` gets the backend's error toast.

---

## 2. Configuration

| Item | Where | Meaning |
| :--- | :--- | :--- |
| `books.domain_name` | `config/packages/books.yaml` (`books.%domain_name%`) | Host of every route of the bundle (`config/routing.yaml`, `host:`); also the Twig global `books_domain_name` |
| Libraries | `library` table (no API, no admin page: rows are inserted by hand) | `name` and `base_path` (absolute folder on disk), both unique. Paths of books are stored relative to `base_path` |
| Cover thumbnails | `config/packages/liip_imagine.yaml` | Filter sets `books_thumb` (300×450, WebP q75) and `books_cover` (600×900, WebP q80), both read through the `books.book_cover_loader` data loader (§4.5) |
| Real-time updates | Mercure hub (`config/packages/mercure.yaml`, shared) | Private updates on the topics of `Model/Channel` (§4.4) |
| `.env` | `###> books-bundle ###` block | Empty: the bundle has no environment variables |
| PHP extensions | `composer.json` | `zip` (the EPUB archive), `dom` and `libxml` (the package document), `fileinfo` (the format check of the covers). No library reads the EPUB files: the bundle has its own reader (§4.2) |

**Roles** (stored in the `role` table, created by migrations `Version20250928113435` / `Version20250928115849`): `ROLE_USER_BOOKS` (implies `ROLE_USER`) opens the site, lists and reads books and keeps the user's own progress, bookmarks and notes; `ROLE_ADMIN_BOOKS` (implies `ROLE_USER_BOOKS`) adds, re-reads and removes books, manages shelves and can open any file of a library by path (§5.1).

---

## 3. Data Model

| Entity (table) | Key | Content |
| :--- | :--- | :--- |
| `Library` (`library`) | `id` | `name`, `base_path`, `created`; `getFilesystem()` returns a Flysystem local adapter rooted at `base_path`. Shelves are ordered by name. |
| `Shelf` (`shelf`) | `id` | `name`, `path` (a folder of the library, e.g. `/Overlord`), `library`. `name` and `path` are unique **across all libraries**. Books ordered by `url`. |
| `Book` (`book`) | `id` | `url` (path of the file relative to the library root, leading `/`), `created`, `shelf` (nullable, `SET NULL` when the shelf is deleted), `library` |
| `BookMetadata` (`book_metadata`) | `book_id` (1:1) | Read **on the server** from the package document of the file (§4.2): `identifier`, `title`, `creator` (the authors as one text, for the lists), `creators` (JSON: every creator and contributor as `{name, role, file_as, kind}`), `publisher`, `language`, `rights`, `publication` (`DATE`), `modified` (`DATETIME`, UTC wall clock), `series`, `series_index` (`DECIMAL(6,2)`), `cover` (bool), `cover_path` (zip entry of the cover image), `cover_version` (CRC-32 of that entry, in hex). Every column but `cover` is nullable |
| `BookProgress` (`book_progress`) | `book_id` + `user_id` | `position` (EPUB CFI of the last location), `current`/`total` (location counters), `fraction` (0–1), `last_read`, and the anchor of the position: `text` (up to 64 characters from it), `prefix`, `section_href` (§5.9) |
| `BookBookmark` (`book_bookmark`) | `id` | `book`, `user`, `cfi`, `label`, `chapter`, `fraction`, `created`, and its anchor: `text` (up to 64 characters from the bookmarked point), `prefix`, `suffix`, `section_href` (§5.9) |
| `BookNote` (`book_note`) | `id` | `book`, `user`, `cfi` (range CFI of the highlighted text), `text` (the highlighted text), `note` (the user's comment, optional), `color` (default `#ffeb3b`), `chapter`, `created`, and its anchor: `prefix`, `suffix` (32 characters around the highlight), `section_href` (§5.9) |

Deleting a `Book` cascades to its metadata, progress, bookmarks and notes (ORM `cascade: remove` and `ON DELETE CASCADE`); the `.epub` file on disk is **never** touched.

Migration `Version20261212160000` adds the new columns and turns the old text dates (as epubjs stored them in the browser) into `DATE` / `DATETIME`. The conversion runs in PHP, one row at a time, because MySQL in strict mode would abort a whole `UPDATE` on the first impossible date. It follows the date rules of §4.2, and whatever does not parse (Calibre's `0101-01-01` included) becomes `NULL`. `creators`, `series`, `series_index`, `cover_path` and `cover_version` stay empty until `books:metadata:refresh` (§4.7) reads the files again.

Serializer groups:

- `book:list` (library lists): id, url, created, shelf_id, library_id, the metadata title/creator/cover and the **current user's** progress only. `CollectionBookProgressNormalizer` picks it from the collection indexed by `user_id`.
- `book:metadata`: every metadata field. `publication` is a day (`"Y-m-d"`, so no time zone can move it), `modified` an RFC 3339 date-time in UTC and `series_index` a string such as `"1.00"`. `cover_path` and `cover_version` are not serialized.
- `book:bookmark` and `book:note`.

`BookMetadataNormalizer` adds `cover_url` when the context carries `BookMetadataNormalizer::FILTER_TYPE`. It is a LiipImagine URL of the `books_thumb` or `books_cover` filter, followed by `?v=<cover_version>` when the version is known, or `null` without a cover.

---

## 4. Library and Shelves

### 4.1 Libraries

`GET /api/libraries` returns every library ordered by name. Every other route is nested under `/api/libraries/{library}`: `#[ResolveEntityFromRoute(setter: 'setLibrary')]` (CoreBundle) resolves the `{library}` id once per controller and `404`s when it does not exist.

### 4.2 Registering books

Books are **not** discovered automatically: the admin registers them one by one.

1. `GET /books/find-new` (admin) walks the whole library with Flysystem (`LIST_DEEP`), keeps the `*.epub` files and removes the `url`s already registered in this library. The result is grouped by **first-level folder** (`/` for files at the root): `{ "/": [...], "Overlord": [{path, file}, ...] }`, sorted by path.
2. The browser sends `POST /books` (admin) with only `{url}` for each chosen file (§4.6). The body is bound to `BookAddInput` with `#[MapRequestPayload]`: `url` is required, at most 255 characters long and must end in `.epub` (any letter case), else the answer is `422` with the validation errors. Then the controller:
   - normalizes the path with `BookFileLocator` (§5.1) and checks that the file exists in the library: `400` for a path that could leave the library, `404` for a missing file;
   - answers `409` when this library already has a book with that `url`;
   - creates the `Book` in the current library. If the path has at least two segments (`/Folder/file.epub`), it gets the shelf **of this library** whose `path` is `/Folder` (`null` when there is none);
   - has `BookMetadataUpdater` read the metadata and the cover from the file (see below). The answer is `422` when the file is not a readable EPUB: not a zip, no `META-INF/container.xml`, a missing or malformed package document, or an entry above the size cap;
   - creates an empty `BookProgress` for the admin, publishes a Mercure `book:add` update (§4.4) and returns `{id, shelf_id}`.

`PUT /books/{book}` (admin, "Recreate") takes no body. It checks that the book belongs to the `{library}` of the URL (`404` otherwise), reads the metadata and the cover from the file again with the same updater (same `400`/`404`/`422` answers), always removes the cached LiipImagine thumbnails of the book and publishes `book:recreate`.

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

The updates are sent by `BookUpdatePublisher` (`Service/BookUpdatePublisher.php`) for add, "Recreate", delete and `books:metadata:refresh`. Each one goes to "All books" plus the book's shelf topic, or "Not in shelves" when it has no shelf. The payload is `{action, book}` with the book normalized as in the lists (`book:remove` carries only `{id}`). `IndexController` adds the Mercure discovery `Link` header to the SPA page.

### 4.5 Covers

- **Finding the cover**: when the metadata are read (§4.2), `EpubMetadataExtractor::findCover()` tries these rules in order:
  1. the manifest item with the `cover-image` property (EPUB 3);
  2. the manifest item named by `<meta name="cover">`, by id or, a common mistake, by href (EPUB 2);
  3. the first `<img>` / `<image>` of the page the EPUB 2 guide marks as `cover`, found with a regular expression because cover pages are often not well-formed XML;
  4. a manifest image with "cover" in its id or file name.

  A rule whose image is missing from the archive, or is not a raster image (JPEG, PNG, GIF or WebP by its declared media type, or by its extension when the manifest declares none), is skipped. SVG covers are never used: they would need their own sanitising, and thumbnails need a raster image. The entry name is stored in `cover_path` and its CRC-32 (from the zip directory) in `cover_version`; `cover` is true when there is an entry.
- **Measured on dev** (2026-12-12, with a read-only prototype of these rules): they find the cover of all 846 registered books (`cover-image` 528, `<meta name="cover">` 316, guide page 1, file name 1). The previous reader (`kiwilan/php-ebook` plus a workaround of its own, both removed) found 844. Over all 1781 `.epub` files on the dev disk, 1761 covers are found; the other 20 files have no image (5) or no image declared as a cover (15).
- **Serving it**: `BookCoverLoader` (`Service/BookCoverLoader.php`) is a LiipImagine **binary loader** (`books.book_cover_loader`). The "path" it receives is the **book id**. It locates the file with `BookFileLocator` (§5.1) and reads the stored `cover_path` entry. When no entry is stored, or the entry is gone from a file that changed since, it runs the cover rules again. It then checks the real bytes with `finfo`: only JPEG, PNG, GIF and WebP are served, with their real MIME type, whatever the manifest declared; anything else is not loadable.
- **Thumbnails** are generated and cached by LiipImagine on first request. The cache is keyed by book id, so `cover_url` carries `?v=<cover_version>` (§3): a changed cover gets a new URL and the browser does not show its old copy. The cache is removed by "Recreate" (always), by `books:metadata:refresh` (when the cover entry or its CRC changed) and by delete.
- `GET /books/{book}/cover` returns the **original** cover image (no resize) with its real MIME type and `X-Content-Type-Options: nosniff`. It answers `404` without a cover, or when the cover is not one of the four formats.

### 4.6 In the site (library pages)

**All books / Not in shelves** (two near-identical pages): a grid of 165 px cards. The first request loads 20 books; the last cell of the grid is a "…" card that loads the next 20 (`hasMore = books_count > 20 × page`). There is no filter, sort or search. Each page opens an `EventSource` on the Mercure hub (`MERCURE_HUB_URL` from `base.html.twig`) for its topic and, on any `book:*` event, reloads every page loaded so far.

**Book card** (`components/library/item/*`):

| Element | Action |
| :--- | :--- |
| Cover (or a text cover with title and author when the book has none) | Opens the reader `/books/{id}` |
| Percentage (from `book_progress.fraction`) | Click → `PUT …/mark-read` (fraction 1, position cleared); the card shows a check |
| Check icon (fraction = 1) | Click → `PUT …/mark-unread` (fraction 0, position cleared) |
| Info icon | Opens the book's detail drawer (`GET …/metadata`), described below |
| "…" menu | **Go to shelf** (hidden inside a shelf, disabled without one), **Recreate** (confirm → `PUT …/books/{id}` without a body: the server reads the file again, §4.2), **Delete** (confirm → `DELETE`, §4.2). The list updates through Mercure, not locally. Recreate and Delete are shared with the detail drawer (`useBookActions`) |

**Book detail drawer** (`components/library/detail/`): one drawer on the right for the whole page (`BookDetailProvider`, mounted by `MainLayout` around each library page; the cards open it with `openBookDetail(id)`). It is the CoreBundle detail drawer shared with the anime pages (`@CoreBundle/components/detail/DetailDrawer`): about 900 px wide on a desktop and resizable from its edge, the whole width on a phone. One book at a time: opening another book replaces the shown one; moving to another page (the browser's back and forward buttons) closes it. After Recreate, a failed reload keeps the detail shown, with a warning above it.

- **Header** (`BookDetail`): the book icon and the title ("About this book" until it has loaded), then the actions as small buttons with icon and text: **Read** (opens the reader), **Download** (the `.epub` in a new tab), **Recreate** and **Delete** (the same confirmations as the "…" menu). After Recreate the detail loads again (the cover URL changes when the cover changed); after Delete the drawer closes. On a phone the buttons go on a row under the title. A skeleton shows while the book loads, and an error box when it cannot be loaded.
- **Cover**: a 2:3 box on the left (centred above the rest on a phone). Until the thumbnail (`books_cover`, 600×900 at most) has loaded, a spinner with "Loading cover…" covers the box: the first request of a thumbnail that is not cached yet makes LiipImagine read the EPUB and resize the cover, which can take a second or two. A click opens the original image (`GET …/cover`) in a full-screen preview with zoom and rotation. A book without a cover (`cover_url` is null) shows the "missing cover" picture, without a preview. A thumbnail that fails to load is replaced by the same picture; a click still opens the preview of the original image.
- **Descriptions**: the authors (`creator`), the series with the volume number when the book has one (`"1.00"` shows as "Overlord #1"); one row each for **Illustration**, **Translation** and **Editing** (MARC roles `ill`, `trl`, `edt`), and **Other contributors** for everybody else, each name with its role code in brackets when it has one (the `dc:creator`s with the `aut` role or without a role are the authors, not repeated); publisher and language; the publication date as a day ("25 Mar 2021") and the modified date with the time ("25 Mar 2021 14:30", in the browser's time zone). A value the book does not have shows "-".
- **File** section: the path and the identifier (one line, copyable) and the rights.

**Add book** (`BookAddDrawer`, from the avatar menu): a drawer on the right (720 px on a desktop, resizable from its edge, the dragged width kept while the page stays open; the whole width on a phone). At each opening `GET …/find-new` lists the unregistered files in one collapsible panel per first-level folder, with the number of files beside the folder and a checkbox per file; a skeleton shows while it loads, an error box when it fails, and "Every EPUB file of the library is already registered" when there is none. The footer shows how many files are checked, **Cancel** and **Add** (disabled until a file is checked). On **Add**, the browser sends `POST …/books` `{url}` for every checked file at once (`Promise.all`). The server reads each file (§4.2): the browser downloads nothing. After an error, the backend's message is shown as a toast and the **Add** button stops spinning. The books added before the error stay added, and the drawer keeps its list and selection (see §8); closing it clears them. There is no upload here: new files are uploaded with the file manager (`/files`) first.

**Shelves** (`LibraryShelvesId` + `components/library/shelves/*`):

- A collapsible sider lists the shelves (links to `/library/shelves/{id}`) with an **Add shelf** floating button: a modal with a **Path** picked from the library folder tree (CoreBundle `FileManagerTreeSelect`) and a **Name**; after `POST …/shelves` it navigates to the new shelf.
- The selected shelf shows one **tab per sub-folder group** returned by `GET …/shelves/{id}/books` (the shelf root first), each with a count badge and a grid of book cards. Without a shelf in the URL the content area is empty.
- Tab-bar buttons: collapse the sider, **Edit shelf** (only the name; the path is read-only), **Delete shelf** (confirm, then back to `/library/shelves`).
- The page subscribes to the shelf's Mercure topic and reloads its content on `book:*` events.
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

---

## 5. Reader

### 5.1 Serving the file (backend)

`GET /api/libraries/{library}/books/{book}/book.epub` (alias `/epub`) and the admin-only `GET /api/libraries/{library}/epub/{path}` go through `serveEpub()`:

1. The book routes first check that the book belongs to the `{library}` of the URL (`404` otherwise) and use its stored `url`. The path route URL-decodes `{path}`.
2. `BookFileLocator::locate()` (`Service/BookFileLocator.php`) normalizes the path: it refuses an empty path, a `\`, a NUL byte and any **whole** `.` or `..` segment (`400`), drops empty segments and gives it the form of `Book::$url` (leading `/`). A name that merely contains dots, such as `I see.. Dragon summoning.epub`, is accepted; before, any `..` in the path was refused, so such a file could be neither added nor read.
3. It resolves the real path of `base_path` + path: `404` when it is not an existing file, `400` when it lies outside the library `base_path` (symlinks are resolved, so a link pointing outside is refused). A missing library folder is a server error.
4. Returns a `BinaryFileResponse` (`Content-Disposition: inline`), which answers `HEAD` and `Range` requests with `206 Partial Content`, and exposes `Content-Range`, `Accept-Ranges` and `Content-Length`.

The same locator checks the path of `POST /books` (§4.2) and finds the file for `BookMetadataUpdater` and `BookCoverLoader`. The path route does not check the extension, so it serves any file of the library to an admin; since the metadata are read on the server, the UI no longer calls it (`api.epubUrl` has no caller).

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

**Bookmarks** (`{cfi, label, chapter, fraction, text, prefix, section_href}` → `POST …/bookmarks`, the last three being the anchor of §5.9) are created in three ways:

1. **Current View**: CFI of the current location, label = chapter or `Page N`; the anchor is taken at the first visible character of the page.
2. **Pick Paragraph** mode (a banner asks to tap a paragraph) or **Alt+click** at any time on a `p`, `li`, `h1`–`h6` or `blockquote`: the CFI of the paragraph's first visible character, label = its first 65 characters.
3. **Bookmark Exact Selection** in the selection menu.

Each bookmark is drawn as a red ribbon next to its first character (`utils/bookOverlayer.js`); clicking the ribbon offers **Remove Bookmark**.

**Selection menu**: selecting text (mouse or touch) shows a floating toolbar with five colour swatches (yellow, green, blue, pink, orange: one tap creates a highlight without comment), **Add Note** (opens the note modal), **Bookmark Exact Selection**, **Copy**, **Translate** (Google Translate to Italian in a new tab) and close.

**Notes** (`{cfi, text, note, color, chapter, prefix, suffix, section_href}` → `POST …/notes`; the Notes tab lists them in reading order, by CFI) are drawn with foliate's `Overlayer.highlight` in their colour. Clicking a highlight opens the note modal: quoted text, colour, comment, **Save** (`PUT …/notes/{id}` with `{note, color}`; an empty comment clears it) and **Delete**. Annotations are drawn once they have been checked against the book (§5.9), then again when a section gets its overlayer (the view's `create-overlay` event) and after every section load.

On the backend every bookmark and note belongs to one user: the list routes return only the current user's rows, and edit/delete refuse rows of another user or another book (`403`).

### 5.7 Progress

Every foliate `relocate` event updates the chapter, the location (`current/total`), the CFI and the anchor of the first visible character (§5.9). Once loading is over, each change is saved **800 ms** later with `PUT …/books/{id}/position` `{position: CFI, current, total, fraction, update, text, prefix, section_href}`; pending changes are also flushed on unmount and on `pagehide` (a `fetch` with `keepalive`). The backend creates the user's `BookProgress` when missing and moves `last_read` (which orders "All books") only when `update` is true. The position is read once when the book opens (§5.9: if its text moved the reader goes where the text is now, and if it is gone, or the CFI no longer resolves, to the saved fraction); there is no live sync between devices. "Mark read" and "Mark unread" clear the position and its anchor.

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

## 6. File Manager

`ApiFilesController` mounts the shared CoreBundle `FileManagerTrait` on `/api/libraries/{library}/files/*`, rooted at the library `base_path`: browse folders and files, metadata, direct download/preview, read and write text files (`/text`), create, rename, copy, move, delete and upload. The class requires `ROLE_USER_BOOKS`; the trait actions only add `ROLE_USER`, so **every books user can also change files** (see §8).

---

## 7. App Shell and PWA

- `IndexController::index` (`/{path}`, lowest priority, everything except `api/`) renders `templates/index.html.twig`: the `books` Encore entry in an empty `#root`, plus the manifest link.
- `GET /manifest` returns the Web App Manifest: name "Books Valdi", standalone display, portrait, `web+booksvaldi` protocol handler, and three shortcuts (All books, Shelves, Not in shelves).

---

## 8. Known Limitations and Oddities

Found by reading the code (2026-12-11, updated on 2026-12-12 for the server-side metadata); the frontend ones were not reproduced in a browser.

**Backend**

- Libraries have no API or admin page, and the frontend hard-wires library `1` (`App.jsx`); `GET /api/libraries` has no caller.
- Only the file routes (`/books/{book}/book.epub`, `/books/{book}/epub`), "Recreate" and delete check that the book belongs to the `{library}` of the URL. The other book routes (`GET /books/{book}`, `/metadata`, `/cover`, mark read/unread, position, bookmarks, notes) and the shelf routes do not.
- **Lists are effectively single-user**: `BookRepository::books()` joins progress with `bp.user = :user OR bp.user IS NULL`, so a book that has progress rows only for *other* users (e.g. the admin, who gets one when adding it) is missing from "All books" and "Not in shelves" of everyone else. Shelf lists do not have this filter.
- Shelf `name` and `path` are unique across all libraries, so two libraries cannot both have a shelf with the same name or the same folder path.
- The `409` of `POST /books` comes from a query, not from a unique index on (`library_id`, `url`): two requests for the same file at the same moment can both register it.
- Renaming or moving a file on disk breaks its book (`url` is not updated, there is no rescan); the old row keeps working only if the file comes back.
- File-manager write actions (upload, rename, move, delete, text save) are allowed to every books user, not only to admins.
- Books registered before the server-side reader keep the values epubjs stored until `books:metadata:refresh` runs (§4.7). epubjs kept only the **first** element of each field; measured on the 846 books of the dev library (2026-12-12):
  - 47 books store an illustrator as `creator`, because the author is not the first `dc:creator`;
  - 18 books whose file tags two different people as authors keep one;
  - in 84 books the stored `identifier` is not the package's `unique-identifier`.

  The server-side extractor fixes all three (§4.2).
- No cover is found for 20 of the 1781 `.epub` files on the dev disk (§4.5). A last rule such as "the first image of the first page of the spine" would cover them, but it would pick a logo in some books, so it is not used.
- Covers are raster images only: a book whose only cover is an SVG has no cover. The `cover` flag follows the media type the manifest declares, and the real bytes are checked only when the cover is served. A cover declared as an image whose bytes are not JPEG, PNG, GIF or WebP is flagged, but its thumbnail and `GET /books/{book}/cover` answer `404`.
- `GET /epub/{path}` (admin) has no caller in the UI any more, and it serves any file of the library, not only `.epub` files.
- Mercure topic IRIs hard-code `https://books.valdi.ovh/…` (they are identifiers, so they also work on dev); `GET /shelves` sets a cookie for a topic nobody publishes on.
- `Book::getBookBookmark()` / `getBookNote()` call `get($userId)` on collections not indexed by user (unused); `Library::addBook()` / `removeBook()` actually handle shelves.
- Changing the content of an EPUB can invalidate the CFIs stored for progress, bookmarks and notes. Its stored metadata, cover version and cached thumbnails also stay as they were until "Recreate" or `books:metadata:refresh`; the cover loader reads the cover again on its own only when the stored entry is gone from the file.

**Frontend**

- First visit: default settings are stored as booleans/numbers but compared with `'true'`, so the "force" and "justify" options read as off until the page is reloaded, and `update` is sent as `false`.
- Defaults differ between `BookLayout` and the controls (gap 4 vs 6, width 1700 vs 1400, font size 19 vs 18).
- Search "Current chapter" still searches the whole book (only capped at 50 results); the radio re-runs the search with the previous option.
- The TOC never highlights the current chapter (it selects by `chapter.id`, which is never set).
- **The first shelf cannot be created**: `ShelfAddModal` returns silently when no shelf is selected.
- The shelf page's Mercure handler keeps the first shelf it was opened with.
- After an error in "Add book", the drawer keeps its list and selection: pressing **Add** again also sends the books that were added, which answer `409`, so the whole retry reports an error. Closing and reopening the drawer gives a fresh list.
- Range reader: the cache is FIFO although its comment says LRU; a `200` answer is accepted as a chunk; the top-level object has no `arrayBuffer()` (latent issue for small zips with a comment).
- A bookmark and a highlight on the exact same selection share the overlay key, so one hides the other.
- Anchors (§5.9) find text that moved, not text that changed: a fixed typo inside a highlight makes it lost. A Current View bookmark on a page without text (an illustration) has no text to check.
- A lost bookmark or note is searched again at every open, in every section of the book (each parsed once, read through the range reader): a cost that grows with the book until it is deleted.
- Pick mode outlines only `h1`–`h3` while the click accepts `h1`–`h6`; the font dropdown preview uses ids (`sans_serif`) as font families; switching to/from continuous scroll changes the wheel behaviour only at the next section.
- Unused files: `displays/BookPercentage.jsx`, `displays/BookSection.jsx`, `styles/iframe.css`.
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
| `POST` | `/books` | admin | Register a book `{url}`: the server reads its metadata and cover (§4.2). `400` bad path, `404` missing file, `409` already registered, `422` invalid body or unreadable EPUB |
| `GET` | `/books/{book}` | user | Book with metadata (cover URL `books_cover`) and progress |
| `PUT` | `/books/{book}` | admin | "Recreate": read metadata and cover from the file again, no body. `404` for a book of another library; `400`/`404`/`422` from the file as for `POST` |
| `DELETE` | `/books/{book}` | admin | Unregister (file kept); `404` for a book of another library |
| `GET` | `/books/{book}/metadata` | user | All metadata fields, with creators, series and cover URL `books_cover` |
| `GET` | `/books/{book}/cover` | user | Original cover image, real MIME type, `nosniff` (§4.5) |
| `GET`/`HEAD` | `/books/{book}/book.epub`, `/books/{book}/epub` | user | The file, with `Range` support; `404` for a book of another library (§5.1) |
| `GET` | `/epub/{path}` | admin | Any file of the library by path (no caller in the UI) |
| `PUT` | `/books/{book}/mark-read`, `/mark-unread` | user | Fraction 1 / 0, position and its anchor cleared |
| `PUT` | `/books/{book}/position` | user | Save progress `{position, current, total, fraction, update, text, prefix, section_href}` (`PositionInput`) |
| `GET`/`POST` | `/books/{book}/bookmarks` | user | List / add the user's bookmarks (`BookmarkInput`, with the anchor) |
| `PUT`/`DELETE` | `/books/{book}/bookmarks/{bookmark}` | user | Move own bookmark or complete its anchor (`BookmarkUpdateInput`, null fields unchanged) / delete it |
| `GET`/`POST` | `/books/{book}/notes` | user | List / add the user's notes (`NoteInput`, with the anchor) |
| `PUT`/`DELETE` | `/books/{book}/notes/{note}` | user | Edit own note: comment, colour, or new CFI and anchor (`NoteUpdateInput`, null fields unchanged) / delete it |
| `GET` | `/shelves` | user | Shelves of the library |
| `POST` | `/shelves` | admin | Create `{path, name}` and attach the books under it |
| `PUT`/`DELETE` | `/shelves/{shelf}` | admin | Rename / delete |
| `GET` | `/shelves/{shelf}/books?withSubShelves` | user | Books grouped by sub-folder |
| various | `/files/*` | user | CoreBundle file manager on the library folder (§6) |
| `GET` | `/manifest` | user | PWA manifest |

Console: `books:metadata:refresh [--book=ID] [--dry-run]` reads the books again from their files (§4.7).

---

## 10. Testing

`php bin/phpunit tests/BooksBundle` runs without a database, like the rest of the suite. EPUB files are built on the fly in a temporary folder by `tests/BooksBundle/Epub/EpubFixture.php` (a real zip, `mimetype` first, the package document wherever the test puts it).

| Test | Covers |
| :--- | :--- |
| `Service/Epub/EpubMetadataExtractorTest` | Every extraction rule of §4.2 on EPUB 2 and EPUB 3 fixtures (refines and `opf:` attributes in both versions, `display-seq`, `unique-identifier`, title types, dates with events, series and collections, the four cover rules, raster-only covers, URL-encoded and dangling hrefs, BOM, OPF in a folder or at the root), the date parsers (partial, unpadded, impossible and Calibre dates, time zones), and unreadable files (no container, malformed or empty OPF, oversized entries) |
| `Model/Epub/EpubArchiveTest`, `EpubPackageTest` | Size cap, case-insensitive lookup, CRC; href resolution |
| `Service/BookFileLocatorTest` | `..` / `.` segments, backslashes, NUL bytes, links leading out of the library, names with two dots |
| `Service/BookMetadataUpdaterTest` | Filling new metadata, no change on a second read (dates and JSON as Doctrine and MySQL give them back), `preview()` changing nothing, thumbnails removed only when the cover changes or on "Recreate" |
| `Service/BookCoverLoaderTest` | Bytes checked whatever the manifest declares (a PNG declared as JPEG, a non-image) |
| `Service/BookUpdatePublisherTest` | Mercure topics and payloads |
| `Command/BooksMetadataRefreshCommandTest` | `--dry-run` writes and publishes nothing, a bad file does not stop the others and makes the command fail, `--book` |
| `Controller/ApiBooksAddControllerTest` | "Add book" (400, 404, 409, 422, success with the shelf of the library), "Recreate", the file routes and the library check, `BookAddInput` validation. The actions are called directly: a `WebTestCase` would need a database for `#[MapEntity]` |
| `Entity/BookMetadataTest` | `modified` stored in UTC, `publication` serialized as `Y-m-d` |
| `Controller/ApiBooksAnnotationsControllerTest` | Bookmarks, notes and position with their anchors (§5.9): add, move, ownership checks, `update: false`, mark read/unread clearing the anchor |
| `Model/Api/AnnotationInputValidationTest` | The five DTOs of bookmarks, notes and position: boundaries, colours, fractions, lengths |
| `Entity/TextAnchorTest` | Anchor fields and their serialization (`section_href`, no `section_index`), snake_case input |
| `Repository/BookProgressRepositoryTest`, `BookNoteRepositoryTest`, `BookBookmarkRepositoryTest` | The progress lookup's and the note and bookmark lists' DQL compile against the mapping |

`tests/CoreBundle/Doctrine/MigrationsTransactionalModeTest` checks that migration `Version20261212160000` (DDL plus row updates) is not transactional.
