# Mercure authorization: one cookie for the whole site

The pages receive live updates through **private** Mercure updates (Server-Sent Events from the hub on `mercure.<domain>`):
- the Books library lists, and the covers of the Books, as they are made;
- the pull imports of the game providers;
- the Anime downloads (changes, progress, failures);
- the long operations of a site, for the icon of its header (Anime, Books, Manga and Videos);
- the covers of the Manga, as they are made.

To receive a private update, the browser sends the hub a JWT listing the topics it may receive: the `__Secure-mercure_access_token` cookie. This guide explains how the site builds that cookie, how the pages keep it valid, and what the hub must support.

## 1. Why one cookie

- **The cookie is shared.** The hub lives on its own subdomain, so the cookie belongs to the parent domain (`.valdi.ovh`, `.valdi.wip` on dev) and is shared by every site: `anime.`, `books.`, `games.`, `manga.`, `videos.`.
- **Partial cookies stole access.** Until this change, each API route set a cookie with only its own topic. Opening a Books list replaced the cookie that a games tab was using: the games tab kept receiving until its connection dropped, then the hub refused it.
- **One hour.** The cookie also expired after one hour, and an `EventSource` refused by the hub never retries.

Now every place that sets the cookie sets the same full cookie: every topic the user may receive, from every bundle.

## 2. The topics (`MercureTopicProviderInterface`)

Each bundle declares its topics in a service implementing `App\CoreBundle\Service\Mercure\MercureTopicProviderInterface`. Every implementation is collected automatically (tag `core.mercure_topic_provider`).

`topicsFor(User $user, array $roles)` returns the exact topics of the user. `$roles` includes the inherited roles.

**The rules for a provider:**
- **Only what the API gives:** its own role check, and for per-user data only the user's own.
- **A few topics, never one per item:** one that every update of the bundle carries, or one per user. The hub delivers a private update when the cookie holds **at least one** of the topics of the update, so a common topic opens every list without naming them. The cookie must keep the same small size whatever the user owns, so that it never grows past what a browser accepts (4 KB).

| Provider | Role | Topics |
| :--- | :--- | :--- |
| `BooksBundle\Service\BooksTopicProvider` | `ROLE_USER_BOOKS` | `https://books.valdi.ovh/libraries`: the changes of the books of every library (every reader may read every library), and the covers that were made |
| `AnimeBundle\Service\Live\AnimeTopicProvider` | `ROLE_USER_ANIME`, and `ROLE_ADMIN_ANIME` for the failures | `https://anime.valdi.ovh/downloads` (changes and progress of the downloads) and `https://anime.valdi.ovh/downloads/failures` (downloads that gave up) |
| `MangaBundle\Service\Live\MangaTopicProvider` | `ROLE_USER_MANGA` | `https://manga.valdi.ovh/changes` (the covers that were made) |
| `CoreBundle\Service\Activity\ActivityTopicProvider` | `ROLE_ADMIN_ANIME`, `ROLE_ADMIN_BOOKS`, `ROLE_ADMIN_MANGA`, `ROLE_ADMIN_VIDEOS` | `https://<site>.valdi.ovh/operations`, one for each site: how far the operations of the worker are ([guide](../Activity/README.md)) |
| `GryphlineBundle`, `HoyoverseBundle`, `PerfectworldBundle`, `ElementagamesBundle`, `KurogamesBundle` `Service\Pull\PullTopicProvider` (`GamesBundle\Service\AbstractPullTopicProvider`) | The provider's role (`games.providers`) | `https://<games domain>/<provider>/users/<user id>/pulls/progress`: one per user, whatever the number of profiles. The tracker publishes the operations of every profile on the topic of its owner, and the pulls page keeps those of its profile |

Topics are identifiers for the hub only. Anime, Books, Manga and Videos keep the production host on dev too, and repeat their topics in their JS.

## 3. Setting the cookie (`MercureCookie`)

`App\CoreBundle\Service\Mercure\MercureCookie::set(Request)` sets the cookie for the logged-in user on the response, and returns the topics granted.

**What it puts in the cookie:**
- the topics of every provider, for the user's roles. A provider that throws is left out and logged;
- an expiry `LIFETIME` (3600 s) from now. The JWT `exp` and the cookie expire together.

**Special cases:**
- **No topic:** the cookie is cleared, and `set()` returns `[]`.
- **No cookie, `null`:**
  - nobody is logged in;
  - a request with an API token (`Authorization: Bearer`, a script);
  - any error, for example a hub on another domain or a hub without a JWT factory. The error is logged, and **it never breaks the page**.
- **Once per request:** a second call in the same request returns the first result and does not build the cookie again. `Authorization` throws when one request both sets and clears the cookie.

**Who sets it:**

| Where | When |
| :--- | :--- |
| `IndexController` of Anime, Books, Games, Manga and Videos | Every page load |
| `GET …/pulls/overview` of the game providers | Before the pulls page subscribes: a role granted a moment ago needs its topic at once. When the topic is not in the cookie (no cookie could be set), the route answers `mercure_topic: null` and the page polls |
| `POST /api/mercure/refresh` (`ApiMercureController`) | By the pages, before the cookie expires and when the hub refuses a connection (§5). On every host. JSON route: `{count}` (0: no topic, the cookie is cleared, the page stops subscribing), 401 without session (never a redirect to the login page), 503 when the cookie could not be set, 400 with an API token |
| MercureBundle (`clear_cookie_on_logout`, on by default) | Clears the cookie at logout |

The Books list routes no longer set it: the page load and the renewals are enough.

## 4. The hub

The site speaks the Mercure protocol **1.0**: the hub must be **1.x**. A 0.x hub answers 401 to every publish and every subscription.

**What the hub checks in a token**, made by `config/packages/mercure.yaml` on one side and accepted by the `mercure {}` block of the `Caddyfile` on the other:

| Claim | Symfony | Hub |
| :--- | :--- | :--- |
| `iss` | `https://<domain>` (`DOMAIN_NAME`) | the identifier of the `issuer` block |
| signature | `MERCURE_JWT_SECRET`, HS256 | `publisher { jwt … }` and `subscriber { jwt … }` of the `issuer` block |
| `aud` | `MERCURE_PUBLIC_URL`, plus `MERCURE_URL` when publishing | `resource_identifier` |
| `authorization_details` | `*` when publishing, the topics of §2 in the cookie | the topics of the request |

**The cookie name** is the default of the hub, `__Secure-mercure_access_token`. It is written in `mercure.yaml`, because in debug mode the bundle uses a name without the prefix. A browser keeps a `__Secure-` cookie only from an HTTPS site.

**`protocol_version_compatibility 8`** makes a 1.x hub accept the 0.x clients too. The site does not need it.

`docs/SERVER_SETUP_AND_DEPLOY.md` §3.3 explains how to move a server from a 0.x hub, or from the compatibility mode.

## 5. The pages (`useMercureSubscription`)

`@CoreBundle/components/mercure/useMercureSubscription` opens one `EventSource` for the topics of a page and keeps it alive. The renewal (`mercureAuthorization.js`) is shared by every subscription of the page, and concurrent renewals share one request.

**Reconnections:**
- **Native first:** a dropped connection, or the hub rotating it (about every 10 minutes, and at the JWT expiry), is reconnected by the browser itself with `Last-Event-ID`, so no update is lost. The hook only renews the cookie in the background.
- **Refused connection** (expired cookie): the hook renews the cookie and opens a new `EventSource`, after 1, 2, 5, 10 then 30 s. It stops when the renewal answers 401 or "no topic".
- **Resync:** after a reconnection the hook calls `onReconnect`, so the page reloads what it may have missed.

**Keep-alive:** while a subscription is open or retrying, the cookie is renewed when more than 50 minutes passed since the last renewal (the page load counts as one). The hook checks the elapsed time every minute, and also when the tab becomes visible again.

**Renewals:** while the browser retries on its own, the cookie is renewed once per disconnection, not at every failed retry. A hub rotation therefore costs one renewal, plus one resync of the page.

**Polling:** the hook returns `connected`. Three things have a polling fallback, and poll while it is false: the game pulls (also when they got no topic), the panel of the operations ([guide](../Activity/README.md#3-the-live-updates)) and the running counter of Anime ([guide](../../../../AnimeBundle/README.md#411-live-downloads-mercure)). An open stream can still be silent (§7), so all three also read while it is open, less often: the game pulls read a running operation that got no update for 15 s.

**Users:**
- the games: `usePullOperationProgress`;
- Anime, Books and Manga: `LiveProvider` (CoreBundle), one connection for all the components of a page (see their READMEs: "Live downloads", "Lists and real-time updates", "Live updates");
- Videos: `LiveProvider` for the admins only, who have the panel of the operations. The other users have no topic there, and open no connection.

## 6. Publishing

The publishers inject `HubInterface`. The hub publishes through the HTTP client `mercure.client` (`config/packages/mercure.yaml`): 2 s without data, 3 s in all. The default client waits for the socket timeout, so a hub that hangs held a web request or an import for a minute.

The publishers are:
- the Books `BookUpdatePublisher`;
- the pull operation trackers of the game providers;
- the Anime `DownloadEventPublisher`;
- the Manga `LivePublisher` (the covers);
- `ActivityPublisher` (the operations).

All of them catch and log the errors: a failed publish never fails the operation, whose change is already saved.

## 7. Limits

- **Silence, not an error:** a cookie without a topic does not make the hub refuse the connection. That topic simply never arrives:
  - the game overview tells the page when its topic is missing, and the page polls;
  - a later cookie can still lose it (a removed role): the game pulls notice the silence of a running operation (§5).
- **A failing provider:** its topics are left out of that cookie (logged). When it was the user's only provider, no cookie is set at all, so a working cookie is never cleared on a guess.
- **Log levels:** a cookie that cannot be set is a warning: a misconfigured hub would otherwise log an error on every page load.
- **After logout:**
  - a JWT already given stays valid until it expires, at most one hour;
  - an open connection lasts until the hub closes it.

  The browser no longer sends the cookie, but the hub cannot be told to forget it.
- **Roles:** a user who loses a role keeps its topics until the next renewal (page load, 50-minute renewal, or a refused connection).

## 8. Tests

| Test | Covers |
| :--- | :--- |
| `tests/CoreBundle/Mercure/MercureCookieTest` | The real `Authorization` and JWT factory: the topics of every provider for the user's roles (inherited ones included), the domain, the expiry of the JWT and of the cookie; no topic, nobody logged in, an API token, a failing provider (also the only one), once per request, a hub that cannot give a cookie |
| `tests/CoreBundle/Mercure/HubConfigurationTest` | The hub of `mercure.yaml`: short timeouts, and the claims of the publisher token |
| `tests/CoreBundle/Controller/ApiMercureControllerTest` | The refresh route through the whole stack (topics in the JWT, cleared cookie, 401 JSON) and the logout |
| `tests/BooksBundle/Service/BooksTopicProviderTest` | The common topic, the role, and that the pages listen to the topics of `Channel` |
| `tests/MangaBundle/Service/Live/MangaTopicProviderTest`, `tests/CoreBundle/Service/Activity/ActivityTopicProviderTest` | The role of each topic, and that the pages listen to the same ones |
| `tests/GamesBundle/Service/PullTopicProviderTest` | The user's own topic, the role |
| `tests/GamesBundle/Service/PullOperationTrackerTopicTest` | One topic per user and provider; the updates go to the owner of the profile, also for a scheduled sync; no owner, no publish |
| The pull controller tests of Gryphline, Hoyoverse, Elementa Games and Kuro Games | The overview sets the cookie and gives the user's topic; Gryphline and Kuro Games also answer `mercure_topic: null` when the cookie lacks it |
| `tests/BooksBundle/Service/BookUpdatePublisherTest` | A hub that fails never fails the change |

`tests/VideosBundle/Controller/VideosSiteTest` checks the cookie that the `IndexController` of Videos sets: the topic of the operations for an admin, a cleared cookie for the other users. No test checks the cookie of the other `IndexController`s: the live check is a page load that sets the cookie.
