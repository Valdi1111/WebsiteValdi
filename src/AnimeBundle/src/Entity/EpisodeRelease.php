<?php

namespace App\AnimeBundle\Entity;

use App\AnimeBundle\Model\TrackerIdentifier;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Index(name: 'IDX_episode_url', columns: ['episode_url'])]
#[ORM\Index(name: 'IDX_provider', columns: ['provider'])]
#[ORM\UniqueConstraint(name: 'IDX_episode_url_provider', columns: ['episode_url', 'provider'])]
#[ORM\Table(name: 'anime_episode_release')]
#[ORM\Entity(repositoryClass: EpisodeReleaseRepository::class)]
class EpisodeRelease
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $episodeUrl = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, insertable: false, updatable: false, options: ["default" => new CurrentTimestamp()])]
    private ?\DateTimeInterface $created = null;
    #[ORM\Column(length: 50)]
    private ?string $provider = null;

    /**
     * The provider episode number of a download that an admin deleted: the automatic check does not download that episode
     * of this anime page again (EpisodeDownloadManager::wasDeleted()). Null for the pages the check only recorded.
     */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $deletedEpisode = null;

    /**
     * The series (trigger tracker and id) of the deleted download: the automatic downloads of the other providers do not
     * bring the episode back either. Null when only this provider must not (DownloadDeleter::rememberDeletion()).
     */
    #[ORM\Column(length: 50, nullable: true)]
    private ?string $deletedTracker = null;

    #[ORM\Column(nullable: true, options: ['unsigned' => true])]
    private ?int $deletedTrackerId = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEpisodeUrl(): ?string
    {
        return $this->episodeUrl;
    }

    public function setEpisodeUrl(string $episodeUrl): static
    {
        $this->episodeUrl = $episodeUrl;

        return $this;
    }

    public function getCreated(): ?\DateTimeInterface
    {
        return $this->created;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
    }

    public function setProvider(string $provider): static
    {
        $this->provider = $provider;

        return $this;
    }

    public function getDeletedEpisode(): ?string
    {
        return $this->deletedEpisode;
    }

    public function setDeletedEpisode(?string $deletedEpisode): static
    {
        $this->deletedEpisode = $deletedEpisode;

        return $this;
    }

    public function getDeletedTracker(): ?string
    {
        return $this->deletedTracker;
    }

    public function getDeletedTrackerId(): ?int
    {
        return $this->deletedTrackerId;
    }

    public function setDeletedSeries(TrackerIdentifier $series): static
    {
        $this->deletedTracker = $series->getTracker();
        $this->deletedTrackerId = $series->getTrackerId();

        return $this;
    }

}
