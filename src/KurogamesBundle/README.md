# Kuro Games Bundle (`KurogamesBundle`) — Feature Guide

The **`KurogamesBundle`** is the Kuro Games provider of the unified games frontend ([`GamesBundle`](../GamesBundle/README.md), tab **Kuro Games** on `games.<domain>`). It currently manages **Wuthering Waves** (`game_id = 3`, `game_biz = wuwa`, status slug `ww`).

Kuro has no public API for global accounts: the bundle talks to the SDK of the PC launcher (email + password login, then tokens only) and to the convene record API of the game (history URL pasted by the user). Both are undocumented and may change with any game update.

---

## 1. Feature Overview (`Wuthering Waves`)

| Feature | Status | Details |
| :--- | :---: | :--- |
| **Email + password login** | ✅ | Launcher SDK, GeeTest v4 step when Kuro asks for one (never observed, § 2.3); the password is never stored |
| **Account deduplication & safe re-login** | ✅ | Keyed by `account_uid` (Kuro `cuid`); a re-login with another Kuro account is refused |
| **Session renewal** | ✅ | Access token reused for 72 hours, renewed under a lock per account; daily `token_refresh` task (§ 2.2, § 3.4) |
| **Profile sync** | ✅ | One game profile per server region, from the launcher role list; the profile icon is the game's icon (§ 2.4) |
| **Stamina reminder** | ✅ | Waveplates (cap `240`), every 30 minutes, with a threshold per profile (§ 3.2) |
| **Dailies reminder** | ✅ | Daily activity (`100`), 21:00 server time (§ 3.2) |
| **Weeklies reminder** | ✅ | Weekly boss challenges left, Sunday 12:00 server time (§ 3.2) |
| **Redeem code notification** | ✅ | Notification only (codes are redeemed in game), once per code and profile (§ 3.3) |
| **Pulls import reminder** | ✅ | When the last import is as old as the days chosen in the profile (30 by default), then after the same days ([GamesBundle § 4.3](../GamesBundle/README.md#43-last-pulls-import-and-reminder)) |
| **Pull tracker: convene history URL** | ✅ | PC only: a PowerShell script finds the link in the game log, the user pastes it, the 13 banner types are imported in the background (§ 4.3, § 4.4) |
| **Pull tracker: backup import** | ✅ | wuwatracker.com export, also for the pulls older than the six months the game keeps (§ 4.5) |
| **Pity, statistics, rate-up, banner phases** | ✅ | `KurogamesPullStatsCalculator` with the catalog (§ 4.6) |
| **Missing pulls** | ✅ | Manual 5★ and declared pity (§ 4.7) |
| **Catalog, icons and splash arts** | ✅ | nanoka (items, images) and irminsul.gg (banners, rate-ups), rebuilt daily (§ 4.8) |
| **Pulls share card** | ✅ | `GET .../pulls/card` and the `/pulls` chat command (§ 4.9) |
| **Pulls CSV export** | ✅ | From the pulls page, one banner or all of them ([GamesBundle § 4.4](../GamesBundle/README.md#44-csv-export)) |
| Check-in, endgame progress, automatic pull sync | — | No data for global accounts: the record id of the convene history only exists once the player opens it in game |

### 1.1 Game service

`WutheringWavesService` implements the bundle `Model/Game/GameInterface` and is located through the `kurogames.game.id` / `kurogames.game.biz` tags, like the game services of the other providers. Its logger is the `kurogames.ww` channel. The reminders, the status sections and `KurogamesGameProfileNormalizer` inspect its capability interfaces:

| Interface | Namespace | Trait | Fields exposed by the normalizer | Feature |
| :--- | :--- | :--- | :--- | :--- |
| `GameInterface` | `KurogamesBundle` | — | `pulls_reminder`, `pulls_reminder_days` | Base contract: `getGameId()`, `getGameBiz()`, `getGameName()`, `getIcon()`, `getLogger()`, and the region helpers `getRegions()`, `getServerId()`, `getRegionForServerId()`, `getRegionForUid()`, `getServerTimezone()` |
| `HasNotesInterface` | `GamesBundle` | `NotesTrait` | — | Role data of the launcher `queryRole` (`WutheringWavesNotes`), cached 5 minutes |
| `HasStaminaInterface` | `GamesBundle` | `NotesTrait` | `stamina_check`, `stamina_threshold` | Stamina reminder (Waveplates) |
| `HasDailiesInterface` | `GamesBundle` | `NotesTrait` | `dailies_check` | Dailies reminder (daily activity) |
| `HasWeekliesInterface` | `GamesBundle` | `NotesTrait` | `weeklies_check` | Weeklies reminder (weekly boss challenges) |
| `HasCodeNotificationsInterface` | `GamesBundle` | — | `code_redeem` | New redeem codes are notified, never redeemed: `getRedeemCodesPath()`, `getRedeemCodeInstructions()` |

The pull tracker is not a capability: every game of the bundle has it. The normalizer always adds `supports_pulls: true`, `supports_manual_pulls: true` and `supports_pull_sync: false` (no server-side sync).

| Region (key of the launcher role list) | `serverId` | First UID digit | Server timezone (fixed offset, no DST) |
| :--- | :--- | :---: | :--- |
| `America` | `591d6af3a3090d8ea00d8f86cf6d7501` | 5 | `Etc/GMT+5` (UTC-5) |
| `Europe` | `6eb2a235b30d05efd77bedb5cf60999e` | 6 | `Etc/GMT-1` (UTC+1) |
| `Asia` | `86d52186155b148b5c138ceb41be9650` | 7 | `Etc/GMT-8` (UTC+8) |
| `HMT` | `919752ae5ea09c1ced910dd668a63ffb` | 8 | `Etc/GMT-8` (UTC+8) |
| `SEA` | `10cd7254d57e58ae560b15d51e34b4c8` | 9 | `Etc/GMT-8` (UTC+8) |

Only `Europe` was checked against a live account. `getServerTimezone(region)` gives the timezone of the convene record times and of the daily reset (04:00 server time; weekly reset on Monday): the configured one (`kurogames.timezones`), else the bundle default (`KurogamesBundle::DEFAULT_TIMEZONES`). A profile stores its region as the key of its timezone (`parsed_timezone`): the regional tasks filter on it and the normalizer resolves it through `kurogames.timezones`.

---

## 2. Authentication

Each Kuro account (`KurogamesAccount`) belongs to a platform user and is identified by `account_uid`, the `cuid` returned by the SDK. `(user_id, account_uid)` is unique (`IDX_kurogames_account_user_uid`): a Kuro account is linked at most once per user.

- **Stored**: `account_uid`, `email` (only to prefill the re-login form), `device_num`, the long-lived `auto_token`, the `access_token` with `token_expires_at`, `last_token_refreshed_at` and `token_refresh_failed`. The password is never stored.
- **Encrypted at rest**: `auto_token` and `access_token`, when `DATABASE_ENCRYPTION_KEY` is set (see [Credentials encryption at rest](../GamesBundle/README.md#credentials-encryption-at-rest)).
- **Never serialized**: tokens, `account_uid` and `device_num` are `#[Ignore]`d on the entity and removed again by `KurogamesAccountNormalizer`, which adds `has_token`.
- **Session badge** (shared `TokenSessionTags`): "Session Active" with the last renewal, or "Session Expired" when `token_refresh_failed` is set; only then is the Re-login button highlighted. The expiry of the access token is not shown: it is renewed on demand.
- **Ownership** of the `{account}` routes is checked by the shared `GameAccountOwnerVoter` (see the [GamesBundle design notes](../GamesBundle/README.md#4-design-notes)).

### 2.1 SDK protocol (`Service/Sdk/KurogamesSdkClient`)

Chain of a session: `emailLogin()` or `autoLogin()` → `getToken()` → `generateOauthCode()` → `queryPlayerInfo()` / `queryRole()`. The same oauth code serves several launcher calls.

| Call | Endpoint | Notes |
| :--- | :--- | :--- |
| `emailLogin()` | `sdkapi.kurogame-service.com/sdkcom/v2/login/emailPwd.lg` | Signed form; obfuscated password (`scramble()`); returns the account id (`cuid`), a one-time `code` and the auto token |
| `autoLogin()` | `…/login/auto.lg` | Signed form; **rotates the auto token**: the previous one is refused at once |
| `getToken()` | `…/auth/getToken.lg` | Signed form; `code` → access token, valid 72 hours (`expires_in`) |
| `generateOauthCode()` | `…/user/oauth/code/generate.lg` | Not signed; access token → launcher oauth code |
| `queryPlayerInfo()` | `pc-launcher-sdk-api.kurogame.net/game/queryPlayerInfo` | JSON; one role per region (regions without a role are left out) |
| `queryRole()` | `…/game/queryRole` | JSON; role data (`Base`, `BattlePass`…), a snapshot saved by the game server |
| `queryConveneRecords()` | `gmserver-api.aki-game2.net/gacha/record/query` | JSON; needs no login, the record id of the history URL is the credential |

- SDK calls are form-encoded and return their status in `codes` (absent or `0` = success). `sign()` is the MD5 of the sorted `key=value&` pairs followed by the app key, with three pairs of characters swapped. The captcha fields are added after the signature and are not part of it.
- Launcher calls answer `code 1005` while the data is being prepared: they are sent up to 5 times in all (`LAUNCHER_MAX_ATTEMPTS`), 0.5 s to 2 s apart, then raise `KurogamesUnavailableException`.
- The HTTP client is declared inline, without logger nor retry: passwords, tokens and record ids travel in the request bodies, and a retried `auto.lg` would rotate the token twice.
- While a page of the games site waits for the live data (`LiveReadDeadline` of the GamesBundle), `oauth/code/generate.lg` and the launcher calls get only the time that is left. `auto.lg` and `getToken.lg` never do: Kuro replaces the auto token as soon as it receives it, so a page that stops waiting for the answer would lose the session.
- The device number (`generateDeviceNum()`, an uppercase UUID v4) is fixed per account and sent with every SDK call.
- The constants (`CLIENT_ID`, `PRODUCT_KEY`, `APP_KEY`, `SDK_VERSION`…) come from the SDK configuration of the game and live in the class.

| Exception (`Exception/`) | When | HTTP |
| :--- | :--- | :---: |
| `KurogamesAuthException` | `codes 20000`: the token is refused, the account must log in again | 409 |
| `KurogamesCaptchaRequiredException` | `codes 41000` (unverified code): solve the GeeTest v4 captcha, then send the login again | 422 |
| `KurogamesRecordExpiredException` | `code -1` on convene records: the record id expired | 422 |
| `KurogamesUnavailableException` | Transport error, HTTP 5xx/429, unreadable body, maintenance (`999` or "维护"), launcher data never ready | 502 |
| `KurogamesException` | Base class and any other refusal; `getApiCode()` holds the numeric status | 422 |

Exception messages and logs never contain passwords, tokens, record ids or response bodies: only the numeric status is kept, and no transport exception is chained (its message quotes the request).

### 2.2 Session renewal (`Service/KurogamesSessionService`)

- `getOauthCode(account)` uses the stored access token while it is more than one hour from its expiry (`RENEW_MARGIN_SECONDS`). Older access tokens stay valid after a renewal, so reads take no lock.
- Otherwise it renews under the lock `kurogames_account_token_{id}` (blocking, 120 s): `auto.lg`, flush of the rotated auto token, `getToken.lg`, flush of the access token, its expiry and `last_token_refreshed_at`. The auto token is flushed before any other call and whatever else the answer holds (`auto.lg` only has to return the new auto token: `code` and `cuid` are optional), because a lost auto token means a new login with the password.
- **Stale-token re-check**: once the lock is held the account is read again from the database. A worker that waited would otherwise send the auto token that another worker has just rotated, be refused, and flag a healthy account. If the access token is usable after that read, nothing is sent.
- **Access token refused before its expiry**: it is renewed once (unless another worker did meanwhile) and the call is sent again; a second refusal is reported as an outage (`KurogamesUnavailableException`, with the code logged) and does not flag the account.
- **What flags an account**: only `auto.lg` refusing the auto token (`KurogamesAuthException`) sets `token_refresh_failed` (the session badge turns red and asks for a new login). Anything that fails after the rotation was saved (no `code` in the answer, `getToken.lg` or the oauth code refused) leaves a working auto token behind: it is a `KurogamesUnavailableException`, changes nothing, and the next call tries again. Outages change nothing either.
- **A flagged account is never sent to `auto.lg` again**: `getOauthCode()` keeps using its access token while `token_expires_at` is in the future (old access tokens keep working), without renewing it when Kuro refuses it; once it has expired, `getOauthCode()` and `refresh()` throw `KurogamesAuthException` without calling Kuro. The flag is also checked after the lock is taken and the account re-read, so a worker that waited behind a refused renewal does not send the same dead token. Only a new login (§ 2.3, `applyToken()`) clears the flag.
- `refresh(account)` forces a renewal (daily `token_refresh` task), skipped only when another worker renewed the account while this one waited for the lock.
- **Never inside an open database transaction**: the account would be read again from the snapshot of the transaction, and the rotated auto token would not be committed by the flush.

### 2.3 Email + password login (`Service/KurogamesAuthService`, `Controller/ApiAccountAuthController`)

1. `POST /accounts/login/start` (or `/accounts/{account}/relogin/start`) with `{email, password}` (`StartLoginRequest`, validated by `#[MapRequestPayload]`).
2. `emailPwd.lg`, then the account is looked up, then `getToken.lg`: **nothing is written before every Kuro call has succeeded**, so a refusal, an outage or a re-login with another Kuro account leaves the accounts untouched.
3. `cuid`, email, device number, auto token and access token are stored, then the game profiles are synced (§ 2.4). A failed sync is only logged: the account stays saved and can be synced again.

- **Lock shared with the renewals** (`kurogames_account_token_{id}` of § 2.2, 90 s for two Kuro calls with 20 s timeouts and one write): a re-login holds it from before `emailPwd.lg` until its tokens are written, a login deduplicated by its `cuid` from the moment the account is known. Once the lock is held the account is read again, so a background renewal can neither run between the calls of a login nor have its result (rotated auto token, failure flag) lost: Doctrine would not write a flag it believes unchanged. The lock is not held while a captcha is pending; the resumed login takes it again. The profile sync runs after the lock is released.
- **Two first logins of the same Kuro account at once**: the unique index refuses the second insert; the entity manager is reset and the row of the first login is updated instead (latest login wins).

- **Add account**: a login of a Kuro account already linked to the user updates that account in place (`200`); a new one answers `201`.
- **Re-login**: the device number of the account is reused, and a `cuid` different from the stored `account_uid` is refused with `422 … does not match existing Account …`.
- **Refusals**: any refusal of a login call is a `422` with the numeric code only (`Kuro Games refused the login (code N)…`), `codes 20000` included: the codes of a wrong email or password are not known. Outages are `502`.
- **Captcha (unverified)**: Kuro asks for a GeeTest v4 captcha on a risk basis. It never appeared, from the development machine or from the production server, which share one residential IP: a login from another network was never tried. So `codes 41000`, the captcha id of the game (`KurogamesCaptchaRequiredException::CAPTCHA_ID`) and the four form fields (`geetestCaptchaOutput`, `geetestGenTime`, `geetestLotNumber`, `geetestPassToken`) come from open source clients and were never exercised live.
  - On a captcha request the login waits in `kurogames.auth_session.cache` for 10 minutes (`AuthSessionStore`: email, device number, the password encrypted with AES-256-GCM) and the step result is `captcha_required` with a `login_session_id`. Kuro sends no challenge: the widget only needs the captcha id.
  - `GET /accounts/login/geetest-frame?login_session_id=` renders the shared GeeTest frame; `POST /accounts/login/captcha` sends the same login again with the solved captcha.
  - A captcha asked again keeps the same session; any other refusal closes it; an outage keeps it, so the user can try again.
- **Frontend**: `AddAccountDrawer` (shared `useLoginWizard` with `CredentialsStep` and `CaptchaStep`), email and password only. There is no token paste flow.
- **Not covered**: accounts linked only to Google, Apple, Steam or PSN, without a Kuro password.
- **The game stays open**: a login from the site and the renewals of the auto token did not close the running game client, and Kuro sent no email (2026-11-28).

### 2.4 Profile sync (`Service/KurogamesProfileSyncService`)

`syncProfiles(account)` reads the launcher role list (`queryPlayerInfo`, one role per server region) and creates or updates one `KurogamesGameProfile` per role, matched by game UID.

- **Never deleted**: pulls and settings hang off the profiles, so a role the launcher stops listing keeps its profile.
- **Icon**: the role list carries `headPhoto`, an id with no image behind it, so the profile card shows the game's icon instead, `WutheringWavesService::GAME_ICON`. It is the official site's favicon, linked like Endfield's and Silver Palace's and never copied into the project, at the address without the version folder the page links (`static4.0/favicon.ico`, the same file), so that it outlives a site update. It is a 36×36 icon file: browsers show it, at a small size. The sync stores it, so a profile synced before it existed gets it at its next sync.
- **Region**: `region` keeps the raw key of the response (`queryRole` expects it back). When the key is not a known region, the server region is derived from the first digit of the UID and a warning is logged; `server_id`, `region_name`, `parsed_region` and `parsed_timezone` follow the resolved region. A profile whose region stays unknown gets `parsed_timezone = UTC` and is left out of the regional tasks.
- **Triggers**: after each login, `POST /accounts/{account}/sync` (a refused session flags the account and answers `409`, an outage `502` and changes nothing) and `php bin/console kurogames:fetch-game-profiles [<accountId>]` (shared flow: [`AbstractFetchGameProfilesCommand`](../GamesBundle/README.md#1-backend)).

---

## 3. Reminders and notifications

### 3.1 Role data (`Model/Game/NotesTrait`, `Model/Notes/WutheringWavesNotes`)

The notes of `WutheringWavesService` are the `Base` block of the launcher `queryRole`:

| Field | Meaning | Used by |
| :--- | :--- | :--- |
| `Energy` / `MaxEnergy` | Waveplates (240) | Stamina |
| `EnergyRecoverTime` | Epoch **milliseconds** (UTC) at which the Waveplates will be full, `0` when they are: an instant, given to `GameNotesStamina::getFullAt()` as it is (one Waveplate every 6 minutes) | Stamina |
| `StoreEnergy` / `MaxStoreEnergy`, `StoreEnergyRecoverTime` | Waveplate Crystals (480): kept on the notes, not shown (the shared stamina view has no second pool) | — |
| `Liveness` / `LivenessMaxCount`, `LivenessUnlock` | Daily activity (100) | Dailies ("Daily Activity") |
| `WeeklyInstCount` | Weekly boss challenges **left** (3 with none done), not the ones done | Weeklies ("Weekly Challenges") |

- **Read**: `KurogamesSessionService::getOauthCode()` then `KurogamesSdkClient::queryRole()`, per profile (`game_uid`, `region`). Never inside an open database transaction (§ 2.2).
- **Cache**: `kurogames.notes.cache`, 5 minutes per profile (`CachedNotesTrait`): the three data getters and the status sections share one read. Errors and payloads without `Base` are never cached; `getNotes($account, fresh: true)` replaces the entry.
- **A snapshot, not the live state**: the payload is the last save of the game server. While the player is in game it can be a few minutes behind (spent Waveplates, completed dailies); once the game is closed it is exact. `Energy` is current at any time, because the server computes its regeneration. The dailies and weeklies reminders say "Data from the last save of the game server".
- **Unknown values are never reminded**: a missing `Liveness` or `WeeklyInstCount` gives no metric (so nothing to remind), a missing `Energy` never reaches a threshold.
- **Weeklies semantics**: the metric carries the challenges left as its current value, with `GameNotesMetricCheckType::CURRENT_EQUALS_ZERO`: it is done when none is left. The maximum (`WutheringWavesService::WEEKLY_CHALLENGES_MAX = 3`) is **unverified** and only used for display.
- **Not available** for global accounts: endgame progress, weekly activity points, check-in. The battle pass is in the payload and deliberately unused.

### 3.2 Reminders

One batch handler per task (`MessageHandler/Batch`) picks the active profiles with the setting on and dispatches one message per profile (`MessageHandler/Profile`), as in GryphlineBundle.

| Task | When | Profile setting | Notifies when |
| :--- | :--- | :--- | :--- |
| `stamina` | every 30 minutes | `stamina_check`, `stamina_threshold` | Waveplates at or above the threshold; threshold off (`-1`) = only when full. One notification until the Waveplates go down (`ReminderGate`, see the [GamesBundle design notes](../GamesBundle/README.md#4-design-notes)) |
| `dailies_reminder` | 21:00 server time, per region | `dailies_check` | `Liveness < LivenessMaxCount` (daily reset at 04:00 server time) |
| `weeklies_reminder` | Sunday 12:00 server time, per region | `weeklies_check` | `WeeklyInstCount > 0` (weekly reset on Monday 04:00 server time) |

- **Regions**: a regional task is one batch message per key of `kurogames.timezones`, whose cron runs in that timezone (`AbstractTaskScheduleProvider`). The message carries the region key itself (`America`, `Europe`…), which is what `parsed_timezone` of the profile stores: a profile of an unknown region has `UTC` there and is left out.
- **Errors** (`AbstractProfileTaskMessageHandler`): a refused session (`KurogamesAuthException`) ends the message **without a Messenger retry**. The account is flagged, so a retry would fail the same way (without even reaching Kuro once its access token has expired, § 2.2) and § 3.4 tells the user at its next run. Any other error, outages included, is logged and thrown again, so Messenger retries it (10 s, 20 s, 40 s): a daily or weekly reminder lost to a timeout would not come back before the reset.
- **Embeds** are built by the shared `StaminaPresenter`, `DailiesPresenter` and `WeekliesPresenter` (see the [GamesBundle design notes](../GamesBundle/README.md#4-design-notes)).

### 3.3 Redeem codes (`RedeemCodeNotifier` of the GamesBundle)

Global accounts have no web redemption: new codes are **notified**, never redeemed (like Honkai Impact 3rd in HoyoverseBundle). Source: `GET https://api.ennead.cc/codes/wuwa` (`games.redeemable_codes.client`) → `[{"code": "...", "rewards": ["Astrite x50", ...]}]`, the active codes only.

- **Task** `code_redeem`, every 15 minutes: `CodeRedeemBatchHandler` reads the codes once, when a profile needs them, then notifies the active profiles with `code_redeem` on (default on) directly, without per-profile messages. `kurogames:task code_redeem --profile-id` runs `CodeRedeemProfileHandler`, which reads the codes and applies the same rules to one profile.
- **Once per code and per profile**: `manual_notified_{profile}_{code}` in `kurogames.code_notifications.cache`, which never expires (some codes stay active for years). The key is saved right after the notification is sent, so a failed send is tried again by the next run. A profile that no notification can reach (no platform left on, or no account linked) is skipped, and gets the active codes once it can be reached.
- **One notification per run** (`ManualCodeNotifier` of the [GamesBundle](../GamesBundle/README.md#4-design-notes), shared with the manual-only games of HoYoverse): the profiles that miss the same codes share a single message, which mentions their users and holds nothing about a player (one field per code with its rewards, 20 codes per message at most), with where to redeem them: *Settings → Other Settings → Redemption Code*, from Union Level 2.
- **First run**: nothing is silently marked as seen. The first message holds the codes active at that time; the same holds for a profile added later or one that turns the setting on.
- **Errors**: an unreachable source or an answer that is not a list remembers nothing; the batch throws nothing and the next run tries again (the per-profile message is retried by Messenger).
- **Durability caveat**: the "already notified" keys live in a cache pool, not in the database. The pool sits under `var/share/` and is kept across `cache:clear` and deploys, but clearing it (`cache:pool:clear kurogames.code_notifications.cache`, a wiped `var/share/`, a server move) makes the next run notify every active code to every profile again, and forgets the markers of § 3.4.

### 3.4 Token refresh (`MessageHandler/Batch/TokenRefreshBatchHandler`)

Task `token_refresh`, daily at 10:00: by day, because its notifications ring a phone. Access tokens last 72 hours and reads renew them on demand (§ 2.2); this task keeps the accounts nobody reads alive, and is the one place that tells the user about a lost session.

- **Renewal**: every account whose access token expires within 24 hours (or has none) goes through `KurogamesSessionService::refresh()`: each account is renewed about every two days, so its rotating auto token never goes unused (how long an unused one lasts is unknown). An account with `token_refresh_failed` is skipped: its auto token is dead, and asking every day would only send Kuro a refused token until the user logs in. Its notification below is still handled.
- **Notifications on state transitions only**: "Kuro Games Session Expired" (log in again) the first time an account is found with `token_refresh_failed`, "Kuro Games Session Restored" once the flag is gone. The flag belongs to the session service, which also sets it during a reminder and clears it on a new login, so the transition is read from a marker, `token_failure_notified_{account}` (same never-expiring pool as § 3.3), not from this run alone. The handler never changes the flag. The marker is saved only once the notification is sent: a failed send is tried again by the next run.
- **Outages** (`KurogamesUnavailableException`) and unexpected errors change nothing and notify nothing. Nothing is thrown: one account never stops the others.

### 3.5 Status layer and `kurogames:task`

- `Status/KurogamesProfileProvider`: slug `ww` (aliases `wuwa`, `wuthering-waves`); sections `stamina`, `dailies`, `weeklies` (`/status`, `/stamina`, `/dailies`, `/weeklies` and the status drawer); account health from `token_refresh_failed`. Building a context makes no API call.
- `Status/KurogamesProfileSettings`: `code_redeem`, `stamina`, `dailies`, `weeklies`, `pulls_reminder`, the keys of the same features on the other providers. The profile normalizer derives its conditional settings from it.
- `php bin/console kurogames:task [<task>] [--profile-id=…] [--region=…] [--sync] [--list]`: `stamina`, `dailies_reminder`, `weeklies_reminder` and `code_redeem` also run for given profiles; `token_refresh` (per account), `catalog_update`, `timeline_update` and `pulls_reminder` only as a batch (shared flow: [`AbstractTaskCommand`](../GamesBundle/README.md#1-backend)).
- Settings UI: `ProfileSettingsSections` (the shared sections: code notification, Waveplates reminder and threshold `-1`–`240`, dailies and weeklies reminders), inside the shared settings drawer.

---

## 4. Pull tracker

The game keeps about six months of convene history and exposes it only through the history page it opens in its own web view. There is no server-side sync: the user brings the link of that page (PC only) or a backup file, and both feed the same merge (`Service/Pull/ConveneRecordMerger`).

### 4.1 Convene history URL (`Model/ConveneUrl`)

The game writes the URL of its history page in its log:

```
https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=…&player_id=…&lang=en&gacha_id=…&gacha_type=…&svr_area=global&record_id=…&resources_id=…&platform=PC
```

`ConveneUrl::fromString()`:

- accepts only `https`, the hosts `aki-gm-resources(-oversea).aki-game.(net|com)` (no user, password or port) and the page `/aki/gacha/index.html#/record`;
- tolerates surrounding whitespace, quotes and a trailing comma;
- requires `player_id` (digits), `svr_id`, `record_id` and `resources_id`, and checks the format of the optional `lang`, `svr_area`, `gacha_id` and `gacha_type`;
- never quotes the input in its error messages.

The record id is the only credential of the convene record API: `__toString()` and `__debugInfo()` mask it and it must never be logged.

| Fact (verified on a live account) | Consequence |
| :--- | :--- |
| A new `record_id` at each opening of the history, valid for every banner type for **about one hour** | The import starts right after the paste; an expired link (`code -1`) stops the import with "open the Convene History in game again and copy the new link" |
| Records appear with a delay of **about 30 minutes** | The import drawer says that the convenes of the last 30 minutes may be missing: import again later |
| No pagination, no record id; one call returns the whole history of a type, newest first, in a stable order | Identity by position in the second (§ 4.2) |
| The `cardPoolType` text of a record is localized and sometimes wrong | The requested type is used, never the one of the record |
| `time` is the wall clock of the server of the profile | Stored as returned; converted with `getServerTimezone()` only when an instant is needed |
| With an empty `cardPoolId` the API returns very few records | `resources_id` of the URL is sent as `cardPoolId` |

### 4.2 Records, identity and merge rules (`Entity/KurogamesPull`, `Service/Pull/ConveneRecordMerger`)

The records of a 10-pull share their time. The identity of a row is `(profile, card_pool_type, pulled_at, group_position)` (unique constraint `IDX_kurogames_pull_identity`), position 0 being the most recent record of its second, in the order of the API answer. `pulled_at` is the server time, stored as returned (`WallClockDateTimeImmutableType`). `source` is `game`, `wuwatracker` or `manual`; `resource_type` is `resonator`, `weapon` or `unknown`.

The merge handles one banner type at a time, whatever the source, and is **insert-only**:

| Case | Outcome |
| :--- | :--- |
| Identity not stored yet | Inserted (batches of 250). Name, rarity and type come from the catalog when it knows the item, else from the record |
| Identity stored with the same `resource_id` | Skipped |
| Identity stored with another `resource_id` | **Conflict**: the banner is aborted before anything is written (`The record at … is item X in the imported history but item Y in the stored one`) |
| The incoming records repeat an identity, or hold a record of another type | The banner is aborted |
| **Window edge**: the oldest second of the incoming records holds fewer records than the ones stored for it | That second is left out and counted as skipped, never a conflict: a 10-pull cut by the six-month window comes back shorter and its positions cannot be trusted. Only the oldest second gets this treatment |
| The incoming history starts after the newest stored record | Warning "Possible gap in the … history": the pulls in between may be lost for good |

- A record of an unexpected shape (time, `resourceId`, `qualityLevel`) aborts its banner: skipping it would shift the positions of its second.
- Manual and filler rows of the missing pulls feature use **negative positions**, so records (always ≥ 0) never meet them on their identity.
- After the inserts the banner is realigned (§ 4.7).
- Every pull write holds the lock `kurogames_profile_pulls_{profileId}`, acquired without waiting: URL import 120 s (refreshed at each batch), backup import 300 s, manual operations 60 s.

### 4.3 Import from the history URL

`POST .../pulls/import-url` with `{url}` (`ImportConveneUrlRequest`):

1. The URL is parsed (`422` with the reason, at most 2048 characters) and compared with the profile: another `player_id` (`This link belongs to another player`) or another `svr_id` is a `422`.
2. A pull operation already running for the profile is a `409`, unless it is dead (see "Dead operations" below).
3. An operation of kind `powershell_import` is opened with the 13 banner types, the URL is saved next to it and the first `ImportConveneRecordsMessage` is queued on `kurogames_pulls` (`202` with the `operation`). When the queue refuses the message the operation is closed and the answer is a `503` with a message for the user.

**Where the URL lives**: in the cache of the operation tracker (`kurogames.pull_import_status.cache`), under a key of its own (`pull_op_url_{operation}`, one hour like the operation), never inside the operation, which is published on Mercure and returned by the API. The messages only carry the operation id, the profile id, the banner type and their retry counters. The URL is deleted when the operation ends: last type, expired link, any failure that closes it, or the dead-operation check.

`ImportConveneRecordsHandler` imports one banner type, then queues the next one: the thirteen types form a **chain**, so an expired link stops it at once. The requests are 2 seconds apart on average, for all the imports together ([`PagePaceMiddleware`](../GamesBundle/README.md#4-design-notes)).

| Event | Effect |
| :--- | :--- |
| Type imported (`ConveneUrlImportService::importType()`: one request, normalization, merge under the profile lock) | Banner completed with its new records; next type queued |
| Profile lock held by another operation | Same message queued again after 2 s, up to 30 times; then the banner fails and the chain goes on |
| `code -1` (`KurogamesRecordExpiredException`) on the first type, or before any type succeeded | The whole operation fails with the "link has expired" message; the chain stops |
| `code -1` after a type of the same operation succeeded | The API uses `-1` for passing failures too, and the link worked moments ago: the same type is queued once more after 8 s. A second `-1` fails the operation as expired |
| Conflict, unexpected format, outage or any other error of the import | That banner fails with its message; the chain goes on |
| Banner already completed (message delivered twice) | Nothing is requested, but the next type is still queued: a duplicate can never end the chain |
| Operation gone or closed | Nothing is requested, nothing is queued |
| URL no longer in the cache | The operation fails with the "link has expired" message |
| Anything unexpected outside the import (cache, database, queue) | The operation is closed with a generic message; only the class of the exception is logged |

The handler **never throws**, whatever fails: its whole body runs in a `try`/`catch (\Throwable)`, so no message of an import is retried by the transport nor parked in the failure transport. Logs carry the profile id, the banner name and the counts, never the URL nor an exception message from outside the bundle.

**Dead operations**: an import without an update for more than 5 minutes is closed, so that a new one can start (`PullOperationTracker::getActiveOperationForProfile()`, rule of every provider: see [GamesBundle](../GamesBundle/README.md#4-design-notes)). Here it also counts for the import from the URL, and the URL is dropped with its operation. A message of the closed operation consumed later does nothing. With no worker running, a queued import is therefore closed by the next attempt after 5 minutes.

### 4.4 PowerShell script (`resources/scripts/extract_convene_url.ps1`)

**PC only**: the link is found in the log of the Windows client. `GET /api/kurogames/pulls/script/powershell` (`PublicPowershellScriptController`) serves the script as `text/plain` with `nosniff`. The route is **public on purpose** (no role): it is downloaded from a terminal, without the session of the site, and the script is static, reads the log locally and sends nothing anywhere.

The import drawer (`ConveneUrlImportDrawer`, entry "Import via PowerShell" of the pulls Import menu) shows the one-liner, which enables TLS 1.2 and runs the script with `Invoke-Expression (New-Object Net.WebClient).DownloadString("<script url>")`; `irm <script url> | iex` works too.

- **Game folder**, first step that gives a folder holding a log (several installs: the most recently written log wins):
  1. `MuiCache` registry key (programs the user has started);
  2. Windows firewall rules of the game executable;
  3. uninstall entries (64-bit, 32-bit, per user);
  4. usual folders on every fixed drive (standalone launcher, Epic Games, Steam);
  5. otherwise the script asks for the path. Saved to a file, it also takes `-GamePath "<folder>"`.
- **Logs**: `Client\Saved\Logs\Client.log` first. The web view log `…\KRSDKWebView\debug.log` is only a fallback, read when `Client.log` holds no link **and** `debug.log` is the newer file (on many installs it stopped being written long ago and still holds an expired link).
- **Paths** are joined as text (`[System.IO.Path]::Combine`), not with `Join-Path`, which fails on a missing drive: a `-GamePath` or a typed folder on a drive that does not exist gets its own message.
- **`Client.log` is obfuscated**: each byte is XORed with `0xA5` when its value is odd and with `0xEF` when it is even. The file is decoded (in C#, about 11 MB) only when the decoded first bytes are the UTF-8 BOM; it is opened with shared access, since the game keeps it open.
- **Result**: the **last** link of the file, printed with the record id masked and copied to the clipboard (`-NoClipboard` writes it to the output instead). The age of the link is read from the time of its log line: at 60 minutes or more the script warns that it has probably expired.
- Written for Windows PowerShell 5.1 (C# 5, ASCII only); everything runs in a child scope, so nothing leaks into the session of the user. Its URL pattern is the one `ConveneUrl` accepts (`PublicPowershellScriptControllerTest`).
- **Written from scratch**: the import script of wuwatracker.com is under GPL-3.0, so do not copy code from it.

### 4.5 Backup import (`Service/Pull/Importer/WuwatrackerExportImporter`)

The only way to keep the pulls older than six months. Importers implement `Model/Pull/PullBackupImporterInterface` (tagged `kurogames.pull_backup_importer` by `_instanceof`, listed by `PullBackupImporterManager` and by `available_backup_importers` of the overview); the only one today is **wuwatracker.com** (key `wuwatracker`, Settings > Data > "Export Pull History", `.json`, format version `0.0.x`).

| Export field | Stored as |
| :--- | :--- |
| `playerId` | Must be the UID of the profile (`400` at upload) |
| `cardPoolType` | `card_pool_type`; a type outside 1–13 refuses the file |
| `time` (UTC, ISO-8601 with offset) | Server wall clock: that instant in the fixed-offset timezone of the profile's region (its region, else its server id, else the first digit of its UID; unknown: refused) |
| `group` (N for the most recent record of a second, down to 1) | `group_position` = records of the second − `group`, 0 being the most recent as in the API; an inconsistent numbering refuses the file |
| `resourceId`, `qualityLevel`, `name` | `resource_id`, `rarity`, `name` |
| *(no resource type)* | Guessed from the id (eight digits: weapon, up to four: resonator); the catalog overrides it when it knows the item |

- `POST .../pulls/import-backup` (multipart `importer`, `file`): at most 25 MB, extension and structure checked before anything is queued (`400`, the file is decoded once for the checks and the initial progress), `409` when a live operation is running (a dead one is closed, § 4.3), `503` when the message cannot be queued. The file is saved under `var/tmp/kurogames_pull_imports/` with a server-generated name and deleted by the handler.
- `ImportPullsBackupHandler` (on `kurogames_pulls`) runs `PullBackupImportService::import()`: one banner type after the other with the merge rules of § 4.2. A conflict fails **its banner only**; the import fails when every banner failed. A database error fails the remaining banners. Under lock contention the message is queued again every 3 s, up to 20 times. A message whose operation is closed imports nothing, and the user only reads the errors written for them (rules of every provider, see [GamesBundle](../GamesBundle/README.md#4-design-notes)).
- There is no dry run and no CLI command for backup imports.
- Verified on a real export against the API: same records, same order, same positions.

### 4.6 Banners, pity rules and statistics (`Service/Pull/WwConveneBanners`, `KurogamesPullStatsCalculator`)

One banner group per card pool type: the pity is shared within a type (concurrent featured banners included), so the type is the banner key of the shared pulls pages.

| Type | Banner | 5★ max pity | 5★ item |
| :---: | :--- | :---: | :--- |
| 1 | Featured Resonator Convene | 80 | resonator |
| 2 | Featured Weapon Convene | 80 | weapon |
| 3 | Standard Resonator Convene | 80 | resonator |
| 4 | Standard Weapon Convene | 80 | weapon |
| 5 | Beginner Convene | 50 | resonator |
| 6, 7 | Beginner's Choice Convene, Beginner's Choice Convene (Giveback) | 80 | resonator |
| 8, 9 | New Journey Resonator / Weapon Convene | 80 | resonator / weapon |
| 10, 11 | Collab Resonator / Weapon Convene | 80 | resonator / weapon |
| 12, 13 | Memory Journey Resonator / Weapon Convene | 80 | resonator / weapon |

- **Soft pity** (`S_SOFT_PITY`): the 5★ chance rises from the 66th convene on every type with the limit of 80 (reported by players). The [official rates](https://mc.kurogames.com/main/news/detail/4954) give 0.8% per convene and 1.8% overall, not the first raised convene; 66 fits them with a rise of 2.5% at every convene, as on the standard banners of Silver Palace (1.81%). Beginner Convene has none: its official 2.4% overall is the one of a flat 0.8% with the limit of 50.
- A 4★ or above is guaranteed within 10 convenes on every type. The names of the types 8–13 are not verified against the game.
- The overview always lists the types 1–4 (`MAIN_TYPES`); the others only once they hold pulls.
- **Counting**: every row is one convene. A 5★ resets the 5★ pity **and the 4★ pity** (`RarityConfig::sResetsAPity`): on a real history of 1,164 convenes no 4★ comes later than 10 convenes after the last 4★ or 5★. A 4★ resets the 4★ pity only.
- **Filler rows** (unknown pulls, § 4.7) count for the 5★ pity, the pull numbers and the monthly totals, are never 3★ (`unknown_count`), carry no pity and restart the 4★ pity.
- **Rate-up (`is_up`)**: the stored flag first (no source of this bundle sets it today, so in practice it is always computed); else, for a 5★ or a 4★, `WwCatalog::isRateUpIn()` with the timezone of the profile's server (§ 4.8). `null` means unknown or not applicable, never a lost 50/50. Without a known server timezone the catalog is left out.
- **Outcome (`outcome`)**: win, loss or guarantee of a 5★ (GamesBundle § 2), on the Featured Resonator banner (1) only. The Featured Weapon banner always gives the featured 5★.
- **Time conversion**: stored times are the wall clock of the server; the instant the catalog needs is built from those digits in the server timezone (`toUtc()`), found by `WwConveneBanners::findServerTimezone()` (region, else server id, else UID).
- **Banner phases (`pools`)**: only the featured types (1 and 2), and only when at least one pull falls in a catalog phase. A pull belongs to the phase active at its time that started last (phases overlap; on equal starts the later one in the catalog). Each entry has `pool_id`, `pool_name` (`version · title · featured 5★ names`), `total_pulls`, `s_count`, first and last pull, `start_at` / `end_at` in server time and `featured` (the 5★ rate-ups, with icons). The pity is shared by the type, so the per-pool pities are `null`. Pulls outside every phase share one entry named after the banner, without limits.
- The JSON shape (`summary`, `items`, `s_pulls`, `monthly`) is the one of the other providers' calculators, so the shared pulls pages work unchanged; `filterAndPaginate()` lists newest first, by rarity (`0` = unknown pulls) and name.

### 4.7 Missing pulls (manual S and declared pity)

The API window covers six months, so the oldest 5★ are missing and the first recorded one has a low pity. Following the shared design and rules ([GamesBundle § 4.1](../GamesBundle/README.md#41-missing-pulls-manual-s-and-declared-pity)), `Service/Pull/ManualPullService` lets the user declare the real pity of a 5★ or add an older one.

- **Rows**: `kurogames_pull.origin` (`recorded` / `manual` / `filler`), `declared_pity`, `is_up` (nullable); `resource_id` is nullable. Manual and filler rows have `source = manual` and take a **negative `group_position`**, one less than the lowest position used at their second, so the import identity never meets them. A filler has `name = Unknown`, `rarity = 0` and no item.
- **Realign**: the shared `PullGapPlanner` merges a manual 5★ into the recorded one imported later (which inherits its `is_up` when it has none) and creates, moves or deletes the fillers. It runs after each manual operation and at the end of each banner merge (URL and backup imports), always inside the profile lock. Every filler created or moved takes a fresh negative slot, so no statement of the flush can hit the unique identity.
- **Dates** are the wall clock of the profile's server: "now" for the "not in the future" rule is the current time of that server.
- **Suggestions** (`GET .../pulls/manual/suggestions?banner=`): the 5★ of the catalog of the type the banner implies (resonators or weapons), by name; empty until the catalog is built. Free text is accepted: the item then takes the type of the banner, and keeps a numeric id so its icon can still be resolved. An item the catalog knows as less than 5★ is refused.
- **Errors**: `422` with a `code` on a rule violation, `409` (`profile_locked`) while an import holds the lock, `400` when deleting a row that is not manual or declaring the pity of a row that is not a 5★.

### 4.8 Catalog, icons and banners (`Service/Catalog/*`, `Service/PullIcon/WwNanokaIconResolver`)

`WwCatalog` is the read side of one cache item (`ww_catalog_v1` in `kurogames.ww_catalog.cache`, no expiry): items by game id (the `resourceId` of the convene records) and the phases of the featured banners. It is **never built on demand**: while it is missing every lookup answers "unknown" (no icons, no rate-up, no phases, records keep the name the API gave). It is rebuilt by `php bin/console kurogames:ww-catalog:update` and by the daily `catalog_update` task (`WwCatalogUpdater`). No backfill is needed: icons, rate-up flags and phases are read when the pulls are.

**Items (nanoka, `games.nanoka.client` on `static.nanoka.cc`)**

- `manifest.json` names the `live` and `latest` data versions; `ww/{version}/character.json` and `weapon.json` of the live version are read first, then the latest ones for the ids the live one lacks (upcoming items).
- Each entry gives the English name (`en`), the rarity (`rank`) and the game path of its icon.
- **URL rule**: nanoka serves a game asset `/Game/Aki/UI/{path}.{object}` as `assets/ww/{path}.webp`; the catalog stores `{path}` and the resolver builds `https://static.nanoka.cc/assets/ww/{path}.webp`.
- **Resonator icon**: the lists carry the square head icon; the round one is the same file name in the `IconRoleHeadCircle256` set.
- **Splash art**: the `portrait` of the original skin (lowest `sort_index`, then lowest skin id), found only in the detail file `ww/{version}/en/character/{id}.json`: one more request per resonator. A splash art that cannot be read keeps the one of the previous catalog, if any.
- **Weapons** have no larger artwork than their icon and preview it.

**Banners (irminsul.gg, shared `IrminsulClient`, game `wuwa`)**

- `banner-characters.json` and `banner-weapons.json`, normalized by `IrminsulPhaseNormalizer` with `IrminsulTimeRules::wuthering()`: a time without zone is the local time of the player's server, the non-first phases of a version start at 10:00:00 server time and the first one ends at 09:59:59 on that date; version-long entries carry zoned starts and are left alone.
- `rateUps` name the 5★ and 4★ of every banner running in the phase by their exact irminsul name. They are resolved to ids with irminsul's own `characters.json` and `weapons.json`, whose ids are the game ids (nanoka sometimes writes a name differently). An unknown or ambiguous name is logged once and skipped.
- A phase limit is stored as `{at, offset}`: the first phase of a version starts at a zoned instant (the update is simultaneous worldwide), every other limit is a **server-local** time, so a different instant on each server (13 hours between America and Asia).

**Rate-up rule** (`WwCatalog::isRateUpIn(cardPoolType, resourceId, rarity, pulledAt, serverZone)`): only the Featured Resonator (1) and Featured Weapon (2) types have phases and only 5★ and 4★ have rate-ups. Anything else is `null`, as are an item missing from the catalog and a time no phase covers. Otherwise, with the phases active at the pull time:

| Item | Answer |
| :--- | :---: |
| Among the rate-ups of an active phase | `true` |
| Of the other type (a weapon on the resonator banner, a resonator on the weapon banner) | `false` |
| Not featured now, but a rate-up of a phase running within **12 hours** of the pull (`EDGE_TOLERANCE_SECONDS`) | `null` |
| Any other item | `false` |

The 12-hour rule narrows the "miss" answer: the limits come from a fan site and the game closes for maintenance around version changes, so near a limit the phase is not certain. `isRateUp()` and `getPhases()` exist for callers that do not know the server (the first answers only when every configured server agrees, the second reads the server-local limits as UTC+1); the stats calculator uses the zone-aware `isRateUpIn()` and `getPhasesIn()`.

**Incomplete phases**: a rate-up name of irminsul.gg that matches no single item is left out of `up` and its phase is stored with `incomplete: true`. In such a phase `isRateUpIn()` still answers `true` for the items of the list and `false` for an item of the other type, but `null` (unknown, never a lost 50/50) for any other item: the missing rate-up may be that very item. Catalogs stored before the flag existed read as complete until their next rebuild.

**Update safety** (`WwCatalogUpdater`): an unreadable manifest, item list or irminsul file, or a list without usable entries abort the update and keep the previous catalog. So does a rebuild with more than 2 phases fewer than the stored catalog in one list (`MAX_PHASE_DECREASE`; a truncated but valid file); a decrease of 1 or 2 phases (the source merged or removed an entry) is accepted with a warning in the log. `php bin/console kurogames:ww-catalog:update --force` accepts any decrease, once the source has been checked; the scheduled task never forces. The command exits with a failure; the scheduled task throws, so Messenger retries it.

**Icons** (`WwNanokaIconResolver`, priority `100` for `WutheringWavesService`): `icon_url` from the catalog `icon` path, `preview_url` from its `preview` path, through the shared pipeline of [`PULL_ITEM_ICONS.md`](../../docs/PULL_ITEM_ICONS.md). Items are matched by game id only and the resolver never calls the network: an item the catalog does not know has no image (the pages fall back to initials).

### 4.9 Pull card and live progress

- **Share card**: `GET .../pulls/card?banner=&all=&player=` returns the PNG of one banner or, without `banner`, of every banner with pulls (`KurogamesPullCardBuilder`, provider key `kurogames`, shared `PullCardRenderer` and `PullCardLimiter`). A single banner shows its 31 newest 5★, the whole profile 15 per banner, `all` every 5★; `player` adds the nickname and the UID. An unknown banner is a `400`. The same builder serves the `/pulls` chat command (see [GamesBundle § 1](../GamesBundle/README.md#1-backend)).
- **Progress**: `Service/Pull/PullOperationTracker` (extends `AbstractPullOperationTracker`) keeps the operation in `kurogames.pull_import_status.cache` (1 hour) and publishes private Mercure updates on the topic of the owner of the profile, `https://games.<domain>/kurogames/users/{userId}/pulls/progress`, also when nobody started the operation. `Service/Pull/PullTopicProvider` puts that topic in the site's one Mercure cookie for the users with `ROLE_USER_KUROGAMES` (see the [CoreBundle Mercure guide](../CoreBundle/src/Service/Mercure/README.md)). `GET .../pulls/overview` sets the cookie and returns `mercure_topic` (the user's topic, null when the cookie does not include it: the page polls; the page keeps the updates of its profile), `available_backup_importers` and `active_operation`; `GET .../pulls/operations/{operationId}` is the polling fallback.

---

## 5. Configuration

| What | Value |
| :--- | :--- |
| Roles | `ROLE_ADMIN_KUROGAMES → ROLE_USER_KUROGAMES → ROLE_USER_GAMES` (migration `Version20261128181400`), grouped under `GamesBundle` like the other game providers' roles |
| Tables | `kurogames_account`, `kurogames_game_profile`, `kurogames_pull` (migration `Version20261128181346`; `Version20261128193128` makes `(user_id, account_uid)` unique on `kurogames_account`) |
| Routes | `config/routing.yaml`: host `%games.domain_name%`, prefix `/api/kurogames`, name prefix `kurogames_` |
| Messenger transports | `kurogames` (scheduled tasks; retries after 10 s, 20 s, 40 s), `kurogames_pulls` (URL and backup imports) |
| Schedule | `kurogames` (`Scheduler/ScheduleProvider`, times from `config/packages/games.yaml`, `token_refresh` from `config/packages/kurogames.yaml`) |
| Cache pools | `kurogames.auth_session.cache` (10 min), `kurogames.notes.cache` (5 min), `kurogames.pull_import_status.cache` (1 h), `kurogames.ww_catalog.cache` (no expiry), `kurogames.code_notifications.cache` (no expiry: notified codes and session-lost markers) |
| Locks | `kurogames_account_token_{accountId}` (token renewal and login, blocking), `kurogames_profile_pulls_{profileId}` (pull writes, non-blocking) |
| HTTP clients | inline SDK client (no logger, no retry), `kurogames.notices.client` (in-game notices), the shared `games.nanoka.client` (`static.nanoka.cc`), `games.redeemable_codes.client` (`api.ennead.cc`) and `games.irminsul.client` |
| Log channels | `kurogames` (`var/log/kurogames.log` in prod), `kurogames.ww` (`var/log/kurogames-wuthering-waves.log` in prod) |
| Provider | `kurogames: { role: ROLE_USER_KUROGAMES }` in `config/packages/games.yaml`, descriptor `assets/provider.js`, alias `@KurogamesBundle` |

Scheduled tasks (run by hand with `php bin/console kurogames:task`). Their times are the common ones of `config/packages/games.yaml`, except the one of `token_refresh`, in `config/packages/kurogames.yaml`:

| Task | Cron | Scope | What |
| :--- | :--- | :--- | :--- |
| `stamina` | `*/30 * * * *` | global | Waveplates reminder |
| `dailies_reminder` | `0 21 * * *` | per region, server time | Daily activity not complete |
| `weeklies_reminder` | `0 12 * * 0` | per region, server time | Weekly challenges left |
| `code_redeem` | `*/15 * * * *` | global | New redeem codes (notification only) |
| `token_refresh` | `0 10 * * *` | global | Renews the accounts whose access token expires within 24 hours |
| `catalog_update` | `0 6 * * *` | global | Rebuilds the catalog from nanoka and irminsul.gg |
| `timeline_update` | `30 6 * * *` | global | Reads the events of the in-game notices, and gives the banners of the catalog to the timeline ([GamesBundle § 2.2](../GamesBundle/README.md#22-timeline)) |
| `pulls_reminder` | `0 18 * * *` | global | Pulls not imported for `pulls_reminder_days` (30 by default) |

`config/packages/kurogames.yaml` also sets the timezone of each region (`kurogames.timezones`, defaults in § 1.1).

### Deployment

1. Run the migrations (`Version20261128181346`: tables; `Version20261128181400`: roles; `Version20261128193128`: unique account per user), then `bin/console cache:pool:clear core.security_hierarchy.cache` (both done by `website-deploy.sh`) and grant `ROLE_USER_KUROGAMES` to the users who need the tab.
2. Supervisor: the `games` and `games-pulls` workers read the `kurogames` and `kurogames_pulls` queues, and the `all` scheduler runs the `kurogames` schedule ([`scripts/supervisor/programs.list`](../../scripts/supervisor/programs.list)); run `sudo scripts/setup-supervisor.sh` again when their lines change (see [Configure Supervisor Services](../../docs/SERVER_SETUP_AND_DEPLOY.md#27-configure-supervisor-services)). Without a `kurogames_pulls` consumer an import stays queued, blocks new imports for 5 minutes (§ 4.3, dead operations), and a pasted link expires in the cache (in development: `bin/console messenger:consume kurogames_pulls -vv`).
3. Run `bin/console kurogames:ww-catalog:update` once to build the catalog; the daily task keeps it up to date afterwards. Until then the pulls have no icons, no rate-up flags and no banner phases.
4. Add the Kuro account from the production site. The captcha step (§ 2.3) did not come up on the first production login (same residential IP as the development machine); if it ever does, check that it works.

---

## 6. Bundle API Endpoint Summary

Paths are under `/api/kurogames` on `games.<domain>`; `{account}` and `{gameProfile}` are numeric ids.

| Method | Path | Purpose |
| :--- | :--- | :--- |
| `POST` | `/accounts/login/start` | Starts the email + password login (`201` new account, `200` existing one or captcha step) |
| `POST` | `/accounts/{account}/relogin/start` | Re-login of an existing account (`422` when the Kuro account does not match) |
| `POST` | `/accounts/login/captcha` | Sends the pending login again with the solved GeeTest v4 captcha |
| `GET` | `/accounts/login/geetest-frame` | Isolated iframe of the GeeTest v4 widget (`login_session_id`) |
| `GET` | `/accounts` | Accounts of the user |
| `POST` | `/accounts/{account}/sync` | Syncs the game profiles from the launcher role list (`409` refused session, `502` outage) |
| `DELETE` | `/accounts/{account}` | Deletes an account with its profiles and pulls |
| `GET` | `/accounts/{account}/gameProfiles` | Game profiles of an account |
| `GET` | `/accounts/{account}/gameProfiles/{gameProfile}` | One game profile |
| `PATCH` | `/accounts/{account}/gameProfiles/{gameProfile}/settings` | Updates the profile settings |
| `POST` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/import-url` | Queues the import of a pasted convene history URL (`202` / `409` / `422` / `503`) |
| `POST` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/import-backup` | Validates a backup file and queues its import (`202` / `400` / `409` / `503`) |
| `GET` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/operations/{operationId}` | Latest snapshot of a pull operation (polling fallback) |
| `GET` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/overview` | Banner summaries, monthly timeline, importers; sets the site's Mercure cookie and returns `mercure_topic` (null: poll) |
| `GET` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls` | Paginated pulls of a banner (`banner`, `rarities`, `search`, `pool`, `page`, `limit`; `rarities=0` lists the unknown pulls, `pool` keeps those of one entry of `pools`); the first banner without `banner`, 400 for an unknown one |
| `GET` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/card` | Shareable PNG of the pulls (`banner`, `all`, `player`) |
| `GET` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/manual/suggestions` | 5★ items a manual S of the banner can be (`banner`), with icons |
| `POST` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/manual` | Adds a manual S (`201 {success, pull_id}`) |
| `PATCH` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/{pull}/declared-pity` | Declares (or clears, with `null`) the real pity of an S |
| `DELETE` | `/accounts/{account}/gameProfiles/{gameProfile}/pulls/{pull}` | Deletes a manual S (`400` for any other pull) |
| `GET` | `/pulls/script/powershell` | The PowerShell script, **public** (no role) |

Every route but the PowerShell script needs `ROLE_USER_KUROGAMES`; `{account}` routes are also checked by the shared `GameAccountOwnerVoter`. The status endpoint `GET /api/kurogames/gameProfiles/{id}/status` belongs to GamesBundle.

---

## 7. Design notes

| Decision | Reason |
| :--- | :--- |
| Login through the launcher SDK, with the password | It is the only way to the role list and to the role data of a global account. The calls go to Kuro's own servers, the same as the launcher: no third party sees the credentials. The password is used for the login only (encrypted for the 10 minutes of a captcha step) and never stored |
| Access token reused for 72 hours, auto token rotated only when needed | `auto.lg` invalidates the previous auto token at once, while older access tokens stay valid: reads use the access token and one rotation every three days or so is enough, instead of one per read |
| Renewal under a lock, with a re-read of the account, and a flush right after `auto.lg` | Two workers renewing together would send the same auto token: the second would be refused and flag a healthy account. A rotated token lost before being saved means a new login with the password |
| Only a refused `auto.lg` flags an account | A timeout or a maintenance says nothing about the tokens, and a refusal after a saved rotation leaves a working auto token: flagging there would ask a healthy account for its password |
| A flagged account is not sent to Kuro again | Its auto token is dead: reminders use the access token until it expires, then fail without a request; the daily refresh skips it. Only a new login clears the flag |
| A refused session is not retried by the reminders | A retry would fail the same way. The account is flagged and the token refresh task tells the user once |
| A login holds the renewal lock of its account | A renewal between `emailPwd.lg` and the write would rotate or flag the account under the login; the re-read under the lock makes the login replace the latest state |
| Daily token refresh with its own "notified" marker | The lifetime of an unused auto token is unknown, so no account is left unread for long. The flag is also set by reminders and cleared by a login, so the notification follows a marker and is sent once per transition |
| Inline SDK HTTP client without logger nor retry | Passwords, tokens and record ids travel in the request bodies; a retried `auto.lg` would rotate the token twice |
| Pulls from a pasted URL, PC only | The login cannot produce the record id: it only exists once the player opens the history in game. Android and iOS are not covered |
| The URL waits in the tracker cache, not in the messages | The record id is a credential lasting about an hour. A message can be retried or parked in the failure transport, and the operation is published: the URL is in neither, and is deleted when the operation ends |
| One message per banner type, chained | An expired link stops the import at the first type, and the API never gets two requests of one import together |
| The URL import handler never throws | Nothing of an import may be retried by the transport: a closed operation is the only outcome of an unexpected error |
| An operation silent for 5 minutes is dead | A broken chain would otherwise block the imports of the profile for the hour its cache entry lives |
| Identity `(type, time, position in the second)` | The API has no record id and no pagination; its order is stable between calls, and the same identity maps a wuwatracker export exactly |
| The requested type, not the one of the record | The `cardPoolType` of a record is a localized text and sometimes wrong |
| Insert-only merge, a conflict aborts its banner before any write | A banner is never half imported, and stored history is never rewritten by a source that disagrees |
| Oldest second left out when it comes back shorter | A 10-pull cut by the six-month window would otherwise raise a conflict on every import |
| Server time stored as returned (`wall_clock_datetime_immutable`) | No conversion to get wrong, stable whatever the PHP timezone; the instant is built only where the catalog needs it |
| Fixed-offset timezones per region (`Etc/GMT±N`) | The servers do not follow DST |
| The regional task key is the region, not the timezone | Asia, HMT and SEA share an offset: a profile is matched on its region, and each region gets its own batch |
| A 5★ resets the 4★ pity | Found in real data (1,164 convenes): the "4★ or above within 10" guarantee is satisfied by a 5★ |
| Rate-up computed at read time, with the server of the profile | The phase limits are server-local, so the same pull time is a different phase on another server; reading at display time also means a catalog fix needs no backfill |
| `null` near a phase limit | The limits come from a fan site and the game closes around version changes: a 50/50 is called lost only when no nearby phase features the item |
| Rate-up names resolved with irminsul's own item files | The banner files name the items as irminsul writes them, which differs from nanoka for some names; irminsul ids are the game ids |
| Catalog never built on demand, kept when a rebuild fails | A page never waits on two external sites, and a truncated source never replaces a good catalog |
| nanoka for images, irminsul.gg for banners | The same sources as the HoYoverse games, with no fallback source |
| Codes notified, not redeemed, with keys in a never-expiring pool | Global accounts have no web redemption, and some codes stay active for years |
| Reminders say "last save of the game server" | Role data is a snapshot: exact once the game is closed, possibly a few minutes behind during a session |
| Own schedule and transports (`kurogames`, `kurogames_pulls`) | Same layout as the other provider bundles |

### Known limitations and unverified points

- **Undocumented APIs**: the SDK constants and the signature come from the SDK configuration of the game (`SDK_VERSION 2.6.1`) and may break with any update.
- **Captcha never observed**: the code `41000`, the captcha id and the field mapping are untested (§ 2.3). Kuro never asked for it, on the development machine or on the production server, which share one residential IP; a login from another network (a datacenter in particular) is what could bring it up.
- **Regions**: only `Europe` was seen live; the other region keys, server ids and offsets come from research.
- **Accounts without a Kuro password** (Google, Apple, Steam, PSN only) are not covered.
- **Lifetime of an unused auto token**: unknown; the daily refresh is there so that it never matters.
- **Rate limits** of the launcher API are unknown: the notes cache and the 30-minute stamina task keep the reads low.
- **PC only** for the pulls; the game keeps six months, and records appear about 30 minutes late.
- **`code -1`** of the convene record API also covers generic failures of that API: on the first type, or twice in a row on a later one, they are reported as an expired link (§ 4.3).
- **Record id in the cache**: the pasted URL sits in `kurogames.pull_import_status.cache` (filesystem) until its operation ends, at most one hour: about half a minute when a worker is running.
- **Concurrent first logins**: the recovery after the unique violation (entity manager reset, row re-read) is covered with mocks only, the suite has no database.
- **Weekly challenges maximum** (3) and the **names of the banner types 8–13** are unverified.
- **Reset while the game is closed**: nobody has checked that `Liveness` and `WeeklyInstCount` go back to their start value at the reset when the player does not open the game. If they do not, that player gets no reminder.
- **Waveplate Crystals** are read but not shown.
- **Code notification keys and session-lost markers** live in a cache pool (§ 3.3).
- **nanoka and irminsul.gg** are fan sites: if one disappears, stored names and cached images keep working, and the catalog stays at its last build.
- **wuwatracker format**: only version `0.0.x` is accepted; a new format version needs a look before it is allowed.

---

## 8. Testing

Tests live in `tests/KurogamesBundle/` and never call Kuro, nanoka, irminsul.gg or ennead (`MockHttpClient`). Run them with `php bin/phpunit tests/KurogamesBundle` (the whole suite: `php bin/phpunit`).

| Test | Covers |
| :--- | :--- |
| `Service/Sdk/KurogamesSdkClientTest` | `sign()` and `scramble()` against vectors produced by the real login probe, request forms, captcha fields outside the signature, error mapping, launcher retry (5 attempts with backoff), time limit of a page on the read calls only, convene records (parameters, empty history, expired record id), secrets kept out of messages and logs |
| `Service/KurogamesSessionServiceTest` | Access token reuse, renewal order and flushes, stale auto token after waiting for the lock, refused access token renewed once, forced refresh, refusals and outages, rotation saved without `code`, no flag after a saved rotation, flagged accounts never sent to `auto.lg` |
| `Service/KurogamesAuthServiceTest`, `Doctrine/KurogamesAccountMappingTest` | New account, deduplication, re-login (device number, other Kuro account, other user), renewal lock held from the first Kuro call to the write and released on failure or captcha, concurrent first login updating the other row, unique `(user, account_uid)`, refusals as `422`, outages, failed profile sync, captcha session (encrypted password, resume, asked again, refusal, expiry) |
| `Service/KurogamesProfileSyncServiceTest` | One profile per region, the game icon, updates, profiles no longer listed kept, unknown region key, failures change nothing |
| `Controller/KurogamesAccountControllersTest`, `Controller/KurogamesAccountApiWiringTest` | Account and login actions (`201`/`200`, sync errors keeping their status), routes, request mapping and validation, credentials never serialized |
| `Model/ConveneUrlTest` | Accepted and rejected URLs, optional parameters, errors never quoting the input, masked record id |
| `Service/Pull/ConveneUrlImportServiceTest` | One request per type merged under the profile lock, held lock, lock released on an expired record id |
| `Service/Pull/ConveneRecordMergerTest` | Positions in the second, unexpected record shape, inserts and realign, catalog values, skipped identities, conflict before any write, oldest second at the window edge, gap warning |
| `MessageHandler/ImportConveneRecordsHandlerTest` | The chain, URL kept out of the messages, the operation and Mercure, expired link, `code -1` asked once more after a successful type, duplicate delivery passing the chain on, lock contention and its limit, failed banner with the chain going on, missing operation, profile or URL, nothing ever thrown |
| `MessageHandler/ImportPullsBackupHandlerTest` | Only domain messages shown to the user, message of a closed operation ignored, upload removed |
| `Service/Pull/WuwatrackerExportImporterTest` | UTC time to server wall clock per region, `group` to position, inspection, foreign or unsupported files, import of new identities only, conflict failing its banner only, held lock |
| `Service/Pull/KurogamesPullStatsCalculatorTest` | Pity limits, 5★ and 4★ pity, pity shared by a type, rate-up from the stored value then the catalog, win, loss and guarantee, server wall clock, overlapping phases, filler rows, filter and pagination |
| `Service/Pull/ManualPullServiceTest` | Suggestions, fillers at negative positions, manual S from the catalog or free text, refused items and dates, delete and declare rules, held lock |
| `Service/Pull/KurogamesPullCardBuilderTest` | Supported profiles and the thirteen banners, one section per banner with pulls, single banner, unknown banner |
| `Controller/ApiGameProfilesPullsControllerTest` | URL import (chain start, URL stored beside the operation, invalid and foreign links, second import, failed dispatch as `503`), dead operation closed after 5 minutes (URL, backup, overview), backup upload validation and cleanup, operation status, overview (the site's Mercure cookie, the user's topic, no topic when the cookie lacks it), list, manual pull actions |
| `Service/Pull/PullTopicProviderTest` | The user's topic only with `ROLE_USER_KUROGAMES`; operations published on the topic of the owner of the profile, falling back to who started them when the owner cannot be read |
| `Controller/PublicPowershellScriptControllerTest` | Script served without a role, log decoding and last link, `Client.log` read before the web view log, no `Join-Path`, script regex matching what the backend accepts |
| `Service/Catalog/WwCatalogBuilderTest` | Live then latest items, round icon and splash art, weapons, `assetPath()`, rate-up names resolved with the irminsul items, phase with an unresolved name marked incomplete, time rules, unreadable sources |
| `Service/Catalog/WwCatalogTest` | Items, phases as UTC instants, server-local limits, `isRateUpIn()` per server, `isRateUp()` needing every server to agree, unknown answer in an incomplete phase, empty or malformed catalog, memo and `reset()` |
| `Service/Catalog/WwCatalogUpdaterTest`, `Service/Catalog/WwCatalogWiringTest` | Save and counts, failed or truncated rebuild keeping the previous catalog, small decrease accepted with a warning, `--force`, command and scheduled handler, daily task, wiring of the services and of the icon resolver |
| `Service/PullIcon/WwNanokaIconResolverTest` | Round icon and splash art of a resonator, weapon previewing its icon, unknown items and missing catalog |
| `Service/WutheringWavesServiceTest` | Identity, regions, server ids, UID fallback, configured and fixed-offset timezones |
| `Service/WutheringWavesNotesTest` | Role data parsing (full, not full with `EnergyRecoverTime` in ms, daily activity, weekly challenges left), unknown values, notes cache (shared read, fresh, errors not cached) |
| `MessageHandler/KurogamesReminderHandlersTest` | Batch fan-out and regional filter, stamina / dailies / weeklies notify and skip cases, refused session without retry, outages retried |
| `MessageHandler/CodeRedeemHandlersTest` | Codes source parsing and errors, once per code and profile, one notification for the profiles that miss the same codes, first run in one notification, failed send retried by the next run, keys without expiry |
| `MessageHandler/TokenRefreshBatchHandlerTest` | Accounts renewed (24 hours, timezones), flagged accounts never renewed, failure and recovery notified once, flag set elsewhere, outages, failed notification sent by the next run |
| `KurogamesRemindersWiringTest` | Game service wired with its notes cache and session; notified codes and accounts in one pool without expiry |
| `Normalizer/KurogamesGameProfileNormalizerTest` | Pull capability flags, writable fields, hidden credentials |
| `Status/KurogamesProfileProviderTest` | Game descriptor, profiles of a user, account health, settings, context with the runtime account data |
| `Command/KurogamesTaskCommandTest`, `Command/KurogamesFetchGameProfilesCommandTest` | Per-profile messages, one batch per server region, batch-only tasks; profile sync from the CLI with a failing account |

Shared behaviour is covered in `tests/GamesBundle/`: routes on the games host (`Routing/GamesRoutingTest`), account ownership (`Security/`), encrypted columns (`Doctrine/EncryptedCredentialMappingTest`), wall-clock pull dates (`Doctrine/PullWallClockTest`), the Wuthering Waves time rules (`Service/Irminsul/IrminsulPhaseNormalizerTest`), the status layer and settings schema (`Status/`), and the pull card and chat wiring.

The frontend of this bundle has no automatic tests: after frontend changes run `npm run build` and check the Kuro Games tab in the browser (login drawer, account card, settings drawer, pulls page with the URL import drawer and live progress).
