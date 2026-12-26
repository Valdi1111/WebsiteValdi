<?php

namespace App\Tests\CoreBundle\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\ProtocolVersion;

/**
 * The Mercure cookie of the site through the whole stack: the refresh route on any host, the topics of the user's
 * roles in the JWT, the cleared cookie without topics, the 401 of a lost session, and the logout.
 *
 * The hub of the test environment is on example.com, which cannot give a cookie to valdi.ovh: the tests use a hub
 * under the site's domain.
 */
class ApiMercureControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    public function testTheRefreshGivesTheCookieWithTheTopicsOfTheUser(): void
    {
        $client = $this->client();
        $this->logIn($client, $this->createUser(['ROLE_USER_BOOKS']));

        // Any site of the domain: the anime pages renew it too
        $client->request('POST', self::url('anime.domain_name', '/api/mercure/refresh'));

        self::assertResponseIsSuccessful();
        self::assertSame(['count' => 2], self::jsonResponse($client));
        $cookie = $this->mercureCookie($client);
        self::assertSame('.valdi.ovh', $cookie->getDomain());
        self::assertSame(
            ['https://books.valdi.ovh/libraries/{library}/{list}', 'https://books.valdi.ovh/libraries/{library}/shelves/{id}'],
            self::claims($cookie)['mercure']['subscribe'],
        );
    }

    public function testAUserWithoutTopicsGetsTheCookieCleared(): void
    {
        $client = $this->client();
        $this->logIn($client, $this->createUser([]));

        $client->request('POST', self::url('books.domain_name', '/api/mercure/refresh'));

        self::assertResponseIsSuccessful();
        self::assertSame(['count' => 0], self::jsonResponse($client));
        self::assertTrue($this->mercureCookie($client)->isCleared());
    }

    public function testALostSessionAnswers401(): void
    {
        $client = $this->client();

        $client->request('POST', self::url('games.domain_name', '/api/mercure/refresh'));

        // Not a redirect to the login page: the pages stop renewing
        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->mercureCookie($client));
    }

    public function testTheLogoutClearsTheCookie(): void
    {
        $client = $this->client();
        $this->logIn($client, $this->createUser(['ROLE_USER_BOOKS']));

        $client->request('GET', self::url('domain_name', '/logout'));

        self::assertTrue($this->mercureCookie($client)?->isCleared());
    }

    private function client(): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $hub = new Hub(
            'https://mercure.valdi.ovh/.well-known/mercure',
            new StaticTokenProvider('publisher'),
            new LcobucciFactory('a-test-secret-long-enough-for-hmac-sha256', protocolVersion: ProtocolVersion::Legacy),
            protocolVersion: ProtocolVersion::Legacy,
        );
        static::getContainer()->set(Authorization::class, new Authorization(new HubRegistry($hub)));

        return $client;
    }

    private function mercureCookie(KernelBrowser $client): ?Cookie
    {
        foreach ($client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'mercureAuthorization') {
                return $cookie;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function claims(Cookie $cookie): array
    {
        $payload = explode('.', (string) $cookie->getValue())[1];

        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
    }
}
