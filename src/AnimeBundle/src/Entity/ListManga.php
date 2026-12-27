<?php

namespace App\AnimeBundle\Entity;

use App\AnimeBundle\Model\ListMangaStatus;
use App\AnimeBundle\Model\ListMangaType;
use App\AnimeBundle\Model\Nsfw;
use App\AnimeBundle\Repository\ListMangaRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Index(name: 'IDX_tracker', columns: ['tracker'])]
#[ORM\Table(name: 'manga_list')]
#[ORM\Entity(repositoryClass: ListMangaRepository::class)]
class ListManga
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

    #[ORM\Column(length: 50, nullable: false, enumType: ListMangaType::class, options: ['default' => ListMangaType::unknown])]
    private ?ListMangaType $mediaType = ListMangaType::unknown;

    #[ORM\Column(nullable: false, options: ['default' => "0"])]
    private ?int $numVolumes = 0;

    #[ORM\Column(nullable: false, options: ['default' => "0"])]
    private ?int $numChapters = 0;

    #[ORM\Column(length: 50, nullable: false, enumType: ListMangaStatus::class, options: ['default' => ListMangaStatus::reading])]
    private ?ListMangaStatus $status = ListMangaStatus::reading;

    #[ORM\Column(nullable: false, options: ['default' => "0"])]
    private ?int $numVolumesRead = 0;

    #[ORM\Column(nullable: false, options: ['default' => "0"])]
    private ?int $numChaptersRead = 0;

    /** From 1 to 10, null: no score */
    #[ORM\Column(nullable: true)]
    private ?int $score = null;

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

    public function getMediaType(): ListMangaType
    {
        return $this->mediaType;
    }

    public function setMediaType(ListMangaType $mediaType): static
    {
        $this->mediaType = $mediaType;

        return $this;
    }

    public function getNumVolumes(): int
    {
        return $this->numVolumes;
    }

    public function setNumVolumes(int $numVolumes): static
    {
        $this->numVolumes = $numVolumes;

        return $this;
    }

    public function getNumChapters(): int
    {
        return $this->numChapters;
    }

    public function setNumChapters(int $numChapters): static
    {
        $this->numChapters = $numChapters;

        return $this;
    }

    public function getStatus(): ListMangaStatus
    {
        return $this->status;
    }

    public function setStatus(ListMangaStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getNumVolumesRead(): int
    {
        return $this->numVolumesRead;
    }

    public function setNumVolumesRead(int $numVolumesRead): static
    {
        $this->numVolumesRead = $numVolumesRead;

        return $this;
    }

    public function getNumChaptersRead(): int
    {
        return $this->numChaptersRead;
    }

    public function setNumChaptersRead(int $numChaptersRead): static
    {
        $this->numChaptersRead = $numChaptersRead;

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

}
