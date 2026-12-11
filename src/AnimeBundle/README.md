# Anime Bundle (`AnimeBundle`) — Feature Guide

The **`AnimeBundle`** serves `anime.<domain>`. It caches the user's **MyAnimeList** and **AniList** lists, downloads new episodes from **AnimeWorld** and **AnimeUnity** with `yt-dlp` into a Plex-style library, and maps each tracker entry to a **season folder** with an optional **episode offset**.

---

## 1. Feature Overview

| Feature | Details |
| :--- | :--- |
| **List cache** | MyAnimeList and AniList anime/manga lists cached in `list_anime` / `list_manga`, refreshed every night (MyAnimeList) or on demand |
| **New episode check** | Every 5 minutes the AnimeWorld home page is read and new episodes of listed anime are queued |
| **Manual downloads** | From the site, the API, or `anime:add-download` |
| **Download worker** | Messenger transport `anime_episode_download`, one `yt-dlp` run per download, with attempts and states |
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
| **New episode check** | `anime:check-new-episodes animeworld`, scheduled every 5 minutes on `core_async` | Reads only the subtitled tab of the AnimeWorld home (`data-name='sub'`): dubbed episodes are never picked. AnimeUnity has no home reader yet. |
| **Site / API** | `POST /api/downloads` (`EpisodeDownloadRequest`: `url`, `all`, `filter`, `save`, `delay`) | Also used by an external program that listens to the AnimeWorld socket. |
| **Console** | `anime:add-download <url> [--all] [--no-filter] [--simulate]` | `--simulate` scrapes and numbers without saving. |
| **PHP socket listener** | `anime:aw-socket-listener` | Not used: it does not reconnect after a network drop. It skips dubbed releases. |

### 4.2 Scraping (`AnimeProviderInterface`)

Providers are found by the `anime.provider` tag key, or by matching the request URL against their URL regex.

- **AnimeWorld** (`AnimeWorldProvider`): reads the anime page, the MyAnimeList and AniList ids from its buttons, and the active episode (or every episode with `all`). The download link and the file name come from the node service for each episode; a missing link raises `ScrapeParsingException`.
- **AnimeUnity** (`AnimeUnityProvider`): reads the `video-player` attributes of the page (anime, episodes, tracker ids), then the `window.downloadUrl` of each embed page. The file name comes from the `filename` query parameter, the video name, or the last URL segment, with spaces turned into underscores. Today it always returns every episode of the page.

Each episode becomes a `ScrapedEpisode`: provider, page URL, page episode number, download URL, provider file name and tracker ids.

### 4.3 Trigger tracker, folder and numbering (`EpisodeDownloadManager::processDownloadRequest`)

For each scraped episode:

1. **Trigger tracker.** With `filter` (the default), it is the first scraped tracker id found in the list cache; if none is, `CacheAnimeNotFoundException` is raised (the API answers 400). Without `filter`, it is simply the first scraped tracker. Every scraped tracker is stored in `episode_download_tracker`; the trigger one has `is_trigger = 1`.
2. **Folder and offset.** `AnimeFolderResolver` looks up the season folder of the trigger tracker (tracker + id). Without one, the download goes to `ANIME_TEMP_FOLDER` with offset 0.
3. **Numbering.** `EpisodeNumberCalculator::compute()` gives the episode string, the number list and the file name (§5). An offset that would make a number negative raises `InvalidEpisodeNumberException` (the API answers 400); warnings are logged.
4. **Record.** An `EpisodeDownload` is built in state `created` with a first `EpisodeDownloadAttempt`. `original_episode` and `original_file` keep the provider values; `episode`, `episodes` and `file` hold the numbered ones.
5. **Queue.** With `save` (the default), everything is flushed and one `EpisodeDownloadMessage(attemptId)` per download is dispatched on `anime_episode_download`, optionally delayed by `delay` seconds.

`checkNewEpisodes()` (the 5-minute check) skips home entries whose page URL is already in `episode_release` (unique on page URL + provider), records the new ones, runs the same steps with `save = false`, then flushes once and dispatches. Anime not in the list are skipped silently. Any other error (for example an episode without a download link yet) aborts the whole run, which is retried from scratch 5 minutes later.

### 4.4 Worker (`EpisodeDownloadMessageHandler`)

1. Loads the attempt of the message and its download.
2. Sets the download and the attempt to `downloading` (with the start time) and flushes.
3. Runs `YoutubeDlDownloader`: `yt-dlp` writes `file` into `ANIME_BASE_FOLDER` + `folder`, with fragment retries and unavailable fragments skipped. Progress lines are logged.
4. Sets both to `completed`, or to `error_downloading` with the error message and trace on the attempt. Every error is caught, so Messenger never sees a failure: the `retry_strategy` of the transport (3 retries) and its failure transport `anime_episode_download_failed` never come into play.

`yt-dlp` defaults matter: it **resumes** an existing `.part` file, and when the final file already exists it **skips the download**, which the worker then records as `completed`.

### 4.5 States

| State | Meaning |
| :--- | :--- |
| `created` | Queued, not started |
| `downloading` | A worker started it |
| `error_downloading` | `yt-dlp` failed; the attempt has the error |
| `completed` | The file is in place (or already was) |
| `error_starting` | Declared in the enum and shown by the frontend, but never set |

### 4.6 Manual retry (`POST /api/downloads/{id}/retry`)

`retryDownload()` asks the provider for a fresh download link, resets the download to `created`, adds a new attempt, deletes `folder/file` if it exists, and dispatches the new attempt.

### 4.7 Known limitations

- Nothing prevents two records on the same file (a page added twice, an episode republished with a new page URL, the same episode from two providers).
- The worker does not check the current state, and a manual retry deletes the file even while it is being downloaded.
- One episode without a download link aborts the whole new episode check.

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

- New downloads whose **trigger tracker** matches use that folder and that offset (§4.3). Existing downloads are not renumbered when the offset changes.
- `POST /api/{tracker}/season-folders` creates one (the folder must exist). It also moves the files of the downloads linked to that anime on **any** tracker into the folder, one by one, without renumbering them and without checking the destination: the move overwrites an existing file.
- `DELETE /api/{tracker}/season-folders/{id}` removes the row and leaves the files where they are.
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
| `GET /downloads/table` | Downloads with trigger tracker, last error and attempt count |
| `POST /downloads` (admin) | Scrape a page and queue its episodes (§4.3) |
| `GET /downloads/{id}` | One download with its attempts |
| `POST /downloads/{id}/retry` (admin) | Manual retry (§4.6) |
| Season folder routes | See §6 |
| `/files/*` | File manager of the library |
