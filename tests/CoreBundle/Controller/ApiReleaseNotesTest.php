<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Service\ReleaseNotes\ReleaseNotesProvider;
use App\CoreBundle\Service\ReleaseNotes\ReleaseNotesRenderer;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/release-notes through the whole HTTP stack, without a database.
 */
class ApiReleaseNotesTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    #[DataProviderExternal(ProfileControllersTest::class, 'hostParameters')]
    public function testGivesTheNotesOnEverySubdomain(string $hostParameter): void
    {
        $client = $this->createClientWithGithub(new JsonMockResponse([[
            'tag_name' => 'v2.18.0',
            'html_url' => 'https://github.com/Valdi1111/WebsiteValdi/releases/tag/v2.18.0',
            'published_at' => '2026-12-28T20:06:01Z',
            'body' => "# v2.18.0: The manga site, rebuilt\n\nText.",
        ]]));
        $this->logIn($client, $this->createUser(['ROLE_USER']));

        $client->request('GET', self::url($hostParameter, '/api/release-notes'));

        $this->assertResponseIsSuccessful();
        $this->assertSame([[
            'version' => 'v2.18.0',
            'title' => 'The manga site, rebuilt',
            'published_at' => '2026-12-28T20:06:01+00:00',
            'url' => 'https://github.com/Valdi1111/WebsiteValdi/releases/tag/v2.18.0',
            'html' => '<p>Text.</p>',
        ]], self::jsonResponse($client));
    }

    public function testAnswers503WithAReasonWhenGithubDoesNotAnswer(): void
    {
        $client = $this->createClientWithGithub(new MockResponse('', ['error' => 'Could not resolve host']));
        $this->logIn($client, $this->createUser(['ROLE_USER']));

        $client->request('GET', self::url('games.domain_name', '/api/release-notes'));

        $this->assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        $this->assertSame('GitHub did not answer: try again in a few minutes.', self::jsonResponse($client)['detail']);
    }

    public function testAnswers401WhenNotLoggedIn(): void
    {
        $client = $this->createClientWithGithub();

        $client->request('GET', self::url('games.domain_name', '/api/release-notes'));

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function createClientWithGithub(MockResponse ...$responses): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->set(ReleaseNotesProvider::class, new ReleaseNotesProvider(
            new MockHttpClient($responses, 'https://api.github.com/'),
            new ArrayAdapter(),
            new ReleaseNotesRenderer(),
            'v2.18.0',
        ));

        return $client;
    }
}
