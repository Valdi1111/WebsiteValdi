# WebsiteValdi

A modular, multi-subdomain web platform built with **Symfony 8.2**, **Doctrine ORM 3**, **React 19**, and **Ant Design 6** (bundled via **Webpack Encore**), served behind **Caddy + Mercure Hub** with asynchronous background workers (**Symfony Messenger** & **Scheduler**) and a supporting **Node.js / Playwright** microservice.

Each functional domain is isolated into its own **Symfony Bundle** under [`src/`](src/) with dedicated entities, REST APIs, React SPAs, and subdomain routing (`<bundle>.%domain_name%`), built on top of shared infrastructure provided by `CoreBundle`.

---

## Multi-Domain Architecture & Stack

| Subdomain | Bundle | Primary Purpose |
| :--- | :--- | :--- |
| *(shared `/login`, `/logout`)* | [`CoreBundle`](src/CoreBundle) | Authentication, permissions, File Manager, Standard Table, notifications, UI kit |
| `anime.<domain>` | [`AnimeBundle`](src/AnimeBundle) | Anime tracker (MAL/AniList), automated episode downloader & file manager |
| `books.<domain>` | [`BooksBundle`](src/BooksBundle) | E-Book library, shelves, in-browser EPUB reader (`foliate-js`), notes & file manager |
| `games.<domain>` | [`GamesBundle`](src/GamesBundle) | Unified games frontend (a dashboard with the live status of every game profile, a timeline of the events and banners, then one tab per provider) and code shared by game provider bundles |
| *(`games.<domain>` → HoYoverse tab)* | [`HoyoverseBundle`](src/HoyoverseBundle) | HoYoLAB automation, check-in, promo code redemption, notes/endgame reminders, Diary & Pulls Tracker |
| *(`games.<domain>` → Gryphline tab)* | [`GryphlineBundle`](src/GryphlineBundle) | Gryphline/SKPort automation (Arknights: Endfield), check-in, code redemption, reminders & Headhunting Pulls |
| *(`games.<domain>` → Perfect World tab)* | [`PerfectworldBundle`](src/PerfectworldBundle) | Perfect World account login, profiles & code notifications (Neverness to Everness) with a Pulls Tracker fed by nte-exporter imports |
| *(`games.<domain>` → Elementa Games tab)* | [`ElementagamesBundle`](src/ElementagamesBundle) | Elementa Games account login & profiles (Silver Palace), weekly session keep-alive, code redemption & redemption history, pull tracker (silver-palace-exporter imports) |
| *(`games.<domain>` → Kuro Games tab)* | [`KurogamesBundle`](src/KurogamesBundle) | Kuro Games account login, reminders & code notifications (Wuthering Waves) with a Convene Tracker fed by the history URL and wuwatracker imports |
| `manga.<domain>` | [`MangaBundle`](src/MangaBundle) | Manga and manhwa libraries: reader for the volumes and the chapters in `.cbz`, `.zip` and folders of images, metadata and new volumes from MangaBaka |
| `videos.<domain>` | [`VideosBundle`](src/VideosBundle) | Personal video archive with web file manager (list or grid with thumbnails, uploads of any size) & in-browser streaming player |
| `mercure.<domain>` | **Caddy + Mercure** | Real-time SSE hub pushing live updates to React clients |

- **Backend:** PHP 8.5, Symfony 8.2, Doctrine ORM 3, MySQL/MariaDB, League Flysystem, LiipImagine, `norkunas/youtube-dl-php`.
- **Frontend:** React 19, React Router 7, Ant Design 6 (`cssVar`), SWR, Axios, CodeMirror, Plyr, `foliate-js`.
- **Background & External Tools:** Caddy + Mercure, FFmpeg/FFprobe, `yt-dlp`, Supervisor (Messenger & Scheduler workers), and [`node-services/`](node-services/) (Express + Playwright Chromium).

---

## Bundle Architecture & Core Features

### 1. [`CoreBundle`](src/CoreBundle) — Shared Foundation & UI Kit
Provides the cross-cutting infrastructure shared across all application bundles:
- **Database-Backed Security & RBAC:** centralized authentication (`/login`, `/logout`), `User`, `Role`, `Permission`, `Token`, `RoleHierarchy`, and `RolePermission` entities, custom voters (`PermissionVoter`, `DatabaseRoleHierarchyVoter`), and API bearer/access token authentication (`AccessTokenHandler`).
- **Sessions:** kept in the database (`PdoSessionHandler`, table `sessions`). Of the logged-in user a session holds only what the firewall needs (`User::__serialize()`). `core:sessions:purge` deletes the expired sessions and remember-me logins every night.
- **Profile & Current User:** `/profile` page (same on every subdomain, `core` Encore entry) showing the logged-in user's profile image, email (read-only) and roles (display name, grouped by bundle, assigned vs inherited through the role hierarchy, via `GET /api/me/roles`), and `GET /api/me` returning `id`, `email`, the reachable `roles`, `avatar_url` and `impersonated` (whether somebody else is logged in as this user). The profile image is uploaded with `POST /api/me/avatar` (JPEG/PNG/WebP, `#[MapUploadedFile]` + `#[Assert\Image]`) and removed with `DELETE /api/me/avatar` (`UserAvatarManager`): it is normalized on upload (one frame, EXIF orientation applied, no metadata, at most 512 px, webp; animated or undecodable images are rejected before replacing the current one) and stored in the database (`user_avatar`, an extension of the user row: its primary key is a foreign key on `user.id`, deleted with the user; the database backup includes it), then shown through the `core_avatar` LiipImagine filter set (`UserAvatarLoader`, 256×256 centre crop, webp) under a random name that changes on every upload; the email's initial is the default (`UserAvatar`); `AppRoot` loads it once into `CurrentUserContext` (`useCurrentUser()`), and the `PageLayout` header dropdown shows the email and links to the profile page.
- **Connected Accounts:** "Connected accounts" card of the profile page (`ConnectedAccountsCard`), one row per external account. **Discord** is linked with the OAuth2 authorization code grant, `identify` scope only, no login with Discord (`DiscordLinkController`, `DiscordOAuthClient` on the `discord.client` scoped HTTP client): `/profile/discord/connect` keeps a one-time `state` and the starting subdomain in the session and redirects to Discord; the callback `/profile/discord/callback` is always on `DEFAULT_URI` (one redirect URI to register per environment; the session cookie is shared on `%domain_name%`), checks the `state`, exchanges the code, reads `GET /users/@me`, revokes the token and saves the Discord id (unique index), username, display name and avatar hash on `User` (`DiscordAccountLinker`: an id linked to another user is refused), then goes back to `/profile?discord=<result>` on the starting subdomain. `GET /api/me/discord` gives the linked account, with the avatar URL built from the hash or Discord's default avatar (`DiscordCdn`), and `DELETE /api/me/discord` unlinks it. Names and avatar are refreshed when the account is linked again. Disabled while `DISCORD_CLIENT_ID` / `DISCORD_CLIENT_SECRET` are empty. **Telegram** is linked the same way with "Log In With Telegram", the OpenID Connect authorization code flow with PKCE, scopes `openid profile telegram:bot_access`, no login with Telegram (`TelegramLinkController` on `/profile/telegram/connect` and `/profile/telegram/callback`, `TelegramOAuthClient` on the `telegram.oauth.client` scoped HTTP client): the code is exchanged for an id token, whose RS256 signature is checked against Telegram's keys (`web-token/jwt-library`) with its issuer, audience and times, and whose `id` claim (not `sub`) is the Telegram user id, also the chat id of the private chat with the bot. Since the user can refuse "Allow Messages" and the token does not tell, `TelegramAccountLinker` has the bot send a welcome message at once (`TelegramBot`, through the chatter transports and not Messenger) before saving the id (unique index), username, name and profile picture URL (the `picture` claim, a `t.me/i/userpic` address that redirects to Telegram's CDN, present only when the user shows a picture) on `User`: a refused message goes back with `?telegram=messages_not_allowed`. `GET /api/me/telegram` and `DELETE /api/me/telegram` read and unlink it. The picture address is the user's and Telegram redirects it to their current picture, so a new picture shows without linking again; since browsers keep that redirect for an hour (`max-age=3600`), the row adds a parameter of its own at each load, which Telegram ignores. The row shows the initial when there is no picture or it does not load; it loads the picture first and keeps the initial for the 1×1 GIF that Telegram serves, with status 404, once the user has removed or hidden their picture. Names are refreshed when the account is linked again, and a picture removed or hidden on Telegram is dropped then. Disabled while `TELEGRAM_CLIENT_ID` / `TELEGRAM_CLIENT_SECRET` are empty, or when the client id is not the bot of `TELEGRAM_DSN`.
- **File Manager & Video Streaming (`FileManagerTrait` + `FileManager`):** full filesystem management via Flysystem (directory tree navigation, file upload, create/rename/move/copy/delete, actions on several files at once, an address for every folder and file to share, search by name, CodeMirror code editor, file preview, download, and video streaming via HTTP Range requests, with the files served by Caddy through `X-Accel-Redirect`, videos that resume from where each user left them on any device, with a mark on the ones started and watched, the list of the files opened last, tags on files and folders with a filter, a grid with thumbnails, uploads of any size, copies and `.zip` archives extracted in the background with their progress in the header of the site). Every path sent by the client is confined to the folder of the file manager, symbolic links included, and only the admins of each bundle can write ([guide](src/CoreBundle/src/Model/FileManager/README.md)). Includes the shared [`PlyrVideoComponent`](src/CoreBundle/assets/components/PlyrVideoComponent.jsx) powered by **Plyr**.
- **Libraries** ([guide](src/CoreBundle/src/Service/Library/README.md)): what the books and the manga share for their libraries, each on a folder of the server below the ones the environment allows: adding, renaming and deleting them from the site, the selector of the navbar and the addresses of the pages.
- **Operations in the header** ([guide](src/CoreBundle/src/Service/Activity/README.md)): an icon in the header of the anime, books, manga and videos sites shows their admins the long operations of the workers, how far they are and how the last ones ended.
- **Metadata of a series** ([guide](src/CoreBundle/src/Service/Metadata/README.md)): what the books and the manga share to take the metadata and the covers of a series from MangaBaka.
- **Standard Table Architecture:** declarative table engine supporting both server-side (`RemoteTable`) and client-side (`LocalTable`) pagination, sorting, and multi-condition filtering:
  - **Backend** ([guide](src/CoreBundle/src/Model/StandardTable/README.md)): `TableParameters`, `TableConfiguration`, `TableJoin`, `TableRepositoryTrait` (flat scalar projections or entity hydration via `OffsetPaginator`, DQL filter operators, composite PK distinct counting).
  - **Frontend** ([guide](src/CoreBundle/assets/components/standard-table/README.md)): `BaseTable`, `MultiFilterDropdown`, `TableFilterRibbon`, `TableToolbar`, `TableMobileFilterDrawer`, search text highlighting, tag catalogs, and dynamic tooltips.
- **Encrypted Columns** ([guide](src/CoreBundle/src/Service/Encryption/README.md)): `encrypted_text` Doctrine type storing secrets encrypted at rest with AES-256-GCM (`DatabaseCipher`, key `DATABASE_ENCRYPTION_KEY`, plain text while it is unset) and the `core:database:encrypt` command converting the existing values (`--dry-run`, `--decrypt`); used today by the game account credentials.
- **Background Jobs:** `/admin/background-jobs` page (`admin` Encore entry, next to `/admin/users`), for `ROLE_SUPER_ADMIN` only and not with an API token. It refreshes itself every 10 seconds and shows:
  - **Workers and queues:** the Messenger workers that Supervisor must run (`scripts/supervisor/programs.list`), compared with the processes that run on the server (`WorkerProcessReader`, from `/proc`), and the messages of each queue: waiting, running, delayed and failed (`GET /api/admin/background-jobs`). It shows a stopped worker, a queue with waiting messages that no running worker reads, and a worker that started before the last deploy ("Old code"). "Restart" stops a worker after its current message, then Supervisor starts it again (`POST …/workers/{name}/restart`).
  - **Schedule:** the tasks of every schedule, with their next run and their last one (`GET /api/admin/background-jobs/schedule`). "Overdue" marks a task that the scheduler did not send to its queue in time. The workers record the outcome and the duration of the last run in a cache pool (`ScheduledRunRecorder`). Most game tasks only queue one message per profile: for them, "Succeeded" says nothing about how these messages ended. "Run now" sends a task to its queue and does not change its next run (`POST …/schedule/{schedule}/{id}/run`).
  - **Failed messages:** the Messenger messages that failed after all their automatic retries, from every failure transport (`core_failed`, `anime_episode_download_failed`, and any added later): class, queue, date, error and number of retries (`GET /api/admin/failed-messages`, `FailedMessageManager` on Symfony's `FailedMessageRepository`). "Retry" sends a message back to the queue it failed in, where a worker handles it with all its automatic retries again (`POST …/{failureTransport}/{id}/retry`; 409 when it can no longer be read, or its queue no longer exists); "Delete" removes it for good (`DELETE …/{failureTransport}/{id}`). The content of a message is never returned, since it can hold credentials (the `authkey` of a pulls import) or a password link (a queued email). The icon next to the error copies the whole error, with its previous exceptions and stack traces. An error can quote the URL of a request: the credentials of its query string and the Telegram and Discord tokens are masked (`FailedMessageView`). Nothing notifies the admins of a new failed message.
- **Menu between the sites:** the avatar menu of every page with a header leads to the other sites that the user has the role for (`ROLE_USER_ANIME`, `ROLE_USER_BOOKS`...). `templates/other_sites.html.twig` lists them, and `PageLayout` shows them. The readers, the EPUB editor and the video player have no header, so they have no menu.
- **Unified Notifications (`UnifiedNotificationService`):** delivers rich `UniversalEmbed` alerts to **Discord** (formatted embeds) and **Telegram** (HTML rendering via `TelegramHtmlRenderer` and `TelegramParsedown`).
- **Shared Utilities:** light/dark theme management (`ThemeContext`), `#[ResolveEntityFromRoute]` attribute, and centralized user-facing HTTP exception handling. The interfaces and DTOs common to the games (`GameNotes*`, `GachaConfig`, `RarityConfig`, `GameAccountInterface`, `GameProfileInterface`) and the **GeeTest** integration (`GeetestService`, `GeetestCaptchaFrame`) are in `GamesBundle` ([guide](src/GamesBundle/README.md)).

---

### 2. [`AnimeBundle`](src/AnimeBundle) — Anime Tracker & Episode Downloader
Manages the personal watch list and automated episode downloading ([guide](src/AnimeBundle/README.md)):
- **Tracker Synchronization (`MyAnimeList` & `AniList`):** syncs and caches the user's anime lists locally (`ListAnime`) with `StandardTable`-powered browsing and filtering, abstracted through `AnimeTrackerLocator`.
- **Dashboard (admins):** the first page of the site: the episodes missing from the season folders, with one download for all of them, and the sequels of the anime completed or being watched that are not in the list yet (`anime:sequels:check`, every night).
- **Settings page (admins):** main tracker (refreshed every night) and main provider, user name on MyAnimeList and AniList, and the list statuses whose new episodes are downloaded automatically. It also shows the rest of the configuration, read only (addresses, folders, scheduled checks, retries, and which API keys are set).
- **Asynchronous Download Manager:** queues and executes episode downloads on a dedicated Messenger transport (`anime_episode_download`) using `yt-dlp` and `FFmpeg`, tracking attempts and states (`EpisodeDownload`, `EpisodeDownloadAttempt`, `EpisodeDownloadTracker`).
- **Providers & Release Monitoring:** reads the episodes of **AnimeWorld** (with `node-services` and Playwright for the download links) and of **AnimeUnity**, and queues the new ones of the main provider every 5 minutes (`AnimeCheckNewEpisodesCommand`). When the main provider changes, every series continues from the new one without downloading its episodes again. The other provider is for the downloads added by hand. The PHP socket listener of AnimeWorld (`anime:aw-socket-listener`) is not used.
- **Season Folders & File Manager:** maps tracker entries to local directories (`SeasonFolder` with `episode_offset` support) and gives access to the shared media directories with `FileManager`: the series library (`ANIME_BASE_FOLDER`) and, when it is configured, the films library (`ANIME_FILM_FOLDER`), each with its own page in the menu.

---

### 3. [`BooksBundle`](src/BooksBundle) — E-Book Library & In-Browser EPUB Reader
Digital book library manager with a built-in web reader ([guide](src/BooksBundle/README.md)):
- **Libraries & Shelves:** manages multiple libraries (`Library` with isolated `basePath`), one shown at a time with a selector and managed by the admins in a drawer (below the folders of `BOOKS_LIBRARY_ROOTS`), shelves (`Shelf`, each one a first-level folder of its library), and an unassigned books view ("Not in shelves"), with live updates via **Mercure**.
- **Metadata & Covers:** reads the EPUB package document on the server with its own reader (`EpubPackageReader` on `ZipArchive` + DOM/XPath, `EpubMetadataExtractor`, written by `BookMetadataUpdater` into `BookMetadata`): every creator and contributor with its role, the series and volume, publication and modification dates, and the cover image (four fallback rules, raster only), so adding books sends only their paths, and the `operations_async` worker reads them. Cover thumbnails are generated and cached with `LiipImagineBundle` (`BookCoverLoader`, which checks the image bytes), "Refresh metadata" reads some books, a shelf or a library again from their files on the same worker (`books:metadata:refresh --dry-run` shows what would change), and `books:covers:warmup [--filter=…] [--book=ID] [--force]` makes the cover images that are missing: the worker runs it, and the pages never make one.
- **Series of the shelves:** the name and the volumes of a shelf come from [RanobeDB](https://ranobedb.org), the description, the authors, the genres and the rating from [MangaBaka](https://mangabaka.org). A sub-folder of a shelf can have a series of its own. A field that an admin changes is locked. The new volumes are looked for every night (`books:releases:check`).
- **Missing files:** "Check files" marks the books and the shelves that are gone from the disk. They stay on the pages until an admin deletes them or relinks them to their new file or folder, which keeps the positions, the bookmarks and the notes of every user.
- **EPUB Reader (`foliate-js`):** in-browser reading powered by **HTTP Range** streaming (`httpRangeReader.js`), customizable themes/fonts/spacing/layouts, automatic reading progress sync (`BookProgress`), bookmarks (`BookBookmark`), and highlights/notes (`BookNote`). The reader shows the reading time left in the chapter and in the book, and offers the next volume of the shelf at the end of a book. The **Notes** page has the notes of every book, exported as Markdown.
- **File Manager:** manages files and folders inside the active library using `FileManager`.

---

### 4. [`HoyoverseBundle`](src/HoyoverseBundle) — HoYoverse / HoYoLAB Ecosystem
Automation and tracking suite for **Genshin Impact**, **Honkai: Star Rail**, **Zenless Zone Zero**, **Honkai Impact 3rd**, and **Tears of Themis** ([full guide](src/HoyoverseBundle/README.md)):
- **Authentication & Accounts:** direct email/password login (with GeeTest Aigis captcha and Email OTP) or cookie import, `account_uid` deduplication, and automatic session/cookie refresh.
- **Scheduled Automations (`Messenger` + `Scheduler`):**
  - **Auto Check-In** on HoYoLAB, with a midday missed check-in that claims a reward still unclaimed.
  - **Code Redemption:** automatic API redemption for *GI*, *HSR*, and *ZZZ* (plus manual notifications for *HI3* / *ToT*).
  - **Real-Time Reminders:** Stamina (Resin / Trailblaze Power / Battery), Dailies, Weeklies, Expeditions/Assignments, Serenitea Pot, Video Store (*ZZZ*), and Endgame cycle alerts. Stamina, Expeditions, Serenitea Pot and Video Store notify once, until the player acts.
- **Diary & Pulls Tracker:** history of the monthly currency income (`HoyoverseDiaryEntry`), synced every night or from the Diary page, checked against the total of HoYoLAB (`HoyoverseDiaryMonth`) and charted over the last 12 months, and full Gacha pull history tracking (1-click / scheduled via `stoken_v2` for *GI*/*ZZZ*, or via PowerShell script import for *GI*/*HSR*/*ZZZ*).

---

### 5. [`GryphlineBundle`](src/GryphlineBundle) — Gryphline / SKPort Ecosystem
Automation and tracking suite for **Arknights: Endfield** on Gryphline / SKPort ([full guide](src/GryphlineBundle/README.md)):
- **Authentication & Request Signing:** direct email/password login (GeeTest v4) or `ACCOUNT_TOKEN`, 3-step OAuth token exchange, and `HMAC-SHA256` request signing (`SkportSignerService`).
- **Automations & Reminders:** daily SKPort auto check-in, Stamina (Sanity) monitoring with configurable thresholds, regional Dailies/Weeklies reminders, automatic redemption of new codes, and a notification when the SKPort session is lost and when it works again.
- **Headhunting Pulls Tracker:** 1-click manual and scheduled nightly pull history synchronization via `u8_token` for Character and Weapon Headhunting banners.

---

### 6. [`PerfectworldBundle`](src/PerfectworldBundle) — Perfect World Games
Account and pull tracking for **Neverness to Everness** ([full guide](src/PerfectworldBundle/README.md)):
- **Authentication:** Perfect World Games login with email + one-time code (no password, no captcha) or a token pasted from the NTE website, with token expiry tracking.
- **Profiles:** game roles (UID, nickname, level, server, avatar) synced from the account.
- **Notifications:** new redeem codes (redeemed in game) and a reminder to import the pulls.
- **Pulls Tracker:** multi-file import of [nte-exporter](https://github.com/RishiMenon2004/nte-exporter) exports with automatic repair of old exporter files, board/Arc pity rules and an item catalog/icons built from the NTE_Assets datamine.

---

### 7. [`ElementagamesBundle`](src/ElementagamesBundle) — Elementa Games
Account and pull tracking for **Silver Palace** ([full guide](src/ElementagamesBundle/README.md)):
- **Authentication:** Elementa passport login with email + password through the encrypted web SDK envelope, with the Tencent captcha solved by the user in an iframe when the login server asks for it; one trusted device per account, so re-logins normally skip the captcha.
- **Session:** the 30-day session is kept alive by a weekly task, with a notification when Elementa refuses it.
- **Profiles:** game roles (UID, nickname, level, server) synced from the passport role list.
- **Codes:** manual code redemption per role and the full redemption history read from Elementa (every source, server time).
- **Pulls Tracker:** import of [silver-palace-exporter](https://github.com/an2nin/silver-palace-exporter) files (every banner of a role in one file) merged without duplicates, per-banner pity, item icons and artworks from the sp.everness.info catalog, and the shareable pulls card.

### 8. [`KurogamesBundle`](src/KurogamesBundle) — Kuro Games
Account, reminders and convene tracking for **Wuthering Waves** ([full guide](src/KurogamesBundle/README.md)):
- **Authentication:** email + password login through the SDK of the PC launcher (GeeTest v4 step when asked, password never stored), with the session renewed from a rotating token under a lock.
- **Reminders & Notifications:** Waveplates monitoring with configurable thresholds, regional Dailies/Weeklies reminders, and notification of new redeem codes (redeemed in game).
- **Convene Tracker:** import from the Convene History link found by a PowerShell script (PC only) or from wuwatracker.com exports, pity and rate-up statistics per banner phase, and an item catalog with icons and splash arts built from nanoka and irminsul.gg.

---

### 9. [`VideosBundle`](src/VideosBundle) — Personal Video Archive & Streaming
Lightweight application for browsing and streaming videos stored in `VIDEOS_BASE_FOLDER`:
- Exposes a dedicated web interface built around `CoreBundle`'s [`FileManager`](src/CoreBundle/assets/components/file-manager/FileManager.jsx), whose preview plays the videos.
- Supports folder management, file operations, and optimized direct streaming via `FileManagerTrait` (`X-Accel-Redirect` to Caddy and HTTP Range support).
- `ROLE_USER_VIDEOS` browses, watches and downloads; the write actions need `ROLE_ADMIN_VIDEOS`, and the page hides them from the other users (`useIsVideosAdmin`).
- The files that the worker copies are in the panel of the header, for the admins only ([guide](src/CoreBundle/src/Service/Activity/README.md)).

---

### 10. [`MangaBundle`](src/MangaBundle): Manga & Manhwa Library
Libraries of manga, each on a folder of the server with one folder per series ([guide](src/MangaBundle/README.md)). The files are read as they are, and change only when an admin asks:
- **Home page:** the series the user is reading, and what was added last to each library.
- **Libraries:** one shown at a time with a selector, and managed by the admins in a drawer, below the folders of `MANGA_LIBRARY_ROOTS`.
- **Series and parts:** a volume or a chapter is a `.cbz` or `.zip` file, or a folder with one image per page. The kind, the number and the order come from the names, and the admins can correct them. A `.cbr` file is converted to `.cbz` when an admin asks (it needs the program `unrar`).
- **Scan:** `manga:scan` finds the new, changed and deleted parts every night, or when an admin asks. It opens only what changed, and reports a broken archive on its part.
- **Missing and ignored:** what is gone from the disk stays on the pages, marked as missing, until an admin deletes it or relinks it to its new file or folder, which keeps the progress of every user. A `.mangaignore` file, with the rules of a `.gitignore`, hides series and parts.
- **Metadata:** description, authors, genres, status and covers from [MangaBaka](https://mangabaka.org). A new series is matched by itself when the title leaves no doubt, else by an admin. A field that an admin changes is locked, and a refresh keeps it.
- **Reading:** reader for `.cbz`, `.zip` and folders of images: right to left, left to right (one page, or two side by side in a wide window) or continuous vertical for the manhwa, proposed from the shape of the pages and changeable for each series. The place is saved for each user. A phone gets smaller pages.
- **New volumes:** the volumes that came out in English after the last one of a series, and the ones to come, from MangaBaka too (`manga:releases:check`, every night).
- `ROLE_USER_MANGA` reads; the libraries, the scan, the corrections, the metadata and all that changes the files need `ROLE_ADMIN_MANGA`.

---

### 11. Supporting Services (`node-services/`)
A **Node.js / Express** microservice ([`node-services/`](node-services/)) powered by **Playwright (Chromium)** and `p-queue`:
- Handles dynamic browser scraping/extraction for the **AnimeWorld** provider (`/animeworld`) and renders the shareable card of the pulls (`/render/png`), each on its own queue with bounded concurrency.
- Supervisor keeps the process running. The deploy script reads its `/health` endpoint after a restart.

---

## Documentation

The general guides are in [`docs/`](docs/README.md). The guide of a bundle, or of a shared part of `CoreBundle`, is next to its code:

- 🖥️ **[Infrastructure, First Installation, Updates & Shared Folder](docs/SERVER_SETUP_AND_DEPLOY.md)** — Stack overview (Caddy + Mercure, PHP 8.5, Node/Playwright, Supervisor), server provisioning with `scripts/setup-server.sh`, deployment via `scripts/website-deploy.sh`, and shared folder setup via `scripts/setup-shared-folder.sh`.
- 🐳 **[Docker Development Setup](docs/DOCKER_DEV_SETUP.md)** — Optional local environment with Docker Compose (Caddy + Mercure, PHP 8.5-FPM, MySQL, Webpack): steps from a clean clone to the login page.
- 🧩 **[Creating a New Bundle](docs/CREATING_A_BUNDLE.md)** — Standard layout, Composer/Symfony registration, Webpack Encore setup, and Caddy subdomain routing.
- 📚 **[Full Documentation Index](docs/README.md)** — Links to every guide: the shared parts of `CoreBundle` (standard tables, file manager, operations in the header, libraries, metadata of a series, encrypted columns, Mercure) and `AnimeBundle`, `BooksBundle`, `MangaBundle`, `GamesBundle`, `HoyoverseBundle`, `GryphlineBundle`, `PerfectworldBundle`, `ElementagamesBundle`, and `KurogamesBundle`.
