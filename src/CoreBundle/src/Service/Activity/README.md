# Operations in the Header

The long operations of a site (a scan, a refresh of the metadata, a check for new volumes) run on the `operations_async` worker, and what its file manager copies and extracts on the `files_async` one. An icon in the header shows them to the admins of the site: what waits or runs, how far it is, and how the last ones ended. Each site shows only its own. Today `MangaBundle` ([its operations](../../../../MangaBundle/README.md#65-live-updates)), `AnimeBundle` ([the refresh of its lists](../../../../AnimeBundle/README.md#31-how-a-refresh-is-followed)) and `BooksBundle` ([its operations](../../../../BooksBundle/README.md#44-lists-and-real-time-updates)) use it, with their file managers and the one of `VideosBundle` ([copy and move](../../Model/FileManager/README.md#copy-and-move), [extract an archive](../../Model/FileManager/README.md#extract-an-archive)).

---

## 1. How a bundle adds an operation

**On the server**, a class that extends `OperationProgress`, one for each operation. The code that does the work calls it:

| Call | When |
| :--- | :--- |
| `isActive()` | Before queueing: one run at a time. Other actions can refuse to start meanwhile |
| `queue()` | In the request that starts it, before the message is sent |
| `start()` | In the worker. It goes on with the run that was waiting, or begins a new one at night |
| `save($run)` | After each step, with the new counts, and at the end with `status` `completed`, `failed` or `stopped` |

The state is an array in the cache for one day. A running one is kept for `RUNNING_TTL` (10 minutes, or what the class says) after its last `save()`, so that a worker that was killed does not block the operation for good. An operation that takes several messages saves itself as `queued` between two of them: with `processed` above 0 it is the same run that goes on.

What the class says:

| Method | Content |
| :--- | :--- |
| `__construct()` | The cache pool of the bundle (`#[Target]`) and the `ActivityPublisher`, both given to the parent. Without the publisher the operation is not in the panel |
| `$key` | Where the state is in the pool. An operation with a state for each library gives itself a key for each one |
| `site()` | One of `ActivitySite` |
| `blank()` | What a run has at its start. The panel reads `processed`, `total`, `errors` (a list, only counted) and `error` (why it failed). Without `total` the bar has no percentage |
| `title()` | "Scan" |
| `library()`, `link()` | The library and the page of the site it is about, or `null` |
| `pages()` | The pages that show something else once it is over: the folders of a paste. None by default |
| `isInBytes()` | Whether `processed` and `total` are bytes: the panel then writes "3.2 GB / 20 GB". No by default |
| `canStop()` | Whether the panel has "Stop" for it. No by default: the worker of one that has it asks `ActivityLog::isStopping()` between two steps, and saves the run as `stopped` |
| `result($run)` | What it did, in a few words, once it is over: "120 series: 3 added, 1 missing" |
| `details($run)` | What is left to look at, once it is over: `[{title, items: [{text, link}]}]`, such as the errors, or the series to match by hand |

An operation that can wait behind itself, as two pastes do, has a key for each run (`files.<id>`). The panel then keeps each of them. `FilesOperationProgress` is the parent of the two operations of the file managers (`PasteProgress` and `ExtractProgress`).

A new site is a new case of `ActivitySite`, whose value is the one of its host and of its role (`ROLE_ADMIN_MANGA`).

An operation whose answer is part of a dialog stays in the web request and is not in the panel: the library check, the season folders and the relink of the anime, and the reading of the page in "Add download".

When a library is deleted, call `ActivityLog::forgetLibrary()`. Its runs leave the panel, and what the worker still saves of them is left out: it can be at work on one, and nothing would end its row.

**In the pages**, the two providers go around `PageLayout`, whose header has the icon. A layout without them, or a user who is not an admin, has no icon. The readers have no layout, so they open no connection.

```jsx
<LiveProvider topics={isAdmin ? [CHANGES_TOPIC, operationsTopic('manga')] : CHANGES_TOPIC}>
    <ActivityProvider site="manga" enabled={isAdmin}>
        <PageLayout …/>
    </ActivityProvider>
</LiveProvider>
```

| Hook (`components/activity/ActivityProvider`) | For |
| :--- | :--- |
| `useActivity(key)` | The last run of an operation (`manga.scan.9`), to disable its button while it runs (`isActive()`) |
| `useActivityChange(key, onChange, atEnd)` | Loading a list again each time the operation goes on, or only at its end |
| `useActivityEnd(onEnd)` | Each operation that ends, whatever its key, to look in its `pages` |
| `useActivities()` | `refresh()`, after the request that starts one: a page without live updates sees it at once |
| `useRefreshActivities()` | The same `refresh()` alone. The other hooks render their component again at each step of any operation, every 2 seconds: a long table uses this one |

`useLive(listener)` (`components/live/LiveProvider`) gets every update of the connection, also the ones of the bundle.

## 2. The row

What the API and the live updates carry (`ActivityLog`):

```json
{
  "id": "0b7a3f0e-…", "key": "manga.scan.9", "title": "Scan", "library": {"id": 9, "name": "Manga"}, "link": "/libraries/9",
  "pages": [], "can_stop": false,
  "status": "completed", "processed": 120, "total": 120, "in_bytes": false, "errors_count": 2, "error": null,
  "result": "120 series: 3 added, 1 missing", "has_details": true,
  "queued_at": "2026-12-30T05:00:00+01:00", "started_at": "2026-12-30T05:00:01+01:00", "ended_at": "2026-12-30T05:01:10+01:00"
}
```

- `id` is the one of the run, `key` the one of the operation, with the site before it.
- `status`: `queued`, `running`, `completed`, `failed`, `stopped`, or `interrupted`: nobody saved it for its `RUNNING_TTL`, or another run of the same operation began. `ended_at` is then the last time it was saved. One that was only slow goes back to `running`.
- `total`: `null` when nobody can know it, 0 before it is counted.
- `result` and the details are there only once it is over.
- The errors are never in it, only how many: they can be long. They are in the details.
- `pages` has addresses as `link` does.

| Method | Path | Answer |
| :--- | :--- | :--- |
| `GET` | `/api/activity/{site}` | `{activities: [row]}`: the ones that wait or run, then the last run of each operation that ended |
| `GET` | `/api/activity/{site}/{id}` | `{groups: [{title, items: [{text, link}]}]}`: the details of a run. `404` when it has none, or they are not kept any more |
| `POST` | `/api/activity/{site}/{id}/stop` | Stops a run that has `can_stop`: one that waits is over at once, the worker stops the one that goes on. `409` when it is over |

They are on every host, and answer `403` without the admin role of the site, because the errors have the names of the files.

## 3. The live updates

`https://<site>.valdi.ovh/operations` is the topic of a site (`ActivitySite::topic()`), and only its admins have it in their cookie (`ActivityTopicProvider`, see the [Mercure guide](../Mercure/README.md)). An update is `{type: "activity", activity: row}`.

- **How often** (`ActivityPublisher`): the start and the end always, the steps between them at most every 2 seconds. The log has every step, so the next read gets one that was left out.
- **What can be lost:** the page reads the rows when it opens and each time the connection opens. While one waits or runs it also reads them every 15 seconds, because a worker that is killed says nothing. Without a connection that is every 2 seconds, but an operation that somebody else starts shows only when the panel is opened or the header is loaded again. The header stays between the pages of the anime, and between the pages of one library of the books or the manga, so these pages do not ask for the operations. In the books and the manga it is loaded again after the home page or a reader, and with another library.
- **Late answers:** a state that is behind the one already shown is left out (`withActivity()`).
- **The red dot** is for a run that failed, was interrupted, or ended with errors, until the panel is opened (`activity.seen.<site>` in localStorage). One that somebody stopped has none.

## 4. Limits

- Of each operation the panel keeps only the last run that ended, with its details. The one before goes when it ends: a conversion starts the covers after each file, and they would fill the panel.
- Each paste and each extraction is an operation of its own, so many of them take the places of the others.
- It keeps 10 of them, for one day, and 100 lines for each group of details. The last line says how many are left out.
- The log (`core.activity.cache`) is only for the panel. Whether an operation runs is up to the state in the pool of the bundle. The copies and the extractions of the file managers have no pool of their own: their states are next to the log, and one that waits is not done when that pool is cleared.
- A hub or a log that fails is written in the log of the site, and never stops the operation.

## 5. Tests

| Test | Covers |
| :--- | :--- |
| `tests/CoreBundle/Service/Activity/OperationProgressTest` | A run from the queue to its end: its times, its row, its details, how often it is told, a hub and a log that fail |
| `tests/CoreBundle/Service/Activity/ActivityLogTest` | The order, how long and how many are kept, only the last run of each operation, the runs that were interrupted, the details that are shortened, a library that is deleted, a run that is stopped |
| `tests/CoreBundle/Service/Activity/ActivityTopicProviderTest` | The role of each topic, and that the pages listen to the same ones |
| `tests/CoreBundle/Controller/ApiActivityTest` | The routes over HTTP, and who may call them |
| `tests/CoreBundle/assets/activities.test.js` (`npm test`) | Late states, the order, what is shown of the progress, which ones ended meanwhile |

The components have no automatic tests.
