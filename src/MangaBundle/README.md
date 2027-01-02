# Manga Bundle (`MangaBundle`): Guide

`MangaBundle` serves `manga.<domain>`:

- the libraries of the manga and the manhwa stored in folders of the server. The site shows one library at a time. The files are read as they are. The site changes them only when an admin asks: the file manager, "Delete" with the files, "Convert to CBZ", and the `.mangaignore` files that "Ignore" and "Delete" write;
- the metadata of the series and of the volumes, and their covers (§7);
- the new and the upcoming volumes of the series (§8).

1. [Configuration](#1-configuration)
2. [What is on the disk](#2-what-is-on-the-disk)
3. [The scan](#3-the-scan)
4. [API](#4-api)
5. [Pages and covers](#5-pages-and-covers)
6. [Pages of the site](#6-pages-of-the-site)
7. [Metadata](#7-metadata)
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
- **Deleting** one, after a confirmation, removes its series from the site, with their covers, their corrections and the progress of every user. The files stay as they are. While a scan of the library runs it is refused (`409`): the series that the scan adds are not in the confirmation.

**The settings of a library** (`GET` and `PUT …/settings`) are for its series that have none of their own:

| Setting | Values | Meaning |
| :--- | :--- | :--- |
| `content` | `mixed`, `manga`, `manhwa`, `manhua` | What the library holds. The automatic match takes only series of this type (§7). It has no value for a single series |
| `reading_mode` | `auto`, `pages`, `strip` | How the pages show. The reader takes the choice of the user for the series, then the mode of the series, then the one of the library. `auto` at each step means "ask the next one". At the end the shape of the pages decides (§5) |
| `reading_direction` | `auto`, `ltr`, `rtl` | Where the next page is, in the same steps. At the end the type of the series decides (§5) |
| `plain_number` | `auto`, `chapter`, `volume` | What a part is when its name does not say it (`012.cbz`). `auto`: a volume for a `.cbz`, else a chapter. A series can have its own value, or `null` for the one of the library |

A change of `plain_number` updates at once the parts that are already there (`PlainNumberUpdater`), and their order. It leaves out the ones whose name says "volume" or "chapter", and the ones whose kind is locked. For a library of manhwa: `manhwa`, `strip` and `chapter`.

**Roles** (`Version20261227140001`): `ROLE_USER_MANGA` reads. `ROLE_ADMIN_MANGA`, which includes it, also manages the libraries and their settings, scans, looks for new volumes, corrects the series and the parts, matches them and refreshes their metadata, deletes, ignores, relinks and converts them, and changes the files in the file manager. The server checks the role on every route, and the pages hide what a user may not do (`useIsMangaAdmin`). No other role includes them, not even `ROLE_SUPER_ADMIN`: after the migration an admin assigns `ROLE_USER_MANGA` in `/admin/users`, and a super admin assigns `ROLE_ADMIN_MANGA` there, or nobody can open the site. The steps on a server, with the sub-domain to add to an existing one, are in [`SERVER_SETUP_AND_DEPLOY.md` §2.4](../../docs/SERVER_SETUP_AND_DEPLOY.md#24-configure-envlocal) ("Manga libraries").

**Permissions.** PHP-FPM and the worker of `operations_async` must be able to read the folders of the libraries. To delete files and to write `.mangaignore` PHP-FPM must be able to write there too, and to convert a `.cbr` so must the worker. The worker of `files_async`, which copies and extracts the files of the file manager, must be able to write there too. Without the permission the action stops with a message, and the file stays as it was. The worker takes the folders from the database: a change of `MANGA_LIBRARY_ROOTS` needs no restart.

**The conversion of `.cbr` files** needs the program `unrar` on the server (`sudo apt install unrar`, from the `multiverse` repository of Ubuntu; `unrar-free` is another program, which was not tried). Without it the rest works, and "Convert to CBZ" says that it is not installed.

## 2. What is on the disk

**A series is a folder right inside the folder of a library.** A file next to these folders is left out.

**A part is a volume or a chapter**, at any depth below the folder of the series (`PartFinder`):

| On the disk | A part when |
| :--- | :--- |
| `.cbz` file | Always. Without images inside, the part has an error |
| `.cbr` file | Always. One that is really a zip is read as it is. A real RAR archive has the error "It is a RAR archive: convert it to CBZ to read it." and is `convertible` (see "Converting" below) |
| `.zip` file | It has images inside, and no book or other archive (`.epub`, `.pdf`, `.cbz`, `.rar`...). A `.zip` that cannot be opened is a part with an error. "Extract" of the file manager leaves the `.zip` where it is: its images are then a second part, until one of the two is deleted |
| Folder with images right inside | No other part is below it, not even an ignored one. So a `cover.jpg` next to the volumes is not a part, and a one-shot with its pages right in the folder of the series is one part |

**Pages** are the images of the part: `.jpg`, `.jpeg`, `.png`, `.gif`, `.webp` and `.avif`. In an archive they may be in inner folders. Everything is in natural order (`NaturalOrder`): "Chapter 2" comes before "Chapter 10", and `p9` before `p010`.

**Left out:** names that start with a dot, `__MACOSX`, symbolic links, any other file, and what a `.mangaignore` covers.

**The kind and the number** come from the name (`PartName`), once, when the part is found for the first time:

| Name | Read as |
| :--- | :--- |
| `Title v02 (2020) (Digital)`, `Vol. 2`, `Volume 2` | Volume 2 |
| `c012`, `Ch.12`, `Chapter 12.5`, `Episode 12`, `Capitolo 12` | Chapter 12, 12.5 |
| `Vol.01 Ch.005` | Chapter 5: the file is the chapter of a volume |
| `Title v01 (c001-007)` | Volume 1: the file is a volume and says what it holds |
| `Title v01-03`, `Vol. 1 - 3` | Volume 1. That the file holds several volumes counts only for the skipped ones (§8) |
| `012`, `012 - Some Title`, `Title 012 [group]` | Number 12. A volume or a chapter as `plain_number` says (§1) |
| `Title.v02.2020.Digital`, `Title.012.2020` | Volume 2, number 12: a year between dots is left out, as one in brackets |
| `Extras` | No number: the name is shown |

A folder without a number takes the one of the folder it is in (`Chapter 12/images`).

**The order** (`PartOrder`): the volumes, then the chapters. In each of the two, the parts with a number come first, by number, then the ones without a number, by name. When the numbers start again in each folder (`Season 1/Chapter 1`, `Season 2/Chapter 1`), the folders come one after the other. When they start again in the same folder with each season (`S1 Ep. 1`, `[Season 2] Ep. 1`), the seasons come one after the other, and the numbers without a season are before them. An admin can give a part a fixed place in the list (`fixed_position`), and the others follow around it. In the table the missing parts are after all the others. The page of the series shows them where they were (`withMissingInPlace()`).

### What is ignored: `.mangaignore`

A file with this name hides series, volumes and chapters from every user. It can be in the folder of the library, of a series, or deeper. It is the only place that says what is ignored: the user writes it on the disk, or the site does. It stays when the database is emptied, and it goes with its folder.

| Content | Effect |
| :--- | :--- |
| Nothing, or only spaces and empty lines | The folder it is in is ignored, with all that is below |
| Only comments (`# …`) | None |
| Anything else | The rules of a [`.gitignore`](https://git-scm.com/docs/gitignore), relative to the folder of the file and valid below it. The last line that speaks of a name decides |

- **Examples:** `*.5*` takes `Chapter 10.5.cbz` and `Season 1/Chapter 3.5`, but also `Chapter 10.55.cbz`. `Extras/` takes every folder with that name.
- **Special characters:** a group in brackets needs backslashes (`\[Group\] Chapter 1.cbz`): without them `[Group]` means "one of these letters".
- **Several files** (`IgnoreRules`): each one is read by itself. A deeper file cannot bring back what a higher one ignores.
- **What a rule can hide:** folders, `.cbz`, `.zip` and `.cbr` files. The single images of a part cannot be ignored.
- **A `.mangaignore` that is a symbolic link** is left out.

**"Ignore"** of the admins (`ItemIgnorer`, `IgnoreEditor`) writes one line with the exact name: `/Season\ 1/\[G\]\ 2.5.zip`. A part goes in the file of the folder of its series, a series in the one of the folder of the library. What is no longer on the disk is left out: there is nothing to ignore. Something that changed on the disk since the last scan stops the action, and nothing is written. A series whose only part is its own folder (a one-shot) is ignored as a series.

**"Restore"** takes that line away, and deletes the file when nothing is left in it, because an empty file ignores its whole folder. When a rule of the user covers the item, the line `!/name` is added after it, in each file that has such a rule. It is refused (`422`, with the file and the rule) for an empty file, inside an ignored folder, and for a rule that also ignores all that is inside, as `*` does.

**The rows of what is ignored** stay in the tables, with the progress of the users, and no answer has them. When the file is gone too, the next scan makes it `missing` if any user has a progress in it, and else removes the row: the file may only be on a disk that is not there now. An ignored item is not a missing one.

### Deleting

"Delete" (`ItemRemover`) removes the rows, and with "also from the disk" the files, for good. On the disk it touches only what the last scan found there (`ItemDisk`):

- **A missing part or series** loses its row, and nothing else. What is at its path now is something else: a folder of images is no part any more once an archive comes in it.
- **An archive** goes, and then the folders of the series above it that are left empty.
- **A folder of images** loses its images. The folder goes only when nothing else is in it: another file stays, with the folder.
- **A series** goes with its whole folder. The confirmation says how many other files and folders are in it.
- **What changed since the last scan** is refused, with a message that asks for a scan first: a folder that is not the same part any more, a series with a part that the scan has not seen, or one that a rule ignores since. No confirmation has counted it.
- **Links** are never followed.

A folder of the library that is empty is taken for a disk that is not mounted: "Delete", "Ignore" and "Restore" stop with `503`.

### When a file changes name or format

The row of a part holds the progress of the users, the corrections, the locks and the metadata. When its file is replaced, the row goes on with the new one, and the image of its first page and its page sizes are made again (`Relinker`). A saved page after the last one becomes the last one.

- **Only the format changes** (folder, `.zip`, `.cbz`, `.cbr`, in every direction): the scan does it. The path without the extension must be the same, in the same series. The old file must be gone, and exactly one file can be the new one.
- **Both formats were there for a while:** when the old one goes, its row takes the place of the new one. A user who has a progress in both keeps the one in the new file. What an admin corrected in either of the two rows stays (kind, number, metadata, cover, left out of the counts). Where both were corrected the old one counts.
- **The name changes:** an admin says what the part is now ("Relink", `SeriesRelinker`). The kind and the number come from the new name, except the locked ones.
- **A series that was renamed, or moved to another library:** an admin chooses the new one. The parts are matched by path, then by path without the extension, then by kind and number, when only one part of each side has them (`PartMatcher`, with the `FileMatcher` of CoreBundle, which the shelves of the books use too). What only one side has stays: the old parts as missing, the new ones as they are. The old series keeps its title, its settings and its metadata. What it does not have comes from the new one: a title that is not only the name of the folder, a setting, the match with MangaBaka, a field or a cover that an admin changed.

The old row is the one that stays, so its id and its address (`/parts/12`) stay valid. There is one exception, for a part: when only the row of the new file was corrected (kind, number, metadata or cover), that one stays.

### Converting `.cbr` files

"Convert to CBZ" (`PartConverter`, `CbrConverter`) runs on the `operations_async` worker, one part for each message, so the other tasks of the worker get their turn. A RAR archive is converted and not read as it is, because reading it would start a process for each page, which is slow with solid archives. The PHP extension for RAR is not in the repository that PHP 8.5 comes from (December 2026): it would have to be compiled on the server, again for each version of PHP.

1. `unrar` extracts the archive in a temporary folder, which is removed at the end. It has 10 minutes.
2. The images go in a new `.cbz`, in natural order and without compression, with `ComicInfo.xml` if there is one. **An archive that holds anything else is not converted:** another archive, a PDF or an image the site does not read (`.bmp`, `.tif`, `.jxl`...) would be lost with the `.cbr`. The error names the first one. Only these are left out without a word: hidden files, `__MACOSX`, `Thumbs.db`, `desktop.ini`, and texts up to 64 KB (`.txt`, `.nfo`, `.url`, `.sfv`).
3. Every page is read back from the `.cbz` and compared (CRC-32) with the extracted one.
4. The `.cbz` is written to the disk for good (`fsync`), goes next to the `.cbr`, never over another file, and the `.cbr` is deleted. The row goes on with the `.cbz`.

After an error the `.cbr` is as it was, the reason is in the state of the conversion, which is in the cache (`ConversionProgress`) and in the panel (§6.5), and the next part goes on. A stop of the worker halfway leaves a hidden `.convert-….tmp` next to the file. The queue tries the part again after an hour, and writes over it.

### Tables

| Table | Entity | Content |
| :--- | :--- | :--- |
| `manga_library` | `Library` | `name`, `base_path` (the absolute path of the folder), `content`, `reading_mode`, `reading_direction` and `plain_number` (§1), `created` |
| `manga_series` | `Series` | `library_id`, `path` (the name of the folder, unique in its library), `title` (at first the name of the folder), `reading_mode` and `reading_direction` (`auto`: as the library), `plain_number` (`null`: as the library), `original_url` (the page an admin says the files come from), `translation_group` (who translated it, as an admin writes it), `state`, `created`, `updated` (when a new part was found), `mangabaka_id` (§7), `releases` and `releases_checked` (§8) |
| `manga_part` | `Part` | `path` below the folder of the series (empty when that folder is itself the part), `type` (`archive`, `folder`), `kind` (`volume`, `chapter`), `number`, `position` (the place, from 1 without holes, the missing parts last), `fixed_position`, `page_count`, `size`, `modified`, `error`, `state`, `counted` (`false`: an admin left it out of the counts, §6.3), `locked_fields` (what no setting and no refresh changes: `kind`, `number`), `created` |
| `manga_series_metadata` | `SeriesMetadata` | One row for a series, with the same id: `description`, `authors`, `artists`, `genres`, `status`, `year`, `type`, `content_rating`, `licensed` (in English), `total_chapters`, `total_volumes`, `rating` (0 to 100), `mal_id` and `anilist_id` (its entries on MyAnimeList and AniList), `provider_title` and `provider_cover` (the last ones of MangaBaka), `match_manual`, `match_tried`, `locked_fields`, `cover_source`, `cover_version`, `fetched` |
| `manga_part_metadata` | `PartMetadata` | One row for a part that has any of it: `description`, `release_date`, `isbn`, `locked_fields`, `cover_source`, `cover_version`, `fetched` |
| `manga_progress` | `Progress` | For a user and a part: `page` (from 1), `page_offset` (how much of the page is above the screen, from 0 to 1, for the vertical mode), `finished`, `last_read`. No row: never opened |

`state` (`DiskState`) is `present`, `missing` (gone from the disk) or `ignored` (a `.mangaignore` covers it).

The paths of the series and of the parts are compared byte by byte (`utf8mb4_bin`), as the disk does.

## 3. The scan

`php bin/console manga:scan [--library=ID]` (`MangaScanner`) brings the tables in line with the folder of each library, one after the other, or of one only. On the `operations_async` worker it runs every night at 05:00 for every library, and for one library when an admin asks (`POST /api/libraries/{library}/scan`) or has just added it.

- **Only what changed is opened.** A part with the same size and time is not read again. The size of a folder is the one of its images, and its time the last one among the folder and its images, so an image that is written over counts as a change. Of an archive only its directory is read, never the images. On the development machine 4000 parts took 9 seconds the first time and 0.3 seconds the next one.
- **New parts** are added. **Changed parts** are read again, and what was made of them is removed (`PartCache`). **A part that changed format** goes on with its row (§2).
- **What is gone** is `missing`. The pages show it with a bin, and a missing part is in no count (§4). The row stays, so a part that comes back at the same path has its progress again. A file with another name is a new part, until an admin relinks the old one to it (§2).
- **What a `.mangaignore` covers** is `ignored` (§2). A series with all its parts ignored is not missing: its page lists them.
- **What an admin corrected stays:** title, reading mode, kind, number and place.
- **A broken archive** (not a zip, a password, no images) does not stop the scan. The reason is in `error` of the part, and in the result of every scan until the file changes.
- **A folder or a `.mangaignore` that cannot be read** leaves its series as it was, and is in the errors of the scan. The `.mangaignore` of the library stops the scan.
- **A library whose folder is not there**, or is empty when the library has series, is taken for one on a disk that is not mounted: its scan fails and marks nothing. The other libraries are scanned all the same, then the command ends with a failure.
- **Without libraries** the command does nothing and ends well, because it runs every night on every server.

After each completed scan of a library the command queues the match of its new series with the ones of MangaBaka (§7), and at the end the covers (§5). Both run on the `operations_async` worker, stop after a minute and queue themselves again.

The state of the last scan of each library is in the cache for one day (`ScanProgress`).

**The actions of the admins** ("Ignore", "Restore", "Delete", "Relink" and a conversion) bring in line only the series concerned, at once (`MangaScanner::refresh()`). They are refused (`409`) while a scan of the library is waiting or running, except the conversion, which runs on the same worker.

## 4. API

Every route is on `manga.<domain>` and answers JSON. `assets/components/BackendApi.js` has one function for each route. Errors have a message for the user in `detail`:

| Status | When |
| :--- | :--- |
| `400` | A wrong parameter of the list of the series or of the search on MangaBaka |
| `404` | Something that is not there |
| `409` | An action that a running scan or conversion does not allow |
| `422` | A file that cannot be read or written, a wrong value in a body, a match or an image that cannot be used |
| `503` | The folder of the library is not there, or MangaBaka does not answer |

What is in a library is below `/api/libraries/{library}` (`…` here), and a series or a part of another library is `404` there (`MangaLibraryListener`). An ignored series or part is `404` too. The ids of a body that are not in the library, or are ignored, are left out. The home page and the releases are about every library.

| Method | Path | Role | Answer |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/libraries` | user | `[{id, name, series_count}]` by name, with `base_path` for the admins. `series_count`: without the missing and the ignored ones |
| `GET` | `/api/libraries/manage`, `/api/libraries/folders?folder=` | admin | What "Manage libraries" needs, and the folders right inside one, to choose the one of a new library ([answers](../CoreBundle/src/Service/Library/README.md#2-what-a-bundle-gives-the-server)) |
| `POST` | `/api/libraries` | admin | Body `{name, folder}`. Adds a library and queues its first scan: `{id}`. `400`, `409` and `422` for what cannot be one ([rules](../CoreBundle/src/Service/Library/README.md#1-the-folder-of-a-library)) |
| `PUT` | `/api/libraries/{library}` | admin | Body `{name}`. Answers `{id}`, `409` for the name of another library |
| `DELETE` | `/api/libraries/{library}` | admin | Deletes the library and what the site knows of its series (§1): `{id}` |
| `GET`, `PUT` | `…/settings` | user, admin to write | `{content, reading_mode, reading_direction, plain_number}` (§1) |
| `GET` | `/api/series/{series}/library`, `/api/parts/{part}/library` | user | `{library_id}`, for the addresses without a library (§6) |
| `GET` | `/api/dashboard` | user | `Dashboard`, the rows of the home page over every library (§6.1) |
| `GET` | `…/series?q=&filter=&group=&genre=&author=&series_status=&content_rating=&licensed=&type=&sort=&order=&limit=&offset=` | user | `{series: [Series], series_count, total_count, missing_count, translation_groups, metadata_values}`: one page of the list (see "The list of the series" below) |
| `PUT` | `…/series` | admin | Body `{series: [ids], reading_mode, reading_direction}`; the one that is `null` or not there stays as it is. Answers `{series: [ids]}` |
| `PUT` | `…/series/mark-read`, `…/series/mark-unread` | user | Body `{series: [ids]}`: every part of them, also the missing ones. Answers `{series: [ids]}` |
| `GET` | `…/series/{series}` | user | `SeriesDetail` |
| `PUT` | `…/series/{series}` | admin | Body `{title, reading_mode, reading_direction, plain_number, original_url, translation_group}`, where `plain_number: null` is "as the library", and `null` in the last two removes what was there. A title that changes is locked. Answers `SeriesDetail` |
| `GET` | `…/parts/{part}` | user | `PartDetail`, for the reader |
| `PUT` | `…/parts/{part}` | admin | Body `{kind, number, fixed_position, locked?}`, where `null` is "no number" and "automatic place". A kind or a number that changes is locked. `locked`, when it is there, says which of `kind` and `number` are locked after it: any other name is dropped, and the locks of the other fields stay. Answers `SeriesDetail`, because the other parts move too |
| `PUT` | `…/parts` | admin | Body `{parts: [ids], kind, counted}`: the same kind for several parts, which is locked, and whether they are in the counts. The one that is `null` or not there stays as it is. Answers `{parts: [ids]}` |
| `GET` | `…/parts/{part}/pages/{page}?v={version}&small=1` | user | The image of a page, from 1. `small`: the one for a phone (§5) |
| `PUT` | `…/parts/{part}/progress` | user | Body `{page, offset, finished}`: `offset` is how much of the page is above the screen, from 0 to 1. The reader sends `finished: true` at the last page. A finished part stays finished when it is opened again |
| `PUT` | `…/parts/mark-read`, `…/parts/mark-unread` | user | Body `{parts: [ids]}`. Unread deletes the progress |
| `POST` | `…/removal` | admin | Body `{series: [ids], parts: [ids]}`. What a deletion would take: `{series, parts, missing, size, users, other_files}`, all numbers. `parts` has the ones of the series, also the ignored ones, `missing` is how many of them are gone already, `size` is in bytes, `users` is how many users have a progress there. `other_files` is how many files and folders in the folders of the series are not in a part (a folder without parts counts as one, a `.mangaignore` does not count): they go with a series, and it is 0 for parts |
| `POST` | `…/remove` | admin | Body `{series, parts, files}`. Removes the rows, the progress of every user, the covers and the page sizes. With `files: true` it also deletes the files, or the folder of the series with all it holds, for good. With `false` it adds a line to the `.mangaignore` for what is still on the disk, or the next scan would add it again. What is missing loses only its row (§2). Answers `{series, parts}`: how many. `422` with the names for what cannot be deleted or changed since the last scan: these keep their rows, and the others are removed all the same |
| `POST` | `…/ignore` | admin | Body `{series, parts}` (§2). Answers `{series, parts}`: how many. `422` when one of them changed since the last scan: nothing is ignored then |
| `GET` | `…/ignored`, `…/series/{series}/ignored` | admin | `{items: [{path, name, rule, file}]}`: the ignored folders of series, and what is ignored inside a series, read from the disk. `path` and `file` (the `.mangaignore`) are from the folder of the library, `name` is the name on the disk, `rule` is the line, `null` for an empty file. What is inside an ignored folder is not listed |
| `POST` | `…/restore` | admin | Body `{paths: [path]}`. Answers `{restored}`: how many. `422` for a rule that cannot be undone from the site (§2): nothing is written then |
| `POST` | `…/parts/{part}/relink` | admin | Body `{target}`: the id of the part of the same series that the missing one is now (§2). Answers `SeriesDetail` |
| `GET` | `…/series/{series}/relink` | admin | `{candidates: [{id, title, path, library_id, library, parts_count, matches}]}`: the series of every library that are on the disk, the ones with the most parts in common first |
| `POST` | `…/series/{series}/relink` | admin | Body `{target}`. Answers `{library_id, id}`: where the series is now |
| `POST` | `…/convert` | admin | Body `{parts: [ids]}`. Queues the conversion of the ones that are `convertible`, `202` with `{conversion}`. `409` while another one of the library waits or runs, `422` when there is nothing to convert or `unrar` is not installed |
| `POST` | `…/scan` | admin | Queues a scan of the library, `202` with `{scan}`: the one that is already waiting or running, if any |
| `GET` | `/api/metadata/search?q=` | admin | `{results: [{id, title, native_title, type, status, year, total_volumes, total_chapters, authors, description, cover_url, url}]}`: the first 10 results of MangaBaka, without the novels |
| `PUT` | `…/series/{series}/match` | admin | Body `{mangabaka_id}`. Matches the series and reads its metadata at once, or removes the match with `null` (§7). Answers `SeriesDetail` |
| `PUT` | `…/series/{series}/metadata` | admin | Body `{description, authors, artists, genres, status, year, locked}`. `locked` is the list of the locked fields after it. Without it, the fields that change are locked and the other locks stay. Answers `SeriesDetail` |
| `GET` | `…/parts/{part}/metadata` | user | `{description, release_date, isbn, locked}` |
| `PUT` | `…/parts/{part}/metadata` | admin | Body `{description, release_date, locked}`, where `locked` works as for a series. The names of the other locks of a part (`kind`, `number`) are left out. Answers as `GET` |
| `GET` | `…/series/{series}/covers`, `…/parts/{part}/covers` | admin | `{covers: [{id, url, label}]}`: the covers MangaBaka has, empty for a series without a match |
| `PUT` | `…/series/{series}/cover`, `…/parts/{part}/cover` | admin | Body `{cover}`, the id of one of them. Answers `SeriesDetail` |
| `POST` | The same two | admin | Multipart `file`: a JPEG, a PNG or a WebP of at most 10 MB. Answers `SeriesDetail` |
| `DELETE` | The same two | admin | Back to the automatic cover (§5). Answers `SeriesDetail` |
| `POST` | `…/metadata/refresh` | admin | Body `{series, parts, replace_locked}`: some series, some parts, or the whole library without either. `202` with `{refresh}`. While one is waiting or running, the new work is added to it |
| | `…/files/*` | user, admin to write | The file manager on the folder of the library ([guide](../CoreBundle/src/Model/FileManager/README.md)) |
| `GET` | `/api/releases` | user | `{upcoming_volumes: [{title, date, series: {id, library_id, title}}]}`: the volumes to come of the series of every library, by date (§8) |
| `GET` | `/api/translation-groups` | admin | `{translation_groups: [names]}`: the ones the series of every library have, by name |
| `POST` | `/api/releases/check` | admin | Queues a check for new volumes of the series of every library, `202` with `{check}`: the one that is already waiting or running, if any |

**The list of the series:**

- `q`: words in the title, in the authors or in the name of the folder, in upper or lower case (in the authors and in the folder the accents count).
- `filter`: `unread` (nothing read), `reading` (begun, not finished), `read`, `missing` (the series is gone, or some of its parts are).
- `sort`: `recent` (last read, the default), `updated` (last part found), `title`. `order`: `asc` or `desc`.
- `limit`: 1 to 100, 20 by default.
- `series_count` counts the series that match, `total_count` all of them, `missing_count` the ones the filter `missing` would give in the library. **Missing series are in the list and in its counts, missing parts are in no count.** `translation_groups` has the groups of the whole library, by name.
- `group`: only the series with this translation group.
- `genre`, `author`, `series_status`, `content_rating`, `licensed`: the filters by the metadata (`MetadataFilter`, [rules](../CoreBundle/src/Service/Metadata/README.md#2-the-row-of-a-series)). `type`: `manga`, `manhwa`, `manhua`..., as MangaBaka says it.
- `metadata_values`: `{genres, authors, statuses, content_ratings, licensed, types}`, the values that the series of the whole library have, for the choices of these filters.

**`Series`**
```json
{
  "id": 4, "title": "Arifureta", "path": "Arifureta - I Heart Isekai", "reading_mode": "auto", "reading_direction": "auto", "state": "present",
  "missing_count": 0, "created": "2026-12-26T22:58:03+01:00", "updated": "2026-12-26T22:58:03+01:00", "last_read": null,
  "parts_count": 3, "volumes_count": 3, "chapters_count": 0, "finished_count": 0,
  "new_volumes": [{"title": "Volume 4", "date": "2026-12-08"}], "skipped_volumes": [],
  "total_chapters": null, "total_volumes": null, "status": "releasing",
  "cover_url": "https://…", "cover_source": "provider", "continue": null
}
```
- `reading_mode`: `auto` (as the library), `pages`, `strip`. `reading_direction`: `auto` (as the library), `rtl` (right to left), `ltr` (left to right).
- `state`: `present` or `missing`. The missing series are in the list, in their place.
- `missing_count`: the missing parts of a series that is on the disk. They are in no other count, nor in `continue`, in `previous` and `next`, or in the volumes. `last_read` is also about them.
- `new_volumes`, `skipped_volumes`: the volumes that came out after the last one of the series, and the ones before it that the library does not have (§8). A volume is `{title: "Volume 4", date: "2026-12-08"}`. The `date` of a skipped one is `null` when only the numbers of the files say that it was skipped.
- `total_chapters`, `total_volumes` (`null` as long as the series goes on) and `status`: from the metadata, `null` when they are not known.
- `cover_url`: the cover of MangaBaka or the one an admin chose (§5), else the first page of the first part that can be read, `null` without one, or as long as its image is not made (§5). The list has the small image, the detail the big one.
- `cover_source`: `page`, `provider` (MangaBaka) or `upload`.
- `continue` (`Continue` or `null`): in the list, `null` also for a series the user has not begun.

**`SeriesDetail`**: a `Series` with:
- `parts`: `[Part]` in their order, with the missing ones where they were;
- `library_reading_mode`, `library_reading_direction`, `plain_number` (`null`: as the library) and `library_plain_number`;
- `original_url`: the page the files come from (`http` or `https`), `null` when no admin wrote it. MangaBaka never changes it;
- `translation_group`: who translated it, a free text, `null` when no admin wrote it;
- `match`: `{mangabaka_id, url, manual, links}` or `null` (§7), where the links are its entries on MyAnimeList and AniList, `{name, url}`;
- `metadata`: `{description, authors, artists, genres, status, year, type, content_rating, licensed, total_chapters, total_volumes, rating, fetched, locked}`, or `null` when there is nothing at all. It can also hold locks only. `locked` can have `title`, `description`, `authors`, `artists`, `genres`, `status`, `year` and `cover`;
- `releases` (§8): `{mangabaka_id, checked, last_volume, upcoming_volumes}`, `null` for a series without numbered volumes, or that was never looked for. The volumes are as in `new_volumes`. `last_volume` is the last one MangaBaka knows, `null` when it has no data.

**`Continue`**: `{part_id, label, page}`, where the button "Continue" leads: the part read last at its page, or the next one that is not finished, then the ones before it that are not. `null` when no part that counts and can be read is left, else the first part when nothing was read.

**`Dashboard`**: `{continue: [item], libraries: [{id, name, items: [item]}]}`, at most 20 items in a row, one for each series.
- An item of `continue`: `{series_id, library_id, title, cover_url, part_id, label, page, page_count, last_read}`, the series read last first. `part_id`, `label` and `page` are the ones of `Continue`. A series with nothing left to read is not there.
- An item of a library: `{series_id, library_id, title, cover_url, parts_count, volumes_count, label, created}`, the newest addition first. The counts are of the parts added within a day of the newest one of the series, whose date is `created`, without the ones left out of the counts. `label` is the one of the part when it is alone, else `null`.
- `libraries` has the library with the newest addition first, without the ones that have no series. `cover_url` is the one of the series, as in the list.

**`Part`**
```json
{
  "id": 18, "series_id": 6, "path": "Season 1/Ch. 2.zip", "name": "Ch. 2", "folder": "Season 1", "type": "archive",
  "state": "present", "counted": true, "kind": "chapter", "number": 2, "label": "Chapter 2", "position": 2, "fixed_position": null,
  "page_count": 40, "size": 229464, "error": null, "convertible": false, "created": "2026-12-26T22:58:03+01:00",
  "progress": {"page": 2, "offset": 0, "finished": false, "last_read": "2026-12-26T23:00:20+01:00"},
  "locked": [], "release_date": null, "has_description": false, "cover_url": "https://…", "cover_source": "page"
}
```
- `label`: what to show, the kind and the number, or the name.
- `state`: `present` or `missing`. The first page of a missing part cannot be read any more, but `cover_url` may still give the image in the cache.
- `counted`: `false` for a part that an admin left out of the counts. It is in none of `parts_count`, `volumes_count`, `chapters_count` and `finished_count`, nor in what was added to a library.
- `error`: why it cannot be read. Such a part has no cover, unless an admin chose one, and `GET …/parts/{part}` answers `422`, as for a folder whose images are gone since the scan.
- `convertible`: a `.cbr` that is a RAR archive, and `error` says so.
- `locked`: the fields that no setting and no refresh changes: `kind`, `number`, `description`, `release_date`, `cover`.
- `progress`: `null` for a part that was never opened.

**`PartDetail`**: a `Part` with:
- `version`: for the URLs of the pages;
- `pages`: `[{width, height}]`, one for each page. Both are `null` when the size is not known (§5);
- `reading_mode` and `reading_direction`: the ones to use when the user chose nothing, never `auto`;
- `series`: `{id, title}`;
- `previous` and `next`: `{id, label}` or `null`, without the parts that are missing or cannot be read.

`page_count` is here the number of images on the disk now, which may be newer than the last scan.

**`Scan`**: `{id, status, queued_at, started_at, ended_at, total, processed, added, updated, missing, errors, error}`: the state of a run, as the request that queues it answers. How it goes on is in the panel (§6.5). `status` is `queued`, `running`, `completed` or `failed` (with the reason in `error`). `total` and `processed` count the series, the next three the parts. `errors` is `[{series, part, error}]`: `series` is the name of the folder, `part` is `null` when the whole series could not be read. The next three shapes have the same `id`, `status`, times and `error`:

- **`Conversion`**: `total` and `processed` count the parts, `errors` is as in a scan.
- **`MetadataRefresh`**: `total` and `processed` count the series, or the parts when only some parts were asked for. In `errors`, `series` is the title and `part` the path. `unmatched` is `[{id, title}]`: the series without a match at the end.
- **`ReleaseCheck`**: `unlinked` and `errors` are `[{id, library_id, title}]`: the series not matched with one of MangaBaka, and the ones MangaBaka gave an error for.

## 5. Pages and covers

**The image of a page** is copied from the archive or the folder to the browser without being changed or kept in memory. Only a phone asks for a smaller one.

- The page is asked by its number, and the server finds the file: no path comes from the browser. A symbolic link is never followed out of the folder of the library.
- The media type comes from the first bytes of the image (`PageType`), not from its name. Anything else than JPEG, PNG, GIF, WebP and AVIF answers `422`.
- **Cache:** with the current `version` in `v`, the browser keeps the image for a year and never asks again. Without it, or with an old one, the browser asks each time, and gets `304` when the image did not change (`ETag`).
- **On a phone** (`small=1`, `SmallPage`): a JPEG or a PNG whose shorter side is more than 1200 px is made that large, as a JPEG. A page of 1.6 to 1.9 MB becomes about 0.5 MB, in 0.2 seconds on the development machine. It is made at each request and not kept on the server: the browser keeps it. Any other image is sent as it is.
- The session is released first (`PdoSessionHandler` locks it), so several pages load at the same time.

**The size of the pages** (`PageSizeReader`): the first request of a part reads the start of each image, for at most one second, then the sizes are in the cache, until the part changes or is removed. On a slow disk the last pages may have `null` the first time: the next request goes on from there.

**The automatic mode** (`ReadingMode::fromPages()`): `strip` when at least half of the pages are 1.9 times as high as wide or more, else `pages`.

**The automatic direction** (`ReadingDirection::fromSeries()`): `rtl` for pages, but `ltr` for a series that is a manhwa on MangaBaka, or that has no match in a library of manhwa. A manhua stays `rtl`, because its direction depends on the edition. A strip is `ltr`: only the progress bar and the buttons for the parts have a direction there.

**Covers** (LiipImagine) are 300 px wide (`manga_thumb`) or 600 px (`manga_cover`), WebP. A long strip is cut after its top. There are two kinds, and `MangaCoverLoader` tells them apart by their path:

| Path | Cover |
| :--- | :--- |
| `12` | The first page of part 12. It is read from the file of the part when it is needed |
| `series/5/{version}`, `parts/12/{version}` | A cover that is stored (`CoverStore`): an image of MangaBaka, or one an admin sent |

- **Which one:** a series has the cover of MangaBaka as soon as there is one, else its first page. A volume and a chapter have their first page. For both, an admin can choose a cover of MangaBaka or send an image (`CoverManager`, on the [common code](../CoreBundle/src/Service/Metadata/README.md#3-covers)): the cover is then locked, and "Back to the automatic one" unlocks it.
- **The stored covers** are in `var/share/<env>/manga-covers/`, which a deploy does not touch. They are not in the database backup. Nothing makes an uploaded one again. An image of MangaBaka is downloaded once and never shown from its site, except as the preview in the search and where a cover is chosen.
- **An image from outside** is checked and made again as a JPEG ([rules](../CoreBundle/src/Service/Metadata/README.md#3-covers)).
- **The URL** changes with the image: the size and the time of the file for a first page, the version in the path for a stored cover. It may answer an error (a first page that is not an image): the page needs an image to show then.
- **What removes them** (`PartCache`): a file that changes loses the image of its first page and keeps a stored cover (`forget()`). A part or a series that is deleted loses both (`remove()`, `removeSeries()`).
- **When they are made:** `manga:covers:warmup` makes the first pages that are not there after each scan, and after a refresh of some parts, on the `operations_async` worker. It stops after a minute and queues itself again, so the other tasks of the worker do not wait for the thousands of covers of a new library. Before it ends it looks once more, for what an admin changed meanwhile. When no cover is missing nothing is queued. `CoverProgress` keeps how far it is, for the panel (§6.5); run by hand, the command prints it. A cover that cannot be made is tried once in each round, and is in its `errors`. The first parts of every series are done first, then the second ones, and so on: the library, and the top of each page, are complete before the rest. What reads files again outside a scan starts it too (`MangaScanner::refresh()`): a relink, a restore, a conversion. The images of a stored cover are made when it is stored.
- **An image that is not made yet has no URL** (`cover_url` is `null`), and the page shows the title in its place until the live update (§6.5). LiipImagine would make it when the browser asks, and keep a PHP-FPM process busy: with 5 of them, the covers of one new series stopped the whole site for half a minute (production, 2026-12-28). The same is true for the large cover at the top of a series (`manga_cover`), where the thumbnail stands in until it is made.
- **Speed:** `MangaCoverLoader` decodes a large JPEG at a smaller size: 80 to 125 ms for a cover instead of 250 to 380 ms on the development machine.

## 6. Pages of the site

The React app is `assets/app.js` (Encore entry `manga`), with its pages in `assets/pages/`:

| Address | Page |
| :--- | :--- |
| `/` | The home page, over every library (§6.1) |
| `/libraries/:libraryId` (`…` below) | The library (§6.2) |
| `…/series/:id` | A series (§6.3) |
| `…/parts/:id` | The reader (§6.4) |
| `…/files/*` | The file manager on the folder of the library, read-only for who is not an admin |
| `/library`, `/files/*` | Redirect to the library shown last in this browser (`manga.library` in localStorage), or to the one with the lowest id |
| `/series/:id`, `/parts/:id` | Redirect to the library of the series, which the server tells |

Every link is built in `utils/paths.js`, and the ones of the panel (§6.5) in `MangaOperationProgress`. The redirects (`components/libraries/redirects.jsx`) are for the navbar of the home page, and for the addresses from before the libraries.

**The navbar** (`MainLayout`) has "Home", "Library" and "Files", and the selector, which leads to the library or to the files of the other one. The home page (`HomeLayout`) is in no library: it has no selector, and "Library" and "Files" lead to the library shown last, through `/library` and `/files`. Without any library there is no navbar: the page says so, and an admin can add the first one.

Some of the code comes from the BooksBundle, so that the two sites look and behave the same: the cards of the home page, the grid and its toolbar, the look of the cards (`BookCard.css`), what the keys, the wheel and the fingers ask for (`utils/pageTurns.js`) and the full screen button. A change there changes both sites.

### 6.1 The home page

`pages/Home.jsx`, over every library. The rows and the page are in CoreBundle (`components/dashboard/`), and the home page of the books has the same ones.

- **"Continue reading"**: the series the user is reading, the last read first. Under the cover are the title and "Chapter 12, page 8 of 40". When a chapter or a volume is finished, the next one takes its place. The cover opens the reader at the place saved, the title leads to the series.
- **"Recently added in …"**, one row for each library, the one with the newest addition first: the series that got new parts, with "50 new chapters", or "Volume 3" for one alone. The cover and the title lead to the series, the name of the row to the library.
- **The rows** scroll sideways: with the two arrows on a wide screen, with the finger on a phone. The slider at the top right, which a phone does not have, changes the size of the covers, as in the library.
- **Empty:** a row without items is not shown. When no library has a series, the page says so.

`Dashboard` (the service) sends at most 10 queries, and one more for each library, whatever the number of series. The cover of a series comes from `MetadataView`, as in the library. The place where a user goes on is worked out there again, by the rule of `SeriesView`, because `SeriesView` loads every part of every series. A test compares the two.

### 6.2 The library

- **The cards** (`SeriesCard`): the cover, the title, and "12 / 40 chapters" (volumes, or parts when the series has both). The cover leads to the series. "Continue", for a series the user has begun, opens the reader where the user left it. A series that is read has a check, and one with new or skipped volumes has the button "2 new, 1 skipped" of its page, whose list has no links (§8).
- **"40 / 201 chapters"**, with the sign of a disk: how many of the chapters that came out are in the library, when MangaBaka knows the total. A series with volumes only is compared with the volumes. Nothing is shown for a series with both, because its volumes hold chapters too, nor when the library has more than the total (`ownedOf`).
- **Missing on the disk:** the series stays, with a bin on a red cover. In its menu the admins have "Relink" (its folder was renamed or moved) and "Delete". A series that is there, with some parts missing, shows how many in red.
- **Search, filter and sort** are done by the server and kept in the address (`?q=&filter=&group=&genre=&author=&series_status=&content_rating=&licensed=&type=&sort=&order=`). The search looks in the title, in the authors and in the name of the folder. The sort, its direction and the filters look and work as in the books (`ListFilters.jsx` of the BooksBundle). **Filters** opens the reading status (unread, reading, read, and missing, which is there only when something is missing), the translation group, and the metadata (`MetadataFilters`): the genre (several: a series must have all of them), the author, the status of the series, the content rating, the English licence and the type. Except for the reading status, the choices are the values that the series of the library have, and a filter without any is not there. On a phone one button next to the search opens the sort, the filters and the size of the covers. The filters and the search work together, and below the toolbar each one in use can be removed, also a single genre. The next series load while the page scrolls. The slider changes the size of the covers, for this browser.
- **"Select"** works as with the books (shift+click selects up to a series; "Select all" takes the series loaded so far). Every user can mark as read and as unread. The admins also have reading mode, refresh metadata, ignore and delete.
- **"Scan"** (admins) starts a scan of the library shown, and the panel in the header follows it (§6.5). The list is loaded again while the scan goes on, also for one that somebody else starts, or the night, and so it is while the metadata are refreshed.
- **"Upcoming"** lists the volumes to come of every library (§8).
- **The menu** next to them is for the admins (on a phone it also has "Scan" and "Upcoming"):
  - "Check new volumes" looks for them, for the series of every library (§8).
  - "Refresh metadata" reads every series of this library again (§7).
  - "Ignored series" lists what a `.mangaignore` hides, with its rule, and "Restore".
  - "Settings" has the four settings of the library (§1).
- **Empty:** the page says whether there is no series yet, the scan found none in the folder of the library, or nothing matches the search and the filter.

### 6.3 A series

The top of the page and the drawers "Edit" and "Match" are made of components that every site can use ([list](../CoreBundle/src/Service/Metadata/README.md#4-the-pages)).

- **At the top** (`SeriesHeader`), side by side on a desktop and one below the other on a phone:
  - the cover, and where to go on: the progress; "You have 40 of 201 chapters"; the last volume known in English (§8); "Taken from" with the site of the original URL, a link to it; "Translated by" with the translation group; and the button "Start reading", "Continue" with the part and the page, or "Read again" when nothing is left;
  - the description, cut after some lines with "more";
  - type, status, year, content rating, "Licensed in English" when it is, rating (out of 100), authors, artists and genres, with the link and the credit to MangaBaka, and the links to MyAnimeList and AniList.

  Without metadata only the first block is there, and the admins get "Match".
- **Next to the title:** "2 new, 1 skipped", each number only when it is not 0, and "Next: 16 Mar 2027", with the component of the shelves of the books. The list of the volumes opens on hover, when the button gets the focus of the keyboard, and on a tap. It has one group for the new volumes and one for the skipped ones, with their dates, and a link to the series on MangaBaka when its volumes were looked for (§8).
- **The volumes and the chapters**, in their order, as covers or as a list. The choice is kept in this browser (`manga.partsView` in localStorage). On a phone the switch has only its icons.
  - **Covers** (`PartCard`): the page reached or the number of pages. The name of the sub-folder is under it, since the numbers can start again in each one. When two parts of the same folder have the same label (`S1 Ep. 1`, `S2 Ep. 1`), the name of the file is there too, with its extension.
  - **List** (`PartList`): name and file, pages, release date when some part has one, size, when it was added, and what was read. It loads no cover of the parts. The rows out of the window are not drawn (`content-visibility`). On a narrow window the columns go below the name.
- **The menu of a part** marks it as read or as unread. For a volume that has one it also shows the description, with the release date and the ISBN.
- **What cannot be read** says why, and does not open. For a RAR the admins have "Convert to CBZ", which goes on in the background (§6.5).
- **Missing on the disk:** the part stays, with the bin and the red. The admins have "Relink", which lists the parts that are there, the ones with the same number first, and "Delete". When the folder of the whole series is gone, the page says it at the top, with the same two actions.
- **"1 doubled"** (admins) says how many chapters or volumes are there in more than one file: the files of the same folder with the same name, but for the format and what is in brackets at the end (`Chapter 12.cbz`, `Chapter 12 [Group].cbz` and the folder `Chapter 12`; `[Season 2]`, with a digit, is another name). A click shows only these files, to delete the ones that are too many, and another click shows every part again. It is only a notice (`doublesOf`): each file still counts, and is read, on its own. What is missing or left out of the count is not looked at.
- **"3 ignored"** (admins) opens the list of what is ignored in the series, with "Restore".
- **"Leave out of the count"** (admins) is for what is not a chapter but stays, such as the notes of the author. The part is in the list and in the reading as before, with "not counted" under it. It is in no total, neither of the parts nor of the ones that were read, so a series is read without it. "Count again" is in the same place. The line above the parts says how many there are.
- **On a phone** that line has the numbers with their icons only: missing, doubled, not counted, ignored.
- **"Select"** (every user) selects several parts in both views, to mark them as read or as unread. Both clear the place saved. The admins also have kind, convert, refresh, the count, ignore and delete. While they select, "Select the missing" selects what is gone from the disk, to delete it together. "Select the notices" selects the parts with a decimal number and 5 pages or less, but the ones left out of the count: they are often only the notice of a delay. Some are true extras, so it only selects them.
- **"Edit"** (admins) of the series: title, original URL, translation group (a free text, which suggests the groups that other series have), cover, reading mode, direction, what a file named with a number only is, and the metadata. Of a part: kind, number, place, cover, and for a volume description and release date.
  - **The locks** (`LockableItem`): a field that is changed gets its lock (§7). A click on the lock takes it off, or puts it. Only what the user changed is saved. The rest stays as the server has it, because a refresh can run while the drawer is open.
  - **The cover** (`CoverPicker`) is one of MangaBaka, an uploaded image, or the automatic one (§5). A choice is saved at once, not with "Save".
- **The menu of the series** (admins): "Match" (a search on MangaBaka, or the address of a series pasted there), "Refresh metadata", "Ignore" and "Delete".

**What the two pages share** is in `components/shared/`. `useItemActions` asks the confirmation of each action, but not of "Leave out of the count" and "Count again", which are saved at once. For several items the question has the first five names (`NameList` of the CoreBundle). When another part of the series has the same label, the name has the file too (`withFullNames()`), so that it says which one of two doubled chapters goes.

- **"Delete"** says how many parts go, how large they are and how many users have a progress there. "Also delete the files from the disk" is not checked at first. Without it the parts get a line in the `.mangaignore`. The checkbox is not there when everything is already gone from the disk. For a series it says that the whole folder goes, and how many files in it the site does not list.
- **"Ignore"** also writes the `.mangaignore`, but the progress stays.
- **"Refresh"** keeps the locked fields, except with "Replace the locked fields too".

### 6.4 The reader

**How the pages show** (`useReaderSettings`). Every choice is kept in localStorage, for this browser.

| Setting | Choices | For |
| :--- | :--- | :--- |
| Pages | "Single" and "Double" (`PagedView`), "Long strip" (`VerticalView`) | The strip or the pages: this series (`manga.display.<id>`). One page or two: all of them (`manga.twoPages`) |
| Shift the pairs by one page | On or off, for two pages side by side | This volume or chapter (`manga.shifted.<id>`) |
| Direction | Left to right, right to left | This series (`manga.direction.<id>`) |
| Width | The most the strip is wide, 800 px at first | All (`manga.verticalWidth`) |
| Image fit | What a page is never larger than, see below | All (`manga.fit.*`) |
| Progress bar, on a desktop | "Normal", "Lightbar", "Hidden"; at the bottom, on the left or on the right | All (`manga.bar.*`) |

- **Without a choice** the strip and the direction are the ones of the series, else of the library, else the automatic ones (§5): the server says which. A link goes back to it. A choice that is the same as the automatic one is not kept.
- **Two pages side by side** need a window wider than tall, with 1000 px or more for them. The cover stays alone, and so does a page wider than tall.
- **The shift** puts the first page with the second one, and so every pair after them, up to the next wide page. It is for a volume with one more page at its start, whose double drawings are cut in two.
- **In the strip** the direction is only the one of the progress bar and of the buttons for the parts.

**Image fit** (`fitSpread`). A page has the size of its image, and is never made larger. What can make it smaller:

- **No limit, Fit height, Fit width, Fit both** (at first): what of the window the page, or the two of a pair together, stays within. The other way it is scrolled.
- **Max width, Max height** (off at first): the pixels of each page, from 200 to 2000.

A page higher than the window is scrolled first, and turned at its end. On a phone a page wider than the window is moved with the finger, so a swipe does not turn it: a tap on a side does.

**Turning the pages**

| | Pages | Long strip |
| :--- | :--- | :--- |
| Left and right arrows | The page on that side | Almost a screen back or on |
| Up and down arrows | Previous or next page; scroll a page higher than the window | Scroll |
| Space, PageDown (Shift+Space, PageUp) | The next page, or a screen of a page higher than the window | Almost a screen |
| Home, End | First or last page | Start or end |
| Mouse wheel | A page for each notch | Scrolls |
| Tap or click on the left or right 30 % | The page on that side | Shows and hides the bars; nothing on a desktop |
| Tap or click in the middle | Shows and hides the bars, or the panel | The same |
| Double tap or double click in the middle | Full screen, and back | The same |
| Swipe | The pages follow the finger | Scrolls |
| Two fingers | The zoom of the browser. A finger then moves around the page, and turns nothing | The same |

A tap in the middle has its effect at once. The second one of a double tap shows or hides the bars again, so they end as they were (`utils/taps.js`).

**On a phone** (a window less than 576 px wide, or a device used with the fingers, such as a tablet) there are two bars over the pages (`ReaderBars`). The pages have the whole window, so showing the bars moves nothing. They show when a part opens, until the first turn.

- At the top: full screen (it goes on in the next part), the name of the part and of its series, the list of the parts (`PartSelect`, the same as on a desktop, without the search), settings.
- At the bottom: the previous part, "12 / 153" and the next part. A tap on "12 / 153" opens a field to type a page. From right to left the two buttons are mirrored: the next part is on the left.
- On top of the bar at the bottom: the progress (`ThinBlocks`), a line 2 px high with one block for each page, without numbers. It stays at the bottom of the screen when the bars hide, and a tap goes through it.
- There is no arrow back to the series: a tap on the two names at the top leads there, and so does the button at the end of the part. The back button of the browser leads to the page the reader was opened from.

**On a desktop** there is a panel on the right (`ReaderPanel`), with the page and the part to go to and the settings. The full screen is a round button at the top right of the pages, which shows with the panel.

- Not pinned, it is over the pages. It shows when a part opens and with a click in the middle, and hides when the user turns a page or scrolls.
- Pinned (`manga.panelPinned` in localStorage), it stays, and the pages have the rest of the window. "Close" also takes the pin away.
- The list of the parts comes from the series, the first time the panel (or the bar of a phone) is shown, and is asked again when the selector is opened after an error. It leaves out the ones that cannot be read. Parts with the same label have their folder next to it, or their name when they are in the same folder.
- A click on a field of the panel does not leave the focus there, nor does Escape in a selector: the arrows and the space bar go on turning the pages. A field reached with the Tab key keeps it.

**The progress bar** of a desktop (`PageBlocks`) is a line of blocks, one for each page, or for the two side by side. At the bottom it follows the direction, on a side it goes from the top down. With the pointer 72 px or less from its side of the pages, it shows the page of the block next to it. A click on the bar goes there.

| Style | How it shows |
| :--- | :--- |
| Normal | A thin line, filled up to the page on the screen, which is brighter. With the pointer near it grows, with the page on the screen and the number of pages at its ends |
| Lightbar | A thinner line over a shadow, filled up to the same page, that does not grow. A light with the numbers of the pages goes up from the block of the page on the screen, and from the one next to the pointer |
| Hidden | Nothing, until the pointer is near: then it is the normal one, grown. "Show the page number" leaves "12 / 153" there meanwhile |

The pointer is followed on the whole area of the pages (`isNearBar`), and not with `:hover`: a click above the bar still turns the page.

**"Back to the start"** is a round button at the bottom right, higher when the progress bar is below it. It shows with the bars or the panel, and not at the start.

**After the last page** (`PartEnd`) there are buttons for the next part, the previous one and the series, one below the other. The one without a part to go to is disabled. On a phone the first two are side by side, with the same icons and in the same places as in the bar at the bottom. Another turn opens the next part too, except with the wheel and in the vertical mode. The parts replace each other in the history of the browser, so its back button leads to the page the reader was opened from.

**Images** (`usePageLoader`). The page shown loads first, then the next 3 or 4, two at a time, and the ones just behind stay. The others lose their image, also while it is loading: a volume can be 250 MB. A page that cannot be loaded says so in its place, with "Try again". A phone (a screen less than 600 px wide) asks for the smaller pages (§5), also when they are zoomed.

**The next part** (`useNextPart`) is asked for in the last 5 pages, or in the last fifth of a short part, once the images of this one have loaded. Its first 3 images follow, one at a time, from the page where it will open: the reader asks for the same URLs, so they come from the cache of the browser. For 5 minutes the answer opens the part without waiting. The server is asked again at the same time, and nothing is saved before it answers: when a place was saved meanwhile, on another device for example, the part goes there, else it stays where the user has read to. When the server does not answer, the part stays open and the reader asks again after 3, 6 and 12 seconds. After the last error the place is saved all the same. Only a `404` closes the part.

**No jumps** in the vertical mode: every page has its place before its image, from the size the server gives. When a size was not known, or the window or the panel changes the width, what is at the top of the window stays there (`overflow-anchor` is off: Safari has none). Each page goes one pixel under the next one, because on a screen with a fractional pixel ratio a line of the background showed between the two.

**The place** (`useSavedProgress`) is saved 800 ms after the last change, and at once when the part or the page is left (a request with `keepalive`). In the vertical mode it is the page at the top of the window, with how much of it is above the window; the page shown in the bar or the panel is the one in the middle. At the start of a part it is the one at the top, and the line goes down to the middle in the first half window (`utils/shownPage.js`): else low pages at the start could never be the one shown. A part is finished once its last page was shown; in the vertical mode, its end. A part that was left at its end opens again from its start. A finished part that the user reads again opens at the place saved.

### 6.5 Live updates

The server tells the pages what changes, with private Mercure updates. The connection and the cookie are the ones of the whole site ([guide](../CoreBundle/src/Service/Mercure/README.md)).

| Topic | For | Updates |
| :--- | :--- | :--- |
| `https://manga.valdi.ovh/changes` (`MangaTopics`) | `ROLE_USER_MANGA` | `{type: "covers", series: [ids]}`: these series have covers that were not there |
| `https://manga.valdi.ovh/operations` (`ActivitySite`) | `ROLE_ADMIN_MANGA` | `{type: "activity", activity}`: how far an operation of the worker is |

A page opens one connection for both (`MangaLive`, around the layouts). The reader opens none.

**The covers** (`LivePublisher`) are told every 3 seconds while they are made. A page loads its list again only when it is waiting for a cover of one of those series (`useNewCovers`). When the connection opens, also the first time, a page that waits for a cover loads its list again too. A hub that is down never fails an operation: the error is logged.

**The operations** are in the panel that the admins have in the header, with their errors and what is left to correct. It is shared with the other sites: see its [guide](../CoreBundle/src/Service/Activity/README.md). The ones of the manga extend `MangaOperationProgress`:

| Operation | Key | At its end |
| :--- | :--- | :--- |
| Scan (`ScanProgress`) | `manga.scan.<library>` | How many series it read, how many parts it added, updated or found missing; the files that cannot be read |
| Refresh metadata (`MetadataRefreshProgress`) | `manga.metadata.<library>` | How many series or parts are done; the errors, and the series without a match, with a link to each |
| Conversion to CBZ (`ConversionProgress`) | `manga.conversion.<library>` | How many files; the errors |
| Covers (`CoverProgress`) | `manga.covers` | How many were made, for every library; the ones that cannot be made |
| New volumes (`ReleaseCheckProgress`) | `manga.releases` | How many series were checked, for every library; the ones without a match and the ones MangaBaka gave an error for, with a link to each |

The panel also has the files that the file manager copies, or moves to another disk ([guide](../CoreBundle/src/Model/FileManager/README.md#copy-and-move)), and the archives that it extracts ([guide](../CoreBundle/src/Model/FileManager/README.md#extract-an-archive)), with the key `manga.files.<id>`, one for each paste and for each archive.

The states of the operations in the table are in `manga.scan.cache`. They are also what refuses a second conversion, or a "Delete" during a scan (§3).

To add another update, add a method to `LivePublisher` with its `type`, on the topic of who may read it in the API, and listen with `useLive()`.

## 7. Metadata

A series has a description, authors, artists, genres, a status, a year, a type, a content rating, whether it is licensed in English, and the number of its chapters and volumes. A volume has a description, a release date and an ISBN. They come from [MangaBaka](https://mangabaka.org), and an admin can change most of them (not the type, the content rating, the licence and the numbers).

**The source** (`MangaBakaClient`), its limits and its credit are in CoreBundle: see the [guide](../CoreBundle/src/Service/Metadata/README.md). MangaBaka has nothing on the single chapters.

**The match** is the id of the series on MangaBaka (`mangabaka_id`).

- **Automatic** (`MetadataMatcher`, [rule](../CoreBundle/src/Service/Metadata/README.md#2-the-row-of-a-series)): only when it is certain, by the title of the series or the name of its folder, among the results of the type the library holds: a manga and a manhwa often have the same title. Novels are left out: the same title is often both a manhwa and the novel it comes from. A series is looked for once, after the scan that finds it (`MetadataRefreshStarter::startNew()`), again when an admin refreshes it, and again when what the library holds changes. That change leaves the matches already there as they are.
- **By hand:** an admin searches, or gives the address of the series on MangaBaka. The automatic match never changes a match that an admin set or removed.
- **When it changes**, what came from the old one goes: the releases, the fields that are not locked, and the covers of MangaBaka, also the chosen ones. The locked fields and the uploaded covers stay.
- **A series that MangaBaka merged into another one** follows it, and keeps its locks and its covers.

**The locks.** A locked field is never changed by a refresh, unless the admin also asks to replace the locked fields, which unlocks them. Changing a field in the page locks it.

- The locks of `kind` and `number` are in `manga_part`. The other ones, also the one of the title, are in the tables of the metadata.
- The title follows MangaBaka only when no admin wrote it ([rule](../CoreBundle/src/Service/Metadata/README.md#2-the-row-of-a-series)).

**The refresh** (`MetadataRefresher`) is `php bin/console manga:metadata:refresh <library>`, on the `operations_async` worker. It does what the site and the scan have queued: the command alone does nothing.

| Refresh of | What it reads |
| :--- | :--- |
| A library, a series | From MangaBaka: the series, and its volumes by their number. The files are not opened |
| A volume | Its file (pages, kind and number from its name), then MangaBaka |
| A chapter | Its file |

- **Time:** a series takes 2 to 5 seconds. A run stops after a minute and queues the next one, so the other tasks of the worker do not wait. What is left to do is in the cache (`MetadataRefreshProgress`).
- **An error on one series** keeps what it had and does not stop the others. A cover that cannot be downloaded is an error too, and the rest is saved.
- **An edit during a refresh** counts. MangaBaka and the files take seconds, so the rows are read again from the database right before they change (`SeriesMetadataRepository::reload()`). When an admin changed the match or deleted the series meanwhile, nothing is saved for it.
- **When MangaBaka cannot be reached**, or still answers `429` after the retries, the refresh fails and asks nothing more. The new series are looked for again after the next scan.
- **The releases** (§8) are read with the volumes, from the same answer.

## 8. New and upcoming volumes

A series tells which volumes came out in English after the last one it has, which ones it skipped, and which ones are to come, as the shelves of [`BooksBundle`](../BooksBundle/README.md) do. It works for the series that have numbered volumes. The new and the upcoming ones need a match (§7) too. A series that has only chapters is left out.

**The source** is MangaBaka (§7). The credit is the link to the series on its page.

- **The series** is its match. Without it the check asks nothing, and lists the series in `unlinked`.
- **The volumes** (`/v1/series/{id}/works`, 50 rows a page) are the ones of the standard edition in English. The paper and the digital volume are two rows: the first date counts. A volume without a date is left out. Most series need two requests.

**The check** (`ReleaseChecker`) is `php bin/console manga:releases:check`, for the series of every library, on the `operations_async` worker:

- **every night** at 05:30, after the scan;
- **by hand** with "Check new volumes" (admins).

The series read longest ago come first, so a check that stops halfway leaves the others for the next one. 100 series take about 4 minutes, and the other tasks of the worker wait.

Its state is in the cache for one day (`ReleaseCheckProgress`).

- **The old data stay** when MangaBaka gives an error, when its answer has another shape (the endpoint of the volumes is in beta), and when a series that had volumes has none any more. The series is then in `errors`, and the next night tries again.
- **When MangaBaka cannot be reached**, or still answers `429`, the check fails and asks nothing more.

**What is new** (`NewVolumeFinder`) is worked out at each request from the releases and the volumes of the series, so a scan that finds a volume updates it at once, and an upcoming volume becomes a new one on its date without a check. New are the volumes after the **highest** one that is on the disk, until today. The ones with a date after today are upcoming.

**Skipped** are the volumes between the lowest and the highest one of the series, that came out and that the library never had. The word is not "missing", which is a part whose file is gone.

- When MangaBaka has releases for the series, a skipped volume is one of them. Without any, every whole number in between counts, and the volume has no date.
- A volume whose file is gone and one that is ignored (§2) were not skipped. Skipped volumes are before the highest one on the disk: the ones after it are new.
- None is reported when it is not sure which volumes the files are: when the series also has chapters that count, because they can be the ones of that volume; when a volume has no number, or one from 1000 on, which is a year or a date; and when the name of a file says that it holds several volumes (`v01-03`, or `Title 01-03` where a plain number is a volume; for a folder of pages, also the name of the folder above).
- Chapters are never reported: MangaBaka knows only how many there are.

**How late it can be.** A volume that MangaBaka knew before its date is new on that day. One that MangaBaka adds later, or with a changed date, can take up to 7 days more: its CDN keeps an answer that long (`cdn-cache-control: max-age=604800`, read on 2026-12-27), and "Check new volumes" gets the same answer.

**How complete it is.** The volumes of the large publishers were all there when it was checked on 2026-12-26 (Frieren, Solo Leveling, One Piece). Some publishers are not: the titles of Square Enix stop at volume 10, and the ones of Dark Horse and most webtoons have no volume. Nothing in the answer says so. For this reason the page of a series always shows the last volume MangaBaka knows, with its date and the day it was read, and says "No data on the volumes in English" when there is none, never that the series is up to date.

## 9. Limits

- **Formats:** `.rar`, `.7z` and `.pdf` are not read, and the scan says nothing of them. A `.cbr` that is a RAR archive must be converted first (§2).
- **Strips cut to the shape of a page:** some manhwa have their strips cut into images of a normal shape. The automatic mode takes them for pages: an admin sets the series, or the library, to `strip`.
- **A series that is renamed or moved** is a new series until an admin relinks the old one to it (§2).
- **Seasons in the names** are read from `S2`, `Season 2` and `Stagione 2`. With other words (`Part 2`, `2nd Season`) the numbers of the same folder are mixed: an admin gives the parts a place, or puts each season in its folder.
- **An image next to other parts** is ignored, also when there are many (`Chapter 5/1.jpg` when `Chapter 5/Extra/1.jpg` exists).
- **A `.zip` that is not a part** is opened at every scan, because nothing remembers it.
- **A library whose last folder was deleted by hand** looks like a disk that is not mounted: its missing series cannot be deleted one by one, only with the library.
- **A series whose parts are all ignored before its first scan** has no row, so no page lists them. The `.mangaignore` can still be changed on the disk.
- **Two old formats of the same part** ("Chapter 1" and "Chapter 1.zip" both gone, "Chapter 1.cbz" new) join the new one in two scans.
- **Two files that can be the new format** of the same part: none is chosen, and the old part is missing. An admin relinks it.
- **Stored covers and the database:** the covers that were uploaded are files in `var/share`. A database restored without that folder shows a missing image for them.
- **The place in a part** is per user, but it is read only when the part opens: two devices open on the same part do not follow each other.
- **Two pages side by side** start from the second page. In a volume with one more page before the first pair (a colour page) the user shifts them, and in each browser again.
- **Very long strips:** ImageMagick refuses an image higher than the limit of its `policy.xml` (`identify -list resource`, `32KP` on the development machine). Such a first page has no cover. The reader shows it: the browser gets the original image.

## 10. Tests

`tests/MangaBundle` works on real archives and folders made in a temporary folder (`MangaFixture`), with the tables in memory (`MangaDatabaseTrait`). `MetadataTestTrait` adds the tables of the metadata, the answers of MangaBaka and a folder for the covers.

| Test | Covers |
| :--- | :--- |
| `Model/PartNameTest` | The kind and the number for each way to write a name, the names of files with several volumes |
| `Model/NaturalOrderTest`, `PartOrderTest`, `ReadingModeTest` | The natural order, the order of the parts with the seasons, the fixed places and the missing ones, the automatic mode and direction |
| `Model/Pages/*` | The pages of an archive and of a folder: what is left out, entries that point outside, links, passwords, broken files; the page of a phone |
| `Model/Ignore/IgnoreFileTest`, `Service/Ignore/IgnoreEditorTest` | The rules of a `.mangaignore`, the names the site writes with their special characters, the exception to a rule of the user, what cannot be restored, paths that lead outside, a folder that cannot be written |
| `Service/MangaScannerTest` | The scan: what is a series and a part, unchanged files not opened again, new, missing and found again, errors, corrections kept, a disk that is not mounted, the other libraries left alone, a library deleted during its scan |
| `Service/MangaScannerIgnoreTest` | A file in each folder, an empty one, images next to ignored parts, the rows of what is ignored and when they go, a disk that is only partly there, the lists of what is ignored |
| `Service/Items/ItemsTest` | "Ignore", "Restore" and "Delete" on a real folder: a missing part whose path holds something else, what changed since the scan, other files that stay, links that are not followed, files that cannot be deleted, the folders left empty, two users, a scan that runs, a disk that is not mounted |
| `Service/Relink/FormatChangeTest`, `SeriesRelinkerTest` | A part that changes format in every direction, both formats for a while, what is not guessed, a part and a series relinked by hand, the metadata and the covers of both rows, two users |
| `Service/Relink/RelinkOrderTest` | The same with the real unit of work of Doctrine, on tables in memory with the unique keys (`tests/CoreBundle/Doctrine/MemoryDriver`): the order in which it writes and deletes |
| `Service/Convert/*` | The conversion with a script in the place of `unrar`, and with the real one where it is installed: order, no compression, pages compared, what would be lost, modes that forbid to read, links, every error, no file written over, one part for each message |
| `Service/Live/*` | The update of the covers and its topic, who gets it, a hub that fails |
| `Service/OperationsInThePanelTest` | What the panel says of each operation: its library, its link, its result, its details. A library deleted while it runs |
| `Service/CoverWarmupTest` | Which covers it makes, how far it says it is, what it tells the pages, one that cannot be made, a part deleted meanwhile, a long run that goes on in another one, a scan meanwhile |
| `Service/PageSizeReaderTest`, `SeriesViewTest` | The sizes and their time limit; where a user goes on reading, what is missing, and the releases, the new and the skipped volumes of a series |
| `Service/DashboardTest`, `Repository/DashboardQueriesTest` | The rows of the home page: the same place as the page of the series, two users who do not see each other's progress, what was added together, the number of queries; the queries compile |
| `Entity/LockedFieldsTest`, `Service/MetadataViewTest` | The locks of a part; what the pages get, and what an admin writes |
| `Service/MetadataUpdaterTest` | What MangaBaka changes and what the locks keep, a match that changes or goes, a merged series, errors that change nothing, an edit saved while MangaBaka answers |
| `Service/PartMetadataRefresherTest`, `MetadataRefresherTest` | The parts read again from their files; a refresh from the button to its end, in several runs, errors, a site that cannot be reached, the command |
| `Service/CoverManagerTest`, `CoverStoreTest`, `MangaCoverLoaderTest` | The covers chosen, uploaded and automatic, their files and what removes them, their shape |
| `Service/Release/*` | What is new, what was skipped and what is to come, a check from the queue to its end |
| `Controller/MangaRoutesTest` | Over HTTP: every route refused without the role, the routes of the admins refused to a user, the image of a page with its type and cache headers, what is not served, a library whose folder is not there |
| `Controller/LibraryRoutesTest` | Every route of a series or a part below its library: the ones of another library, and the ignored ones, are not found; every controller below a library resolves it |
| `Controller/ApiLibrariesControllerTest`, `Service/LibraryManagerTest` | The libraries for a user and for an admin, `MANGA_LIBRARY_ROOTS`, each refusal with its message, the scan of a new library, the library of a series and of a part; a library deleted with its covers, never the covers of the others, and not while it is scanned |
| `Controller/ApiSeriesControllerTest` | The title that is locked, the original URL, the translation group, `plain_number` of a series and of a library, several series together, each user marks their own |
| `Controller/ApiPartsControllerTest`, `ApiScanControllerTest` | What the reader gets, the progress, the parts of another library not marked, the corrections and their locks; one scan of each library queued at a time |
| `Controller/ApiDashboardControllerTest` | Over HTTP: the row of the user who is logged in |
| `Controller/MetadataRoutesTest`, `Repository/MetadataRepositoriesTest` | Over HTTP: the roles, the bodies that are refused, the errors of MangaBaka, the uploads; the queries compile |
| `Controller/ApiReleasesControllerTest`, `Command/MangaReleasesCheckCommandTest` | The volumes to come, one check queued at a time; the output, the exit code and the schedule of the command |
| `Command/MangaScanCommandTest`, `Repository/MangaRepositoriesTest` | The output and the exit code of the command, a library that cannot be reached, one library only, its schedule; the queries compile |

`tests/MangaBundle/assets` has the tests of the JavaScript helpers (`npm test`). The components have none.

The file manager is covered by the shared tests of the CoreBundle and of `tests/BooksBundle/Controller/ApiFilesControllerTest`. What is common to the sites in the metadata has its tests in `tests/CoreBundle` ([list](../CoreBundle/src/Service/Metadata/README.md#5-tests)).
