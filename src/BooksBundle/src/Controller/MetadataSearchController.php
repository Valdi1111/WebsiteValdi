<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Service\Release\RanobeDbClient;
use App\CoreBundle\Controller\MetadataRequestTrait;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\MetadataSearchQuery;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * The searches of an admin who matches a shelf: on MangaBaka, and on RanobeDB for its number.
 */
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
class MetadataSearchController extends AbstractController
{
    use MetadataRequestTrait;

    /**
     * {results}: the first novels.
     */
    #[Route('/api/metadata/search', name: 'api_metadata_search', methods: ['GET'], format: 'json')]
    public function search(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] MetadataSearchQuery $query,
        MangaBakaClient $client,
    ): Response {
        $results = $this->ask(static fn (): array => $client->search(trim($query->q), true));

        return $this->json(['results' => array_map(static fn (MetadataSeries $series): array => $series->toSearchResult(), $results)]);
    }

    /**
     * {results}: the first series, see RanobeDbClient::search().
     */
    #[Route('/api/ranobedb/search', name: 'api_ranobedb_search', methods: ['GET'], format: 'json')]
    public function searchRanobeDb(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] MetadataSearchQuery $query,
        RanobeDbClient $client,
    ): Response {
        try {
            return $this->json(['results' => $client->search(trim($query->q))]);
        } catch (HttpClientException $e) {
            throw MetadataException::unavailable('RanobeDB does not answer: try again later.', $e);
        }
    }
}
