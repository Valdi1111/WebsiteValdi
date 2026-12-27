# File Manager — Backend Guide

`FileManagerTrait` (`src/CoreBundle/src/Controller/`) gives a controller the routes of a file manager on one folder of the server, its **root**. The React side is the shared `FileManager` (`assets/components/file-manager/FileManager.jsx`) and, for the folder pickers of the forms, `FileManagerTreeSelect`.

| Controller | Routes | Root | Read | Write |
| :--- | :--- | :--- | :--- | :--- |
| `BooksBundle` `ApiFilesController` | `/api/libraries/{library}/files/*` | `Library::$basePath` | `ROLE_USER_BOOKS` | `ROLE_ADMIN_BOOKS` |
| `AnimeBundle` `ApiFilesController` | `/api/files/*` | `ANIME_BASE_FOLDER` | `ROLE_USER_ANIME` | `ROLE_ADMIN_ANIME` |
| `AnimeBundle` `ApiFilmFilesController` | `/api/film-files/*` | `ANIME_FILM_FOLDER` | `ROLE_USER_ANIME` | `ROLE_ADMIN_ANIME` |
| `VideosBundle` `ApiFilesController` | `/api/files/*` | `VIDEOS_BASE_FOLDER` | `ROLE_USER_VIDEOS` | `ROLE_ADMIN_VIDEOS` |

A controller that uses the trait implements two methods: `getBaseFolder()` and `getFileManagerWriteRole()`. The second has no default, so that a new file manager has to choose who may write (`null`: everyone who can open it).

## Routes

| Method | Path | Parameters | Purpose |
| :--- | :--- | :--- | :--- |
| `GET` | `/folders` | `id`, `depth` (`-1`: the whole tree), `ignoreLastLevelLeaves` | Folder tree: `id`, `key`, `title`, `date`, `type`, `children`, `isLeaf` |
| `GET` | `/files` | `id`, `search` | Folders, then files, of one folder. With `search`, only its files whose name contains that text: plain text, whatever its case |
| `GET` | `/search` | `id`, `q` | The files and folders below the folder `id` that match the words of `q`: `{entries, total, truncated, incomplete}` (see [Search](#search)) |
| `GET` | `/info` | | Free and total space of the disk, features |
| `GET` | `/meta` | `id` | Metadata of an image, video or audio file (`FileMetadataReader`) |
| `GET` | `/direct`, `/preview` | `id`, `download` (`/direct`) | The file itself (`Range` requests, `X-Accel-Redirect` behind Caddy) |
| `GET` | `/thumbnail` | `id`, `v` (size and time of the file, only to have a new address when it changes) | The thumbnail of an image or a video as WebP, a `404` without a body when it has none (see [Grid](#as-a-list-or-as-a-grid)) |
| `GET` | `/text` | `id` | The content of a text file |
| `GET` | `/icons/…` | | The icons of the file types |
| `POST` | `/text` | `id`, `content` | Write a text file |
| `POST` | `/make-folder`, `/make-file` | `id`, `name` | Create a folder or an empty file in the folder `id` |
| `POST` | `/rename-folder`, `/rename-file` | `id`, `name` | Rename in place |
| `POST` | `/copy`, `/move` | `id`, `to` | Copy or move one file into the folder `to`. A copy whose name is taken gets a number ("file (1).txt"), a move answers `409` |
| `POST` | `/delete-folder`, `/delete-file` | `id` | Delete a file, or a folder with its content |
| `POST` | `/upload` | `id` (query), `file`, `original_path` | Upload a file into the folder `id`; `original_path` holds its sub-folders when a whole folder is uploaded. `409` for a name in use, `413` for a request over the limits of PHP (`upload_max_filesize`, `post_max_size`), `400` for a file that did not arrive whole |
| `POST` | `/upload-part` | `id` (query), `file`, `original_path`, `upload`, `offset`, `size` | A part of a large file (see [Uploads](#uploads)): the name of the upload (32 hexadecimal digits, chosen by the page), the place of the part and the size of the whole file |
| `POST` | `/upload-cancel` | `upload` | Remove what arrived of a file uploaded in parts |

Every `POST` first checks the write role (`403`). The pages pass `readOnly` to `FileManager` for the other users, which hides those actions; the server checks the role anyway.

## Paths and names

Every path and name sent by the client goes through `FileManagerRoot`, the one place that turns it into a path inside the root. An action never joins a request value to the folder by itself.

- **Paths** (`id`, `to`): relative to the root, in any of the forms the pages use (`/`, empty, `/a/b`, `/a/b/`, `a/b`). They always become `/a/b`, the form of the ids in the answers. `400` for a `.` or `..` segment, a `\` or a NUL byte. Only whole segments count: `I see.. Dragon summoning.epub` is a normal name.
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
| `/files?path=/old.php/x` | A folder with `.php` in its path. Caddy answers `404` to every address whose path contains `.php` (`docker/caddy/Caddyfile`, `scripts/setup-server.sh`), so this one goes in the search |

- **History**: opening a folder, from anywhere, adds an entry to the browser's history: Back and Forward move between folders, and a reload stays there. The tree unfolds down to the open folder and brings it into view. A link to a deep folder costs one request for its files and one for the tree, at the same time.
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
- **Requests** (`files/thumbnailQueue.js`): the page asks for three thumbnails at a time, and forgets the ones that left the view before their turn. The browser keeps each one, and also a `404`, by the size and the time of the file.

`Service/FileManager/ThumbnailMaker` makes them, 320 px on the longest side:

- **When**: at the first request, then from the cache pool `core.file_thumbnails.cache` (`var/share`, 90 days), by path, size and modification time. The deploy removes the ones that expired (`cache:pool:prune`).
- **Images**: Imagick, with the orientation of a photo and the first frame of an animation. JPEG, PNG, GIF, WebP, AVIF and TIFF, by the content of the file and not by its name. Nothing can stop Imagick while it reads, so an image over 32 megapixels has no thumbnail (200 for a JPEG, which is reduced while it is read).
- **Videos**: the key frame at a fifth of the length, with `ffprobe` and `ffmpeg`, 15 seconds each at most.
- **Two at a time**, whoever asks (a lock). The other requests wait up to 20 seconds, then answer `503` and the card keeps its icon until the next view. The session is closed before the work, as in a search.
- **No thumbnail** (a broken file, a format that is not read, too large, too slow, `ffmpeg` missing): the icon. The failure is remembered for a day, in the cache and in the browser.

## Search

`GET /search` (`Service/FileManager/FileSearcher`) finds files and folders by **name**, for who can read the file manager.

- **What matches**: every word of the text is in the name or in the name of a folder above, in any order, whatever the case and the accents ("citta" finds "Città"). "frieren 03" finds `03.mkv` in the folder "Frieren". At least one word is in the name itself: the name of a series alone finds its folder, not each of its episodes. The folders above are all the ones below the root of the file manager, also when only one folder is searched.
- **Order**: the names that start with the text, then the others with every word, then the ones that need the folders above; among them the ones in fewer folders first, then the natural order ("Loop 2" before "Loop 10").
- **Limits**: 2 to 200 characters (`400` otherwise); at most 200 entries, with `truncated` and the `total` found; at most 5 seconds, then `incomplete`. The folders are read level by level, so an incomplete search has left out the deepest ones. A search the page gave up (a new text, the page left) goes on until its end, since PHP does not notice: at most these 5 seconds, over the same folders in the same order as the next one, which finds them already read.
- **Cost**: the libraries are on hard disks. A folder is read once and its entries are told apart by what the directory itself says, with no `stat` per file; only the entries returned are looked at one by one. The words found in the folders are known on the way down, so a file is compared with the others only. 20,000 files in 2,000 folders take about 0.1 s once the directories are in the memory of the system; the first time it depends on the disk.
- **Links** are shown as in the listings. A linked folder is searched only when its target was not already, and never when it leads back above the folder searched: nothing is found twice, and there are no loops. A folder that cannot be read is skipped.
- **Not found**, as in the listings: the folders of version control systems (`.git`, `.svn`...) and what is neither a file nor a folder (a pipe, a socket). A folder whose name is not UTF-8 is not searched: its path cannot be written in the answer.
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
- **On the server** (`PartialUpload`): each part is written at its place in a temporary file, `.fm-uploads/{upload}` in the root. It is on the disk of its destination, so the last part only has to move it. A part sent again takes the place of the first try. A part without the ones before it is a `409`.
- **Never over another file**: the name is checked at every part, and again before the move: `409` when something took it meanwhile. Two uploads with the same name that end together take turns (a lock for each name), so the second one gets the `409`.
- **Refused before it starts**, a small file too: a folder the server cannot write in (`409`), and a name over 255 bytes, of the file or of one of its folders (`400`).
- **Free space** is checked before the first part, for the whole file: `409`. The page also checks the files chosen together, with the ones still on their way, before any of them starts (`add/useFreeSpaceCheck.js`): when they do not fit none is sent, with a message.
- **Hidden**: `.fm-uploads` does not exist for the file manager: not in the listings, the tree or the search, `404` on every route. The folder goes away with the last upload in it.
- **Abandoned uploads** (the page was closed, the network did not come back) are removed after a day, by the next upload in the same root.
- **Lost answers**: when the answer to the last part does not arrive, the page sends that part again and the file is already in its place. The server answers `200` when the temporary file of this upload is gone, and the file with that name has the size of the upload and ends with that part (`PartialUpload::isFinished()`). A small file is not sent again: the page shows the upload as failed, and the listing, read again at the end, has the file when it arrived.

## Several files at once

There is no route for many entries: the page sends one request per entry to the routes above, so each keeps its own rules, checks and answer. Only who may write sees any of it (`readOnly` hides the checkboxes too).

- **Selection** (`files/FilesTable.jsx`, `useSelection`), in the list and in the grid: checkboxes, ctrl+click and shift+click on a computer, where a plain click still opens the preview; on a phone "Select" in the header of the table shows the checkboxes, and until it is over a tap on a row selects it instead of opening it. The selection survives sorting, filters, the preview and a reload, and ends when another folder is opened. Rows hidden by a filter stay selected: the bar says how many they are.
- **Actions** (`files/useFileActions.jsx`): `remove`, `copy`, `cut` and `paste` work on a list of entries, wherever it comes from. The menu of a row passes its own row (always only that one), the bar under the table the selected rows.
  - **Delete** counts files and folders apart in its confirmation, and says that a folder goes with everything inside it. Two requests at a time: the libraries are on a hard disk.
  - **Copy and cut** take files only, as `/copy` and `/move` do. The folders of the selection are left out and named in a message; with folders alone the two actions are disabled.
  - **Paste**: while files are in the clipboard the bar shows them, with "Paste here" for the open folder (also in one that holds only folders, or none). One request at a time: the server looks for a free name before it writes. What fails, such as a `409` for a name already in use, stays in the clipboard. A file deleted while it waits there leaves the clipboard, and one renamed follows its new name, also through their folder: whatever deletes or renames an entry calls `entryChanged()`. A single file is pasted in the background, with a toast.
- **Progress and result**: the dialog of `useBulkAction` ([standard table guide](../../../assets/components/standard-table/README.md#selecting-rows-rowselection-bottombar)), with "Stop", the reason of each failure and "Try again". The files that failed stay selected. A missing root (`503`), a missing role or an expired session stop it at once.
- At the end the open folder is loaded again once, and the folder tree when folders were deleted. An action that ends after another folder was opened shows that folder.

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

A root folder that does not exist (typically an unmounted disk) answers `503` on every route that uses it, with a message that asks whether the disk is mounted, without the path of the server. It is not a `404`, which speaks of one path: here nothing can work, and the pages stop an action on several files at the first such answer. It is not logged, like every `FileManagerException`: the page shows the reason. The file manager never creates it: a folder made again under the mount point would take the next files. An unmounted disk whose root is the mount point itself cannot be told from an empty folder.

## Errors

`FileManagerException` (`400`, `404`, `409`, `413`, `503`) is a `UserFacingHttpExceptionInterface`: its message reaches the page also in production. `409` means a missing source, a missing destination, a name already in use, whatever uses it (a file, a folder or a link), or an upload that cannot go on: no free space, or its first parts are gone.

## Cost of a listing

A folder is read once per request for `/files`, with two `stat` calls per entry plus a real path only for the links. The entries are sorted by name with a callback, because the Finder's own sort by name resolves the real path of every entry.

## Tests

| Test | Covers |
| :--- | :--- |
| `tests/CoreBundle/Model/FileManager/FileManagerRootTest` | Accepted and refused paths and names, links, a root that is a link, a missing root |
| `tests/CoreBundle/Controller/FileManagerConfinementTest` | Every action of the trait (found by reflection: a new one fails the test until it is described there) through HTTP: refused paths and names, the root, links, with the disk unchanged; listings, folder tree, deletions, copy and move with links, uploads that did not arrive, search and thumbnails (also with the session closed), roles |
| `tests/BooksBundle/Controller/ApiFilesControllerTest` | Write roles and missing root for the four controllers |
| `tests/CoreBundle/Service/FileManager/FileSearcherTest` | Which names match, alone and with the folders above, the order, the limits of results and time, links and loops, folders that cannot be read, refused texts |
| `tests/CoreBundle/Controller/FileManagerUploadTest` | Files uploaded in parts: the parts in order, sent again (also the last one, with the file already in its place), missing, out of place; hidden meanwhile; a name taken meanwhile; cancelled and abandoned uploads; free space |
| `tests/CoreBundle/Service/FileManager/ThumbnailMakerTest` | Sizes, orientation, animations, hard names, what is not an image, images too large, the frame of a video (with a script in place of `ffmpeg`), one attempt for each file, two at a time |
| `tests/CoreBundle/Controller/FileManagerLinksTest` | The addresses of folders and files on the four pages, with hard names (`?`, `#`, `%2F`, unicode, a name like a file): the page of the site answers, only with its role, and the login leads back to the link |
| `tests/CoreBundle/Controller/FileManagerDirectFileTest` | Files served by Caddy or by PHP, `Range` requests |
