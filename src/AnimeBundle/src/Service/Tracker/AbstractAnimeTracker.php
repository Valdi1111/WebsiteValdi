<?php

namespace App\AnimeBundle\Service\Tracker;

use App\AnimeBundle\Model\TrackerMediaTitle;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

abstract readonly class AbstractAnimeTracker implements AnimeTrackerInterface
{

    public function __construct(
        protected HttpClientInterface $httpClient,
    )
    {
    }

    public function fetchAnimeTitle(int $id): TrackerMediaTitle
    {
        $url = $this->getAnimeUrl($id);

        return new TrackerMediaTitle(
            id: $id,
            url: $url,
            title: $this->scrapeOgTitle($url)
        );
    }

    /**
     * Why the list of a user could not be read, for an answer of the tracker that is not a 200
     *
     * @param string $tracker its name for the users: "MyAnimeList"
     */
    protected static function listError(string $tracker, string $user, int $status): \RuntimeException
    {
        return new \RuntimeException($status === Response::HTTP_NOT_FOUND
            ? "$tracker has no list of the user \"$user\": check the user name in the Settings page."
            : "$tracker answered with the error $status.");
    }

    protected function scrapeOgTitle(string $url): ?string
    {
        try {
            $response = $this->httpClient->request(Request::METHOD_GET, $url);
            $crawler = new Crawler($response->getContent());

            return $crawler
                ->filter('meta[property="og:title"]')
                ->attr('content');
        } catch (\Throwable $e) {
            return null;
        }
    }

}
