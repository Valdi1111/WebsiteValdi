# Infrastructure, First Installation, Updates & Shared Folder

This guide describes the application stack architecture, first-time server setup (Ubuntu/Debian or WSL), the production update/deploy workflow, and how the shared media folder is configured and used.

---

## 1. How the Stack Works

The project is a modular **Symfony 8.2** application with a **React 19 + Ant Design 6** frontend and real-time updates powered by **Mercure (SSE)**:

| Layer | Technology | Role |
| :--- | :--- | :--- |
| **Web Server & TLS** | **Caddy + Mercure Hub** (`mercure` binary) | Automatic HTTPS reverse proxy (Let's Encrypt in production, internal CA `local_certs` for `.wip`/`.local` domains), PHP-FPM through FastCGI with files (videos, EPUBs, downloads) handed back to Caddy via `X-Accel-Redirect`, so a stream does not keep a PHP-FPM worker busy, and built-in SSE hub on `mercure.<domain>`. |
| **PHP Backend** | **PHP 8.5 (`php8.5-fpm` & CLI)** + **Symfony 8.2** | REST APIs, database-backed security & permissions, Doctrine ORM 3, Messenger (async queues), and Scheduler (recurring jobs). |
| **Database** | **MySQL / MariaDB** | Application entities, Symfony Messenger `doctrine://default` queues, and sessions. |
| **Frontend Build** | **Webpack Encore** + **React 19** + **Ant Design 6** | Compiles per-bundle JS/CSS entry points into `public/build/`. Needs Node.js 22 or 24 (see [§2.3](#23-install-nodejs)). |
| **Media Processing** | **FFmpeg / FFprobe** + **yt-dlp** | Video stream extraction, muxing, and asynchronous anime episode downloads. |
| **EPUB Checking** | **OpenJDK 21 JRE (headless)** + **EPUBCheck** (`/opt/epubcheck`) | The EPUBCheck runs of the EPUB editor (books), made by the `books_editor` Messenger worker. See [§2.8](#28-epubcheck-epub-editor). |
| **Node Microservice** | **Node.js** (20 or later) + **Express** + **Playwright** (`node-services/`) | Local HTTP service (port `NODE_SERVICES_PORT`, e.g. `3003`) using `p-queue` and headless Chromium for AnimeWorld scraping/extraction and for the shareable pulls card (`POST /render/png`). |
| **Process Manager** | **systemd** (`caddy.service`) + **Supervisor** | `systemd` manages Caddy/Mercure; Supervisor keeps `node-services`, Messenger workers, and Schedulers running. |

### Subdomain Routing
With `DOMAIN_NAME=valdi.ovh` (or a local development domain), Caddy routes traffic to the Symfony application across the subdomains listed in `SUBDOMAINS`:
- `anime.<domain>` — Anime tracker + episode downloader
- `books.<domain>` — E-Book library & EPUB reader
- `games.<domain>` — Game automation and tracking (one tab per provider: HoYoverse / HoYoLAB, Gryphline / SKPort, Perfect World / NTE, Elementa Games / Silver Palace, Kuro Games / Wuthering Waves), see [`GamesBundle`](../src/GamesBundle/README.md)
- `manga.<domain>`: Manga and manhwa library & reader
- `videos.<domain>` — Video file manager & streaming
- `mercure.<domain>` — Mercure SSE hub (with a status landing page at `/`)

---

## 2. First Installation

### 2.1 Clone the Repository
Clone the repository to your target root directory (e.g. `/var/www/valdi.ovh`):

```bash
git clone <repository-url> /var/www/valdi.ovh
cd /var/www/valdi.ovh
```

### 2.2 Automated Web Server, PHP, Caddy/Mercure & Media Tools Setup
The [`scripts/setup-server.sh`](../scripts/setup-server.sh) script automates the core server provisioning:

```bash
sudo ./scripts/setup-server.sh
```

What it interactively configures:
1. **Local domain resolution & ports:** for local domains (`.wip`, `.local`, `.test`, etc.) it updates `/etc/hosts`; stops and disables the web servers that would conflict on ports `80`/`443` (`apache2`, `nginx`, `lighttpd`) when they are running.
2. **User groups:** adds `root` and the current user (`$SUDO_USER`) to the `www-data` group.
3. **PHP 8.5 (`FPM` + `CLI`):** detects or installs via the `ondrej/php` PPA `php8.5-fpm`, `php8.5-cli`, `php8.5-common` (it brings `exif`, which applies the orientation of uploaded profile images), and required extensions (`ldap`, `imap`, `readline`, `imagick`, `mbstring`, `mysql`, `curl`, `zip`, `xml`, `intl`), sets the default CLI binary, and writes `/etc/php/8.5/{fpm,cli}/conf.d/99-custom.ini` (`Europe/Rome`, `memory_limit = 4G`; FPM also gets `max_execution_time = 300`, `upload_max_filesize = 256M` and `post_max_size = 260M`; the file managers send a larger file in parts of 32 MB).
4. **External tools:** installs or updates `composer` in `/usr/local/bin/composer`, `ffmpeg`/`ffprobe`, and `yt-dlp` in `/usr/local/bin/yt-dlp`; then runs [`scripts/install-epubcheck.sh`](../scripts/install-epubcheck.sh) for Java and EPUBCheck (see [§2.8](#28-epubcheck-epub-editor); a failure there only prints a warning).
5. **Caddy + Mercure Hub:** downloads the latest `mercure` release to `/var/www/caddy/mercure`, grants `CAP_NET_BIND_SERVICE` for non-root binding on ports `80`/`443`, generates HS256 JWT keys (`MERCURE_PUBLISHER_JWT_KEY` and `MERCURE_SUBSCRIBER_JWT_KEY`), generates `/var/www/caddy/Caddyfile` (the hub, plus the application through PHP-FPM; the files PHP sends with `X-Accel-Redirect` are served by Caddy, which runs as `www-data` and so reads the media folders as PHP-FPM does; every response of the application and of the hub gets the security headers of the `security_headers` snippet, `Strict-Transport-Security` only on public domains), and registers `/etc/systemd/system/caddy.service`.
6. **Project permissions:** sets `owner:www-data`, enables the `setgid` bit (`g+s`) on directories, and configures **default POSIX ACLs** (`setfacl`) on the project root so new files created by PHP/Symfony or the user keep `rwX` permissions.
7. **Final summary & WSL notes:** prints the `MERCURE_*` environment variables to add to `.env.local` and, when running inside WSL, prints `netsh portproxy` / `.wslconfig` instructions for Windows.

**PHP-FPM processes.** The script keeps the limit of the package (`pm.max_children = 5`). On a Raspberry Pi do not raise it when pages wait: making images keeps the processor busy, and more of them at once slow down everything else. Move the work to a worker instead.

### 2.3 Install Node.js
The frontend build (Webpack Encore 7 and Babel 8) needs Node.js 22 (22.18 or later) or 24 (24.11 or later). CI and the Docker setup use Node.js 24.

As the deploy user, install [NVM](https://github.com/nvm-sh/nvm#installing-and-updating) under `$HOME/.nvm`: `website-deploy.sh` and the `node-services` Supervisor program generated by `setup-supervisor.sh` load it from there and use its default version. Then:

```bash
nvm install 24
nvm alias default 24
```

To have Node.js for the other users too, [`scripts/node-install.sh`](../scripts/node-install.sh) (run with `sudo`) installs Node.js 24 LTS, `npm`, and `npx` under `/opt/node`, with shared permissions for `www-data` and the local user. It does not replace the installation above: `website-deploy.sh` and Supervisor do not use `/opt/node`.

### 2.4 Configure `.env.local`
Create `.env.local` at the project root based on [`.env`](../.env) and configure at least:
- `APP_ENV=prod` and `APP_SECRET=<random-secret>`
- `DATABASE_URL="mysql://..."`
- `DOMAIN_NAME="valdi.ovh"` (or your local domain)
- `MERCURE_URL`, `MERCURE_PUBLIC_URL`, `MERCURE_JWT_SECRET` (printed at the end of `setup-server.sh`)
- Shared folder paths: `ANIME_BASE_FOLDER`, `ANIME_TEMP_FOLDER`, `VIDEOS_BASE_FOLDER`, and optionally `ANIME_FILM_FOLDER` (the films library, on the same disk as `ANIME_BASE_FOLDER`; create the folder yourself, the site never does)
- External API credentials (MyAnimeList, AniList, AnimeWorld) and notification transports (`TELEGRAM_DSN`, `DISCORD_DSN`)
- Discord application for "Link Discord" on the profile page *(optional, disabled while empty)*: `DISCORD_CLIENT_ID` and `DISCORD_CLIENT_SECRET` (the secret preferably in the secrets vault). In the [Discord Developer Portal](https://discord.com/developers/applications), OAuth2 > Redirects, register `${DEFAULT_URI}/profile/discord/callback` exactly (e.g. `https://valdi.ovh/profile/discord/callback`): the callback is on `DEFAULT_URI` whatever subdomain the user starts from. A development installation registers its own URI (e.g. `https://valdi.wip:8443/profile/discord/callback`), in the same application or, better, in a separate one
- Discord chat bot (slash commands of the same application) *(optional, disabled while empty)*: `DISCORD_PUBLIC_KEY` (General Information > Public Key, hex) and `DISCORD_BOT_TOKEN` (Bot > Token, preferably in the secrets vault). The public key verifies the signature of every interaction: while it is empty, `/discord/interactions` answers 404. The bot token is only used by `chat:commands:sync`, which the deploy runs (see [§3.2](#32-deployment-pipeline-steps)): while it is empty, the commands are not registered. Then, in General Information > Interactions Endpoint URL, set `${DEFAULT_URI}/discord/interactions` (e.g. `https://valdi.ovh/discord/interactions`). Discord checks that URL when it is saved, with a signed PING and with an invalid signature, and refuses it unless the site answers both correctly: deploy the release and set `DISCORD_PUBLIC_KEY` before saving it (it is read at runtime; if the environment was compiled with `composer dump-env prod`, run it again). The answers are sent by the `core` worker (see [§2.7](#27-configure-supervisor-services)). A development installation needs a public HTTPS URL for its endpoint (e.g. a tunnel) and, better, a separate application, since an application has one endpoint and one set of global commands
- Telegram bot for "Link Telegram" on the profile page *(optional, disabled while empty)*: `TELEGRAM_CLIENT_ID` and `TELEGRAM_CLIENT_SECRET` (the secret preferably in the secrets vault), from the BotFather mini app > the bot > Login Widget. It must be the bot of `TELEGRAM_DSN`, which sends the notifications: the client id is the part of its token before `:`, otherwise linking stays disabled. In the same Login Widget section, add `${DEFAULT_URI}/profile/telegram/callback` to the Allowed URLs (e.g. `https://valdi.ovh/profile/telegram/callback`). A development installation uses its own bot, with its own `TELEGRAM_DSN` and its own Allowed URL
- Telegram chat bot (commands and buttons of the same bot) *(optional, disabled while empty)*: `TELEGRAM_WEBHOOK_SECRET` (preferably in the secrets vault), a random secret of your own of 1 to 256 characters among `A-Z a-z 0-9 _ -`, e.g. `openssl rand -hex 32`. The deploy runs `telegram:webhook:set` (see [§3.2](#32-deployment-pipeline-steps)), which tells Telegram to post the updates to `${DEFAULT_URI}/webhook/telegram` (e.g. `https://valdi.ovh/webhook/telegram`, HTTPS required) with that secret in the `X-Telegram-Bot-Api-Secret-Token` header; every update without it is refused, and while the secret is empty `/webhook/telegram` answers 404 and the webhook is not set. The secret is read at runtime (if the environment was compiled with `composer dump-env prod`, run it again); after changing it, run `php bin/console telegram:webhook:set --env=prod` at once, or the updates are refused until the next deploy. The updates are handled by the `core` worker (see [§2.7](#27-configure-supervisor-services)); `php bin/console telegram:webhook:info --env=prod` shows the URL, the pending updates and the last delivery error. A development installation, which Telegram cannot reach, leaves the secret empty and uses its own bot (its own `TELEGRAM_DSN`) with `php bin/console telegram:updates:poll`: it handles the updates in the console (Ctrl+C to stop), skips those older than 5 minutes, and refuses to start while the bot has a webhook (remove it with `telegram:webhook:delete`)
- Node microservice port: `NODE_SERVICES_PORT=3003` (the port of the committed `node-services/.env`; to use another one, set the same number as `PORT` in `node-services/.env.local`). The service listens on `127.0.0.1` only: `/render/png` renders any HTML it is sent, so never expose it (`LISTEN_HOST` in `node-services/.env.local` changes the address). `RENDER_CONCURRENCY` (default `2`) caps the card renders running at once, on a queue separate from the scraping one (`CONCURRENCY`). The card embeds its own font (Ubuntu, Latin only): nicknames in other scripts (e.g. CJK) fall back on the system fonts, so install `fonts-noto-cjk` if they should render

- Books libraries *(optional)*: `BOOKS_LIBRARY_ROOTS`, the folders below which the books admins may add a library from the site, as absolute paths separated by commas, e.g. `BOOKS_LIBRARY_ROOTS="/media/xyz/Books"`. Empty (the default): no library can be added, the existing ones work as before. A library gives its admins the file manager on its folder, so list only folders meant for books; a relative path and `/` are ignored. PHP-FPM and the `files` worker, which copies the files of the file manager, must be able to read and write a library's folder. The `operations` worker, which reads the metadata and the covers of the books, must be able to read it, and so must Caddy, since it serves the EPUB files itself. A folder prepared by `setup-shared-folder.sh` is fine for all of them (see [Section 4](#4-shared-folder-media--file-managers)). If the environment was compiled with `composer dump-env prod`, run it again
- Manga libraries *(optional)*: `MANGA_LIBRARY_ROOTS`, the folders below which the manga admins may add a library from the site, with the same rules as `BOOKS_LIBRARY_ROOTS`, e.g. `MANGA_LIBRARY_ROOTS="/media/xyz/Manga"`. The folder of a library has one folder per series. PHP-FPM and the `operations` worker, which scans every library each night at 05:00 and a new one as soon as it is added, must be able to read it. The site changes the files only when an admin asks (the file manager, "Delete" with the files, "Ignore"): for this PHP-FPM must be able to write the folder, and so must the `files` worker, which copies the files of the file manager. Caddy, which sends the files of the file manager, must be able to read it. When the folder of a library cannot be reached (a disk not mounted), the nightly scan goes on with the others and ends with a failure
  - **Conversion of `.cbr` files** *(optional)*: "Convert to CBZ" needs the program `unrar` (`sudo apt install unrar`, from the `multiverse` repository of Ubuntu), which `setup-server.sh` does not install. The `operations` worker must be able to write the folder too. Without `unrar` the rest of the site works
  - **Roles:** the migrations create the manga roles but give them to nobody, and no other role includes them, not even `ROLE_SUPER_ADMIN`. Until a user has one, `manga.<domain>` sends them back to the login form without a message. In `/admin/users`, assign "User manga" (`ROLE_USER_MANGA`) to who reads, or "Admin manga" (`ROLE_ADMIN_MANGA`, assigned only by a super admin) to who also manages the libraries, scans, corrects and changes the files. The user is logged out, and has the role after the next login
  - **On a server installed before the manga site:** add `manga.<domain>` to the DNS (unless a wildcard record covers it) and to the `Caddyfile`, as in "Adding or renaming a sub-domain on an existing server" in [§3.3](#33-quick-caddy--mercure-maintenance)
  - **On a server that has `MANGA_BASE_FOLDER`**, the setting of the single manga folder: the site does not read it any more, and shows no series until there is a library. In `.env.local` add `MANGA_LIBRARY_ROOTS`, on the same folder or on the one that contains it, and deploy; `MANGA_BASE_FOLDER` can be removed afterwards. Then a manga admin adds a library on the same folder, in "Manage libraries" of the avatar menu. When that folder is itself in `MANGA_LIBRARY_ROOTS`, type its path: the list of the field has only the folders inside it. The scan starts by itself and finds the series as new ones: the migration `Version20261228173510` deletes the series that are in no library, with their progress and their corrections. To keep them, add the libraries with v2.17.0 and let their scans end, before deploying a later release: the scans of that version bring the series back (only the recent files of the file manager are not kept). To split the series between more libraries, move their whole folders, without renaming anything inside, before adding the libraries. A series that is already in a library and moves to another one is a new series, until a manga admin relinks the old one to it
- EPUBCheck of the EPUB editor *(optional)*: `BOOKS_EPUBCHECK_JAR` (default `/opt/epubcheck/epubcheck.jar`) and `BOOKS_EPUBCHECK_JAVA` (default `/usr/bin/java`; a bare name such as `java` is looked up in the `PATH`). The defaults match what `scripts/install-epubcheck.sh` installs: set them only for another location (see [§2.8](#28-epubcheck-epub-editor))

`DATABASE_ENCRYPTION_KEY` *(optional)* encrypts the `encrypted_text` columns, today the game account credentials and the API token values. It belongs in the secrets vault, with `.env.local` as the alternative: see [§3.4](#34-database-encryption-optional), also for an installation that already has data in those columns.

### 2.5 Setup Shared Folder
Configure the shared folder used for anime downloads, videos, manga, and book libraries (see [Section 4](#4-shared-folder-media--file-managers)):

```bash
sudo ./scripts/setup-shared-folder.sh /media/xyz
```

### 2.6 Application Build & Database Initialization
```bash
# PHP dependencies & database migrations
composer install --no-dev --optimize-autoloader
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console cache:warmup --env=prod
php bin/console assets:install public

# Frontend build (Webpack Encore)
npm ci
npm run build

# Node microservice dependencies & Playwright browser
cd node-services
npm ci --omit=dev
npx playwright install chromium
cd ..
```

### 2.7 Configure Supervisor Services
All background processes (Messenger workers, schedulers and the `node-services` server) run under Supervisor, in a single group `website-valdi` defined by one generated file, `/etc/supervisor/conf.d/website-valdi.conf`:

```bash
sudo scripts/setup-supervisor.sh
```

The script ([`scripts/setup-supervisor.sh`](../scripts/setup-supervisor.sh)):
1. installs and enables Supervisor if it is missing;
2. asks for the project path (default: the parent folder of `scripts/`) and the deploy user (default: the user running `sudo`, home read with `getent`);
3. renders one program per line of [`scripts/supervisor/programs.list`](../scripts/supervisor/programs.list) from the templates in [`scripts/supervisor/`](../scripts/supervisor/), then appends a `[group:website-valdi]` section listing them;
4. keeps a copy of the previous file in `website-valdi.conf.bak`;
5. offers to move the other `/etc/supervisor/conf.d/website-*.conf` files (the old per-program files, including hand-made `*_pulls` workers) to `/etc/supervisor/conf.d.backup-<date>/`, so no program is defined twice;
6. creates `var/log` if missing, then runs `supervisorctl reread`, `update` and `status`.

It can be run again at any time: unchanged settings produce the same file. `--output FILE` only renders the configuration into `FILE` (no root needed), useful to review it.

**Locks in `/tmp`.** The site and the workers share their locks through files in `/tmp` (`LOCK_DSN=flock`), so the services of PHP-FPM and Supervisor must not have a `/tmp` of their own. Both must answer `PrivateTmp=no`, else the locks protect nothing between the site and the workers:

```bash
systemctl show php8.5-fpm supervisor -p Id -p PrivateTmp
```

**Program list** — one line per program, `type|name|queue|options|numprocs`:

| Type | Template | Program name | Example |
| :--- | :--- | :--- | :--- |
| `node` | `node.conf.tpl` | `website-<name>` | `node\|node-services\|\|\|` (runs as the deploy user, through NVM in `<deploy home>/.nvm`, with `exec node server.js` so that Supervisor watches `node` itself): a stop or restart signals the whole process group (`stopasgroup`, `killasgroup`), and `node` closes its browser and exits, so no old `node` is left on the port; a start that exits within 10 seconds counts as failed (`startsecs=10`), and after 10 failures the program becomes `FATAL` instead of restarting forever |
| `messenger` | `messenger.conf.tpl` | `website-messenger-<name>` | `messenger\|operations\|operations_async\|--limit=100 --time-limit=3600\|`: a stop waits up to 2 minutes (`stopwaitsecs=120`) for the message being handled |
| `messenger-multi` | `messenger-multi.conf.tpl` | `website-messenger-<name>` (processes `_00`, `_01`, …) | `messenger-multi\|games\|hoyoverse\|--limit=100 --time-limit=3600\|2` (an example: no program uses it today) |
| `messenger-download` | `messenger-download.conf.tpl` | `website-messenger-<name>` (processes `_00`, `_01`, …) | `messenger-download\|anime-episode-download\|anime_episode_download\|--limit=1 --time-limit=3600\|6`: like `messenger-multi`, for long jobs (downloads, EPUBCheck runs, copies of files), but a stop or restart waits up to 30 minutes (`stopwaitsecs=1800`) for the running job, and the final kill reaches the whole process group (`killasgroup`), so no `yt-dlp` or `java` is left running without its worker. `stopasgroup` is off on purpose: it would send the stop signal to the child at once and abort the job |
| `scheduler` | `scheduler.conf.tpl` | `website-scheduler-<name>` | `scheduler\|all\|scheduler_.*\|--time-limit=86400\|` |

Templates use the placeholders `{{NAME}}`, `{{QUEUE}}`, `{{OPTIONS}}`, `{{NUMPROCS}}`, `{{APP_DIR}}`, `{{WORKER_USER}}` (`www-data`), `{{DEPLOY_USER}}` and `{{DEPLOY_HOME}}`. Logs go to `var/log/<program>.log` (`var/log/<program>_<NN>.log` for `messenger-multi` and `messenger-download`).

The list currently covers `node-services`; the `core` worker (`core_chat`, the commands and buttons of the chat bot, then `core_async`, the emails and the notifications); the `operations` worker (`operations_async`: the scans, the metadata, the covers and the other operations of the anime, the books and the manga, which can take minutes, the images of the items of the games, and the nightly cleanup of the expired sessions); the `files` worker (`files_async`: the files that the file managers copy, or move to another disk, and the archives that they extract, one after the other, see the [guide](../src/CoreBundle/src/Model/FileManager/README.md#copy-and-move)); the workers of the games (below); 6 `anime_episode_download` workers; the `books_editor` worker (EPUBCheck runs of the EPUB editor, see [§2.8](#28-epubcheck-epub-editor)); and one scheduler for every schedule (`scheduler_.*`, so a schedule added later needs no new line).

**Workers of the games.** An idle worker takes about 27 MB on the Raspberry Pi (measured on 2026-12-26: 922 MB for 34 workers), so the providers share their workers:

| Worker | Queues, in order of priority |
| :--- | :--- |
| `games` | `elementagames`, `perfectworld`, `kurogames`, `gryphline`, `hoyoverse` (scheduled tasks) |
| `games-pulls` | `elementagames_pulls`, `perfectworld_pulls`, `kurogames_pulls`, `gryphline_pulls`, `hoyoverse_pulls` (pull syncs and imports) |
| `hoyoverse-diary` | `hoyoverse_diary` |
| `games-redeem` | `gryphline_redeem`, `hoyoverse_redeem` (code redemptions): the handlers wait between two codes, 2 seconds for Endfield and up to 6 for a game of HoYoverse. The chat command `/redeem` redeems in the `core` worker. For HoYoverse it has the same limit: a lock makes the two workers wait for each other |

A worker with several queues starts again from the first queue after each message. HoYoverse is last because it has the most messages: when HoYoLAB does not answer, the other providers wait for the message being handled (up to 10 seconds for each of its requests, the HTTP timeout), not for the whole queue. When a notification is refused, as Discord does with a burst of messages, the `core` worker leaves `core_async` alone for 5 seconds (`cooldown_strategy`) and still answers the chat commands.

**Adding a worker**: add a line to `programs.list` (e.g. `messenger|my-bundle|my_bundle|--limit=100 --time-limit=3600|`) and run `sudo scripts/setup-supervisor.sh` again. For a new game provider, add its queues to the `games`, `games-pulls` and `games-redeem` lines (the last one only if it has a queue for the redemptions), before the HoYoverse ones.

The deploy script does not run it: after deploying the first release with the chat bot, run `sudo scripts/setup-supervisor.sh` once, otherwise the chat bot acknowledges the commands ("thinking…") but never answers them. Likewise after the release that adds the `books_editor` worker: until then, an EPUBCheck run of the EPUB editor stays queued ("waiting for a worker"). Likewise, after the release that turns the anime download workers into `messenger-download`, run it once so that a restart stops waiting for (and no longer orphans) running downloads, and after the release that makes `node-services` stop as a process group, run it once, then follow the steps below to remove the old `node` that its last restart left on the port. After the release that renames the `library` worker to `operations`, run it once too: until then the operations of the anime, the books and the manga stay queued, and the old worker fails at every start. Likewise after the release that adds the `files` worker: until then a file copied in a file manager stays "Waiting" in the panel of the site. Likewise after the release that adds the `gryphline_redeem` queue to the `games-redeem` worker: until then the codes of Endfield are not redeemed. The same holds after a release that changes a template (`stopwaitsecs` of the Messenger workers, with Symfony 8.2), and after the release that merges the workers of the games and the schedulers: until then the old programs keep reading the same queues. The log files of the removed programs stay in `var/log` and can be deleted. The script restarts the whole group: run it with no download and no copy running, otherwise it waits up to 30 minutes for them, with the other programs stopped meanwhile. A copy that takes longer is interrupted: what is left of it is copied again by hand.

**Useful commands** (in a group, programs are addressed as `website-valdi:<program>`):

```bash
sudo supervisorctl status website-valdi:*
sudo supervisorctl restart website-valdi:*
sudo supervisorctl restart website-valdi:website-node-services
sudo supervisorctl tail -f website-valdi:website-messenger-core
```

**Background jobs page**: the super admins see the workers, the queues and the scheduled tasks in `/admin/background-jobs`, and can restart a running worker there. A worker with fewer processes than in `programs.list` is red: it is stopped, or `setup-supervisor.sh` was not run after the release that adds or changes it. The page cannot start a stopped worker: use the commands above. "Old code" marks a worker that started before the last deploy. An "Overdue" task means that the scheduler is not running. The page needs no setup: PHP-FPM reads the processes of the workers in `/proc`.

**Failed messages**: a message that fails after all its automatic retries goes to a failure transport (`core_failed`, or `anime_episode_download_failed` for the anime downloads), which no worker consumes. The super admins see these messages in the same page, and can send them back to their queue or delete them. After a change that removes a queue or a message class, the messages that need it can only be deleted.

**`node-services` holding the port with an old process.** Before the settings above, a restart could leave the old `node` alive on port `3003`, answering with the old code, while the new one could not start (issue #69):
- Supervisor signalled only the first process of the program (`npm`, which `bash` had replaced), and `npm` exited leaving `node` running;
- `node` itself ignored the stop once Chromium had been launched: Playwright's own `SIGTERM` handler only closes the browser and keeps the process alive.

Now Playwright's signal handlers are off and `server.js` closes the browser and exits on `SIGTERM`, `SIGINT` or `SIGHUP`. Also:
- a new `node` that cannot listen logs `could not listen on http://127.0.0.1:3003: listen EADDRINUSE` in `var/log/website-node-services.log` and exits with an error, so the program ends `FATAL` after its retries;
- the deploy checks that `/health` is answered by a process started after its restart (`startedAt`), and fails at the end if it is not.

To remove a stale process (`ss` may show it as `MainThread`):

```bash
sudo supervisorctl stop website-valdi:website-node-services
sudo ss -ltnp 'sport = :3003'     # must list nothing: otherwise kill the PID shown
sudo supervisorctl start website-valdi:website-node-services
curl -s http://127.0.0.1:3003/health   # startedAt: the Unix time of the start just made
```

After the first deploy also run `php bin/console perfectworld:nte-catalog:update` once to build the NTE item catalog (then refreshed daily by the `perfectworld` schedule).

The Kuro Games provider (Wuthering Waves, see the [KurogamesBundle guide](../src/KurogamesBundle/README.md#deployment)) needs the same steps after the deploy of the release that adds it: `sudo scripts/setup-supervisor.sh` for its `kurogames` and `kurogames_pulls` queues and its `kurogames` schedule (while no worker reads `kurogames_pulls`, a pasted convene link expires in the queue), then `php bin/console kurogames:ww-catalog:update` once to build the Wuthering Waves catalog (items and images from nanoka, banners from irminsul.gg; refreshed daily by the `kurogames` schedule). Its tables and roles come with the migrations; grant `ROLE_USER_KUROGAMES` to the users who need the tab (the deploy script already clears `core.security_hierarchy.cache`).

The Silver Palace item catalog (icons and artworks of the pulls, from sp.everness.info) is built once with `php bin/console elementagames:sp-catalog:update`, then refreshed daily by the `elementagames` schedule. Until then the pulls show initials. Each update of a catalog also makes the images of its new items, on the `operations` worker ([details](PULL_ITEM_ICONS.md#6-diagnostics--cache-management)).

The HoYoverse banner catalogs (rate-up flags and banner phases, from irminsul.gg) are built the same way, once, then refreshed daily by the `hoyoverse` schedule:

```bash
php bin/console hoyoverse:gi-catalog:update
php bin/console hoyoverse:hsr-catalog:update
php bin/console hoyoverse:zzz-catalog:update
```

The Endfield and NTE catalogs also read the irminsul.gg banner schedule (banner dates, Endfield rate-up items), and the Endfield one holds the paths of the item images: after deploying either change, rebuild both once instead of waiting for their daily task:

```bash
php bin/console gryphline:ake-catalog:update
php bin/console perfectworld:nte-catalog:update
```

The timeline of the games (events and banners) is empty until the `timeline_update` tasks run, at 06:30. To fill it at once, after the catalogs above:

```bash
php bin/console games:timeline:update
```

After the release where the worker makes the images of the items of the games, their addresses are others. Run these two once, as the deploy user: the first one removes the old images, the second one makes the new ones (160 MB, 9 minutes on the development machine, longer on a Raspberry Pi). Until then the pulls and the timeline show initials, at most until the updates of 06:00 ([details](PULL_ITEM_ICONS.md#6-diagnostics--cache-management)).

```bash
php bin/console liip:imagine:cache:remove --filter=games_pull_item_icon --filter=games_pull_item_preview --env=prod
php bin/console games:pulls:warmup-icons --env=prod
```

After the release where only the worker makes the covers of the books, run `php bin/console books:covers:warmup --env=prod` once, as the deploy user, when the `operations` worker runs. Until then the covers that no page had asked for are not shown ([details](../src/BooksBundle/README.md#48-making-the-images-of-the-covers-bookscoverswarmup)).

### 2.8 EPUBCheck (EPUB editor)
The EPUB editor of the books site checks a book with [EPUBCheck](https://github.com/w3c/epubcheck), the W3C's validator (Java), as a job of the `books_editor` Messenger queue ([BooksBundle README §6.13](../src/BooksBundle/README.md#613-epubcheck)). The server needs Java, EPUBCheck, and the worker of that queue.

**Installation**, by [`scripts/install-epubcheck.sh`](../scripts/install-epubcheck.sh) (`setup-server.sh` runs it; on a server already set up, run it alone, since `setup-server.sh` would regenerate the Mercure keys):

```bash
sudo scripts/install-epubcheck.sh
```

1. **Java**: when no working `java` is found, installs `openjdk-21-jre-headless` (no X11 libraries; arm64 on the Raspberry Pi). An existing Java 8 or later is kept.
2. **EPUBCheck**: downloads the zip of the pinned release from GitHub (`EPUBCHECK_VERSION`, today `5.4.0`: `epubcheck-5.4.0.zip`), checks its SHA-256 (`EPUBCHECK_SHA256`, today `33350c61038e71dfb3d45a76aed04bf5481e6d5500cb780f6e98db8bbd15a28c`) and refuses it when it differs, then unpacks it into `/opt/epubcheck-<version>/` (`epubcheck.jar` and its `lib/` folder, owned by root, readable by everyone).
3. **Check**: runs `java -jar /opt/epubcheck-<version>/epubcheck.jar --version` as `www-data` and fails unless it prints the pinned version. After a failure `/opt/epubcheck` still points to the previous version.
4. **`/opt/epubcheck`**: a link to that folder, replaced in one rename, so `BOOKS_EPUBCHECK_JAR` keeps its default (`/opt/epubcheck/epubcheck.jar`) across versions. A real folder already named `/opt/epubcheck` is moved aside first (`/opt/epubcheck.manual-<date>`). The older `/opt/epubcheck-*` folders are removed.

It is idempotent: with the version already installed it only checks it.

**Updating EPUBCheck**: read the new release and the SHA-256 of its zip (GitHub shows it as the asset's digest), set both at the top of the script, commit, deploy, then run the script on the server:

```bash
gh api repos/w3c/epubcheck/releases/latest --jq '{tag: .tag_name, assets: [.assets[] | {name, digest}]}'
sudo scripts/install-epubcheck.sh
```

The fixture of the tests (`tests/BooksBundle/Service/Editor/EpubCheck/epubcheck-5.4.0-report.json`) follows the JSON report of 5.4.0: check the release notes for changes to the report or to the command line (`--json`, `--locale`, `--quiet`).

**The worker**: the `books_editor` line of `programs.list`, of type `messenger-download` with one process (one Java at a time): a Supervisor stop or restart waits for a run in progress (10 minutes at most), and a final kill would also reach its `java`. After deploying the release that adds it, run `sudo scripts/setup-supervisor.sh` once (see [§2.7](#27-configure-supervisor-services); it restarts the whole group, downloads included). The deploy leaves it running, as the other workers of the long jobs ([§3.2](#32-deployment-pipeline-steps)): its `messenger:stop-workers` restarts it once a run in progress has finished. Check it with:

```bash
sudo supervisorctl status website-valdi:website-messenger-books-editor_00
sudo supervisorctl tail -f website-valdi:website-messenger-books-editor_00
```

**Resources**: each run is one `java` process with at most 1 GB of heap (`-Xmx1g`, the serial collector, an exit at the first `OutOfMemoryError`), stopped after 10 minutes; a novel takes well under a minute on the Raspberry Pi 5. The packed copy of the book it checks is written next to the working copy (`var/share/<env>/books-editor/<id>/epubcheck-<run>/`) and removed after the run.

**Without EPUBCheck** (or with the jar elsewhere and `BOOKS_EPUBCHECK_JAR` not set), the editor says "EPUBCheck is not installed on the server" and starts nothing.

**Development**: no worker runs, so a run stays queued (the editor says since when). To make the queued runs, consume this queue only (never `core_async`, which may hold real emails):

```bash
php bin/console messenger:consume books_editor --limit=1 -vv
```

---

## 3. Updates & Deployment

### 3.1 Automated Deployment (`website-deploy.sh`)
Production updates are handled by [`scripts/website-deploy.sh`](../scripts/website-deploy.sh) (which can also be triggered automatically via GitHub Actions on release publication using [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml)).

To allow the deploy user to restart Supervisor processes without a password prompt, add the following line via `sudo visudo`:
```text
YOURUSER ALL=(ALL) NOPASSWD:/usr/bin/supervisorctl
```

The script runs from its own folder outside the repository, `/var/www/website-valdi-deploy/`, owned by the deploy user, together with its local, non-versioned configuration `website-deploy.env`; the script itself is never edited on the server. Prepare it once, as the deploy user:

```bash
sudo mkdir -p /var/www/website-valdi-deploy
sudo chown "$USER": /var/www/website-valdi-deploy
install -m 0755 /var/www/valdi.ovh/scripts/website-deploy.sh /var/www/website-valdi-deploy/website-deploy.sh
cp /var/www/valdi.ovh/scripts/website-deploy.env.dist /var/www/website-valdi-deploy/website-deploy.env
nano /var/www/website-valdi-deploy/website-deploy.env   # APP_DIR, BACKUP_SCRIPT, PHP_FPM_SERVICE (optional: NODE_SERVICES_DIR, SUPERVISOR_GROUP, SUPERVISOR_NODE_SERVICE, GIT_BRANCH, NODE_SERVICES_URL)
```

- The GitHub workflow runs `/var/www/website-valdi-deploy/website-deploy.sh` over SSH. The `visudo` rule for `supervisorctl` above stays the same.
- Values not set in `website-deploy.env` keep the defaults at the top of the script. `DEPLOY_ENV_FILE=/path/to/file` selects another configuration file.
- Before the backup or any git command, the script stops with an error if `APP_DIR` is not a git checkout or `BACKUP_SCRIPT` is not executable.
- **Self-update:** the last step copies `scripts/website-deploy.sh` from the freshly pulled code over the copy in `/var/www/website-valdi-deploy/` (written next to it, then `mv`). The running deploy finishes with the old version; the new one applies from the next deploy. This works only while the folder is writable by the deploy user; otherwise the step prints a warning and the copy has to be done manually.
- **A release uses the workflow of its tagged commit.** Prepare `/var/www/website-valdi-deploy/` before publishing the release that introduces this path, otherwise that release's deploy fails because the script is not found.
- **First switch from an older script** (`/var/www/website-deploy.sh`, with the variables edited at the top of the file): an older script cannot update itself, so prepare the folder manually once as above, reusing the values of the old script in `website-deploy.env`. Once the first release with the new path has been deployed, the old `/var/www/website-deploy.sh` can be removed; from then on every deploy keeps the script up to date.

### 3.2 Deployment Pipeline Steps
1. **Database backup** via `$BACKUP_SCRIPT`.
2. **Stop the workers:** `sudo supervisorctl stop` for every Messenger worker and scheduler of the group, so that none runs while the code on disk changes. The tasks due meanwhile run when the schedulers start again (`stateful` in `config/packages/scheduler.yaml`).
    - The workers of the long jobs (type `messenger-download`) are left running: a stop would wait for the running download, EPUBCheck run or copy of files, up to 30 minutes.
    - `node-services` is restarted at step 11.
    - If the deploy fails before step 7, the workers stay stopped, and the script prints the command that starts them.
3. **Pull latest code:** `git fetch origin` and `git reset --hard origin/$GIT_BRANCH` (`main` by default). The fetch also brings the tag of the release: it is the version that the site shows in "What's new", read when steps 5 and 6 build the container.
4. **Purge stale Symfony cache:** `rm -rf var/cache/prod var/cache/dev` before running Composer to prevent `ClassNotFound` errors when bundles, namespaces, or packages are updated or removed.
5. **PHP dependencies & migrations:** `composer install --no-dev --optimize-autoloader --no-interaction` and `php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration`, followed by `php bin/console cache:pool:clear core.security_hierarchy.cache`: the database role hierarchy is cached in an application pool under `var/share/`, which step 4 does not remove.
6. **Warmup cache:** `php bin/console cache:warmup --env=prod`. Then `php bin/console cache:pool:prune` removes what expired in the cache pools under `var/share/`, such as the old thumbnails of the file managers; a failure only prints a warning.
7. **Start the workers with the new code:** `php bin/console messenger:stop-workers`, which makes the workers of the long jobs exit after their job (Supervisor starts them again), then `sudo supervisorctl start` for the ones stopped at step 2.
8. **Sync the chat commands:** `php bin/console chat:commands:sync --platform=discord --env=prod` replaces every global slash command of the Discord application, and `php bin/console chat:commands:sync --platform=telegram --env=prod` the command menu of the Telegram bot (private chats, English and Italian), with the commands of the deployed version. Each only prints a note while its token is empty (`DISCORD_BOT_TOKEN`, the bot token of `TELEGRAM_DSN`), and a failure (service unreachable, token revoked, payload refused) prints a warning without stopping the deploy: run the same command again by hand once fixed. `--dry-run` prints the payload without calling the service.
9. **Assets and frontend build:** `php bin/console assets:install public --no-interaction`, then `npm ci` and `npm run build`.
10. **Update `node-services`:** `cd node-services && npm ci --omit=dev && npx playwright install chromium`.
11. **Restart `node-services`:**
    - `sudo supervisorctl restart website-valdi:website-node-services`, then a check that `$NODE_SERVICES_URL/health` (default `http://127.0.0.1:3003`, set in `website-deploy.env`) is answered within 30 seconds by a process whose `startedAt` is not older than the restart. If it is not (the restart failed, nothing listens, or an old process holds the port), the deploy goes on, then ends with an error and the commands to fix it (see "`node-services` holding the port with an old process" in §2.7).
    - The script does not reload PHP-FPM: the command that flushes OPcache without dropping active HTTP requests (`sudo systemctl reload "$PHP_FPM_SERVICE"`, after step 12) is commented out.
12. **Set the Telegram webhook**, after the workers started again (the `core` worker handles the updates, so it must run the new code): `php bin/console telegram:webhook:set --env=prod` points the bot of `TELEGRAM_DSN` to `${DEFAULT_URI}/webhook/telegram` with `TELEGRAM_WEBHOOK_SECRET`, asking only for the updates the bot handles (messages and button presses). It only prints a note while the bot token or the secret is empty, and a failure (Telegram unreachable, URL refused) prints a warning without stopping the deploy: run the same command again by hand once fixed (`telegram:webhook:info` shows the last error). `--dry-run` prints what would be sent, without the secret.
13. **Update the deploy script:** copies `scripts/website-deploy.sh` over the running copy (effective from the next deploy, see §3.1).

### 3.3 Quick Caddy / Mercure Maintenance
- **Check service status and live logs:**
  ```bash
  sudo systemctl status caddy
  tail -f /var/log/caddy.log
  ```
- **Reload `Caddyfile` with zero downtime:**
  ```bash
  sudo systemctl reload caddy
  ```
  The unit's `ExecReload` runs `mercure reload`, which sends the `Caddyfile` to the admin API (`localhost:2019`) of the running process.
  - Requests in flight, video streams and Mercure subscriptions included, carry on through the reload.
  - An invalid `Caddyfile` is refused: the command fails and the previous config keeps running.

  On a server whose `caddy.service` was generated before the `ExecReload` line, systemd answers `Job type reload is not applicable`. To fix it, add the line under `ExecStart` by hand, then reload the unit (do not re-run `setup-server.sh`):
  ```ini
  ExecReload=/var/www/caddy/mercure reload --config /var/www/caddy/Caddyfile --force
  ```
  ```bash
  sudo systemctl daemon-reload
  ```
  Until then, run the reload directly:
  ```bash
  /var/www/caddy/mercure reload --config /var/www/caddy/Caddyfile
  ```
- **Upgrading the Mercure hub** (the `mercure` binary, which is also the web server of the whole site): download the release next to the running binary, check the `Caddyfile` with it, then replace the binary and restart. A reload does not change the binary.
  ```bash
  cd /tmp && curl -fsSLO https://github.com/dunglas/mercure/releases/latest/download/mercure_Linux_arm64.tar.gz   # mercure_Linux_x86_64.tar.gz on a PC
  tar -xzf mercure_Linux_arm64.tar.gz mercure
  sudo cp -p /var/www/caddy/mercure /var/www/caddy/mercure.bak
  sudo cp -p /var/www/caddy/Caddyfile /var/www/caddy/Caddyfile.bak
  # Edit /var/www/caddy/Caddyfile here if the release needs it (see below)
  # Must end with "Valid configuration". A temporary HOME keeps the check away from the data of the running hub
  HOME=$(mktemp -d) MERCURE_PUBLISHER_JWT_KEY=only-for-this-check-0123456789abcdef MERCURE_SUBSCRIBER_JWT_KEY=only-for-this-check-0123456789abcdef \
    /tmp/mercure validate --config /var/www/caddy/Caddyfile --adapter caddyfile
  sudo install -o www-data -g www-data -m 0775 /tmp/mercure /var/www/caddy/mercure
  sudo setcap 'cap_net_bind_service=+ep' /var/www/caddy/mercure
  sudo systemctl restart caddy
  ```
  To go back, copy the two `.bak` files over and restart.
- **From Mercure 0.x, or from `protocol_version_compatibility`, to the 1.0 protocol:** the release of the site that uses Symfony 8.2 speaks only the 1.0 protocol, so the hub changes together with it. In the `mercure {}` block of the `Caddyfile`, remove `protocol_version_compatibility`, `publisher_jwt` and `subscriber_jwt`, and add these lines (the same `setup-server.sh` writes):
  ```caddyfile
  issuer https://<domain> {
      publisher {
          jwt {env.MERCURE_PUBLISHER_JWT_KEY} HS256
      }
      subscriber {
          jwt {env.MERCURE_SUBSCRIBER_JWT_KEY} HS256
      }
  }
  resource_identifier https://mercure.<domain>/.well-known/mercure
  ```
  The keys stay the same. `<domain>` is `DOMAIN_NAME`, and `resource_identifier` is `MERCURE_PUBLIC_URL`. A 0.x binary refuses these lines, so the binary and the `Caddyfile` change with one restart. Until the hub and the site speak the same protocol, the pages work without live updates. See the [Mercure Authorization Guide](../src/CoreBundle/src/Service/Mercure/README.md), §4.
- **Adding or renaming a sub-domain on an existing server:** edit `/var/www/caddy/Caddyfile` by hand (the site host list, plus `cors_origins` and `publish_origins` of the Mercure hub), then reload Caddy. Do **not** re-run `setup-server.sh`: it regenerates the Mercure JWT keys. Without the new origin in `cors_origins`, the browser blocks the Mercure `EventSource` and live progress silently falls back to polling.
- **Security headers on an existing server:** a `Caddyfile` generated before the `security_headers` snippet has none of them. Copy the `(security_headers)` block from `setup-server.sh` after the global options, add `import security_headers` at the top of the application and `mercure.<domain>` site blocks, and reload Caddy. On a local domain, leave out the `Strict-Transport-Security` line.
  - The headers are set with `?`, so a header sent by Symfony wins: a response that needs a different value sets it itself, as `GeetestService` does with `Referrer-Policy: no-referrer`, and the Mercure hub endpoint keeps its own `X-Frame-Options: DENY` and `Content-Security-Policy`.
  - `Strict-Transport-Security` has no `includeSubDomains`, because the apex domain shares the site block and other sub-domains of the domain (such as the mail provider's `mail.<domain>`) may only answer over HTTP.

### 3.4 Database Encryption (optional)
Columns mapped with the `CoreBundle` type `encrypted_text` are stored in plain text unless `DATABASE_ENCRYPTION_KEY` is set. Today these are the game account credentials (HoYoverse cookies, Gryphline account token and SKPort session, Perfect World token, Elementa Games session tokens, Kuro Games auto and access tokens, listed in the [GamesBundle guide](../src/GamesBundle/README.md#credentials-encryption-at-rest)) and the values of the API tokens of the profile page (`token.access_token`, migration `Version20261123180127`); format, behaviour and what is not encrypted are in the [Encrypted Columns guide](../src/CoreBundle/src/Service/Encryption/README.md). Existing values are converted by a command, not by a migration.

**Deploying the release** that introduces encryption changes no stored data while the key is not set.

**Before deploying a version that does not know this encryption** (an older release, or a revert of this feature), go back to plain text as described below: older code would use the `enc:v1:…` values as they are, for example sending them to the game services as if they were tokens.

**Where it fails, and how much.** A value that cannot be decrypted makes the request or the message fail instead of being used ("fails closed"), and an operation that loads many rows fails as a whole: one unreadable game account stops, for example, the HoYoverse cookie refresh of every account, not only the one of that account. This happens in two windows of the procedures below, so run their steps one after the other and then check the worker logs (`sudo supervisorctl tail website-valdi:<program>`, `var/log/`) for errors:
- enabling: between setting the key and the restart of every worker (step 4), workers without the key cannot read the values written meanwhile with it;
- going back: between removing the key and the last `--decrypt` (step 3), the values encrypted meanwhile cannot be read.

**Enabling it**, in this order:
1. **Deploy first, key later.** Set the key only after the release containing this feature is deployed and its workers have restarted, never in the same deploy: workers still running the older code would take encrypted values for plain ones.
2. **Generate the key** and keep a copy outside the server, **apart from the database backups**: a backup together with its key gives the values away, and without the key the encrypted values cannot be recovered (for the game accounts: they have to be logged in again).
   ```bash
   openssl rand -base64 32
   ```
3. **Configure it in the secrets vault**:
   ```bash
   php bin/console secrets:set DATABASE_ENCRYPTION_KEY --env=prod
   ```
   This adds a file to `config/secrets/prod/` and edits the versioned `prod.list.php`: run it on a development checkout, commit the result and deploy it (a second deploy, after the one of step 1). Do not run it on the server: the next deploy (`git reset --hard`) would revert `prod.list.php` and the key would no longer be loaded.

   Alternative: `DATABASE_ENCRYPTION_KEY="<key>"` in `.env.local` on the server, with no second deploy.
4. **Make every process see the key.** It is read at runtime (`%env()%`), so the container cache does not need to be cleared (unless the environment was compiled with `composer dump-env prod`: run it again). The deploy of step 3 already restarts the workers; PHP-FPM is not reloaded by the deploy script:
   ```bash
   php bin/console messenger:stop-workers      # Supervisor restarts workers and schedulers
   sudo systemctl reload <php-fpm service>     # PHP_FPM_SERVICE in website-deploy.env
   ```
   From now on values are written encrypted; the existing plain values are still read.
5. **Check, convert, verify:**
   ```bash
   php bin/console core:database:encrypt --dry-run   # per column: plain, encrypted, unreadable; writes nothing
   php bin/console core:database:encrypt             # encrypts the values still in plain text
   php bin/console core:database:encrypt --dry-run   # "Plain text" must be 0 everywhere
   ```
   Then check the features that use the encrypted columns: for the game accounts, open the games page, check that the accounts load and that an account action (e.g. a profile sync) works.

The command prints counts only, never values, and can be run again at any time. Rows changed by a worker while it runs are left alone and reported as skipped: run it again. It writes nothing if no valid key is configured or if an encrypted value cannot be decrypted with the configured key (wrong key). Run it with `APP_ENV=prod`: in debug environments the SQL log records query parameters, that is the secrets.

**Going back** (decrypt first, then remove the key):
1. `php bin/console core:database:encrypt --decrypt`, with the key still configured. Values whose plain text starts with `enc:v1:` are kept encrypted and reported (stored in plain text they could not be read back): replace them (for a game account, log it in again), then run it again.
2. Remove the key: `php bin/console secrets:remove DATABASE_ENCRYPTION_KEY --env=prod` on a development checkout, then commit and deploy (or delete it from `.env.local`, if it was set there), then repeat step 4 above.
3. `php bin/console core:database:encrypt --dry-run`: without a key it only counts and ends with an error, as expected; "Encrypted" must be 0 everywhere. Values encrypted between steps 1 and 2 (for example a login or a token refresh) are decrypted by giving the key to that one command, since a real environment variable wins over `.env.local` and the vault:
   ```bash
   read -rs DATABASE_ENCRYPTION_KEY && export DATABASE_ENCRYPTION_KEY
   php bin/console core:database:encrypt --decrypt
   unset DATABASE_ENCRYPTION_KEY
   ```

- **Changing the key**: go back with the old key, then enable the new one (there is no key rotation).
- **Reverting migration `Version20261121183000`** (Gryphline session columns back to `VARCHAR(255)`): decrypt first, encrypted values do not fit.
- **API tokens already in the database** when `Version20261123180127` is deployed: the migration computes their `token_hash`, so they keep logging in; their values stay in plain text until `core:database:encrypt` runs (with a key already set, run it after that deploy). Reverting that migration refuses to run while some token value is encrypted: decrypt first.

---

## 4. Shared Folder (Media & File Managers)

### 4.1 Role in the Project
The shared folder (typically mounted under `/media/...`) acts as a centralized local storage area shared across the Symfony web app, background workers, external media servers (such as Plex), and LAN clients (via Samba). It is primarily used for:
- **Anime Downloads (`AnimeBundle`):** Messenger workers download and store anime episodes and season folders under `ANIME_BASE_FOLDER` (and the films under `ANIME_FILM_FOLDER`, when it is set) inside the shared folder, making them immediately available for in-browser playback and external media servers like Plex.
- **Web File Managers (`BooksBundle`, `AnimeBundle`, `MangaBundle`, `VideosBundle`):** these bundles embed the shared `CoreBundle` `FileManager` (`FileManagerTrait`) to browse, upload, move, rename, edit, and stream files from their configured root paths (`Library::$basePath` for the books and the manga, `ANIME_BASE_FOLDER` and `ANIME_FILM_FOLDER`, `VIDEOS_BASE_FOLDER`). They stay inside those folders ([guide](../src/CoreBundle/src/Model/FileManager/README.md)): a symbolic link that leads out of a root is neither listed nor opened, and a root that does not exist (an unmounted disk) is an error, never created. The books and the manga admins can add a library on another folder from the site, only below the folders of `BOOKS_LIBRARY_ROOTS` and `MANGA_LIBRARY_ROOTS` ([§2.4](#24-configure-envlocal)).

### 4.2 Setup with `setup-shared-folder.sh`
```bash
sudo ./scripts/setup-shared-folder.sh /media/xyz
```

What [`scripts/setup-shared-folder.sh`](../scripts/setup-shared-folder.sh) does:
1. **`condivisi` system group:** creates the `condivisi` group if missing and adds `root`, `www-data`, `plex` (when present on the system), and the local user (`$SUDO_USER`).
2. **Ownership & permissions:**
   - Sets recursive ownership to `<real_user>:condivisi`.
   - Applies `u=rwX,g=rwX,o=rX`: directories receive `2775` (with **`setgid` `g+s`** so new subdirectories inherit the `condivisi` group) and regular files receive `0664`. The capital `X` keeps the execute bit of a file that already had one, so files that were executable (often everything, on a folder that was `0777`) become `0775`, not `0664`; this is left as it is on purpose. `.sh` scripts are always made executable (`ug+x`, `0775`).
3. **Automatic inheritance (POSIX ACLs):** installs `acl` if missing and applies `setfacl -R -d -m u::rwx,g::rwx,o::rx` so any new files or folders created by PHP-FPM/Symfony, Messenger workers, Plex, or Samba automatically remain readable and writable by the `condivisi` group.
4. **Service reload & Samba config:** restarts every active PHP-FPM service (`php*-fpm`) and `plexmediaserver`, so their processes join the group right away, and prints each one (or asks to restart them by hand when none is active). Until 2026-12-12 the script looped over `php*-fpm` with `systemctl is-active`, which does not expand patterns, so nothing was restarted. The Messenger workers (supervisor) are not restarted here, since that would stop the downloads in progress: they join the group at their next restart, which every deploy does. Then, if `smbd` is installed, the script offers to append the share block to `/etc/samba/smb.conf`:

```ini
[xyz]
   comment = xyz
   path = /media/xyz
   browsable = yes
   writable = yes
   guest ok = no

   force group = condivisi
   create mask = 0664
   directory mask = 2775
   inherit permissions = yes
```

> **Note:** to use the `condivisi` group in your current shell session without logging out, run `newgrp condivisi`.

> **Note:** the group lets PHP-FPM (`www-data`) write a file that another user owns (copied over Samba, made by hand), but only the owner of a file (or root) may change its mode. The file managers of the sites, the anime library (`AnimeStorage`) and the books libraries (`Library::getFilesystem()`) go through `App\CoreBundle\Flysystem\SharedFolderAdapter`: after a write, Flysystem sets the file to `0664`, and when that `chmod()` is refused on a file of another user, the write still counts as done and the owner's mode stays (the setgid folders and the ACLs keep it shared). Before, the file manager answered `500 Error writing file` although the content was written.
