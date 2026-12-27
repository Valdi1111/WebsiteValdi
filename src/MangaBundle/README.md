# Manga Bundle (`MangaBundle`): Guide

`MangaBundle` serves `manga.<domain>`:

- the libraries of the manga and the manhwa stored in folders of the server. The site shows one library at a time. The files are read as they are. The site never moves, renames or converts them;
- the manga and light novel list of the user on MyAnimeList and AniList, with what the user owns of it (§7);
- the new and the upcoming volumes of the series (§8).

1. [Configuration](#1-configuration)
2. [What is on the disk](#2-what-is-on-the-disk)
3. [The scan](#3-the-scan)
4. [API](#4-api)
5. [Pages and covers](#5-pages-and-covers)
6. [Pages of the site](#6-pages-of-the-site)
7. [The list of the trackers](#7-the-list-of-the-trackers)
8. [New and upcoming volumes](#8-new-and-upcoming-volumes)
9. [Limits](#9-limits)
10. [Tests](#10-tests)

## 1. Configuration

| Setting | Where | Meaning |
| :--- | :--- | :--- |
| `MANGA_LIBRARY_ROOTS` | `.env.local` | The folders below which an admin can add a library, as absolute paths separated by commas. Empty (the default): no library can be added, the existing ones work as before |
| `manga.domain_name` | `config/packages/manga.yaml` | Host of every route of the bundle |

**The libraries** are added, renamed and deleted by the admins in "Manage libraries". The folders that can become one, the drawer, the selector of the navbar and the way the pages get their library are in CoreBundle, shared with the books: see the [guide](../CoreBundle/src/Service/Library/README.md). Two things are of the manga (`LibraryManager`, `ScanStarter`):

- **Adding** a library starts its first scan (§3).
- **Deleting** one, after a confirmation, removes its series from the site, with their covers, their corrections, their links (§7) and the progress of every user. The files stay as they are. While a scan of the library runs it is refused (`409`): the series that the scan adds are not in the confirmation.

**Roles** (`Version20261227140001`): `ROLE_USER_MANGA` reads. `ROLE_ADMIN_MANGA`, which includes it, also manages the libraries, scans, looks for new volumes, corrects the series and the parts, refreshes the list and corrects its links, and changes the files in the file manager. The server checks the role on every route, and the pages hide what a user may not do (`useIsMangaAdmin`). No other role includes them, not even `ROLE_SUPER_ADMIN`: after the migration an admin assigns `ROLE_USER_MANGA` in `/admin/users`, and a super admin assigns `ROLE_ADMIN_MANGA` there, or nobody can open the site. The steps on a server, with the sub-domain to add to an existing one, are in [`SERVER_SETUP_AND_DEPLOY.md` §2.4](../../docs/SERVER_SETUP_AND_DEPLOY.md#24-configure-envlocal) ("Manga libraries").

PHP-FPM and the worker of `core_async` must be able to read the folders of the libraries. The worker takes them from the database: a change of `MANGA_LIBRARY_ROOTS` needs no restart.

## 2. What is on the disk

**A series is a folder right inside the folder of a library.** A file next to these folders is ignored.

**A part is a volume or a chapter**, at any depth below the folder of the series (`PartFinder`):

| On the disk | A part when |
| :--- | :--- |
| `.cbz` file | Always. Without images inside, the part has an error |
| `.zip` file | It has images inside, and no book or other archive (`.epub`, `.pdf`, `.cbz`, `.rar`...). A `.zip` that cannot be opened is a part with an error |
| Folder with images right inside | No other part is below it. So a `cover.jpg` next to the volumes is not a part, and a one-shot with its pages right in the folder of the series is one part |

**Pages** are the images of the part: `.jpg`, `.jpeg`, `.png`, `.gif`, `.webp` and `.avif`. In an archive they may be in inner folders. Everything is in natural order (`NaturalOrder`): "Chapter 2" comes before "Chapter 10", and `p9` before `p010`.

**Left out:** names that start with a dot, `__MACOSX`, symbolic links, and any other file.

**The kind and the number** come from the name (`PartName`), once, when the part is found for the first time:

| Name | Read as |
| :--- | :--- |
| `Title v02 (2020) (Digital)`, `Vol. 2`, `Volume 2` | Volume 2 |
| `c012`, `Ch.12`, `Chapter 12.5`, `Episode 12`, `Capitolo 12` | Chapter 12, 12.5 |
| `Vol.01 Ch.005` | Chapter 5: the file is the chapter of a volume |
| `Title v01 (c001-007)` | Volume 1: the file is a volume and says what it holds |
| `012`, `012 - Some Title`, `Title 012 [group]` | Number 12: a volume for a `.cbz`, else a chapter |
| `Title.v02.2020.Digital`, `Title.012.2020` | Volume 2, number 12: a year between dots is left out, as one in brackets |
| `Extras` | No number: the name is shown |

A folder without a number takes the one of the folder it is in (`Chapter 12/images`).

**The order** (`PartOrder`): the volumes, then the chapters. In each of the two, the parts with a number come first, by number, then the ones without a number, by name. When the numbers start again in each folder (`Season 1/Chapter 1`, `Season 2/Chapter 1`), the folders come one after the other. When they start again in the same folder with each season (`S1 Ep. 1`, `[Season 2] Ep. 1`), the seasons come one after the other, and the numbers without a season are before them. An admin can give a part a fixed place in the list (`fixed_position`), and the others follow around it.

### Tables

| Table | Entity | Content |
| :--- | :--- | :--- |
| `manga_library` | `Library` | `name`, `base_path` (the absolute path of the folder), `created` |
| `manga_series` | `Series` | `library_id` (`null` only for a series stored before the libraries, §3), `path` (the name of the folder, unique in its library), `title` (at first the name of the folder), `reading_mode`, `missing`, `created`, `updated` (when a new part was found), `mangabaka_id`, `releases` and `releases_checked` (§8) |
| `manga_part` | `Part` | `path` below the folder of the series (empty when that folder is itself the part), `type` (`archive`, `folder`), `kind` (`volume`, `chapter`), `number`, `position` (the place, from 1 without holes), `fixed_position`, `page_count`, `size`, `modified`, `error`, `missing`, `created` |
| `manga_progress` | `Progress` | For a user and a part: `page` (from 1), `page_offset` (how much of the page is above the screen, from 0 to 1, for the vertical mode), `finished`, `last_read`. No row: never opened |

The paths of the series and of the parts are compared byte by byte (`utf8mb4_bin`), as the disk does.

## 3. The scan

`php bin/console manga:scan [--library=ID]` (`MangaScanner`) brings the tables in line with the folder of each library, one after the other, or of one only. On the `core_async` worker it runs every night at 05:00 for every library, and for one library when an admin asks (`POST /api/libraries/{library}/scan`) or has just added it.

- **Only what changed is opened.** An archive with the same size and time, and a folder of images with the same time, are not read again: of such a folder the scan only lists the names, to find the parts below it. Of an archive only its directory is read, never the images. On the development machine 4000 parts took 9 seconds the first time and 0.3 seconds the next one.
- **New parts** are added. **Changed parts** are read again, and their covers are made again.
- **What is gone** is marked as `missing`, and no list shows it. The row stays, so a part that comes back at the same path has its progress again. A file that is moved or renamed is a new part, without the progress of the old one.
- **What an admin corrected stays:** title, reading mode, kind, number and place.
- **A broken archive** (not a zip, a password, no images) does not stop the scan. The reason is in `error` of the part, and in the result of every scan until the file changes.
- **A folder that cannot be read** leaves its series as it was, and is in the errors of the scan.
- **A library whose folder is not there**, or is empty when the library has series, is taken for one on a disk that is not mounted: its scan fails and marks nothing. The other libraries are scanned all the same, then the command ends with a failure.
- **Without libraries** the command does nothing and ends well, because it runs every night on every server.
- **A series stored before the libraries** is in none (`library_id` is `null`), and the pages do not show it. It joins the first library whose scan finds a folder with its name and at least one of its parts inside, and keeps its progress, its corrections and its links. A folder with the same name and other files is another series.

The state of the last scan of each library is in the cache for one day (`ScanProgress`).

## 4. API

Every route is on `manga.<domain>` and answers JSON. Errors have a message for the user in `detail`: `404` for something that is not there, `422` for a file that cannot be read or a wrong value in a body, `400` for a wrong parameter of the list of the series, `503` when the folder of the library is not there. `assets/components/BackendApi.js` has one function for each route.

What is in a library is below `/api/libraries/{library}` (`…` here), and a series or a part of another library is `404` there (`MangaLibraryListener`). The list of the trackers and the releases are about every library.

| Method | Path | Role | Answer |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/libraries` | user | `[{id, name, series_count}]` by name, with `base_path` for the admins. `series_count`: without the missing ones |
| `GET` | `/api/libraries/manage`, `/api/libraries/folders?folder=` | admin | What "Manage libraries" needs, and the folders right inside one, to choose the one of a new library ([answers](../CoreBundle/src/Service/Library/README.md#2-what-a-bundle-gives-the-server)) |
| `POST` | `/api/libraries` | admin | Body `{name, folder}`. Adds a library and queues its first scan: `{id}`. `400`, `409` and `422` for what cannot be one ([rules](../CoreBundle/src/Service/Library/README.md#1-the-folder-of-a-library)) |
| `PUT` | `/api/libraries/{library}` | admin | Body `{name}`. Answers `{id}`, `409` for the name of another library |
| `DELETE` | `/api/libraries/{library}` | admin | Deletes the library and what the site knows of its series (§1): `{id}` |
| `GET` | `/api/series/{series}/library`, `/api/parts/{part}/library` | user | `{library_id}`, for the addresses without a library (§6). `404` for a series in none |
| `GET` | `…/series?q=&sort=&order=&limit=&offset=` | user | `{series: [Series], series_count, total_count}`: one page. `q`: words in the title or in the name of the folder, in upper or lower case (in the folder the accents count). `sort`: `recent` (last read, the default), `updated` (last part found), `title`. `order`: `asc` or `desc`. `limit`: 1 to 100, 20 by default. `series_count` counts the series that match |
| `GET` | `…/series/{series}` | user | `SeriesDetail` |
| `PUT` | `…/series/{series}` | admin | Body `{title, reading_mode}`. Answers `SeriesDetail` |
| `GET` | `…/parts/{part}` | user | `PartDetail`, for the reader |
| `PUT` | `…/parts/{part}` | admin | Body `{kind, number, fixed_position}`, where `null` is "no number" and "automatic place". Answers `SeriesDetail`, because the other parts move too |
| `GET` | `…/parts/{part}/pages/{page}?v={version}&small=1` | user | The image of a page, from 1. `small`: the one for a phone (§5) |
| `PUT` | `…/parts/{part}/progress` | user | Body `{page, offset, finished}`: `offset` is how much of the page is above the screen, from 0 to 1. The reader sends `finished: true` at the last page. A finished part stays finished when it is opened again |
| `PUT` | `…/parts/mark-read`, `…/parts/mark-unread` | user | Body `{parts: [ids]}`. Unread deletes the progress. The parts of another library stay as they are |
| `GET` | `…/scan` | admin | `{scan: Scan or null}`: the last scan of the library |
| `POST` | `…/scan` | admin | Queues a scan of the library, `202` with `{scan}`: the one that is already waiting or running, if any. The page asks `GET …/scan` again while the status is `queued` or `running` |
| | `…/files/*` | user, admin to write | The file manager on the folder of the library ([guide](../CoreBundle/src/Model/FileManager/README.md)) |
| `GET` | `/api/list/{tracker}/table` | user | One page of the list of a tracker, `myanimelist` or `anilist`: `{rows, count, total_count}`, with the parameters of the [StandardTable](../CoreBundle/src/Model/StandardTable/README.md). A row is a `ListEntry` with `owned` (`Owned` or `null`). The filter `owned` takes `owned` and `not_owned` |
| `GET` | `/api/list/{tracker}/{id}` | user | `ListEntryDetail`: `{entry: ListEntry, owned: Owned or null, manual}`. `manual`: an admin chose the link |
| `GET` | `/api/list/{tracker}/{id}/targets` | admin | What the entry can be linked to: `{targets: [{id, title, place}]}`. For a light novel or a novel the shelves of every library of the books, for the others the series of every library. `place` is the name of the library, followed by the folder of a series when it is not the title (`Manga: Arifureta - I Heart Isekai`) |
| `PUT` | `/api/list/{tracker}/{id}/link` | admin | Body `{target}`: the id of a shelf or of a series, `null` for "not owned". Answers `ListEntryDetail`. For a light novel or a novel, this and the previous route also need `ROLE_USER_BOOKS` |
| `POST` | `/api/list/link` | admin | Searches the links of every entry of the two trackers by title again (§7): `{linked, added}` |
| `POST` | `/api/list/{tracker}/refresh` | admin | Queues the refresh of the list of a tracker (§7) |
| `GET` | `/api/releases` | user | `{upcoming_volumes: [{title, date, series: {id, library_id, title}}]}`: the volumes to come of the series of every library, by date (§8) |
| `GET` | `/api/releases/check` | admin | `{check: ReleaseCheck or null}` |
| `POST` | `/api/releases/check` | admin | Queues a check for new volumes of the series of every library, `202` with `{check}`: the one that is already waiting or running, if any |

**`Series`**
```json
{
  "id": 4, "title": "Arifureta", "path": "Arifureta - I Heart Isekai", "reading_mode": "auto", "missing": false,
  "created": "2026-12-26T22:58:03+01:00", "updated": "2026-12-26T22:58:03+01:00", "last_read": null,
  "cover_url": "https://…", "parts_count": 3, "volumes_count": 3, "chapters_count": 0, "finished_count": 0,
  "new_volumes_count": 1, "continue": null
}
```
- `reading_mode`: `auto`, `rtl` (right to left), `ltr` (left to right), `vertical`.
- `cover_url`: the first page of the first part that can be read, `null` without one. The list has the small image, the detail the big one.
- `continue` (`Continue` or `null`): in the list, `null` also for a series the user has not begun.

**`SeriesDetail`**: a `Series` with `parts` (`[Part]`, in their order) and `list_entry`, its `ListEntry` in the list of the trackers, or `null` (§7), and `releases` (§8): `{mangabaka_id, checked, last_volume, new_volumes, upcoming_volumes}`. A volume is `{title: "Volume 15", date: "2026-12-08"}`. `last_volume` is the last one MangaBaka knows, `null` when it has no data. `releases` is `null` for a series without numbered volumes, or that was never looked for.

**`Continue`**: `{part_id, label, page}`, where the button "Continue" leads: the part read last at its page, or the next one that is not finished, then the ones before it that are not. The first part when nothing was read, `null` when every part that can be read is finished.

**`Part`**
```json
{
  "id": 18, "series_id": 6, "path": "Season 1/Ch. 2.zip", "name": "Ch. 2", "folder": "Season 1", "type": "archive",
  "kind": "chapter", "number": 2, "label": "Chapter 2", "position": 2, "fixed_position": null,
  "page_count": 40, "size": 229464, "error": null, "created": "2026-12-26T22:58:03+01:00", "cover_url": "https://…",
  "progress": {"page": 2, "offset": 0, "finished": false, "last_read": "2026-12-26T23:00:20+01:00"}
}
```
- `label`: what to show, the kind and the number, or the name.
- `error`: why it cannot be read. Such a part has no cover, and `GET …/parts/{part}` answers `422`, as for a folder whose images are gone since the scan.
- `progress`: `null` for a part that was never opened.

**`PartDetail`**: a `Part` with:
- `version`: for the URLs of the pages;
- `pages`: `[{width, height}]`, one for each page. Both are `null` when the size is not known (§5);
- `automatic_mode`: what `auto` means for this part, `vertical` or `rtl`;
- `series`: `{id, title, reading_mode}`;
- `previous` and `next`: `{id, label}` or `null`, without the parts that cannot be read.

`page_count` is here the number of images on the disk now, which may be newer than the last scan.

**`Scan`**: `{id, status, total, processed, added, updated, missing, errors, error}`. `status` is `queued`, `running`, `completed` or `failed` (with the reason in `error`). `total` and `processed` count the series, the next three the parts. `errors` is `[{series, part, error}]`: `series` is the name of the folder, `part` is `null` when the whole series could not be read.

**`ReleaseCheck`**: `{id, status, total, processed, unlinked, errors, error}`, as `Scan`. `unlinked` and `errors` are `[{id, library_id, title}]`: the series without an entry of the list, and the ones MangaBaka gave an error for.

**`ListEntry`**
```json
{
  "id": 105398, "tracker": "anilist", "title": "Na Honjaman Level Up", "title_en": "Solo Leveling", "nsfw": "white",
  "media_type": "manhwa", "num_volumes": 0, "num_chapters": 179, "status": "reading",
  "num_volumes_read": 3, "num_chapters_read": 110, "score": 9
}
```
- `media_type`: `manga`, `manhwa`, `manhua`, `one_shot`, `doujinshi`, `oel`, `light_novel`, `novel`, `unknown`.
- `status`: `reading`, `completed`, `on_hold`, `dropped`, `plan_to_read`.
- `num_volumes`, `num_chapters`: 0 when the tracker does not know them. `score`: from 1 to 10, `null` without one.

**`Owned`**: `{kind, id, library_id, title, volumes, chapters, url}`. `kind` is `series` or `shelf`, and the books of a shelf are its `volumes`. `library_id` is the library of the series, `null` for a shelf. `url` is the address of the shelf on the site of the books, `null` for a series. Without `ROLE_USER_BOOKS` a shelf has only its number of volumes: `id`, `title` and `url` are `null`.

## 5. Pages and covers

**The image of a page** is copied from the archive or the folder to the browser without being changed or kept in memory. Only a phone asks for a smaller one.

- The page is asked by its number, and the server finds the file: no path comes from the browser. A symbolic link is never followed out of the folder of the library.
- The media type comes from the first bytes of the image (`PageType`), not from its name. Anything else than JPEG, PNG, GIF, WebP and AVIF answers `422`.
- **Cache:** with the current `version` in `v`, the browser keeps the image for a year and never asks again. Without it, or with an old one, the browser asks each time, and gets `304` when the image did not change (`ETag`).
- **On a phone** (`small=1`, `SmallPage`): a JPEG or a PNG whose shorter side is more than 1200 px is made that large, as a JPEG. A page of 1.6 to 1.9 MB becomes about 0.5 MB, in 0.2 seconds on the development machine. It is made at each request and not kept on the server: the browser keeps it. Any other image is sent as it is.
- The session is released first (`PdoSessionHandler` locks it), so several pages load at the same time.

**The size of the pages** (`PageSizeReader`): the first request of a part reads the start of each image, for at most one second, then the sizes are in the cache. On a slow disk the last pages may have `null` the first time: the next request goes on from there.

**The automatic mode** (`ReadingMode::fromPages()`): `vertical` when at least half of the pages are 1.9 times as high as wide or more, else `rtl`.

**Covers** (LiipImagine): the first page of a part, 300 px wide (`manga_thumb`) or 600 px (`manga_cover`), WebP. A long strip is cut after its top. They are made at the first view and cached by the id of the part, as the covers of the books. The URL may answer an error (a first page that is not an image): the page needs an image to show then.

## 6. Pages of the site

The React app is `assets/app.js` (Encore entry `manga`), with its pages in `assets/pages/`:

| Address | Page |
| :--- | :--- |
| `/libraries/:libraryId` (`…` below) | The library (§6.1) |
| `…/series/:id` | A series (§6.2) |
| `…/parts/:id` | The reader (§6.3) |
| `…/files/*` | The file manager on the folder of the library, read-only for who is not an admin |
| `/list` | The list of the trackers (§7), the same for every library |
| `/`, `/files/*` | Redirect to the library shown last in this browser (`manga.library` in localStorage), or to the one with the lowest id |
| `/series/:id`, `/parts/:id` | Redirect to the library of the series, which the server tells |

Every link is built in `utils/paths.js`. The redirects (`components/libraries/redirects.jsx`) keep the addresses from before the libraries valid.

**The navbar** (`MainLayout`) has "Library", "List" and "Files". In the pages of a library it also has the selector, which leads to the library or to the files of the other one. The page "List" is in no library: from there "Library" and "Files" lead to the library shown last, and there is no selector. Without any library the navbar stays, because the list works all the same.

Some of the code comes from the BooksBundle, so that the two sites look and behave the same: the grid and its toolbar, the look of the cards (`BookCard.css`), what the keys, the wheel and the fingers ask for (`utils/pageTurns.js`) and the full screen button. A change there changes both sites.

### 6.1 The library

- **The cards** (`SeriesCard`): the cover, the title, and "12 / 40 chapters" (volumes, or parts when the series has both). The cover leads to the series. "Continue", for a series the user has begun, opens the reader where the user left it. A series that is read has a check, and one with new volumes says "2 new" (§8).
- **Search and sort** are done by the server and kept in the address (`?q=&sort=&order=`). The next series load while the page scrolls. The slider changes the size of the covers, for this browser.
- **"Scan"** (admins) starts a scan of the library shown, and a banner follows it (`useScan` asks its state every 2 seconds) with what was added, changed and missing, and the files that cannot be read. The list is loaded again while the scan goes on. A scan that runs at night shows too, when an admin opens the page meanwhile.
- **"Upcoming"** lists the volumes to come, and **"Check new volumes"** (admins) looks for them (§8). A banner follows it as it does for a scan, with the series that have no entry of the list. Both are about the series of every library.
- **Empty:** the page says whether there is no series yet, the scan found none in the folder of the library, or nothing matches the search.

### 6.2 A series

- **At the top:** the progress; how far the user is on the tracker, when an entry of the list is linked to the series (§7): the status, the chapters read (the volumes, for a series that has only volumes here, and the other of the two when only that one is recorded on the tracker) and the score, with the link to the tracker; the last volume known in English (§8); and the button that goes on reading: "Start reading", "Continue" with the part and the page, or "Read again" when nothing is left.
- **Next to the title:** "2 new" and "Next: 16 Mar 2027, Volume 17", as on the shelves of the books. Each opens the list of its volumes (§8).
- **The volumes and the chapters**, in their order, with the page reached or the number of pages. The name of the sub-folder is under it, since the numbers can start again in each one. When two parts of the same folder have the same label (`S1 Ep. 1`, `S2 Ep. 1`), the name of the file is there too. A part that cannot be read says why, and does not open.
- **Read and unread:** from the menu of a part, or for several together with "Select" (as with the books: shift+click selects up to a part). Both clear the place saved.
- **"Edit"** (admins): the title and the reading mode of the series; the kind, the number and the place of a part. The scan keeps these corrections (§3).

### 6.3 The reader

**Reading mode.** The user chooses it in the settings, for this series and this browser (`manga.readingMode.<id>` in localStorage). Without a choice it is the one of the series, and when that is `auto` the one the server proposes (§5).

| Mode | How it reads |
| :--- | :--- |
| Right to left, Left to right (`PagedView`) | One page at a time, or two side by side in a window wider than tall, from 1000 px. The cover stays alone, and so does a page wider than tall. A switch goes back to one page. The page fits the height of the window, or its width: then it is scrolled first, and turned at its end |
| Vertical (`VerticalView`) | The pages one under the other without gaps, scrolled by the browser. As wide as the window, up to a width chosen in the settings (800 px) |

**Turning the pages**

| | Pages | Vertical |
| :--- | :--- | :--- |
| Left and right arrows | The page on that side | Almost a screen back or on |
| Up and down arrows | Previous or next page; scroll a page higher than the window | Scroll |
| Space, PageDown (Shift+Space, PageUp) | The next page, or a screen of a page higher than the window | Almost a screen |
| Home, End | First or last page | Start or end |
| Mouse wheel | A page for each notch | Scrolls |
| Tap or click on the left or right 30 % | The page on that side | Shows and hides the bars |
| Tap or click in the middle | Shows and hides the bars | The same |
| Swipe | The pages follow the finger | Scrolls |
| Two fingers | The zoom of the browser. A finger then moves around the page, and turns nothing | The same |

**The bars** are over the pages, which have the whole window, so showing them moves nothing. They show when a part opens, until the first turn. At the top: back to the series, the parts before and after, full screen (it goes on in the next part), settings. At the bottom: the slider and "12 / 153"; the pages change when the slider is released.

**After the last page** there is a button for the next part; another turn opens it too, except with the wheel and in the vertical mode. The parts replace each other in the history of the browser, so its back button leads to the series.

**Images** (`usePageLoader`). The page shown loads first, then the next 3 or 4, two at a time, and the ones just behind stay. The others lose their image, also while it is loading: a volume can be 250 MB. A page that cannot be loaded says so in its place, with "Try again". A phone (a screen less than 600 px wide) asks for the smaller pages (§5), also when they are zoomed.

**No jumps** in the vertical mode: every page has its place before its image, from the size the server gives. When a size was not known, or the window changes, what is at the top of the window stays there (`overflow-anchor` is off: Safari has none). Each page goes one pixel under the next one, because on a screen with a fractional pixel ratio a line of the background showed between the two.

**The place** (`useSavedProgress`) is saved 800 ms after the last change, and at once when the part or the page is left (a request with `keepalive`). In the vertical mode it is the page at the top of the window, with how much of it is above the window; the page shown in the bar is the one in the middle. A part is finished once its last page was shown; in the vertical mode, its end. A finished part opens again from its start.

## 7. The list of the trackers

The page "List" shows what the user reads, read or wants to read on **MyAnimeList** and **AniList**, light novels included. The site never writes to a tracker.

- **Table** `manga_list`, entity `ListManga`: one row for each entry, by `tracker` and `id`, the id on the tracker. It has the two titles, the type, the status, the volumes and the chapters (all and read), the score and the NSFW flag.
- **The refresh** is `manga:list:refresh [--tracker myanimelist|anilist|main|all]`, on `core_async`. It replaces the list of a tracker in one transaction, so the old list stays when the tracker does not answer. It runs:
  - every night at midnight for the main tracker (`--tracker=main`);
  - when an admin asks, with "Sync", for the tracker of the page;
  - when the Settings page of the anime gets another user name or main tracker. That page only knows the name of the command.
- **From AnimeBundle** come the trackers with their HTTP clients (`AnimeTrackerInterface::refreshCache()`), the user names and the main tracker ([guide](../AnimeBundle/README.md), sections 3 and 11). AnimeBundle does not depend on this bundle. What the refresh does is in `anime-cache.log`.
- **The links** (table `manga_list_link`, entity `ListLink`): what the user owns of an entry. A light novel or a novel is linked to a shelf of [`BooksBundle`](../BooksBundle/README.md), in any library, the other types to a series, also in any library. The key is the tracker and the id of the entry, because the rows of the list are deleted at each refresh. A link goes away with its shelf or its series.
  - **By title** (`ListLinker`): after each refresh of a list, after each scan, and with "Find owned". It compares the main and the English title of the entry with the title and the folder of the series, or with the name and the folder of the shelf and the title of its series on RanobeDB (the one before the number in its first volume, so the shelf "Arifureta" is "Arifureta: From Commonplace to World's Strongest"). Letter case, accents and punctuation do not count (`RanobeDbClient::normalize()`), except a `+`: `Citrus+` is not `Citrus`.
  - **Only a certain match counts.** The whole title must be the same. An entry that matches two series (the same title in two libraries, for example), or two entries of the same tracker that match one series, stay without a link. A series stored before the libraries (§3) counts only when no series of a library has the title. A link found before goes away when the titles do not match any more.
  - **By hand:** "Edit link" in the detail of an entry chooses the series or the shelf, or none. The search never changes this choice. Several entries can be linked to one shelf by hand, since AniList has an entry for each part of some novels.
- **The entry of a series** (`ListEntryView::ofSeries()`): the one of the main tracker, or the one of the other tracker when only that one is linked. With more than one linked by hand, the one with the lowest id.
- **In the page** (`ListPage`): the tracker is chosen in the toolbar and kept in the browser. A row opens the detail of the entry in a drawer (`ListMangaDetail`), with the link to the tracker. "Chapters Read" is "110 / 179", or "110 / ?" when the tracker does not know the total. "Volumes Read", the English title and the NSFW flag are hidden until the column settings show them. "Owned" ("12 volumes", "40 chapters") opens the series, or the shelf for who has `ROLE_USER_BOOKS`. Its filter has "Owned" and "Not owned": with the type "Light Novel" it shows the light novels that are not in the library.

## 8. New and upcoming volumes

A series tells how many volumes came out in English after the last one it has, and which ones are to come, as the shelves of [`BooksBundle`](../BooksBundle/README.md) do. It works for the series that have numbered volumes and a linked entry of the list (§7). A series that has only chapters is left out.

**The source** is [MangaBaka](https://mangabaka.org) (`MangaBakaClient`), a public API without a key. Its data are under CC BY-NC-SA 4.0: personal use, with a visible credit. The credit is the link to the series on its page.

- **The series** comes from the id of the entry on the tracker (`/v1/source/anilist/{id}`, `/v1/source/my-anime-list/{id}`). When MangaBaka does not know the entry of one tracker, the one of the other is tried. The search by title is not used, because its first result can be another series.
- **The volumes** (`/v1/series/{id}/works`, 50 rows a page) are the ones of the standard edition in English. The paper and the digital volume are two rows: the first date counts. A volume without a date is left out.
- **Requests:** MangaBaka allows 180 a minute. The ones of a check are a second apart, and most series need two. After a `429` the client waits as long as `Retry-After` says (`retry_failed`).

**The check** (`ReleaseChecker`) is `php bin/console manga:releases:check`, for the series of every library, on the `core_async` worker:

- **every night** at 05:30, after the scan;
- **by hand** with "Check new volumes" (admins).

The series read longest ago come first, so a check that stops halfway leaves the others for the next one. 100 series take about 4 minutes, and the other tasks of the worker wait.

Its state is in the cache for one day (`ReleaseCheckProgress`).

- **The old data stay** when MangaBaka gives an error, when its answer has another shape (the endpoint of the volumes is in beta), and when a series that had volumes has none any more. The series is then in `errors`, and the next night tries again.
- **When MangaBaka cannot be reached**, or still answers `429`, the check fails and asks nothing more.
- **When a series loses a link** its volumes are forgotten, because they may be the ones of another manga. The next check reads them again. The volumes are also forgotten when an admin links a second entry of the same tracker to the series. They stay when the series gets the entry of the other tracker, and when the search by title removes one link and the link of the other tracker is the same as before.

**What is new** (`NewVolumeFinder`) is worked out at each request from the releases and the volumes of the series, so a scan that finds a volume updates it at once, and an upcoming volume becomes a new one on its date without a check. New are the volumes after the **highest** one of the library, until today. A volume missing in the middle is not reported. The ones with a date after today are upcoming.

**How late it can be.** A volume that MangaBaka knew before its date is new on that day. One that MangaBaka adds later, or with a changed date, can take up to 7 days more: its CDN keeps an answer that long (`cdn-cache-control: max-age=604800`, read on 2026-12-27), and "Check new volumes" gets the same answer.

**How complete it is.** The volumes of the large publishers were all there when it was checked on 2026-12-26 (Frieren, Solo Leveling, One Piece). Some publishers are not: the titles of Square Enix stop at volume 10, and the ones of Dark Horse and most webtoons have no volume. Nothing in the answer says so. For this reason the page of a series always shows the last volume MangaBaka knows, with its date and the day it was read, and says "No data on the volumes in English" when there is none, never that the series is up to date.

## 9. Limits

- **Formats:** `.cbr`, `.rar`, `.7z` and `.pdf` are not read, and the scan says nothing of them.
- **Strips cut to the shape of a page:** some manhwa have their strips cut into images of a normal shape. The automatic mode takes them for a manga: an admin sets the series to `vertical`.
- **A series moved to another library** is a new series there, without the progress and the corrections of the old one.
- **Seasons in the names** are read from `S2`, `Season 2` and `Stagione 2`. With other words (`Part 2`, `2nd Season`) the numbers of the same folder are mixed: an admin gives the parts a place, or puts each season in its folder.
- **An image replaced inside a folder** by another one with the same name does not change the time of the folder. The browser shows the old one until it leaves its cache, and the scan does not see the change.
- **An image next to other parts** is ignored, also when there are many (`Chapter 5/1.jpg` when `Chapter 5/Extra/1.jpg` exists).
- **A `.zip` that is not a part** is opened at every scan, because nothing remembers it.
- **The place in a part** is per user, but it is read only when the part opens: two devices open on the same part do not follow each other.
- **Two pages side by side** start from the second page. A volume with one more page before the first pair (a colour page) shows the wrong pages together until its first wide page.
- **Very long strips:** ImageMagick refuses an image higher than the limit of its `policy.xml` (`identify -list resource`, `32KP` on the development machine). Such a first page has no cover. The reader shows it: the browser gets the original image.

## 10. Tests

`tests/MangaBundle` works on real archives and folders made in a temporary folder (`MangaFixture`), with the tables in memory (`MangaDatabaseTrait`).

| Test | Covers |
| :--- | :--- |
| `Model/PartNameTest` | The kind and the number for each way to write a name |
| `Model/NaturalOrderTest`, `PartOrderTest`, `ReadingModeTest` | The natural order, the order of the parts with the seasons and the fixed places, the automatic mode |
| `Model/Pages/*` | The pages of an archive and of a folder: what is left out, entries that point outside, links, passwords, broken files; the page of a phone |
| `Service/MangaScannerTest` | The scan: what is a series and a part, unchanged files not opened again, new, missing and found again, errors, corrections kept, a disk that is not mounted, a series stored before the libraries, another folder with its name, the other libraries left alone, a library deleted during its scan |
| `Service/PageSizeReaderTest`, `MangaCoverLoaderTest`, `SeriesViewTest` | The sizes and their time limit, the covers and their shape, where a user goes on reading and the releases of a series |
| `Controller/MangaRoutesTest` | Over HTTP: every route refused without the role, the routes of the admins refused to a user, the image of a page with its type and cache headers, what is not served, a library whose folder is not there |
| `Controller/LibraryRoutesTest` | Every route of a series or a part below its library: the ones of another library, or of none, are not found; every controller below a library resolves it |
| `Controller/ApiLibrariesControllerTest`, `Service/LibraryManagerTest` | The libraries for a user and for an admin, `MANGA_LIBRARY_ROOTS`, each refusal with its message, the scan of a new library, the library of a series and of a part; a library deleted with its covers, never the covers of the others, and not while it is scanned |
| `Controller/ApiPartsControllerTest`, `ApiScanControllerTest` | What the reader gets, the progress, the parts of another library not marked, the corrections; one scan of each library queued at a time |
| `Command/MangaListRefreshCommandTest` | What is kept of each entry of the two trackers, which trackers are read, its schedule |
| `Service/ListLinkerTest`, `ListEntryViewTest` | Which titles are the same, no doubtful match, the choices of the admins; the shelves and the role of the books, the entry of a series |
| `Controller/ApiListControllerTest` | The rows and the entries with what is owned, the filter, the choice of a link, the refresh of one tracker |
| `Service/Release/*` | What is read from the answers of MangaBaka (reduced from real ones) and which answers are errors, what is new and what is to come, a check from the queue to its end |
| `Controller/ApiReleasesControllerTest`, `Command/MangaReleasesCheckCommandTest` | The volumes to come, one check queued at a time; the output, the exit code and the schedule of the command |
| `Command/MangaScanCommandTest`, `Repository/MangaRepositoriesTest` | The output and the exit code of the command, a library that cannot be reached, one library only, its schedule; the queries compile |

The pages have no automatic tests: the site has no JavaScript test runner.

The file manager is covered by the shared tests of the CoreBundle and of `tests/BooksBundle/Controller/ApiFilesControllerTest`.
