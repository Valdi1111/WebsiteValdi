<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Controller\MetadataRequestTrait;
use App\CoreBundle\Model\Metadata\MetadataSearchQuery;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The search on MangaBaka of an admin who matches a series.
 */
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
class MetadataSearchController extends AbstractController
{
    use MetadataRequestTrait;

    /**
     * {results}: the first ones, without the novels.
     */
    #[Route('/api/metadata/search', name: 'api_metadata_search', methods: ['GET'], format: 'json')]
    public function search(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] MetadataSearchQuery $query,
        MangaBakaClient $client,
    ): Response {
        $results = $this->ask(static fn (): array => $client->search(trim($query->q)));

        return $this->json(['results' => array_map(static fn (MetadataSeries $series): array => $series->toSearchResult(), $results)]);
    }
}
