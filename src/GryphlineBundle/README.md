# Gryphline Bundle (`GryphlineBundle`) — Feature Guide

The **`GryphlineBundle`** manages full integration with the **Gryphline / SKPort** platform for **Arknights: Endfield** (`game_id = 3`, `game_biz = endfield`).

It supports direct login with Gryphline credentials (including GeeTest v4 captcha handling) or via `ACCOUNT_TOKEN`, automatic OAuth session negotiation with `HMAC-SHA256` cryptographic signing (`SkportSignerService`), daily SKPort auto check-in, automatic redemption of the codes, Stamina (Sanity), dailies and weeklies reminders, automatic pull history synchronization (Headhunting) with real-time Mercure progress tracking, and an extensible pipeline for third-party backup imports.

---

## 1. Feature Overview (`Arknights: Endfield`)

| Feature | Status | Details |
| :--- | :---: | :--- |
| **Credentials Login (Email + Password)** | ✅ | Direct authentication on `as.gryphline.com` with GeeTest v4 support and immediate OAuth setup |
| **`ACCOUNT_TOKEN` Login** | ✅ | Manual token entry (e.g. extracted from the SKPort `ACCOUNT_TOKEN` cookie) |
| **Account Deduplication & Safe Re-login** | ✅ | Keyed by `account_uid` (`hgId`), updates existing accounts and prevents account mismatches on re-login |
| **SKPort Auto Check-In & Missed Check-In** | ✅ | Automated daily SKPort reward claim, and an afternoon missed check-in that claims a reward still unclaimed |
| **Automatic code redemption** | ✅ | New codes are redeemed once per profile, with a notification of the rewards; also on request with the chat command `/redeem` (§ 3.1) |
| **Stamina Reminder** | ✅ | Continuous monitoring (every 30 min) with customizable threshold (max cap: `360`) |
| **Dailies Reminder** | ✅ | Daily check at 21:00 (server local time) for *Daily Activation* (`100/100`) |
| **Weeklies Reminder** | ✅ | Weekly check every Sunday at 12:00 (server local time) for *Weekly Mission* |
| **Automatic Pulls Sync & Live Progress** | ✅ | 1-click and nightly import via OAuth `u8_token` (Character & Weapon Headhunting) with real-time Mercure progress |

### 1.1 Game Service Architecture: Capability Interfaces, Traits & Dynamic Normalization

Each game in the bundle (currently `ArknightsEndfieldService`, registered in the Service Locator via the `gryphline.game.id` and `gryphline.game.biz` tags) implements `App\GryphlineBundle\Model\Game\GameInterface` and declares its capabilities through **Capability Interfaces** (shared from `GamesBundle` or specific to `GryphlineBundle`).  
Both background **MessageHandlers** and `GryphlineGameProfileNormalizer` inspect implemented interfaces via `instanceof` to enable scheduled jobs and dynamically expose only supported settings to the frontend:

| Interface | Namespace | Associated Trait | Fields / Flags Exposed by Normalizer | Purpose / Enabled Feature |
| :--- | :--- | :--- | :--- | :--- |
| `GameInterface` | `GryphlineBundle` | — | — | Base contract for a Gryphline/SKPort game service (`getGameId()`, `getGameBiz()`, `getGameName()`, `getIcon()`, `getLogger()`, `getSkportUtils()`). |
| `HasCheckInInterface` | `GryphlineBundle` | `CheckInTrait` | `webCheckIn`, `webMissedCheckIn` | The game supports signed daily check-in on SKPort (`/web/v1/game/{biz}/attendance`), enabling **Auto Check-In** and **Missed Check-In**. |
| `HasCodeRedemptionInterface` | `GryphlineBundle` | — | `codeRedeem` | The site redeems the codes of the game: `redeemCode()`. It extends the interface of the same name of the GamesBundle (`getRedeemCodesPath()`, `getRedeemCodeInstructions()` for the codes left to the player). |
| `HasNotesInterface` | `GamesBundle` | `NotesTrait` | — | The game exposes the *Real-Time Card Detail* endpoint (`/api/v1/game/{biz}/card/detail`) on SKPort to read live profile data (`ArknightsEndfieldNotes`). |
| `HasStaminaInterface` | `GamesBundle` | `NotesTrait` | `staminaCheck`, `staminaThreshold` | The game exposes real-time Stamina/Sanity and full recovery timestamp, enabling **Stamina Reminder**. |
| `HasDailiesInterface` | `GamesBundle` | `NotesTrait` | `dailiesCheck` | The game exposes daily progress (*Daily Activation* `100/100`), enabling the regional **Dailies Reminder**. |
| `HasWeekliesInterface` | `GamesBundle` | `NotesTrait` | `weekliesCheck` | The game exposes weekly progress (*Weekly Mission*), enabling the regional **Weeklies Reminder**. |
| `HasAutoPullImportInterface` | `GryphlineBundle` | `GryphlinePullTrait` | `syncPulls`, `pullsReminder`, `pullsReminderDays`, `supports_pulls: true`, `supports_pull_sync: true`, `pull_label` | The game supports 100% automatic Gacha/Headhunting history import via OAuth `u8_token`, enabling the **Pulls Tracker** page, **Auto Pulls Synchronization** toggle, and **Sync Pulls** button. |

---

## 2. Authentication: Credentials Login, Token & SKPort OAuth Flow

Each Gryphline account (`GryphlineAccount`) belongs to a platform user and is uniquely identified by the indexed `account_uid` column (storing Gryphline's official `hgId`).
- **Add Account mode**: if the user logs in with a Gryphline account whose `account_uid` (`hgId`) is already linked to their user profile, the existing account's token and credentials are updated in place without creating duplicates.
- **Re-login mode**: when re-authenticating an existing account, the backend verifies that the returned `hgId` matches `account_uid` (if set), returning `422 Unprocessable Entity` on mismatch.
- Both modes go through `GryphlineAuthService::finalizeAuthenticatedAccount()`, for the credentials login and for a pasted token alike. The `hgId` is required: when the caller does not have it, it is read from the token before anything is written.
- **Session badge**: the SKPort session (`session_cred`, assumed 45-minute TTL) is renewed on demand by the operations that call `zonai.skport.com` (profile sync, check-in, notes), so an expired session is normal. The account card shows "Session Active" with the last renewal (`last_token_refreshed_at`), or "Session Expired" when `token_refresh_failed` is set. Pull sync uses the account token directly (`getEndfieldU8Token()`) but keeps the flag consistent: a token rejected by the Endfield grant sets `token_refresh_failed`, and a flagged account renews its SKPort session first (verifying token and identity, clearing the flag on success) so the pulls of another Gryphline account are never imported.
- **Outages are not failures**: no network, DNS errors, timeouts, HTTP 5xx/429 or a body that is not JSON raise `SkportUnavailableException` (`502 Gryphline could not be reached`) and leave `token_refresh_failed` untouched, in the session refresh, the pasted-token check and the pull sync. Only a refusal from Gryphline/SKPort (`status`/`code` ≠ 0, an identity mismatch) flags the account. The exception carries no previous exception, because transport errors quote the request URL, which can contain the token.
- **Token refresh**: `SkportAuthService::getOrRefreshCredentials()` never moves an account to another identity. If the token now returns a different `hgId`, `account_uid` is kept, the account is flagged `token_refresh_failed` and a `SkportAuthException` is thrown, so the user has to log in again.
- **Session notifications**: the owner is notified (`GamesNotifier`) when `token_refresh_failed` changes, as for the other providers: "Gryphline Session Expired" the first time Gryphline refuses the token, "Gryphline Session Restored" once a renewal is accepted again (after a re-login too). `SkportAuthService` sends both, whoever asked for the session: check-in, reminders, code redemption, pulls sync, status read or re-login. The flag is saved first, so a Messenger retry or the next task does not send these notifications again, and an outage never sends them. The message with the check-ins of the evening (§3) also says "session expired, log in again on the site", until the session works again. It is saved by a conditional `UPDATE` (`GryphlineAccountRepository::changeTokenRefreshFailed()`): of two workers that find the same change at the same time (stamina check and pulls sync at 01:00), only the one whose `UPDATE` changed the row notifies. A task ends quietly when Gryphline refuses the token of its account, also the first time: no retry and no failed message. The next task asks again, which is how a session that works again is found. The state is compared before and after the whole call: a pulls sync whose SKPort renewal is accepted and whose Endfield grant is refused again sends nothing.
- Account ownership on `{account}` routes is checked by the shared `GameAccountOwnerVoter` (see the [GamesBundle design notes](../GamesBundle/README.md#4-design-notes)).
- `account_token`, `session_cred` and `session_salt` are encrypted in the database when `DATABASE_ENCRYPTION_KEY` is set (see [Credentials encryption at rest](../GamesBundle/README.md#credentials-encryption-at-rest)).

### 2.1 Direct Credentials Login (Email + Password)
`GryphlineAuthService` communicates with Gryphline's Authentication Server (`https://as.gryphline.com/user/auth/v1/token_by_email_password`):
1. **Device Identification**:
   - Sends device headers `X-DeviceId` (32 hex characters), `X-DeviceName: Gryphline Integration`, `X-DeviceModel: WebsiteValdi`, `X-DeviceType: 7`, `X-OSVer: Linux`.
2. **GeeTest v4 Captcha Handling (`status: 1`)**:
   - If Gryphline requires security verification (e.g. IP reputation or failed attempts), it returns `status: 1` with `data.captcha.geetestId`, `riskType`, and a server `challenge` token.
   - The backend encrypts the password in `AuthSessionStore` (`AES-256-GCM`, 10-minute TTL) and renders the **GeeTest v4** widget on the frontend via the shared `GeetestCaptchaFrame` component.
   - Once solved, `submitCaptcha()` merges the 5 GeeTest v4 parameters (`captcha_id`, `lot_number`, `pass_token`, `gen_time`, `captcha_output`) with the server `challenge` and completes login.
3. **Immediate Finalization**:
   - Once `accountToken` and `hgId` are obtained (`status: 0`), `finalizeAuthenticatedAccount()` immediately runs the SKPort OAuth flow to validate the token and sync game profiles (`GryphlineGameProfile`).

### 2.2 Manual Token Login ("Paste Token")
From the **Paste Token** tab in the Add/Re-login drawer, users can manually paste the `ACCOUNT_TOKEN` value extracted from browser cookies on `skport.com` (`POST /accounts {account_token, account_id?}`).
- The token is identified first with `SkportAuthService::fetchAccountInfo()` (OAuth step 1): an invalid or expired token is rejected (`422`) before anything is saved, and a token without `hgId` is refused.
- The account is then finalized like a credentials login: deduplicated by `hgId` (`200` when it updates an existing account, `201` when it creates one), and a re-login (`account_id`) with a token of another Gryphline account returns `422 ... does not match existing Account ...`.

**Game profiles from the CLI**: `php bin/console gryphline:fetch-game-profiles [<accountId>]` syncs them again from the SKPort bindings, for one account or, without an id, for every account (shared flow: [`AbstractFetchGameProfilesCommand`](../GamesBundle/README.md#1-backend)).

### 2.3 3-Step OAuth Flow & `SkportSignerService` Cryptographic Signing
To interact with `zonai.skport.com` APIs, the long-lived `accountToken` is exchanged by `SkportAuthService::performOAuthFlow()` in 3 steps:
1. **User Info Verification** (`fetchAccountInfo()`): `GET https://as.gryphline.com/user/info/v1/basic?token=...` → returns `hgId` and `nickname` (`SkportAccountInfo`). `getOrRefreshCredentials()` stores the `hgId` in an empty `account_uid` and refuses a different one.
2. **OAuth Grant Code**: `POST https://as.gryphline.com/user/oauth2/v2/grant` (`appCode: 6eb76d4e13aa36e6`, `type: 0`) → obtains an OAuth authorization code.
3. **Session Credentials**: `POST https://zonai.skport.com/web/v1/user/auth/generate_cred_by_code` → returns:
   - `cred` (`session_cred`): SKPort session token (45-minute TTL, stored in DB and refreshed automatically upon expiry).
   - `token` (`session_salt`): secret key used by `SkportSignerService` to compute the `sign` header (`MD5(HMAC-SHA256(path + timestamp + headersJson, salt))`) of the authenticated requests to `zonai.skport.com`. The attendance read (`GET /web/v1/game/endfield/attendance`) is the exception: its `sign` is `MD5("timestamp=...&cred=...")`, without the salt.

---

## 3. Daily SKPort Auto Check-In

Two scheduled tasks handle daily check-in for *Arknights: Endfield* (`/web/v1/game/endfield/attendance`):

1. **Auto Check-In (`WebCheckInBatchMessage`)** — Schedule: `0 20 * * *`
   - For each active profile with `webCheckIn = true`, checks via `GET /web/v1/game/endfield/attendance` whether today's check-in has already been claimed (`hasToday`).
   - If unclaimed, sends a signed `POST /web/v1/game/endfield/attendance` request with header `sk-game-role: 3_{gameUid}_{serverId}`.
   - Resolves the claimed reward (the first of `awardIds` → `resourceInfoMap`). Its name, its quantity and the total number of check-ins go in one message with the other games of the user, when the last check-in has ended. A reward claimed before shows as "already claimed". A user who chose "Only problems" in "Notifications" gets the message only for a problem. See the design notes of the GamesBundle (`CheckInSummaries`).
2. **Missed Check-In (`WebMissedCheckInBatchMessage`)** — Schedule: `0 14 * * *`
   - For profiles with `webMissedCheckIn = true`, runs the same check-in at 14:00: a reward still unclaimed is **claimed** and notified, in one message for all the games; an already claimed one sends nothing. It is not a reminder: nothing is left for the player to do, except when Messenger gives up the check-in. The message of both tasks then says "the check-in failed, claim it by hand".

**Status read**: `HasCheckInStatusInterface::getCheckInStatus()` reads `GET /web/v1/game/endfield/attendance` only, never the claim, for the status views (with the same session renewal on a 401); the answer is cached 10 minutes per profile (`gryphline.check_in_status.cache`) and deleted by `checkIn()` once the reward is claimed or found claimed.

**Run a task now**: `php bin/console gryphline:task [<task>]` runs any scheduled task by hand (check-in, codes, stamina, reminders, pulls sync, catalog, timeline), as the scheduler does for every eligible profile or, with `--profile-id`, for given profiles whatever their settings. `--list` shows the tasks, `--region` limits a regional task, `--sync` handles the messages in the console instead of queuing them (shared flow: [`AbstractTaskCommand`](../GamesBundle/README.md#1-backend)).

### 3.1 Redeem codes

The `code_redeem` task (every 15 minutes) reads the active codes of `https://api.ennead.cc/codes/endfield` (`RedeemCodeNotifier` of the GamesBundle). Each active profile with `codeRedeem` on (default on) that has new codes gets a `CodeRedeemProfileMessage` on the `gryphline_redeem` transport, where `CodeRedeemProfileHandler` redeems them.

**Call**: `POST https://game-hub.gryphline.com/giftcode/api/redeem {channelId, code, confirm, platform, serverId, token}`, the one of the redemption page of the game. The token is the `u8_token` of the pulls sync (§ 5.1). Every answer seen was HTTP 200 with `{code, msg, data}`, and `GiftCodeOutcome` decides what to do:

| Outcome | Codes | What the site does |
| :--- | :--- | :--- |
| Redeemed | `0` | Saves the code and notifies it with its rewards |
| Useless | `11000`, `11003` and `11007` unknown, `11004` expired, `11005` and `11010` already used by the player, `13001` to `13003` over the limit | Saves the code, without a message |
| By hand | `11002` needs a confirmation, `11008`, `11009` and `11011` for another channel or platform (the site always declares Windows and channel 6), `12001` character not verified, `12003` and `12004` requirements not met, every answer that is not in this table | Saves the code and notifies it with the reason and where to redeem it in game |
| Later | `11006` not started, `12002` and `13005` busy, `15001` too many attempts | Tries again at the next run. After `15001` no other code of the profile is sent |

- **Once per code and per profile**: the result, the answer code and the rewards are in `gryphline_redeemed_code` ([design notes](../GamesBundle/README.md#4-design-notes) of the GamesBundle). The "Redeem Codes" page of the profile shows them.
- **Left to the player**: a code "by hand" is saved only after its message has left, so a failed send is tried again. It stays in "To redeem" on the page until the player marks it as redeemed. A player that no notification can reach finds it there.
- **Lost login**: the new codes are notified once per profile to redeem by hand (`ManualCodeNotifier`). They are saved as not redeemed yet, so the site redeems them when the session works again. An account with `token_refresh_failed` is not sent to Gryphline, and a login refused here is not asked again for a day, unless the player logs in again. Without this pause, a renewal of the SKPort session that still works would clear the flag, and the player would get "Session Expired" and "Session Restored" all day.
- **Pace**: two seconds after each code, ten codes per message, and one message per profile in the queue (`RedemptionQueue`: `pending_{profile}` in `gryphline.redeem_attempts.cache`, 30 minutes at most). The limit of Gryphline is not known. The `games-redeem` worker reads the queue, so the other tasks do not wait for these pauses.
- **On request**: the chat command `/redeem` (`GryphlineCodeRedeemer`) sends a code also when it was already processed, and answers with the message of Gryphline. A redeemed code is saved, a refused one is not: it could stop the task from trying it.
- **Batch only**: `gryphline:task code_redeem` takes no `--profile-id`.
- **Measured on 2027-01-01**: an invented code answered `11003`, an expired one `11004`, used ones `11005`, and a false token `12001`. A successful redemption was not seen: the test account had no active code left to redeem.

---

## 4. Reminders & Real-Time Monitoring (Game Notes)

Via the signed endpoint `GET /api/v1/game/endfield/card/detail`, `ArknightsEndfieldService` retrieves real-time profile metrics (`ArknightsEndfieldNotes`) to drive automated reminders.

**Embeds**: each handler checks whether to notify (threshold, all done) and passes the data to `GamesBundle`'s `StaminaPresenter`, `DailiesPresenter` or `WeekliesPresenter`, which builds the embed without any check (see the [GamesBundle design notes](../GamesBundle/README.md#4-design-notes)).

**Notes cache**: `NotesTrait::getNotes()` keeps the raw `detail` payload of each game profile in `gryphline.notes.cache` for 5 minutes, so the stamina, dailies and weeklies checks of one profile share one SKPort call (see the [GamesBundle design notes](../GamesBundle/README.md#4-design-notes)). Failed requests are not cached (the 401 retry with a renewed session is cached once it succeeds); `getNotes($account, fresh: true)` bypasses the cache and stores the new answer. The stamina is full at `maxTs`, an instant sent by SKPort (`GameNotesStamina::getFullAt()`). When a page of the games site waits for the data (dashboard, "View Status"), the Gryphline and SKPort clients are limited to the 10 seconds of the whole status and do not retry (`LiveReadHttpClient`, declared in `config/services.yaml`); the tasks keep 10 seconds, and one retry of a read after an HTTP 500, 502 or 504.

### 4.1 Stamina Reminder (`StaminaCheckBatchMessage`)
- **Schedule**: `*/30 * * * *` (every 30 minutes).
- **Parameters**:
  - Max stamina cap: `360` (regeneration rate: 1 point every 432 seconds / 7 min 12 s, 200 points a day).
  - Configurable per profile via the `staminaCheck` toggle and `staminaThreshold` (`-1` = notify only at full cap `360/360`).
- **One notification until the stamina is spent** (`ReminderGate`, see the [GamesBundle design notes](../GamesBundle/README.md#4-design-notes)): after a notification nothing more is sent while the stamina stays or grows. A check that finds it lower than the previous check, or below the threshold, arms the reminder again, and the next check that finds it within the threshold notifies. A change of the toggle or of the threshold arms it too.

### 4.2 Dailies & Weeklies Reminders (`DailiesReminderBatchMessage` / `WeekliesReminderBatchMessage`)
Regional tasks run according to the profile's server timezone (`US_EU` → `Europe/Paris`, `SEA` → `Asia/Shanghai`):
- **Dailies Reminder** — Schedule: `0 21 * * *` (21:00 local server time)
  - Checks **Daily Activation** (`dailyActivation / maxDailyActivation`, target `100/100`). Sends a reminder if incomplete.
- **Weeklies Reminder** — Schedule: `0 12 * * 0` (every Sunday at 12:00 local server time)
  - Checks **Weekly Mission** (`weeklyScore / weeklyTotal`). Sends a reminder before weekly reset if incomplete.

---

## 5. Automatic Pulls Synchronization (Headhunting Tracker)

Unlike games requiring manual URL extraction from local PC cache files, **Arknights: Endfield** in `GryphlineBundle` supports **100% automatic synchronization** of gacha history directly from the stored `accountToken`, persisting records in `gryphline_pull` (`GryphlinePull`).

### 5.1 Webview Authentication Flow (`u8_token`)
When a pull sync or a code redemption (§ 3.1) begins, `SkportAuthService::getEndfieldU8Token()` executes a dedicated OAuth chain:
1. Requests an Endfield-specific OAuth Grant Token (`POST /user/oauth2/v2/grant` with `appCode: 3dacefa138426cfe` and `type: 1`).
2. Queries `GET https://binding-api-account-prod.gryphline.com/account/binding/v1/binding_list` to find the `binding.uid` matching the profile's `roleId` (`gameUid`).
3. Exchanges `binding.uid` at `POST /account/binding/v1/u8_token_by_uid` to obtain a temporary **`u8_token`** valid for the game record webview APIs and for the redemption of the codes.

### 5.2 Supported Banners, Pagination & Async Queue (`gryphline_pulls`)
Using `u8_token`, the async worker `SyncPullsPageProfileHandler` (on the dedicated **`gryphline_pulls`** Messenger transport) downloads `seq_id`-paginated records from `https://ef-webview.gryphline.com/api/record/char` and `/api/record/weapon`, the same calls as the official record page, denormalizes them into `GryphlinePullItem` DTOs, and maps them to `GryphlinePull` via `Symfony\Component\ObjectMapper`. One message stream per `getSyncStreams()` entry; a stream may feed several banner groups (`getSyncStreamBanners()`), all realigned on its last page:
- **Chartered Headhunting** (`E_CharacterGachaPoolType_Special`) — `80` (`6★`), `10` (`5★`); pity shared by all Chartered banners. The summary lists each Chartered banner (`pools`) with its pulls, dates and featured operators.
- **RE-Factor Headhunting** (`E_CharacterGachaPoolType_Rerun`) — `80`/`10`; pity shared by all reruns, separate from Chartered. The summary lists each rerun banner (`pools`) with its paid pulls (120 guarantee, Urgent Recruitment and tokens carry over between reruns of a banner).
- **Special Headhunting** (`E_CharacterGachaPoolType_Joint`) — `80`/`10`, pity per banner. Read banner by banner: the first page lists the `joint:<poolId>` tabs of `GET /api/record/char/meta`, then reads each with `pool_id` (the queue travels in the message).
- **Basic Headhunting** (`E_CharacterGachaPoolType_Standard`) — `80`/`10`.
- **Arsenal Issue** (`E_WeaponGachaPoolType_Standard`, our key) and **RE-Factor Issue** (`E_WeaponGachaPoolType_Rerun`, our key) — `40`/`10`, pity per banner (per `pool_version` too for reruns). One unfiltered weapon request returns every weapon banner (the endpoint ignores `pool_type`); a record goes to RE-Factor Issue when its own `poolType` is `rerun` or the AkeData catalog (`AkeCatalog::findPool()`) says so.
- **Beginner Headhunting** (`E_CharacterGachaPoolType_Beginner`) — `40`/`10`, 40 headhunts at most.
- **Soft pity**: the 6★ chance rises by 5% a headhunt from the 66th on Chartered, RE-Factor, Special and Basic Headhunting (`star6RatePromotePullCount` in the `GachaCharPoolTypeTable` of AkeData; the official announcements give no rate). The weapon issues and Beginner Headhunting have none.
- **Featured guarantee** (a rule of the game, not computed by the site): the featured 6★ comes within 120 paid pulls of a Chartered or RE-Factor banner, and the featured weapon at the 8th issue (80). A RE-Factor banner carries its count over to its next reruns. Special Headhunting has no such guarantee. On the weapon issues the featured weapon has 25% of the chance of a 6★, so another 6★ is not a lost 50/50.
- **How long the records last**: the record API keeps about 90 days.
- **`seq_id`**: Chartered, Basic and RE-Factor Headhunting share one sequence (seen on real pulls). Two things are not known for Special Headhunting: whether it has a sequence of its own, in which case the unique constraint and the check for stored pulls need `pool_type` too, and whether an ended banner stays in `char/meta`. If it does not, its pulls can be read only while it runs, which the nightly sync does.
- **Pity & stats (`Service/Pull/GryphlinePullStatsCalculator`)**: a pure service; `GryphlinePullRepository` only queries the rows (`findProfileRows()`, `findBannerRows()`). `ApiGameProfilesController` composes the overview (`groupRowsByBanner()`, then `compute()` per banner, merging the `monthly` counts) and the list (`compute()`, then `filterAndPaginate()`). Only paid pulls count (`kind = draw`, `is_free = false`, `500` currency each), ordered by `pulled_at` then numeric `seq_id`; a `6★` resets both pities. Free Urgent Recruitment pulls (`is_free`) have their own counters per ten-pull and never touch the paid ones. Bonus entries (`kind` `gift_*`: Headhunting Dossier, Token Tribute, weapon Tribute...) are stored and listed with a `bonus_label`, never counted. `is_up` of an S comes from the stored value or, failing that, from the rate-up items of its banner in the Endfield catalog (§ 5.7). The per-banner breakdown (`pools`) also carries the banner's `start_at` / `end_at` (UTC: the run containing its pulls, else the run of its `pool_version`) and its rate-up items (`featured`, with their `icon_url`). Pool types missing from the config get their own banner card (`80`/`10`), and `findBanner()` finds their rows for the list and the share card; the manual pulls do not accept them (`allow_manual: false`).
- **Idempotency & Database Constraints (`gryphline_pull`)**: unique constraint `IDX_gryphline_game_profile_id_pool_category_seq_id` on `(gryphline_game_profile_id, pool_category, seq_id)`. Reverse pagination stops immediately upon encountering a `seq_id` already present in the database.
- **Pace**: one page every 2 seconds on average for all the profiles together, whoever asked for them ([`PagePaceMiddleware`](../GamesBundle/README.md#4-design-notes)). The streams of a profile share one `u8_token` for 10 minutes, kept in the memory of the worker; a failed page drops it, and a flagged account always asks for a new one.
- **Bonus entries**: non-pull records (e.g. `kind = "gift_intel_book"` / *Headhunting Dossier*) are stored with their `kind` (nullable `rarity`) and listed, but never count toward pity, totals or counts. A stored record whose seq id comes back with another pool type logs a warning (the sync stops on it).
- **Empty Pool Handling (`code: 50000`)**: if a banner returns code `50000` (*"save seq id unavailable"*), it is silently treated as an empty history without failing the job.
- **Execution Modes**:
  - **Nightly Auto Sync (`SyncPullsBatchMessage`)**: runs daily at `01:00` (`0 1 * * *`) for all profiles with `syncPulls = true` enabled in `GameProfileSettingsDrawer`.
  - **Manual UI Sync**: click **Sync Pulls** on `PullsPage`.
  - **Pulls Import Reminder** (daily `pulls_reminder` task, settings `pullsReminder` and `pullsReminderDays`): notifies the profiles with the automatic sync off when the last import is as old as the chosen days, 30 by default ([GamesBundle § 4.3](../GamesBundle/README.md#43-last-pulls-import-and-reminder)).
- **Concurrency Protection (`symfony/lock`)**: every pull write operation (manual sync, nightly sync, or future backup import) acquires an exclusive per-profile lock (`gryphline_profile_pulls_{profileId}`, configured in `config/packages/lock.yaml`). On contention, Messenger workers re-queue the message with a `DelayStamp` without overlapping or losing data.

### 5.3 Item Icons & Image Caching (`LiipImagine`)
Operator and weapon thumbnails in cards (`PullsRecentBadge`) and detail tables (`PullItemThumbnail`) use the shared architecture documented in **[Pull Item Icons & Image Caching](../../docs/PULL_ITEM_ICONS.md)**:
- **External Provider (`AkeDataIconResolver`)**: implements `PullItemIconResolverInterface` for `ArknightsEndfieldService` (`endfield`, priority `100`), from the image paths of the Endfield catalog (§ 5.7). It never calls the network: the image index of AkeData is about 19 MB, too much for an image request.
  - **Operators** (`chr_*`): resolves icons from `charremoteicon/icon_{charId}`.
  - **Weapons**: resolves `iconId` via `ItemTable` under `itemicon/` (falling back to `gachaweapon/`). Some weapons swap their icon ids.
- **API Enrichment & Local Cache**: `ApiGameProfilesController` injects `'icon_url'` via `PullItemIconUrlBuilder::enrichPullRows()`; after each update of the catalog the worker downloads and resizes the images (`PullImageWarmup`, [`PULL_ITEM_ICONS.md`](../../docs/PULL_ITEM_ICONS.md)), and an image that is not there has no URL.
- **Full artwork**: `AkeDataIconResolver` also implements `PullItemPreviewResolverInterface` for the `preview_url` of the click-to-zoom preview (filter `games_pull_item_preview`): operator `characterportrait/{charId}` and weapon `gachaweapon/{iconId}` (through ItemTable), only when listed in the asset index. Bonus entries without an item get neither URL (`PullItemIconUrlBuilder`). See [`PULL_ITEM_ICONS.md`](../../docs/PULL_ITEM_ICONS.md).

### 5.4 Real-Time Progress Tracking (Mercure + Polling Fallback)
All asynchronous pull operations — manual **Auto Sync**, nightly **Scheduled Sync**, and future **Backup Imports** (`GamesBundle\Model\Pull\PullOperationKind`) — are tracked uniformly by `GryphlineBundle\Service\Pull\PullOperationTracker` (extending `GamesBundle\Service\AbstractPullOperationTracker`):
- **Cache Snapshot + Mercure Updates**:
  - Operation state is stored in `gryphline.pull_import_status.cache` (1-hour TTL, configured in `src/GryphlineBundle/config/packages/cache.yaml`) and published as a **private** Mercure update on the topic of the owner of the profile, `https://{games.domain_name}/gryphline/users/{userId}/pulls/progress` (payload `{ action: 'pulls:operation_progress', operation: {...} }`).
  - `GET .../pulls/overview` sets the site's one Mercure cookie (with the user's topic, see the [CoreBundle Mercure guide](../CoreBundle/src/Service/Mercure/README.md)) and returns `mercure_topic`, the user's topic (null when the cookie does not include it: the page polls; the page keeps the updates of its profile), `available_backup_importers`, and any currently running `active_operation`.
- **Shared Live UI (`@GamesBundle/components/pulls/*` on `PullsPage`)**:
  - `PullsPage` uses the shared `usePullOperationProgress` hook and `PullOperationProgressBanner` component to open an authenticated `EventSource` against `MERCURE_HUB_URL`, displaying real-time progress bars, counters (`processed / total`, `imported`, `skipped`, `promoted/linked`), and per-banner status.
  - If Mercure is unreachable or the overview gave no topic, the hook automatically falls back to **1-second HTTP polling** against `GET .../pulls/operations/{operationId}` while the operation is active; after a reconnection, or when a running operation got no update for 15 s, it reads the operation once.
  - Upon transitioning to `completed`, the page automatically refreshes the overview and selected banner view.

### 5.5 Extensible Third-Party Backup Import Architecture (Plug & Play)
The bundle already includes the same backup import pipeline as `HoyoverseBundle`, allowing future third-party exporters (or PowerShell-based imports) to be plugged in without modifying controllers, workers, or frontend code:
- **Importer Auto-Registration (`PullBackupImporterInterface`)**:
  - Simply create a service implementing `App\GryphlineBundle\Model\Pull\PullBackupImporterInterface` and declaring supported games via `getSupportedGameServices()`.
  - The `_instanceof` rule in `src/GryphlineBundle/config/services.yaml` automatically tags the service with `gryphline.pull_backup_importer`, making it immediately available in `PullBackupImporterManager`, the CLI command, and the **`Import ▾`** dropdown on `PullsPage` (automatically hidden while no importers are registered).
- **Deduplication & Synthetic Pull Reconciliation (`PullBackupImportService` & `SyntheticPullReconcilerInterface`)**:
  - `PullBackupImportService` handles validation, batched persistence (250 records per flush), exact `(pool_category, seq_id)` deduplication, and logical multiset deduplication on `(banner_group, pulled_at, name)` for synthetic-ID pulls.
  - If a future importer generates synthetic IDs, it can also implement `App\GryphlineBundle\Model\Pull\SyntheticPullReconcilerInterface` (auto-tagged with `gryphline.synthetic_pull_reconciler`): during official syncs, `SyncPullsPageProfileHandler` delegates in-place promotion of matching synthetic rows to `PullSyntheticReconcilerManager`.
- **Async Worker & CLI (`GryphlineImportPullsCommand`)**:
  - Web upload endpoint `POST .../pulls/import-backup` (max 25 MB, synchronous validation, dispatches `ImportPullsBackupMessage` onto `gryphline_pulls`, guaranteed cleanup of temporary files under `var/tmp/gryphline_pull_imports/`).
  - Reusable CLI command:
    ```bash
    # Dry-run preview without writing to the database
    php bin/console gryphline:import-pulls <profileId> <importerKey> /path/to/file --dry-run

    # Synchronous import with progress bar
    php bin/console gryphline:import-pulls <profileId> <importerKey> /path/to/file

    # Asynchronous dispatch onto Messenger (gryphline_pulls)
    php bin/console gryphline:import-pulls <profileId> <importerKey> /path/to/file --async
    ```

### 5.6 Missing pulls (manual S and declared pity)
The API window only covers the last months, so the oldest S pulls are missing and the first recorded one has a low pity. Following the shared design and rules ([GamesBundle § 4.1](../GamesBundle/README.md#41-missing-pulls-manual-s-and-declared-pity)), `Service/Pull/ManualPullService` lets the user declare the real pity of an S or add an older S (`ArknightsEndfieldService` implements `HasManualPullsInterface`; the profile exposes `supports_manual_pulls`). An older S cannot be added (`400`) on the banners whose pity resets with each banner (Special Headhunting, Arsenal Issue, RE-Factor Issue): their summary has `allow_add_s: false` and the page hides the action. The pity of their S can still be declared:
- **Rows**: `gryphline_pull.origin` (`recorded` / `manual` / `filler`), `declared_pity` and `is_up` (nullable: whether an S was the rate-up item, when a source gives it; exposed on rows as `is_up`); `item_id` is nullable. There is no pull number column: entries never carry one, so the planner never numbers a filler here. Manual rows use `seq_id = manual_<uuid v7>` and filler ("unknown") rows `filler_<uuid v7>`, with `pool_type` = banner key, `pool_category` from `getPoolCategoryForPoolType()` and `pool_name` = banner name. On a banner whose pity resets with each banner, a filler takes the `pool_id`, `pool_name` and `pool_version` of the pulls around it instead. A filler has `name = Unknown`, `rarity = 0` and no item.
- **Counting** (`GryphlinePullStatsCalculator`): a filler is a headhunt (S pity, `#`, `currency_spent`, monthly chart) but not a B (`unknown_count`), has no pity and resets the 5★ pity. S rows and `recent_s_pulls` also carry `origin`, `declared_pity`, `recorded_pity`, `insert_after`, `insert_before`, `suggested_at` and `has_room`; each banner carries `open_window` and `oldest_s` (its first S, the anchor of "Add missing S").
- **Realign**: the shared `PullGapPlanner` merges manual S pulls into the recorded ones imported later and creates, moves or deletes the fillers. It runs after each manual operation, at the end of a backup import (not on dry runs) and on the last page of each banner sync, always inside the `gryphline_profile_pulls_{id}` lock. The logical dedup of imports and the synthetic reconciliation ignore manual and filler rows.
- **Dates**: `pulled_at` is the UTC wall time of `gachaTs`. Manual dates, "now" and the filler dates use that convention (UTC), so no tolerance is applied to the "not in the future" rule. The column uses the shared `wall_clock_datetime_immutable` type (`App\CoreBundle\Doctrine\WallClockDateTimeImmutableType`), read back as UTC, so the PHP default timezone (and its DST gap) never shifts stored times.
- **Suggestions**: the 6★ operators (character banners) or weapons (weapon banner) of the Endfield catalog, merged with the 6★ already recorded; only the recorded ones until the catalog is built. Free text is accepted (no icon).

---

### 5.7 Endfield catalog: banners from AkeData and irminsul.gg
`Service/Catalog/AkeCatalog` (built by `AkeCatalogBuilder`, saved by `AkeCatalogUpdater`; daily `catalog_update` task or `php bin/console gryphline:ake-catalog:update`) holds the operators and weapons of the AkeData tables, the paths of their images (`asset-sync-index.json`: icon and full artwork, § 5.3) and the gacha pools of `GachaCharPoolTable` / `GachaWeaponPoolTable`. When the image index cannot be read, the build logs a warning and keeps the images of the previous catalog. A catalog stored before the images were added has none until the next build, and the images of a new item come with the first build after AkeData lists it.

- **Banner schedule and featured items:** the pools are matched to the banners of the public [irminsul.gg](https://irminsul.gg) data API (`api.irminsul.gg/v2/endfield/banner-{characters,weapons}.json`; client and time rules in GamesBundle § 1).
  - **Ids:** operator `10NN` is AkeData `chr_00NN_*`. Weapon `T·10000+NN` is `wpn_<type>_00NN`, with T: 1 sword, 2 funnel, 3 claym, 5 lance, 6 pistol.
  - **Normal banners and the Special Headhunting (Joint)** go to the non-rerun pool of the same major.minor whose AkeData rate-ups are all among the banner's featured 6★; when several qualify, the pool named after the exact version wins. The pool ids do not follow the release order: `special_1_0_2` is Yvonne's banner, which ran third, and `special_1_0_3` is Gilberta's.
  - **Multiple weapon pools:** a weapon banner with several featured 6★ also owns the other weapon pools of its major.minor (1.2.2: `weponbox_1_2_2` and `weponbox_1_2_3`, one weapon each).
  - **RE-Factor banners** (`title` "RE-Factor Headhunting" / "RE-Factor Issue") go to the rerun pool whose rate-ups they feature. Several banners on one rerun pool are its runs #1, #2…; a pull takes the run containing it, else the run of its `pool_version`.
  - **Featured items:** a matched pool takes irminsul's featured 6★ as its rate-up items (`up_source: irminsul`), since AkeData lists only two of the four Joint operators (Laevatain, Gilberta, Ardelia, Pogranichnik). A disagreement is logged as a warning, and unmatched pools keep AkeData's list (`up_source: akedata`).
  - **Times:** phases opening a patch start at 11:00 UTC+8, as written. Other times are UTC-5, and the ends are normalized to 11:59:59 UTC-5: the banners end at 12:00, except the last ones of a version, at 17:00 (§ 5.8). An end year earlier than the start is moved to the next year. The runs are stored in UTC, the convention of `pulled_at` (`gachaTs`).
  - **Failures:** irminsul.gg being unreachable never fails the build. The previous runs and irminsul rate-ups are kept for the same pools.

### 5.8 Events and banners for the timeline
The daily `timeline_update` task (06:30) reads the events and the banners for the timeline of the games ([GamesBundle § 2.2](../GamesBundle/README.md#22-timeline)), one entry per server (`US_EU`, `SEA`).

- **Events** (`Service/Timeline/AkeEventReader`): `ActivityTable.json` and `TimeRangeTable.json` of AkeData. What has no closing time is permanent and is left out, and so are the operator trials (type 9), which last as long as their banner. For AIC Support (type 25) and Contingency Contract (type 30) the closing time of the table is the one of their shop, days after the end: they end when the last stage, the shop, opens. The English names are in `I18nTextTable_EN.json` (15 MB), read only when an event is new. The events of a version are in the tables only once it is out.
- **Banners** (`Service/Timeline/AkeBannerReader`): the irminsul.gg banners, the next ones included, with the closing time of `TimeRangeTable.json` when a time id has their version and opens with them (`time_special_*`, `time_joint_*`, `time_rerun_*`, `time_weaponbox_*`). Without it a banner ends at 11:59:59 server time: for the last ones of a version, 5 hours early on the American server and 18 on the Asian one. The runs of the catalog (§ 5.7) keep that end.

---

## 6. Bundle API Endpoint Summary

| Method | Path | Description |
| :--- | :--- | :--- |
| `POST` | `/api/gryphline/accounts/login/start` | Starts direct Email + Password login on `as.gryphline.com` |
| `POST` | `/api/gryphline/accounts/{id}/relogin/start` | Starts re-login on an existing `GryphlineAccount` (validates `account_uid` / `hgId` match) |
| `POST` | `/api/gryphline/accounts/login/captcha` | Submits the GeeTest v4 captcha solution together with the session `challenge` |
| `GET` | `/api/gryphline/accounts/login/geetest-frame` | Renders the isolated iframe for the GeeTest v4 widget |
| `GET` | `/api/gryphline/accounts` / `POST /api/gryphline/accounts` | Lists accounts or adds/updates an account via manual `ACCOUNT_TOKEN` |
| `POST` | `/api/gryphline/accounts/{id}/sync` | Syncs game profiles (`GryphlineGameProfile`) via SKPort |
| `DELETE` | `/api/gryphline/accounts/{id}` | Deletes an account with its game profiles and pulls |
| `GET` | `/api/gryphline/accounts/{account}/gameProfiles` | Game profiles of an account |
| `GET` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}` | One game profile |
| `PATCH` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/settings` | Updates the profile settings |
| `GET` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/card` | Shareable PNG of the pulls (`banner`, `all`, `player`) |
| `GET` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/overview` | Pity/banner overview; sets the site's Mercure cookie and returns `available_backup_importers`, `mercure_topic` (null: poll), and `active_operation` |
| `GET` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls` | Paginated pulls for a banner with pity calculation and item icons (`rarities=0` lists the unknown pulls, `pool` keeps those of one entry of `pools`); the first banner without `banner`, 400 for an unknown one |
| `GET` | `/api/gryphline/gameProfiles/{gameProfile}/pulls/export?banner=` | CSV file of the pulls, UTC; endpoint of GamesBundle ([GamesBundle § 4.4](../GamesBundle/README.md#44-csv-export)) |
| `GET` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/manual/suggestions?banner=` | 6★ items a manual S of the banner can be (Endfield catalog + recorded pulls), with icons |
| `POST` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/manual` | Adds a manual S (`201 {success, pull_id}`; `409` while the profile is locked, `422` on a rule violation) |
| `PATCH` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/{pull}/declared-pity` | Declares (or clears, with `null`) the real pity of an S |
| `DELETE` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/{pull}` | Deletes a manual S (`400` for any other pull) |
| `POST` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/sync` | Queues automatic pull sync via `u8_token` (returns `operation`) |
| `POST` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/import-backup` | Validates a backup file via a registered importer and queues import on `gryphline_pulls` (`202` / `400` / `409`) |
| `GET` | `/api/gryphline/accounts/{account}/gameProfiles/{gameProfile}/pulls/operations/{operationId}` | Returns the latest snapshot of a pull operation (fallback polling when Mercure is unavailable) |
