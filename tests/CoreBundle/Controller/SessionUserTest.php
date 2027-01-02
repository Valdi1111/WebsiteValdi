<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The copy of the logged-in user kept in the session (User::__serialize()), through the whole HTTP stack, without a
 * database. ApiMePasswordTest covers the sessions that a new password closes.
 */
class SessionUserTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string SESSION_KEY = '_security_main';

    public function testTheSessionKeepsOnlyWhatReloadsAndComparesTheUser(): void
    {
        $client = $this->createClientWithoutDatabase();
        $user = $this->createUser(['ROLE_USER']);
        $this->logIn($client, $user);

        $client->request('GET', self::url('domain_name', '/api/me'));

        $this->assertResponseIsSuccessful();
        $token = $client->getRequest()->getSession()->get(self::SESSION_KEY);
        $this->assertStringNotContainsString((string) $user->getPassword(), $token);
        $sessionUser = unserialize($token)->getUser();
        $this->assertInstanceOf(User::class, $sessionUser);
        $this->assertSame(
            ['id' => 42, 'email' => 'me@example.test', 'password' => hash('crc32c', $user->getPassword())],
            self::storedProperties($sessionUser),
        );
    }

    /**
     * The sessions opened before User had __serialize() hold every property of the user.
     */
    public function testASessionWithTheWholeUserStaysLoggedInAndIsReduced(): void
    {
        $client = $this->createClientWithoutDatabase();
        $user = $this->createUser(['ROLE_USER']);
        $this->logIn($client, $user);
        $session = static::getContainer()->get('session.factory')->createSession();
        $session->setId($client->getCookieJar()->get($session->getName())->getValue());
        // As serialize() does for a class without __serialize(). The roles are left out: serialize() writes them with
        // back-references that depend on their position in the token.
        $properties = array_filter((array) $user, is_scalar(...));
        $wholeUser = sprintf('O:%d:"%s"%s', strlen(User::class), User::class, substr(serialize($properties), 1));
        $session->set(self::SESSION_KEY, str_replace(serialize($user), $wholeUser, $session->get(self::SESSION_KEY)));
        $this->assertStringContainsString($wholeUser, $session->get(self::SESSION_KEY));
        $session->save();

        $client->request('GET', self::url('domain_name', '/api/me'));

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString((string) $user->getPassword(), $client->getRequest()->getSession()->get(self::SESSION_KEY));
    }

    /**
     * @return array<string, mixed> the properties that are not null nor uninitialized, by name
     */
    private static function storedProperties(User $user): array
    {
        $values = [];
        foreach ((new \ReflectionClass(User::class))->getProperties() as $property) {
            if ($property->isInitialized($user) && $property->getValue($user) !== null) {
                $values[$property->getName()] = $property->getValue($user);
            }
        }

        return $values;
    }
}
