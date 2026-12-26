<?php

namespace App\Tests\CoreBundle\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The Mercure cookie of the site through the whole stack: the refresh route on any host, the topics of the user's
 * roles in the JWT, the cleared cookie without topics, the 401 of a lost session, and the logout.
 *
 * With the real hub configuration (config/packages/mercure.yaml), except its public URL: the one of the test environment
 * is on example.com, which cannot give a cookie to valdi.ovh.
 */
class ApiMercureControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string HUB = 'https://mercure.valdi.ovh/.well-known/mercure';

    private string $previousHub;

    protected function setUp(): void
    {
        $this->previousHub = $_SERVER['MERCURE_PUBLIC_URL'];
        $_SERVER['MERCURE_PUBLIC_URL'] = $_ENV['MERCURE_PUBLIC_URL'] = self::HUB;
    }

    protected function tearDown(): void
    {
        $_SERVER['MERCURE_PUBLIC_URL'] = $_ENV['MERCURE_PUBLIC_URL'] = $this->previousHub;
        parent::tearDown();
    }

    public function testTheRefreshGivesTheCookieWithTheTopicsOfTheUser(): void
    {
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser(['ROLE_USER_BOOKS']));

        // Any site of the domain: the anime pages renew it too
        $client->request('POST', self::url('anime.domain_name', '/api/mercure/refresh'));

        self::assertResponseIsSuccessful();
        self::assertSame(['count' => 1], self::jsonResponse($client));
        $cookie = $this->mercureCookie($client);
        self::assertSame('.valdi.ovh', $cookie->getDomain());
        // What the hub checks: its issuer, its public URL and the topics
        $claims = self::claims($cookie);
        self::assertSame('https://valdi.ovh', $claims['iss']);
        self::assertSame(self::HUB, $claims['aud']);
        self::assertSame(['https://books.valdi.ovh/libraries'], array_column($claims['authorization_details'][0]['topics'], 'match'));
    }

    public function testAUserWithoutTopicsGetsTheCookieCleared(): void
    {
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser([]));

        $client->request('POST', self::url('books.domain_name', '/api/mercure/refresh'));

        self::assertResponseIsSuccessful();
        self::assertSame(['count' => 0], self::jsonResponse($client));
        self::assertTrue($this->mercureCookie($client)->isCleared());
    }

    public function testALostSessionAnswers401(): void
    {
        $client = $this->createClientWithoutDatabase();

        $client->request('POST', self::url('games.domain_name', '/api/mercure/refresh'));

        // Not a redirect to the login page: the pages stop renewing
        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->mercureCookie($client));
    }

    public function testTheLogoutClearsTheCookie(): void
    {
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser(['ROLE_USER_BOOKS']));

        $client->request('GET', self::url('domain_name', '/logout'));

        self::assertTrue($this->mercureCookie($client)?->isCleared());
    }

    private function mercureCookie(KernelBrowser $client): ?Cookie
    {
        foreach ($client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === '__Secure-mercure_access_token') {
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
