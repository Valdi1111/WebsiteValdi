# Project Documentation

## Infrastructure, Setup & Development

- 🖥️ **[Server Setup, Stack, Deploy & Shared Folder](SERVER_SETUP_AND_DEPLOY.md)**  
  Stack architecture (Caddy + Mercure, PHP 8.5, Node/Playwright, Supervisor), first-time installation, automated updates/deployment, and shared folder configuration (`condivisi`, POSIX ACLs, Samba).

- 🐳 **[Docker Development Setup](DOCKER_DEV_SETUP.md)**  
  Optional local environment (Caddy + Mercure, PHP 8.5-FPM, MySQL, Webpack): hosts entry, local CA, `.env.local`, build, migrations, first user, tests.

- **[Release Notes](RELEASE_NOTES.md)**\
  How to write the notes of a GitHub release: the site shows them to its users in "What's new", and hides the parts about the server.

- 🧩 **[Creating a New Bundle](CREATING_A_BUNDLE.md)**  
  Standard bundle directory layout, `AbstractBundle` class, multi-domain routing, PSR-4 autoloading, Webpack Encore, and Caddy subdomain setup.

## Core Standard Table Architecture

- 🎨 **[Frontend Standard Table Guide](../src/CoreBundle/assets/components/standard-table/README.md)**  
  Comprehensive reference for Ant Design 6.x table components (`RemoteTable`, `LocalTable`, `BaseTable`), declarative column options (`valueType`, `filterType`, tag/badge catalogs, dynamic tooltips), and multi-condition filtering.

- ⚙️ **[Backend Standard Table Guide](../src/CoreBundle/src/Model/StandardTable/README.md)**  
  Backend DQL and Doctrine 3.x architecture (`TableRepositoryTrait`, `TableConfiguration`, `TableJoin`), execution paths (scalar projection Path B vs entity hydration Path A with `OffsetPaginator`), N+1 mitigation, composite primary key counting, and query parameter bindings.

## Core File Manager

- **[File Manager Guide](../src/CoreBundle/src/Model/FileManager/README.md)**\
  The file manager shared by the anime, books, manga and videos sites: its routes, the paths and names it accepts, links, search, thumbnails, uploads in parts, the copies in the background, the playback positions and recent files of each user, the tags of the files, and the errors.

## Core Encrypted Columns

- 🔐 **[Encrypted Columns Guide](../src/CoreBundle/src/Service/Encryption/README.md)**\
  `encrypted_text` Doctrine type (AES-256-GCM, `enc:v1:` format, `DATABASE_ENCRYPTION_KEY`), behaviour with and without a key, encrypting a column in a bundle, the `core:database:encrypt` conversion command (`--dry-run`, `--decrypt`), and what is not encrypted.

## Core Mercure Authorization

- 📡 **[Mercure Authorization Guide](../src/CoreBundle/src/Service/Mercure/README.md)**\
  The one Mercure authorization cookie of the site (topics declared by every bundle, set on page load, renewed by the pages), the shared `useMercureSubscription` hook, and what the hub (Mercure 1.x) checks in the tokens.

## Core Operations

- **[Operations in the Header Guide](../src/CoreBundle/src/Service/Activity/README.md)**\
  The icon of the header with the long operations of a site, for its admins: how a bundle adds an operation, what the panel shows of it, the live updates, and the limits.

## Core Libraries

- **[Libraries of a Site Guide](../src/CoreBundle/src/Service/Library/README.md)**\
  What the books and the manga share for their libraries: the folders of the server that can become one (`BOOKS_LIBRARY_ROOTS`, `MANGA_LIBRARY_ROOTS`), the API and the drawer to manage them, the selector and the addresses, and what a bundle gives to have libraries of its own.

## Core Metadata

- **[Metadata of a Series Guide](../src/CoreBundle/src/Service/Metadata/README.md)**\
  What a site needs to take the metadata and the covers of a series from MangaBaka: the client and its limits, the match, the columns with their locks, the stored covers, and the drawers of the pages.

## Anime Bundle

- 📺 **[Anime Bundle Guide](../src/AnimeBundle/README.md)**  
  `AnimeBundle`: MyAnimeList/AniList list cache, the episode download pipeline (AnimeWorld/AnimeUnity scraping, trigger tracker, season folders and offsets, Messenger worker, `yt-dlp`, states and retries) and the episode numbering rules.

## Books Bundle

- 📚 **[Books Bundle Guide](../src/BooksBundle/README.md)**  
  `BooksBundle`: EPUB libraries on disk, book registration and path-based shelves, LiipImagine covers, Mercure live lists, and the foliate-js reader (HTTP Range loading, layouts and reading settings, per-user progress, bookmarks, notes/highlights, search), a page with the notes of every book and their Markdown export, the series of each shelf and of its sub-folders (RanobeDB and MangaBaka), the new and upcoming volumes of each series, the missing files and their relink, EPUB uploads from Add books, the operations in the background, the EPUB editor (working copy on the server, Save back into the `.epub`), plus the known limitations.

## Manga Bundle

- **[Manga Bundle Guide](../src/MangaBundle/README.md)**  
  `MangaBundle`: the libraries, how the series, the volumes and the chapters are found on the disk (`.cbz`, `.zip` and folders of images), the numbers read from the names, the order and its corrections, the nightly scan, what is missing or ignored (`.mangaignore`), the relink of files that changed, the conversion of `.cbr`, the API of the libraries and of the reader, the metadata and the covers from MangaBaka, the home page, and the new volumes.

## Game Integration Bundles

- 🎮 **[Games Bundle Guide](../src/GamesBundle/README.md)**  
  `GamesBundle`: shared game models and interfaces, pull tracking and icons, GeeTest/auth helpers, scheduled task configuration, and the unified `games.<domain>` frontend with a dashboard of every game profile, a timeline of the events and banners and one tab per provider.

- 🌌 **[HoYoverse Bundle Guide](../src/HoyoverseBundle/README.md)**  
  Complete reference for `HoyoverseBundle` (Genshin Impact, Honkai: Star Rail, Zenless Zone Zero, Honkai Impact 3rd, Tears of Themis): direct email/password login with GeeTest Aigis & Email OTP, cookie management & auto-refresh, daily check-in, automatic promo code redemption, real-time Game Notes & Endgame reminders, Diary currency sync with a completeness check per month, and Pulls Tracker (automatic `stoken_v2` & PowerShell script import).

- 🛰️ **[Gryphline Bundle Guide](../src/GryphlineBundle/README.md)**  
  Complete reference for `GryphlineBundle` (Arknights: Endfield): direct email/password login with GeeTest v4, `ACCOUNT_TOKEN` OAuth 3-step exchange & `HMAC-SHA256` request signing, SKPort daily check-in, Stamina/Dailies/Weeklies reminders, automatic code redemption, and automatic Headhunting Pulls sync via `u8_token`.
- 🧭 **[Perfect World Bundle Guide](../src/PerfectworldBundle/README.md)**  
  Reference for `PerfectworldBundle` (Neverness to Everness): Perfect World Games email + code or token login, profile sync from the role list, redeem code notifications, multi-file nte-exporter imports (old-export repair, identity and upsert rules, board/Arc pity), and the NTE_Assets item catalog with icons.
- 👑 **[Elementa Games Bundle Guide](../src/ElementagamesBundle/README.md)**  
  Reference for `ElementagamesBundle` (Silver Palace): Elementa passport email + password login (ECDH + AES-GCM request envelope, Tencent captcha in an iframe, one trusted device per account), profile sync from the role list, the weekly session keep-alive, manual code redemption with the redemption history, and the pull tracker fed by silver-palace-exporter files (format, identity and merge rules, pity rules), with item icons and artworks from the sp.everness.info catalog.
- 🌊 **[Kuro Games Bundle Guide](../src/KurogamesBundle/README.md)**  
  Reference for `KurogamesBundle` (Wuthering Waves): email + password login through the launcher SDK with rotating-token session renewal, profile sync from the role list, Waveplates/Dailies/Weeklies reminders and redeem code notifications, Convene tracker fed by the history URL (PowerShell script, PC only) and wuwatracker.com exports, and the nanoka + irminsul.gg catalog with icons, splash arts and rate-ups.

- 🖼️ **[Pull Item Icons & Image Caching](PULL_ITEM_ICONS.md)**  
  Shared `GamesBundle` pipeline (`PullItemIconResolverInterface`, `PullItemIconResolverManager`, `PullImageWarmup`, `PullItemIconBinaryLoader`, `LiipImagineBundle` `games_pull_item_icon` WebP cache) and external CDN providers (`NanokaIconResolver`, `AkeDataIconResolver`, `NteAssetsIconResolver`, `WwNanokaIconResolver`).
