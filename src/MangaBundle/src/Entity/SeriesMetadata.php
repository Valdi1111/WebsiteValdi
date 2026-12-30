<?php

namespace App\MangaBundle\Entity;

use App\CoreBundle\Entity\SeriesMetadataTrait;
use App\CoreBundle\Model\Metadata\SeriesMetadataInterface;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * What a series is about, from MangaBaka or written by an admin, and its cover. The series of MangaBaka it is matched
 * with is Series::getMangabakaId().
 *
 * Mapped only from this side: an inverse one-to-one on Series would be loaded with every series of the lists.
 */
#[ORM\Table(name: 'manga_series_metadata')]
#[ORM\Entity(repositoryClass: SeriesMetadataRepository::class)]
class SeriesMetadata implements SeriesMetadataInterface
{
    use SeriesMetadataTrait;

    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Series::class)]
    #[ORM\JoinColumn(name: 'series_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Series $series;

    public function __construct(Series $series)
    {
        $this->series = $series;
    }

    public function getSeries(): Series
    {
        return $this->series;
    }

    public function getCoverFolder(): string
    {
        return 'series/' . $this->series->getId();
    }
}
