# Elementa Games Bundle (`ElementagamesBundle`) — Feature Guide

The **`ElementagamesBundle`** is the Elementa Games provider of the unified games frontend ([`GamesBundle`](../GamesBundle/README.md), tab **Elementa Games** on `games.<domain>`). It currently manages **Silver Palace** (publisher Elementa / Happy Elements; `game_id = 1`, `game_biz = sp`, slug `sp`).

It supports the Elementa passport login (email + password, with the Tencent captcha the login server may ask for), game profile sync from the passport role list, a weekly keep-alive of the 30-day session, and manual code redemption with the redemption history of each role.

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
| Automatic code redemption | — | No code source for Silver Palace yet |
| Pull tracker | — | Planned (import of silver-palace-exporter files) |
| Check-in, stamina, notes, pull sync | — | No web API exists; the gacha history page needs a link signed by the game |

### Game service

`SilverPalaceService` implements the bundle `Model/Game/GameInterface` (static `getGameBiz()`/`getGameId()`/`getPassportAppId()`, region and timezone of the passport servers). It is located through the `elementagames.game.id` / `elementagames.game.biz` tags, like the game services of the other providers: the passport is shared by every Elementa game and the role list mixes their roles, so only roles whose `appId` matches a game service (`silver` for Silver Palace) become profiles.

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

## 3. Configuration

| Item | Value |
| :--- | :--- |
| Routes | `config/routing.yaml`: host `%games.domain_name%`, prefix `/api/elementagames`, name prefix `elementagames_` |
| Roles | `ROLE_ADMIN_ELEMENTAGAMES → ROLE_USER_ELEMENTAGAMES → ROLE_USER_GAMES` (migration `Version20261218154600`) |
| Tables | `elementagames_account`, `elementagames_game_profile` (migration `Version20261218154519`) |
| Messenger | transport `elementagames` (scheduled tasks) |
| Scheduler | schedule `elementagames` (`ScheduleProvider`, tasks from `config/packages/elementagames.yaml`) |
| Cache pools | `elementagames.auth_session.cache` (10 min) |
| HTTP clients | inline SDK and gift clients (no logger) |
| Logs | channels `elementagames` (`var/log/elementagames.log` in prod) and `elementagames.sp` (`var/log/elementagames-silver-palace.log`) |

### Deployment

1. Run the migrations, then `bin/console cache:pool:clear core.security_hierarchy.cache` (done by `website-deploy.sh`) and grant `ROLE_USER_ELEMENTAGAMES` to the users who need the tab.
2. Supervisor: `elementagames` and `scheduler_elementagames` are in [`scripts/supervisor/programs.list`](../../scripts/supervisor/programs.list); run `sudo scripts/setup-supervisor.sh` again to add them (see [Configure Supervisor Services](../../docs/SERVER_SETUP_AND_DEPLOY.md#27-configure-supervisor-services)).
3. `bin/console elementagames:task session_keep_alive` queues the keep-alive by hand (`--list` shows the schedule, `--sync` runs it in the command).

---

## 4. Design notes

| Decision | Reason |
| :--- | :--- |
| Password login only | The only login of the web SDK that needs nothing from the game. The email code login exists in the SDK but is disabled for Silver Palace (`loginCode: false` in the SDK configuration); it can be added if Elementa enables it. |
| Captcha solved by the user in an iframe | The site never solves or bypasses the captcha: the same widget as the official page runs in the user's browser, and only its ticket is forwarded. |
| One device id per account, reused | Matches what HoYoverse does with its device id: one recognisable entry in the trusted devices, and re-logins without captcha. |
| Redemption history read live, nothing stored | Elementa keeps the full history of the role from every source; a local copy would only miss the codes redeemed elsewhere. |
| Weekly keep-alive, profiles synced by hand | `fetchCurrentToken` is the only call that extends the session and it leaves a login history row; the role list (which does not) is enough for profiles and runs only when asked. |
| Re-login check on `passportId` | The email can change; the passport id is the account identity. |
| No avatar image | The role list carries an 8-digit `avatarKey` and an empty `headImg`: the profile card shows initials, as for NTE. |

### Known limitations and open points

- **Server timezones** are not verified (only the Europe server id is). Times shown by the game carry no offset.
- **Accounts created with Google, Apple or Facebook** need a password set in the Elementa User Center first.
- **One Elementa account on two site users**: each user gets its own device id, and the latest login wins, so the two sessions end each other; the keep-alive then reports "Session Expired" to one of them. Add an Elementa account to one site user only.
- **Undocumented SDK**: constants live in `ElementaSdkClient` and `ElementaEnvelopeCipher` (server key, platform, header values) and may change with an SDK update. Automated account access may be against the game terms of service: the bundle limits itself to login, the weekly keep-alive and the on-demand role list for the user's own account.
- **Captcha from another IP**: the production server egresses on the same public IP as development, so the captcha behaviour seen in development should apply.

---

## 5. Testing

`tests/ElementagamesBundle/`: envelope cipher and SDK client against a `MockHttpClient` playing the server with its own key pair (payloads, headers, error codes), auth flows (captcha session, device id reuse, passport mismatch, fallback tickets), profile sync, gift client (payloads, `-19`, `-3`, refusals, outages, history rows) and redemption service/endpoints, keep-alive service and handler (outage, refusal, re-login during the call, notifications on transitions), status provider, normalizer, captcha frame, commands. Shared wiring is covered in `tests/GamesBundle/` (routes, owner voter and routes, encrypted columns, task commands, profile providers and slugs).
