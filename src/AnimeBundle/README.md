# Anime Bundle (`AnimeBundle`) — Feature Guide

The **`AnimeBundle`** serves `anime.<domain>`. It caches the user's **MyAnimeList** and **AniList** lists, downloads new episodes from **AnimeWorld** and **AnimeUnity** with `yt-dlp` into a Plex-style library, and maps each tracker entry to a **season folder** with an optional **episode offset**.

---

## 1. Feature Overview

| Feature | Details |
| :--- | :--- |
| **List cache** | MyAnimeList and AniList anime/manga lists cached in `list_anime` / `list_manga`, refreshed every night (MyAnimeList) or on demand |
| **New episode check** | Every 5 minutes the AnimeWorld home page is read and new episodes of listed anime are queued |
| **Manual downloads** | From the site, the API, or `anime:add-download` |
| **Download worker** | Messenger transport `anime_episode_download`, one `yt-dlp` run per download, with attempts, states and automatic retries |
| **Library guard** | One lock serializes every operation that decides where a file is; a lock per download tells running from interrupted |
| **No duplicates** | One record per episode and file, one provider per series, republished episodes downloaded again |
| **Season folders** | One tracker entry → one folder of the library, with an episode offset applied to new downloads |
| **File manager** | Browse the library (`/api/files`, shared `FileManagerTrait`) |

---

## 2. Configuration

`config/packages/anime.yaml` (root) feeds the bundle parameters:

| Parameter | Source | Meaning |
| :--- | :--- | :--- |
| `anime.base_folder` | `ANIME_BASE_FOLDER` | Library root on disk; every `folder` stored in the database is relative to it |
| `anime.temp_folder` | `ANIME_TEMP_FOLDER` (default `/0000-temp`) | Folder, relative to the root, for downloads of anime without a season folder |
| `anime.youtube_dl.bin_path` | `YOUTUBE_DL_BIN_PATH` | `yt-dlp` executable |
| `anime.myanimelist.*` | `MAL_CLIENT_ID`, `MAL_CLIENT_SECRET`, `MAL_USER` | MyAnimeList API v2 client and the user whose list is cached |
| `anime.anilist.*` | `AL_CLIENT_ID`, `AL_CLIENT_SECRET`, `AL_USER` | AniList GraphQL API and the user whose list is cached |
| `anime.animeworld.*` | `AW_CLIENT_ID`, `AW_API_KEY` | AnimeWorld site URL and URL regex; socket credentials of the (unused) PHP listener |
| `anime.animeunity.*` | — | AnimeUnity site URL and URL regex |

The AnimeWorld download link is resolved by the shared `node-services` process (`GET /animeworld/extract-url`, client `node_services.client`).

**Roles:** `ROLE_USER_ANIME` reads everything; `ROLE_ADMIN_ANIME` adds downloads, retries them, refreshes the lists and edits season folders.

**Logs** (prod, `var/log/`): `anime-cache.log` (channel `anime.cache`), `anime-episode-downloader.log` (`anime.episode_downloader`), `anime-aw-handler.log` (`anime.aw_handler`).

---

## 3. Trackers and List Cache

`AnimeTrackerLocator` finds the trackers by their `anime.tracker` tag key: `myanimelist` (`MyAnimeListTracker`) and `anilist` (`AniListTracker`).

- `anime:cache-refresh <anime|manga> [--tracker myanimelist|anilist|all]` replaces the cached list of a tracker in one transaction, so a failed fetch never leaves an empty cache. It runs every night for MyAnimeList (`#[AsCronTask('@midnight')]` on `core_async`) and from the site (`POST /api/{tracker}/list-anime/refresh`, run asynchronously).
- `list_anime` stores id, tracker, title (MyAnimeList main title, AniList romaji), English title, media type, episode count, status and NSFW flag.
- `existsInAnimeCache(id)` tells whether an anime is in the user's list: it is the filter of the automatic downloads.
- `GET /api/{tracker}/anime-title/{id}` reads a title from the tracker page (`og:title`), for anime that are not in the list.

---

## 4. Download Pipeline

### 4.1 Where downloads come from

| Source | Entry point | Notes |
| :--- | :--- | :--- |
| **New episode check** | `anime:check-new-episodes animeworld`, scheduled every 5 minutes on `core_async` | Reads only the subtitled tab of the AnimeWorld home (`data-name='sub'`): dubbed episodes are never picked. AnimeUnity has no home reader yet, so series that switched to AnimeUnity get new episodes only by hand. |
| **Site / API** | `POST /api/downloads` (`EpisodeDownloadRequest`: `url`, `all`, `filter`, `save`, `delay`) | Also used by an external program that listens to the AnimeWorld socket. Answers one `{outcome, message, download}` per episode (§4.4). |
| **Console** | `anime:add-download <url> [--all] [--no-filter] [--dry-run]` | Same as the site's "Add download": a table with each episode (download id, page number → numbered episode, folder, file, result and reason) and a summary per result. `--all`: every episode of the anime page; `--no-filter`: also anime not in a cached list; `--dry-run`: shows what would be done without saving anything nor touching any file. Exit code 2 for an unsupported URL, 1 for an anime not in the lists (with the `--no-filter` hint), an invalid offset, an unreadable provider page or a blocked library. |
| **PHP socket listener** | `anime:aw-socket-listener` | Not used: it does not reconnect after a network drop. It skips dubbed releases and clears the entity manager after each episode, so it never reuses a stale season folder. |

### 4.2 Scraping (`AnimeProviderInterface`)

Providers are found by the `anime.provider` tag key, or by matching the request URL against their URL regex.

- **AnimeWorld** (`AnimeWorldProvider`): reads the anime page, the MyAnimeList and AniList ids from its buttons, and the active episode (or every episode with `all`). The download link and the file name of each episode come from the node service.
- **AnimeUnity** (`AnimeUnityProvider`): reads the `video-player` attributes of the page (anime, episodes, tracker ids), then the `window.downloadUrl` of each embed page. The file name comes from the `filename` query parameter, the video name, or the last URL segment, with spaces turned into underscores. Today it always returns every episode of the page.

Each episode becomes a `ScrapedEpisode`: provider, page URL, page episode number, download URL, provider file name and tracker ids. **An episode whose link cannot be resolved is still returned**, without URL and file name and with the reason in `getLinkError()`: one episode announced before its file is online never hides the others. Only an unreachable or unparsable anime page fails the whole scrape.

`resolveEpisodeFile(episodeUrl)` gives a fresh link and file name for one episode page; the worker uses it for retries (links expire).

### 4.3 Library guard and download locks (`AnimeLibraryGuard`)

Two kinds of Symfony locks (`LOCK_DSN`, flock files in `/tmp`, shared by php-fpm and the Supervisor workers):

- **The guard** (`anime.library`) serializes everything that decides where a file is or which name it has: creating downloads, a worker starting and finishing a run, manual retries, provider switches, season folder creation and deletion. Workers and commands wait for it; web requests wait at most 5 seconds and then answer **409** ("another operation on the anime library is running"). It is re-entrant inside one process. Network calls (scraping, link renewal) always happen outside it.
- **A download lock** (`anime.download.<id>`) is taken by the worker, holding the guard, and kept for the whole `yt-dlp` run. `yt-dlp` inherits it: if the worker dies, the lock stays held until `yt-dlp` ends too, so nobody touches a file still being written. Download locks are taken or probed only while holding the guard (with flock, a probe takes the lock for an instant; outside the guard it could make a worker believe someone else is downloading).

**Running or interrupted.** A `downloading` download is *running* while some process holds its lock, and *interrupted* otherwise (its worker died). `EpisodeDownloadManager::isRunning()` adds one exception for the deploy that introduced the lock: an attempt without `worker` was started by an older worker that took no lock, and counts as running for 30 minutes after its start.

The file manager (`/api/files`) is outside the guard: moving or renaming files of a series by hand is at the user's risk.

### 4.4 Creating downloads (`EpisodeDownloadManager::processDownloadRequest`)

The page is scraped first, outside the guard. Then, holding the guard, for each scraped episode:

1. **Trigger tracker.** With `filter` (the default), it is the first scraped tracker id found in the list cache; if none is, `CacheAnimeNotFoundException` is raised (the API answers 400). Without `filter`, it is simply the first scraped tracker. Every scraped tracker is stored in `episode_download_tracker`; the trigger one has `is_trigger = 1`. A **series** is a trigger tracker + id: only the trigger tracker counts, everywhere.
2. **One provider per series.** The series follows the provider of its most recently *accepted* download (`accepted_at`, or the creation time for downloads recorded before it existed). An episode from another provider is recorded as `rejected_provider` (no folder, no file, the reason on its attempt), logged as a warning, and not queued; the same refused page is never recorded twice. "Switch provider and download" accepts it (§4.7).
3. **The same episode is never recorded twice.** An accepted download of the same series, same provider and same page number ("07" = "7", "7-8" = "7_8") is the same episode when it also comes from the same anime page (the page URL without its last segment) or has the same provider file name: AnimeWorld sometimes republishes an episode with a new link, or moves an anime to a new page, but may also split a series on two anime pages whose numbering restarts (part 2, episode 1), which are different episodes. Without trigger tracker, the same page URL is the same episode. Instead of a new record:

   | Existing download | Same page URL | New page URL (republished) |
   | :--- | :--- | :--- |
   | `error_downloading`, `error_starting` or interrupted | retried | retried with the new page |
   | `created` (queued) | `already_queued` | retried with the new page (the old message becomes stale) |
   | `downloading`, running | `in_progress` | `in_progress` (the 5-minute check will see it again) |
   | `completed`, file on disk | `already_downloaded` | `redownload`: downloaded again, the file is replaced at the end |
   | `completed`, file missing | retried | retried with the new page |

   A retried or republished download keeps its file name and its provider originals (`original_episode`, `original_file`), even if the republished file has another provider name: only its page and its link change. One recorded without a link gets its file name from the new scrape, and becomes `rejected_collision` if that name belongs to another download. When the page URL changes, the partial files of the download (`.part`, `.ytdl`, a half-done redownload) are deleted first: resuming them with the new file would splice two different files.
4. **After a provider switch.** If the episode exists with the provider the series left: completed, queued or running, nothing is done (`already_downloaded`, `already_queued`, `in_progress`); failed, waiting for its link or interrupted, it is retired (it becomes `rejected_provider` with no folder and no file, its pending automatic retry goes stale and its partial files are deleted) and the episode is downloaded with the new provider. A failed download whose complete file is still on disk (a failed redownload) is never retired: the episode counts as downloaded. A `rejected_provider` download of the episode from the new provider is accepted instead of recording a new one.
5. **New download.** `AnimeFolderResolver` reads the season folder of the trigger tracker fresh from the database (folder and offset; else `ANIME_TEMP_FOLDER`, offset 0) and `EpisodeNumberCalculator::compute()` gives the episode string, the numbers and the file name (§5). An offset that makes a number negative raises `InvalidEpisodeNumberException` (the API answers 400).
   - **Collision:** if another accepted download already uses exactly that folder and file (compared byte for byte, because the database collation ignores case and the filesystem does not), the episode is recorded as `rejected_collision`, with no folder and no file; the same refused page is never recorded twice.
   - **No link yet:** recorded as `error_starting` (folder set, no file) and an automatic retry is scheduled (§4.6).
   - Otherwise it is recorded as `created`, with `accepted_at` set, and queued.
6. **Queue.** With `save` (the default), everything is flushed and the queued attempts are dispatched as `EpisodeDownloadMessage(attemptId)` on `anime_episode_download` (new downloads delayed by `delay` seconds, automatic retries by their own delay). `original_episode` and `original_file` always keep the provider values.

**Outcomes** (`EpisodeDownloadOutcome`): `created`, `waiting_link`, `retried`, `redownload`, `already_queued`, `already_downloaded`, `in_progress`, `rejected_provider`, `rejected_collision`.

**The 5-minute check** (`checkNewEpisodes()`) reads the home, skips entries already in `episode_release` (unique on page URL + provider) and handles each new entry on its own: scrape, then the steps above. An entry is recorded in `episode_release` once handled, also when the anime is not in the lists or its offset is invalid (logged as an error). It is **not** recorded, so the next run tries it again, when its page cannot be reached or parsed, or when the same episode is being downloaded right now.

### 4.5 Worker (`EpisodeDownloadMessageHandler`)

1. **Link (outside the guard).** If the message's attempt is no longer the latest one of its download, nothing happens. A retry, a resumed download or a download without link gets a fresh link from the provider; the first attempt uses the one just scraped.
2. **Claim (holding the guard).** Everything is read again from the database. The attempt must still be the latest one and not have run yet; then, by download state:
   - `completed` or rejected: nothing;
   - `downloading` and running: the same attempt is checked again in 10 minutes (another worker, or a `yt-dlp` left running by a dead worker: its result is recorded once it ends; a duplicate check is harmless);
   - `downloading` and interrupted: if the file is complete on disk (no `.part`, `.ytdl` or redownload file next to it) and the download was never completed before, it is recorded as completed; otherwise the download resumes (`yt-dlp` continues the `.part`, or the redownload's temporary file). A redownload is never taken as finished from the old file;
   - `created`, or `error_*` with this attempt being a scheduled automatic retry: it starts.

   A link failure records `error_starting` (no link on the page yet: hourly retries) or, when the provider or the node service could not answer, `error_downloading` (retries after 5, 15, 45 minutes). A download without a file name gets it now, from the fresh link (with the same collision check as §4.4). If the download lock is held by another process (a `yt-dlp` left running), the message is sent again in 60 seconds. Otherwise the worker takes the download lock, records `downloading`, the start time and its `host:pid` on the attempt, and releases the guard.
3. **Download (without the guard).** `YoutubeDlDownloader` runs `yt-dlp` into `ANIME_BASE_FOLDER` + `folder`, with fragment retries and unavailable fragments skipped; progress is logged. When a completed download is downloaded again and its file exists, `yt-dlp` writes `.redownload-<id>-<file>` instead: the old file stays until the new one is complete.
4. **Result (holding the guard).** On success the temporary file (if any) replaces the old one and the download and attempt become `completed`. On failure they become `error_downloading`, with the error message and trace on the attempt, and the next automatic retry is scheduled. Then the download lock is released. If the result cannot be recorded (the move fails, the database connection dropped), the attempt is checked again in 5 minutes through the resume path. A season offset that makes the episode negative, found when a link arrives, records `error_starting` without automatic retry.

`yt-dlp` defaults matter: it **resumes** an existing `.part` file, and when the final file already exists it **skips the download**, which is then recorded as `completed`.

### 4.6 Retries

**Automatic** (`DownloadRetryPolicy`): after a failure, the worker (or the creation of a download without link) adds a new attempt with `retry_index` n and `scheduled_at`, and dispatches it with a Messenger `DelayStamp`. The download keeps its error state meanwhile; the table shows when the retry is due.

| Failure | Retries |
| :--- | :--- |
| `error_downloading` (`yt-dlp` failed) | 3, after 5, 15 and 45 minutes |
| `error_starting` (no download link yet) | 24, one per hour |

The count is per streak: the latest attempts that failed the same way, back to the first attempt or a manual retry (`retry_index` 0). A different failure starts its own schedule; 30 automatic attempts in a row stop in any case. A newer attempt (a manual retry, a republished page) makes a pending automatic retry stale.

Messenger's own retry is disabled (`retry_strategy.max_retries: 0`; without it Symfony would retry 3 times): a message failing with an unexpected error goes to `anime_episode_download_failed` and its download stays where it was: check that queue now and then, and send its messages back with `bin/console messenger:failed:retry --transport=anime_episode_download_failed`. `redeliver_timeout` is 30 minutes, above the longest download: the Doctrine transport hands a message to another worker only when its worker died, and that worker then resumes the interrupted download.

**Manual** (`POST /api/downloads/{id}/retry`, `retryDownload()`): refused (409) while the download is running and for rejected downloads. An interrupted download whose file is complete is just recorded as completed. Otherwise the download goes back to `created` with a new attempt (`retry_index` 0) and is queued; the worker renews the link. Nothing is deleted: a completed file is replaced only once the new one is complete (outcome `redownload`), and a `.part` is resumed.

### 4.7 Switching provider (`POST /api/downloads/{id}/switch-provider`)

Only for `rejected_provider` downloads ("Switch provider and download"). Refused (409) when the same episode is already queued, running or downloaded with another provider, or when its computed file belongs to another download (400 for a negative episode). A failed, waiting or interrupted download of the episode with the old provider is retired (§4.4 step 4). Otherwise the download gets its folder and file name from the season folder (read fresh), `accepted_at` = now, a new attempt, and is queued: from then on the series follows this provider, and new episodes from the old one are refused. Files already downloaded stay where they are.

### 4.8 States

| State | Meaning |
| :--- | :--- |
| `created` | Queued, not started |
| `downloading` | Claimed by a worker: running while its download lock is held, interrupted otherwise |
| `error_starting` | No download link yet; an automatic retry looks for it every hour for a day |
| `error_downloading` | `yt-dlp` failed; the attempt has the error; automatic retries after 5, 15, 45 minutes |
| `completed` | The file is in place |
| `rejected_provider` | Refused: the series follows another provider (§4.7) |
| `rejected_collision` | Refused: its file name belongs to another download |

Attempts use the same states. Each attempt also stores `retry_index`, `scheduled_at` (automatic retries) and `worker` (`host:pid`), and attempts are ordered by id.

### 4.9 Workers under Supervisor

The 12 `anime_episode_download` workers (`--limit=1 --time-limit=3600`) use the `messenger-download` program type ([`scripts/supervisor/messenger-download.conf.tpl`](../../scripts/supervisor/messenger-download.conf.tpl)): a stop or restart sends SIGTERM to the worker only, which finishes its running download and exits; after 30 minutes (`stopwaitsecs=1800`) the final SIGKILL reaches the whole process group (`killasgroup`), so no `yt-dlp` is left running without its worker. `stopasgroup` stays off: it would send SIGTERM to `yt-dlp` at once and abort the download. After deploying, apply it with `sudo scripts/setup-supervisor.sh`.

### 4.10 In the site (Downloads tab)

- **Table:** one tag per state (`error_starting` reads "Waiting for Link", the two rejections "Rejected (Provider)" / "Rejected (Collision)"); the state tooltip shows the last error and the pending automatic retry, and a "Next Retry" column shows when it is due.
- **Add download:** after the request, a notification counts the episodes per outcome and lists the reason of the ones waiting for a link or rejected.
- **Detail:** state (or "Interrupted" when `interrupted`), attempts, next automatic retry, worker and last error. "Retry" is disabled while the download runs and for rejected downloads; "Switch provider and download" appears for `rejected_provider` only. Both show the outcome and reload the detail; errors (409) show the server message.

The catalogs of states and outcomes are in `assets/components/downloads/downloadCatalogs.jsx`. Every API error meant for the user is an `AnimeUserFacingException` (`UserFacingHttpExceptionInterface`), so its message reaches the page also in production.

### 4.11 Known limitations

- AnimeUnity has no home reader: its episodes are only added by hand.
- Changing the offset of a season folder does not renumber or move the existing downloads (§6).
- The file manager is outside the guard (§4.3).

---

## 5. Episode Numbering (`EpisodeNumberCalculator`)

`compute(originalEpisode, originalFile, offset)` returns an `EpisodeNumbering` (numbers, episode string, file name, warnings). It always works from the **provider originals**, never from previously computed values, so the same inputs always give the same name.

| Rule | Example |
| :--- | :--- |
| The page number is parsed as a number, a decimal or a range; integer ranges are expanded in `episodes` | `"7-9"` → `[7, 8, 9]` |
| The offset is added to every number | `3` + 12 → `15` |
| The episode string writes ranges as first-last | `[19, 20, 21]` → `"19-21"` |
| **Offset 0 keeps the provider file name byte for byte** | `X_Ep_07_SUB_ITA.mp4` stays as is |
| With an offset, the number after the **last marker** of the file name is replaced | `KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4` +12 → `KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4` |
| Digits in the title (like a season number) are never touched | the `3` of `Hitorigoto3` above |
| Markers: `Ep`, `Episode`, `Episodio`, `OVA`, `Special`, `Movie` (any case), after `_`, `.`, `-` or a space, optionally followed by one of them | `_Ep_03`, `_EP03`, ` - Episode 03`, `_OVA_01` |
| Zero padding is kept: the integer part keeps at least its width in the file name | `Show_Ep_13` −12 → `Show_Ep_01`; `Ep_99` +1 → `Ep_100` |
| Ranges and decimals are renamed too | `Ep_07-08` +12 → `Ep_19-20`; `Ep_14.5` +12 → `Ep_26.5` |
| **The page number wins**: the file number is replaced whatever it was | page 13, `…_Ep_49…`, +12 → `…_Ep_25…` |
| OVA, Special and Movie are offset like episodes (Plex/TheMovieDB keep them in season 0, where they shift) | `_OVA_01` +2 → `_OVA_03` |
| A negative result is an error; 0 is valid | page 5, −12 → `InvalidEpisodeNumberException` |

**Warnings** (`EpisodeNumberingWarning`, only with a non-zero offset):

| Warning | When | Effect |
| :--- | :--- | :--- |
| `unparsed_episode` | The page number is not a number nor an ascending range (`OVA`, `12v2`) | Nothing is offset; provider values are kept |
| `missing_marker` | No marker followed by a number in the file name (`…_Movie_SUB_ITA.mp4`) | The file name is kept |
| `file_number_mismatch` | The file number differs from the page number | The page number is used |

---

## 6. Season Folders

A `season_folder` row maps a tracker entry (`id` + `tracker`) to a `folder` of the library and an `episode_offset` (default 0).

- New downloads whose **trigger tracker** matches use that folder and that offset (§4.4). Existing downloads are not renumbered when the offset changes.
- `POST /api/{tracker}/season-folders` creates one (the folder must exist), holding the library guard. It also moves the files of the downloads linked to that anime on **any** tracker into the folder, without renumbering them. Before moving anything it refuses (409) when one of those downloads is running or when a destination file already exists, so nothing is overwritten.
- `DELETE /api/{tracker}/season-folders/{id}` removes the row (holding the guard) and leaves the files where they are.
- `GET /api/{tracker}/season-folders/table`, `GET /api/{tracker}/season-folders/{id}` and `GET /api/{tracker}/season-folders/{id}/downloads` (each download with `file_exists`) feed the frontend.

---

## 7. API Summary

All routes are under `anime.<domain>/api` and need `ROLE_USER_ANIME`; the ones marked **admin** need `ROLE_ADMIN_ANIME`.

| Route | Purpose |
| :--- | :--- |
| `GET /{tracker}/list-anime/table`, `GET /{tracker}/list-anime/{id}` | Cached anime list (StandardTable) and one entry |
| `POST /{tracker}/list-anime/refresh` (admin) | Refresh the anime list cache asynchronously |
| `GET /{tracker}/list-manga/table`, `GET /{tracker}/list-manga/{id}`, `POST /{tracker}/list-manga/refresh` (admin) | Same for manga |
| `GET /{tracker}/anime-title/{id}`, `GET /{tracker}/manga-title/{id}` | Title read from the tracker page |
| `GET /downloads/table` | Downloads with trigger tracker, last error, attempt count, `next_retry_at` and `retry_index` |
| `POST /downloads` (admin) | Scrape a page and handle its episodes (§4.4): `[{outcome, message, download}]`; 400 (unsupported URL, anime not listed, negative episode), 409 (library busy), 502 (provider page unreadable) |
| `GET /downloads/{id}` | One download with its attempts, `running` and `interrupted` |
| `POST /downloads/{id}/retry` (admin) | Manual retry (§4.6): `{outcome, message, download}`; 409 while running or rejected |
| `POST /downloads/{id}/switch-provider` (admin) | Switch provider and download (§4.7) |
| Season folder routes | See §6 |
| `/files/*` | File manager of the library |
