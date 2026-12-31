<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * The row with the metadata of a series (SeriesMetadataTrait), whatever a series is on the site.
 */
interface SeriesMetadataInterface extends MetadataInterface
{
    /**
     * What an admin writes. The fields that change are locked.
     *
     * @param list<string> $authors
     * @param list<string> $artists
     * @param list<string> $genres
     */
    public function edit(?string $description, array $authors, array $artists, array $genres, ?MetadataStatus $status, ?int $year): static;

    /**
     * Whether it says nothing of the series, and holds no lock.
     */
    public function isEmpty(): bool;

    public function getDescription(): ?string;

    /**
     * @return list<string>
     */
    public function getAuthors(): array;

    /**
     * @return list<string>
     */
    public function getArtists(): array;

    /**
     * @return list<string>
     */
    public function getGenres(): array;

    public function getStatus(): ?MetadataStatus;

    public function getYear(): ?int;

    public function getType(): ?string;

    public function getContentRating(): ?ContentRating;

    /**
     * In English. Null when it is not known.
     */
    public function isLicensed(): ?bool;

    public function getTotalChapters(): ?int;

    public function getTotalVolumes(): ?int;

    public function getRating(): ?float;

    public function getMalId(): ?int;

    public function getAnilistId(): ?int;

    /**
     * The cover of the series on MangaBaka (CoverAddress), also when the series has another one.
     */
    public function getProviderCover(): ?string;

    public function getFetched(): ?\DateTimeImmutable;

    public function isMatchManual(): bool;
}
