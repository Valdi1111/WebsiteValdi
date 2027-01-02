# Pull Item Icons & Image Caching Architecture

This guide documents the shared **Pull Item Icon** resolution and caching pipeline implemented in `GamesBundle` and consumed by `HoyoverseBundle`, `GryphlineBundle`, `PerfectworldBundle`, `KurogamesBundle` and `ElementagamesBundle`: the round thumbnails of the pulls tracker (`icon_url`) and their click-to-zoom preview with the item's full artwork (`preview_url`).

---

## 1. Architecture Overview

Pull records stored in the database (`HoyoversePull`, `GryphlinePull`, `PerfectworldPull`, `KurogamesPull`, `ElementagamesPull`) do not persist remote CDN image URLs. The `operations_async` worker makes the local images (**LiipImagine**) of every item of the catalogs after each update of a catalog, and the backend gives the URL of an image only once it is there:

```text
Update of a catalog (daily task at 06:00, or the command of the game)
  └─ PullImageWarmup::start($gameBiz)
       └─ WarmUpPullImagesMessage on the operations_async worker, a minute for each message
            ├─ PullItemIconResolverManager::getCatalogItems($gameBiz), then the items of the stored pulls
            └─ For each item without its images, LiipImagine makes them:
                 ├─ games_pull_item_icon: PullItemIconBinaryLoader downloads the first icon URL of the resolvers that
                 │    answers (games.pull_icon_fetch.client), resized to 128×128 (WebP, quality 100)
                 └─ games_pull_item_preview: PullItemPreviewBinaryLoader downloads the artwork. Only when there is none
                      (no URL, or every URL answered 404/410) it falls back to the icon candidates. A timeout/5xx throws
                      NotLoadableException, and the next update tries again. The transparent borders are trimmed (filter
                      "trim"), and the image is at most 1024 px (WebP, quality 85)

API Request (/pulls/overview, /pulls or /timeline)
  └─ PullItemIconUrlBuilder::enrichPullRows($gameService, $rows)
       ├─ PullItemIconPathCodec::encode($gameBiz, PullItemIconQuery)   (one path per item, shared by both URLs)
       └─ icon_url and preview_url: CacheManager::getBrowserPath(), or null for an image that is not there

Browser: files served directly from public/media/cache/games_pull_item_icon/ and games_pull_item_preview/
```

### Design Principles
- **Game-agnostic resolvers (`PullItemIconResolverInterface`)**: Each resolver represents an **external CDN/API provider** (not a game). It declares which game services it supports along with a priority weight, and receives the target `$gameService` as an argument.
- **Multi-provider priority & fallback**: Multiple resolvers can declare support for the same game service with different priorities. `PullItemIconResolverManager` orders them by descending priority, and `PullItemIconBinaryLoader` tries each candidate URL until a valid image (`HTTP 200`, `image/*`) is downloaded.
- **Optional artwork (`PullItemPreviewResolverInterface`)**: a resolver that also knows the full artwork of an item (gacha splash, portrait, weapon art) implements this extension of the icon interface. Items without artwork preview their icon source.
- **Never cache a fallback by accident**: LiipImagine keeps whatever a data loader returns for good, so the preview falls back to the icon only on a definitive absence of artwork; transient failures leave the preview unresolved.
- **No page waits for a CDN**: LiipImagine would make a missing image when the browser asks for it, and keep a PHP-FPM process busy with the download. There are 5 of them for every site, so there is no URL before the image, as for the covers of the books and the manga. The share card takes only the icons that are there too.

---

## 2. `GamesBundle` Components

| Component | Path | Responsibility |
| :--- | :--- | :--- |
| **`PullItemIconQuery`** | `src/GamesBundle/src/Model/Game/PullItemIconQuery.php` | Immutable lookup DTO (`itemId`, `name`, `itemType`, `rarity`) with `fromPullRow()` helper. |
| **`PullItemIconResolverInterface`** | `src/GamesBundle/src/Model/Game/PullItemIconResolverInterface.php` | Contract for external icon providers (`getSupportedGameServices()`, `resolveUrl()`, and `getCatalogItems()`, the items whose images are made ahead of time). |
| **`PullItemPreviewResolverInterface`** | `src/GamesBundle/src/Model/Game/PullItemPreviewResolverInterface.php` | Optional extension for providers that know the full artwork (`resolvePreviewUrl()`, null when the item has none). |
| **`GamesBundle::loadExtension()`** | `src/GamesBundle/GamesBundle.php` | Registers autoconfiguration tag `games.pull_item_icon_resolver` on `PullItemIconResolverInterface`. |
| **`PullItemIconResolverManager`** | `src/GamesBundle/src/Service/PullItemIconResolverManager.php` | Collects tagged resolvers via `#[AutowireIterator('games.pull_item_icon_resolver')]`, indexes them by game service FQCN and `gameBiz`, sorts by descending priority, and produces candidate URL lists (icons: `resolveCandidateUrlsByGameBiz()`, artwork: `resolvePreviewCandidateUrlsByGameBiz()`). |
| **`PullItemIconPathCodec`** | `src/GamesBundle/src/Service/PullItemIconPathCodec.php` | Encodes/decodes URL-safe relative paths without exposing raw external URLs (`{gameBiz}/id/{type}/{itemId}.webp` or `{gameBiz}/name/{type}/{base64url(name)}.webp`). |
| **`PullItemIconUrlBuilder`** | `src/GamesBundle/src/Service/PullItemIconUrlBuilder.php` | Builds browser URLs via `CacheManager` and provides `enrichPullRows()` for API controllers (`icon_url` + `preview_url`; both null for filler rows and for bonus entries without `item_id`). |
| **`AbstractPullItemImageLoader`** | `src/GamesBundle/src/Service/AbstractPullItemImageLoader.php` | Base LiipImagine data loader: decodes the path and downloads the first candidate answering with an image (`Binary`), telling whether every candidate was missing (404/410). |
| **`PullItemIconBinaryLoader`** | `src/GamesBundle/src/Service/PullItemIconBinaryLoader.php` | Data loader `games.pull_item_icon_loader`: the icon candidates (or `NotLoadableException`). |
| **`PullItemPreviewBinaryLoader`** | `src/GamesBundle/src/Service/PullItemPreviewBinaryLoader.php` | Data loader `games.pull_item_preview_loader`: the artwork candidates, then the icon ones only when the item has no artwork. |
| **`TrimFilterLoader`** (CoreBundle) | `src/CoreBundle/src/Service/TrimFilterLoader.php` | LiipImagine filter `trim` (option `threshold`, the opacity up to which a pixel counts as transparent, default 0.05): removes the transparent borders, including the nearly invisible haze many artworks spread over their canvas (imagick driver, images with an alpha channel only). |
| **`PullImageWarmup`** | `src/GamesBundle/src/Service/PullImageWarmup.php` | Makes the images that are not there, of the items of the catalogs and of the stored pulls. Every update of a catalog starts it (`WarmUpPullImagesMessage`, on `operations_async`). |
| **`PullIconsWarmupCommand`** | `src/GamesBundle/src/Command/PullIconsWarmupCommand.php` | `games:pulls:warmup-icons`: the same by hand, until the end (see §6). |
| **`PullIconResolversCommand`** | `src/GamesBundle/src/Command/PullIconResolversCommand.php` | CLI diagnostic tool (`games:pulls:icon-resolvers`) to inspect the resolved icon and artwork URLs and test CDN responses. |

### Path Encoding Rules (`PullItemIconPathCodec`)
- When `itemId` is present and matches `^[A-Za-z0-9_-]+$` (HSR, ZZZ, Endfield, Neverness to Everness, Wuthering Waves):
  - `{gameBiz}/id/{typeSlug}/{itemId}.webp` (e.g. `hkrpg_global/id/character/1001.webp`)
- When `itemId` is empty (Genshin Impact gacha logs and Silver Palace records, which have no item id) and `name` is present:
  - `{gameBiz}/name/{typeSlug}/{base64url(name)}.webp` (e.g. `hk4e_global/name/character/S2VxaW5n.webp`)
- The type is `character` or `weapon` for every game, whatever the source calls it (`Agents`, `char`, `resonator`; `Light Cone`, `W-Engines`, `arc`, `motive`), and the id is in lower case. So an item has one image, asked for by the pulls, the timeline or the catalog. The other types stay as they are (`bangboo`, `cosmetic`, `item`).

### LiipImagine & HTTP Client Configuration
- `src/GamesBundle/config/packages/liip_imagine.yaml`:
  - Filter set **`games_pull_item_icon`**:
    - `data_loader: games.pull_item_icon_loader`
    - `format: webp`
    - `quality: 100`
    - `thumbnail: { size: [128, 128], mode: inset, allow_upscale: false }`
  - Filter set **`games_pull_item_preview`**:
    - `data_loader: games.pull_item_preview_loader`
    - `format: webp`
    - `quality: 85`
    - `trim: { threshold: 0.05 }`, then `thumbnail: { size: [1024, 1024], mode: inset, allow_upscale: false }`
  - Cached files are stored under `public/media/cache/games_pull_item_icon/` and `public/media/cache/games_pull_item_preview/`.
- `src/GamesBundle/config/packages/framework.yaml`:
  - Scoped HTTP client **`games.pull_icon_fetch.client`** (`scope: 'https://.*'`, `timeout: 8`, `retry_failed.max_retries: 1`).

---

## 3. Concrete External Providers

| Provider | Bundle | Supported Game Services (`priority`) | Strategy & Upstream CDN |
| :--- | :--- | :--- | :--- |
| **`NanokaIconResolver`** | `HoyoverseBundle` | `ZenlessZoneZeroService::class => 100`<br>`HonkaiStarRailService::class => 100`<br>`GenshinImpactService::class => 100` | **ZZZ**: `manifest.json` (`zzz.live`) + `zzz/{ver}/{character\|weapon\|bangboo}.json` (`IconRole*` → `IconRoleCircle*` for agents) → `https://static.nanoka.cc/assets/zzz/{icon}.webp`<br>**HSR**: `https://static.nanoka.cc/assets/hsr/avatarroundicon/{itemId}.webp` (characters) & `lightconemediumicon/{itemId}.webp` (light cones)<br>**Genshin**: `manifest.json` (`gi.live`) + `gi/{ver}/{character\|weapon}.json` normalized English name lookup → `https://static.nanoka.cc/assets/gi/{icon}.webp` |
| **`AkeDataIconResolver`** | `GryphlineBundle` | `ArknightsEndfieldService::class => 100` | **Endfield**: catalog built by `gryphline:ake-catalog:update` from AkeData (`AkeCatalog`), with the images listed in `asset-sync-index.json` → `charremoteicon/icon_{charId}` (operators) and `itemicon/{iconId}` with `gachaweapon/` fallback (weapons, `iconId` from `ItemTable.json`) → `https://data.akedata.wiki/public/images/{path}`. The resolver never calls the network: no catalog or an unknown item gives no image |
| **`NteAssetsIconResolver`** | `PerfectworldBundle` | `NevernessToEvernessService::class => 100` | **Neverness to Everness**: compact catalog built by `perfectworld:nte-catalog:update` from the Waifus-Grace/NTE_Assets tables (`ItemIcon.AssetPathName` → PNG path) → `https://raw.githubusercontent.com/Waifus-Grace/NTE_Assets/{sha}/{iconPath}` |
| **`WwNanokaIconResolver`** | `KurogamesBundle` | `WutheringWavesService::class => 100` | **Wuthering Waves**: catalog built by `kurogames:ww-catalog:update` from the nanoka `ww/{version}/{character\|weapon}.json` lists (`WwCatalog`, items matched by game id = `resourceId` of the convene records). A game asset `/Game/Aki/UI/{path}.{object}` is served as `https://static.nanoka.cc/assets/ww/{path}.webp`. Resonators: the round head icon (`IconRoleHead256/T_IconRoleHead256_*` → `IconRoleHeadCircle256/T_IconRoleHeadCircle256_*`, 256 px); weapons: their `icon` (256 px). The resolver never calls the network: no catalog or an unknown item gives no image |
| **`SpEvernessIconResolver`** | `ElementagamesBundle` | `SilverPalaceService::class => 100` | **Silver Palace**: catalog built by `elementagames:sp-catalog:update` from the GraphQL API of sp.everness.info (`SpCatalog`, items matched by English name: the records have no item id). A game asset `/Game/{path}` is served as `https://api.everness.info/sp/{path}.webp`. The resolver never calls the network: no catalog or an unknown item gives no image |

### Full artwork (`preview_url`)

Every provider implements `PullItemPreviewResolverInterface`. Previews show the source below, trimmed and at most 1024 px; the items marked "icon" have no artwork and preview their icon source.

| Game | Artwork | Without artwork (icon) |
| :--- | :--- | :--- |
| **Genshin Impact** | characters `UI_AvatarIcon_X` → `gi/UI_Gacha_AvatarImg_X` (wish splash, 2048×1024); weapons of the five standard classes `UI_EquipIcon_X` → `gi/UI_Gacha_EquipIcon_X` (512×1024) | other weapon icon classes and templated `_{0}` icons; `Claymore_LoliFriend` (404) |
| **Honkai: Star Rail** | characters `hsr/avatardrawcard/{id}` (2048×2048), light cones `hsr/lightconemaxfigures/{id}` (904×1260) | — |
| **Zenless Zone Zero** | agents `IconRoleCircle{n}` → `zzz/IconRole{n}` (portrait) | W-Engines (400×400 icon is the largest), Bangboos |
| **Arknights: Endfield** | operators `characterportrait/{charId}` (2048×2048), weapons `gachaweapon/{iconId}` (1024×2048), only for files listed in `asset-sync-index.json` | — |
| **Neverness to Everness** | catalog `preview_path`: the `DataTable/Gacha/GachaIllustrate.json` image when it differs from the icon (character gacha splash or outfit art, 1024×1024; some cosmetics), else for an Arc `UI_Icon/Fork/1024/{name}` | items without illustration; 3 Arcs without a 1024 file (404). Needs a catalog rebuilt by `perfectworld:nte-catalog:update` |
| **Wuthering Waves** | resonators: catalog `preview` path, the `portrait` of the original skin (lowest `sort_index`) from the nanoka detail file `ww/{version}/en/character/{id}.json` (splash art, 2048×2032 on a transparent background) → `https://static.nanoka.cc/assets/ww/{path}.webp` | weapons (the 256 px icon is the largest); a resonator whose detail file could not be read has no preview until the next `kurogames:ww-catalog:update` (the page then previews its icon) |
| **Silver Palace** | characters `GachaResultCharacter/T_CharacterPortrait_{id}` (2048×2048), Motives `Bg/T_Icon_CharacterWeapon_BG_{id}` (2560×1280) | — |

### Catalog Caching & Resilience
`NanokaIconResolver` uses a dedicated Symfony filesystem cache pool (`hoyoverse.item_icons.cache`, 24-hour TTL), read again by the daily update of the banner catalogs (`NanokaCatalogService::refresh()`; a list that cannot be read leaves the stored one); `AkeDataIconResolver`, `NteAssetsIconResolver`, `WwNanokaIconResolver` and `SpEvernessIconResolver` read the catalog their bundle builds (no expiry, never built on demand) and need none of the following:
- **Stampede protection**: `CacheInterface::get()` locks concurrent catalog builds.
- **Compact indices**: Only normalized lookup maps (e.g. `[id => iconPath]` / `[normalizedName => icon]`) are cached rather than full upstream JSON payloads.
- **Short negative backoff**: Failed upstream catalog requests are cached for `300s` (`5m`) so an external outage does not stall every lookup.

---

## 4. Backend & Frontend Integration

### Backend (Repositories & Controllers)
- The pity calculators ([`HoyoversePullStatsCalculator`](../src/HoyoverseBundle/src/Service/Pull/HoyoversePullStatsCalculator.php), [`GryphlinePullStatsCalculator`](../src/GryphlineBundle/src/Service/Pull/GryphlinePullStatsCalculator.php), [`PerfectworldPullStatsCalculator`](../src/PerfectworldBundle/src/Service/Pull/PerfectworldPullStatsCalculator.php), [`KurogamesPullStatsCalculator`](../src/KurogamesBundle/src/Service/Pull/KurogamesPullStatsCalculator.php)) include `'item_id'` in each `recent_s_pulls` entry.
- The `ApiGameProfilesController` classes enrich `recent_s_pulls` (in `/pulls/overview`) and paginated `items` (in `/pulls`) via `PullItemIconUrlBuilder::enrichPullRows($gameService, ...)`, appending `'icon_url'` and `'preview_url'` (also to `oldest_s`, `pools[].featured` and the manual pull suggestions). Filler rows (`origin = filler`, the "?" placeholders of missing pulls) and bonus entries without an item (Endfield Headhunting Dossier) get both URLs `null` without a resolver lookup, and so does an image that is not made yet.
- `UserTimeline` (`GET /api/timeline`) does the same for the items of the banners, which it knows by game and not by game service: `enrichPullRowsByGameBiz($gameBiz, ...)`. Endfield and Neverness to Everness find the id by name in their catalogs (`findByName()`); an item that the catalog does not have yet shows its initials.

### Frontend (React / Ant Design)
All item images go through **`PullItemImage`** (`src/GamesBundle/assets/components/pulls/PullItemImage.jsx`, with the shared `getInitials()`): a round image with a silent monogram fallback (no icon or `onError`), or the "?" placeholder of unknown pulls. When the image is shown it is an antd `Image` whose preview opens `preview_url` (else `icon_url`) on click, downloaded only when opened; the default hover cover is disabled (`preview.cover: false`).
- **`PullsRecentBadge`** (`PullsBannerCard.jsx`): `52×52` inner circle, with the pity border and the UP / free / pity badges around it.
- **`PullItemThumbnail`** (`PullsBannerDetail.jsx`): `32×32`, rows of the pulls table and featured items of the banners table.
- **`SuggestionLabel`** (`ManualSPullDrawer.jsx`): `24×24`, without preview (a click selects the option).
- Images inside a `Tooltip` use `usePreviewTooltip()`, which keeps the tooltip closed while the preview is open and not stuck open after it closes (a tap on touch devices opens both).

The game profile avatar (square, `profile.icon_url`, no preview) is the separate `GameProfileAvatar` component (`game-profile/GameProfileAvatar.jsx`).

---

## 5. Adding a New Provider or Game

1. Implement `App\GamesBundle\Model\Game\PullItemIconResolverInterface` in any bundle:
   ```php
   public static function getSupportedGameServices(): array
   {
       return [
           MyNewGameService::class => 100,
       ];
   }
   ```
2. Make sure the target game service exposes `public static function getGameBiz(): string`.
3. List the items of the game in `getCatalogItems()`, with the id, the name and the type that the pulls have: the path of the image comes from them. Call `PullImageWarmup::start()` at the end of the update of the catalog.
4. Register the service in Symfony DI (autoconfiguration automatically applies the `games.pull_item_icon_resolver` tag).
5. If the game needs catalog lookups, configure a dedicated HTTP client and cache pool with `CacheInterface::get()` stampede protection.
6. If the provider also has the full artwork of the items, implement `PullItemPreviewResolverInterface` instead (it extends the icon interface) and return `null` from `resolvePreviewUrl()` for the items without one: their preview shows the icon source.

---

## 6. Diagnostics & Cache Management

- **List registered resolvers**:
  ```bash
  php bin/console debug:container --tag=games.pull_item_icon_resolver
  ```
- **Test URL resolution and live CDN responses**:
  ```bash
  php bin/console games:pulls:icon-resolvers -g hkrpg_global --id=1001 -t Character --check-http
  php bin/console games:pulls:icon-resolvers -g nap_global --id=1011 -t Agents --check-http
  php bin/console games:pulls:icon-resolvers -g hk4e_global --name="Keqing" -t Character --check-http
  php bin/console games:pulls:icon-resolvers -g endfield --id=chr_0004_pelica -t char --check-http
  php bin/console games:pulls:icon-resolvers -g wuwa --id=<resourceId> -t resonator --check-http
  php bin/console games:pulls:icon-resolvers -g sp --name="Cinderella" -t Character --check-http
  ```
- **Generate the images by hand**, e.g. after a cache clear: the next update of the catalogs does it too, at 06:00.
  ```bash
  php bin/console games:pulls:warmup-icons
  php bin/console games:pulls:warmup-icons --filter=games_pull_item_icon --game=endfield
  ```
  - The items are the ones of the catalogs (`getCatalogItems()` of the resolvers) and the distinct ones of the stored pulls of every profile. Of the catalog of Neverness to Everness only the characters, the Arcs and what has an illustration: the other 2,000 entries are materials. The pulls of Genshin Impact have a name and no id, so its images are made by name, and for the 5★ by id too, for the ones that are added by hand.
  - Both filters by default (`--filter` can be repeated), every game or the one of `--game=<gameBiz>`. The images already cached are left alone and counted apart; `--force` generates them again.
  - The images are downloaded one at a time. One that cannot be generated does not stop the others: it is listed at the end, nothing is cached for it, and the exit code is a failure. Some items of the catalogs have no image in the source, and a manual pull with a name typed by hand has none when the name matches no item.
  - On 2027-01-01 the 1,655 paths gave 3,242 images, 160 MB. One worker of the development machine needs 9 minutes for all of them. 34 paths have no image in the source, almost all of them weapons of Genshin Impact that no banner gives.
  - The command writes in `public/media/cache/` as whoever runs it: on production run it as the deploy user, a member of `www-data` ([BooksBundle README §4.8](../src/BooksBundle/README.md#48-making-the-images-of-the-covers-bookscoverswarmup) has the details). The deploy does not run it.
- **Clear cached pull item thumbnails / previews** (the pages show initials until they are made again):
  ```bash
  php bin/console liip:imagine:cache:remove --filter=games_pull_item_icon
  php bin/console liip:imagine:cache:remove --filter=games_pull_item_preview
  ```
