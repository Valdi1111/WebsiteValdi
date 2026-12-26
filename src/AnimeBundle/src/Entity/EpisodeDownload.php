<?php

namespace App\AnimeBundle\Entity;

use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

#[ORM\Index(name: 'IDX_state', columns: ['state'])]
#[ORM\Index(name: 'IDX_provider', columns: ['provider'])]
#[ORM\Table(name: 'anime_episode_download')]
#[ORM\Entity(repositoryClass: EpisodeDownloadRepository::class)]
class EpisodeDownload
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $episodeUrl = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $originalEpisode = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $episode = null;

    /**
     * Normalized episode numbers (e.g. [7.0, 8.0] or [7.5])
     *
     * @var array<int|float>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $episodes = [];

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $downloadUrl = null;

    #[ORM\Column(length: 50, enumType: EpisodeDownloadState::class, options: ["default" => EpisodeDownloadState::created])]
    private ?EpisodeDownloadState $state = EpisodeDownloadState::created;

    /** The library the folder is relative to (see Library): the one of the season folder when the download got its folder */
    #[ORM\Column(name: 'library_type', length: 20, enumType: Library::class, options: ['default' => Library::series])]
    private Library $library = Library::series;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $folder = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $originalFile = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $file = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, insertable: false, updatable: false, options: ["default" => new CurrentTimestamp()])]
    private ?\DateTimeInterface $created = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $started = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $completed = null;

    #[ORM\Column(length: 50)]
    private ?string $provider = null;

    /**
     * When the download was accepted for its series: at creation, or when "switch provider" accepted a rejected one.
     * The series follows the provider of its most recently accepted download. Null for refused downloads; downloads
     * recorded before this column existed count from their creation time (getAcceptanceTime()).
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $acceptedAt = null;

    /**
     * When the download was marked as removed in the library check: its file is gone on purpose. The state stays as
     * it is; the same episode arriving again only refreshes its page (EpisodeDownloadManager::processExisting()), and
     * the mark is cleared when a download of it completes again ("Redownload").
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $removedAt = null;

    /** @var Collection<int, EpisodeDownloadAttempt> */
    #[ORM\OneToMany(targetEntity: EpisodeDownloadAttempt::class, mappedBy: 'episodeDownload', cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['id' => \SortDirection::Ascending])]
    private Collection $attempts;

    /** @var Collection<int, EpisodeDownloadTracker> */
    #[ORM\OneToMany(targetEntity: EpisodeDownloadTracker::class, mappedBy: 'episodeDownload', cascade: ['persist', 'remove'], indexBy: 'tracker')]
    private Collection $trackers;

    public function __construct()
    {
        $this->attempts = new ArrayCollection();
        $this->trackers = new ArrayCollection();
    }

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

    public function getOriginalEpisode(): ?string
    {
        return $this->originalEpisode;
    }

    public function setOriginalEpisode(?string $originalEpisode): static
    {
        $this->originalEpisode = $originalEpisode;

        return $this;
    }

    public function getEpisode(): ?string
    {
        return $this->episode;
    }

    public function setEpisode(?string $episode): static
    {
        $this->episode = $episode;

        return $this;
    }

    /**
     * @return array<int|float>|null
     */
    public function getEpisodes(): ?array
    {
        return $this->episodes;
    }

    /**
     * @param array<int|float>|null $episodes
     */
    public function setEpisodes(?array $episodes): static
    {
        $this->episodes = $episodes;

        return $this;
    }

    public function getDownloadUrl(): ?string
    {
        return $this->downloadUrl;
    }

    public function setDownloadUrl(?string $downloadUrl): static
    {
        $this->downloadUrl = $downloadUrl;

        return $this;
    }

    public function getState(): ?EpisodeDownloadState
    {
        return $this->state;
    }

    public function setState(EpisodeDownloadState $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function getLibrary(): Library
    {
        return $this->library;
    }

    public function setLibrary(Library $library): static
    {
        $this->library = $library;

        return $this;
    }

    public function getFolder(): ?string
    {
        return $this->folder;
    }

    public function setFolder(?string $folder): static
    {
        $this->folder = $folder;

        return $this;
    }

    public function getOriginalFile(): ?string
    {
        return $this->originalFile;
    }

    public function setOriginalFile(?string $originalFile): static
    {
        $this->originalFile = $originalFile;

        return $this;
    }

    public function getFile(): ?string
    {
        return $this->file;
    }

    public function setFile(?string $file): static
    {
        $this->file = $file;

        return $this;
    }

    public function getCreated(): ?\DateTimeInterface
    {
        return $this->created;
    }

    public function getStarted(): ?\DateTimeInterface
    {
        return $this->started;
    }

    public function setStarted(?\DateTimeInterface $started): static
    {
        $this->started = $started;

        return $this;
    }

    public function getCompleted(): ?\DateTimeInterface
    {
        return $this->completed;
    }

    public function setCompleted(?\DateTimeInterface $completed): static
    {
        $this->completed = $completed;

        return $this;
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

    public function getAcceptedAt(): ?\DateTimeInterface
    {
        return $this->acceptedAt;
    }

    public function setAcceptedAt(?\DateTimeInterface $acceptedAt): static
    {
        $this->acceptedAt = $acceptedAt;

        return $this;
    }

    public function getRemovedAt(): ?\DateTimeInterface
    {
        return $this->removedAt;
    }

    public function setRemovedAt(?\DateTimeInterface $removedAt): static
    {
        $this->removedAt = $removedAt;

        return $this;
    }

    /**
     * Time used to pick the provider of a series: acceptance time, else creation time (downloads recorded before
     * acceptance times existed).
     */
    #[Ignore]
    public function getAcceptanceTime(): ?\DateTimeInterface
    {
        return $this->acceptedAt ?? $this->created;
    }

    /**
     * @return Collection<int, EpisodeDownloadAttempt>
     */
    #[Ignore]
    public function getAttempts(): Collection
    {
        return $this->attempts;
    }

    public function addAttempt(EpisodeDownloadAttempt $attempt): static
    {
        if (!$this->getAttempts()->contains($attempt)) {
            $this->attempts[] = $attempt;
            $attempt->setEpisodeDownload($this);
        }

        return $this;
    }

    public function removeAttempt(EpisodeDownloadAttempt $attempt): static
    {
        if ($this->getAttempts()->removeElement($attempt)) {
            if ($attempt->getEpisodeDownload() === $this) {
                $attempt->setEpisodeDownload(null);
            }
        }

        return $this;
    }

    /**
     * Returns the latest attempt (attempts are ordered by id)
     */
    public function getLastAttempt(): ?EpisodeDownloadAttempt
    {
        return $this->attempts->last() ?: null;
    }

    /**
     * Whether one of the attempts completed: the file was downloaded at least once.
     */
    #[Ignore]
    public function hasCompletedAttempt(): bool
    {
        return $this->attempts->exists(static fn ($_, EpisodeDownloadAttempt $attempt): bool => $attempt->getState() === EpisodeDownloadState::completed);
    }

    /**
     * @return Collection<int, EpisodeDownloadTracker>
     */
    public function getTrackers(): Collection
    {
        return $this->trackers;
    }

    public function addTracker(EpisodeDownloadTracker $tracker): static
    {
        if (!$this->getTrackers()->contains($tracker)) {
            $this->trackers[] = $tracker;
            $tracker->setEpisodeDownload($this);
        }

        return $this;
    }

    public function removeTracker(EpisodeDownloadTracker $tracker): static
    {
        if ($this->getTrackers()->removeElement($tracker)) {
            if ($tracker->getEpisodeDownload() === $this) {
                $tracker->setEpisodeDownload(null);
            }
        }

        return $this;
    }

    /**
     * Returns the tracker marked as the execution trigger.
     */
    public function getTriggerTracker(): ?EpisodeDownloadTracker
    {
        return $this->trackers->findFirst(static fn ($_, EpisodeDownloadTracker $tracker): bool => $tracker->isTrigger());
    }

    public function getTracker(string $trackerName): ?EpisodeDownloadTracker
    {
        return $this->trackers->get($trackerName);
    }

}
