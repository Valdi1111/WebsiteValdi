<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/activity/{site}, its details and "Stop" through the whole HTTP stack, without a database.
 */
class ApiActivityTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string ID = '0b7a3f0e-5f0c-4a55-9d0a-3d0f6a1c2b11';

    public function testTheOperationsOfTheSite(): void
    {
        $client = $this->client(['ROLE_ADMIN_MANGA']);
        $row = $this->logOperation(ActivitySite::Manga);

        $this->assertSame(['activities' => [$row]], $this->ask($client, '/api/activity/manga'));
        $this->assertSame(['groups' => [['title' => 'Errors', 'items' => [['text' => 'A: It is broken.', 'link' => null]]]]], $this->ask($client, '/api/activity/manga/' . self::ID));
    }

    public function testEachSiteHasItsOwn(): void
    {
        $client = $this->client(['ROLE_ADMIN_MANGA', 'ROLE_ADMIN_BOOKS']);
        $this->logOperation(ActivitySite::Manga);

        $this->assertSame(['activities' => []], $this->ask($client, '/api/activity/books'));
        $this->ask($client, '/api/activity/books/' . self::ID, Response::HTTP_NOT_FOUND);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function refusals(): iterable
    {
        yield 'the site of other admins' => ['/api/activity/manga', Response::HTTP_FORBIDDEN];
        yield 'its details' => ['/api/activity/manga/' . self::ID, Response::HTTP_FORBIDDEN];
        yield 'a site without operations' => ['/api/activity/games', Response::HTTP_NOT_FOUND];
        yield 'details that are not there' => ['/api/activity/books/' . self::ID, Response::HTTP_NOT_FOUND];
    }

    #[DataProvider('refusals')]
    public function testWhatIsNotAnswered(string $path, int $status): void
    {
        $client = $this->client(['ROLE_USER_MANGA', 'ROLE_ADMIN', 'ROLE_ADMIN_BOOKS']);
        $this->logOperation(ActivitySite::Manga);

        $this->ask($client, $path, $status);
    }

    public function testARunIsStopped(): void
    {
        $client = $this->client(['ROLE_ADMIN_MANGA']);
        $stop = '/api/activity/manga/' . self::ID . '/stop';
        $this->logOperation(ActivitySite::Manga, ['status' => 'queued', 'ended_at' => null, 'can_stop' => true]);

        $this->ask($client, $stop, method: 'POST');
        $this->assertSame(['stopped'], array_column($this->ask($client, '/api/activity/manga')['activities'], 'status'));

        $this->ask($client, $stop, Response::HTTP_CONFLICT, 'POST');
    }

    public function testOnlyTheAdminsOfTheSiteStopARun(): void
    {
        $client = $this->client(['ROLE_USER_MANGA', 'ROLE_ADMIN', 'ROLE_ADMIN_BOOKS']);
        $this->logOperation(ActivitySite::Manga, ['status' => 'running', 'ended_at' => null, 'can_stop' => true]);

        $this->ask($client, '/api/activity/manga/' . self::ID . '/stop', Response::HTTP_FORBIDDEN, 'POST');

        $this->assertFalse(static::getContainer()->get(ActivityLog::class)->isStopping(ActivitySite::Manga, self::ID));
    }

    public function testAnswers401WhenNotLoggedIn(): void
    {
        $client = $this->createClientWithoutDatabase();

        $this->ask($client, '/api/activity/manga', Response::HTTP_UNAUTHORIZED);
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles): KernelBrowser
    {
        foreach ($roles as $role) {
            $this->roles[$role] = self::role($role, $role, null, self::role('ROLE_USER', 'User', null));
        }
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->get('core.activity.cache')->clear();
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed> as the panel gets it
     */
    private function logOperation(ActivitySite $site, array $values = []): array
    {
        $now = new \DateTimeImmutable()->format(\DATE_ATOM);
        $row = $values + [
            'id' => self::ID,
            'key' => "$site->value.scan.3",
            'title' => 'Scan',
            'library' => ['id' => 3, 'name' => 'Manga'],
            'link' => '/libraries/3',
            'pages' => [],
            'can_stop' => false,
            'status' => 'completed',
            'processed' => 2,
            'total' => 2,
            'in_bytes' => false,
            'errors_count' => 1,
            'error' => null,
            'result' => '2 series: no changes',
            'has_details' => true,
            'queued_at' => $now,
            'started_at' => $now,
            'ended_at' => $now,
        ];
        static::getContainer()->get(ActivityLog::class)->save($site, $row, [['title' => 'Errors', 'items' => [['text' => 'A: It is broken.', 'link' => null]]]], 86400);

        return $row;
    }

    /**
     * @return array<mixed>
     */
    private function ask(KernelBrowser $client, string $path, int $status = Response::HTTP_OK, string $method = 'GET'): array
    {
        $client->request($method, self::url('manga.domain_name', $path));
        self::assertResponseStatusCodeSame($status);

        return self::jsonResponse($client);
    }
}
