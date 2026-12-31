<?php

namespace App\BooksBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Which series a shelf, or a sub-folder of it, is on the two sites, and where its files come from.
 */
trait SeriesSourcesTrait
{
    #[ORM\Column(name: 'ranobedb_id', nullable: true)]
    private ?int $ranobedbId = null;

    /** Null when it is not matched with any */
    #[ORM\Column(name: 'mangabaka_id', nullable: true)]
    private ?int $mangabakaId = null;

    /** The web page an admin says the files come from */
    #[ORM\Column(length: 2000, nullable: true)]
    private ?string $originalUrl = null;

    /** Who translated it, as an admin writes it */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $translationGroup = null;

    public function getRanobedbId(): ?int
    {
        return $this->ranobedbId;
    }

    public function setRanobedbId(?int $ranobedbId): static
    {
        $this->ranobedbId = $ranobedbId;

        return $this;
    }

    public function getMangabakaId(): ?int
    {
        return $this->mangabakaId;
    }

    public function setMangabakaId(?int $mangabakaId): static
    {
        $this->mangabakaId = $mangabakaId;

        return $this;
    }

    public function getOriginalUrl(): ?string
    {
        return $this->originalUrl;
    }

    public function setOriginalUrl(?string $originalUrl): static
    {
        $this->originalUrl = $originalUrl;

        return $this;
    }

    public function getTranslationGroup(): ?string
    {
        return $this->translationGroup;
    }

    public function setTranslationGroup(?string $translationGroup): static
    {
        $this->translationGroup = $translationGroup;

        return $this;
    }
}
