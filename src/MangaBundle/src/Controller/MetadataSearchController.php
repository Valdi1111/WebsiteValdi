<?php

namespace App\MangaBundle\Controller;

use App\MangaBundle\Model\Api\MetadataSearchQuery;
use App\MangaBundle\Model\CoverAddress;
use App\MangaBundle\Model\MetadataSeries;
use App\MangaBundle\Service\Release\MangaBakaClient;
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

    private const int COVER_WIDTH = 180;

    /**
     * {results}: the first ones, without the novels.
     */
    #[Route('/api/metadata/search', name: 'api_metadata_search', methods: ['GET'], format: 'json')]
    public function search(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] MetadataSearchQuery $query,
        MangaBakaClient $client,
    ): Response {
        return $this->json(['results' => array_map(static fn (MetadataSeries $series): array => [
            'id' => $series->id,
            'title' => $series->title,
            'native_title' => $series->nativeTitle,
            'type' => $series->type,
            'status' => $series->status,
            'year' => $series->year,
            'total_chapters' => $series->totalChapters,
            'authors' => $series->authors,
            'description' => $series->description,
            'cover_url' => $series->cover === null ? null : CoverAddress::url($series->cover, self::COVER_WIDTH),
            'url' => MetadataSeries::url($series->id),
        ], $this->ask(static fn (): array => $client->search(trim($query->q))))]);
    }
}
