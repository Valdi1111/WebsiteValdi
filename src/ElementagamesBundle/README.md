# Elementa Games Bundle (`ElementagamesBundle`) — Feature Guide

The **`ElementagamesBundle`** is the Elementa Games provider of the unified games frontend ([`GamesBundle`](../GamesBundle/README.md), tab **Elementa Games** on `games.<domain>`). It currently manages **Silver Palace** (publisher Elementa / Happy Elements; `game_id = 1`, `game_biz = sp`, slug `sp`).

It supports the Elementa passport login (email + password, with the Tencent captcha the login server may ask for), game profile sync from the passport role list, a weekly keep-alive of the 30-day session, manual code redemption with the redemption history of each role, and a pull tracker fed **only by file imports** of [silver-palace-exporter](https://github.com/an2nin/silver-palace-exporter) exports: the gacha history page needs a link signed by the game, so there is no server-side sync.

---

## 1. Feature Overview

| Feature | Status | Details |
| :--- | :---: | :--- |
| **Email + password login** | ✅ | `login.elementagames.com/v3` web SDK (the one of the code redemption page and of the Elementa User Center); encrypted request envelope; the password is never stored with the account (it is kept only while a captcha is pending, encrypted) |
| **Tencent captcha** | ✅ | Code `1030` with `verifierType = tianyuIntl`: the user solves the Tencent Captcha (international) in an iframe of the site, then the login is sent again with the ticket |
| **One trusted device per account** | ✅ | A device id (`udid`) is generated once per account and reused by every call and re-login; Elementa lists it as "WebsiteValdi / Silver Palace Integration" among the account's trusted devices, and a re-login from it normally needs no captcha |
| **Account deduplication & safe re-login** | ✅ | Keyed by the Elementa `passportId`; a re-login must return the same passport |
| **Profile sync** | ✅ | Role list: role UID, nickname, level, server/region, avatar key (no avatar image is available); the profile icon is the game's icon |
| **Session keep-alive** | ✅ | Weekly `fetchCurrentToken` moves the 30-day expiry forward; a refused session flags the account and notifies the owner |
| **Code redemption** | ✅ | Manual, per profile, from the "Redeem Codes" page or with the chat command `/redeem` (`ElementagamesCodeRedeemer`); a code already redeemed is reported, not an error |
| **Redemption history** | ✅ | Every code redeemed by the role (this site, the official page, the game), in the viewer's local time |
| **Pull tracker (file import)** | ✅ | One silver-palace-exporter file per role holds every banner; live per-banner Mercure progress; shareable pulls card (site and chat `/pulls`) |
| **Pulls CSV export** | ✅ | From the pulls page, one banner or all of them ([GamesBundle § 4.4](../GamesBundle/README.md#44-csv-export)); the time zone is the one of the server, see "Server timezones" in [§5](#5-design-notes) |
| **Pulls import reminder** | ✅ | Daily `pulls_reminder` task: a notification when the last import is as old as the days chosen in the profile (30 by default), then after the same days ([GamesBundle § 4.3](../GamesBundle/README.md#43-last-pulls-import-and-reminder)). The only notification of the profiles: their settings hold its switch, and nothing is sent until the player links the account of a notification platform |
| **PowerShell export script** | ✅ | Self-hosted script that reads the history while the game opens it and writes the same file on the player's PC (no token leaves it); run on Windows 11 / Windows PowerShell 5.1 against the live game |
| **Item icons and artworks** | ✅ | Characters and Motives, from the sp.everness.info catalog refreshed daily; found by English name (see [Item catalog and images](#item-catalog-and-images-servicecatalog-spevernessiconresolver)) |
| **Events and banners in the timeline** | ✅ | Daily `timeline_update` task (06:30): the in-game notices, public and without login (`SpNoticeReader`). A notice appears when its event starts, so the next ones are not there ([GamesBundle § 2.2](../GamesBundle/README.md#22-timeline)) |
| Automatic code redemption | — | No code source for Silver Palace yet |
| Missing pulls, banner rotations | — | No manual pulls (`supports_manual_pulls` false); the dates and the featured items are known only for the running banners (timeline), not for the past ones |
| Check-in, stamina, notes, pull sync | — | No web API exists; the gacha history page needs a link signed by the game |

### Game service

`SilverPalaceService` implements the bundle `Model/Game/GameInterface` (static `getGameBiz()`/`getGameId()`/`getPassportAppId()`, region and timezone of the passport servers), `Model/Game/HasCodeRedeemInterface` and `Model/Game/HasPullTrackerInterface` (`getGachaConfig()`, `getRarityConfig()`, `getBannerPullLabels()`, `getBannerGroups()`, see [§3](#3-pull-tracker)). It is located through the `elementagames.game.id` / `elementagames.game.biz` tags, like the game services of the other providers: the passport is shared by every Elementa game and the role list mixes their roles, so only roles whose `appId` matches a game service (`silver` for Silver Palace) become profiles.

| Server id | Server name | Region | Display timezone (fixed offset, no DST) |
| :--- | :--- | :--- | :--- |
| `978` | Europe | EU | `Etc/GMT-1` |
| `976` | Asia | ASIA | `Etc/GMT-8` |
| other | America, Japan, Korea, SEA, TW/HK/MO (by English name) | NA, JP, KR, SEA, TW | `Etc/GMT+5`, `Etc/GMT-9`, `Etc/GMT-9`, `Etc/GMT-8`, `Etc/GMT-8` |

Only the Europe server id is verified on a real account. Its pull times matched the player's own clock in December 2026 (Italy, UTC+1, the offset above); whether they follow daylight saving time will show after the end of March 2027. The other offsets are the usual server offsets, not verified for Silver Palace. The code redemption history does not follow them: its clock is UTC+8 for every server (see [Code redemption](#code-redemption-elementagiftclient-elementagamesredeemservice)). An unknown server gets no region and the `UTC` timezone.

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

- **The latest password login wins.** A new login through this SDK issues a new `channelToken` (the `heiToken`, `passportId` and `sdkUid` stay the same) and the previous `channelToken` stops working (`28` on the passport API, `-3` on the gift API). This happened for a login from the same `udid`, for one from another `udid` (a stored session died when the same passport logged in from a new device), and for one with another device label (`deviceModel`/`deviceBrand`; a development login labelled "WebsiteValdi Dev" ended the production session, 2026-12-18). So one passport has one session of this site at a time: development and production cannot share an account. An earlier browser login on the official pages did not affect a stored session, so the official site may keep its own session another way (not verified). Consequence: logging in with the password elsewhere through the same web SDK can end the session stored here; the next keep-alive, sync or redemption flags the account and the user logs in again.
- A re-login from an already trusted `udid` did not ask for a captcha; the first login from a new `udid` asked for one once, and later did not (risk-based).
- The session lasts 30 days and `fetchCurrentToken` slides it; the tokens did not rotate on keep-alive (the client stores whatever comes back anyway).
- **Credentials travel in the request bodies**, so the HTTP client is declared inline with `#[AutowireInline([HttpClient::class, 'create'], …)]`: no logger, no profiler tracing, no retry. Errors are rethrown without the original exception, and logs carry only the exception class and code.
- `channel_token` and `hei_token` are encrypted in the database when `DATABASE_ENCRYPTION_KEY` is set (see [Credentials encryption at rest](../GamesBundle/README.md#credentials-encryption-at-rest)); `udid` is not.

### Flows

1. `POST /accounts/login/start {email, password}` (or `/accounts/{id}/relogin/start`) picks the device id (the account's own for a re-login with the email of the account, or for an email the user already added, else a new one) and logs in. Without captcha the account is created or updated and its profiles are synced.
2. When the server answers `1030`, a login session is opened (`AuthSessionStore`, 10 minutes) holding the email, the **encrypted** password, the device id and the re-login target; the answer is `captcha_required` with `captcha = {provider: tencent, app_id}`.
3. `GET /accounts/login/captcha-frame?login_session_id=…` serves the iframe page (`TencentCaptchaFrameRenderer`) that loads `TJNCaptcha-global.js` and posts `TCAPTCHA_READY` / `TCAPTCHA_SUCCESS {ticket, randstr}` / `TCAPTCHA_CLOSE` / `TCAPTCHA_ERROR` to the parent (same origin only); the parent posts `TCAPTCHA_OPEN` to show the widget again. The SPA side is `assets/components/account/TencentCaptchaFrame.jsx`, plugged into the shared `CaptchaStep` through its `FrameComponent` prop.
4. `POST /accounts/login/captcha {login_session_id, captcha: {ticket, randstr}}` sends the login again with the ticket. A ticket the widget makes up when it could not run (`trerror_…`, `errcap_…`) is refused without calling Elementa. If the server asks for a captcha again, or Elementa cannot be reached, the same login session stays open; any other end of the login (success, wrong password, refusal, passport mismatch) deletes it at once, with its encrypted password.
5. `POST /accounts/{id}/sync` refreshes the profiles from the role list; `bin/console elementagames:fetch-game-profiles [<accountId>]` does the same from the CLI.
6. `DELETE /accounts/{id}` removes the account from the site; its device stays in the trusted devices of the Elementa User Center until the user removes it there.

Re-login safety: a login ends the session of its passport on any other device, so a re-login must not reach another stored account by mistake.
- A re-login typed with the email of another account of the same user is refused before any call ("use Re-login on that account").
- A re-login that still lands on another stored passport (its email changed meanwhile) is refused as not matching, but that other account keeps the new session, so it is not left with a dead one. The account being re-logged is left unchanged.
- The game stays open: a login from the server did not close the session of the game client, and Elementa sent no email (2026-12-18).

Account ownership is checked by the shared `GamesBundle\Security\GameAccountOwnerVoter` (`GAME_ACCOUNT_OWNER`); profile routes also check that the profile belongs to the account.

### Code redemption (`ElementaGiftClient`, `ElementagamesRedeemService`)

The Silver Palace code page (`silverpalace.elementagames.com/special/gift/`) calls a plain JSON API with the passport session in the body:

| Call | Endpoint | Notes |
| :--- | :--- | :--- |
| Redeem | `POST /server/index.php/gift/exchange` | `{channelToken, channelName: email, heiToken, passportId, roleId (role UID), worldId (server id), code, lang, utm_*: unknown}` |
| History | `POST /server/index.php/gift/history` | same authentication + `page`; rows `{id, code, role_id, world_id, created_at}`, `total`, `page`, `limit` (10) |

| Answer code | Meaning | Mapped to |
| :--- | :--- | :--- |
| `0` | "Redemption Successful!", `data` empty: redeemed | `redeemed` |
| `-19` | "you already own this item": the role already redeemed the code | `already_redeemed` (not an error) |
| `-3` | "Verification Failed": session refused | `ElementagamesAuthException` (409), account flagged |
| `-13` | "Invalid code. Please check and try again.": the code does not exist (a made-up code, 2026-12-18) | `ElementagamesApiException` (422) with that message |
| `-15` | "Sorry, you do not currently meet the requirements for this code.": the code has expired (two expired codes, 2026-12-24; one of them already redeemed by the role, so this check comes before `-19`) | `ElementagamesApiException` (422) with this site's message: "This code cannot be redeemed: it has expired, or this role does not meet its requirements." |
| other | Code refused (used up, …) with Elementa's `desc` | `ElementagamesApiException` (422) with that message |
| HTTP ≥ 400, not JSON | Elementa unreachable | `ElementagamesUnavailableException` (502) |

- Every refused code (`-13` and the others) is logged on the `elementagames` channel ("Elementa Games code refused.", with `code`, `api_code` and the message), as the answer codes are not documented; a refused session and an outage are not.
- Site API: `POST /accounts/{account}/gameProfiles/{profile}/codes/redeem {code}` → `{status, code, message}`; `GET …/codes/history?page=N` → `{items: [{id, code, redeemed_at}], total, page, limit}`, `redeemed_at` being ISO 8601 with its offset (`2026-12-15T01:21:13+08:00`) or null. Codes are uppercased and trimmed, then must match `^[A-Z0-9]{4,32}$` (the official page's rule).
- `created_at` carries no timezone: it is the gift site's clock, UTC+8 for every server (a Europe role's history matches the in-game mail, which is in UTC+8; reported by the user, 2026-12-19). `GiftRedemption` reads it as UTC+8 (`GiftRedemption::TIMEZONE`; an impossible or missing time gives null), the endpoint sends it with its offset, and the page shows it in the viewer's local time, with the UTC+8 time of the in-game mail on hover.
- The game service declares the capability (`HasCodeRedeemInterface`); the profile JSON exposes it as `supports_code_redeem`, which adds the "Redeem Codes" icon to the profile card. The options of the page are in `codesPage` of the provider descriptor. The page is the `CodesPage` that the providers share ([GamesBundle](../GamesBundle/README.md)), with `RedemptionHistory` next to the form (below it under 1200 px). It also takes `?code=XXXX` to prefill the field, like the official page.
- Codes are redeemed only on request: there is no automatic redemption, and nothing is stored on the site (the history is read from Elementa).
- `gift/history` adds no row to the login history of the account. `gift/exchange` was not checked.

### Session keep-alive (`SessionKeepAliveMessage`, `ElementagamesSessionKeepAliveService`)

Modelled on the HoYoverse cookie refresh (`UpdateCookieMessageHandler`):

- **Weekly** (task `session_keep_alive`, Wednesday 04:30): each `fetchCurrentToken` writes a login history row on Elementa, so it does not run more often than needed to keep a 30-day session alive (a week leaves three more attempts before expiry).
- Success stores the returned tokens and expiry, clears `token_refresh_failed` and sets `last_token_refreshed_at`. An answer without `expireTime` leaves the expiry unknown (`null`) rather than keeping the old date, which would soon report a working session as expired.
- Each account is saved right after its call, before its notification, so a re-login made later in the batch is never overwritten and a retried message does not notify twice.
- A refused session sets `token_refresh_failed`, unless the stored tokens changed while the call ran (a re-login replaced them, which invalidates the ones the call used). The profile sync has the same guard: it asks the role list again with the new tokens instead of flagging the fresh session.
- Elementa unreachable: nothing changes and nobody is notified; the next run tries again.
- The owner is notified (`GamesNotifier`) only on transitions: first refusal ("Session Expired") and recovery ("Session Restored").
- Profiles are **not** synced by the keep-alive (same as the other providers: after login, from the account card, or from the CLI).

The account card shows the shared `SessionStatusTag` ("Session Active" / "Session Expired"); it also turns red once `token_expires_at` is past, since an expired session cannot renew itself. The dashboard of the games site also warns in the last 5 days of the session, which the keep-alive reaches only when it failed for weeks.

---

## 3. Pull tracker

The gacha is called **Revelation** in the game: Repertoire banners give characters, Monologue banners give Motives (weapon-like items), paid with Reactor Crystals. The tracker counts "Revelations" and stores rarity as stars (5/4/3).

### Export format (silver-palace-exporter, `format_version` 2)

Produced by [silver-palace-exporter](https://github.com/an2nin/silver-palace-exporter) (MIT), which reads the history pages the game opens. **No file made by silver-palace-exporter itself has been checked yet**: the importer and its test fixtures follow the exporter's description. The real files imported so far come from [our PowerShell script](#powershell-export-script), which writes the same format (first import on 2026-12-18).

| Part | Content |
| :--- | :--- |
| File | `SilverPalace_<role_id>.json`, one per role, every banner inside |
| Header | `game` (`silver_palace`), `exporter` (`silver-palace-exporter`), `exporter_version` (e.g. `0.2.0`), `format_version` (`2`), `updated_at` (UTC ISO), `region` (may be null), `world_id` (server id, e.g. `978`, may be null), `role_id` (may be null), `lang` (e.g. `c_en`), `banners` |
| Banner | keyed by pool id (`1001`, `1002`, `2001`, `3001`, `4001`, possibly `unknown`): `name` (the `pool_type_name` of its records, may be null), `updated_at`, `last_download_complete`, `count`, `records` |
| Record | the game server's row, unchanged (extra keys may appear): `item_type_name` (e.g. `Character`), `item_name`, `level`, `pool_type_name`, `date` (`Y-m-d H:i:s`, server clock, no offset). No record id. **Newest first**; every pull of a 10-pull shares one `date` |

`level`: 0 = 3★, 1 = 4★, 2 = 4★ rate-up, 3 = 5★, 4 = 5★ rate-up. About 6 months of history are available. New pulls are reported to appear there about one hour later (not checked).

### Banners and pity rules

Each pool id is its own banner group (pity group): a pool id is a kind of banner (a tab of the game's records), shared by all its rotations. The four tabs every player has (`1001`, `1002`, `2001`, `3001`) are listed even without pulls; Debut Performance (`4001`) only once it has pulls, as its tab is no longer shown once its 50 pulls are done (reported by a player). Any other stored pool gets its group from the `pool_type_name` of its newest row. Everything about the kinds lives in `SilverPalaceService` (`BANNER_KINDS`, `POOL_KINDS`, `LISTED_POOLS`) and is resolved at read time only (nothing about it is stored):

1. pool id: `1001` Standard Repertoire, `1002` Standard Monologue, `2001` Limited-Time Repertoire, `3001` Limited-Time Monologue (the game's names for the tabs of its records, seen in a real export on 2026-12-18), `4001` Debut Performance (beginner banner, from the exporter's description). A known pool keeps the game's English name whatever the language of its records. The PowerShell script names the pools in its messages with the same list (`$KnownPools`, kept equal by `SilverPalaceExportScriptTemplateTest`);
2. else English keywords of the name: `Debut` → Debut; `Monologue` → Limited-Time Monologue with `Limited`, else Standard Monologue; `Repertoire` → Limited-Time Repertoire with `Limited`, else Standard Repertoire; `Limited` alone → Limited-Time Repertoire;
3. else default limits (80, no rate-up), named after the records (or "Banner `<id>`").

The `unknown` pool is always labelled as such ("Unknown banner (<name of its records>)", or "Unknown banner"), so that it is never taken for the real pool of the same name; its pity limits still follow the kind read from that name.

| Kind | 5★ base chance | Soft pity (`s_soft_pity`) | 5★ hard pity | Rate-up |
| :--- | :--- | :--- | :--- | :--- |
| Debut Performance | not published | none | 50 | no |
| Standard Repertoire | 0.8% | from the 66th pull, 35.8% on the 79th | 80 | no |
| Standard Monologue | 0.8% | from the 66th pull, 35.8% on the 79th | 80 | no |
| Limited-Time Monologue | 0.4% featured + 0.4% other | featured only, from the 66th pull, 14.4% on the 79th | 80, towards the featured Motive | yes |
| Limited-Time Repertoire (rate-up character) | 0.4% featured + 0.4% other | featured only, from the 66th pull, 30% on the 99th | 100, towards the featured character | yes |

From the game's published drop rates ("Progressive Drop Rates", 2026-12-19), which confirm what the user had checked in game on 2026-12-18:
- the chances and pities above. On the standard banners the chance rises by 2.5% a pull, which gives the published overall 1.8%. On Limited-Time Monologue the featured chance rises by 1% a pull, which gives the published 1.5% featured and 1.75% for any 5★ (the chance of the first 5★ of either kind). On Limited-Time Repertoire a steady rise from the 66th to the 99th pull does not give the published 1.4% / 1.63%, so the shape of that rise is not known; only the first raised pull is kept as data, never a per-pull chance;
- on a limited banner only the featured chance rises, and only the featured item resets it: the featured 5★ and another 5★ start at the same chance (a 50/50 at the base rates), but over a whole cycle about 6 in 7 of the 5★ are the featured item. Nothing is guaranteed after another 5★: the featured item is guaranteed only at the hard pity;
- a 5★ that is not the featured one does not reset that count;
- the count is never reset between banners: it carries over to the next banner of the same kind. A pool id is a tab of the game's records, one per kind (its records carry the kind's name, such as "Limited-Time Repertoire", never the rotation's), so every rotation lands in the same pool and the count goes on. Should a later rotation ever come with a new pool id, its count would start again at 0: check it at the next rotation;
- Standard Repertoire also gives a 5★ Standard Repertoire character of the player's choice once per account, after 200 pulls on it ("Opening Act Curation"). It is a selector, expected not to appear in the records, so the tracker neither counts it nor shows the progress towards it.

The soft pity goes to the pulls page and the card as `s_soft_pity`: the pity of a 5★ is red from there.

The published rates say nothing about 4★. On 108 real pulls of the four record banners, two "4★ or better" are never more than 10 pulls apart, and five times exactly 10.

> ⚠️ **Still open**: the shape of the soft pity rise, and whether a 5★ restarts the 4★ count (`sResetsAPity`, the usual rule).

Implementation (`Service/Pull/SilverPalacePullStatsCalculator`, same JSON shape as the other providers so the shared pulls page and card work unchanged):
- every record is one Revelation; the 4★ pity is the number of pulls since the last 4★ or 5★;
- the 5★ pity is the number of pulls since the last 5★ of the banner group, or, on a limited banner, since its last featured 5★ (level 4): a 5★ of level 3 leaves it running, a 5★ of unknown rate-up resets it. No level 3 has been seen on a limited banner yet;
- the pity of a 5★ is that count when it came; the average 5★ pity is taken over the 5★ that reset it (on a limited banner, the featured ones);
- `is_up`: true for levels 2 and 4; false for levels 1 and 3 only in a banner with a featured item (a lost rate-up), null elsewhere, so a standard banner never shows "0/N UP" on the card;
- items have no id (`item_id` is null): their images are found by name.

### Item catalog and images (`Service/Catalog`, `SpEvernessIconResolver`)

`SpCatalog` is the read side of one cache item (`sp_catalog_v1` in `elementagames.sp_catalog.cache`, no expiry): the name, type, icon and artwork of each character and Motive, by game id. It is never built on demand: until the first `php bin/console elementagames:sp-catalog:update` the pages show initials. The daily `catalog_update` task then keeps it up to date (`SpCatalogUpdater`): the images of the items that come with a game patch are only known through it.

- **Source**: the GraphQL API of [sp.everness.info](https://sp.everness.info), a fan database read from the game files. One request (`SpCatalogBuilder`, client `elementagames.everness.client`) gives every item. The site states no reuse licence and says nothing about the use of its API.
- **Images**: a game asset `/Game/{path}` is served as `https://api.everness.info/sp/{path}.webp`; the catalog stores `{path}`, so no other host is ever read. The files go through the shared pipeline of [`PULL_ITEM_ICONS.md`](../../docs/PULL_ITEM_ICONS.md).

  | Item | Icon (256×256) | Artwork |
  | :--- | :--- | :--- |
  | Character | `CharacterHead/icon_character_head_{id}` | `GachaResultCharacter/T_CharacterPortrait_{id}` (2048×2048) |
  | Motive | `CharacterWeapon/T_Icon_CharacterWeapon_{id}` | `Bg/T_Icon_CharacterWeapon_BG_{id}` (2560×1280) |

- **Match by name**: the game rows have no item id. The catalog holds the English names, so the items of an export in another language keep their initials.
- **Aliases** (`SpCatalog::ALIASES`): Cinderella takes her real name, Ashley, during the story. The source shows that name, and hid it (`<TextMask MaskID="1">`) before 2026-12-27, while the pull records say Cinderella. A later character with two names needs a line there.
- **Shared name**: two Motives are called "The Lucidity Mystery" (`12041002`, `12041003`), one for each look of the protagonist. The pull record cannot tell them apart: the first one is shown.
- **Failed update**: an unreadable answer or an empty list keeps the previous catalog. The command exits with a failure; the scheduled task throws, so Messenger retries it. Items missing from an answer are kept.

### Import (`SilverPalaceHistoryExportImporter`, `PullBackupImportService`)

- Detection: `exporter` = `silver-palace-exporter` (or `websitevaldi-powershell`, [our script](#powershell-export-script)) or `game` = `silver_palace`; a `game` naming another game is refused; `format_version` must be 2 (any other value, or none, is refused with a clear message). One file per upload (5 MB at most, `PullBackupImporterManager::MAX_UPLOAD_BYTES`, shown by the drawer through `max_size_mb`; a real six-month history is well under 1 MB), sent as `file` by the shared import drawer.
- A file whose `role_id` differs from the profile UID, or whose `world_id` differs from the profile server id, is refused at upload and again by the worker (a value missing on either side is not compared).
- **Identity**: `(profile, pool id, date, position in the second)`, position 0 being the most recent record of that second (the first one listed). Positions are counted over the raw records, before unreadable ones are left out, so the next ones keep their slot.
- **Times** are stored exactly as exported (game server time: for a Europe role the player's own clock, UTC+1 in December 2026) in a `wall_clock_datetime_immutable` column, like the other providers' pulls. Should the game ever change the offset of its times, a file exported afterwards would hold the same pulls under other identities.
- A banner whose records are not sorted newest first, or holding a record without a readable date (or a year outside 2000–2099), fails alone (nothing of it is written): the positions of its seconds could not be trusted. So does a banner whose key is not a game pool id (digits, or exactly `unknown`: another key would not fit the column, or would share identities with another spelling, as the column compares case-insensitively) and one with more than 100 records in a single second. A `banners` list instead of an object keyed by pool id refuses the file. Records without a readable name or level (0-4) are left out with a counted warning and keep their slot.
- **Merge, per banner (pool id)**:
  - a new identity is inserted; a stored row of the same identity is rewritten when its item, type, level or banner name differs (the file wins); with the same content nothing is written (not even `imported_at`), so re-importing the same file changes nothing;
  - the file is the whole truth for the period it covers: stored recorded rows it lacks are deleted when they are newer than its **oldest second** and not newer than its newest record. The oldest second is never cleaned (the ~6-month window can cut a 10-pull there, leaving only its most recent records); stored rows older than the file, or newer than it (an old export imported after a newer one), are kept;
  - nothing is deleted for a banner the exporter did not finish downloading (`last_download_complete: false`, or a `count` that does not match its records) or holding unreadable records;
  - the `unknown` pool is a banner of its own, and never the whole truth of a period: it may be a different banner from one file to the next, so it deletes nothing;
  - when a banner is imported under its real pool id, stored `unknown` rows that are the very same records (same second, position, item, type, level and banner name) are deleted, with a warning, so those pulls are not counted twice.
- **Counts**: the shared summary has `imported` (inserted), `updated` and `skipped` (unchanged + unreadable); each banner of the progress also has `unchanged`, `malformed` and `removed`, and removals are listed in the warnings.
- Imports run on the `elementagames_pulls` Messenger transport (`ImportPullsBackupMessage`) inside the profile lock (`elementagames_profile_pulls_<id>`, taken without waiting), with per-banner progress published through `Service/Pull/PullOperationTracker` (Mercure topic of the owner of the profile, `https://games.<domain>/elementagames/users/{userId}/pulls/progress`; status in `elementagames.pull_import_status.cache`).

### PowerShell export script

`resources/scripts/export_silver_palace_pulls.ps1`, served by `PublicPowershellScriptController` and offered by **Import ▾ → Import via PowerShell** on the pulls page (`assets/components/game-profile/PowershellPullImportDrawer.jsx`, registered in `provider.js` for profiles with `supports_pulls`). Step 1 of the drawer explains what the script does, links to it for reading and gives the command (`irm "<url>" | iex`, preceded by switching TLS 1.2 on, as the HoYoverse drawer does). Step 2 is the shared `BackupPullImportDrawer` with the `silver_palace_exporter` importer: the script writes a silver-palace-exporter file, so there is a single importer and a single validation and merge path. The pulls page passes `activeOperation` to provider importer drawers so that this step can follow the import.

**Why a proxy, and why "variant A".** The game opens the history in an embedded Chromium (CEF). Each banner tab loads `GET /gacha/redirect?pool_id=…&role_id=…&world_id=…&region=…&lang=…&ticket=…&sign=…` on `pd-release-<region>-gacha.silverpalacegame.com`. The `ticket` is single use and signed by the game. The answer is the HTML page with `window.GACHA_ACCESS_TOKEN` and `window.GACHA_LIST_URL` inline. The page then reads `GET <GACHA_LIST_URL>?page=&cursor=&t=` with `Authorization: Bearer <token>`. There is one token per banner, and the disk cache is useless because the ticket is already spent. So the token can only be read while the page loads. silver-palace-exporter does this with mitmproxy; the script does the same with Windows and .NET built-ins only.

Variant A (chosen with the user) downloads the pages **in the script, on the player's PC**. Variant B would have sent the tokens to the `elementagames_pulls` worker instead. With variant A the token never leaves the PC, and nothing depends on the token's lifetime or on an IP binding. The script sends nothing to this site.

| Step | What happens |
| :--- | :--- |
| 0. Checks | Windows PowerShell 5.1 or later (checked first, as `#Requires` is not enforced under `iex`). A manual proxy (`ProxyEnable` 1 with a `ProxyServer`, as Clash or v2rayN set in system proxy mode) is detected before anything changes: the PAC takes precedence over it, so while the script runs, programs following the Windows proxy settings (and the script itself) connect directly instead of through it. The script warns and goes on only if the player types Y; `ProxyEnable` and `ProxyServer` are never changed. The helper code compiled by `Add-Type` cannot be replaced in a PowerShell window: the hash of its source is kept in the session (`AppDomain` data), and a run of another version in the same window stops and asks for a new window. |
| 1. Leftovers | An interrupted run is undone first. Our `AutoConfigURL` (`http://127.0.0.1:<port>/websitevaldi-sp.pac`) is replaced by the value saved in `%LOCALAPPDATA%\WebsiteValdi\silver-palace-proxy-state.json` (with its registry kind, `REG_SZ` or `REG_EXPAND_SZ`), or removed. A saved value is also put back over an empty setting, but only if the state file is less than 24 hours old (an unreadable date counts as old). The state file is deleted only once the setting is no longer the temporary one. Certificates with subject `CN=WebsiteValdi Silver Palace temporary proxy` are deleted from `CurrentUser\My` (with their key) and `CurrentUser\Root`; removing one from Root shows a Windows dialog. |
| 2. Certificate | `New-SelfSignedCertificate` in `CurrentUser\My`: SAN `*.silverpalacegame.com` only, RSA 2048, SHA-256, valid 2 hours, non-exportable key, critical basic constraints **CA = false**, EKU server authentication only. The result is checked before use: not a CA (`ca=0` is tried, then `ca=false`) and a SAN naming `silverpalacegame.com`. Its public part is added to `CurrentUser\Root` through `X509Store` (Windows confirmation dialog, announced first; answering No stops the script cleanly). A leaf that is not a CA cannot sign certificates for other sites. |
| 3. Proxy | Inline C# (`Add-Type`) runs a `TcpListener` on `127.0.0.1:<free port>` with a thread per connection (64 at most, 60 s idle timeout). `GET /websitevaldi-sp.pac` returns `PROXY 127.0.0.1:<port>; DIRECT` for `*-gacha.silverpalacegame.com` only, `DIRECT` otherwise. `CONNECT <gacha host>:443` is decrypted with `SslStream` (TLS 1.2, no ALPN, so the browser speaks HTTP/1.1). Each request goes to the real host over a new, normally validated TLS connection: the request line is forwarded byte for byte, so the signed single-use query reaches the server unchanged. It also carries `Accept-Encoding: identity`, no conditional headers and no hop-by-hop headers. The answer is given back with a `Content-Length`. Any other `CONNECT` (another host, or another port) gets `403 Forbidden`: there is no plain tunnel, so the proxy never serves other programs of the PC. Anything else gets 405. Connections beyond the limit get `503 Service Unavailable` (`Connection: close`) instead of a silent close, which could make the browser drop the proxy and go direct. |
| 4. System proxy | Only `HKCU\…\Internet Settings\AutoConfigURL` is set (the previous value is saved in the state file first), followed by `InternetSetOption(SETTINGS_CHANGED, REFRESH)`. `ProxyEnable`/`ProxyServer` are never touched. Windows is then asked which proxy it would use for a gacha page; this check is informational only. |
| 5. Capture | The player starts (or restarts) the game, opens Revelation Records and clicks each banner tab once. The console lists the captured banners and shows counters: PAC reads (the script's own check excluded), game connections, refused handshakes, banner pages, tokens, connections over the limit, with one-time hints for each failure pattern. Enter ends the wait, and so does the 15-minute timeout. |
| 6. Download | First the `AutoConfigURL` is put back, the proxy is stopped and the certificate is removed (second Windows dialog): the download needs none of them. Then each banner is downloaded page by page as the game's own page does (see below), with the User-Agent of the game's own requests. |
| 7. Output | One `SilverPalace_<role_id>.json` per role, UTF-8 without BOM, in the Downloads folder (falls back to `%USERPROFILE%\Downloads`). Explorer opens on the file. |
| 8. Cleanup | In the `finally` of the main `try`, so it also runs on errors and Ctrl+C; on a normal run step 6 already did it all. Ctrl+C is read as a plain key until the cleanup ends, so a second Ctrl+C cannot cut it short. The proxy setting comes first, in one dialog-free call to the helper code (`Cleanup.Restore`: registry, refresh, stop the listener); then the certificate and its key from My, and from Root (Windows dialog). Each step reports what it did, and a failure in one does not stop the others. The state file is deleted only when this run wrote it and the setting is back. **Closing the window** with its X runs a console control handler, armed just before `AutoConfigURL` changes and removed once it is restored, that does the same dialog-free restore and then deletes the state file (a later run must not put the saved setting back over one the player changed since); the certificate then stays until the next run removes it, and expires after 2 hours anyway. |

- **Token → banner**: a token found in the HTML answer of a `/gacha/redirect` request belongs to that request's `pool_id`. When the redirect answers with a 3xx, the token belongs to the next HTML page of that host instead (within 2 minutes). A token seen only on a `get_list` request (its page was not readable) takes the banner of the latest `/gacha/redirect` of that host from the last 2 minutes, and a later page overrides that guess; without any, it is filed under the `unknown` pool, and only the newest such token is downloaded. A banner told only from the latest tab (not from its own page) is saved with `last_download_complete: false`, even when fully downloaded, so the site adds its records and never removes stored ones because of a guess. Tokens and the game's request headers and cookies stay inside the C# code (internal properties): PowerShell never reads them, so their values are never printed (header and cookie names appear in the details file).
- **Download loop**, as the game's own Revelation page pages (its `get_list` calls with `page`, `cursor` and `t`):
  - It starts at page 1 with an empty cursor. The number of pages is `max(1, int(total_page or 1))` of the **first** page, and it loops while `page <= total`.
  - The cursor of page N+1 is the `next_cursor` of page N: a string as it is, numbers and booleans as JavaScript prints them, objects and arrays as compact JSON, and empty when it is missing or null. A missing or empty `next_cursor` is not the end.
  - Each request replays the headers of the game's own latest `get_list` request with that token (the connection headers aside), and sends back the cookies the server sets on the script's requests as a browser would (a deleted cookie is dropped). Without such a request (the token came from a page only), it sends the User-Agent, `Accept`, `Authorization` and `Referer` alone.
  - The banner is **complete** when page 1 has no rows, or the announced last page is read (empty, or without a `next_cursor`).
  - The banner is **incomplete** when:
    - a page before the announced last one comes back empty;
    - the announced last page still has a `next_cursor`;
    - a page still fails after its retries, has `code != 0` (its `desc`, `msg` or `message` is shown), has no `data`, gets an HTTP error or is not JSON;
    - a page has the same rows and the same `next_cursor` as the page before (the game did not move on; rows alone may repeat, as a 10-pull of the same items can be split over two pages);
    - the loop passes 2000 pages.
  - There is a 1 s pause between pages.
  - **What the server does** (seen in the first real runs, 2026-12-18):
    - Pages have 5 rows (`page_size`).
    - `total_page` is right on page 1 only: later pages say 1.
    - `next_cursor` is a numeric string, empty on the last page.
    - No cookie was set or sent: the cookie handling above is a precaution.
    - The first version read `total_page` again on every page, so it stopped after page 2: 10 pulls a banner, marked complete.
  - **Too many requests**: after about 35 list requests in 25 seconds, the game's own included, the server answers HTTP 429.
    - A page that gets a 429, a 5xx or a broken or timed out connection is asked again after 5, 15, 30 and 60 s, or after the `Retry-After` when it is longer (capped at 5 minutes). Other errors (a refused address, a TLS failure) are not retried.
    - After a 429, the pause between pages becomes 2 s, then 3 s, for the rest of the run.
  - **Details file**: `SilverPalace_diagnostics.txt` is saved in the Downloads folder by the cleanup, so a run stopped by an error or Ctrl+C keeps it too. It holds each page sent and the shape of its answer, each failed attempt, and the game's own list requests seen during the capture.
    - A page that comes back empty before the last one also sends again the game's own request for a later page, unchanged but for its time. Rows in that answer mean the script asks differently from the game.
    - Queries show only the values of `page`, `cursor` and `t`; any other value is replaced by its length. Headers and cookies are listed by name only: token and cookie values are never printed or saved. In free text of the server's answers (an error page, a `desc`), any run of 24 or more token characters is hidden, should the server ever echo a token.
  - A pool captured twice is retried with its older token when the newest gives nothing.
  - The keys `ticket, sign, token, access_token, udid, user_id, openid, device_id` are dropped from the rows.
- **File**: `game` `silver_palace`, `exporter` `websitevaldi-powershell`, `exporter_version` (the script's own version, stored as `ps-<version>` on the imported rows), `format_version` 2, `updated_at` (UTC ISO), `region` (the redirect's `region`, else the host's region), `world_id`, `role_id`, `lang`, `banners.<pool_id>`: `name` (the `pool_type_name` of the newest record), `updated_at`, `last_download_complete`, `count`, `records` (the server rows, newest first). A banner that gave nothing at all is left out. The JSON is written by the script's own small reader/writer rather than `ConvertFrom-Json`/`ConvertTo-Json`: integers stay integers, key order is kept, and strings are never turned into dates (PowerShell 7). The output is the same on Windows PowerShell 5.1 and PowerShell 7.
- **Constraints of the template** (checked by `tests/ElementagamesBundle/Resources/SilverPalaceExportScriptTemplateTest`):
  - The C# must compile as C# 5, because Windows PowerShell 5.1 compiles `Add-Type` code with the .NET Framework compiler. It has no interpolation, no `?.`, no `nameof`, no lambdas or expression bodies, no `out var`, and needs no assembly beyond the defaults (no LINQ).
  - The script must run through `iex` without touching the player's session: the whole body is one `& { … }` block, with `Set-StrictMode -Version 2` and `$ErrorActionPreference = 'Stop'` inside it, and there is no `exit`.
  - The file is ASCII only.
  - The changes are made inside the main `try`, and undone in its `finally`, with Ctrl+C read as a key; the state file in the `finally` is deleted only behind `StateFileWritten`; the console close handler is registered and unregistered; the certificate needs its SAN; other `CONNECT` targets get 403.
  - Without a compiler, two extra guards: braces, parentheses and brackets of the C# balance, and every `[WebsiteValdi.SpExport1.X]::Y` and `$status.Prop` the PowerShell code uses is public in the C#.
  - Collections are made with `[System.Collections.Generic.…]::new()`, never `New-Object` (which hands them back wrapped in a PSObject), and `@()` is never applied to an indexed value: Windows PowerShell 5.1 failed on the array operator over a wrapped `List[object]` read from a dictionary with "Argument types do not match" (a bug of its `@()` binder) in the first Windows runs, and the export was then reproduced and checked on Windows PowerShell 5.1 with fake captures and pages. Lists become arrays through `.ToArray()`.
  - An unexpected error prints its script position and stack (script lines and function names only), so that a report from the player points at the line.
- **Placeholders** filled by the controller: `__SCRIPT_URL__` (its own absolute URL), `__SITE_URL__` (the Elementa Games tab), `__EXPORTER_NAME__` (`SilverPalaceHistoryExportImporter::POWERSHELL_EXPORTER`). The URLs must be printable ASCII (anything else is refused), and the characters that could end a PowerShell string or the help block (`' " $ # < >` and the backtick) are percent-encoded.

**Limits**:
- **Checked on one PC so far** (Windows 11, Windows PowerShell 5.1, 2026-12-18): the game's CEF follows a PAC set in `AutoConfigURL` and trusts the self-signed leaf in `CurrentUser\Root`, the download reads every page, and a normal end or Ctrl+C leaves nothing behind. Not checked yet: PowerShell 7, the window closed with its X during a real run, a 429 in a real run, and how long a token lasts. If "game connections" stays at 0 on another PC, its game ignores the PAC; if "refused by the game" goes up while "banner pages" stays at 0, it refuses the certificate.
- If the game was already running when the script started, it may keep its old proxy settings until it is restarted.
- While the script runs, a previous `AutoConfigURL` of the player is replaced (and restored before the download). A manual proxy is bypassed meanwhile (the player is asked first, see step 0); a VPN that routes everything is not affected.
- Closing the window with its X puts the proxy setting back (console control handler) but leaves the certificate until the next run, which cleans up first; it expires after 2 hours, and the header of the script prints a one-line manual cleanup. Logoff and shutdown events do not reach PowerShell (it loads user32), so only the close button is covered.
- Two Windows dialogs (trust, removal) are unavoidable for a user certificate in the Root store. An antivirus may flag a script that does this, or the `irm | iex` pattern.
- **Terms of service and anti-cheat**: the same risk as silver-palace-exporter, which works the same way.

### Endpoints (`ApiGameProfilePullsController`)

Same paths and route names as the other providers (names `elementagames_api_elementagames_game_profiles_pulls_*`), under `/accounts/{account}/gameProfiles/{gameProfile}/pulls`:

| Endpoint | Route name suffix | Notes |
| :--- | :--- | :--- |
| `GET …/pulls/overview` | `pulls_overview` | Known banners and every stored pool, monthly timeline, importer metadata, Mercure topic, running import |
| `GET …/pulls?banner=&rarities=&search=&page=&limit=` | `pulls_list` | Rows of one banner (pool id), newest first; the first banner without `banner`, 400 for an unknown one |
| `POST …/pulls/import-backup` | `pulls_import_backup` | `importer` + one `file`; checked (format, role, server) before it is queued (202), 409 while an import runs |
| `GET …/pulls/operations/{operationId}` | `pulls_operation_status` | Status of an import of this profile (`operationId` is a UUID; anything else is a 404) |
| `GET …/pulls/card` | `pulls_card` | Shareable card (`ElementagamesPullCardBuilder`, also used by the chat `/pulls`, whose banner list holds the configured banners and every pool with stored pulls) |

There are no missing-pulls routes. A profile of another account answers 404, like the other profile routes of the bundle.

The export script is public (no login, like the HoYoverse one): `GET /api/elementagames/pulls/script/powershell` (`elementagames_public_pulls_script_powershell`, `PublicPowershellScriptController`), served as `text/plain; charset=utf-8`, `Content-Disposition: inline`, `X-Content-Type-Options: nosniff`.

---

## 4. Configuration

| Item | Value |
| :--- | :--- |
| Routes | `config/routing.yaml`: host `%games.domain_name%`, prefix `/api/elementagames`, name prefix `elementagames_`; one public route, `GET /api/elementagames/pulls/script/powershell` (`elementagames_public_pulls_script_powershell`, the PowerShell export script, no login) |
| Script template | `resources/scripts/export_silver_palace_pulls.ps1` (placeholders filled by `PublicPowershellScriptController`) |
| Roles | `ROLE_ADMIN_ELEMENTAGAMES → ROLE_USER_ELEMENTAGAMES → ROLE_USER_GAMES` (migration `Version20261218154600`) |
| Tables | `elementagames_account`, `elementagames_game_profile` (migration `Version20261218154519`), `elementagames_pull` (pull tracker, migration `Version20261218164952`) |
| Messenger | transports `elementagames` (scheduled tasks) and `elementagames_pulls` (pull imports) |
| Scheduler | schedule `elementagames` (`ScheduleProvider`, times from `config/packages/games.yaml`, `session_keep_alive` from `config/packages/elementagames.yaml`) |
| Cache pools | `elementagames.auth_session.cache` (10 min), `elementagames.pull_import_status.cache` (1 h), `elementagames.sp_catalog.cache` (no expiry) |
| HTTP clients | inline SDK and gift clients (no logger); `elementagames.everness.client` (item catalog), `elementagames.notices.client` (in-game notices) |
| Logs | channels `elementagames` (`var/log/elementagames.log` in prod) and `elementagames.sp` (`var/log/elementagames-silver-palace.log`) |

### Deployment

1. Run the migrations, then `bin/console cache:pool:clear core.security_hierarchy.cache` (done by `website-deploy.sh`) and grant `ROLE_USER_ELEMENTAGAMES` to the users who need the tab.
2. Supervisor: the `games` and `games-pulls` workers read the `elementagames` and `elementagames_pulls` queues, and the `all` scheduler runs the `elementagames` schedule ([`scripts/supervisor/programs.list`](../../scripts/supervisor/programs.list)); run `sudo scripts/setup-supervisor.sh` again when their lines change (see [Configure Supervisor Services](../../docs/SERVER_SETUP_AND_DEPLOY.md#27-configure-supervisor-services)). Without an `elementagames_pulls` consumer an import stays queued, and blocks new imports of the profile until it is closed after 5 minutes (in development: `bin/console messenger:consume elementagames_pulls -vv`).
3. `bin/console elementagames:task session_keep_alive` queues the keep-alive by hand (`--list` shows the schedule, `--sync` runs it in the command).
4. Run `php bin/console elementagames:sp-catalog:update` once to build the item catalog; the daily `catalog_update` task (06:00) keeps it up to date afterwards. Each update also makes the images of the new items, on the `library` worker.

---

## 5. Design notes

| Decision | Reason |
| :--- | :--- |
| Password login only | The only login of the web SDK that needs nothing from the game. The email code login exists in the SDK but is disabled for Silver Palace (`loginCode: false` in the SDK configuration); it can be added if Elementa enables it. |
| Captcha solved by the user in an iframe | The site never solves or bypasses the captcha: the same widget as the official page runs in the user's browser, and only its ticket is forwarded. |
| One device id per account, reused | Matches what HoYoverse does with its device id: one recognisable entry in the trusted devices, and re-logins without captcha. |
| Redemption history read live, nothing stored | Elementa keeps the full history of the role from every source; a local copy would only miss the codes redeemed elsewhere. |
| Weekly keep-alive, profiles synced by hand | `fetchCurrentToken` is the only call known to extend the session and it leaves a login history row; the role list (which does not) is enough for profiles and runs only when asked. |
| Re-login check on `passportId` | The email can change; the passport id is the account identity. |
| No avatar image | The role list carries an 8-digit `avatarKey` and an empty `headImg`: the profile card shows the game's icon instead, `SilverPalaceService::GAME_ICON`. It is the official site's favicon, linked like Endfield's icon and never copied into the project: a 68×68 JPEG served as `image/x-icon`, which browsers show anyway. The sync stores it, so a profile synced before it existed gets it at its next sync. |
| Pull tracker fed by file imports only | The gacha history page of the game needs a link signed by the game client; only a tool reading it on the player's machine (silver-palace-exporter, or our PowerShell script) can export it. |
| Our PowerShell script downloads on the player's PC (variant A) | The token never leaves the PC and nothing depends on its lifetime or on an IP binding; the script writes a silver-palace-exporter file, so one importer serves both tools. |
| Script built on Windows and .NET built-ins only | Nothing to install (no Python, mitmproxy or executable), and the whole script can be read in the browser before it runs. The certificate is a 2-hour leaf, not a CA; the proxy setting is a PAC that sends only the gacha hosts to it. |
| Identity `(pool id, date, position in the second)` | The game rows have no id and a 10-pull shares one date; positions counted from the newest record stay stable when the 6-month window cuts the oldest records of a second. |
| The file wins over its own period, never beyond | A complete download is the server's full history for that period, so stored rows it lacks were wrong; outside the period, or for an incomplete or partly unreadable banner, nothing proves a stored row wrong. |
| Banner kinds resolved at read time, pity values as data | The name of pool `4001` and part of the pity rules are not verified: changing `SilverPalaceService::BANNER_KINDS`/`POOL_KINDS` fixes every stored pull at once, without a migration. |
| Dedicated, simple stats calculator | Same contract and JSON shape as the other providers' calculators (the shared page and card work unchanged); no missing pulls. On a limited banner the 5★ pity is the count towards the featured item. |
| Pull actions in their own controller | Like the code redemption page: the profile controller stays small, and the routes keep the names of the other providers. |

### Known limitations and open points

- **Server timezones**: only the Europe one is checked (UTC+1 in December 2026, daylight saving time not known yet). Times shown by the game carry no offset; the code redemption history is UTC+8 for every server.
- **Accounts created with Google, Apple or Facebook** need a password set in the Elementa User Center first.
- **One Elementa account on two site users**: each user gets its own device id, and the latest login wins, so the two sessions end each other; the keep-alive then reports "Session Expired" to one of them. Add an Elementa account to one site user only.
- **Undocumented SDK**: constants live in `ElementaSdkClient` and `ElementaEnvelopeCipher` (server key, platform, header values) and may change with an SDK update. Automated account access may be against the game terms of service: the bundle limits itself to login, the weekly keep-alive and the on-demand role list for the user's own account.
- **Captcha from another IP**: the production server egresses on the same public IP as development, so the captcha behaviour seen in development should apply.
- **Pull export format**: implemented from the exporter's description. The real files imported so far come from our PowerShell script. To confirm on the first file of silver-palace-exporter itself: the header keys, that records are newest first and that a 10-pull shares one second, the `level` values (and other `item_type_name` values), whether an incomplete download always misses the oldest pages, the time zone of `date` (server time: the player's clock on a Europe role, unlike the UTC+8 code history), and how often the `unknown` pool occurs (its records move to their real pool when a later file has them there).
- **Pity rules**: the shape of the soft pity rise and whether a 5★ restarts the 4★ count still open; a new pool id for a later rotation would restart its count (see [§3](#banners-and-pity-rules)); keyword matching of banner names (pool ids other than the five known ones) is English only.
- **History window**: the game keeps about 6 months; export at least every few months (the pulls import reminder tells after 30 days, or the ones chosen in the profile).

### Possible future work

- Missing pulls (manual 5★, declared pity) through the shared `ManualPullGuard`/`PullGapPlanner`, as the other providers.
- Dates and featured items of each banner, if irminsul.gg (the source of the other games) adds Silver Palace.
- Item images for the exports in other languages: the API of sp.everness.info has the names in 12 languages.

---

## 6. Testing

`tests/ElementagamesBundle/`: PowerShell export script (served template and its placeholders; static checks of the template: C# 5 syntax and balance, public members used by PowerShell, cleanup in the `finally` with Ctrl+C read as a key, state file guard, console close handler, SAN check, 403 for other tunnels, no `exit`, ASCII, token kept internal), pull tracker (importer: format detection including the script's exporter name, role/server checks, positions in a 10-pull, newest-first order, unreadable records and dates, `unknown` pool; import service against an in-memory pull table: idempotent re-import, merge rule, oldest second, incomplete and partly unreadable banners; stats calculator and banner kinds; endpoints, handler and card builder, with `Fixtures/SilverPalaceExportFixture` written from the exporter's description), item catalog (`Fixtures/SpCatalogFixture`: update, unusable answers, images by name, daily task), envelope cipher and SDK client against a `MockHttpClient` playing the server with its own key pair (payloads, headers, error codes), auth flows (captcha session, device id reuse, passport mismatch, fallback tickets), profile sync, gift client (payloads, `-19`, `-3`, refusals, outages, history rows) and redemption service/endpoints, keep-alive service and handler (outage, refusal, re-login during the call, notifications on transitions), status provider, normalizer, captcha frame, commands. Shared wiring is covered in `tests/GamesBundle/` (routes, owner voter and routes, encrypted columns, task commands, profile providers and slugs, wall-clock pull dates, pull operation tracker, card action and chat card builder).
