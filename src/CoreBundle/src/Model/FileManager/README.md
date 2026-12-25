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
| `GET` | `/info` | | Free and total space of the disk, features |
| `GET` | `/meta` | `id` | Metadata of an image, video or audio file (`FileMetadataReader`) |
| `GET` | `/direct`, `/preview` | `id`, `download` (`/direct`) | The file itself (`Range` requests, `X-Accel-Redirect` behind Caddy) |
| `GET` | `/text` | `id` | The content of a text file |
| `GET` | `/icons/…` | | The icons of the file types |
| `POST` | `/text` | `id`, `content` | Write a text file |
| `POST` | `/make-folder`, `/make-file` | `id`, `name` | Create a folder or an empty file in the folder `id` |
| `POST` | `/rename-folder`, `/rename-file` | `id`, `name` | Rename in place |
| `POST` | `/copy`, `/move` | `id`, `to` | Copy or move one file into the folder `to`. A copy whose name is taken gets a number ("file (1).txt"), a move answers `409` |
| `POST` | `/delete-folder`, `/delete-file` | `id` | Delete a file, or a folder with its content |
| `POST` | `/upload` | `id` (query), `file`, `original_path` | Upload a file into the folder `id`; `original_path` holds its sub-folders when a whole folder is uploaded |

Every `POST` first checks the write role (`403`). The pages pass `readOnly` to `FileManager` for the other users, which hides those actions; the server checks the role anyway.

## Paths and names

Every path and name sent by the client goes through `FileManagerRoot`, the one place that turns it into a path inside the root. An action never joins a request value to the folder by itself.

- **Paths** (`id`, `to`): relative to the root, in any of the forms the pages use (`/`, empty, `/a/b`, `/a/b/`, `a/b`). They always become `/a/b`, the form of the ids in the answers. `400` for a `.` or `..` segment, a `\` or a NUL byte. Only whole segments count: `I see.. Dragon summoning.epub` is a normal name.
- **Names** (`name`): one segment, not blank, neither `.` nor `..`; `400` otherwise. `original_path` may have sub-folders, under the rules of the paths.
- **Control and invisible characters** (Unicode category C: a tab, a zero-width joiner) are not supported by Flysystem: a file with one in its name is listed, but every route that opens, changes or creates it answers `400`.
- **The root** can be listed and written into, but not renamed, moved, copied or deleted (`400`).

## Several files at once

There is no route for many entries: the page sends one request per entry to the routes above, so each keeps its own rules, checks and answer. Only who may write sees any of it (`readOnly` hides the checkboxes too).

- **Selection** (`files/FilesTable.jsx`, `useSelection`): checkboxes, ctrl+click and shift+click on a computer, where a plain click still opens the preview; on a phone "Select" in the header of the table shows the checkboxes, and until it is over a tap on a row selects it instead of opening it. The selection survives sorting, filters, the preview and a reload, and ends when another folder is opened. Rows hidden by a filter stay selected: the bar says how many they are.
- **Actions** (`files/useFileActions.jsx`): `remove`, `copy`, `cut` and `paste` work on a list of entries, wherever it comes from. The menu of a row passes its own row (always only that one), the bar under the table the selected rows.
  - **Delete** counts files and folders apart in its confirmation, and says that a folder goes with everything inside it. Two requests at a time: the libraries are on a hard disk.
  - **Copy and cut** take files only, as `/copy` and `/move` do. The folders of the selection are left out and named in a message; with folders alone the two actions are disabled.
  - **Paste**: while files are in the clipboard the bar shows them, with "Paste here" for the open folder (also in one that holds only folders, or none). One request at a time: the server looks for a free name before it writes. What fails, such as a `409` for a name already in use, stays in the clipboard. A file deleted while it waits there leaves the clipboard, and one renamed follows its new name, also through their folder: whatever deletes or renames an entry calls `updateClipboard()`. A single file is pasted in the background, with a toast.
- **Progress and result**: the dialog of `useBulkAction` ([standard table guide](../../../assets/components/standard-table/README.md#selecting-rows-rowselection-bottombar)), with "Stop", the reason of each failure and "Try again". The files that failed stay selected. A missing root (`503`), a missing role or an expired session stop it at once.
- At the end the open folder is loaded again once, and the folder tree when folders were deleted. An action that ends after another folder was opened shows that folder.

## Several roots in one page

A controller has one root, and the client never names a root in a request: a page with several folders has one controller (or one route prefix) for each, and `FileManagerRoots` (`assets/components/file-manager/FileManagerRoots.jsx`) to choose between them.

- It takes the list of the roots (`key`, `label`, `icon`, `apiUrl`, `available`), the active key and `onChange`. The page keeps the key, usually in its URL. An unknown key shows the first root.
- The selector is above the file manager and scrolls sideways when it does not fit; with a single root there is none.
- Each root is a `FileManager` of its own, mounted again when the root changes: folder, selection and clipboard never pass from one root to another. Nothing is moved or copied between roots.
- A root with `available: false` can be chosen, and shows a message with "Try again" (`onRetry`) in place of its file manager.

The server tells the page which roots exist by key, never by path. Used by the "Files" page of `AnimeBundle` (`GET /api/file-roots`, see its [guide](../../../../AnimeBundle/README.md#10-file-managers)).

## Symbolic links

- A link is followed only when its real target is inside the real root; the root itself may be a link. For something that does not exist yet, the nearest existing folder is checked.
- A link that leads outside, and a broken one, do not exist for the file manager: left out of the listings, `404` on every route. Nothing can be created through them.
- Deleting a link deletes the link, never its target; so does deleting a folder with links inside.
- In the folder tree, a linked folder that leads back to a folder already gone through is shown without children.

## Missing root

A root folder that does not exist (typically an unmounted disk) answers `503` on every route that uses it, with a message that asks whether the disk is mounted, without the path of the server. It is not a `404`, which speaks of one path: here nothing can work, and the pages stop an action on several files at the first such answer. It is not logged, like every `FileManagerException`: the page shows the reason. The file manager never creates it: a folder made again under the mount point would take the next files. An unmounted disk whose root is the mount point itself cannot be told from an empty folder.

## Errors

`FileManagerException` (`400`, `404`, `409`, `503`) is a `UserFacingHttpExceptionInterface`: its message reaches the page also in production. `409` means a missing source, a missing destination or a name already in use, whatever uses it: a file, a folder or a link.

## Cost of a listing

A folder is read once per request for `/files`, with two `stat` calls per entry plus a real path only for the links. The entries are sorted by name with a callback, because the Finder's own sort by name resolves the real path of every entry.

## Tests

| Test | Covers |
| :--- | :--- |
| `tests/CoreBundle/Model/FileManager/FileManagerRootTest` | Accepted and refused paths and names, links, a root that is a link, a missing root |
| `tests/CoreBundle/Controller/FileManagerConfinementTest` | Every action of the trait (found by reflection: a new one fails the test until it is described there) through HTTP: refused paths and names, the root, links, with the disk unchanged; listings, folder tree, deletions, copy and move with links, search, roles |
| `tests/BooksBundle/Controller/ApiFilesControllerTest` | Write roles and missing root for the four controllers |
| `tests/CoreBundle/Controller/FileManagerDirectFileTest` | Files served by Caddy or by PHP, `Range` requests |
