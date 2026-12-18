# Elementa Games Bundle (`ElementagamesBundle`) — Feature Guide

The **`ElementagamesBundle`** is the Elementa Games provider of the unified games frontend ([`GamesBundle`](../GamesBundle/README.md), tab **Elementa Games** on `games.<domain>`). It currently manages **Silver Palace** (publisher Elementa / Happy Elements; `game_id = 1`, `game_biz = sp`, slug `sp`).

It supports the Elementa passport login (email + password, with the Tencent captcha the login server may ask for), game profile sync from the passport role list, a weekly keep-alive of the 30-day session, manual code redemption with the redemption history of each role, and a pull tracker fed **only by file imports** of [silver-palace-exporter](https://github.com/an2nin/silver-palace-exporter) exports: the gacha history page needs a link signed by the game, so there is no server-side sync.

---

## 1. Feature Overview

| Feature | Status | Details |
| :--- | :---: | :--- |
| **Email + password login** | ✅ | `login.elementagames.com/v3` web SDK (the one of the code redemption page and of the Elementa User Center); encrypted request envelope; the password is never stored |
| **Tencent captcha** | ✅ | Code `1030` with `verifierType = tianyuIntl`: the user solves the Tencent Captcha (international) in an iframe of the site, then the login is sent again with the ticket |
| **One trusted device per account** | ✅ | A device id (`udid`) is generated once per account and reused by every call and re-login; Elementa lists it as "WebsiteValdi / Silver Palace Integration" among the account's trusted devices, and a re-login from it normally needs no captcha |
| **Account deduplication & safe re-login** | ✅ | Keyed by the Elementa `passportId`; a re-login must return the same passport |
| **Profile sync** | ✅ | Role list: role UID, nickname, level, server/region, avatar key (no avatar image is available) |
| **Session keep-alive** | ✅ | Weekly `fetchCurrentToken` moves the 30-day expiry forward; a refused session flags the account and notifies the owner |
| **Code redemption** | ✅ | Manual, per profile, from the "Redeem Codes" page; a code already redeemed is reported, not an error |
| **Redemption history** | ✅ | Every code redeemed by the role (this site, the official page, the game), in server time |
| **Pull tracker (file import)** | ✅ | One silver-palace-exporter file per role holds every banner; live per-banner Mercure progress; shareable pulls card (site and chat `/pulls`) |
| Automatic code redemption | — | No code source for Silver Palace yet |
| Missing pulls, item icons | — | No manual pulls (`supports_manual_pulls` false); no open item catalog: names and rarity only |
| Check-in, stamina, notes, pull sync | — | No web API exists; the gacha history page needs a link signed by the game |

### Game service

`SilverPalaceService` implements the bundle `Model/Game/GameInterface` (static `getGameBiz()`/`getGameId()`/`getPassportAppId()`, region and timezone of the passport servers), `Model/Game/HasCodeRedeemInterface` and `Model/Game/HasPullTrackerInterface` (`getGachaConfig()`, `getRarityConfig()`, `getBannerPullLabels()`, `getBannerGroups()`, see [§3](#3-pull-tracker)). It is located through the `elementagames.game.id` / `elementagames.game.biz` tags, like the game services of the other providers: the passport is shared by every Elementa game and the role list mixes their roles, so only roles whose `appId` matches a game service (`silver` for Silver Palace) become profiles.

| Server id | Server name | Region | Display timezone (fixed offset, no DST) |
| :--- | :--- | :--- | :--- |
| `978` | Europe | EU | `Etc/GMT-1` |
| `976` | Asia | ASIA | `Etc/GMT-8` |
| other | America, Japan, Korea, SEA, TW/HK/MO (by English name) | NA, JP, KR, SEA, TW | `Etc/GMT+5`, `Etc/GMT-9`, `Etc/GMT-9`, `Etc/GMT-8`, `Etc/GMT-8` |

Only the Europe server id is verified on a real account; the timezones are the usual server offsets and are not verified for Silver Palace yet (the game shows server times without offset). An unknown server gets no region and the `UTC` timezone.

---

## 2. Authentication (`ElementaSdkClient`, `ElementagamesAuthService`)

### Request envelope (`ElementaEnvelopeCipher`)

Every login API call is a POST to `https://login.elementagames.com/v3/api/v3/...` whose body is sealed like the official web SDK does:

- a fresh P-256 key pair per request; the AES-256-GCM key is SHA-256 of the ECDH shared secret with the fixed server public key (`ElementaEnvelopeCipher::SERVER_PUBLIC_KEY`, embedded in the SDK);
- body = base64(iv (12 bytes) ‖ ciphertext ‖ tag (16 bytes)) of the JSON payload; the client public key (SPKI DER, base64) travels in `Lys-Client-Pub`;
- the `data` / `ret` field of the answer is encrypted with the same key and layout (or plain JSON for some answers).

Other headers: `Lys-Service: web`, `lys-request-base64encoded: true`, `Lys-DcAppId: sdk_jssdken_prod`, `Lys-JshostType: silver_obtshare`, `Lys-TraceId`, `Lys-SessionId`, `sdk-udid`, and the User Center `Origin`/`Referer`. The cipher takes the server key in its constructor so tests can play the server.

### Calls

| Call | Endpoint | Notes |
| :--- | :--- | :--- |
| Login | `/api/v3/webLogin` | `platform = jssdk_passport_silverwebglobal`, `appId = silver`, `serverNode = SG`, `channelName = email`, `deviceModel/deviceBrand` = our label, `udid`, `extraParams` = JSON string with the lowercased email, the password, `sub_channel = web2`. Returns `channelToken`, `heiToken`, `passportId`, `sdkUid`, `expireTime` (ms, 30 days) |
| Login with captcha | same | same payload + `verifierType = tianyuIntl` and `captchaToken = {ticket, randStr}` |
| Session keep-alive | `/api/v3/fetchCurrentToken` | `{appId, channelToken, heiToken, udid}`: confirms the session and moves its expiry 30 days ahead. **Adds a row to the account's login history on Elementa** at every call |
| Role list | `/api/v3/passport/role/query` | `{roleQueryScope: ALL, serverType: FORMAL, channelToken, heiToken, udid}`: tokens in the body, no cookie needed and nothing added to the login history. `extParams` is a JSON string with `level` and `avatarKey` |

| Answer code | Meaning | Mapped to |
| :--- | :--- | :--- |
| `0` | OK | — |
| `1030` | Captcha required (`verifierType`) | `ElementagamesCaptchaRequiredException` → captcha step |
| `5`, `28`, `90`, `91`, `1028`, `1033` | Session refused (`28` = `VALIDATE_TOKEN_ERROR`: an older channelToken after a new login) | `ElementagamesAuthException` (HTTP 409), account flagged `token_refresh_failed`; on the login itself (no session yet) a generic error with the code |
| `40` / `45` | No account for this email / wrong password (login only) | `ElementagamesApiException` (HTTP 422) with a user-facing message |
| `1015`, `1062`, `1063` | Risk control | `ElementagamesApiException` |
| HTTP 5xx/429, network error, body not JSON | Elementa unreachable | `ElementagamesUnavailableException` (HTTP 502): scheduled tasks keep the account state |

Verified behaviour (live, December 2026):

- **The latest password login wins.** A new login through this SDK issues a new `channelToken` (the `heiToken`, `passportId` and `sdkUid` stay the same) and the previous `channelToken` stops working (`28` on the passport API, `-3` on the gift API). This happened both for a login from the same `udid` and for one from another `udid` (a stored session died when the same passport logged in from a new device). An earlier browser login on the official pages did not affect a stored session, so the official site may keep its own session another way (not verified). Consequence: logging in with the password elsewhere through the same web SDK can end the session stored here; the next keep-alive, sync or redemption flags the account and the user logs in again.
- A re-login from an already trusted `udid` did not ask for a captcha; the first login from a new `udid` asked for one once, and later did not (risk-based).
- The session lasts 30 days and `fetchCurrentToken` slides it; the tokens did not rotate on keep-alive (the client stores whatever comes back anyway).
- **Credentials travel in the request bodies**, so the HTTP client is declared inline with `#[AutowireInline([HttpClient::class, 'create'], …)]`: no logger, no profiler tracing, no retry. Errors are rethrown without the original exception, and logs carry only the exception class and code.
- `channel_token` and `hei_token` are encrypted in the database when `DATABASE_ENCRYPTION_KEY` is set (see [Credentials encryption at rest](../GamesBundle/README.md#credentials-encryption-at-rest)); `udid` is not.

### Flows

1. `POST /accounts/login/start {email, password}` (or `/accounts/{id}/relogin/start`) picks the device id (the account's own for a re-login or for an email the user already added, else a new one) and logs in. Without captcha the account is created or updated and its profiles are synced.
2. When the server answers `1030`, a login session is opened (`AuthSessionStore`, 10 minutes) holding the email, the **encrypted** password, the device id and the re-login target; the answer is `captcha_required` with `captcha = {provider: tencent, app_id}`.
3. `GET /accounts/login/captcha-frame?login_session_id=…` serves the iframe page (`TencentCaptchaFrameRenderer`) that loads `TJNCaptcha-global.js` and posts `TCAPTCHA_READY` / `TCAPTCHA_SUCCESS {ticket, randstr}` / `TCAPTCHA_CLOSE` / `TCAPTCHA_ERROR` to the parent (same origin only); the parent posts `TCAPTCHA_OPEN` to show the widget again. The SPA side is `assets/components/account/TencentCaptchaFrame.jsx`, plugged into the shared `CaptchaStep` through its `FrameComponent` prop.
4. `POST /accounts/login/captcha {login_session_id, captcha: {ticket, randstr}}` sends the login again with the ticket. A ticket the widget makes up when it could not run (`trerror_…`, `errcap_…`) is refused without calling Elementa. If the server asks for a captcha again, or Elementa cannot be reached, the same login session stays open; any other end of the login (success, wrong password, refusal, passport mismatch) deletes it at once, with its encrypted password.
5. `POST /accounts/{id}/sync` refreshes the profiles from the role list; `bin/console elementagames:fetch-game-profiles [<accountId>]` does the same from the CLI.
6. `DELETE /accounts/{id}` removes the account from the site; its device stays in the trusted devices of the Elementa User Center until the user removes it there.

Re-login safety: a login ends the session of its passport on any other device, so a re-login must not reach another stored account by mistake.
- A re-login typed with the email of another account of the same user is refused before any call ("use Re-login on that account").
- A re-login that still lands on another stored passport (its email changed meanwhile) is refused as not matching, but that other account keeps the new session, so it is not left with a dead one. The account being re-logged is left unchanged.

Account ownership is checked by the shared `GamesBundle\Security\GameAccountOwnerVoter` (`GAME_ACCOUNT_OWNER`); profile routes also check that the profile belongs to the account.

### Code redemption (`ElementaGiftClient`, `ElementagamesRedeemService`)

The Silver Palace code page (`silverpalace.elementagames.com/special/gift/`) calls a plain JSON API with the passport session in the body:

| Call | Endpoint | Notes |
| :--- | :--- | :--- |
| Redeem | `POST /server/index.php/gift/exchange` | `{channelToken, channelName: email, heiToken, passportId, roleId (role UID), worldId (server id), code, lang, utm_*: unknown}` |
| History | `POST /server/index.php/gift/history` | same authentication + `page`; rows `{id, code, role_id, world_id, created_at}`, `total`, `page`, `limit` (10) |

| Answer code | Meaning | Mapped to |
| :--- | :--- | :--- |
| `0` | Redeemed | `redeemed` |
| `-19` | "you already own this item": the role already redeemed the code | `already_redeemed` (not an error) |
| `-3` | "Verification Failed": session refused | `ElementagamesAuthException` (409), account flagged |
| other | Code refused (invalid, expired, …) with Elementa's `desc` | `ElementagamesApiException` (422) with that message |
| HTTP ≥ 400, not JSON | Elementa unreachable | `ElementagamesUnavailableException` (502) |

- Site API: `POST /accounts/{account}/gameProfiles/{profile}/codes/redeem {code}` → `{status, code, message}`; `GET …/codes/history?page=N` → `{items: [{id, code, redeemed_at}], total, page, limit}`. Codes are uppercased and trimmed, then must match `^[A-Z0-9]{4,32}$` (the official page's rule).
- `created_at` is the server's wall clock without timezone (the in-game mail shows the same time): it is shown as is, labelled "server time", never converted.
- The game service declares the capability (`HasCodeRedeemInterface`); the profile JSON exposes it as `supports_code_redeem`, which adds the "Redeem Codes" action (shared `profileActions` of the provider descriptor) to the profile card. The page also takes `?code=XXXX` to prefill the field, like the official page.
- Codes are redeemed only on request: there is no automatic redemption, and nothing is stored on the site (the history is read from Elementa).

### Session keep-alive (`SessionKeepAliveMessage`, `ElementagamesSessionKeepAliveService`)

Modelled on the HoYoverse cookie refresh (`UpdateCookieMessageHandler`):

- **Weekly** (task `session_keep_alive`, Wednesday 04:30): each `fetchCurrentToken` writes a login history row on Elementa, so it does not run more often than needed to keep a 30-day session alive (a week leaves three more attempts before expiry).
- Success stores the returned tokens and expiry, clears `token_refresh_failed` and sets `last_token_refreshed_at`. An answer without `expireTime` leaves the expiry unknown (`null`) rather than keeping the old date, which would soon report a working session as expired.
- Each account is saved right after its call, before its notification, so a re-login made later in the batch is never overwritten and a retried message does not notify twice.
- A refused session sets `token_refresh_failed`, unless the stored tokens changed while the call ran (a re-login replaced them, which invalidates the ones the call used). The profile sync has the same guard: it asks the role list again with the new tokens instead of flagging the fresh session.
- Elementa unreachable: nothing changes and nobody is notified; the next run tries again.
- The owner is notified (`UnifiedNotificationService`) only on transitions: first refusal ("Session Expired") and recovery ("Session Restored").
- Profiles are **not** synced by the keep-alive (same as the other providers: after login, from the account card, or from the CLI).

The account card shows the shared `SessionStatusTag` ("Session Active" / "Session Refresh Failed"); it also turns red once `token_expires_at` is past, since an expired session cannot renew itself.

---

## 3. Pull tracker

The gacha is called **Revelation** in the game: Repertoire banners give characters, Monologue banners give Motives (weapon-like items), paid with Reactor Crystals. The tracker counts "Revelations" and stores rarity as stars (5/4/3).

### Export format (silver-palace-exporter, `format_version` 2)

Produced by [silver-palace-exporter](https://github.com/an2nin/silver-palace-exporter) (MIT), which reads the history pages the game opens. **No real file has been checked yet**: the importer and its test fixtures follow the exporter's description.

| Part | Content |
| :--- | :--- |
| File | `SilverPalace_<role_id>.json`, one per role, every banner inside |
| Header | `game` (`silver_palace`), `exporter` (`silver-palace-exporter`), `exporter_version` (e.g. `0.2.0`), `format_version` (`2`), `updated_at` (UTC ISO), `region` (may be null), `world_id` (server id, e.g. `978`, may be null), `role_id` (may be null), `lang` (e.g. `c_en`), `banners` |
| Banner | keyed by pool id (`1001`, `4001`, possibly `unknown`): `name` (the `pool_type_name` of its records, may be null), `updated_at`, `last_download_complete`, `count`, `records` |
| Record | the game server's row, unchanged (extra keys may appear): `item_type_name` (e.g. `Character`), `item_name`, `level`, `pool_type_name`, `date` (`Y-m-d H:i:s`, server clock, no offset). No record id. **Newest first**; every pull of a 10-pull shares one `date` |

`level`: 0 = 3★, 1 = 4★, 2 = 4★ rate-up, 3 = 5★, 4 = 5★ rate-up. About 6 months of history are available.

### Banners and pity rules

Each pool id is its own banner group (pity group). Known pools are listed even without pulls; any other stored pool gets its group from the `pool_type_name` of its newest row. Everything about the kinds lives in `SilverPalaceService` (`BANNER_KINDS`, `KNOWN_POOLS`) and is resolved at read time only (nothing about it is stored):

1. pool id: `1001` Standard Repertoire (standard character banner), `4001` Debut Performance (beginner banner); `1002`, `2001` and `3001` exist but their names are not known yet;
2. else English keywords of the name: `Debut` → Debut; `Monologue` → Limited Monologue with `Limited`, else Standard Monologue; `Repertoire` → Limited Repertoire with `Limited`, else Standard Repertoire; `Limited` alone → Limited Repertoire;
3. else default limits (80, no rate-up), named after the records (or "Banner `<id>`").

The `unknown` pool is always labelled as such ("Unknown banner (<name of its records>)", or "Unknown banner"), so that it is never taken for the real pool of the same name; its pity limits still follow the kind read from that name.

| Kind | 5★ hard pity | Rate-up |
| :--- | :--- | :--- |
| Debut Performance | 50 | no |
| Standard Repertoire | 80 | no |
| Standard Monologue | 80 | no |
| Limited Monologue | 80 | yes |
| Limited Repertoire (rate-up character) | 100, reported to count towards the featured character only (a standard 5★ does not reset it) | yes |

> ⚠️ **Unverified**: the hard pities come from launch guides, not from the game or from real histories. The 4★ guarantee (10, "a 4★ or better") is the usual value, not verified either.

Implementation (`Service/Pull/SilverPalacePullStatsCalculator`, same JSON shape as the other providers so the shared pulls page and card work unchanged):
- every record is one Revelation; the 5★ pity is the number of pulls since the last 5★ of the banner group, the 4★ pity since the last 4★ or 5★;
- the Limited Repertoire shows that plain 5★ pity against its limit of 100: the featured counter ("pulls since the last rate-up 5★", level 4) has no place in the shared JSON yet (future work);
- `is_up`: true for levels 2 and 4; false for levels 1 and 3 only in a banner with a featured item (a lost 50/50), null elsewhere, so a standard banner never shows "0/N UP" on the card;
- items have no id and no icon: the page and the card show their initials.

### Import (`SilverPalaceHistoryExportImporter`, `PullBackupImportService`)

- Detection: `exporter` = `silver-palace-exporter` or `game` = `silver_palace`; a `game` naming another game is refused; `format_version` must be 2 (any other value, or none, is refused with a clear message). One file per upload (5 MB at most, `PullBackupImporterManager::MAX_UPLOAD_BYTES`, shown by the modal through `max_size_mb`; a real six-month history is well under 1 MB), sent as `file` by the shared import modal.
- A file whose `role_id` differs from the profile UID, or whose `world_id` differs from the profile server id, is refused at upload and again by the worker (a value missing on either side is not compared).
- **Identity**: `(profile, pool id, date, position in the second)`, position 0 being the most recent record of that second (the first one listed). Positions are counted over the raw records, before unreadable ones are left out, so the next ones keep their slot.
- **Times** are stored exactly as exported (game server time) in a `wall_clock_datetime_immutable` column, like the other providers' pulls.
- A banner whose records are not sorted newest first, or holding a record without a readable date (or a year outside 2000–2099), fails alone (nothing of it is written): the positions of its seconds could not be trusted. So does a banner whose key is not a game pool id (digits, or exactly `unknown`: another key would not fit the column, or would share identities with another spelling, as the column compares case-insensitively) and one with more than 100 records in a single second. A `banners` list instead of an object keyed by pool id refuses the file. Records without a readable name or level (0-4) are left out with a counted warning and keep their slot.
- **Merge, per banner (pool id)**:
  - a new identity is inserted; a stored row of the same identity is rewritten when its item, type, level or banner name differs (the file wins); with the same content nothing is written (not even `imported_at`), so re-importing the same file changes nothing;
  - the file is the whole truth for the period it covers: stored recorded rows it lacks are deleted when they are newer than its **oldest second** and not newer than its newest record. The oldest second is never cleaned (the ~6-month window can cut a 10-pull there, leaving only its most recent records); stored rows older than the file, or newer than it (an old export imported after a newer one), are kept;
  - nothing is deleted for a banner the exporter did not finish downloading (`last_download_complete: false`, or a `count` that does not match its records) or holding unreadable records;
  - the `unknown` pool is a banner of its own, and never the whole truth of a period: it may be a different banner from one file to the next, so it deletes nothing;
  - when a banner is imported under its real pool id, stored `unknown` rows that are the very same records (same second, position, item, type, level and banner name) are deleted, with a warning, so those pulls are not counted twice.
- **Counts**: the shared summary has `imported` (inserted), `updated` and `skipped` (unchanged + unreadable); each banner of the progress also has `unchanged`, `malformed` and `removed`, and removals are listed in the warnings.
- Imports run on the `elementagames_pulls` Messenger transport (`ImportPullsBackupMessage`) inside the profile lock (`elementagames_profile_pulls_<id>`, taken without waiting), with per-banner progress published through `Service/Pull/PullOperationTracker` (Mercure topic of the owner of the profile, `https://games.<domain>/elementagames/users/{userId}/pulls/progress`; status in `elementagames.pull_import_status.cache`).

### Endpoints (`ApiGameProfilePullsController`)

Same paths and route names as the other providers (names `api_elementagames_game_profiles_pulls_*`), under `/accounts/{account}/gameProfiles/{gameProfile}/pulls`:

| Endpoint | Route name suffix | Notes |
| :--- | :--- | :--- |
| `GET …/pulls/overview` | `pulls_overview` | Known banners and every stored pool, monthly timeline, importer metadata, Mercure topic, running import |
| `GET …/pulls?banner=&rarities=&search=&page=&limit=` | `pulls_list` | Rows of one banner (pool id), newest first; an unknown banner falls back to the first one |
| `POST …/pulls/import-backup` | `pulls_import_backup` | `importer` + one `file`; checked (format, role, server) before it is queued (202), 409 while an import runs |
| `GET …/pulls/operations/{operationId}` | `pulls_operation_status` | Status of an import of this profile (`operationId` is a UUID; anything else is a 404) |
| `GET …/pulls/card` | `pulls_card` | Shareable card (`ElementagamesPullCardBuilder`, also used by the chat `/pulls`, whose banner list holds the configured banners and every pool with stored pulls) |

There are no missing-pulls routes. A profile of another account answers 404, like the other profile routes of the bundle.

---

## 4. Configuration

| Item | Value |
| :--- | :--- |
| Routes | `config/routing.yaml`: host `%games.domain_name%`, prefix `/api/elementagames`, name prefix `elementagames_` |
| Roles | `ROLE_ADMIN_ELEMENTAGAMES → ROLE_USER_ELEMENTAGAMES → ROLE_USER_GAMES` (migration `Version20261218154600`) |
| Tables | `elementagames_account`, `elementagames_game_profile` (migration `Version20261218154519`), `elementagames_pull` (pull tracker, migration `Version20261218164952`) |
| Messenger | transports `elementagames` (scheduled tasks) and `elementagames_pulls` (pull imports) |
| Scheduler | schedule `elementagames` (`ScheduleProvider`, tasks from `config/packages/elementagames.yaml`) |
| Cache pools | `elementagames.auth_session.cache` (10 min), `elementagames.pull_import_status.cache` (1 h) |
| HTTP clients | inline SDK and gift clients (no logger) |
| Logs | channels `elementagames` (`var/log/elementagames.log` in prod) and `elementagames.sp` (`var/log/elementagames-silver-palace.log`) |

### Deployment

1. Run the migrations, then `bin/console cache:pool:clear core.security_hierarchy.cache` (done by `website-deploy.sh`) and grant `ROLE_USER_ELEMENTAGAMES` to the users who need the tab.
2. Supervisor: `elementagames`, `elementagames_pulls` and `scheduler_elementagames` are in [`scripts/supervisor/programs.list`](../../scripts/supervisor/programs.list); run `sudo scripts/setup-supervisor.sh` again to add them (see [Configure Supervisor Services](../../docs/SERVER_SETUP_AND_DEPLOY.md#27-configure-supervisor-services)). Without an `elementagames_pulls` consumer an import stays queued and blocks new imports of the profile for one hour (in development: `bin/console messenger:consume elementagames_pulls -vv`).
3. `bin/console elementagames:task session_keep_alive` queues the keep-alive by hand (`--list` shows the schedule, `--sync` runs it in the command).

---

## 5. Design notes

| Decision | Reason |
| :--- | :--- |
| Password login only | The only login of the web SDK that needs nothing from the game. The email code login exists in the SDK but is disabled for Silver Palace (`loginCode: false` in the SDK configuration); it can be added if Elementa enables it. |
| Captcha solved by the user in an iframe | The site never solves or bypasses the captcha: the same widget as the official page runs in the user's browser, and only its ticket is forwarded. |
| One device id per account, reused | Matches what HoYoverse does with its device id: one recognisable entry in the trusted devices, and re-logins without captcha. |
| Redemption history read live, nothing stored | Elementa keeps the full history of the role from every source; a local copy would only miss the codes redeemed elsewhere. |
| Weekly keep-alive, profiles synced by hand | `fetchCurrentToken` is the only call that extends the session and it leaves a login history row; the role list (which does not) is enough for profiles and runs only when asked. |
| Re-login check on `passportId` | The email can change; the passport id is the account identity. |
| No avatar image | The role list carries an 8-digit `avatarKey` and an empty `headImg`: the profile card shows initials, as for NTE. |
| Pull tracker fed by file imports only | The gacha history page of the game needs a link signed by the game client; only a tool reading it on the player's machine (silver-palace-exporter) can export it. |
| Identity `(pool id, date, position in the second)` | The game rows have no id and a 10-pull shares one date; positions counted from the newest record stay stable when the 6-month window cuts the oldest records of a second. |
| The file wins over its own period, never beyond | A complete download is the server's full history for that period, so stored rows it lacks were wrong; outside the period, or for an incomplete or partly unreadable banner, nothing proves a stored row wrong. |
| Banner kinds resolved at read time, pity values as data | The pool names and pity rules are not verified: changing `SilverPalaceService::BANNER_KINDS`/`KNOWN_POOLS` fixes every stored pull at once, without a migration. |
| Dedicated, simple stats calculator | Same contract and JSON shape as the other providers' calculators (the shared page and card work unchanged); no missing pulls, no catalog, no featured counter until the rules are confirmed. |
| Pull actions in their own controller | Like the code redemption page: the profile controller stays small, and the routes keep the names of the other providers. |

### Known limitations and open points

- **Server timezones** are not verified (only the Europe server id is). Times shown by the game carry no offset.
- **Accounts created with Google, Apple or Facebook** need a password set in the Elementa User Center first.
- **One Elementa account on two site users**: each user gets its own device id, and the latest login wins, so the two sessions end each other; the keep-alive then reports "Session Expired" to one of them. Add an Elementa account to one site user only.
- **Undocumented SDK**: constants live in `ElementaSdkClient` and `ElementaEnvelopeCipher` (server key, platform, header values) and may change with an SDK update. Automated account access may be against the game terms of service: the bundle limits itself to login, the weekly keep-alive and the on-demand role list for the user's own account.
- **Captcha from another IP**: the production server egresses on the same public IP as development, so the captcha behaviour seen in development should apply.
- **Pull export format**: implemented from the exporter's description, without a real file. To confirm on the first real export: the header keys, that records are newest first and that a 10-pull shares one second, the `level` values (and other `item_type_name` values), whether an incomplete download always misses the oldest pages, the time zone of `date` (server time like the code history?), the names of pools `1002`/`2001`/`3001`, and how often the `unknown` pool occurs (its records move to their real pool when a later file has them there).
- **Pity rules unverified** (see [§3](#banners-and-pity-rules)); keyword matching of banner names is English only (`lang` other than `c_en` falls back to default limits for unknown pools).
- **History window**: the game keeps about 6 months; export at least every few months.

### Possible future work

- Featured counter of the Limited Repertoire ("pulls since the last rate-up 5★", level 4, against 100) once the rule is confirmed and the shared JSON has a field for it.
- Missing pulls (manual 5★, declared pity) through the shared `ManualPullGuard`/`PullGapPlanner`, as the other providers.
- Item icons, if an open catalog of Silver Palace items appears.

---

## 6. Testing

`tests/ElementagamesBundle/`: pull tracker (importer: format detection, role/server checks, positions in a 10-pull, newest-first order, unreadable records and dates, `unknown` pool; import service against an in-memory pull table: idempotent re-import, merge rule, oldest second, incomplete and partly unreadable banners; stats calculator and banner kinds; endpoints, handler and card builder, with `Fixtures/SilverPalaceExportFixture` written from the exporter's description), envelope cipher and SDK client against a `MockHttpClient` playing the server with its own key pair (payloads, headers, error codes), auth flows (captcha session, device id reuse, passport mismatch, fallback tickets), profile sync, gift client (payloads, `-19`, `-3`, refusals, outages, history rows) and redemption service/endpoints, keep-alive service and handler (outage, refusal, re-login during the call, notifications on transitions), status provider, normalizer, captcha frame, commands. Shared wiring is covered in `tests/GamesBundle/` (routes, owner voter and routes, encrypted columns, task commands, profile providers and slugs, wall-clock pull dates, pull operation tracker, card action and chat card builder).
