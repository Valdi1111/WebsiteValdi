<?php

namespace App\Tests\CoreBundle\ReleaseNotes;

use App\CoreBundle\Exception\ReleaseNotesUnavailableException;
use App\CoreBundle\Model\ReleaseNotes\ReleaseNotesView;
use App\CoreBundle\Service\ReleaseNotes\ReleaseNotesProvider;
use App\CoreBundle\Service\ReleaseNotes\ReleaseNotesRenderer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class ReleaseNotesProviderTest extends TestCase
{
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
    }

    public function testReadsTheReleasesOnceForEachVersion(): void
    {
        $client = self::github(self::releases('v2.10.0', 'v2.9.1'), self::releases('v2.11.0', 'v2.10.0', 'v2.9.1'));

        $releases = $this->provider($client, 'v2.10.0')->getReleases();
        $this->provider($client, 'v2.10.0')->getReleases();

        $this->assertSame(1, $client->getRequestsCount());
        $this->assertEquals(new ReleaseNotesView(
            'v2.10.0',
            'Title of v2.10.0',
            new \DateTimeImmutable('2026-12-26T19:20:37Z'),
            'https://github.com/Valdi1111/WebsiteValdi/releases/tag/v2.10.0',
            '<p>Text.</p>',
        ), $releases[0]);

        $this->assertSame(['v2.11.0', 'v2.10.0', 'v2.9.1'], self::versions($this->provider($client, 'v2.11.0')));
        $this->assertSame(2, $client->getRequestsCount());
    }

    public function testLeavesOutTheReleasesNewerThanTheSite(): void
    {
        $client = self::github(self::releases('v2.10.0', 'v2.9.1', 'v2.9.0'));

        $this->assertSame(['v2.9.1', 'v2.9.0'], self::versions($this->provider($client, 'v2.9.1')));
    }

    public function testGivesEveryReleaseWhenTheVersionIsUnknown(): void
    {
        $client = self::github(self::releases('v2.10.0', 'v2.9.1'));

        $this->assertSame(['v2.10.0', 'v2.9.1'], self::versions($this->provider($client, null)));
    }

    public function testTriesAgainAfterAnErrorOfGithub(): void
    {
        // The answer of GitHub over its limit of 60 requests an hour
        $client = self::github(new JsonMockResponse(['message' => 'API rate limit exceeded'], ['http_code' => 403]), self::releases('v2.10.0'));
        $provider = $this->provider($client, 'v2.10.0');

        try {
            $provider->getReleases();
            $this->fail('The error of GitHub was not reported.');
        } catch (ReleaseNotesUnavailableException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }

        $this->assertSame(['v2.10.0'], self::versions($provider));
    }

    private function provider(MockHttpClient $client, ?string $version): ReleaseNotesProvider
    {
        return new ReleaseNotesProvider($client, $this->cache, new ReleaseNotesRenderer(), $version);
    }

    private static function github(MockResponse ...$responses): MockHttpClient
    {
        return new MockHttpClient($responses, 'https://api.github.com/');
    }

    private static function releases(string ...$versions): JsonMockResponse
    {
        return new JsonMockResponse(array_map(static fn (string $version): array => [
            'tag_name' => $version,
            'html_url' => 'https://github.com/Valdi1111/WebsiteValdi/releases/tag/'.$version,
            'published_at' => '2026-12-26T19:20:37Z',
            'body' => "# $version: Title of $version\n\nText.",
        ], $versions));
    }

    /**
     * @return list<string>
     */
    private static function versions(ReleaseNotesProvider $provider): array
    {
        return array_map(static fn (ReleaseNotesView $release): string => $release->version, $provider->getReleases());
    }
}
