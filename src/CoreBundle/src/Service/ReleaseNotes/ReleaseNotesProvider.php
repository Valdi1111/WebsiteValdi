<?php

namespace App\CoreBundle\Service\ReleaseNotes;

use App\CoreBundle\Exception\ReleaseNotesUnavailableException;
use App\CoreBundle\Model\ReleaseNotes\ReleaseNotesView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The notes of the last releases, read from GitHub once for each version of the site.
 */
class ReleaseNotesProvider
{
    /** The repository is public: no token. GitHub answers the last 30 releases */
    private const string RELEASES_PATH = 'repos/Valdi1111/WebsiteValdi/releases';

    public function __construct(
        #[Target('github.client')]
        private readonly HttpClientInterface $client,
        #[Target('core.release_notes.cache')]
        private readonly CacheInterface $cache,
        private readonly ReleaseNotesRenderer $renderer,
        #[Autowire(param: 'core.app_version')]
        private readonly ?string $version,
    ) {
    }

    /**
     * @return list<ReleaseNotesView> the newest first, up to the version of the site
     *
     * @throws ReleaseNotesUnavailableException when GitHub does not answer; the next call tries again
     */
    public function getReleases(): array
    {
        return $this->cache->get($this->version ?? 'unknown', $this->fetchReleases(...));
    }

    /**
     * @return list<ReleaseNotesView>
     */
    private function fetchReleases(): array
    {
        try {
            $releases = $this->client->request('GET', self::RELEASES_PATH)->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new ReleaseNotesUnavailableException($e);
        }

        $views = [];
        foreach ($releases as $release) {
            // A release is on GitHub before its deploy ends
            if ($this->version !== null && version_compare($release['tag_name'], $this->version, '>')) {
                continue;
            }
            $notes = $release['body'] ?? '';
            $views[] = new ReleaseNotesView(
                $release['tag_name'],
                $this->renderer->getTitle($notes),
                new \DateTimeImmutable($release['published_at']),
                $release['html_url'],
                $this->renderer->toHtml($notes),
            );
        }

        return $views;
    }
}
