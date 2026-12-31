<?php

namespace App\CoreBundle\Service\Metadata;

use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataTitle;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Finds the series of MangaBaka that a series of the site is, only when it is certain: one of its names is one of the
 * titles of exactly one result, among the ones of a type it can have. Any other series is matched by an admin.
 */
class MetadataMatcher
{
    public function __construct(private readonly MangaBakaClient $client)
    {
    }

    /**
     * @param list<string>            $names   of the series on the site, the first one that finds something counts
     * @param \Closure(?string): bool $accepts whether the series can have this type of MangaBaka
     * @param bool                    $novels  look among the novels, and not among the other types
     *
     * @return int|null its id, null when it is not certain
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function find(array $names, \Closure $accepts, bool $novels = false): ?int
    {
        $searched = [];
        foreach ($names as $name) {
            $text = MetadataTitle::searchText($name);
            $wanted = array_filter([MetadataTitle::normalize($name), MetadataTitle::normalize($text)]);
            if ($wanted === [] || array_intersect($wanted, $searched) !== []) {
                continue;
            }
            $searched = [...$searched, ...$wanted];

            $found = array_values(array_filter(
                $this->client->search($text, $novels),
                static fn (MetadataSeries $result): bool => $accepts($result->type) && array_intersect(array_map(MetadataTitle::normalize(...), $result->titles), $wanted) !== [],
            ));
            if ($found !== []) {
                return count($found) === 1 ? $found[0]->id : null;
            }
        }

        return null;
    }
}
