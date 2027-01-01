# Anime Bundle (`AnimeBundle`) — Feature Guide

The **`AnimeBundle`** serves `anime.<domain>`. It caches the user's **MyAnimeList** and **AniList** lists, downloads new episodes from **AnimeWorld** and **AnimeUnity** with `yt-dlp` into a Plex-style library, and maps each tracker entry to a **season folder** with an optional **episode offset**.

---

## 1. Feature Overview

| Feature | Details |
| :--- | :--- |
| **List cache** | MyAnimeList and AniList anime lists cached in `anime_list`, with how far the user is and the score, refreshed every night (the main tracker) or on demand. An icon in the header tells the admins how a refresh goes (§3.1). |
| **New episode check** | Every 5 minutes the latest episodes of the main provider (AnimeWorld or AnimeUnity, chosen in the Settings page) are read, and the new ones are queued when the anime is in the list of the main tracker with one of the chosen statuses |
| **Manual downloads** | From the site, the API, or `anime:add-download` |
| **Download worker** | Messenger transport `anime_episode_download`, one `yt-dlp` run per download, with attempts, states and automatic retries |
| **Cancel and delete** | An admin stops a queued, waiting or running download, and deletes the record of one that does not run, with its file only when asked; no automatic download brings either back (§4.15) |
| **Library guard** | One lock serializes every operation that decides where a file is; a lock per download tells running from interrupted |
| **No duplicates** | One record per episode and file, one provider per series, republished episodes downloaded again |
| **`.plexmatch`** | The series folder gets the title of season 1, found on the tracker through prequels and parents, shown before it is written |
| **Season folders** | One tracker entry → one folder of the library with an episode offset; creating, editing or deleting one moves and renumbers the files, with a preview, a journal and a recovery. The drawer suggests the folder and the offset (continue a season, new season, new series) and the preview warns when episode numbers overlap |
| **Films library** | An optional second root (`ANIME_FILM_FOLDER`, "Anime Film" next to "Anime"): a season folder can be a film, in its own "Title (Year)" folder, without offset nor `.plexmatch`, and a film split by the provider in parts gets "<name>_part<N>" names so that Plex joins them (§6.10) |
| **Missing episodes** | The episodes a season folder, or an anime without one, should have and does not, from the first one to the last one that is out; counted in the Season folders and List Anime tables and listed with their reasons in the details; "Download missing" finds the ones never downloaded on the provider page and opens "Add download" with them (§6.11) |
| **Dashboard** | The first page of the site, for the admins: the anime that miss episodes, one row each, with a selection and one "Download" for all of them, and the sequels that are not in the list (§12) |
| **Library check** | Comparison of the download records with the files on disk, series by series, with the reasons and proposals (`anime:library:check`, "Library check" page); from the page, Relink points records to files found on disk and the removed mark keeps downloads whose file is gone on purpose |
| **Settings** | A page for the admins (§11): main tracker and provider, user names, list statuses downloaded automatically, and the rest of the configuration, only shown |
| **File manager** | Two pages of the menu, "Series Files" and "Film Files", browse the two libraries (just "Files" without a films library) (`/api/files` and `/api/film-files`, shared `FileManagerTrait`); only admins write (§10) |

---

## 2. Configuration

`config/packages/anime.yaml` (root) feeds the bundle parameters:

| Parameter | Source | Meaning |
| :--- | :--- | :--- |
| `anime.base_folder` | `ANIME_BASE_FOLDER` | Root of the **series library** on disk; every `folder` stored in the database with `library_type` "series" is relative to it. `AnimeStorage` (Flysystem, one filesystem per library: `of(library)`) works on the libraries: the worker moves a finished redownload over the old file, the download manager checks and deletes files; folders it creates get `02775`. Its adapter is the CoreBundle `SharedFolderAdapter`: on the shared folder, a file another user owns never makes a write fail on its `chmod()` (a move keeps the mode, so today nothing here changes one) |
| `anime.film_folder` | `ANIME_FILM_FOLDER` (default empty) | Root of the **films library** (§6.10), optional: empty means there is none, and the choice "Films library" is not offered (season folder drawer, Relink) nor is "Film Files" in the menu. It must be on the **same disk** as the series library (files move between them with `link()`, never by copying); the site never creates it |
| `anime.temp_folder` | `ANIME_TEMP_FOLDER` (default `/0000-temp`) | Folder, relative to the root of the series library, for downloads of anime without a season folder |
| `anime.youtube_dl.bin_path` | `YOUTUBE_DL_BIN_PATH` | `yt-dlp` executable |
| `anime.myanimelist.*` | `MAL_CLIENT_ID`, `MAL_CLIENT_SECRET`, `MAL_USER` | MyAnimeList API v2 client, and the user whose lists are cached unless the Settings page has another one (§11) |
| `anime.anilist.*` | `AL_CLIENT_ID`, `AL_CLIENT_SECRET`, `AL_USER` | AniList GraphQL API, and the user whose lists are cached unless the Settings page has another one (§11) |
| `anime.animeworld.*` | `AW_CLIENT_ID`, `AW_API_KEY` | AnimeWorld site URL and URL regex; socket credentials of the (unused) PHP listener |
| `anime.animeunity.*` | — | AnimeUnity site URL and URL regex |

The AnimeWorld download link is resolved by the shared `node-services` process (`GET /animeworld/extract-url`, client `node_services.client`).

`LibraryRoots` is the one place that turns a library and a folder into an absolute path (`absolute(library, folder, name)`): every service that touches the disk goes through it. A place is always a library **and** a folder: the same path in the two libraries is two different places, also in every byte-for-byte comparison of records (`findByFolderAndFile(library, folder, file)`).

**Roles:** `ROLE_USER_ANIME` reads everything; `ROLE_ADMIN_ANIME` adds downloads, retries, cancels and deletes them, refreshes the lists, edits season folders, changes the settings (§11) and writes in the file managers (§10). The pages hide the admin actions (and the Library check and Settings pages) from the other users (`assets/components/useIsAnimeAdmin.js`); the server checks the role on every action anyway.

**Logs** (prod, `var/log/`): `anime-cache.log` (channel `anime.cache`), `anime-episode-downloader.log` (`anime.episode_downloader`), `anime-aw-handler.log` (`anime.aw_handler`), `anime-library.log` (`anime.library`, written on dev too).

---

## 3. Trackers and List Cache

`AnimeTrackerLocator` finds the trackers by their `anime.tracker` tag key: `myanimelist` (`MyAnimeListTracker`) and `anilist` (`AniListTracker`).

- `anime:cache-refresh [--tracker myanimelist|anilist|main|all]` replaces the cached list of a tracker in one transaction, so a failed fetch never leaves an empty cache. `main` is the main tracker of the Settings page, read when the command runs; without the option, every tracker is refreshed. It runs every night with `--tracker=main` (`#[AsCronTask('@midnight')]` on `library_async`), from the site for one tracker ("Sync", `POST /api/{tracker}/list-anime/refresh`), and after a change in the Settings page (§11). Two trackers are refreshed one after the other: one that fails, while its list is read or saved, does not stop the other, and the command then ends with the exit code 1. The entity manager is reset after a failure, because a failed transaction closes it.
- The lists are the public ones of a user name (`AnimeSettings::trackerUser()`): the one of the Settings page, else `MAL_USER` / `AL_USER`. There is no login. Without a user name the refresh fails before any request, and the cached list stays.
- `anime_list` (entity `ListAnime`) stores id, tracker, title (MyAnimeList main title, AniList romaji), English title, media type, episode count (0: the tracker does not know it), status and NSFW flag, and also:
  - `num_episodes_watched` and `score`, what the user recorded on the tracker. They are read-only: the site never writes to a tracker. The score goes from 1 to 10 on both trackers (AniList is asked for `POINT_10`, whatever format the user chose there); no score (0 or null there) is null here.
  - `airing_status` (`ListAnimeAiringStatus`): `finished_airing`, `currently_airing`, `not_yet_aired`, and only from AniList `on_hiatus` and `cancelled`; null when it is unknown. The missing episodes use it (§6.11).
- **In the site:** List Anime has the columns "Watched" ("12 / 24", "12 / ?" when the total is unknown) and "Score". They can be sorted and filtered (by the number watched), and the details show them too, with the airing status of the anime (§4.14).
- `existsInAnimeCache(id)` tells whether an anime is in the cached list of a tracker, with any status: it is the filter "Only anime in my lists" of every download. The automatic downloads also need the main tracker and a chosen status (§4.4).
- `GET /api/{tracker}/list-anime/search?q=` searches the cached list of a tracker by title or English title (case-insensitive, `%` and `_` taken literally) or by exact id, at most 20 results, each with the folder and offset of its season folder when it has one (`ListAnimeRepository::search()`). Results are sorted by title; when the query is a number, the anime with that id comes first. The season folder drawer uses it to pick the anime.
- `GET /api/{tracker}/anime-title/{id}` reads a title from the tracker page (`og:title`), for anime that are not in the list.
- `fetchAnimeEntry(id)` reads an anime with its related anime (format, start date, relation type) from the tracker API, for the `.plexmatch` (§7.1) and for the sequels of the Dashboard (`anime:sequels:check`, §12.2). Failures raise `TrackerApiException`.

### 3.1 How a refresh is followed

An icon in the header shows the refreshes of the lists to the admins, on every page with the menu: the ones that wait or run, how the last ones ended, and why one failed. It also has what the file managers copy and extract (§10). The icon and its panel are shared with the other sites ([guide](../CoreBundle/src/Service/Activity/README.md)). The downloads are not in the panel, because they have their own page and notifications (§4.11). The check for new episodes is not there either, because it runs every 5 minutes.

- **State** (`ListRefreshProgress`, cache pool `anime.operations.cache`): one for each tracker, `anime.list_refresh.<tracker>` in the panel. `anime:cache-refresh` writes it, whether the site, the night or the console started the command: the start, the end with the number of anime of the list, or the failure with its reason. Nobody knows how long a list is before its end, so there is no percentage.
- **One at a time** (`ListRefreshStarter`): "Sync" and the Settings page queue a refresh only when none of that list waits or runs. Otherwise the route answers the state of that one.
- **A new user name** saved while a refresh of that tracker runs is the exception: another refresh is queued behind it, because the one that runs may be reading the list of the old user. A refresh that still waits reads the new name when it starts.
- **Failures:** the cached list stays. The panel says that there is no user name, that the tracker has no list of that user (`404`), which error it answered, or that it does not answer. For any other error (the database) it refers to the log: `anime-cache.log` has every failure with its cause.
- **Tries:** a refresh started from the site is not tried again, and is not in the failed messages of the **Background jobs** admin page: "Sync" starts another one. The refresh of the night is tried again up to 3 times, a few seconds apart, as every scheduled command. If all of them fail, it is also in the failed messages.
- **In the site:** "Sync" (`list-anime/SyncListButton.jsx`) is in List Anime, for the tracker shown, and in the "Sequels" card of the Dashboard, for the main tracker (§12.2). It is disabled while the refresh of that list waits or runs. For the admins the rows load again when a refresh ends, also one that somebody else, the Settings page or the night started. The other users see the new list the next time they load it.

Tests: `tests/AnimeBundle/Command/AnimeCacheRefreshCommandTest` (which tracker is refreshed, whose lists, what the panel says, the reasons of a failure), `tests/AnimeBundle/Service/Tracker/ListRefreshStarterTest` (one at a time, the new user name), `tests/AnimeBundle/Controller/ApiListAnimeRefreshControllerTest` (the route, the role).

---

## 4. Download Pipeline

### 4.1 Where downloads come from

| Source | Entry point | Notes |
| :--- | :--- | :--- |
| **New episode check** (automatic) | `anime:check-new-episodes`, scheduled on `library_async` every 5 minutes | Reads only the subtitled episodes of the home of the main provider (AnimeWorld, unless the Settings page says otherwise): dubbed episodes are never picked. The other site is not read (§4.4, "The 5-minute check"). |
| **Site** (by hand) | `POST /api/downloads` (`EpisodeDownloadRequest`: `url`, `all`, `filter`, `manual`, `save`, `delay`, `episode_urls`) | The "Add download" drawer, also when "Download missing" opens it. It always sends `manual: true`. Answers `{results, missing}`, with one result per episode (§4.4, §9). |
| **External program** (automatic) | The same route, without `manual` | It listens to the AnimeWorld socket and sends the page of each new episode. An episode that the automatic downloads leave out (its anime, or AnimeWorld when it is not the main provider: §4.4) answers 400 with the reason. |
| **Console** (by hand) | `anime:add-download <url> [--all] [--no-filter] [--dry-run]` | Same as the site's "Add download": a table with each episode (download id, provider episode number → numbered episode, folder, file, result and reason) and a summary per result. `--all`: every episode of the anime page; `--no-filter`: also anime not in a cached list; `--dry-run`: shows what would be done without saving anything nor touching any file. Exit code 2 for an unsupported URL, 1 for an anime not in the lists (with the `--no-filter` hint), an invalid offset, an unreadable provider page or a blocked library. |
| **PHP socket listener** (automatic) | `anime:aw-socket-listener` | Not used: it does not reconnect after a network drop. It skips dubbed releases and clears the entity manager after each episode, so it never reuses a stale season folder. |

A retry (§4.6) and a provider switch (§4.7) act on a download that exists: no list and no status matters.

**By hand or automatic** (`EpisodeDownloadRequest::isManual()`): an automatic download never queues again an episode that an admin cancelled (§4.4) or whose record an admin deleted (§4.15).

### 4.2 Scraping (`AnimeProviderInterface`)

Providers are found by the `anime.provider` tag key, or by matching the request URL against their URL regex.

- **AnimeWorld** (`AnimeWorldProvider`): reads the anime page, the MyAnimeList and AniList ids from its buttons, and the active episode (or every episode with `all`, or the chosen ones with `episode_urls`). The page has every episode, also of a long series. The download link and the file name of each episode come from the node service, which waits up to 30 seconds for the player's video source to end with `.mp4`. When the player is there without a video, the node service answers without an address and the episode has no link yet; an HTTP error or a page without the player is an error of the site. The file name is the last segment of that URL, without query string nor fragment (taking everything after the last `/` once left a trailing `?` in some names), and an empty name is refused.
- **AnimeUnity** (`AnimeUnityProvider`): reads the JSON in the `data-page` attribute of `#app` (anime, tracker ids, episodes, and the embed page of the episode of the URL), then the `window.downloadUrl` of the embed page. The file name comes from the `filename` query parameter, the video name, or the last URL segment, with spaces turned into underscores. As on AnimeWorld, it returns the episode of the URL, or every episode with `all`, or the chosen ones with `episode_urls`. Each episode other than the one of the URL costs two requests: its page and its embed page.
  - **Languages:** an episode has one video per language (the original one with Italian subtitles, the Italian dub), and the last segment of a page URL is the id of the **video**: `/anime/<anime id>-<slug>/<video id>`. Only the episodes that have the language of the URL are listed, each with the page of that video. An anime page has its subtitled and its dubbed episodes, unlike on AnimeWorld, where they are two pages.
  - **Long series:** a page has a group of 120 numbers (`loadedEpisodes`: `start`, `tab_size`, `total`, `offset`) with the episode of the URL. The other groups are read from `/api/anime/<anime id>/episodes?start=<first number>`, one request each, only for `all`, for a choice of episodes and for the list alone.
  - **Address:** `https://animeunity.cv` (`config/packages/anime.yaml`). The site changes domain from time to time, but the page paths stay valid: it finds a page from the video id alone, and redirects when the anime id or the slug is an old one (checked on 2026-12-26 with the paths stored by downloads made on the former domain). For this reason the URL regex also accepts the former domains (`.so`, `.to`): the page is always read on the configured address.

**The list alone:** `listEpisodes(pagePath)` reads one anime page (and the other groups of a long series on AnimeUnity) and gives its episodes (`ProviderEpisode`: number, page URL, whether it is the episode of the URL) and the tracker ids of the anime (`ProviderEpisodeList`), without resolving any download link. `scrapeEpisodes()` starts from the same list, so the page is parsed in one place. A page without episodes gives an empty list; `partial` says that the anime has other episodes, which the page has in another language only (AnimeUnity). The missing episodes (§6.11) use it.

**The latest episodes:** `fetchLatestEpisodeUrls()` gives the page URLs of the subtitled episodes published last, oldest first. AnimeWorld: the "sub" tab of the home page (`data-name='sub'`). AnimeUnity: the list "Ultimi episodi" of the home, as its "Sub" button loads it (`/api/home/latest-episodes?language=sub`, the last 20 videos that are not dubbed in Italian).

Each episode becomes a `ScrapedEpisode`: provider, page URL, provider episode number, download URL, provider file name, tracker ids, and the page URLs of the same episode in the other languages (AnimeUnity). **An episode whose link cannot be resolved is still returned**, without URL and file name and with the reason in `getLinkError()`: one episode announced before its file is online never hides the others. An unreachable or unparsable anime page fails the whole scrape. So does a network error while a link is resolved: the node service (AnimeWorld), or the page or the embed page of an episode (AnimeUnity), does not answer or answers with an error.

`resolveEpisodeFile(episodeUrl)` gives a fresh link and file name for one episode page; the worker uses it for retries (links expire).

### 4.3 Library guard and download locks (`AnimeLibraryGuard`)

Two kinds of Symfony locks (`LOCK_DSN`, flock files in `/tmp`, shared by php-fpm and the Supervisor workers):

- **The guard** (`anime.library`) serializes everything that decides where a file is or which name it has: creating downloads, a worker starting and finishing a run, manual retries, cancellations, deletions, provider switches, season folder creation and deletion. Workers and commands wait for it; web requests wait at most 5 seconds and then answer **409** ("another operation on the anime library is running"). It is re-entrant inside one process. Network calls (scraping, link renewal) always happen outside it.
- **A download lock** (`anime.download.<id>`) is taken by the worker, holding the guard, and kept for the whole `yt-dlp` run. `yt-dlp` inherits it: if the worker dies, the lock stays held until `yt-dlp` ends too, so nobody touches a file still being written. Download locks are taken or probed only while holding the guard (with flock, a probe takes the lock for an instant; outside the guard it could make a worker believe someone else is downloading).

**Why flock.** Keep `LOCK_DSN=flock`. The site and the workers run on one server, and the kernel frees a lock when the last process that holds it ends, so a free download lock means that the download was interrupted. A Redis lock has an expiry, to renew during the whole download: a missed renewal would show a running download as interrupted, and the lock of a dead worker would stay until its expiry. The files are in `/tmp`, so PHP-FPM and Supervisor must see the same one ([server guide](../../docs/SERVER_SETUP_AND_DEPLOY.md#27-configure-supervisor-services)).

**Running or interrupted.** A `downloading` download is *running* while some process holds its lock, and *interrupted* otherwise (its worker died). A `cancelled` download counts as running too while its lock is held: its worker has not stopped `yt-dlp` yet (§4.15). `EpisodeDownloadManager::isRunning()` adds one exception for the deploy that introduced the lock: an attempt without `worker` was started by an older worker that took no lock, and counts as running for 30 minutes after its start.

**Pending operations.** While a season folder operation is left half done, taking the guard fails with `AnimeLibraryRecoveryNeededException` (a 409 for web requests) until its recovery runs (§6.4). Only the recovery itself, a worker recording the result of a run already started and the read-only lock probes (the download detail, the running counter) skip this check.

**Release.** When a process releases the guard (its outermost run), `AnimeLibraryGuardReleasedEvent` is dispatched: the live download updates collected holding it go out then (§4.11). A listener that fails never hides the result or the exception of the operation.

The file managers (`/api/files` and `/api/film-files`, §10), and the worker that copies and extracts their files, are outside the guard: they take no lock and do not know the download records, so an admin who moves or renames files of a series by hand does it at their own risk (the library check finds them again, §8).

### 4.4 Creating downloads (`EpisodeDownloadManager::processDownloadRequest`)

The page is scraped first, outside the guard: only the episode of the URL, or every episode of the page with `all`.

**A choice of episodes** (`episode_urls`, the "Add download" preview, §4.10): only those episodes of the page, given by their episode URL (relative, as the provider gives it, compared exactly). Every episode of the page is looked at (`all` does not matter), and the providers skip the others **before resolving their download link** (one node service request per AnimeWorld episode); the manager checks the choice again for any provider that would return more. An empty list is refused (422). The command, the 5-minute check and the socket never send a choice.

Then, holding the guard, for each scraped episode:

1. **Trigger tracker.** With `filter` (the default), it is a scraped tracker id found in the list cache; if none is, `CacheAnimeNotFoundException` is raised (the API answers 400). When the ids of both trackers are found, it is the one the series already uses: the first with a season folder or an accepted download, else the first of the page (MyAnimeList). Without `filter`, it is simply the first scraped tracker. Every scraped tracker is stored in `anime_episode_download_tracker`; the trigger one has `is_trigger = 1`. A **series** is a trigger tracker + id: only the trigger tracker counts, everywhere.
   **Automatic downloads** (`AutomaticDownloadFilter`). A request with `filter` that is not `manual` must also pass this check: the anime is in the cached list of the **main tracker**, with one of the statuses chosen for that tracker in the Settings page (§11; "watching" and "plan to watch" until an admin changes them). Else `AutomaticDownloadRefusedException` says which status the anime has, or that it is not in that list (the API answers 400). The 5-minute check logs the reason at the info level and records the page as handled, as for an anime in no list: it does not come back when the status changes later. "Add download" or "Download missing" (§6.11) gets the episodes left behind.

   The episode must also be of the main provider ("Only the main provider downloads automatically" below). Else the same exception says so (400 too), and no download is recorded. A request with `manual`, or without `filter`, skips both checks.

   The check of the list only accepts or refuses: the main tracker does not choose the trigger tracker. A series keeps its season folder and its downloads when the main tracker changes, or when the list of the other tracker gets the anime later, as long as the anime stays in the list it started from. With `filter`, an episode gets the same trigger by hand and automatically.
2. **One provider per series.** The series follows the provider of its most recently *accepted* download (`accepted_at`, or the creation time for downloads recorded before it existed). An episode from another provider is recorded as `rejected_provider` (no folder, no file, the reason on its attempt), logged as a warning, and not queued; the same refused page is never recorded twice. "Switch provider and download" accepts it (§4.7).
   The exception is an automatic download of the main provider: it is accepted, and the series follows the main provider from then on. The episodes that the series already has from the other provider are not downloaded again (step 4).
3. **The same episode is never recorded twice.** An accepted download of the same series, same provider and same provider episode number ("07" = "7", "7-8" = "7_8") is the same episode when it also comes from the same anime page (the page URL without its last segment) or has the same provider file name: AnimeWorld sometimes republishes an episode with a new link, or moves an anime to a new page, but may also split a series on two anime pages whose numbering restarts (part 2, episode 1), which are different episodes. The subtitled and the dubbed episode are different episodes too, also on the same anime page (AnimeUnity): the scraped episode has the page URLs of its other languages (`getOtherLanguageUrls()`), so a download of one of them is recognised also while it waits for its link. A download whose page the site has replaced is recognised by its file name: only the one of the subtitled episode has `_SUB_`. The same page URL is always the same language. Without trigger tracker, the same page URL is the same episode. Instead of a new record:

   | Existing download | Same page URL | New page URL (republished) |
   | :--- | :--- | :--- |
   | `error_downloading`, `error_starting` or interrupted | retried | retried with the new page |
   | `created` (queued) | `already_queued` | retried with the new page (the old message becomes stale) |
   | `cancelled` | retried by hand, `cancelled` by an automatic download (§4.1) | the same, with the new page |
   | `downloading`, running | `in_progress` | `in_progress` (the 5-minute check will see it again) |
   | `completed`, file on disk | `already_downloaded` | `redownload`: downloaded again, the file is replaced at the end |
   | `completed`, file missing | retried | retried with the new page |

   **A download marked as removed** in the library check (`removed_at`, §8.8), completed or failed and whose file is still gone, is the exception: the same episode arriving again is answered `already_downloaded` ("Marked as removed…") and is not queued; only its page and link are updated (and the partial files of the old page deleted), so that a later "Redownload" uses the newest page. While a redownload of it is queued or running (`created`, `downloading`), or when its file is back on disk (a stale mark), the normal rules apply.

   **A cancelled download** is stopped on purpose too, so an automatic download (the 5-minute check, or the external program through the API, §4.1) never queues it: it answers `cancelled`, and only its page and link are updated, for a later "Retry". "Add download" on the site and the console are requests by hand, so they queue it again. While its worker still stops (§4.15), the answer is `in_progress`.

   **After a provider switch** both rules hold for the new provider too (`stoppedOnPurpose()`): when the episode has a cancelled download, or one marked as removed, of the provider the series left, an automatic download gives the same answer and changes nothing. A cancelled dubbed download does not stop the subtitled episode. A request by hand and "Switch provider and download" replace a cancelled or failed one (step 4). A completed one marked as removed is not replaced: it still counts as downloaded.

   A retried or republished download keeps its file name and its provider originals (`original_episode`, `original_file`), even if the republished file has another provider name: only its page and its link change. One recorded without a link gets its file name from the new scrape, and becomes `rejected_collision` if that name belongs to another download. When the page URL changes, the partial files of the download (`.part`, `.ytdl`, a half-done redownload) are deleted first: resuming them with the new file would splice two different files.
4. **After a provider switch.** If the episode exists with the provider the series left: completed, queued or running, nothing is done (`already_downloaded`, `already_queued`, `in_progress`); failed, waiting for its link, cancelled or interrupted, it is retired, unless an admin stopped it and nobody asks for the episode now (step 3). A retired download gives way to the new provider (it becomes `rejected_provider` with no folder and no file, its pending automatic retry goes stale and its partial files are deleted) and the episode is downloaded with the new provider. A failed download whose complete file is still on disk (a failed redownload) is never retired: the episode counts as downloaded. A `rejected_provider` download of the episode from the new provider is accepted instead of recording a new one.
5. **New download.** `AnimeFolderResolver` reads the season folder of the trigger tracker fresh from the database (library, folder and offset; else `ANIME_TEMP_FOLDER` of the series library, offset 0) and `EpisodeNumberCalculator::compute()` gives the episode string, the numbers and the file name (§5). The download records the library of its folder. A film of the films library is downloaded straight into its "Title (Year)" folder; a part of a film in parts gets its part name, N its position among the accepted downloads of the series (the ones of the batch included, the ones marked as removed left out; when the provider episode of one of them is not a number, the part keeps its provider name: §6.10). An offset that makes a number negative raises `InvalidEpisodeNumberException` (the API answers 400).
   - **A part name already on disk without a record** (the file left by a deleted record, §4.15): the part keeps its provider name. `yt-dlp` would otherwise keep that file, which may be another part of the film, as this one. The films library must be there for this check: without its disk the episode waits (§6.10).
   - **Collision:** if another accepted download already uses exactly that library, folder and file (compared byte for byte, because the database collation ignores case and the filesystem does not), the episode is recorded as `rejected_collision`, with no folder and no file; the same refused page is never recorded twice.
   - **No link yet:** recorded as `error_starting` (folder set, no file) and an automatic retry is scheduled (§4.6).
   - Otherwise it is recorded as `created`, with `accepted_at` set, and queued.
6. **Queue.** With `save` (the default), everything is flushed and the queued attempts are dispatched as `EpisodeDownloadMessage(attemptId)` on `anime_episode_download` (new downloads delayed by `delay` seconds, automatic retries by their own delay). `original_episode` and `original_file` always keep the provider values.

**Outcomes** (`EpisodeDownloadOutcome`): `created`, `waiting_link`, `retried`, `redownload`, `already_queued`, `already_downloaded`, `in_progress`, `cancelled` (the answer of a cancellation, and of an automatic download for a cancelled one), `rejected_provider`, `rejected_collision`.

**Results** (`EpisodeDownloadResult`): the outcome, the download it concerns, the message and, for the episodes of a request:
- the scraped episode URL and number, which are the key of a row of the "Add download" preview (a new download has no id yet, and the download of a result may be another record, e.g. "Already handled with …");
- the downloads of the old provider that this episode retired (step 4);
- for an episode that gets a file (`created`, `waiting_link`, `retried`, `redownload`: `EpisodeDownloadOutcome::writesFile()`), whether the anime has no season folder, so the file goes to the temp folder (null for the other outcomes and without a trigger tracker).

A provider switch (§4.7) answers the same kind of result, with the downloads it retired and no page episode.

**Which outcomes can be chosen in the preview** (`isSelectable()`, `isSelectedByDefault()`): `created`, `retried` and `waiting_link` start chosen. `redownload` (it replaces a complete file) and the two refusals (saving records the refusal, which "Switch provider and download" starts from) can be chosen but do not start chosen. `already_queued`, `already_downloaded` and `in_progress` cannot be chosen: nothing would happen.

**A preview** (`save: false`) computes the outcomes under the guard but never flushes, dispatches or deletes anything. The `download` it answers shows the simulated state (an existing failed download appears queued again): the outcome is what counts.

**The 5-minute check** (`checkNewEpisodes()`) reads the latest episodes of the site of the main provider (§4.2), skips entries already in `anime_episode_release` (unique on page URL + provider) and handles each new entry on its own: scrape, then the steps above. An entry is recorded in `anime_episode_release` once handled, also when the anime is not in the lists or its offset is invalid (logged as an error). It is **not** recorded, so the next run tries it again, when its page cannot be reached or parsed, or when the same episode is being downloaded right now. An episode whose download an admin deleted is left out, without a result, as in every automatic download: see §4.15. When the list itself cannot be read, the run ends with a warning in the log.

**Only the main provider downloads automatically** (`AnimeSettings::mainProvider()`, AnimeWorld unless the Settings page says otherwise), so an episode never comes twice, once from each site:
- **The other site** is not read by this check. Its episodes are for "Add download".
- **The external program** sends the pages of AnimeWorld. When AnimeWorld is not the main provider, its requests answer 400, and nothing is recorded (`checkMainProvider()`).
- **When the main provider changes**, the next run reads the new site. A series that has downloads of the old one continues from the new one (step 2). An episode is recognised by its provider number: the completed, queued or running ones stay as they are, and a failed one is downloaded from the new site (step 4). Two sites that number the same episode differently (one double episode "7-8" and two single ones) are not recognised.
- **The older episodes** that are not in the latest ones of the new site are for "Add download" or "Download missing" (§6.11).

### 4.5 Worker (`EpisodeDownloadMessageHandler`)

1. **Link (outside the guard).** If the message's attempt is no longer the latest one of its download, or was cancelled, nothing happens. A retry, a resumed download or a download without link gets a fresh link from the provider; the first attempt uses the one just scraped.
2. **Claim (holding the guard).** Everything is read again from the database. The attempt must still be the latest one and not have run yet; then, by download state:
   - `completed`, `cancelled` or rejected: nothing;
   - `downloading` and running: the same attempt is checked again in 10 minutes (another worker, or a `yt-dlp` left running by a dead worker: its result is recorded once it ends; a duplicate check is harmless);
   - `downloading` and interrupted: if the file is complete on disk (no `.part`, `.ytdl` or redownload file next to it) and the download was never completed before, it is recorded as completed; otherwise the download resumes (`yt-dlp` continues the `.part`, or the redownload's temporary file). A redownload is never taken as finished from the old file;
   - `created`, or `error_*` with this attempt being a scheduled automatic retry: it starts.

   A link failure records `error_starting` (no link on the page yet: hourly retries) or, when the provider or the node service could not answer, `error_downloading` (retries after 5, 15, 45 minutes). A download without a file name gets it now, from the fresh link (with the same collision check as §4.4). If the download lock is held by another process (a `yt-dlp` left running), the message is sent again in 60 seconds. Otherwise the worker takes the download lock, records `downloading`, the start time and its `host:pid` on the attempt, and releases the guard.
3. **Download (without the guard).** `YoutubeDlDownloader` runs `yt-dlp` into `folder` under the root of its library (`ANIME_BASE_FOLDER`, or `ANIME_FILM_FOLDER` for a film), with fragment retries and unavailable fragments skipped. Its progress is read from the raw output by `YtDlpProgressParser` (§4.13), then published for the pages and logged, at most once per second. When a completed download is downloaded again and its file exists, `yt-dlp` writes `.redownload-<id>-<file>` instead: the old file stays until the new one is complete. Every 2 seconds the worker asks the database whether its attempt was cancelled, and stops `yt-dlp` if it was (§4.15).
4. **Result (holding the guard).** On success the temporary file (if any) replaces the old one and the download and attempt become `completed`; a removed mark (`removed_at`, §8.8) is cleared, the file is back (the same in `markCompleted()`, used when an interrupted download had already finished). On failure they become `error_downloading`, with the error message and trace on the attempt, and the next automatic retry is scheduled. A cancelled attempt whose `yt-dlp` was stopped is not a failure: its partial files are deleted, and nothing else changes. Then the download lock is released. If the result cannot be recorded (the move fails, the database connection dropped), the attempt is checked again in 5 minutes through the resume path. A season offset that makes the episode negative, found when a link arrives, records `error_starting` without automatic retry.

`yt-dlp` defaults matter: it **resumes** an existing `.part` file, and when the final file already exists it **skips the download**, which is then recorded as `completed`.

### 4.6 Retries

**Automatic** (`DownloadRetryPolicy`): after a failure, the worker (or the creation of a download without link) adds a new attempt with `retry_index` n and `scheduled_at`, and dispatches it with a Messenger `DelayStamp`. The download keeps its error state meanwhile; the table shows when the retry is due.

| Failure | Retries |
| :--- | :--- |
| `error_downloading` (`yt-dlp` failed) | 3, after 5, 15 and 45 minutes |
| `error_starting` (no download link yet) | 24, one per hour |

The count is per streak: the latest attempts that failed the same way, back to the first attempt or a manual retry (`retry_index` 0). A different failure starts its own schedule; 30 automatic attempts in a row stop in any case. A newer attempt (a manual retry, a republished page) makes a pending automatic retry stale.

Messenger's own retry is disabled (`retry_strategy.max_retries: 0`; without it Symfony would retry 3 times): a message failing with an unexpected error goes to `anime_episode_download_failed` and its download stays where it was: the super admins see it in the **Background jobs** admin page (`/admin/background-jobs`), with its error, and can send it back to `anime_episode_download` or delete it (deleting it does not change the download). Nothing tells them about a new one: open the page now and then. On the server, `bin/console messenger:failed:retry --transport=anime_episode_download_failed` handles these messages in the console instead. `redeliver_timeout` is 30 minutes, above the longest download: the Doctrine transport hands a message to another worker only when its worker died, and that worker then resumes the interrupted download.

**Manual** (`POST /api/downloads/{id}/retry`, `retryDownload()`): refused (409) while the download is running (or a cancelled one is still being stopped) and for rejected downloads. An interrupted download whose file is complete is just recorded as completed. Otherwise the download goes back to `created` with a new attempt (`retry_index` 0) and is queued; the worker renews the link. Nothing is deleted: a completed file is replaced only once the new one is complete (outcome `redownload`), and a `.part` is resumed.

### 4.7 Switching provider (`POST /api/downloads/{id}/switch-provider`)

Only for `rejected_provider` downloads ("Switch provider and download"; the detail shows the button on every one of them and the server gives the reason when it refuses). Refused (409) when the same episode is already queued, running or downloaded with another provider, or when its computed file belongs to another download (400 for a negative episode). A failed, waiting, cancelled or interrupted download of the episode with the old provider is retired (§4.4 step 4). Otherwise the download gets its folder and file name from the season folder (read fresh), `accepted_at` = now, a new attempt, and is queued: from then on the series follows this provider, and episodes of the old one added by hand are refused. When this provider is not the main one, the series goes back to the main provider with the next episode that it publishes (§4.4). Files already downloaded stay where they are.

### 4.8 States

| State | Meaning |
| :--- | :--- |
| `created` | Queued, not started |
| `downloading` | Claimed by a worker: running while its download lock is held, interrupted otherwise |
| `error_starting` | No download link yet; an automatic retry looks for it every hour for a day |
| `error_downloading` | `yt-dlp` failed; the attempt has the error; automatic retries after 5, 15, 45 minutes |
| `cancelled` | Stopped by an admin (§4.15): only "Retry", or asking for the episode again, starts it |
| `completed` | The file is in place |
| `rejected_provider` | Refused: the series follows another provider (§4.7) |
| `rejected_collision` | Refused: its file name belongs to another download |

Attempts use the same states. Each attempt also stores `retry_index`, `scheduled_at` (automatic retries) and `worker` (`host:pid`), and attempts are ordered by id.

### 4.9 Workers under Supervisor

The 6 `anime_episode_download` workers (`--limit=1 --time-limit=3600`) use the `messenger-download` program type ([`scripts/supervisor/messenger-download.conf.tpl`](../../scripts/supervisor/messenger-download.conf.tpl)): a stop or restart sends SIGTERM to the worker only, which finishes its running download and exits; after 30 minutes (`stopwaitsecs=1800`) the final SIGKILL reaches the whole process group (`killasgroup`), so no `yt-dlp` is left running without its worker. `stopasgroup` stays off: it would send SIGTERM to `yt-dlp` at once and abort the download. After deploying, apply it with `sudo scripts/setup-supervisor.sh`.

### 4.10 In the site (Downloads tab)

- **Layout** (every page of the site): the pages use the CoreBundle `PageBody` and `usePageGap` ([guide](../../docs/CREATING_A_BUNDLE.md#53-layout-of-the-pages)). On a phone there are 8 px around the cards and between them, and a table shows no description under its title.
- **Table** (`downloads/DownloadsTable.jsx`): which episode of which anime, what happened, and when. The latest download comes first, also when the sorting is cleared.
  - **Columns:** Anime, Episode, State, Completed, Started, Folder; Provider from 1600 px. The settings of the table add the others: Provider, Tracker, Attempts and ID (its filter finds the "download #123" of a message). On a phone the episode is under the title, and its column is hidden. The table reads the width of the window when it opens. The filter of Episode compares the first number of the episode (7 for "7-8"); a text ("OVA") has none.
  - **Anime:** the title of the trigger anime in the cached list, with a text filter. An anime that is no longer in the list reads "MyAnimeList #63053 (not in list)": the filter "Is empty" finds them. A download without a trigger tracker shows its file name. The episode URL is only in the detail.
  - **State:** one tag per state (`error_starting` reads "Waiting for Link", the two rejections "Rejected (Provider)" / "Rejected (Collision)"). Under the tag: when the pending automatic retry is due, and the last error on one line. The tooltip of the tag has both in full.
  - **Menu of the row** (admins): "Season folder...", "Cancel download" for a download that can be cancelled, and "Delete" (§4.15).
- **Add download** (a drawer on the right, `downloads/DownloadAddDrawer.jsx`, admins only; 70% of the screen and at least 1300 px wide, the whole width on a phone, resizable from its edge, each opening starting again at that width): the URL, "All episodes of the page" and "Only anime in my lists". "Preview" is mandatory: it reads the page without saving and lists one row per episode (provider episode, episode after the offset, folder, file, outcome and reason; a redownload warns that it replaces the file; retired downloads are named). Rows that can be chosen have a checkbox (initially the ones that would be queued); when the anime has no season folder an alert says the files go to the temp folder, with "Associate folder", after which the preview runs again. "Download (N)" asks for a confirmation with the summary, then saves only the chosen episodes (`episode_urls`) and shows the real outcomes; chosen episodes the page no longer has are listed (`missing`). The preview is out of date, and "Download" disabled until it runs again, when the URL or a switch changes, when the library changes (a season folder change or a recovery) or when a download is retried or switched to another provider from a detail. A new preview replaces one still running; at most 500 episodes per download. A preview resolves the link of every episode it reads: with all the episodes of a long series it can take a while. On AnimeUnity "All episodes of the page" means the ones in the language of the URL (§4.2).
  - **With the episodes already chosen** (`prefill`: `{url, episodeUrls, label, note}`): "Download missing" (§6.11) opens the drawer with the page and its missing episodes. The preview runs at once, only for them (`episode_urls` with `save` false: only their links are resolved), and lists as missing the ones no longer on the page. The switch "Only the missing episodes (N)" goes back to the normal choices when turned off; another URL does the same. More than 500 episodes are cut to the first 500, and the drawer says so. Nothing is downloaded before "Download (N)" and its confirmation, as always.
- **Live** (§4.11, `downloads/live/`):
  - **Counter:** the "Downloads" menu item shows how many downloads run right now (a small tag with a spinning icon and the number, nothing at 0), on every Anime page.
  - **Rows:** the table reloads its rows by itself when downloads change (a silent reload through the `reloadSignal` of the CoreBundle `RemoteTable`: same page, filters and sorter, no spinner).
  - **Progress:** a `downloading` row shows a progress bar under its state, with the speed and the time left ("frag i/n" when only the fragments are known; "~" before an estimated total in the tooltip). A row has no bar until its first progress update: an interrupted download must not look alive. The detail shows a bigger bar, the total, the speed, the time left and the fragments, indeterminate while it waits for the first update, and reloads when its download changes.
  - **Notifications:** for admins, a download that gives up shows a notification (the anime title, the episode, the state and the error) with "Open", which opens its detail.
- **Removed:** a "Removed" tag when the download is marked as removed in the library check (`removed_at`, §8.8).
- **Films library:** a download in the films library has a "Films" tag before its folder in the table, and its detail says "Folder (films library)" (§6.10).
- **File on disk:** for completed downloads, the table and the detail show "File missing", "Partial" (only pieces of a download) or "Library unreachable" (`file_status`, §8.6); when the file is there, the detail shows "On disk" and the table shows nothing.
- **Detail:** a drawer (§4.14) with the state (or "Interrupted" when `interrupted`), the provider episode and file when they differ, the attempts, the next automatic retry ("Next retry", with its number in the tooltip), the worker and the last error. "Retry" ("Redownload" for a completed download) is disabled while the download runs and for rejected downloads; "Switch provider and download" appears for `rejected_provider` only. "Cancel download" appears for a queued, waiting, running or interrupted download, and "Delete" is disabled while the download runs (§4.15). All of them show the outcome, then the detail reloads, or leaves the drawer after "Delete" (§4.14); errors (409) show the server message and make the recovery banner check again.

**Page and Mercure:** the page (`IndexController`) adds the Mercure discovery `Link` header and sets the site's one Mercure authorization cookie, with every topic the user may receive from every bundle (see the [CoreBundle Mercure guide](../CoreBundle/src/Service/Mercure/README.md)), the live download topics included (§4.11).

The catalogs of states and outcomes are in `assets/components/downloads/downloadCatalogs.jsx`. Every API error meant for the user is an `AnimeUserFacingException` (`UserFacingHttpExceptionInterface`), so its message reaches the page also in production.

### 4.11 Live downloads (Mercure)

The Anime pages see the downloads change and progress without reloading. Everything goes through private Mercure updates on two topics (`Service/Live/AnimeTopics`), which `AnimeTopicProvider` puts in the site's one Mercure cookie (see the [CoreBundle Mercure guide](../CoreBundle/src/Service/Mercure/README.md)):

| Topic | Who | Updates |
| :--- | :--- | :--- |
| `https://anime.valdi.ovh/downloads` | `ROLE_USER_ANIME` | `{type: "changed", ids}` and `{type: "progress", id, percent, total, estimated, downloaded, speed, eta, fragment, fragments, finished}` |
| `https://anime.valdi.ovh/downloads/failures` | `ROLE_ADMIN_ANIME` | `{type: "failed", id, state, episode, file, title, error}` |

The app opens one connection (the CoreBundle `LiveProvider`, in `App.jsx`): for everyone with the topic of the downloads, and for the admins also with the one of the failures and the one of the operations (§3.1). `DownloadsLiveProvider` listens to it for the downloads. The connection opens once `/api/me` has answered, because the topics depend on the role. Without a hub, or when the user cannot be loaded, there is no connection: the running counter is then read every 10 seconds, and there is no progress.

**"changed": every change of a download, without calls in every place.**
- `DownloadChangeCollector`, a Doctrine listener, collects the downloads that a flush inserts, updates or deletes, and the downloads of the attempts and tracker rows that change. Only a successful flush counts. This covers every place that changes a download: worker, manager, home check, socket, season folder operations and their recovery, Relink, removed marks, cancellations and deletions.
- `DownloadEventPublisher` sends **one** update per batch, with the ids sorted. It only means "read these downloads again", so a duplicate is harmless.

**When the updates go out:** only once the work is committed and the library guard is free, so no network call is ever made holding the guard.
- **Web request:** at `kernel.terminate`, after the response is sent.
- **Console command or worker:** when the guard is released (the outermost run, through `AnimeLibraryGuardReleasedEvent` and `DownloadLiveListener`). A download claimed by the worker shows up as running at once, not when `yt-dlp` ends.
- **Catch-alls:** `console.terminate` and the end of every Messenger message.

**Progress:**
- The worker publishes the `yt-dlp` progress of a running download at most once per second (the last line always), outside the guard, and logs it at the same pace.
- Nothing is cached: a page that opens sees the progress at the next update, within a second.

**Failure notifications.** A download that **gives up** is told to the admins:
- no automatic retry left, or none wanted (a negative episode number);
- refused for a file collision in the worker.

The worker queues it once the failure is saved. A cancelled download sends no notification. Downloads created already refused by the home check or the socket send no notification: they show in the Downloads page (user decision).

**Running counter.** `GET /api/downloads/live` → `{running}`: the downloads in state `downloading` whose lock a process holds, so an interrupted one does not count. It is `null` when the library guard stays busy for 2 s, and the page then keeps the value it had. It probes the locks only, so a pending season folder operation does not block it.

**A hub that is down never fails anything:**
- the hub has short timeouts (2 s without data, 3 s in all);
- every error is caught and logged;
- after 3 errors in a row it stays quiet for 60 s.

The pages resynchronize by themselves (a counter that moves without an update reloads the rows). Only the progress is ever skipped on purpose (after 3 errors in a row, for 60 s; after a publish slower than 1 s, for 10 s); "changed" and "failed" are always tried.

### 4.12 Known limitations

- **Live updates:**
  - A live "changed" update does not mark an open "Add download" preview out of date: only a retry, a switch, a cancellation or a deletion from the site does.
  - A notification of a download that gave up stays until it is closed.

- The address of a provider is in `config/packages/anime.yaml`: when a site changes domain, a release is needed.
- The file managers are outside the guard (§4.3).

### 4.13 Progress of `yt-dlp` (`YtDlpProgressParser`)

The `yt-dlp` wrapper (`norkunas/youtube-dl-php`) has its own progress expression, which wants the size right after `~`. `yt-dlp` right-aligns an estimated size (`of ~ 350.00MiB … (frag 10/80)`), so the lines of fragmented (HLS) downloads never matched, and those downloads had no progress at all, not even in the log.

`YoutubeDlDownloader` therefore reads the raw output through the wrapper's `debug` callback, and `YtDlpProgressParser` turns it into `Model/DownloadProgress`. It reads every format of `report_progress()` in `yt-dlp`:
- direct downloads;
- estimated sizes with fragments;
- `N/A` and `Unknown` values;
- the size downloaded only;
- the percentage only;
- the final `100% … in` line.

Without a percentage but with fragments, the percentage is fragment / count. The output comes in chunks, and `yt-dlp` may separate its updates with `\r`, so the parser keeps the end of a chunk until its line is complete.

### 4.14 Detail views (all tabs)

Every detail of the anime pages opens in one drawer on the right, mounted once above the routes (`assets/components/detail/DetailDrawerProvider.jsx`): about 900 px on a desktop, resizable from its edge, the whole width on a phone. A page opens a detail with `openDetail({type, tracker, id})`, where `type` is `download`, `season_folder` or `list_anime`.

- **Shared shell:** the drawer and the layout of a detail are the CoreBundle ones (`@CoreBundle/components/detail/DetailDrawer`), also used by the book details of the BooksBundle: `DetailDrawer` (the drawer, with Back and Close given by the provider), `DetailLayout` (header and scrolling body), `DetailDescriptions`, `DetailSection`, `OneLine` and `CopyableValue`. What is specific to the anime pages stays here: the stack of the details and the "library changed" signals (`DetailDrawerContext`, `useDetailDrawer()`), and the season folder dialogs a detail opens (`useDetailHost()`).

- **One drawer at a time:** a detail opened from inside another replaces it and keeps it on a stack; "Back" shows the previous one again (loaded again). Closing the drawer clears the stack; moving to another page closes it.
- **The tracker is explicit:** a season folder opened from a download uses the download's trigger tracker, whatever tracker the page shows.
- **Header:** title, state tags, and under them the actions as small buttons with icon and text (primary for the main one, red for delete). Paths and URLs are on one line, cut with an ellipsis and copyable.
- **Values:** one bordered table (`DetailDescriptions`) whose columns follow the width of the table, not of the screen, also while the drawer is resized: one column under 720 px (a phone, a narrow drawer), two from there (the 900 px of the drawer when it opens), three from 1100 px. Dates, numbers, tags and the worker never wrap when there is more than one column. The items marked `wide` (titles, tracker links, paths, URLs, the last error) take a whole row, and titles and errors wrap at the spaces. A title that has to be read from a tracker page is asked for once per open detail (`useAnimeTitleRequests()`), also when a resize moves its link to another row.
- **Download** (`downloads/DownloadDetail.jsx`): see §4.10. The title is the trigger anime (its title in the cached list, else the one read from the tracker page) and the episode; the folder of the anime's season folder opens its detail.
- **Season folder** (`season-folders/SeasonFolderDetail.jsx`, `GET /{tracker}/season-folders/{id}/details`, `SeasonFolderDetails`): title, tracker link, folder and offset; "Edit" and "Delete" (admins); the other season folders of the same tracker in exactly the same folder (compared byte for byte: the database collation ignores case) with their offsets, each opening its detail; the `.plexmatch` of the series folder: `present` with its content (bytes that are not UTF-8 shown as "?"), `missing` (also when it is a symbolic link, which is never read), `unavailable` (the season folder is at the library root or in the temp folder: no series folder) `unreachable` (the library cannot be read, so nothing is known) or `not_used` (a film: the detail then has no `.plexmatch` section); the missing episodes of the folder, with "Download missing", "Retry" and "Redownload" for admins (§6.11; not for a film); the downloads the season folder applies to (the ones whose trigger tracker is this anime): how many in each state and the latest 50, each opening its detail. Nothing here takes the library guard: a `.plexmatch` written at the same moment may show its old content.
- **Anime** (`list-anime/ListAnimeDetail.jsx`): status, type, titles, nsfw, whether it is airing, the episodes watched and the score (§3); "Associate folder" / "Edit association" (admins) and the season folder, which opens its detail; its missing episodes, with the same actions as in the season folder detail (`GET /{tracker}/anime/{id}/missing-episodes`, §6.11; not for a film nor for an anime that is not downloaded automatically); the downloads of the anime whatever tracker triggered them (`GET /{tracker}/anime/{id}/downloads`).
- **Season folder dialogs from a detail** (create/edit and delete) are drawers of their own, opened above the detail and never inside it (inside, the confirmations would open behind it); closing them shows the detail again.
- **"Add download" from a detail** (`openDownloadAdd(prefill, returnTo)` of `useDetailHost()`, used by "Download missing") is a drawer next to the detail one too, above it. A download opened from its rows must come out above it in turn: the detail drawer, which is below, is built again (a new key), with its stack, so "Back" still goes to the season folder or the anime. Closing that detail shows "Add download" again, and closing "Add download" shows the detail it was opened from (opened again when it was closed meanwhile). Closed after a download, or replaced by a new one while still open below a detail, it bumps `downloadsVersion`. Moving to another page closes both.
- **Library changed:** after a season folder is created, edited or deleted, and after a recovery, the open detail, the tables and the Library check page know the library changed (`libraryVersion`): they reload, and the library check report is marked out of date. A deleted season folder or download leaves the drawer: the previous detail shows again, or the drawer closes. A recovery refused because the library is busy (409) changes nothing: only the banner checks again. A retry, a provider switch or a cancellation from a detail, a deletion, and "Add download" opened from a detail and closed after a download, bump `downloadsVersion`: an "Add download" preview is marked out of date, the season folder and anime details load their missing episodes again, and the Season folders and List Anime tables reload their rows silently, as the Dashboard does (§12); the downloads table reloads its rows silently too, at once and after the live "changed" update (§4.11), keeping its page and filters.
- **Recovery banner** (`season-folders/pendingOperation.jsx`, `usePendingOperation()`): the Dashboard, Downloads, Season folders and Library check pages show the operation left waiting for its recovery (§6.4), with "Run recovery" for admins only. It checks again when the page opens, after a failed season folder operation, after a 409 of a retry or a provider switch, and when the detail drawer closes. After a recovery the Library check runs again, when a report is shown.

### 4.15 Cancelling and deleting a download

Both are for admins, from the detail of the download or the menu of its row (§4.10), each after a confirmation (`downloads/useDownloadActions.jsx`). Both take the library guard, so a season folder operation waiting for its recovery refuses them (409), like a retry.

**Cancel** (`POST /api/downloads/{id}/cancel`, `EpisodeDownloadManager::cancelDownload()`): the download and its latest attempt become `cancelled` at once. What happens next depends on the download:

| Download | What the cancellation does |
| :--- | :--- |
| Queued (`created`), or in error with an automatic retry scheduled | Its message is dropped when it arrives, so it never starts and no retry follows. Its partial files are deleted |
| Running | The worker is another process, so the state in the database tells it. It asks every 2 seconds, also while `yt-dlp` prints nothing (`CancellableProcess`). It then sends SIGINT to `yt-dlp` (like Ctrl+C: `yt-dlp` also ends its `ffmpeg`), SIGTERM after 2 more seconds, and SIGKILL after 2 more. It deletes the partial files and releases the download lock |
| Interrupted | Its partial files are deleted. When its file is complete, it is recorded as completed instead, as a retry does |
| Any other | 409: there is nothing to cancel |

- **Not a failure:** no automatic retry is scheduled, and no notification of a failed download is sent.
- **The few seconds before the worker stops:** the download already reads "Cancelled", but its lock is still held. A retry or a deletion answers 409 ("still being stopped"), and a season folder operation sees it as running.
- **A file that was complete:** when `yt-dlp` has the whole file, it is left to finish, and the download becomes `completed`. Stopping the post-processing would leave a broken file.
- **Without the disk** (an interrupted download or a redownload of the films library while its disk is not mounted, which its worker postpones every 5 minutes): it is cancelled all the same, and its partial files stay.
- **A redownload:** the old file stays. The state is "Cancelled" all the same, as after a failed redownload.
- **Partial files** (`discardPartials()`): `.part`, `.ytdl`, `.part-Frag*`, `.info.json` (the wrapper deletes it only at the end of a run) and the temporary file of a redownload. The ones named after the file stay when another download with the same file is running, since it writes them.
- **Afterwards:** "Retry" works as for a failed download. The library check, the relink, the removed mark, the season folder operations and a provider switch treat a cancelled download like a failed one.
- **Limit:** a `yt-dlp` left running by a worker that was killed (§4.3) has nobody to stop it. It goes on to its end, the retry stays refused until then, and its file stays on disk.

**Delete** (`POST /api/downloads/{id}/delete`, body `{delete_file}`, `DownloadDeleter`): removes the record, its attempts and its trackers, and its partial files. A running download is refused (409): cancel it first. A queued one can be deleted: its message finds no attempt and does nothing.

- **The file stays on disk** unless the checkbox of the confirmation is ticked (`delete_file` true). Then it is deleted first, and when it cannot be, nothing is deleted and the answer (409) says why: another accepted download has the same file, it is a symbolic link, the library cannot be read, or the file cannot be removed. A file that is not there is no error. The folder stays, also when it is empty. The confirmation shows the checkbox unless the download is completed and its file is missing: a queued redownload still has its old file.
- **A file that stays is used again.** When the episode is added again and gets the same folder and name, `yt-dlp` finds the file and downloads nothing, and the download becomes `completed` (§4.5). The confirmation says that it may happen: tick the checkbox to get a new copy later. A part of a film in parts is the exception: it gets another name and is downloaded (§4.4 step 5).
- **Without the disk** a record can still be deleted, without its file. Its partial files stay then.
- **No automatic download brings the episode back** (the 5-minute check, or the external program through the API, §4.1): it is left out, without a result. The page of the episode is recorded in `anime_episode_release` as handled, with the provider episode number in `deleted_episode`. The number is for the day the provider republishes the episode: the new page has another URL, but the same anime page. An episode added again by hand, from any provider, has a download, so from then on the usual rules apply.
  - **The other providers** do not bring it back either. The series is recorded too (`deleted_tracker`, `deleted_tracker_id`: the trigger tracker of the download), and an episode of another provider is left out when the series and the provider episode number are the same.
  - **Only for this provider:** deleting a refused download (the episode comes from the provider that the series follows) or a dubbed one (the automatic downloads are subtitled) does not stop the other providers.
  - **Known gap:** an anime that the same provider moved to a new page is not recognized. The series is not enough there: a provider may split a series on two anime pages whose numbering restarts (§4.4 step 3).
- Every deletion is logged on `anime.library`, with the path and whether the file was deleted.
- A file left on disk without its record is a file without record for the library check (§8.4), the missing episodes (§6.11) and the folder suggestions (§6.9).

---

## 5. Episode Numbering (`EpisodeNumberCalculator`)

`compute(originalEpisode, originalFile, offset, part = null)` returns an `EpisodeNumbering` (numbers, episode string, file name, warnings). It always works from the **provider originals**, never from previously computed values, so the same inputs always give the same name. With a `part` (a film in parts, §6.10) the episode stays the provider's and the name is the part name (below).

| Rule | Example |
| :--- | :--- |
| The provider episode number is parsed as a number, a decimal or a range; integer ranges are expanded in `episodes` | `"7-9"` → `[7, 8, 9]` |
| The number of a file **without record** (its name may have been written by hand, §6.9, §6.11) is a range only when it is plausible: at most 100 episodes, none above 10000. Otherwise only the first number counts (`parsePlausibleEpisodes()`; never used to number a download) | `Show_Ep_05-1080p.mp4` → `[5]` |
| The offset is added to every number | `3` + 12 → `15` |
| The episode string writes ranges as first-last | `[19, 20, 21]` → `"19-21"` |
| **Offset 0 keeps the provider file name byte for byte** | `X_Ep_07_SUB_ITA.mp4` stays as is |
| With an offset, the number after the **last marker** of the file name is replaced | `KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4` +12 → `KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4` |
| Digits in the title (like a season number) are never touched | the `3` of `Hitorigoto3` above |
| Markers: `Ep`, `Episode`, `Episodio`, `OVA`, `Special`, `Movie` (any case), after `_`, `.`, `-` or a space, optionally followed by one of them | `_Ep_03`, `_EP03`, ` - Episode 03`, `_OVA_01` |
| Zero padding is kept: the integer part keeps at least its width in the file name | `Show_Ep_13` −12 → `Show_Ep_01`; `Ep_99` +1 → `Ep_100` |
| Ranges and decimals are renamed too | `Ep_07-08` +12 → `Ep_19-20`; `Ep_14.5` +12 → `Ep_26.5` |
| **The provider episode number wins**: the number in the file name is replaced whatever it was | provider episode 13, `…_Ep_49…`, +12 → `…_Ep_25…` |
| OVA, Special and Movie are offset like episodes (Plex/TheMovieDB keep them in season 0, where they shift) | `_OVA_01` +2 → `_OVA_03` |
| A negative result is an error; 0 is valid | page 5, −12 → `InvalidEpisodeNumberException` |

**Parts of a film** (`partFileName(originalFile, part)`, `partNumbers(episodes)`): Plex joins the files of a film only when their names differ by `part<N>` alone, so every part of a film in parts is named from its provider name:

| Rule | Example |
| :--- | :--- |
| The last "marker + number" token (the one `compute()` replaces) is cut out; separators left doubled by the cut become one, none stays at the ends of the name | `Name_Ep_01_SUB_ITA.mp4` → `Name_SUB_ITA…` |
| `_part<N>` goes before the extension | part 2 of `Psycho-Pass3FirstInspector_Ep_02_SUB_ITA.mp4` → `Psycho-Pass3FirstInspector_SUB_ITA_part2.mp4` |
| A name without marker only gets `_part<N>` | `Name_SUB_ITA.mp4` part 1 → `Name_SUB_ITA_part1.mp4` |
| N is the **position** of the download among the parts ordered by provider episode number (then by id), not the provider number | provider episodes 2 and 3 (episode 1 removed) → parts 1 and 2 |
| A part whose provider episode is not a number cannot be ordered | `partNumbers()` answers null |

**Warnings** (`EpisodeNumberingWarning`, only with a non-zero offset):

| Warning | When | Effect |
| :--- | :--- | :--- |
| `unparsed_episode` | The provider episode number is not a number nor an ascending range (`OVA`, `12v2`) | Nothing is offset; provider values are kept |
| `missing_marker` | No marker followed by a number in the file name (`…_Movie_SUB_ITA.mp4`) | The file name is kept |
| `file_number_mismatch` | The number in the file name differs from the provider episode number | The provider episode number is used; the preview shows both ("The file name says episode 49, the provider says episode 13") |

---

## 6. Season Folders

An `anime_season_folder` row (an *association*) maps a tracker entry (`id` + `tracker`) to a `folder` of a library (`library_type`: "series", or "films" for a film, §6.10) and an `episode_offset` (default 0). New downloads whose **trigger tracker** matches use that folder and that offset (§4.4). Creating, editing or deleting an association moves and renumbers the files of the series: this is done by `SeasonFolderReorganizer`, always with a preview first.

### 6.1 What an operation does

| Operation | Downloads of the series (trigger tracker only, refused ones excluded) |
| :--- | :--- |
| **Create** (`kind: create`) | Moved into the folder and named with the offset |
| **Edit** (`edit`) | Moved to the new folder and renamed with the new offset; downloads that did not match the old values yet are aligned too (warning `misaligned`) |
| **Delete, keep files** (`delete_keep`, the default) | Nothing moves; future downloads go to the temp folder |
| **Delete, back to temp** (`delete_temp`) | Moved to `ANIME_TEMP_FOLDER` with the provider names (offset 0) |

**A folder that does not exist yet** (create and edit): the operation creates it, with every missing parent, so a new series needs no folder made by hand first (§6.3). A deletion to the temp folder needs it to exist.

**Files without a record** (episodes added by hand, which no download points to): an edit takes along the ones of the anime, or the ones the user ticks (§6.2.1). Creating and deleting a season folder never touch them, and the preview of a deletion back to temp says how many stay in the folder (`unowned_files_left`).

Names are always computed from the provider originals (§5), so any sequence of edits ends on the same names as a single one. Two associations may share a folder (an anime split in two parts on the tracker, with different offsets): the preview names the other association (`shared_folder`) and checks that the episode numbers do not overlap (`episode_overlap`).

### 6.2 Preview (`plan()`)

One row per download:

- **Target:** folder, file name, episode.
- **Source status:** `present`, `partial` (only a `.part`), `missing` (not on disk: also a queued or failed download that has its file name already), `no_file` (no file name yet: its link was not found) or `running`.
- **Action:** `none`, `move`, `rename`, `move_rename`, or `db_only` (no file on disk: only the record changes; the file will be downloaded directly to its new place).
- **Files moved:** the episode, plus its `.part`/`.ytdl` and a redownload's temporary file (with its own `.part`/`.ytdl`), which travel with it. A record without folder has no file: a file with its name at the library root is never touched.

**Blocking errors** (the operation cannot be applied while one exists):

| Code | Meaning |
| :--- | :--- |
| `association_exists`, `association_missing` | Create on an anime that already has a season folder, or edit/delete on one that has none |
| `cross_device` | Files would move between the series and the films library, which are not on one disk (or one of them cannot be read): a move is `link()` + `unlink()`, never a copy (§6.10) |
| `part_number` | A film in parts has a part whose provider episode is not a number: the parts cannot be numbered (§6.10) |
| `folder_not_allowed` | The folder is the library root (of either library), the temp folder or inside it, or is longer than 255 characters; or a folder to create has a name that is refused (it starts with a dot, which the library check would skip as hidden; it ends with a space or a dot; it holds a control character or a backslash; a segment longer than 255 bytes); or a component of the path is a file; or the deepest existing folder of the path leads outside the library once links are resolved |
| `library_unreachable` | Create or edit while the library cannot be read, or any operation that takes files from a library that cannot be read (an unmounted disk leaves an empty mount point): nothing is created inside the mount point, and no record is rewritten for files that only look missing |
| `folder_missing` | Delete back to temp only: the temp folder does not exist |
| `running` | A download of the series is running |
| `negative_episode` | The offset makes an episode negative |
| `target_exists` | A file already exists at a target name and the plan does not move it away |
| `foreign_partial` | A `.part`/`.ytdl` of another download is at a target name |
| `target_owned` | Another download (outside the series) already uses the target name |
| `duplicate_target`, `duplicate_source` | Two downloads would get one name, or two records point to one file (also a record of another anime) |
| `not_writable` | Only for a file without a record: the web server cannot write it, so `link()` would refuse it (§6.6) |
| `fragments` | A half-downloaded fragmented file (`.part-Frag*`, also of a redownload) is next to a download: retry it first; fragments at a target name are `foreign_partial` |

**Warnings:** `missing_marker`, `file_number_mismatch`, `unparsed_episode` (§5), `source_missing` (completed but not on disk), `shared_folder`, `parts_suggested` and `parts_differ` (films, §6.10), `episode_overlap` (episode numbers of the anime already used in the target folder, see below), `misaligned`, `unowned_files_left` (deletion back to temp: the video files without a record that stay in the folder, whatever anime they are of), and for a folder that does not exist: `folder_created` ("Will be created: …", always, since a typo no longer fails), `series_folder_created` (the series folder itself is new: another spelling of an existing series?) and `folder_case` (a new folder differs only by case or accents from an existing one: two folders on disk).

**Episode overlap** (`episode_overlap`): the target numbers of the anime are compared with the numbers already used in the target folder (`FolderEpisodeNumbers`, §6.9): the records of other anime, the removed ones included (Plex still knows the episode), and the video files without record. The files without a record that move with the season (§6.2.1) count as episodes of the anime. Plex would show two episodes with the same number. The plan gets one warning per other anime (or one for the files without record) with the numbers, and each row that clashes says who uses its number. A warning, not an error: a clash of file names is already blocking (`target_exists`, `target_owned`). Not checked when the folder is refused or the library cannot be read.

**Folders to create** (`folders_to_create`, top-down): the folders missing on the way to the target, e.g. `["/Show", "/Show/Stagione 2"]`.

A file moving onto a name another file of the plan is leaving (a chain, e.g. offset +1: `Ep_15` → `Ep_16` while `Ep_16` → `Ep_17`) is not a conflict.

The preview has a **fingerprint**: a hash of the request, the association, the folders to create (one made by hand before "Apply" changes the plan), every row (records, numbering, errors, warnings), every listed file without a record (ticked or not) and of each file's device, inode, size and modification time. Names are compared byte for byte (ext4 is case-sensitive, the database collation is not).

#### 6.2.1 Files without a record (`SeasonFolderUnownedFiles`)

An **edit** that changes the library, the folder or the offset lists the video files of the current folder that no record uses (the rule of `FolderEpisodeNumbers::namesWithoutRecord()`: `mp4`, `mkv`, `avi` or `webm`, not a link, without a `.part` next to it). They are episodes added by hand, often older than the site, and without this list they stayed behind when the season moved.

- **What happens to a ticked file:** it moves to the new folder with the season, in the same operation (same journal, same recovery; its `download_id` in the journal is null). Its number changes by the difference between the new and the old offset (`EpisodeNumberCalculator::shiftFileName()`, on the number of its own name, since it has no provider originals). In the films library no number changes. A name without a number is kept, with the warning `missing_marker`. **No record is made for it.** Subtitles and other files that are not videos stay where they are.
- **What happens to the others:** nothing, and the preview says that they stay.
- **Which ones start ticked:** the ones whose number is of the anime: from its first episode (the rule of the missing episodes, §6.11) to its last one (offset + the total of the cached list, or its highest download when that one is higher), and never beyond the offset of the next anime that uses the folder. A file whose number is not readable starts unticked, and so does every file when the anime has no download in the folder and another anime uses it with the same offset. A file at the exact name that a download without file would get starts unticked too: it is probably the file of that download, renamed by hand, and the preview refuses the operation (`target_exists`) until a relink (§8.7). In a film folder every file starts ticked, unless another anime uses the folder too.
- **A file that cannot move:** the new name is taken on disk (`target_exists`) or by a download (`duplicate_target`, `target_owned`), two files would get one name (`duplicate_target`), the offset makes its number negative (`negative_episode`), the libraries are on two disks (`cross_device`), or the web server cannot write it (`not_writable`). It starts unticked, with the reason, so without a choice of the user these files never block the operation. When the user ticks it, the reason becomes a blocking error.
- **The choice** (`unowned_files` of the edit routes): the names to take along, or null (the default) for the ones that start ticked. The drawer sends null until the user changes a tick. From then on it sends the user's list, also when the folder or the offset changes again. A name that is not in the folder any more is ignored, and changes the fingerprint.
- **A name that is not UTF-8** is listed but cannot be ticked: it cannot travel as JSON. Rename it by hand first.

### 6.3 Execution (`execute()`)

Holding the library guard, the plan is computed again. It runs only if the fingerprint equals the previewed one and there is no error; otherwise the API answers 409 with the new preview. Then:

1. **Journal.** An `anime_season_folder_operation` row is written (state `prepared`) with the library of the target (`library_type`: the temporary names, the targets, the folders created and the `.plexmatch` are in it) and every file to move: source with its own library (`source_library`; missing in journals written before the films library, read as "series"), unique temporary name (`.reorg-<token>-<n>` in the target folder), target, device and inode; with the folders to create (`created_folders`, each with an inode still unknown) and, when the `.plexmatch` is created in a new series folder, its folder and content (`created_plexmatch`).
2. The folders to create are made one by one from the top (`mkdir`, then mode `02775` like Flysystem, whatever the umask); the inode of each one is saved in the journal right after its `mkdir`. Every file goes to its temporary name, then every temporary name becomes its target name. Each move is `link()` + `unlink()` (`LibraryFiles`): `link()` fails when the destination exists, so **nothing is ever overwritten**. Flysystem's `move()` (a silent `rename()`) is not used. Then one moved file is `fsync()`ed: on ext4 this commits the journal transaction holding the renames, so a power loss right after the operation cannot leave the records pointing at names the disk never stored.
3. In one transaction: the records (folder, file, episode, numbers), the association (created, updated or removed) and the journal state `db_saved`.
4. The journal is closed (`done`).

If a folder cannot be created or a file cannot be moved in step 2, what was done so far is undone at once (journal `rolled_back`) and the API answers 500 with the reason. If the transaction fails, or the process dies, the operation stays pending. An operation that creates only folders (a series with no download yet) `fsync()`s the last folder it created. Folders that existed before are never deleted, not even when they end up empty.

### 6.4 Journal and recovery (`SeasonFolderRecovery`)

An operation in state `prepared` or `db_saved` **blocks the library**: every guarded action (new downloads, worker starts, retries, other operations) answers or waits with "operation #N was interrupted: run its recovery". Workers postpone their messages by 5 minutes; a worker recording the result of a run already started is not blocked; the 5-minute check skips its run before scraping anything.

If several operations are pending, the oldest one (lowest id) is the one named in that message, recovered or abandoned; each run handles one, so the next one blocks the library until it is recovered too. The pending operation is always read from the database, never from Doctrine's cache (`SeasonFolderOperationRepository::findPending()`).

The recovery runs from the banner of the Dashboard, Downloads, Season folders and Library check pages (`POST /api/season-folder-operations/pending/recover`, §4.14) or with `bin/console anime:season-folders:recover`. The direction comes from the journal state, which is saved in the same transaction as the records:

- `db_saved`: the records point to the targets, so every file is brought to its target name (`done`); the folders the operation created are created again first if one is missing;
- `prepared`: the records still point to the sources, so every file is brought back (`rolled_back`), in two passes so that chains unwind. Then what the operation created is removed: the `.plexmatch` it wrote in a new series folder (only while its content is still the one written), and the folders it created, deepest first, only when empty. **Only a folder that still has the inode recorded after its `mkdir` is removed**: one the operation did not create (its `mkdir` failed or never ran, or someone made it by hand meanwhile) is never touched. Whatever is left (a folder with other files, a changed `.plexmatch`) is a warning, never a problem. A `.plexmatch` created in a series folder that already existed is not removed.

**The recovery does nothing while the library cannot be read** (`LibraryScanner::unreachableReason()`: an unmounted disk leaves an empty mount point, where every file would look missing and the folders would be created again): it answers that reason as a problem and the operation stays pending until it runs with the library back.

Both directions go through the temporary names in two passes, so chains unwind whatever their state. Each file is found by its inode (and size) under its source, temporary or target name, also when it has two of them (a crash between `link()` and `unlink()`); the device number of the files is not compared, because a disk can get another one after a reboot. An operation that moved files between the two libraries runs only while they are on one filesystem **now** (`LibraryRoots::sameFilesystem()`, the current devices of the two roots compared with each other, never with a saved one): an inode identifies a file only within one filesystem. Otherwise, and while one of its libraries cannot be read, the recovery does nothing and says why. A second name is removed only when the link count says it is not the last one. A name taken by another file is never overwritten: it is a **problem**, and the operation stays pending until the user fixes it and runs the recovery again. A file found under none of its names (deleted by hand meanwhile) is only a **warning**: its record points to a missing file either way. Running the recovery twice is harmless.

When the recovery reports problems it cannot solve, check the files by hand and give the operation up with `bin/console anime:season-folders:recover --abandon="<reason>"` (state `abandoned`): the library is unblocked and the files stay where the last recovery left them.

### 6.5 Audit log

Every operation (prepared, with its moves), failure, recovery and completion is logged on the `anime.library` channel, in `var/log/anime-library.log`, in production and in development.

### 6.6 Limits

- The file managers (§10) are outside the guard: moving or renaming files of a series by hand while an operation runs is at the admin's risk.
- A republished episode keeps its old file name (§4.4); the next edit of the association aligns it.
- With `fs.protected_hardlinks=1` (the Linux default), `link()` needs write access to the file: a file the web server cannot write makes the operation fail and undo itself, which the preview cannot predict. The shared folder setup gives the group write access, so this should not happen for a download. A file without a record may have been copied with other permissions, so the preview checks it (`not_writable`, §6.2.1).
- The journal table is created by a migration: during the deploy, code that runs before it simply sees no pending operation. The `created_folders` and `created_plexmatch` columns come with another migration; older operations created no folder.
- A folder created at the same moment through the file manager, between the plan and the execution, makes the creation fail and the operation undo itself; that folder is kept (it is not the operation's).
- The library check does not follow links: a folder created through a link that stays inside the library is found under its real path, not under the linked one.

### 6.7 In the site (Season folders tab)

- **Table:** an Offset column; a **Missing** column with how many episodes the folder misses (which ones in the tooltip; nothing for a film) and a filter for the folders that miss some (§6.11; the List Anime table has the same column and filter); a red banner while an operation waits for its recovery, with what it was doing, whether the recovery will undo or complete it, and a "Run recovery" button for admins (confirmation first, then the result: done, undone, or the problems left). The same banner is on the Dashboard, Downloads and Library check pages (§4.14).
- **Create / Edit** (one large drawer opening from the right, `season-folders/SeasonFolderModal.jsx`; `ReorganizationDrawer` of `season-folders/reorganizationPreview.jsx`, shared with Delete and with the Library check actions: 70% of the screen and at least 1300 px wide, the whole width on a phone, resizable from its edge; each opening starts again at that width, except "Add Folder", which keeps the dragged width while the page is open; the sizes come from the CoreBundle `useDrawerSize`): anime (create only: searched by title in the cached list of the selected tracker, anime that already have a season folder are marked; a tracker URL or id can still be pasted for anime that are not in the list), folder (`SeasonFolderPathInput`: "Choose" picks an existing folder in the library tree, which shows the full path; "Type a path" takes a folder that may not exist yet, e.g. `/NewShow/Stagione 1`, normalized like the server; switching keeps the value) and offset ("provider episode N becomes episode N + offset"). Under them, the **suggestions** (`season-folders/SeasonFolderSuggestions.jsx`, §6.9): buttons grouped by series folder, each filling the folder and the offset, with a warning icon when the offset is only a guess. The preview reloads 400 ms after the inputs stop changing, and a late answer never replaces a newer one. The preview of an edit lists the files without a record of the current folder, with a tick on the ones that move with the season (§6.2.1); the confirmation says how many move and how many stay. "Apply" is enabled only when the shown preview is the one of the current inputs, nothing is loading and the plan has no error; it asks for confirmation with the summary. A 409 with a new preview replaces the shown one.
- **From a download** (Downloads tab) **or an anime** (List anime tab): the detail shows "Associate folder" when the anime of its trigger tracker has no season folder, "Edit association" when it has one; the menu of each row of the Downloads table has a "Season folder…" action that looks the folder up on click and opens the right one. The drawer opens on that tracker and anime, whatever tracker the page shows. Downloads without trigger tracker have no such action.
- **Pre-filled from the library check:** the drawer can open with a folder, an offset, a library and the "Film in parts" choice given by the caller (`initialFolder`, `initialOffset`, `initialLibrary`, `initialParts`); only the "Library check" page passes them (§8.5). The normal create and edit flows are unchanged.
- **Films library** (§6.10): with a films library, the drawer has a "Series library" / "Films library" choice (shown also for a season folder already in the films library). In the films library the folder is picked in the films library tree (`/api/film-files`), the offset and the `.plexmatch` section are hidden, a "Film in parts" checkbox names the files as parts, and the suggestion is the "Title (Year)" folder ("Use /Title (Year)", "new folder" when it does not exist, a warning when the tracker gave no year). A new season folder starts on the library the suggestions give (a movie: films, with "Film in parts" ticked when the anime has several downloads) and gets the film folder when its folder is empty, unless the user or the library check chose a library first. The table tags a films season folder ("Films") and shows "Film" or "Film in parts" instead of the offset; the detail says so and has no `.plexmatch` section. Every path of the films library is shown as "Films library: /…" in the previews and the library check.
- **Delete** (from the season folder detail, §4.14, in the same kind of drawer): "Leave the files where they are" (default) or "Move the files back to the temp folder", with the preview of the chosen mode.
- **Folders to create:** the preview shows a "Will be created" block with every folder the operation creates; a new series folder is red, tagged "New series folder", with the reason to check it (a typo, or another spelling of a series that already has a folder). The "Apply" confirmation lists them too, the new series folder in red, and the success message says how many folders were created.
- **Preview panel** (`season-folders/reorganizationPreview.jsx`): what the operation does, counters, global errors and warnings, then one row per download (episode before → after, current file with its status, target with the changed parts highlighted, action, problems). Rows with errors are red, rows that move are blue; expanding a row lists every file that moves with it. Unchanged downloads are hidden unless "Show unchanged downloads" is on.

### 6.8 API

| Route | Purpose |
| :--- | :--- |
| `POST /{tracker}/season-folders/preview` | Preview a creation: body `{id, folder, episode_offset}` |
| `POST /{tracker}/season-folders` | Create: same body plus `fingerprint` |
| `POST /{tracker}/season-folders/{id}/preview` | Preview an edit: `{folder, episode_offset, unowned_files}` (`unowned_files`: names of the files without a record that move too, null for the default, §6.2.1) |
| `PUT /{tracker}/season-folders/{id}` | Edit: same body plus `fingerprint` |
| `POST /{tracker}/season-folders/{id}/delete-preview` | Preview a deletion: `{mode: keep\|temp}` |
| `POST /{tracker}/season-folders/{id}/delete` | Delete: same body plus `fingerprint` (a `POST`: some proxies drop the body of a `DELETE`) |
| `GET /season-folder-operations/pending` | The operation left half done, if any (its error text, which holds library paths, only for admins) |
| `POST /season-folder-operations/pending/recover` | Run its recovery: `{operation, problems}` |
| `GET /{tracker}/season-folders/table`, `GET /{tracker}/season-folders/{id}` | Table (with `episode_offset`, and `missing`: `{count, episodes, own}`, null for a film or the temp folder; filter `missing` with the value "missing", §6.11) and one association. The second is also the lookup of the season folder buttons (404 = the anime has none): it stays a plain read |
| `GET /{tracker}/season-folders/{id}/details` | What the season folder detail shows (§4.14): `{season, title, shared, plexmatch, missing, downloads}`, `missing` as in §6.11; 404 when the anime has no season folder |
| `GET /{tracker}/anime/{id}/season-folder-suggestions` | Folder and offset suggestions of the drawer (§6.9), for an anime with or without a season folder: `{first_episode, provider_name, series_folders, suggestions, tracker_error, unreachable, films_enabled, library, film}`; 404 for an unknown tracker |

The create and edit bodies also take `library` ("series" by default, or "films") and `parts` (a film in parts; ignored in the series library); in the films library the offset is always 0, whatever is sent, and no `.plexmatch` is written (§6.10). Every row of a plan has `current_library` and `target_library`, every file `source_library` and `target_library`, `current` the library and `parts` of the association, and `request` its `library` and `parts`.

All need `ROLE_ADMIN_ANIME` except the `GET` routes of the table, association, details and pending operation (the suggestions are admin only, like the drawer). Previews and executions answer the plan: `{request, current, fingerprint, can_apply, summary, errors, warnings, rows, plexmatch, folders_to_create, unowned_files}`. `unowned_files` has the files without a record of an edit, ticked or not (`[]` for the other operations): `{source_library, source_folder, source_name, target_library, target_folder, target_name, size, episode, target_episode, selectable, selected, errors, warnings}`; the ticked ones count in the `files`, `errors` and `warnings` of `summary`, and `summary.unowned_files` says how many they are. Execution answers: the executed plan; 409 `{detail, preview}` when the preview changed or has errors; 409 when the library is busy or blocked; 500 when moving failed; 400 without fingerprint; 422 for invalid input.

### 6.9 Folder suggestions (`SeasonFolderSuggester`)

The create/edit drawer shows suggestion buttons under the folder field. Each one fills the folder **and** the offset; nothing is applied without the preview and "Apply".

**Series folders**, in this order (each folder once, the first source wins):

1. `current`: the series folder of the anime's own season folder (edit).
2. `related`: the series folders of the season folders of the earlier parts of the series: the anime reached on the tracker through prequel and parent relations (`SeasonOneResolver::chain()`, cached for a day), the latest part first. A sequel is never reached: a season associated before its prequels does not help them.
3. `file_name`: from the provider file name of the anime's first download (`KuroMaid3_Ep_01_SUB_ITA.mp4` → `KuroMaid3`). A folder of the library root named like the whole name wins (`/MobPsycho100`); else a folder named like the name without its trailing digits, when they are a season number (1 or 2 digits, not 0, the shortest first: `MobPsycho1003` → `/MobPsycho100`; `SteinsGate0` and `Show2024` are no seasons); else a new folder named like the whole name. Names are compared exactly first, then ignoring case (`Kuromaid3` finds `/KuroMaid`).

**Suggestions**, for each series folder that exists, every season folder from the highest down:

- **Continue** (`continue`): a `Stagione N` folder (also `Stagione 0N`) that already holds other episode numbers. With *Y* the highest of them (a range counts with its end, `12.5` gives 12), the offset is `floor(Y)`; it is 0 when the anime's first known provider episode is higher than *Y* (the provider already continues the numbering).
- **Use** (`existing`): a `Stagione N` folder with nothing else in it: offset 0.
- **New season** (`new_season`): `Stagione 0` for an OVA, a special or a movie (file marker `OVA`, `Special` or `Movie`, or tracker type ova, special, movie or tv special); else the season the file name gives (case ignored): 1 when the name is the series folder's name (the provider names a first season without a number), its trailing season digits when the name without them is the series folder's name (`KuroMaid3` in `/KuroMaid`), or its last digit (not 0) when the series folder comes from a season folder but has another name (`DrStone3` in `/Dr. Stone`); else the season after the highest one. Not suggested when that folder exists: it has its own button.

A series folder from the file name that does not exist gives **New series** (`new_series`): `/Name/Stagione 1` (or `Stagione 0`).

**Numbers already used in a folder** (`FolderEpisodeNumbers`, the same source as the preview's `episode_overlap`, so a suggested offset never clashes with its own folder): every record whose folder is exactly that folder (byte for byte), in any state but refused, the removed ones included, and every video file of the folder that no record uses (not a link, not being downloaded), numbered from its last marker (`_Ep_13`, §5; a range only when it is plausible: `_Ep_05-1080p` is episode 5). **Never the anime's own records and files**: otherwise applying the same suggestion again would raise the offset. A file named like one of the anime's records is the anime's too, even when the record points elsewhere (a file moved by hand); a file named like a refused record counts as a file without record (a refused download never wrote it).

**Offset to check** (`confirm`, a warning icon on the button): a `continue` when the anime has no download yet (`no_downloads`), when none of its provider episodes is a number (`no_episode_number`), or when its first known provider episode is neither 1 nor the one right after *Y* (`first_episode`); the other kinds when the first provider episode is not 1.

**Examples:**
- Dr Stone, season 3 part 3, whose part 2 is in `/DrStone/Stagione 3` up to episode 22, with season 4 already downloaded: "Continue Stagione 4 after episode 12 (+12)", "Continue Stagione 3 after episode 22 (+22)", "New Stagione 5".
- Kuro Maid 3, with seasons 1 and 2 in `/ShinigamiBocchanToKuroMaid/Stagione 1` up to 24: "Continue Stagione 1 after episode 24 (+24)", "New Stagione 3".

**Errors and limits:**
- A tracker that cannot be read completely (`tracker_error`) may leave out some or all related series folders (the walk goes on past an anime it cannot read); the others are still suggested.
- An unreachable library gives no suggestion (`unreachable`): no folder may look new on an unmounted disk.
- The suggestions read the tracker and the library without the library guard; the preview checks everything again.
- A spin-off kept in the `Stagione 0` of a series with another title is not found: choose it by hand.
- Series folders come only from season folders of the series library: a film's season folder never gives one.

**Films** (`films_enabled`, `library`, `film`): whether there is a films library; the library the drawer starts on (the season folder's; else "films" for a movie in the cached list or on the tracker; else "series"); and the "Title (Year)" folder of the anime in the films library (§6.10): `{folder, title, year, exists, parts}`, `parts` is the choice of the season folder when it is in the films library, else true when more than one download of the anime (not marked as removed) counts.

### 6.10 Films library (`ANIME_FILM_FOLDER`)

The films are in their own Plex library, "Anime Film", next to "Anime" on the same disk. A season folder can be in that library ("Films library" in the drawer), with these differences:

- **One folder per film, "Title (Year)"**: the name Plex recognizes for a movie (a `.plexmatch` did not work for films, even on a new item). The drawer suggests it (`SeasonFolderSuggester::filmFolderName()`): the title of the cached list (MyAnimeList main title, AniList romaji; the tracker's when the anime is not in the list) without the characters a file name cannot hold or some systems refuse (`:`, `\`, `?`, `*`, `"`, `<`, `>`, `|`; a `/` becomes a space), without a leading dot (`.hack//Sign` would be hidden) nor a trailing dot or space, runs of spaces reduced to one; then the start year the tracker gives. Without a year the folder is the title alone and the drawer asks to complete it. It is only a suggestion: the field stays free (e.g. the English title when Plex does not find the romaji one). Example: "Kaguya-sama wa Kokurasetai: First Kiss wa Owaranai" (2022) → `/Kaguya-sama wa Kokurasetai First Kiss wa Owaranai (2022)`.
- **No offset and no `.plexmatch`**: the server saves offset 0 whatever is sent; `SeasonOneResolver` is not called.
- **Single file**: a film keeps its provider file name inside its folder (Plex finds it there).
- **Film in parts** (`anime_season_folder.parts`, "Film in parts" in the drawer): the provider split the film into several episodes of one page. Each part is named `<name>_part<N>` (§5), N its position among the accepted downloads of the anime not marked as removed, by provider episode (equal episodes in the order of the records). Creation, preview, library check and relink number them the same way; when a provider episode is not a number, the film has no part numbers at all: new parts keep their provider names and the preview blocks (`part_number`). The preview also warns when the names of the parts differ by more than `part<N>` (`parts_differ`, e.g. one with `_FHD`: Plex would not join them), and when a film with several downloads is not marked as in parts (`parts_suggested`). A part that arrives after the others is named as its part at once. An earlier part arriving after a later one would take the later part's name: it keeps its provider name instead (never refused as a collision), and applying the season folder again renumbers every part. The same happens when a file without a record already has the part name (§4.4 step 5): that file must be moved or deleted by hand first, because the preview refuses its name (`target_exists`). When the film was not marked as in parts yet, editing the season folder, ticking "Film in parts" and applying renames the first file too.
- **The temp folder is in the series library only**: a film without season folder is downloaded there, so associating it with the films library moves its file from one library to the other, and deleting a films season folder back to the temp folder moves it back. Moves between the libraries are `link()` + `unlink()` like every move: they need one filesystem, checked by the preview (`cross_device`) and by the recovery (§6.4). Nothing is ever copied.
- **The root of the films library** is never a film folder (`folder_not_allowed`) and is **never created** by the site: a films library whose folder is missing or unreadable refuses every operation that goes there (`library_unreachable`), and the series library is checked with it (an empty films library is fine, a new one is; the series one catches an unmounted disk). `LibraryRoots::existingRoot()` guards every write: `AnimeStorage::of(films)` (the local Flysystem adapter would create a missing root), yt-dlp (it creates missing folders). The file manager of the films library has the check of every file manager (§10): `503`, nothing created. A missing or unconfigured films library raises `LibraryUnavailableException`, a kind of `AnimeLibraryBusyException`: the 5-minute check tries the page again at the next run, and the API answers 409. A worker postpones an interrupted download or a redownload like during a pending recovery, because it has to look at the file first. A new download fails instead (`yt-dlp` is not started) and gets its automatic retries (§4.6).
- **`ANIME_FILM_FOLDER` emptied** while season folders or downloads are in the films library: their previews show `library_unreachable` (a deletion keeping the files still works), downloads of those anime wait or fail as above, and the library check reports their records as missing (it stops with `library_unreachable` only when the films library is configured but its folder is missing).
- **Old films moved by hand**: a film moved by hand into its folder of the films library, keeping its provider name (or named as its part), is found by the library check (§8.3), also when the name has a number of its own (the films of a numbered series, `_Movie_04_`), and relinked there (§8.7); the library check then proposes the films season folder that fits it (§8.4), which moves no file.
- **Plex**: moving a film that was matched by hand in Plex may lose that match: try one first.

Without `ANIME_FILM_FOLDER` there is no films library: the choice is not offered, the menu has one "Files" page, for the series library (§10), `/api/film-files` answers 404 (`/icons` excepted: it uses no folder), and everything works as before. `LibraryRoots` knows both roots; `LibraryScanner::unreachableReason(library)` checks each one.

### 6.11 Missing episodes (`SeasonGaps`)

The **whole numbers a season folder should have and does not have**. The numbers are the ones of the folder (after the offset), and the folder is looked at as a whole, also when several anime share it.

**Which episodes a folder should have:**

| Episodes | Missing when they are not there |
| :--- | :--- |
| From the first one (the one after the lowest offset of the folder) to the highest one that is certainly out: any download that was not refused (completed, queued, failed or removed) or any file has it | Yes, also the ones before the first known episode: usually they came out before the anime was in the list, so nothing downloaded them |
| After that one, up to the total of the cached list (offset + `num_episodes`) | Yes when the list says that the anime has finished airing (`airing_status`, §3). While it is airing, or when nobody knows, they are only named as "not out yet, or not found" (reason `not_out`) and not counted |

- **Several anime in the folder:** after the highest episode that is out, each number follows the total and the airing status of its own anime. A number between the last episode of an anime and the first one of the next is of nobody, and is not missing.
- **Total unknown** (0 in the list, or the anime is not in the list): nothing is expected after the highest episode.
- **An episode above the total of the list** (offset + `num_episodes`; for this rule the episodes of every download that was not refused are known, in any state): nothing is expected after the last known episode of this anime, and its first episode is not certain any more. There are two cases:
  - Its lowest known episode is above the total too: the provider continues the numbering of an earlier part (12 episodes for the list, numbered 13-24 on the provider, offset 0). The lowest known episode is taken as the first one. While the known episodes are still below the total, the ones before the first count as missing: a season folder with the right offset avoids it.
  - Its lowest known episode is not above the total: the provider may count one episode more (a bonus, or an episode in two halves), or continue the numbering of a short part. The first episode is then the lowest one that the total allows, the highest known episode - `num_episodes` + 1. With 25 episodes for the list, downloads 5-26 miss 2-4. With 13 episodes, downloads 12-24 miss nothing.

**Known episodes:** the ones of a download that completed at least once and is not marked as removed, and the ones of the video files of the folder without record (`FolderEpisodeNumbers::withoutRecord()`, the same rule as §6.9). A multi-episode file has all its numbers ("7-8"), unless the range is not plausible (`_Ep_05-1080p` is episode 5, §5; the same for the episode of a record). Decimals (12.5) and texts ("OVA") are neither known episodes nor holes, and a number above 10000 is no episode.

**An anime without season folder** is looked at by itself (`SeasonGaps::forAnime()`): it starts from episode 1, with the numbers of the provider (`original_episode`: the files of a deleted season folder may still have its offset), and its downloads are the ones that have a tracker row for it, whatever tracker triggered them and wherever their files are. So an anime without any download misses every episode that is out.

The detail also takes the video files without record (episodes added by hand) in the folders of these downloads as episodes of the anime. The latest download of a folder gives the offset of its files (`episode` - `original_episode`). The folder may have other seasons, so only the numbers from the first episode of the anime to its total count (or to its highest known episode, when that one is higher or the total is unknown). Files without record are not seen in the temp folder, in the films library, in a folder without a numbered download of the anime, and for an anime without any download: nothing says whose they are.

**Why an episode is not available** (`MissingReason`; when several downloads have it, the first of this list wins, and any available one wins over all):

| Reason | When | Counted | What to do |
| :--- | :--- | :--- | :--- |
| `in_progress` | Queued, being downloaded or interrupted | no: it is on its way | Its detail (an interrupted one can be retried there) |
| `failed` | `error_downloading`, or `error_starting` (waiting for the link) | yes | "Retry" |
| `cancelled` | An admin cancelled its download, which never completed. After a cancelled redownload the reason is `file_missing` | yes | "Retry" |
| `file_missing` | Downloaded, but the file is not in the folder, or only pieces of it (only when the disk is read) | yes | "Redownload"; the Library check (§8) finds a file that was moved or renamed |
| `removed` | Marked as removed (§8.8) | no: gone on purpose | Never proposed; its detail or the library check download it again |
| `never_downloaded` | No download and no file. A refused download does not count | yes | "Download missing" |
| `not_out` | No download and no file, after the last episode that is certainly out, of an anime that has not finished airing or whose status is unknown | no: perhaps it is not out yet | "Download missing" looks for it too, and offers it when the page has it |

A failed redownload whose old file is still there is available.

**Whose an episode is**, when several anime share the folder: the trigger tracker anime of its download (also one without season folder any more, deleted leaving its files here: the site then shows only its id, with no season folder to open); without a download, the last anime whose offset is below the number. With equal offsets (the provider itself continues the numbering of the first anime in the second), an anime starts at its lowest episode, so a hole between two of them counts for the first one: this can be wrong. An episode below every offset is of no anime.

**Not looked at** (`skipped`): films, in parts or not (`film`: a season folder of the films library, or an anime of type movie without season folder), and the temp folder with what is in it as a season folder (`temp`).

**Where they show:**

| Place | Which anime | Read from |
| :--- | :--- | :--- |
| "Missing" column of the Season folders table (`forTracker()`) | Every season folder, whatever the list status; the count is the one of the whole folder | The download records only: three queries for every season folder of the tracker, no disk access. With the filter "Not on disk", also the files of each folder |
| "Missing" column of the List Anime table (`forList()`) | The anime whose list status is downloaded automatically (`AnimeSettings::downloadStatuses()`), with or without season folder; only the episodes of the anime itself | The records only: five queries for the whole list. With the filter "Not on disk", also the files, as in the detail |
| "Missing episodes" card of the Dashboard (`forTracker()`, §12) | Every season folder of the main tracker, whatever the list status; each anime with its own episodes only | The records and the files of each folder |
| Season folder detail (`forSeason()`) | The whole folder | The records and the files of the folder |
| Anime detail (`SeasonFolderDetails::animeGaps()`) | The same anime as the List Anime column; only its own episodes | The records, their files and the files without record next to them (with a season folder: the same as its detail) |

From the records only, a completed download counts as available even when its file is gone, and files without record are not seen, so the count of a detail can differ from the one of the table.

**The "Missing" filter** of both tables is applied on these results: the table query gets the ids of the anime with holes. It has two options:
- **"Missing episodes"**: from the records only.
- **"Not on disk"** (`not_on_disk`, it wins when both are chosen): the disk is read too, and the counts of the rows are the ones of the details. An episode added by hand, without record, is no longer missing, and a completed download whose file is gone is. For an anime without season folder and without downloads nothing changes, because nothing says where its files are: a season folder on their folder makes them count. When the library cannot be read, the option uses the records only, and the tooltip of the count says so (`disk_read`).

When the library cannot be read, a detail uses the records only, and says so (`disk_read` false). Without the library guard: a download that ends at the same moment may still show as missing.

Until a list is refreshed for the first time after the airing status was added, it is unknown for every anime: nothing after the last known episode is counted.

A detail answers `missing`: `{skipped, disk_read, first, last, count, episodes, rows}`, each row `{episodes, count, reason, hole, anime_id, download_id, state}`, the episodes as ranges ("8, 11-16"). The `not_out` rows are shown under the table of the others.

**"Download missing"** (admins, `MissingEpisodesFinder`) is for the episodes never downloaded of the anime of the detail, the `not_out` ones too; the other anime of the folder have their own page, so their own detail. The failed and file-missing ones have a download already: they use the retry of that download (§4.6), never a new request.
1. **The page** is the one of the latest accepted download of the anime, whatever tracker triggered it (the one that gives its provider, §4.4), built on the server from the record. The user can give the URL of another page, checked like the one of "Add download" (a valid URL, of a known provider).
2. The episodes of the page are listed (`listEpisodes()`, §4.2) and their numbers, plus the offset of the season folder (0 without one), are matched with the episodes looked for.
3. **Status:** `ready`; `no_page` (no accepted download, or its provider is gone); `unreadable` (the page is gone, changed, or lists no episode); `other_anime` (the page links another anime of this tracker); `nothing_missing`; `library_unreachable` (the files cannot be read, so an episode added by hand, without record, would look missing: no page is read, and the site does not offer "Download missing" at all while `disk_read` is false). For the pages that cannot be used, and when some missing episodes are not on the page (`not_found`) or it has none of the ones looked for, the site asks for another URL: this is how the page of an anime without any download is given. An episode that may not be out (`not_out`) and is not on the page is not a problem. When the anime has other episodes in another language only (`partial`, AnimeUnity), it says so: the missing ones may be among them.
4. "Add download" opens with the episodes found (§4.10): its preview and its confirmation decide, with all the usual rules (one provider per series, duplicates, refusals). Closing it shows the detail it was opened from.

**Limits:**
- A `Stagione 0` (specials) follows the numbers of TheMovieDB, which may skip some: its holes can be normal.
- A download of an anime with a season folder saved in another folder is not seen: the episode shows as never downloaded, and the preview of "Add download" then says that it is already downloaded.
- Nothing looks for missing episodes by itself, and no command downloads them: only the tables, the details and the Dashboard show them.
- The section reloads after a change made from the site's drawers, not with the live updates (§4.11).

---

## 7. `.plexmatch`

When a season folder is created or edited, the series folder (the parent of the season folder, e.g. `/Show` for `/Show/Stagione 2`) can get a `.plexmatch` file with `Title: <title of season 1>`, so Plex (scanner and agent "Plex TV Series") matches the whole series to the right show. Only in the series library: a film has none (§6.10; the plan's `plexmatch` is null, and the season folder detail answers the status `not_used`).

The file cannot give an episode offset: Plex reads from it only hints for single files (`ep:`). This is why the site renames the files of a season (§6).

### 7.1 Which title (`SeasonOneResolver`)

1. **The user's own mapping:** the anime associated with `<series folder>/Stagione 1` (or `Stagione 01`) on the same tracker. An ONA mapped as season 1 counts; a "real" ONA mapped in `Stagione 0` does not. Only a mapping with offset 0 or less counts, since season 1 starts from episode 1: when several parts share `Stagione 1` (part 2 mapped there with offset 12), season 1 is the one with the lowest offset, then the lowest id; when `Stagione 1` holds only later parts (season 1 itself was never associated, while seasons 2 and 3 were moved there with offsets 12 and 24), the next rules decide.
2. **Otherwise the oldest TV series** (`tv`, `tv_short`) reached following **prequels and parents** on the tracker: a movie can be the only prequel of season 2 (Made in Abyss on both trackers), and specials hang from their parent.
3. **Otherwise the oldest ONA** (series born as ONAs).

The title comes from the cached list (`anime_list`) when season 1 is in it, else from the tracker API (MyAnimeList main title, AniList romaji).

The walk calls the tracker once per anime:
- **MyAnimeList:** `GET /v2/anime/{id}` with `fields=id,title,media_type,start_date,related_anime{media_type,start_date}`; `parent_story` counts as parent.
- **AniList:** a `Media` query with its `relations`, keeping only `ANIME` nodes.

The walk stops at 25 anime. An anime that cannot be read is skipped and reported (`error`), and the rest of the chain is still used. A walk without errors is cached for a day (`cache.app`). It is a network call, so it runs before the library guard is taken. The folder suggestions read the same cached walk (`chain()`, §6.9).

### 7.2 What is written

The preview shows the `.plexmatch` part of the plan: path, existing content, proposed content and action.

| Action | When |
| :--- | :--- |
| `create` | No `.plexmatch` yet |
| `keep` | The same content already exists, or other content exists and "replace" is not ticked (warning `plexmatch_different`) |
| `replace` | Other content exists and the user ticked "replace" |
| `skip` | Writing is off, or there is no title |
| `unavailable` | The season folder is at the library root or in the temp folder: there is no series folder |

The existing file is read as UTF-8 (its first 64 KB, without following a symbolic link): bytes in another encoding become "?", so the preview can always show it; such a file never matches the proposed content, and it is kept unless "replace" is ticked.

The title typed by the user wins over the suggestion; it must fit on one line. The `.plexmatch` is part of the fingerprint. It is written after the files, inside the same operation: a new file never overwrites (`fopen` with `x`), and a replacement is written to a temporary name and then renamed over the old file. A failure undoes the operation like a file error. The recovery removes only the `.plexmatch` that the undone operation wrote in a new series folder (§6.4), and deletions never touch a `.plexmatch`. Only the `Title:` line is written: replacing a file that had other hints (`tvdbid:`, `year:`) drops them, which is why replacing needs the tick.

API: the season folder create and edit routes (preview and execution) take `plexmatch_write` (default true), `plexmatch_title` (null: the suggested title) and `plexmatch_replace` (default false). While writing is on, previews also answer `season_one`: `{tracker, chain, chosen_id, title, source, error}`; executions look season 1 up again only when no title was typed (the cached walk gives the same title, so the fingerprint matches).

### 7.3 In the site

The create/edit drawer has a `.plexmatch` section (`season-folders/PlexmatchSection.jsx`):
- a "Write .plexmatch" switch;
- the title, with the suggested one as placeholder (empty = suggested);
- the path, the action, the existing content (or "Does not exist") and the proposed content, coloured by what happens;
- when the existing file has another title, an alert "existing → proposed" with the "Replace the existing .plexmatch" checkbox. The tick is cleared whenever the anime, the series folder or the switch changes;
- the chain: the suggested season 1 and where it comes from (your Stagione 1 folder, oldest TV series, oldest ONA, nothing found), any tracker error, then every anime reached, oldest first, with format, start date and link. "Use this title" fills the title from another anime of the chain.

The confirmation of "Apply" says when the `.plexmatch` is created, and in red when it is replaced.

---

## 8. Library Check (`AnimeLibraryChecker`)

A **read-only** comparison of the download records with the files on disk. It changes nothing (no file, no record): it explains what it finds and proposes how to fix it with the existing tools. It runs from the "Library check" page (`GET /api/library-check`, admin) or with `bin/console anime:library:check`.

It exists because files were renamed or moved by hand on disk while their records still point to the provider names (for example a second part of a series moved from the temp folder into `Stagione 1` and renumbered `+12`): the season folder reorganization then refuses those series with `target_exists`, and nothing else showed the difference.

### 8.1 What it reads

- **The disk first.** If the library folder does not exist, cannot be read or is **empty** (an unmounted disk leaves an empty mount point), or the temp folder is missing, or the films library (when configured) does not exist or cannot be read, the check stops with `library_unreachable` and one message: it never reports every file as missing. If a season folder operation waits for its recovery, it stops with `operation_pending` (files can be at temporary names).
- **One walk** of each library, series and films (`LibraryScanner::scan()`): every folder, every name with `lstat`. A place is always a library and a folder; the report lists the libraries read (`libraries`). Symbolic links are listed but never followed (a season folder that is a link to a directory is seen as missing), except the library folder itself, which is resolved; folders whose name starts with a dot are skipped.
- **One query** for all downloads (`EpisodeDownloadRepository::findLibraryRecords()`: values only, with the trigger tracker and whether an attempt completed), the season folders and the cached list titles.
- It runs **outside the library guard** and never probes the download locks (a probe outside the guard can make a worker drop its message): it is a snapshot.

File names are compared **byte for byte** everywhere: the database collation ignores case, ext4 does not.

### 8.2 File status of a download

`present` (the file is there; a symbolic link counts), `partial` (only pieces of a download: `.part`, `.ytdl`, `.part-Frag*`, a redownload's temporary file and its pieces, the names of `EpisodeDownloadManager::partialNamesOf()`), `missing` (nothing). The report leaves out rejected downloads and downloads without folder or file; the downloads table shows a completed one without folder or file as `missing`.

### 8.3 Where missing files went (candidates and proposal)

Manual renames change only the episode number, so a file is recognized by its **name scheme**: the name without the number after its last marker (`EpisodeNumberCalculator::parseFileName()`, the token `compute()` replaces).

- **Unowned video files:** regular files (not links), not hidden, with a video extension (`mp4`, `mkv`, `avi`, `webm`), without a `.part` next to them, and used by no non-rejected record.
- **Both libraries:** a file of the films library can be the candidate of a record of the series library (a film moved by hand), and the candidates say their `library`.
- **A name without episode number** (a film: `Name_Movie_SUB_ITA.mp4`): the only candidates are the unowned files with exactly its provider name (moved without renaming, offset 0).
- **A part of a film** moved by hand and named as its part (`<name>_part<N>`, N its position among the downloads of the anime, §6.10) is a candidate with offset 0 and `parts: true`; a proposal made of such candidates has `parts: true`.
- **Candidate:** an unowned file is a candidate of a download with offset `k` only when `k` is an integer (number in the file name − first provider episode number, at most 10000 in absolute value) and `compute(original_episode, original_file, k)` gives **exactly** its name. So ranges (`Ep_19-20`), zero padding, head, marker and tail all have to match, and a negative episode is no candidate. Downloads whose provider episode number or file name cannot be read have no candidate with an offset: only the ones of the two rules above.
- **A film with a number in its name** (an anime with a single download: a film of a numbered series is `Name_Movie_04_SUB_ITA.mp4` on a page whose only episode is 1): a file with **exactly** its provider name is a candidate with offset 0, the name kept byte for byte, as the relink counts it (§8.7), not with the difference between the numbers (+3). The other files of its name scheme (the other films of the series, with no record) stay candidates with their offset. A series keeps the offset of its file names even for a file with the provider name, as the season folder proposal does (§8.4): provider episode 13 named `Ep_37` is offset 24.
- **Which downloads:** completed downloads whose file is `missing`, and queued, failed or cancelled ones (`created`, `error_*`, `cancelled`, possibly with pieces of their download left) whose episode may have been placed by hand.
- **Proposal:** each (folder, offset) is scored by the downloads it explains, each with its own file (two downloads on one file explain nothing). The best pair is proposed only when it explains **at least 2** downloads and beats every other pair; on a tie all the tied pairs are listed as alternatives and none is proposed. An anime with a **single download** (a film) has its own rule, and never alternatives:
  - its file is proposed when it is found in **one place only** with exactly the provider name or its part name (offset 0), whatever the other candidates with an offset (the other films of a numbered series);
  - a single file renamed with an offset is never proposed;
  - nothing is proposed either when another candidate is just where the season folder of the anime puts it (its folder and offset): that file is as likely as the provider name found elsewhere. A download explained by the proposal shows only its file, and the files the proposal gives to a download are not candidates of the others: an episode really deleted in the middle of a moved part is `file_missing`, not `moved`.

### 8.4 Which season folder fits the present files

For the completed downloads whose file is `present`, compared with the current season folder (the temp folder with offset 0 when there is none) exactly as the reorganization counts misaligned downloads: folder, file name and `episode`.

1. Everything fits: aligned. If folders and names fit but some `episode` does not: `records_stale` (apply the current season folder again: only the records change).
2. If the current offset explains every name but some folders differ, that offset is kept; otherwise the offset is deduced from the first readable file and must give exactly the name of **every** present file, else the series is `misaligned` with no proposal.
3. The proposed folder is the one holding most files, never the root of a library nor the temp folder; the proposal says its library, how many files the reorganization would move (`association_differs`), and `parts` when every present file has the name of its part in a film in parts (offset 0). When **every** present file already fits the proposal, nothing is wrong on disk and no record gets an issue: the series gets the note `association_fits` instead ("applying it changes only the season folder"), so that it is listed with the proposal and its "Open season folder" button, without counting as a problem. It happens after a relink of files moved by hand without renaming (the records and the files agree, but new downloads would still go to the temp folder) and after a season folder deleted keeping the files.
4. The current season folder is never proposed: when its offset does not explain the names, applying it would move files renamed by hand back; when it does and it holds most files, the files outside it are `misaligned` (applying it again would move them into it, which may undo a move made by hand). Two folders holding as many files is `misaligned` too: no folder is picked.

A note `episode_numbers` appears (not for a film in parts, nor in the films library, whose offset is always 0: a film named `_Movie_04_` on a page whose only episode is 1 would get "+3") when the names fit the current offset while a constant other offset would give the right episode numbers (a provider that already offsets its file names: provider episode 13 is `Ep_37`); a note `unowned_files` lists the video files with no record in the season folder.

### 8.5 Classes

| Class | Meaning |
| :--- | :--- |
| `moved` | The file is missing and candidates were found (§8.3) |
| `file_missing` | Completed (or queued, failed or cancelled after a completed attempt), file missing, no candidate, the folder exists |
| `folder_missing` | Same, the folder does not exist |
| `partial` | Completed, only pieces of a download on disk: "Retry" resumes it |
| `association_differs` | The present files fit another season folder or offset (§8.4) |
| `records_stale` | Folders and names fit the season folder, only the episode numbers of the records are old |
| `misaligned` | The present files fit no season folder with one offset |
| `duplicate` | Two records on the same file |
| `removed` | Informative: marked as removed (§8.8), its file is gone on purpose; never reported as missing nor looked for. When its file is back on disk the message says so (unmark it). Not counted as a problem by `hasIssues()` and the exit code |
| `blocking_file` | A file with no record sits at the name the reorganization would give a download that cannot take it (being downloaded, only partial, unreadable originals, not explained by the proposal): the season folder drawer would refuse with "already exists on disk" until it is moved, renamed or deleted by hand |

No series can be hidden from the report, on purpose: what is not fixed stays listed.

**The "Library check" page** (`assets/components/library-check/`): "Run check" (nothing runs on page load), when it ran and what it read (seven values: one row from 1600 px, four per row from 992 px, fewer below), one counter per class, then one panel per series (title, tracker, season folder, classes) with the proposals and their reasons, the notes and one row per download with issues: current path and file status, the issues, what the season folder would give, the candidates (folder, file, offset, size, date, "proposed"). For `association_differs`, `records_stale` and `episode_numbers`, "Open season folder" opens the normal season folder drawer pre-filled with the proposed folder and offset (and its library and "Film in parts" for a film): its preview is the verification, and nothing happens before "Apply". Paths of the films library read "Films library: /…", a candidate named as a film part says "film part" instead of an offset, and the manual pick of a relink can switch to the films library (its tree and its unowned files) when the check read one. The counters filter the panels by class, with a text search on titles and folders. A series with no issue and no note but `unowned_files` is not listed: in a library older than the site those files are normal, and an edit of the season folder takes them along (§6.2.1). A line under the counters says how many such series there are, and the filter "Files without a record" lists every series that has the note. The command and the API report them all. After a season folder is applied (or fails) from the page or from a download detail, a warning says the report may be out of date, with "Run check again": nothing re-runs by itself. Missing files are fixed from the page with Relink (§8.7) and the removed mark (§8.8).

### 8.6 Command, API and file status

- `bin/console anime:library:check [--tracker=myanimelist [--anime=<id>]] [--json]`: one block per reported series and a table of counts. Exit codes: 0 aligned (only notes and downloads marked as removed), 1 problems found, 2 not checked (`library_unreachable`, `operation_pending`). `--json` prints the same report as the API.
- `GET /api/library-check` (admin, because it shows library paths; the menu entry and the page are hidden from other users, who are sent to Downloads): `{status, message, checked_at, duration_ms, library: {folders, files, unowned_videos}, libraries, downloads, series_total, counts, series: [{key, tracker, tracker_id, provider, anime_page, title, in_list, season_folder, classes, relink: {proposal, alternatives}, association, notes, records: [{id, state, provider, library, folder, file, episode, original_episode, original_file, removed_at, file_status, folder_exists, issues: [{class, message}], expected, candidates, duplicate_of, blocking}]}]}`. Every folder comes with its `library` (season folder, proposals, alternatives, association, notes, expected, candidates, blocking file); the season folder, the proposals and the association also say `parts`. Only series with an issue or a note are listed; downloads without trigger tracker are grouped by provider anime page, and an anime missing from the cached list is titled "MyAnimeList #id (not in list)".
- `file_status` in `GET /downloads/table` rows and `GET /downloads/{id}` (`DownloadFileStatus`): null unless the download is completed, else `present`, `partial`, `missing` or `unknown` (library unreachable). Within one request the library is checked once and each folder is read once; on an external disk that sleeps, the first load after a while waits for it to spin up.

### 8.7 Relink (`LibraryRelinker`)

Points download records to files found on disk: files moved or renamed by hand, or an episode downloaded by hand after the site failed. **Only the library, the folder and the file name of each record change.** A chosen file may be in the films library (a film moved by hand): each row says the library of its file (`library`, "series" by default). A download that never completed here (`created`, `error_*`, `cancelled`) also becomes `completed`, with an attempt whose worker is `relink` (the latest attempt, so any queued message or scheduled automatic retry of it becomes stale and is dropped by the worker), and the leftover pieces of its old download (`.part`, `.ytdl`, `.part-Frag*`, a redownload's temporary file: the names of `partialNamesOf()`) are **deleted** after the records are saved. A removed mark is cleared. No file is ever moved or renamed, and the season folder, `episode`, `episodes` and the originals do not change: the normal season folder drawer does that afterwards, and its preview is the verification.

- **Preview** (`POST /library-check/relink/preview`, body `{rows: [{download_id, library, folder, file}]}`, the chosen file of each download, `library` optional): one row per download with where it points now and its file status, the chosen file (size, date), the state before → after, the pieces that will be deleted, and **why it fits**: the integer offset whose computed name is exactly the chosen one (0 also for the name of its part in a film in parts), or `null` for a **manual pick** (warning `manual`: a season folder applied later may rename it). Row errors: `download_not_found`, `duplicate_download` (one download in two rows), `state` (rejected, or downloading/interrupted: use Retry), `not_missing` (its file is there; a completed download with only pieces: Retry), `target_invalid` (hidden, not a file name, longer than 255 characters, not a video file, a symbolic link, or still being downloaded: a `.part` next to it), `target_missing` (also a folder that resolves outside the library through a symbolic link), `target_owned` (another non-rejected record uses it, byte for byte), `same_target`. Row warning `shared_pieces`: another record points to the same old file, so the pieces named after the file (`.part`, `.ytdl`, fragments) may be its own and are kept; only the ones named after this download's id (a redownload's temporary file) are deleted. Global: `library_unreachable`, `operation_pending`, `no_rows`; warning `mixed_offsets` when the rows do not share one folder and offset. The fingerprint covers the records (state, library, folder, file, removed mark), the file status, the chosen files (library, device, inode, size, date) and the pieces.
- **Execution** (`POST /library-check/relink`, the same rows plus `fingerprint`): holding the library guard, the preview is computed again; it applies only when it has no error and the same fingerprint (else 409 with the new preview). One flush saves every record; then the pieces are deleted (a piece that cannot be deleted is a warning of the answer, and shows up in the next check). Every change and every deleted piece is logged on `anime.library` with before → after: undoing a relink means putting those values back by hand. The answer gives, for each relinked series, the season folder that now fits it (a fresh check of the series; if that check fails, the relink stays done and only the proposal is missing): the page opens the normal drawer pre-filled with it.
- **Manual pick** (`GET /library-check/unowned-files?folder=&library=`): the video files of a folder of a library (`series` by default, or `films`) that no record uses (byte for byte; not hidden, not links, without a `.part` next to them), for an episode whose name no offset gives (e.g. an OVA renamed `…_OVA_32-33…` to cover two Plex episodes).

### 8.8 Removed mark (`LibraryRemovedMarks`)

`anime_episode_download.removed_at` (migration `Version20261212004145`) marks a download whose file is gone on purpose (a series deleted, a recap not kept). Nothing is deleted from disk and the state does not change.

- **Mark:** completed downloads whose file is missing, or failed or cancelled after a completed attempt (a redownload) whose file is missing, not marked yet. It needs the library: with an unmounted disk every file looks missing. A pending automatic retry is stopped with a closing attempt (same error state, "Automatic retries stopped: marked as removed…"), so its scheduled message is dropped; that message is then the last error shown in the downloads table. The page offers the mark for the completed `moved` records too, since a candidate is only a file with a fitting name, but they start unticked and a warning says that Relink (§8.7) is their usual fix.
- **Unmark:** clears the mark.
- **Redownload:** marked downloads not queued nor being downloaded are queued again with `retryDownload()` (the guard is taken once for all). It needs the library: with an unmounted disk yt-dlp would write under the empty mount point. Warnings: the provider page may be gone for old episodes; a folder that does not exist is created again at the old path. The mark stays until a download of it completes (`markCompleted()` and the worker clear it), so a failed redownload stays marked.
- **Effects:** the same episode arriving again is not queued (§4.4); the library check reports the download as `removed` and never looks for its file; the reorganization treats it as any download whose file is missing (`source_missing`); the downloads table shows a "Removed" tag.
- **Routes:** `POST /library-check/removed/preview` (`{action: mark|unmark|redownload, ids}`: one row per download, eligible or the reason why not, warnings `retry_pending`, `may_fail`, `folder_missing`) and `POST /library-check/removed` (same body plus `fingerprint`: 409 with the new preview when it changed; for a redownload the outcome of each retry).

**In the page**, every action works like the season folder drawer: a preview with every row (before → after, changed parts highlighted), rows to tick, a confirmation with a summary, a 409 replacing the preview when something changed, then the result; the report is then marked as out of date ("Run check again").

---

## 9. API Summary

All routes are under `anime.<domain>/api` and need `ROLE_USER_ANIME`; the ones marked **admin** need `ROLE_ADMIN_ANIME`.

The session is locked while a request uses it, so the other requests of the same user wait, on every site. The requests that read a provider page (`POST /downloads`, `POST /{tracker}/anime/{id}/missing-episodes`) and the one of the Dashboard, which reads the library disk, save the session before they start.

| Route | Purpose |
| :--- | :--- |
| `GET /{tracker}/list-anime/table`, `GET /{tracker}/list-anime/{id}` | Cached anime list (StandardTable; with `missing`: `{count, episodes, own}`, null when nothing is looked for, and the filter `missing` with the value "missing", §6.11) and one entry |
| `GET /{tracker}/list-anime/search?q=` | Search the cached list by title or id, with each result's season folder (§3) |
| `POST /{tracker}/list-anime/refresh` (admin) | Queue a refresh of the cached list (§3.1): `202` with `{refresh}`, its state, or the one of the refresh already waiting or running |
| `GET /{tracker}/anime-title/{id}` | Title read from the tracker page |
| `GET /{tracker}/anime/{id}/missing-episodes` | The missing episodes of an anime of the list, with or without season folder (§6.11): `{missing}`, null when its list status is not downloaded automatically or it is not in the list |
| `POST /{tracker}/anime/{id}/missing-episodes` (admin) | Look for them on the provider page (§6.11): body `{url}` (null: the page of the latest accepted download). A `POST` because it reads another site, but nothing is saved. Answers `{status, message, provider, page_url, missing, not_out, episodes, found, not_found, listed, partial}`; 400 for a URL of no provider, 404 when the anime has no season folder and is not in the list, 422 for an invalid URL |
| `GET /{tracker}/anime/{id}/downloads` | Downloads of an anime, whatever tracker triggered them (§4.14): `{total, by_state, recent, limit}`; 404 for an unknown tracker |
| `GET /downloads/table` | Downloads with trigger tracker, `title` (of the trigger anime in the cached list, null when it is not there), last error, attempt count, `next_retry_at`, `retry_index` and `file_status` (§8.6) |
| `POST /downloads` (admin) | Scrape a page and handle its episodes (§4.4). Body `{url, all, filter, manual, save, episode_urls?}` (without `manual: true` the automatic filter applies, and a cancelled or deleted episode is not queued, §4.4, §4.15); answers `{results: [{episode_url, provider_episode, outcome, message, selectable, default_selected, no_season_folder, retired, download}], missing}`; 400 (unsupported URL, anime not listed, automatic download refused, negative episode), 409 (library busy), 422 (invalid body, empty `episode_urls`), 502 (provider page unreadable) |
| `GET /downloads/{id}` | One download with its attempts, `running`, `interrupted` and `file_status` |
| `GET /downloads/live` | `{running}`: the downloads running right now (§4.11); `null` while the library is busy |
| `POST /downloads/{id}/retry` (admin) | Manual retry (§4.6): one result row as above (no provider episode: `episode_url` and `provider_episode` are null); 409 while running or rejected |
| `POST /downloads/{id}/switch-provider` (admin) | Switch provider and download (§4.7) |
| `POST /downloads/{id}/cancel` (admin) | Stop a queued, waiting or running download (§4.15): one result row as above; 409 when there is nothing to stop |
| `POST /downloads/{id}/delete` (admin) | Delete the record of a download that does not run (§4.15): body `{delete_file}` (false by default); answers `{ok: true}`; 409 with the reason |
| Season folder routes | See §6.8 |
| `GET /library-check` (admin) | Read-only library check (§8) |
| `POST /library-check/relink/preview`, `POST /library-check/relink` (admin) | Relink records to files found on disk (§8.7) |
| `GET /library-check/unowned-files?folder=&library=` (admin) | Video files of a folder of a library that no record uses, for a manual pick (§8.7) |
| `POST /library-check/removed/preview`, `POST /library-check/removed` (admin) | Mark, unmark or redownload downloads whose file is gone on purpose (§8.8) |
| `GET /dashboard/missing-episodes` (admin) | The "Missing episodes" card of the Dashboard (§12), for the main tracker: `{tracker, disk_read, rows}`, each row `{id, title, status, count, not_out, reasons: [{reason, count, episodes}]}`; `title` and `status` are null for an anime that is no longer in the list |
| `GET /dashboard/sequels` (admin) | The "Sequels not in the list" card of the Dashboard (§12.2), for the main tracker: `{tracker, read, rows}`, each row `{id, title, format, start_date, url, after, hidden}`; `after` has the titles of the anime it follows, `read` is false until the sequels of one anime were read |
| `POST /dashboard/sequels/{tracker}/{id}/hide`, `POST /dashboard/sequels/{tracker}/{id}/restore` (admin) | Hide a sequel for good, and show it again (§12.2): `204` |
| `GET /settings`, `PUT /settings` (admin) | Read and save the settings of the Settings page (§11) |
| `GET /file-roots` | The libraries of the file manager pages (§10): `[{key, available}]`, `key` = `series` or `films` (only when it is configured), `available` = false when its folder is missing or cannot be read. Never a path |
| `GET /files/*`, `POST /files/*` (admin, except `POST /files/position` and `POST /files/recent*`: what each user opened) | File manager of the series library (§10) |
| `GET /film-files/*`, `POST /film-files/*` (admin, with the same exceptions) | File manager of the films library (404 without `ANIME_FILM_FOLDER`), also the folder picker of a films season folder (§6.10, §10) |

---

## 10. File Managers

Two controllers mount the shared CoreBundle `FileManagerTrait`, one per library:

| Controller | Routes | Root | Used by |
| :--- | :--- | :--- | :--- |
| `ApiFilesController` | `/api/files/*` | `ANIME_BASE_FOLDER` | "Series Files" page; the folder picker of a series season folder (§6.7) and of Relink (§8.7) |
| `ApiFilmFilesController` | `/api/film-files/*` | `ANIME_FILM_FOLDER` | "Film Files" page; the folder picker of a films season folder (§6.10) and of Relink |

The routes, their parameters and their rules are in the [file manager guide](../CoreBundle/src/Model/FileManager/README.md). In short:

- **Read** (`ROLE_USER_ANIME`): the folder tree, the files of a folder, the metadata, the preview, the thumbnails, the download, the content of a text file, the free space of the disk. This includes the temp folder, which is inside the series library.
- **Write** (`ROLE_ADMIN_ANIME`, `getFileManagerWriteRole()`; `403` for the others): create folders and files, edit a text file (a `.plexmatch`), rename, copy or move a file, extract a `.zip`, rename or delete a folder, delete a file, upload files and folders. A file of any size can be uploaded, a large one in parts, which are in a hidden folder `.fm-uploads` until the last one; the library check does not look in hidden folders ([guide](../CoreBundle/src/Model/FileManager/README.md#uploads)). Several files and folders can be selected and deleted together, with the progress and the reason of each failure ([guide](../CoreBundle/src/Model/FileManager/README.md#several-files-at-once)). Several files can be copied or moved (cut, then "Paste here" in another folder of the same library). A move on the same disk is done at once. A copy, and a move to another disk, go on in the background, on the `files_async` worker: the panel in the header (§3.1) shows how far they are, with "Stop" ([guide](../CoreBundle/src/Model/FileManager/README.md#copy-and-move)). A `.zip` is extracted by the same worker, in a new folder next to it ([guide](../CoreBundle/src/Model/FileManager/README.md#extract-an-archive)). The library check does not see its files until all of them are there. The page passes `readOnly={!isAdmin}` (`useIsAnimeAdmin`) to the file manager, which hides these actions from the other users and while the user is loading.
- **The pages** (`files/FilesPage.jsx`, one for both):
  - Each library is an entry of the menu, "Series Files" (`/files/series`) and "Film Files" (`/files/films`). Without a films library there is one entry, "Files". The menu knows it from the page itself: `IndexController` writes the keys of the libraries that exist in `data-libraries`, `app.js` reads them, and `MainLayout` lists them at once, without a request.
  - `/files`, or a library that does not exist (the films one too, when it is not configured), goes to `/files/series`. The open folder follows the library (`/files/series/Some Show/Stagione 1`): Back and Forward move between folders, a reload stays there, and the address can be shared. "Copy link", for every user, gives the address of a folder, or of a file (`?file=`), which opens its folder with the file highlighted and the preview open. A folder that is gone opens the nearest one above it, with a message ([guide](../CoreBundle/src/Model/FileManager/README.md#links-the-open-folder-in-the-address)).
  - `GET /api/file-roots` (`ApiFileRootsController`, `ROLE_USER_ANIME`) tells which libraries there are, by key and never by path, and whether their folders can be read right now.
  - The page of a library whose folder is missing or cannot be read shows "folder not reachable" with "Try again", and its entry stays in the menu. When the list itself cannot be loaded, the page says so, with "Try again".
  - The button next to the path shows the files as a list or as a grid with thumbnails, a frame for an episode or a film. The choice is kept per browser, the same for both libraries ([guide](../CoreBundle/src/Model/FileManager/README.md#as-a-list-or-as-a-grid)).
  - The field in the header searches files and folders by name in the library shown, or only in the open folder ([guide](../CoreBundle/src/Model/FileManager/README.md#search)). Each library is searched by itself.
  - The entry of the other library opens its root in a new file manager: the files cut or copied in one library cannot be pasted in the other. A file moves between the libraries with its season folder (§6.10), which keeps the download records right.
  - A file opens in a new tab through `/direct` of its own library.
- **Player page** (`/videos?id=<path>`, `VideoPlayer`): plays a file of the series library by its path. No page links to it.
- **Resuming a video**: the preview and the player page save where the user left an episode or a film, and offer "Resume from 12:34" the next time, on any device. From 95% on it counts as watched and starts from the beginning. The files table marks the videos started and watched. The positions are of each user, and for each library by itself (keys `anime` and `anime_films`). A file renamed or moved in the file manager keeps its position; one moved by the site (a season folder that changes, the library check) or outside the site does not follow, since a file is known only by its path ([guide](../CoreBundle/src/Model/FileManager/README.md#where-a-video-was-left)).
- **Recent files**: the button in the header lists the files the user opened or played last in the library shown, with the progress of the videos ([guide](../CoreBundle/src/Model/FileManager/README.md#recent-files)).
- **Folder pickers**: the season folder drawer has a "+" that creates a folder (`POST …/make-folder`); the picker of Relink only reads. Both are in drawers and pages for admins only, so nobody sees a button that the server would refuse.
- **Inside the library**: every path and name goes through CoreBundle's `FileManagerRoot`. A path that is not plain (`.` or `..` segments, a `\`) is a `400`. A symbolic link is followed only while it stays inside the library, like in the library check (`LibraryScanner::isInsideLibrary()`): a link that leads outside, or a broken one, is not listed and answers `404`. This holds for each library by itself: a link from the series library to the films library leads outside. The root of a library cannot be renamed, moved, copied or deleted (`400`).
- **Missing library folder** (an unmounted disk): `503` with a message that asks whether the disk is mounted, and nothing is created, for both libraries. Without `ANIME_FILM_FOLDER` there is no films library, and its routes answer `404`.
- **No link with the records**: the file managers take no lock (§4.3) and do not update the download records or the season folders. After a change by hand, the library check (§8) shows what no longer matches.

Tests: `tests/AnimeBundle/Controller/ApiFileRootsControllerTest` (the libraries without films, with films, with a missing folder; no path in the answer; the role), `tests/BooksBundle/Controller/ApiFilesControllerTest` (roles and missing folder, on both controllers), `tests/AnimeBundle/Controller/ApiSeasonFoldersControllerTest` (the films routes without a films library, and with its folder missing) and the CoreBundle tests of the guide.

---

## 11. Settings Page (`AnimeSettings`)

"Settings" in the menu (`/settings`, `assets/components/settings/`), only for the admins: the other users are sent to Downloads, and the API refuses them. The first row of blocks is a form with one "Save" button. The blocks below it only show the rest of the configuration.

**What the admins choose**

| Choice | Without a saved value | Effect |
| :--- | :--- | :--- |
| Main tracker | MyAnimeList | Its list is refreshed every night (§3), and decides the automatic downloads (§4.4). The Dashboard is about it (§12) |
| Main provider | AnimeWorld | `mainProvider()`: the only site that the 5-minute check reads and that automatic downloads come from. After a change every series continues from the new site, without downloading again the episodes it has (§4.4) |
| User name, one per tracker | `MAL_USER`, `AL_USER` | Whose public lists are read. An empty field goes back to the one of `.env` |
| Statuses, one group per tracker | "Watching" and "Plan To Watch" | Which anime of the list are downloaded automatically while that tracker is the main one. With no status, nothing is downloaded automatically |

- **Storage:** `SavedAnimeSettings` (table `anime_settings`), one row with the id 1. The row exists only after the first save: until then the default values of the entity apply. The two values per tracker are JSON objects by tracker name.
- **Reading:** always through the service `AnimeSettings` (`mainTracker()`, `mainProvider()`, `trackerUser()`, `downloadStatuses()`). The workers see a change at their next message.
- **Saving** (`PUT /api/settings`): the body has every choice (`main_tracker`, `main_provider`, `tracker_users`, `download_statuses`, the last two with both trackers). An unknown tracker, provider or status answers 422. A main tracker without a user name, neither on the page nor in `.env`, answers 400.
- **Refresh after a save:** the lists of a tracker whose user name changed, and the ones of a new main tracker, are refreshed at once on `library_async` (`anime:cache-refresh`, §3.1; `refreshed` in the answer names the trackers). Without it, the automatic downloads would follow an old list, or an empty one, until midnight, and the episodes refused meanwhile would not be checked again. A wrong user name makes the refresh fail: the cached list stays, and the panel in the header says why.

**What the page only shows** (`configuration` in `GET /api/settings`)

| Block | Values | Where they come from |
| :--- | :--- | :--- |
| Addresses | Sites of the providers and trackers, their APIs, the AnimeWorld socket | `config/packages/anime.yaml`: a change needs a release |
| Folders and yt-dlp | Series library, temp folder, films library, path of `yt-dlp` | `.env.local` |
| Scheduled checks | Every scheduled `anime:` command, with its cron expression and its next run | `#[AsCronTask]` of the commands, read with the `ScheduledTaskManager` of the Background jobs page |
| Automatic downloads | Subtitled only (§4.1), the automatic retries (§4.6) | The code: `AnimeWorldProvider`, `DownloadRetryPolicy` |
| API keys | "Set" or "Not set" for each client id, secret and key | `.env.local`. The server never sends a value |

Tests: `tests/AnimeBundle/Controller/ApiSettingsControllerTest` (both routes, the secrets, the role, the refresh, also while another one runs), `tests/AnimeBundle/Service/AnimeSettingsTest` (defaults, saved values, automatic filter), `tests/AnimeBundle/Service/EpisodeDownloadManagerTest` (automatic and manual requests).

---

## 12. Dashboard

"Dashboard" is the first entry of the menu and the page at `/` (`assets/components/dashboard/`). It is only for the admins, because it shows things to do: the other users are sent to Downloads (`/downloads`), and the API refuses them.

- **Cards:** one for each kind of thing to do, side by side on a desktop and one under the other on a phone. Each card loads with its own request, so a slow one does not hold the others, and has its own error and empty text.
- **Tracker:** every card is about the main tracker of the settings (§11). The page has no selector: the server chooses the tracker, and its answers name it.
- **Recovery banner:** above the cards, as on the other pages (§4.14).

### 12.1 Missing episodes

**Which anime** (`GET /dashboard/missing-episodes`, `ApiDashboardController`): the ones that the "Not on disk" filter of the Season folders table finds (§6.11), whatever their list status, one row for each. A row has only the episodes of its anime, also when several anime share the folder: an episode that belongs to no anime (before the first offset) is in the count of the table, but in no row here. An anime without a season folder is not listed: the List Anime table with the same filter shows it, when its list status is downloaded automatically.

**The table:** title ("MyAnimeList #63053 (not in list)" for an anime that left the list), list status, and the missing episodes by reason, with a filter on the statuses and on the reasons. The number of missing episodes is a column from 1600 px, and the settings of the table add it on a smaller screen. On a phone the status is under the title. A row opens the detail of the season folder. The card loads again after a change made from a detail and at the end of a "Download", not with the live updates (§4.11): each load reads the disk.

**"Download"** (`MissingEpisodesCard.jsx`, `missingDownloads.js`) acts on the selected rows. Nothing is selected at the start.

| Episodes | What happens |
| :--- | :--- |
| Never downloaded | Looked for on the provider page (`POST /{tracker}/anime/{id}/missing-episodes`), then queued with the two requests of "Add download" (§4.10): a preview, and a save of the rows that the preview would tick at the start. So no file is replaced and no refusal is recorded. The episodes that may not be out yet are taken too when the page has them, as "Download missing" does |
| Failed or cancelled | The download is retried (§4.6), as with "Retry" in the detail. A cancelled redownload is not here: its file is missing, as before it |
| File missing | Nothing, unless the box "Also download again the N episodes whose file is gone" of the confirmation is ticked: the file may have been deleted on purpose. The confirmation says that the Library check can link a file that was moved |
| In progress, removed | Never: they do not count as missing |

- **Confirmation:** the names of the first five anime with something to download, and how many episodes there are of each kind. "Download" is disabled when the box is the only thing left to choose.
- **One anime at a time**, from the browser, with the progress and "Stop", which also stops an anime between two of its requests: `node-services` resolves the links of AnimeWorld one at a time, so more requests together would not be faster. Leaving the page stops the run. What was queued stays queued, and the workers download it by themselves, on the same queue as the new episodes of the day.
- **At most 50 episodes per request:** each link is resolved twice, and a long series in one request could reach the time limit of the server.
- **What cannot be done** is listed at the end with its reason, together with how many downloads of that anime were queued: no page, a page that cannot be read or is of another anime, episodes that are not on the page, episodes that the preview would not tick, episodes whose file would go to the temp folder (the anime left the list of the main tracker, and the list of the other one still has it). The row stays, and stays selected. Its detail takes the URL of another page (§6.11).
- **"Try again"** reads what each anime misses again (`GET /{tracker}/season-folders/{id}/details`) before it sends anything, so a download that is already queued is not sent twice, and one whose file is back is not downloaded again.
- **Off** while an operation waits for its recovery, and while the library cannot be read (an episode added by hand would look missing): the page says why. When the library stops answering during a run, the run stops.

Tests: `tests/AnimeBundle/Controller/ApiDashboardControllerTest` (rows, main tracker, role), `tests/AnimeBundle/assets/missingDownloads.test.js` (what is sent for each anime, and the reasons).

### 12.2 Sequels not in the list

The direct sequels of the anime completed or being watched that are not in the list of the main tracker, to add them there by hand: the site never writes to a tracker, and sends no notification.

**How they are found** (`anime:sequels:check [--limit=160]`, every night at 01:00 on `library_async`):

- A tracker gives the relations of one anime at a time, not with the list. So the command asks for one anime after the other (`fetchAnimeEntry()`, §3) and reads a part of the list each night: first the anime never read, then the ones read longest ago. With 1,000 anime, a new announcement can take a week to appear.
- **Which anime:** the ones of the main tracker with the status "Completed" or "Watching".
- **Which relation:** only "sequel", in every format (series, film, OVA, special...). The other relations, such as side stories, are left out. Only direct sequels: the third season is found when the second one is watched or completed.
- **Pace:** 1 second between two requests to MyAnimeList, which does not publish a limit, and 2 seconds to AniList, which allows 30 requests a minute.
- **Storage:** `anime_list_sequels` (`ListAnimeSequels`), one row for each anime read, with its sequels as the tracker gives them and the time. It is saved after each anime, so a run that is cut continues at the next one. The rows of `anime_list` cannot hold them, because every refresh deletes and inserts them again.
- **Errors:** an anime that cannot be read keeps the sequels it had, and is tried again after the others. The command stops, with the exit code 1, after 3 errors one after the other. An answer that does not come is an error like the others: MyAnimeList leaves out one now and then. As every scheduled command, it is then tried again up to 3 times and ends in the failed messages of the **Background jobs** admin page.
- **The whole list at once**, for the first time or after a change of the main tracker: `bin/console anime:sequels:check --limit=2000`, about 20 minutes for 1,000 anime of MyAnimeList. Run it in a console: on the queue it would hold the check for new episodes until its end.

**The card** (`GET /dashboard/sequels`, `SequelsCard.jsx`): the title, with the link to its page on the tracker, the anime that it follows, the type and the start, which can be only a month or a year. First the ones without a date and the ones to come, then the newest.

- What is in the list, with any status, is left out when the card is read. So a sequel added on the tracker goes away at the next refresh of the list, and "Sync" in the card starts one (§3.1).
- **"Hide"** removes a sequel for good, for every admin (`anime_hidden_sequel`, `HiddenSequel`). "N hidden" shows the hidden ones instead of the others, with "Restore". On a phone its button has only the icon.
- An empty card says whether nothing was read yet, or there is nothing to add.
- **A sequel that is already out is not downloaded when it is added.** The check for new episodes (§4.1) takes only the episodes that come out after the anime is in the list, with a status downloaded automatically. The earlier ones are for "Add download", or for "Download missing" (§6.11).

Tests: `tests/AnimeBundle/Command/AnimeSequelsCheckCommandTest` (what is read and saved, the pace, the errors), `tests/AnimeBundle/Repository/ListAnimeSequelsRepositoryTest` (the order), `tests/AnimeBundle/Controller/ApiDashboardControllerTest` (what is left out, "Hide", role), `tests/AnimeBundle/assets/sequelDates.test.js` (the dates and their order).
