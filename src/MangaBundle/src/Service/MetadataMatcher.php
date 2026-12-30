<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataTitle;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\MangaBundle\Entity\Series;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Finds the series of MangaBaka that a series of the library is, only when it is certain: its title, or the name of its
 * folder, is one of the titles of exactly one result, among the ones of the type the library holds. Any other series is
 * matched by an admin.
 */
class MetadataMatcher
{
    public function __construct(private readonly MangaBakaClient $client)
    {
    }

    /**
     * @return int|null its id, null when it is not certain
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function find(Series $series): ?int
    {
        $content = $series->getLibrary()->getContent();
        $searched = [];
        foreach ([$series->getTitle(), $series->getPath()] as $name) {
            $text = MetadataTitle::searchText($name);
            $wanted = array_filter([MetadataTitle::normalize($name), MetadataTitle::normalize($text)]);
            if ($wanted === [] || array_intersect($wanted, $searched) !== []) {
                continue;
            }
            $searched = [...$searched, ...$wanted];

            $found = array_values(array_filter(
                $this->client->search($text),
                static fn (MetadataSeries $result): bool => $content->accepts($result->type) && array_intersect(array_map(MetadataTitle::normalize(...), $result->titles), $wanted) !== [],
            ));
            if ($found !== []) {
                return count($found) === 1 ? $found[0]->id : null;
            }
        }

        return null;
    }
}
