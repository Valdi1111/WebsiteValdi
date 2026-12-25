# Mercure authorization: one cookie for the whole site

The pages receive live updates through **private** Mercure updates (Server-Sent Events from the hub on `mercure.<domain>`):
- the Books library lists;
- the pull imports of the game providers;
- the Anime downloads (changes, progress, failures).

To receive a private update, the browser sends the hub a JWT listing the topics it may receive: the `mercureAuthorization` cookie. This guide explains how the site builds that cookie, how the pages keep it valid, and what the hub must support.

## 1. Why one cookie

- **The cookie is shared.** The hub lives on its own subdomain, so the cookie belongs to the parent domain (`.valdi.ovh`, `.valdi.wip` on dev) and is shared by every site: `anime.`, `books.`, `games.`, `videos.`.
- **Partial cookies stole access.** Until this change, each API route set a cookie with only its own topic. Opening a Books list replaced the cookie that a games tab was using: the games tab kept receiving until its connection dropped, then the hub refused it.
- **One hour.** The cookie also expired after one hour, and an `EventSource` refused by the hub never retries.

Now every place that sets the cookie sets the same full cookie: every topic the user may receive, from every bundle.

## 2. The topics (`MercureTopicProviderInterface`)

Each bundle declares its topics in a service implementing `App\CoreBundle\Service\Mercure\MercureTopicProviderInterface`. Every implementation is collected automatically (tag `core.mercure_topic_provider`).

`topicsFor(User $user, array $roles)` returns the topic selectors of the user: exact topics, or URI templates (§4). `$roles` includes the inherited roles.

**The rules for a provider:**
- **Only what the API gives:** its own role check, and for per-user data only the user's own.
- **A few topics, never one per item:** a template, or one topic per user. The cookie must keep the same small size whatever the user owns, so that it never grows past what a browser accepts (4 KB).

| Provider | Role | Topics |
| :--- | :--- | :--- |
| `BooksBundle\Service\BooksTopicProvider` | `ROLE_USER_BOOKS` | `https://books.valdi.ovh/libraries/{library}/{list}` and `https://books.valdi.ovh/libraries/{library}/shelves/{id}`: every list of every library (every reader may read every library) |
| `AnimeBundle\Service\Live\AnimeTopicProvider` | `ROLE_USER_ANIME`, and `ROLE_ADMIN_ANIME` for the failures | `https://anime.valdi.ovh/downloads` (changes and progress of the downloads) and `https://anime.valdi.ovh/downloads/failures` (downloads that gave up) |
| `GryphlineBundle`, `HoyoverseBundle`, `PerfectworldBundle`, `ElementagamesBundle`, `KurogamesBundle` `Service\Pull\PullTopicProvider` (`GamesBundle\Service\AbstractPullTopicProvider`) | The provider's role (`games.providers`) | `https://<games domain>/<provider>/users/<user id>/pulls/progress`: one per user, whatever the number of profiles. The tracker publishes the operations of every profile on the topic of its owner, and the pulls page keeps those of its profile |

Topics are identifiers for the hub only. Books keeps the production host on dev too (`Model/Channel`, repeated in its JS).

## 3. Setting the cookie (`MercureCookie`)

`App\CoreBundle\Service\Mercure\MercureCookie::set(Request)` sets the cookie for the logged-in user on the response, and returns the topic selectors granted.

**What it puts in the cookie:**
- the topics of every provider, for the user's roles. A provider that throws is left out and logged;
- an expiry `LIFETIME` (3600 s) from now. The JWT `exp` and the cookie expire together.

**Special cases:**
- **No topic:** the cookie is cleared, and `set()` returns `[]`.
- **No cookie, `null`:**
  - nobody is logged in;
  - a request with an API token (`Authorization: Bearer`, a script);
  - any error, for example a hub on another domain or a hub without a JWT factory. The error is logged, and **it never breaks the page**.
- **Once per request:** `Authorization` throws on a second cookie in one request, so a second call returns the first result.

**Who sets it:**

| Where | When |
| :--- | :--- |
| `IndexController` of Anime, Books, Games and Videos | Every page load |
| `GET …/pulls/overview` of the game providers | Before the pulls page subscribes: a role granted a moment ago needs its topic at once. When the topic is not in the cookie (no cookie could be set), the route answers `mercure_topic: null` and the page polls |
| `POST /api/mercure/refresh` (`ApiMercureController`) | By the pages, before the cookie expires and when the hub refuses a connection (§5). On every host. JSON route: `{count}` (0: no topic, the cookie is cleared, the page stops subscribing), 401 without session (never a redirect to the login page), 503 when the cookie could not be set, 400 with an API token |
| `MercureLogoutListener` (`LogoutEvent`) | Clears the cookie at logout |

The Books list routes no longer set it: the page load and the renewals are enough.

## 4. Hub requirements, and what breaks with Mercure 1.x

The cookie uses the Mercure **0.x** authorization: the `mercureAuthorization` cookie, a JWT with the claim `mercure.subscribe`, and **URI templates** as topic selectors (`{library}`, `{list}`, `{id}`: simple expansions, one path segment each).

**Hubs that support it:**
- Mercure **0.x**: production runs Mercure.rocks 0.19.2;
- Mercure **1.x** with `protocol_version_compatibility 8` in the `mercure {}` block of the Caddyfile, and a binary built with the `deprecated_topic` and `deprecated_claim` tags (the official binaries are). Dev runs 1.1.6 this way. `scripts/setup-server.sh` downloads the latest release and writes the directive.

**Do not remove `protocol_version_compatibility 8` when upgrading the hub.** The day the compatibility goes away (removed by hand, or dropped by a future Mercure), all of it stops working, not only the templates:
- **No 0.x mechanisms:** the `mercureAuthorization` cookie, the `mercure.subscribe` claim and the `authorization` query parameter no longer exist.
- **New token format:** the token needs `authorization_details`, with exact topics as `{"match": "…"}`.
- **Books templates:** they become URL patterns, `https://books.valdi.ovh/libraries/:library/:list` and `https://books.valdi.ovh/libraries/:library/shelves/:id`.
- **Token factory:** `symfony/mercure` 0.7.2 cannot generate those tokens: a token factory of our own, or a newer library.

## 5. The pages (`useMercureSubscription`)

`@CoreBundle/components/mercure/useMercureSubscription` opens one `EventSource` for the topics of a page and keeps it alive. The renewal (`mercureAuthorization.js`) is shared by every subscription of the page, and concurrent renewals share one request.

**Reconnections:**
- **Native first:** a dropped connection, or the hub rotating it (about every 10 minutes, and at the JWT expiry), is reconnected by the browser itself with `Last-Event-ID`, so no update is lost. The hook only renews the cookie in the background.
- **Refused connection** (expired cookie): the hook renews the cookie and opens a new `EventSource`, after 1, 2, 5, 10 then 30 s. It stops when the renewal answers 401 or "no topic".
- **Resync:** after a reconnection the hook calls `onReconnect`, so the page reloads what it may have missed.

**Keep-alive:** while a subscription is open or retrying, the cookie is renewed when more than 50 minutes passed since the last renewal (the page load counts as one). The hook checks the elapsed time every minute, and also when the tab becomes visible again.

**Renewals:** while the browser retries on its own, the cookie is renewed once per disconnection, not at every failed retry. A hub rotation therefore costs one renewal, plus one resync of the page.

**Polling:** the hook returns `connected`. Pages with a polling fallback (the game pulls) poll while it is false, or when they got no topic. An open stream can still be silent (§7), so the game pulls also read a running operation that got no update for 15 s.

**Users:**
- Books: `useMercureTopic`;
- the games: `usePullOperationProgress`;
- Anime: the live downloads (see its README, "Live downloads").

## 6. Publishing (`QuickHub`)

`App\CoreBundle\Service\Mercure\QuickHub` is the default hub (same URL and JWT) with short HTTP timeouts: `TIMEOUT` 2 s idle, `MAX_DURATION` 3 s in all. The default client waits for the socket timeout, so a hub that hangs held a web request or an import for a minute.

The publishers inject it with `#[Autowire(service: QuickHub::class)] HubInterface`:
- `BookUpdatePublisher`;
- the pull operation trackers of the game providers;
- the Anime `DownloadEventPublisher`.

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
| `tests/CoreBundle/Mercure/QuickHubTest` | Same hub, short timeouts, built on first use |
| `tests/CoreBundle/Controller/ApiMercureControllerTest` | The refresh route through the whole stack (topics in the JWT, cleared cookie, 401 JSON) and the logout |
| `tests/BooksBundle/Service/BooksTopicProviderTest` | The two templates, the role, and that they cover every topic the pages listen to |
| `tests/GamesBundle/Service/PullTopicProviderTest` | The user's own topic, the role |
| `tests/GamesBundle/Service/PullOperationTrackerTopicTest` | One topic per user and provider; the updates go to the owner of the profile, also for a scheduled sync; no owner, no publish |
| The pull controller tests of Gryphline and Hoyoverse | The overview sets the cookie and gives the user's topic; Gryphline also answers `mercure_topic: null` when the cookie lacks it |
| `tests/BooksBundle/Service/BookUpdatePublisherTest` | A hub that fails never fails the change |

The `IndexController`s are not tested (their pages need the built assets): the live check is a page load that sets the cookie.
