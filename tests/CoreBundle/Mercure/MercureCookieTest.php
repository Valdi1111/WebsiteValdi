<?php

namespace App\Tests\CoreBundle\Mercure;

use App\CoreBundle\Entity\Role;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Entity\UserRole;
use App\CoreBundle\Service\Mercure\MercureCookie;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * The one Mercure cookie of the site, with the real Authorization and JWT factory: the topics of every provider for
 * the user's roles, the expiry, the cookie too big, no topic, and the cases that must never break a page.
 */
class MercureCookieTest extends TestCase
{
    private const string SECRET = 'a-test-secret-long-enough-for-hmac-sha256';
    private const string HUB = 'https://mercure.valdi.ovh/.well-known/mercure';

    private ?User $user = null;
    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $this->user = new User()->setEmail('me@example.test');
        new \ReflectionProperty(User::class, 'id')->setValue($this->user, 42);
        $this->logger = new BufferingLogger();
    }

    public function testTheCookieHoldsTheTopicsOfEveryProviderForTheUsersRoles(): void
    {
        $this->grant('ROLE_USER_BOOKS');
        $request = $this->request();

        $granted = $this->cookie(
            $this->provider(['https://books.valdi.ovh/library/{list}'], role: 'ROLE_USER_BOOKS'),
            $this->provider(['https://games.valdi.ovh/gryphline/profiles/3/pulls/progress'], role: 'ROLE_USER_GRYPHLINE'),
            // Inherited through the hierarchy
            $this->provider(['https://site.valdi.ovh/news'], role: 'ROLE_USER'),
        )->set($request);

        self::assertSame(['https://books.valdi.ovh/library/{list}', 'https://site.valdi.ovh/news'], $granted);
        $cookie = $this->issued($request);
        self::assertSame('mercureAuthorization', $cookie->getName());
        self::assertSame('.valdi.ovh', $cookie->getDomain(), 'shared by every site of the domain');
        $claims = self::claims($cookie);
        self::assertSame($granted, $claims['mercure']['subscribe']);
        self::assertSame([], $claims['mercure']['publish']);
        self::assertEqualsWithDelta(time() + MercureCookie::LIFETIME, $claims['exp'], 5);
        self::assertSame((int) $claims['exp'], $cookie->getExpiresTime(), 'the cookie and the JWT expire together');
    }

    public function testAUserWithoutTopicsGetsTheCookieCleared(): void
    {
        $request = $this->request();

        $granted = $this->cookie($this->provider(['https://books.valdi.ovh/library/{list}'], role: 'ROLE_USER_BOOKS'))->set($request);

        self::assertSame([], $granted);
        self::assertTrue($this->issued($request)->isCleared());
    }

    public function testNobodyLoggedInAndApiTokenRequestsGetNoCookie(): void
    {
        $this->grant('ROLE_USER_BOOKS');
        $provider = $this->provider(['https://books.valdi.ovh/library/{list}'], role: 'ROLE_USER_BOOKS');

        $script = $this->request();
        $script->headers->set('Authorization', 'Bearer abc');
        self::assertNull($this->cookie($provider)->set($script), 'a script has no browser');
        self::assertNull($this->issued($script));

        $this->user = null;
        $anonymous = $this->request();
        self::assertNull($this->cookie($provider)->set($anonymous));
        self::assertNull($this->issued($anonymous));
    }

    public function testATooBigCookieLosesTheTopicsThatCanBeDropped(): void
    {
        $this->grant('ROLE_USER_BOOKS', 'ROLE_USER_GRYPHLINE');
        $profiles = array_map(static fn(int $id): string => "https://games.valdi.ovh/gryphline/profiles/$id/pulls/progress", range(1, 80));
        $request = $this->request();

        $granted = $this->cookie(
            $this->provider(['https://books.valdi.ovh/library/{list}'], role: 'ROLE_USER_BOOKS'),
            $this->provider($profiles, droppable: true, role: 'ROLE_USER_GRYPHLINE'),
        )->set($request);

        self::assertSame(['https://books.valdi.ovh/library/{list}'], $granted);
        self::assertSame($granted, self::claims($this->issued($request))['mercure']['subscribe']);
        self::assertStringContainsString('are left out', $this->logged('warning')[0]);
    }

    public function testAFailingProviderIsLeftOut(): void
    {
        $this->grant('ROLE_USER_BOOKS');
        $failing = $this->createStub(MercureTopicProviderInterface::class);
        $failing->method('topicsFor')->willThrowException(new \RuntimeException('database down'));
        $request = $this->request();

        $granted = $this->cookie($failing, $this->provider(['https://books.valdi.ovh/library/{list}'], role: 'ROLE_USER_BOOKS'))->set($request);

        self::assertSame(['https://books.valdi.ovh/library/{list}'], $granted);
        self::assertStringContainsString('could not be read', $this->logged('error')[0]);
    }

    public function testAFailedProviderNeverClearsTheCookie(): void
    {
        // The only provider of the user failed: it may have had topics, so the cookie in the browser is kept
        $this->grant('ROLE_USER_GRYPHLINE');
        $failing = $this->createStub(MercureTopicProviderInterface::class);
        $failing->method('topicsFor')->willThrowException(new \RuntimeException('database down'));
        $request = $this->request();

        self::assertNull($this->cookie($failing)->set($request));
        self::assertNull($this->issued($request));
    }

    public function testTheCookieIsSetOncePerRequest(): void
    {
        // Authorization throws on a second cookie in one request
        $this->grant('ROLE_USER_BOOKS');
        $cookie = $this->cookie($this->provider(['https://books.valdi.ovh/library/{list}'], role: 'ROLE_USER_BOOKS'));
        $request = $this->request();

        $first = $cookie->set($request);

        self::assertSame($first, $cookie->set($request));
        self::assertSame([], $this->logged('error'));
    }

    public function testAHubThatCannotGiveTheCookieNeverBreaksThePage(): void
    {
        $this->grant('ROLE_USER_BOOKS');
        $provider = $this->provider(['https://books.valdi.ovh/library/{list}'], role: 'ROLE_USER_BOOKS');

        // A hub on another domain cannot get a cookie from this host; a hub without JWT factory cannot sign one
        self::assertNull($this->cookieWith([$provider], hubPublicUrl: 'https://mercure.example.com/.well-known/mercure')->set($this->request()));
        self::assertNull($this->cookieWith([$provider], withFactory: false)->set($this->request()));
        // Warnings: a misconfigured hub would log one per page load
        self::assertCount(2, $this->logged('warning'));

        $this->cookieWith([$provider], hubPublicUrl: 'https://mercure.example.com/.well-known/mercure')->clear($this->request());
        self::assertCount(1, $this->logged('warning'), 'the logout goes on');
    }

    public function testClearRemovesTheCookie(): void
    {
        $request = $this->request();

        $this->cookie()->clear($request);

        self::assertTrue($this->issued($request)->isCleared());
    }

    private function cookie(MercureTopicProviderInterface ...$providers): MercureCookie
    {
        return $this->cookieWith($providers);
    }

    /**
     * @param list<MercureTopicProviderInterface> $providers
     */
    private function cookieWith(array $providers, string $hubPublicUrl = self::HUB, bool $withFactory = true): MercureCookie
    {
        $hub = new Hub(self::HUB, new StaticTokenProvider('publisher'), $withFactory ? new LcobucciFactory(self::SECRET) : null, $hubPublicUrl);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturnCallback(fn(): ?User => $this->user);
        $hierarchy = $this->createStub(RoleHierarchyInterface::class);
        $hierarchy->method('getReachableRoleNames')->willReturnCallback(static fn(array $roles): array => [...$roles, 'ROLE_USER']);

        return new MercureCookie($providers, new Authorization(new HubRegistry($hub)), $security, $hierarchy, $this->logger);
    }

    private function grant(string ...$roles): void
    {
        foreach ($roles as $role) {
            $this->user->addAssignedRole(new UserRole()->setRole(new Role()->setName($role)));
        }
    }

    /**
     * @param list<string> $topics
     */
    private function provider(array $topics, bool $droppable = false, ?string $role = null): MercureTopicProviderInterface
    {
        return new readonly class($topics, $droppable, $role) implements MercureTopicProviderInterface {
            public function __construct(private array $topics, private bool $droppable, private ?string $role)
            {
            }

            public function topicsFor(User $user, array $roles): array
            {
                return $this->role === null || in_array($this->role, $roles, true) ? $this->topics : [];
            }

            public function canBeDropped(): bool
            {
                return $this->droppable;
            }
        };
    }

    private function request(): Request
    {
        return Request::create('https://anime.valdi.ovh/downloads');
    }

    private function issued(Request $request): ?Cookie
    {
        return $request->attributes->get('_mercure_authorization_cookies', [])[''] ?? null;
    }

    /**
     * @return array<string, mixed> the claims of the JWT of the cookie (not verified: the factory signed it)
     */
    private static function claims(Cookie $cookie): array
    {
        $payload = explode('.', (string) $cookie->getValue())[1];

        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The messages logged at $level since the last call (the buffer is emptied)
     *
     * @return list<string>
     */
    private function logged(string $level): array
    {
        $messages = [];
        foreach ($this->logger->cleanLogs() as [$logLevel, $message]) {
            if ($logLevel === $level) {
                $messages[] = $message;
            }
        }

        return $messages;
    }
}
