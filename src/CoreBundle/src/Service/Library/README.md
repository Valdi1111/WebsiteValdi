# Libraries of a Site

A **library** is a name and a folder of the server. A site with libraries shows one at a time, and its admins add, rename and delete them from the pages. `CoreBundle` has what is the same for every site: which folders can become a library, adding and renaming one, the "Manage libraries" drawer, the selector of the navbar and the redirects.

| Site | Folders allowed | A library holds | Deleting it |
| :--- | :--- | :--- | :--- |
| [`BooksBundle`](../../../../BooksBundle/README.md#41-libraries) | `BOOKS_LIBRARY_ROOTS` | Books and shelves | Only without books and shelves |
| [`MangaBundle`](../../../../MangaBundle/README.md#1-configuration) | `MANGA_LIBRARY_ROOTS` | Series | With its series and the progress of every user |

Managing the libraries changes only the database: no folder or file is created, moved or deleted. Every user of a site sees all its libraries. The two libraries of `AnimeBundle` are something else: two folders fixed by the environment, with a `LibraryRoots` of their own.

---

## 1. The folder of a library

A library gives its admins the file manager on its folder, so the server decides what can become one. `LibraryRoots` reads the variable of the site: the allowed folders (the **roots**), as absolute paths separated by commas. Without any, no library can be added, and the existing ones work as before. A relative path and `/` are ignored, and the drawer says so.

| Rule for a new library | Otherwise |
| :--- | :--- |
| The folder is a root or is below one, as it is written and also once its links are resolved. For a folder outside the roots the answer does not tell whether it exists | `400` |
| It exists, and the server can read it | `400` |
| It is not the folder of another library of the site, is not inside one and does not contain one: the same file would be in the site twice | `409` |
| No other library has the name (also when one is renamed) | `409` |
| Folder and name are not empty, and have at most 255 characters | `422`, or `400` when only the path with its links resolved is longer |

The folder is stored with its links resolved. It cannot be changed later, because the paths of what the library holds are relative to it.

One library is added at a time (`symfony/lock`), since the unique indexes do not see a folder inside another one. The indexes have the last word (`409`). They ignore letter case and accents, so two folders that differ only in that cannot both be libraries.

## 2. What a bundle gives: the server

| Class of the bundle | What it does |
| :--- | :--- |
| `Service/LibraryRoots` | Extends `LibraryRoots` and gives it the variable: its value (`#[Autowire(env: 'csv:…')]`) and its name, for the messages. The class of `CoreBundle` is not a service |
| `Service/LibraryManager` | Extends `AbstractLibraryManager`, which has `overview()`, `foldersIn()`, `create()` and `rename()`. It gives the list with the counts, the search by name, the new entity and the name of the lock, and adds its own `delete()`, which also calls `ActivityLog::forgetLibrary()` ([guide](../Activity/README.md#1-how-a-bundle-adds-an-operation)) |
| `Entity/Library` | Implements `LibraryInterface`. `name` and `base_path` are unique |
| `Model/LibrarySummary` | Implements `LibrarySummaryInterface` and adds the counts of the site. `base_path` is in the group `library:admin`, which only the answers to the admins ask for |
| `Controller/ApiLibrariesController` | The routes below, with the bodies of `Model/Library/`. The exceptions of the manager have a message for the admin, which the page shows (`detail`) |

| Method | Path | Role | Answer |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/libraries` | user | `[{id, name, …counts}]` by name, with `base_path` for the admins |
| `GET` | `/api/libraries/manage` | admin | What the drawer needs (`LibraryOverview`), `{libraries, unavailable, roots, ignored_roots, folders}`: the ids whose folder is not there, the roots, the entries of the variable that are not used, the first level of the roots as `[{path, contains_library}]` |
| `GET` | `/api/libraries/folders?folder=` | admin | `{folders: [{path, contains_library}]}`: the folders right inside one that is allowed. `400` for any other |
| `POST` | `/api/libraries` | admin | Body `{name, folder}`. Answers `{id}` |
| `PUT` | `/api/libraries/{library}` | admin | Body `{name}`. Answers `{id}` |
| `DELETE` | `/api/libraries/{library}` | admin | Answers `{id}` |

**What is in a library** has its routes below `/api/libraries/{library}`:

- `#[ResolveEntityFromRoute(setter: 'setLibrary')]` on the controller resolves the library once for all its actions, and answers `404` when it does not exist.
- A listener of the bundle (`BookLibraryListener`, `MangaLibraryListener`) looks at the entities that the action takes as arguments, and answers `404` for one of another library. It runs after the check of the role and before the body is read. A new action gets the check when it takes the entity (`#[MapEntity]`) and not its id. The `LibraryRoutesTest` of each bundle fails for a route that does not.

**"Relink"** has one common part on the server, `Model/Library/FileMatcher`: it finds the files of a folder in the same folder renamed or moved. A bundle gives it the keys that tell that two files are the same one, the surest first. A key counts only when one file of each side has it.

## 3. What a bundle gives: the pages

The components are in `assets/components/libraries/`. Every page of a library is below `/libraries/:libraryId`, and the home page is over all of them:

```jsx
<LibrariesProvider site={site} api={api.libraries}>
    <Routes>
        <Route path="/libraries/:libraryId" element={<LibraryRoute Api={LibraryApi}/>}>
            {/* the pages of a library */}
        </Route>
        <Route path="/" element={<HomeLayout><Home/></HomeLayout>}/>
        <Route path="/library" element={<LibraryRedirect to={paths => paths.home}/>}/>
        <Route path="*" element={<UnknownAddress/>}/>
    </Routes>
</LibrariesProvider>
```

- **`site`** is everything that differs between the sites, in one constant object: the title, the role of the admins, the name of the variable, the addresses of the pages, the count of the selector, and when a library can be deleted and with which words. The type is `LibrariesSite`, in `LibrariesContext.jsx`.
- **`api`** has the calls of the routes above, from `createLibrariesApi()` with the axios instance of the site. It must be the same object at every render: a new one loads the list again.
- **`Api`** is a component that creates the API client of the site for `useLibrary().libraryId` and gives it to the pages.

What the user gets:

- **The pages of a library** (`LibraryRoute`) have their library in the address, and `useLibrary()` gives it to them with its addresses. They are keyed by the library: switching mounts them afresh, so no filter, open drawer or folder of the old library stays. For an id that is not in the list, the list is read again first, because the library may be a new one. If it is not there, or is not a number, the page says "This library does not exist", with a link to one that does.
- **The home page** (`components/dashboard/`) is outside `LibraryRoute`: `useLibrary()` does not work there. `DashboardLayout` has the navbar without the selector, and the "no libraries yet" page. `DashboardPage` loads the rows and shows them, and `DashboardRow` is a row with its arrows. A site gives the request, the width of the cards, and how to draw an item.
- **The list of the libraries** is loaded once (`LibrariesProvider`). A first request that failed is sent again when the page changes, when the browser is back online and when the tab is shown again. Without any library a page says "There are no libraries yet", with **Add a library** for the admins.
- **The selector** (`LibrarySelector`) is in the navbar when there is more than one library: each with its count, read again when the menu opens. It leads to the same page of the other library, without the search and the filters. On a phone it is an icon next to the avatar.
- **Manage libraries** (`ManageLibrariesDrawer`), for the admins, is in the avatar menu (`useManageLibrariesItem()`) and in the selector. It shows each library with its folder, its counts and a "Folder not found" tag when the folder is not there, with **Open**, **Rename** (in place) and **Delete**. The counts are read again when the confirmation of **Delete** opens. Deleting the library shown leads to the home page. When the variable lists no folder, the form of a new library is replaced by how to set it.
- **The folder of a new library** (`LibraryFolderInput`) is a text field with the folders below the roots, one level at a time: choosing one fills the field and shows the folders inside it, typing narrows the list down, a `/` opens a folder. A root itself is not in the list, but it can be typed. The folders of the libraries and what is inside them are left out. A folder that contains a library is marked, since it is only a step towards the others in it. The name follows the folder until it is typed by hand.
- **Relink** (`RelinkDrawer`), for what is gone from the disk because it was renamed or moved: a list of what it can be now, the likely ones first, with a search from 10 of them. A site gives the list and the request. It is an `EditDrawer` (`components/detail/`), the drawer with a form that the books and the manga share.
- **The addresses without a library** redirect. The navbar of the home page uses them. `LibraryRedirect` leads to the library shown last in this browser (localStorage), or to the one with the lowest id, and `ItemRedirect` to the library of an item, which the server tells. The search and the filters go along.

## 4. Tests

| Test | Covers |
| :--- | :--- |
| `tests/CoreBundle/Service/Library/LibraryRootsTest` | The folders accepted and refused (nested, trailing slash, `..`, missing, a file, unreadable, a link inside and out of the roots, a root that is a link), the folders offered level by level |
| `tests/CoreBundle/Model/Library/FileMatcherTest` | Which files of two folders are the same ones |
| `tests/BooksBundle/Service/LibraryManagerTest` | `AbstractLibraryManager`, through the manager of the books |
| `tests/CoreBundle/assets/dashboardRow.test.js` (`npm test`) | Where the arrows of a row of the home page scroll to, and its ends |

The tests of each bundle cover its variable, its `delete()` and its routes. The components have no automatic tests.
