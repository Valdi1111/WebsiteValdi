<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Entity\Token;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Entity\UserRole;
use App\CoreBundle\Repository\TokenRepository;
use App\CoreBundle\Repository\UserRepository;
use App\Tests\CoreBundle\InMemoryTokenRepository;
use App\Tests\CoreBundle\InMemoryUserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impersonating another user (switch_user in security.yaml) through the whole HTTP stack, without a database: who may
 * do it, what the site answers meanwhile, the badge of the pages, and the way back.
 */
class SwitchUserTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string BADGE = '#impersonation-badge';

    /** The user who switches, me@example.test */
    private User $admin;
    /** The user to impersonate, with only ROLE_USER */
    private User $member;

    protected function setUp(): void
    {
        $this->roles['ROLE_USER'] = self::role('ROLE_USER', 'User', null);
        $this->roles['ROLE_ADMIN'] = self::role('ROLE_ADMIN', 'Admin', null, $this->roles['ROLE_USER']);
        $this->roles['ROLE_ALLOWED_TO_SWITCH'] = self::role('ROLE_ALLOWED_TO_SWITCH', 'Switch user', null);
        $this->roles['ROLE_ADMIN_BOOKS'] = self::role('ROLE_ADMIN_BOOKS', 'Admin books', 'BooksBundle', $this->roles['ROLE_USER']);
        $this->roles['ROLE_SUPER_ADMIN'] = self::role('ROLE_SUPER_ADMIN', 'Super admin', null, $this->roles['ROLE_ADMIN'], $this->roles['ROLE_ALLOWED_TO_SWITCH']);
    }

    /**
     * @param list<string> $adminRoles
     */
    private function createLoggedInClient(array $adminRoles): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();

        $this->admin = $this->createUser($adminRoles);
        $this->member = $this->createUser(['ROLE_USER'])->setEmail('member@example.test');
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->member, 7);
        $users = new InMemoryUserRepository();
        $users->add($this->admin);
        $users->add($this->member);
        static::getContainer()->set(UserRepository::class, $users);

        $client->loginUser($this->admin);

        return $client;
    }

    /**
     * As the form of the users page: a POST from the site itself
     */
    private static function switchTo(KernelBrowser $client, string $email, string $from = 'same-origin'): void
    {
        $client->request('POST', self::url('domain_name', '/switch-user'), ['_switch_user' => $email, '_csrf_token' => 'csrf-token'], server: ['HTTP_SEC_FETCH_SITE' => $from]);
    }

    private function assertLoggedInAs(User $user, KernelBrowser $client): void
    {
        $client->request('GET', self::url('domain_name', '/api/me'));
        $this->assertResponseIsSuccessful();
        $this->assertSame($user->getEmail(), self::jsonResponse($client)['email']);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function allowedRoles(): iterable
    {
        yield 'super admin' => [['ROLE_SUPER_ADMIN']];
        yield 'admin who was given the role' => [['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('allowedRoles')]
    public function testImpersonatesAUserAndGoesBack(array $roles): void
    {
        $client = $this->createLoggedInClient($roles);

        self::switchTo($client, 'member@example.test');

        $this->assertResponseRedirects(self::url('domain_name', '/profile'));
        $this->assertLoggedInAs($this->member, $client);
        // Only what the other user can do
        $client->request('GET', self::url('domain_name', '/api/admin/users'));
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $page = $client->request('GET', self::url('domain_name', '/profile'));
        $this->assertSelectorTextContains(self::BADGE, 'Impersonating member@example.test');
        $client->submit($page->filter(self::BADGE.' button')->form());

        $this->assertResponseRedirects(self::url('domain_name', '/admin/users'));
        $this->assertLoggedInAs($this->admin, $client);
        $client->request('GET', self::url('domain_name', '/admin/users'));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists(self::BADGE);
    }

    public function testTheBadgeIsAlsoOnTheLoginPageAForbiddenPageRedirectsTo(): void
    {
        $client = $this->createLoggedInClient(['ROLE_SUPER_ADMIN']);
        self::switchTo($client, 'member@example.test');

        $client->request('GET', self::url('domain_name', '/admin/users'));
        $this->assertResponseRedirects('/login');
        $client->followRedirect();

        $this->assertSelectorExists(self::BADGE.' button');
    }

    /**
     * A copied value would still log in as the other user after going back.
     */
    public function testTheApiTokensAreListedButNeverShownWhileImpersonating(): void
    {
        $client = $this->createLoggedInClient(['ROLE_SUPER_ADMIN']);
        $tokens = new InMemoryTokenRepository();
        $token = Token::createFor($this->member, 'Script');
        $tokens->save($token);
        static::getContainer()->set(TokenRepository::class, $tokens);
        self::switchTo($client, 'member@example.test');
        $url = self::url('domain_name', '/api/me/tokens');

        $client->request('GET', self::url('domain_name', '/api/me'));
        $this->assertTrue(self::jsonResponse($client)['impersonated']);

        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $this->assertSame([['id' => $token->getId(), 'description' => 'Script', 'valid' => true, 'token' => null]], self::jsonResponse($client));

        $client->request('GET', $url.'/'.$token->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStringNotContainsString($token->getAccessToken(), (string) $client->getResponse()->getContent());

        // It would answer with the value of the new token
        $client->jsonRequest('POST', $url, ['description' => 'Mine']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertCount(1, $tokens->findViewsOfUser($this->member));

        // The other changes of the token never answer with the value
        $client->jsonRequest('PATCH', $url.'/'.$token->getId(), ['valid' => false]);
        $this->assertResponseIsSuccessful();
        $this->assertNull(self::jsonResponse($client)['token']);
    }

    public function testAnAdminWithoutTheRoleCannotImpersonate(): void
    {
        $client = $this->createLoggedInClient(['ROLE_ADMIN']);

        self::switchTo($client, 'member@example.test');

        // AccessDeniedHandler: the pages redirect with a flash message
        $this->assertResponseRedirects('/login');
        $this->assertLoggedInAs($this->admin, $client);
    }

    /**
     * Or ROLE_ALLOWED_TO_SWITCH would be a way to get what only the super admins can do.
     */
    public function testOnlyASuperAdminCanImpersonateASuperAdmin(): void
    {
        $client = $this->createLoggedInClient(['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH']);
        $this->member->addAssignedRole((new UserRole())->setRole($this->roles['ROLE_SUPER_ADMIN']));

        self::switchTo($client, 'member@example.test');
        $this->assertResponseRedirects('/login');
        $this->assertLoggedInAs($this->admin, $client);

        $this->admin->addAssignedRole((new UserRole())->setRole($this->roles['ROLE_SUPER_ADMIN']));
        $client->loginUser($this->admin);
        self::switchTo($client, 'member@example.test');
        $this->assertResponseRedirects(self::url('domain_name', '/profile'));
        $this->assertLoggedInAs($this->member, $client);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, bool}> roles of who switches and of the other user
     */
    public static function reservedRolesOfTheOtherUser(): iterable
    {
        yield 'an admin, without being one' => [['ROLE_USER', 'ROLE_ALLOWED_TO_SWITCH'], ['ROLE_ADMIN'], false];
        yield 'an admin of a bundle, without being one' => [['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH'], ['ROLE_ADMIN_BOOKS'], false];
        yield 'another admin' => [['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH'], ['ROLE_ADMIN'], true];
        // ROLE_SUPER_ADMIN does not imply the admin roles of the bundles, but it can give them
        yield 'an admin of a bundle, as a super admin' => [['ROLE_SUPER_ADMIN'], ['ROLE_ADMIN_BOOKS'], true];
    }

    /**
     * Only the super admins give the admin roles: impersonating must not be another way to get them.
     *
     * @param list<string> $roles
     * @param list<string> $otherRoles
     */
    #[DataProvider('reservedRolesOfTheOtherUser')]
    public function testNobodyGetsAdminRolesTheyDoNotHave(array $roles, array $otherRoles, bool $allowed): void
    {
        $client = $this->createLoggedInClient($roles);
        foreach ($otherRoles as $role) {
            $this->member->addAssignedRole((new UserRole())->setRole($this->roles[$role]));
        }

        self::switchTo($client, 'member@example.test');

        $this->assertLoggedInAs($allowed ? $this->member : $this->admin, $client);
    }

    public function testSwitchingAgainIsDecidedOnTheOriginalUser(): void
    {
        $client = $this->createLoggedInClient(['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH']);
        $superAdmin = $this->createUser(['ROLE_SUPER_ADMIN'])->setEmail('super@example.test');
        (new \ReflectionProperty(User::class, 'id'))->setValue($superAdmin, 8);
        static::getContainer()->get(UserRepository::class)->add($superAdmin);
        self::switchTo($client, 'member@example.test');
        $this->assertLoggedInAs($this->member, $client);

        self::switchTo($client, 'super@example.test');

        // Symfony goes back to the original user before deciding
        $this->assertLoggedInAs($this->admin, $client);
    }

    public function testARefusalDoesNotTellWhetherTheAccountExists(): void
    {
        $client = $this->createLoggedInClient(['ROLE_USER']);

        $answers = [];
        foreach (['member@example.test', 'nobody@example.test'] as $email) {
            self::switchTo($client, $email);
            $this->assertResponseRedirects('/login');
            $answers[] = $client->getResponse()->getContent();
        }

        $this->assertSame($answers[0], $answers[1]);
    }

    public function testAnotherSiteCannotMakeAnAdminImpersonate(): void
    {
        $client = $this->createLoggedInClient(['ROLE_SUPER_ADMIN']);

        self::switchTo($client, 'member@example.test', from: 'cross-site');
        $this->assertResponseRedirects('/login');
        $this->assertLoggedInAs($this->admin, $client);

        // Nor a link, on any page
        $client->request('GET', self::url('domain_name', '/admin/users'), ['_switch_user' => 'member@example.test']);
        $this->assertLoggedInAs($this->admin, $client);
    }

    public function testARequestWithoutAUserIsRefused(): void
    {
        $client = $this->createLoggedInClient(['ROLE_SUPER_ADMIN']);

        self::switchTo($client, '');

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testADisabledUserCannotBeImpersonated(): void
    {
        $client = $this->createLoggedInClient(['ROLE_SUPER_ADMIN']);
        $this->member->setDisabledAt(new \DateTimeImmutable());

        self::switchTo($client, 'member@example.test');

        $this->assertResponseRedirects('/login');
        $this->assertLoggedInAs($this->admin, $client);
    }

    /**
     * Without the check on the original user (user_checker_on_refresh), they would stay in as the other one.
     */
    public function testAnAdminDisabledWhileImpersonatingIsLoggedOut(): void
    {
        $client = $this->createLoggedInClient(['ROLE_SUPER_ADMIN']);
        self::switchTo($client, 'member@example.test');
        $this->assertLoggedInAs($this->member, $client);

        $this->admin->setDisabledAt(new \DateTimeImmutable());

        $client->request('GET', self::url('domain_name', '/api/me'));
        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        // The session is gone, for every tab: enabling the account again does not log it back in
        $this->admin->setDisabledAt(null);
        $client->request('GET', self::url('domain_name', '/api/me'));
        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }
}
