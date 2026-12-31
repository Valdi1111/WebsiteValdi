# File Manager — Backend Guide

`FileManagerTrait` (`src/CoreBundle/src/Controller/`) gives a controller the routes of a file manager on one folder of the server, its **root**. The React side is the shared `FileManager` (`assets/components/file-manager/FileManager.jsx`) and, for the folder pickers of the forms, `FileManagerTreeSelect`.

| Controller | Routes | Root | Read | Write |
| :--- | :--- | :--- | :--- | :--- |
| `BooksBundle` `ApiFilesController` | `/api/libraries/{library}/files/*` | `Library::$basePath` | `ROLE_USER_BOOKS` | `ROLE_ADMIN_BOOKS` |
| `AnimeBundle` `ApiFilesController` | `/api/files/*` | `ANIME_BASE_FOLDER` | `ROLE_USER_ANIME` | `ROLE_ADMIN_ANIME` |
| `AnimeBundle` `ApiFilmFilesController` | `/api/film-files/*` | `ANIME_FILM_FOLDER` | `ROLE_USER_ANIME` | `ROLE_ADMIN_ANIME` |
| `MangaBundle` `ApiFilesController` | `/api/libraries/{library}/files/*` | `Library::$basePath` | `ROLE_USER_MANGA` | `ROLE_ADMIN_MANGA` |
| `VideosBundle` `ApiFilesController` | `/api/files/*` | `VIDEOS_BASE_FOLDER` | `ROLE_USER_VIDEOS` | `ROLE_ADMIN_VIDEOS` |

A controller that uses the trait implements these methods:

| Method | Content |
| :--- | :--- |
| `getBaseFolder()` | The root |
| `getFileManagerWriteRole()` | Who may write. It has no default, so that a new file manager has to choose (`null`: everyone who can open it) |
| `getFileManagerKey()` | The name of the root in the database (see [What each user opened](#what-each-user-opened) and [Tags](#tags)) |
| `getFileManagerSite()`, `getFileManagerAddress()` | The site whose panel shows what the worker copies and extracts, and the page of the file manager (see [Copy and move](#copy-and-move)) |
| `getFileManagerLibrary()` | The library it is of, for the panel. `null` by default |

## Routes

| Method | Path | Parameters | Purpose |
| :--- | :--- | :--- | :--- |
| `GET` | `/folders` | `id`, `depth` (`-1`: the whole tree), `ignoreLastLevelLeaves` | Folder tree: `id`, `key`, `title`, `date`, `type`, `children`, `isLeaf` |
| `GET` | `/files` | `id`, `search` | Folders, then files, of one folder, each with the ids of its [tags](#tags). With `search`, only its files whose name contains that text: plain text, whatever its case |
| `GET` | `/search` | `id`, `q`, `tags` (ids, `3,7`) | The files and folders below the folder `id` that match the words of `q`, have all the `tags`, or both: `{entries, total, truncated, incomplete, missing}` (see [Search](#search)) |
| `GET` | `/info` | `id` | Free and total space of the disk of a folder (the root without `id`), features |
| `GET` | `/meta` | `id` | Metadata of an image, video or audio file (`FileMetadataReader`) |
| `GET` | `/direct`, `/preview` | `id`, `download` (`/direct`) | The file itself (`Range` requests, `X-Accel-Redirect` behind Caddy) |
| `GET` | `/thumbnail` | `id`, `v` (size and time of the file, only to have a new address when it changes) | The thumbnail of an image or a video as WebP, a `404` without a body when it has none, a `503` with a `Retry-After` while the server makes others (see [Grid](#as-a-list-or-as-a-grid)) |
| `GET` | `/text` | `id` | The content of a text file |
| `GET` | `/icons/…` | | The icons of the file types |
| `GET` | `/position` | `id` | Where the user left a video or an audio: `{position, duration}` in seconds, both `null` when it was never played |
| `GET` | `/positions` | `id` | The same for the files right inside the folder `id`: `[{id, position, duration}]`, without the ones never played |
| `POST` | `/position` | `id`, `position`, `duration` | Save it |
| `GET` | `/recent` | | The files the user opened or played last, the newest first, at most 50: the entries of `/files` with `position`, `duration` and `opened_at` |
| `POST` | `/recent` | `id` | The user opened the file `id` |
| `POST` | `/recent/remove`, `/recent/clear` | `id` (`/recent/remove`) | Forget one file, or all of them, with their positions |
| `GET` | `/tags` | | All the tags by name: `[{id, name, color, count}]` (see [Tags](#tags)) |
| `POST` | `/tags/change` | `files` (their paths), `add` (names), `remove` (ids) | Change the tags of files and folders: `{tags, files: [{key, tags}]}`, with all the tags and the ones that each file has now |
| `POST` | `/tags/edit`, `/tags/delete` | `tag` (its id), `name` and `color` (`/tags/edit`) | Change or delete a tag. The answer is the one of `/tags` |
| `POST` | `/text` | `id`, `content` | Write a text file |
| `POST` | `/make-folder`, `/make-file` | `id`, `name` | Create a folder or an empty file in the folder `id` |
| `POST` | `/rename-folder`, `/rename-file` | `id`, `name` | Rename in place |
| `POST` | `/paste` | `action` (`copy` or `move`), `files` (their paths), `to` | Copy or move files into the folder `to`: `{moved: [{id, file}], refused: [{id, reason}], queued}` (see [Copy and move](#copy-and-move)) |
| `POST` | `/extract` | `id` | Extract a `.zip` file next to it (see [Extract an archive](#extract-an-archive)). `400` for any other file |
| `POST` | `/delete-folder`, `/delete-file` | `id` | Delete a file, or a folder with its content |
| `POST` | `/upload` | `id` (query), `file`, `original_path` | Upload a file into the folder `id`; `original_path` holds its sub-folders when a whole folder is uploaded. `409` for a name in use, `413` for a request over the limits of PHP (`upload_max_filesize`, `post_max_size`), `400` for a file that did not arrive whole |
| `POST` | `/upload-part` | `id` (query), `file`, `original_path`, `upload`, `offset`, `size` | A part of a large file (see [Uploads](#uploads)): the name of the upload (32 hexadecimal digits, chosen by the page), the place of the part and the size of the whole file |
| `POST` | `/upload-cancel` | `id` (query), `original_path`, `upload` | Remove what arrived of a file uploaded in parts |

Every `POST` first checks the write role (`403`), except the ones of `/position` and `/recent`, which write only the rows of the user who asks. The pages pass `readOnly` to `FileManager` for the other users, which hides those actions; the server checks the role anyway.

## Paths and names

Every path and name sent by the client goes through `FileManagerRoot`, the one place that turns it into a path inside the root. An action never joins a request value to the folder by itself.

- **Paths** (`id`, `to`): relative to the root, in any of the forms the pages use (`/`, empty, `/a/b`, `/a/b/`, `a/b`). They always become `/a/b`, the form of the `key` of the entries in the answers. The `id` is the same for a file, and ends with a slash for a folder (`/a/b/`). `400` for a `.` or `..` segment, a `\` or a NUL byte. Only whole segments count: `I see.. Dragon summoning.epub` is a normal name.
- **Names** (`name`): one segment, not blank, neither `.` nor `..`; `400` otherwise. `original_path` may have sub-folders, under the rules of the paths.
- **Control and invisible characters** (Unicode category C: a tab, a zero-width joiner) are not supported by Flysystem: a file with one in its name is listed, but every route that opens, changes or creates it answers `400`.
- **The root** can be listed and written into, but not renamed, moved, copied or deleted (`400`).

## Links: the open folder in the address

The open folder of a file manager is the one in the address of its page, and is kept nowhere else (`useFolderAddress.js`). The page gives `FileManager` its own address (`address`, for example `/files/series`) and a route that also matches everything below it (`/files/*`); nothing in CoreBundle knows the sites.

| Address | Opens |
| :--- | :--- |
| `/files` | The root |
| `/files/Some%20Show/Stagione%201` | That folder: its path, one segment per folder, percent-encoded |
| `/files/Some%20Show/Stagione%201?file=ep%2001.mkv` | The same folder with that file highlighted, brought into view, and its preview open (a panel on a computer, a drawer on a phone) |
| `/files/Some%20Show?q=time%20loop` | The results of a [search](#search) in the whole file manager; with `&in=folder`, only in that folder. Closing it shows the folder |
| `/files/Some%20Show?tags=3,7` | The files and folders with all these [tags](#tags), as the results of a search. It can have a `q` and an `in` too |
| `/files?path=/old.php/x` | A folder with `.php` in its path. Caddy answers `404` to every address whose path contains `.php` (`docker/caddy/Caddyfile`, `scripts/setup-server.sh`), so this one goes in the search |

- **History**: opening a folder, from anywhere, adds an entry to the browser's history: Back and Forward move between folders, and a reload stays there. The tree unfolds down to the open folder and brings it into view. In a window of less than 992 px the tree is hidden at first, and the first button of the header shows it (below 768 px in a drawer). A link to a deep folder costs one request for its files and one for the tree, at the same time.
- **The space** under the tree is the one of the disk of the open folder (`GET /info`), asked again when another folder is opened.
- **Copy link**: in the menu of a row (files and folders), in the menu of the tree and in the header of the preview, for every user. It copies the absolute address, with a toast; where the page cannot write the clipboard (no HTTPS, or refused) it shows the address to copy. The copied address also encodes what a chat would cut off (`Suzume (2022)` would lose its bracket).
- **A link gives no access**: the login and the role of the site come first, as for any page. After the login the browser goes on to the link.
- **`?file=`** goes away, in place, once another file is chosen or the preview is closed. Another folder has an address of its own; going back shows the file again if it was still open.
- **What is gone**: for a folder that does not exist (`404`), or a path that cannot be one (`400`), the nearest folder above it opens, with a message, and takes its place in the history. For a file that is not there its folder opens, with a message. When the root cannot be reached (`503`) the address stays, and Reload opens it once the disk is back.
- **Renamed or deleted while open**, here or through a folder above: the address follows the new name, or goes to the parent folder, in place. Whatever deletes or renames an entry calls `entryChanged()`, which does this and updates the clipboard and the results of a search.
- The clipboard stays while folders are opened, and ends with the page. A right click in the tree opens the menu of a folder without opening the folder.

`address.js` writes and reads the addresses. It reads the raw path, not the parameters of react-router, which turn a `%2F` written in a name into a `/`.

## As a list or as a grid

The button next to the path changes between the list and a grid of cards with thumbnails. The choice is kept per browser (`files.view` in `localStorage`, `files/useFilesView.js`), the same for every file manager of a site.

- **The same table** (`files/FilesTable.jsx`): in the grid it draws its rows as cards (`files/FilesGrid.jsx`, with `renderRows` of the [standard table](../../../assets/components/standard-table/README.md)) under its own header, which sorts and filters as in the list. Folders first, then files. Clicks, ctrl and shift, "Select" on a phone, double click, the menu, the preview, the file of a link and the bar under the rows are the code of the list. Changing the view keeps the sorting, the filters and the selection.
- **A card** has the thumbnail of an image or a video, or the icon of the others, the name, and the size of a file or the date of a folder. A drawing (`.svg`) is shown by the browser itself. The results of a search have the thumbnails too while the grid is on.
- **Long folders**: menus, checkboxes and thumbnails are only on the cards near the view, the others have their name. A folder of 2,000 photos opens in 2 s with the assets of the development, where the list takes 12 s.
- **Requests** (`files/thumbnailQueue.js`): the page asks for two thumbnails at a time, and forgets the ones that left the view before their turn. While the server is busy with the ones of somebody else (`503` with a `Retry-After`) a refused one keeps its turn for a second, so the server gets two of these requests a second at most. Then it goes behind the others, which the server may have already, and is asked for again as long as it is in view. It asks with `fetch()`, because an `<img>` cannot tell a `503` from a `404`. The browser keeps each one, and also a `404`, by the size and the time of the file: the `<img>` that shows it finds it there.

`Service/FileManager/ThumbnailMaker` makes them, 320 px on the longest side:

- **When**: at the first request, then from the cache pool `core.file_thumbnails.cache` (`var/share`, 90 days), by path, size and modification time. The deploy removes the ones that expired (`cache:pool:prune`).
- **Images**: Imagick, with the orientation of a photo and the first frame of an animation. JPEG, PNG, GIF, WebP, AVIF and TIFF, by the content of the file and not by its name. Nothing can stop Imagick while it reads, so an image over 32 megapixels has no thumbnail (200 for a JPEG, which is reduced while it is read).
- **Videos**: the key frame at a fifth of the length, with `ffprobe` and `ffmpeg`, 15 seconds each at most.
- **Two at a time**, whoever asks (a lock). The other requests answer `503` at once, with a `Retry-After` of a second: one that waited would keep a PHP process busy, and there are few of them for all the sites. The session is closed before the work, as in a search.
- **No thumbnail** (a broken file, a format that is not read, too large, too slow, `ffmpeg` missing): the icon. The failure is remembered for a day, in the cache and in the browser.

## Search

`GET /search` (`Service/FileManager/FileSearcher`) finds files and folders by **name**, for who can read the file manager.

- **What matches**: every word of the text is in the name or in the name of a folder above, in any order, whatever the case and the accents ("citta" finds "Città"). "frieren 03" finds `03.mkv` in the folder "Frieren". At least one word is in the name itself: the name of a series alone finds its folder, not each of its episodes. The folders above are all the ones below the root of the file manager, also when only one folder is searched.
- **Order**: the names that start with the text, then the others with every word, then the ones that need the folders above; among them the ones in fewer folders first, then the natural order ("Loop 2" before "Loop 10").
- **Limits**: 2 to 200 characters (`400` otherwise); at most 200 entries, with `truncated` and the `total` found; at most 5 seconds, then `incomplete`. The folders are read level by level, so an incomplete search has left out the deepest ones. A search the page gave up (a new text, the page left) goes on until its end, since PHP does not notice: at most these 5 seconds, over the same folders in the same order as the next one, which finds them already read.
- **Cost**: the libraries are on hard disks. A folder is read once and its entries are told apart by what the directory itself says, with no `stat` per file; only the entries returned are looked at one by one. The words found in the folders are known on the way down, so a file is compared with the others only. 20,000 files in 2,000 folders take about 0.1 s once the directories are in the memory of the system; the first time it depends on the disk.
- **Links** are shown as in the listings. A linked folder is searched only when its target was not already, and never when it leads back above the folder searched: nothing is found twice, and there are no loops. A folder that cannot be read is skipped.
- **Not found**, as in the listings: the folders of version control systems (`.git`, `.svn`...) and what is neither a file nor a folder (a pipe, a socket). A folder whose name is not UTF-8 is not searched: its path cannot be written in the answer.
- **With tags** (`tags`): only the entries that have all of them, and the text can be left out. The paths come from the database and no folder is read. An entry matches the text by the same rules and has the same order. Each one is looked at on the disk before it is shown, and `missing` is how many are no longer there. The limits are the same.
- **Session**: the request closes the session before it searches. The sessions are locked in the database, so the other requests of the user would wait for it.

In the page (`search/`):

- The field is in the header. It searches 400 ms after the last key, or at once with Enter, which also repeats a search that has ended; a new text stops the request of the one before. The whole search is one entry of the browser's history: Back, Escape and the cross lead to the folder, with its table (sorting, filters, selection, position) and its tree as they were.
- The results (`SearchResults.jsx`) are cards in place of the tree and the table: the name and the folder with the words marked (a click on the folder opens it with the file highlighted), size and date. A click shows a file in the preview when it is open (a phone opens it), a double click opens the file, a folder opens with a click. The menu has the actions of a row, plus "Open folder" and without "Paste". They can be selected and copied, cut or deleted together, like the rows.
- "In this folder" searches only the open folder and what is below it.
- What is renamed, moved or deleted changes in the results without a new search; an entry with a new name stays also when it no longer matches. Going back to the results from a folder asks nothing.
- A link to a search loads only the search; the folder and the tree come when it is closed.
- While the results are shown the table and the tree stay mounted, `inert` and with the context they had (`folderContext` in `FileManager.jsx`), so that they do not render at every change of the results.

## Uploads

Files and folders are uploaded from the "+" of the tree, into the open folder (`add/UploadFileModal.jsx`, `add/UploadFolderModal.jsx`). A file over 32 MB goes in parts of that size, so the limits of PHP (`upload_max_filesize`, 256 MB) are for one part and not for the file. The bar of each file is about the whole file.

- **Two files at a time** (`add/uploadFile.js`), small or large, the others wait for their turn: a file on its way keeps a PHP process of the server busy, and there are few of them for all the sites.
- **In the page**: the parts of a file go one after the other. One that fails (no answer, a `5xx`) is sent again, up to five times in half a minute. A refusal (`4xx`, or `503` for the missing root) ends the upload. An upload that ends this way, is taken off the list or is stopped by closing the window is cancelled on the server too. While something is being uploaded a click beside the window does not close it.
- **On the server** (`PartialUpload`): each part is written at its place in a temporary file, `.fm-uploads/{upload}`. It is on the disk of the folder that the file goes to (the root of the videos holds several), in the highest folder of that disk that the server can write in, so that every part finds it. On one disk that is the root. So the last part only has to move it. A part sent again takes the place of the first try. A part without the ones before it is a `409`.
- **Never over another file**: the name is checked at every part, and again before the move: `409` when something took it meanwhile. Two uploads with the same name that end together take turns (a lock for each name), so the second one gets the `409`.
- **Refused before it starts**, a small file too: a folder the server cannot write in (`409`), and a name over 255 bytes, of the file or of one of its folders (`400`).
- **Free space** is checked before the first part, for the whole file, on the disk of the folder that it goes to: `409`. The page also checks the files chosen together, with the ones still on their way, before any of them starts (`add/useFreeSpaceCheck.js`): when they do not fit none is sent, with a message.
- **Hidden**: `.fm-uploads` does not exist for the file manager, wherever it is (a [copy](#copy-and-move) has one in the folder it goes to, an [archive](#extract-an-archive) uses the one of the uploads): not in the listings, the tree or the search, `404` on every route. The folder goes away with the last upload in it.
- **Abandoned uploads** (the page was closed, the network did not come back) are removed after a day, by the next upload to the same disk. So is what a killed worker left of an archive.
- **Lost answers**: when the answer to the last part does not arrive, the page sends that part again and the file is already in its place. The server answers `200` when the temporary file of this upload is gone, and the file with that name has the size of the upload and ends with that part (`PartialUpload::isFinished()`). A small file is not sent again: the page shows the upload as failed, and the listing, read again at the end, has the file when it arrived.

## Copy and move

"Paste" is one request, `POST /paste`, whatever the number of files. Folders are not copied or moved.

- **At once**: a move to a folder on the same disk is a rename, so the request does it. `moved` has the new entry of each file.
- **On the worker**: every copy, and a move to another disk (the root of the videos holds several), which is a copy and a deletion. They are one operation (`PasteFilesMessage`) on the `files_async` queue, which has a worker of its own. Two pastes wait one behind the other. The page can be closed.
- **Refused**: a file that is not there, a file to move whose name is in use, and a file to rename when its folder or the destination cannot be written are in `refused` with the reason. The others go on. Some things refuse the whole request, before anything is moved: a path that is not accepted, a destination that is not there and, when the worker has something to copy, a destination that cannot be written or has too little free space.
- **Name in use**: a copy gets a number ("file (1).txt"), a move is refused. Nothing is ever replaced. Both are decided when the file takes its name, under the lock that the uploads use too.

**The copy of a file** (`Service/FileManager/FileMover`):

1. All that the request checked is checked again, since hours can have passed: the root (its disk may not be mounted any more), the paths, the links, the free space. The folder it goes to must still be on the disk it was on (`PasteFilesMessage::$disk`): the folder a disk is mounted on is there also without it, and the files would go to the disk of the system.
2. It goes in chunks of 32 MB to a temporary file, `.fm-uploads/{id of the run}` in the folder it goes to, so on its disk.
3. When it is whole it takes its name with a rename. It has the rights of an uploaded file (`0664`).
4. The original of a move is deleted only after that, once the disk has written the copy. One that was saved again meanwhile stays, with an error, and so does the copy. The new file keeps its time, and what each user [opened](#what-each-user-opened) and its [tags](#tags) follow it. When the database does not answer, only that is lost: the file is moved.

A file that changes while it is copied is an error, so a file that is still being written is never moved by half. A copy that fails or is stopped leaves nothing, and the original stays. Only when the folder it goes to is renamed meanwhile an empty `.fm-uploads/{id of the run}` stays in it.

**The panel** of the site ([guide](../../Service/Activity/README.md)) shows the paste to the admins (`PasteProgress`): "Copy 3 files", how many bytes are done, a link to the folder, and the files that could not be copied with the reason. "Stop" stops it before the next chunk: the files already copied or moved stay. A disk that is not there ends the run.

**A worker that is killed** (a server that restarts, a stop that waited for more than 30 minutes): the panel says "Interrupted", and the rest is not copied by itself. The temporary file is deleted a day later, when the queue gives the message again (`redeliver_timeout`).

On dev there is no worker: `php bin/console messenger:consume files_async --limit=1` does a paste.

**In the page**: what was accepted leaves the clipboard. What was refused stays there, with a message that says why. When a paste of the worker ends, whoever started it, the pages of the admins that have one of its folders open load it again (`pages` of its row): the table keeps its place and its selection, and a file that was moved away leaves the preview. The other users see the change the next time they load the folder. In the results of a search only the files that were moved out of the open folder go away. A file of another folder is shown where it was, until the next search.

## Extract an archive

"Extract" is in the menu of a `.zip` file, for who can write (`POST /extract`). Only the extension counts: a `.cbz`, an `.epub` and a `.rar` do not have it. It is an operation (`ExtractArchiveMessage`) on the `files_async` queue, like a paste, and the two wait one behind the other. The request checks only that the file is there. The worker opens the archive.

- **Where**: in a new folder with the name of the archive, next to it. An archive that holds one folder or one file only puts that one there directly, with its own name. The `__MACOSX` folder that a Mac adds is left out.
- **Name in use**: the new folder gets a number, "Saga Vol. 1 (1)", and so does a file, "film (1).mkv". Nothing is replaced or merged. The archive stays.
- **All or nothing**: what is refused, fails or is stopped leaves nothing, and the panel says why.

**The work** (`Service/FileManager/ArchiveExtractor`):

1. The archive says how many files it holds and how large they are. Refused: a file that is not a zip or is damaged, an empty archive, a password, a symbolic link, and a content larger than the free space.
2. The names follow the rules of the [uploads](#uploads) and of the [paths](#paths-and-names). An archive with one that is not accepted is refused before anything is written: a `..` segment, a `\`, a control character, more than 255 bytes. A name that starts with `/` stays inside the new folder, and `./a.txt` is `a.txt`. An archive called `..zip` or `.fm-uploads.zip`, whose new folder could not have its name, is refused too.
3. The files are written in the temporary folder of the uploads, `.fm-uploads/{id of the run}`, in the highest folder of the disk that the server can write in. Their rights are the ones of an uploaded file, and their time is the one of the extraction.
4. No file is written beyond the size that the archive gives for it. A file that is shorter or longer than that, or whose checksum is another, ends the extraction: the archive is damaged. So does a compression that PHP does not read (Deflate64, for example), with its own message. When the disk refuses a file (one of more than 4 GB on FAT32), the panel says that the reason is in the log, and not that the archive is damaged.
5. When every file is whole, one rename puts the folder in its place. So nobody sees half a folder, and neither does a scan of the libraries.

**The names** are the ones that PHP reads. The ones in UTF-8 are right. The archives of old Windows programs have them in an alphabet of DOS, which is read as code page 437: "perché" is right, a capital "È" or a Japanese name comes out with other characters, and the file is extracted all the same. A few Japanese names have a `\` when they are read this way, and are refused.

**What the site knows of the files**: nothing, as after a paste or an upload. The books need "Add books", the manga a scan, and an episode has no download record. In the manga a `.zip` with images is a volume: once it is extracted, the next scan finds the volume twice, until the `.zip` or the folder is deleted.

**The panel** shows "Extract saga.zip" (`ExtractProgress`) with the bytes that are done. The total comes when the worker opens the archive. "Stop" stops it before the next file, or the next 32 MB of a large one. The link opens the folder of the archive, and the new folder once it is there.

**A worker that is killed**: as for a paste, the panel says "Interrupted" and the archive is not extracted by itself. The temporary folder is deleted a day later, when the queue gives the message again, or by an upload to the same disk.

**In the page**: at the end the open folder is loaded again as after a paste. When the link leads to a folder that the tree does not have, the tree is loaded again too, whatever folder is open.

## Several files at once

A paste is one request. For the deletions there is no route for many entries: the page sends one request per entry, so each keeps its own rules, checks and answer. Only who may write sees any of it (`readOnly` hides the checkboxes too).

- **Selection** (`files/FilesTable.jsx`, `useSelection`), in the list and in the grid: checkboxes, ctrl+click and shift+click on a computer, where a plain click still opens the preview; on a phone "Select" in the header of the table shows the checkboxes, and until it is over a tap on a row selects it instead of opening it. The selection survives sorting, filters, the preview and a reload, and ends when another folder is opened. Rows hidden by a filter stay selected: the bar says how many they are.
- **Actions** (`files/useFileActions.jsx`): `remove`, `copy`, `cut` and `paste` work on a list of entries, wherever it comes from. The menu of a row passes its own row (always only that one), the bar under the table the selected rows. `extract` is only in the menu.
  - **Delete** counts files and folders apart in its confirmation, and says that a folder goes with everything inside it. Two requests at a time: the libraries are on a hard disk.
  - **Tags** opens a drawer for all of them (see [Tags](#tags)), folders too, and the selection stays.
  - **Copy and cut** take files only, as `/paste` does. The folders of the selection are left out and named in a message; with folders alone the two actions are disabled.
  - **Paste**: while files are in the clipboard the bar shows them, with "Paste here" for the open folder (also in one that holds only folders, or none). What happens then is in [Copy and move](#copy-and-move). A file deleted while it waits there leaves the clipboard, and one renamed follows its new name, also through their folder: whatever deletes or renames an entry calls `entryChanged()`. A single file that was moved at once is selected.
- **Progress and result** of a deletion: the dialog of `useBulkAction` ([standard table guide](../../../assets/components/standard-table/README.md#selecting-rows-rowselection-bottombar)), with "Stop", the reason of each failure and "Try again". The files that failed stay selected. A missing root (`503`), a missing role or an expired session stop it at once.
- At the end the open folder is loaded again once, and the folder tree when folders were deleted. An action that ends after another folder was opened shows that folder.

## What each user opened

`OpenedFilesTrait`, which is a part of `FileManagerTrait`, remembers the files each user opened and where the videos were left.

- **Table** `filemanager_opened_file` (`Entity/OpenedFile`): user, file manager, path, position and duration in seconds (`null` for a file that was only opened), time of the last change; one row for each user and file. The file manager is the key of its root, `getFileManagerKey()`: `videos`, `anime`, `anime_films`, `books:<library id>`, `manga:<library id>`. A key is unique among all the sites, and one that changes loses its rows. The user is always the one of the request: nobody reads or writes the rows of another.
- **Renamed, moved, deleted**: a file or a folder renamed or moved in the file manager keeps its rows, for every user; a deleted one loses them. A copy starts without one. **A file moved or renamed in any other way loses its position**, since a file is known only by its path: over Samba, by hand on the server, or by the operations of Anime on its library. Its row stays, and serves again if the file comes back to that path.
- A path longer than 700 characters is not remembered (the unique index has no room for more). The rows of a library (of the books or of the manga) deleted from the site stay in the table, unused.

### Where a video was left

A video resumes from where the user left it, on any device. An audio does the same: it is the same code.

- **Saving** (`playback/playback.js`, `trackPlayback()`): every 12 seconds of playback, on pause (the end is a pause too), one second after another point is chosen, and when the player is closed or the page is left or hidden. The request is a `fetch` with `keepalive`, so it goes on when the page closes. Nothing is saved in the first 5 seconds of playback: a video only looked at keeps the position it had. The time a video waits for its data is not playback, so on a slow line these 5 seconds last longer. A failed save says nothing, since the next one is a few seconds away.
- **Cost of a save**: one `INSERT … ON DUPLICATE KEY UPDATE`, without loading an entity, and one look at the file on the disk that is playing it.
- **Resuming** (`playback/useResume.jsx`): a video left halfway shows "Resume from 12:34" at the top of the player (an audio shows it below). The play button of the player starts from the beginning. The offer stays, and nothing is saved, until the user takes it, plays past that point, or plays for a minute without taking it: a video started from the beginning by mistake does not lose its place.
- **Watched**: from 95% of the duration on. It offers nothing and starts from the beginning. Only the page knows this limit: the server keeps the seconds.
- **Marks** in the files table (`playback/PlaybackMark.jsx` of the file manager): a circle filled as far as the video was played, or a check when it was watched, with the words in the tooltip. A phone has no tooltip: a tap on the mark would leave it open over the preview. They come with `/positions` each time a folder with videos or audios is loaded, and change while a video plays without rendering the table again (`usePositions.js`).
- **Where**: the preview of the file manager, and the player page of Anime and Videos (`/videos?id=<path>`, `VideoPlayer.jsx`). A file opened in another tab uses the player of the browser, which saves nothing.

### Recent files

"Recent files" in the header (`recent/RecentFiles.jsx`) opens a drawer with the files the user opened or played last in this file manager, the newest first, at most 50.

- **What counts**: a video or an audio once its position is saved; any other file after 2 seconds in the preview (`useRecentPreview.js`), so that the files only clicked on stay out; every file opened in another tab ("Open file", a double click) or in the code editor. A download does not count.
- **A click** opens the folder with the file highlighted and its preview open, as a link to the file does. A video then offers to resume.
- **What is no longer there** is left out: a file that was moved, renamed or deleted outside the file manager, or one behind a link that now leads outside. The server reads the last 200 rows to find 50 files.
- **Remove** takes one file out of the list, **Clear** all of them, after a confirmation. Both delete the rows, so the videos also lose their position and their mark. The files on the disk do not change.

## Tags

`FileTagsTrait`, which is a part of `FileManagerTrait`, gives tags to files and folders. They are in the database: no file is written, so they work on every kind of file.

- **Shared**: the tags are the same for all the users of a file manager. Everyone who can open it sees them, and only who may write changes them. Each file manager has its own.
- **Tables**: `filemanager_tag` (`Entity/FileTag`) has the file manager, the name and the color, `filemanager_tagged_file` (`Entity/TaggedFile`) one row for each tag of each path. The file manager and the path are written as in [`filemanager_opened_file`](#what-each-user-opened), and both tables follow the files with the same code (`Repository/FilePathsTrait`). `Service/FileManager/FileTags` is what the controllers and `FileMover` use.
- **Names**: up to 50 characters, with single spaces. The database compares them without case and accents, so "Dub" and "dub" are one tag. A tag is made by giving it to a file, and stays when no file has it any more, until it is deleted.
- **Colors** (`Model/FileManager/FileTagColor`): the preset colors of Ant Design. A new tag takes the one with the fewest tags.
- **Folders**: a tag is on the folder itself. The files inside do not have it.
- **Renamed, moved, deleted**: the tags follow a file or a folder that the file manager renames or moves, with everything inside a folder, and go away with a deleted one. A copy starts with the tags of the original.
- **Changed in any other way** (over Samba, by hand on the server, by the operations of Anime on its library): the file loses its tags, since it is known only by its path. The rows stay, and serve again if the file comes back to that path. Until then they are in the `count` of the tag, and the results of a filter say how many entries are no longer there. Nothing deletes them by itself: a disk that is not mounted looks the same.
- A path longer than 700 characters cannot have tags (`409`). The rows of a library that was deleted from the site stay in the tables, unused.

In the page (`tags/`):

- **In the lists** (`EntryTags.jsx`): the first three tags at the end of the name, then "+2". They are chips with the name where the column has room for them (520 px, `FileTags.css`), and dots with the color alone in a narrower one, as on a phone: the rows keep their height, and the name comes first. The grid and the results of a search always have the dots. All the names are in the tooltip.
- **For one file**: the field in the preview, which completes the names and saves each change at once. "Tags" in the menu of a row has the same field in a drawer: on a phone a folder has no preview. Who may only read sees the names in the same places.
- **For several**: "Tags" in the bar of the selection opens a drawer with the tags to add to all of them and the ones to take off, saved together in one request.
- **Filter** (`TagFilter.jsx`): the button next to the search field. The entries with all the tags chosen take the place of the table, as the results of a [search](#search), and the text of the field narrows them. The tags are in the address (`?tags=`) by id, so a link still works when a tag gets another name. On a phone the button is in the row of the search field.
- **Manage tags**, at the end of that list, for who may write: rename, color, delete, and a link to the files of each tag.
- An entry has only the ids. The names and the colors come from `/tags`, loaded with the page, when the list of the filter opens, and when an entry has a tag that the page does not know (`useFileTags.js`).

## Several roots in one site

A controller has one root, and the client never names a root in a request: a site with several folders has one controller (or one route prefix) for each, and each has a page of its own, with its own address and its own entry in the menu.

- Two pages drawn by the same component give the `FileManager` a `key` that changes with the root, so that it is mounted again: folder, selection and clipboard never pass from one root to another. Nothing is moved or copied between roots.
- The server tells the pages which roots exist by key, never by path.

The example is `AnimeBundle`, with its series and its films (`FilesPage.jsx`, see its [guide](../../../../AnimeBundle/README.md#10-file-managers)).

## Symbolic links

- A link is followed only when its real target is inside the real root; the root itself may be a link. For something that does not exist yet, the nearest existing folder is checked.
- A link that leads outside, and a broken one, do not exist for the file manager: left out of the listings, `404` on every route. Nothing can be created through them.
- Deleting a link deletes the link, never its target; so does deleting a folder with links inside.
- In the folder tree, a linked folder that leads back to a folder already gone through is shown without children.

## Missing root

A root folder that does not exist (typically an unmounted disk) answers `503` on every route that uses it, with a message that asks whether the disk is mounted, without the path of the server. It is not a `404`, which speaks of one path: here nothing can work, and the pages stop an action on several files at the first such answer. It is not logged, like every `FileManagerException`: the page shows the reason. The file manager never creates it: a folder made again under the mount point would take the next files. An unmounted disk whose root is the mount point itself cannot be told from an empty folder, except by a [paste](#copy-and-move) that was sent before.

## Errors

`FileManagerException` (`400`, `404`, `409`, `413`, `503`) is a `UserFacingHttpExceptionInterface`: its message reaches the page also in production. `409` means a missing source, a missing destination, a name already in use, whatever uses it (a file, a folder or a link), or an upload or a paste that cannot go on: a folder the server cannot write in, no free space, or the first parts of the upload are gone. A `503` with a `Retry-After` is not about the root: the server makes the thumbnails of others.

## Cost of a listing

A folder is read once per request for `/files`, with two `stat` calls per entry plus a real path only for the links. The entries are sorted by name with a callback, because the Finder's own sort by name resolves the real path of every entry.

## Tests

| Test | Covers |
| :--- | :--- |
| `tests/CoreBundle/Model/FileManager/FileManagerRootTest` | Accepted and refused paths and names, links, a root that is a link, a missing root |
| `tests/CoreBundle/Controller/FileManagerConfinementTest` | Every action of the trait (found by reflection: a new one fails the test until it is described there) through HTTP: refused paths and names, the root, links, with the disk unchanged; listings, folder tree, deletions, uploads that did not arrive, search and thumbnails (also with the session closed), roles |
| `tests/CoreBundle/Controller/FileManagerOpenedFilesTest` | The positions and the recent files through HTTP: of the user who asks and of that file manager only, refused values, the order and the limit of the list, the files that are gone, what a rename, a move and a deletion do to them, the keys of the five file managers, their sites and their pages |
| `tests/CoreBundle/Repository/OpenedFileRepositoryTest` | The queries, compiled without a database |
| `tests/BooksBundle/Controller/ApiFilesControllerTest` | Write roles and missing root for the five controllers |
| `tests/CoreBundle/Service/FileManager/FileSearcherTest` | Which names match, alone and with the folders above, the order, the limits of results and time, links and loops, folders that cannot be read, refused texts |
| `tests/CoreBundle/Controller/FileManagerUploadTest` | Files uploaded in parts: the parts in order, sent again (also the last one, with the file already in its place), missing, out of place; hidden meanwhile; a name taken meanwhile; cancelled and abandoned uploads, also of an archive; free space |
| `tests/CoreBundle/Controller/FileManagerPasteTest` | A paste and an extraction through HTTP and on the worker: what is moved at once, what is queued, what is refused and why, the free space, the row of the panel, "Stop" while it waits. The other disk is simulated: the test answers whether the folder is on the same one |
| `tests/CoreBundle/Controller/FileManagerTagsTest` | The tags through HTTP: made, given, taken off, renamed and deleted, in the listings and in the results, the filter with a text and a folder, the files that are gone, and the tags that follow a rename, a move, a copy and a deletion |
| `tests/CoreBundle/Repository/FileTagRepositoriesTest` | The queries on the tags, as Doctrine reads them |
| `tests/CoreBundle/Service/FileManager/FileMoverTest` | The copy of a file: its chunks, its rights and its time, stopped in the middle, a file that changes, a name that is taken or a folder that is renamed meanwhile, links, an original that cannot be deleted or that changes before it is, a destination on another disk than before (simulated), a database that fails, what a killed worker left. A move between two real disks (`/tmp` and `/dev/shm`, skipped where they are one) |
| `tests/CoreBundle/MessageHandler/FileManager/PasteFilesMessageHandlerTest` | A paste of several files on the worker: its steps in bytes, the errors, "Stop", a disk that goes away, a message that is given again |
| `tests/CoreBundle/Service/FileManager/ArchiveExtractorTest` | An archive that is extracted: where its content goes, the names in use, the rights, the names of old archives, each archive that is refused, with nothing left on the disk, a large file in chunks, "Stop", a folder that is renamed and a disk that goes away meanwhile, what a killed worker left |
| `tests/CoreBundle/MessageHandler/FileManager/ExtractArchiveMessageHandlerTest` | An extraction on the worker: its steps in bytes, why it failed, "Stop", a message that is given again |
| `tests/CoreBundle/assets/fileManager.test.js` (`npm test`) | The folder a link of the panel opens, the address of a search, the clipboard after a paste, the queue of the thumbnails, the tags of the entries |
| `tests/CoreBundle/Service/FileManager/FileMetadataReaderTest` | The metadata of images, videos and audios (with a script in place of `ffprobe`), broken files, `ffprobe` missing or too slow, the answers of `/info` and `/meta` |
| `tests/CoreBundle/Service/FileManager/ThumbnailMakerTest` | Sizes, orientation, animations, hard names, what is not an image, images too large, the frame of a video (with a script in place of `ffmpeg`), one attempt for each file, two at a time |
| `tests/CoreBundle/Controller/FileManagerLinksTest` | The addresses of folders and files on every page of a file manager, with hard names (`?`, `#`, `%2F`, unicode, a name like a file): the page of the site answers, only with its role, and the login leads back to the link |
| `tests/CoreBundle/Controller/FileManagerDirectFileTest` | Files served by Caddy or by PHP, `Range` requests |
| `tests/VideosBundle/Controller/VideosSiteTest` | The videos site as its users have it: pages and API with the roles of the database, a write as a user and as an admin, the panel and its live updates for the admins only, a listing, a video sent whole and in pieces (`Range`) |
