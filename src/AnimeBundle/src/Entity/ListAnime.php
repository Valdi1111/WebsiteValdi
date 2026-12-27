<?php

namespace App\AnimeBundle\Entity;

use App\AnimeBundle\Model\ListAnimeAiringStatus;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\ListAnimeType;
use App\AnimeBundle\Model\Nsfw;
use App\AnimeBundle\Repository\ListAnimeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Index(name: 'IDX_tracker', columns: ['tracker'])]
#[ORM\Table(name: 'anime_list')]
#[ORM\Entity(repositoryClass: ListAnimeRepository::class)]
class ListAnime
{
    #[ORM\Id]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Id]
    #[ORM\Column(length: 50)]
    private ?string $tracker = null;

    #[ORM\Column(length: 255, nullable: false, options: ['default' => ""])]
    private ?string $title = '';

    #[ORM\Column(length: 255, nullable: false, options: ['default' => ""])]
    private ?string $titleEn = '';

    #[ORM\Column(length: 50, nullable: false, enumType: Nsfw::class, options: ['default' => Nsfw::white])]
    private ?Nsfw $nsfw = Nsfw::white;

    #[ORM\Column(length: 50, nullable: false, enumType: ListAnimeType::class, options: ['default' => ListAnimeType::unknown])]
    private ?ListAnimeType $mediaType = ListAnimeType::unknown;

    #[ORM\Column(nullable: false, options: ['default' => "0"])]
    private ?int $numEpisodes = 0;

    #[ORM\Column(length: 50, nullable: false, enumType: ListAnimeStatus::class, options: ['default' => ListAnimeStatus::watching])]
    private ?ListAnimeStatus $status = ListAnimeStatus::watching;

    #[ORM\Column(nullable: false, options: ['default' => "0"])]
    private ?int $numEpisodesWatched = 0;

    /** From 1 to 10, null: no score */
    #[ORM\Column(nullable: true)]
    private ?int $score = null;

    /** null: unknown */
    #[ORM\Column(length: 50, nullable: true, enumType: ListAnimeAiringStatus::class)]
    private ?ListAnimeAiringStatus $airingStatus = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function getTracker(): string
    {
        return $this->tracker;
    }

    public function setTracker(string $tracker): static
    {
        $this->tracker = $tracker;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getTitleEn(): string
    {
        return $this->titleEn;
    }

    public function setTitleEn(string $titleEn): static
    {
        $this->titleEn = $titleEn;

        return $this;
    }

    public function getNsfw(): Nsfw
    {
        return $this->nsfw;
    }

    public function setNsfw(Nsfw $nsfw): static
    {
        $this->nsfw = $nsfw;

        return $this;
    }

    public function getMediaType(): ListAnimeType
    {
        return $this->mediaType;
    }

    public function setMediaType(ListAnimeType $mediaType): static
    {
        $this->mediaType = $mediaType;

        return $this;
    }

    public function getNumEpisodes(): int
    {
        return $this->numEpisodes;
    }

    public function setNumEpisodes(int $numEpisodes): static
    {
        $this->numEpisodes = $numEpisodes;

        return $this;
    }

    public function getStatus(): ListAnimeStatus
    {
        return $this->status;
    }

    public function setStatus(ListAnimeStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getNumEpisodesWatched(): int
    {
        return $this->numEpisodesWatched;
    }

    public function setNumEpisodesWatched(int $numEpisodesWatched): static
    {
        $this->numEpisodesWatched = $numEpisodesWatched;

        return $this;
    }

    public function getScore(): ?int
    {
        return $this->score;
    }

    public function setScore(?int $score): static
    {
        // The trackers say 0 for no score
        $this->score = $score ?: null;

        return $this;
    }

    public function getAiringStatus(): ?ListAnimeAiringStatus
    {
        return $this->airingStatus;
    }

    public function setAiringStatus(?ListAnimeAiringStatus $airingStatus): static
    {
        $this->airingStatus = $airingStatus;

        return $this;
    }

}
