<?php

namespace App\CoreBundle\Entity;

use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What the metadata of a series and the ones of a part of it have in common: the locks, and the cover, whose file is in
 * CoverStore. A class that uses it is a MetadataInterface, and lists in FIELDS the fields that can be locked.
 */
trait MetadataFieldsTrait
{
    /**
     * The fields that no refresh changes: an admin did
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $lockedFields = [];

    #[ORM\Column(length: 20, enumType: CoverSource::class, options: ['default' => CoverSource::Page])]
    private CoverSource $coverSource = CoverSource::Page;

    /** Which image is stored, null without one. It is in the URL of the cover, which changes with the image */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $coverVersion = null;

    /** When MangaBaka was read, null when what is here does not come from it */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $fetched = null;

    /**
     * The folder of its cover in CoverStore. It must hold a "/": the covers made from a file have the id of its row as
     * their path.
     */
    abstract public function getCoverFolder(): string;

    /**
     * @return list<string>
     */
    public function getLockedFields(): array
    {
        return $this->lockedFields;
    }

    /**
     * @param array<string> $fields the ones that are not in FIELDS are left out
     */
    public function setLockedFields(array $fields): static
    {
        $this->lockedFields = array_values(array_intersect(self::FIELDS, $fields));

        return $this;
    }

    public function isLocked(string $field): bool
    {
        return in_array($field, $this->lockedFields, true);
    }

    public function lock(string ...$fields): static
    {
        return $this->setLockedFields([...$this->lockedFields, ...$fields]);
    }

    public function unlock(string $field): static
    {
        return $this->setLockedFields(array_diff($this->lockedFields, [$field]));
    }

    public function getCoverSource(): CoverSource
    {
        return $this->coverSource;
    }

    public function getCoverVersion(): ?string
    {
        return $this->coverVersion;
    }

    /**
     * @return string|null the path of the stored cover, for CoverStore and LiipImagine
     */
    public function getCoverPath(): ?string
    {
        return $this->coverVersion === null ? null : $this->getCoverFolder() . '/' . $this->coverVersion;
    }

    /**
     * @param ?string $version null only for the automatic cover, from the files
     */
    public function setCover(CoverSource $source, ?string $version = null): static
    {
        $this->coverSource = $source;
        $this->coverVersion = $version;

        return $this;
    }

    public function getFetched(): ?\DateTimeImmutable
    {
        return $this->fetched;
    }

    /**
     * Whether its cover is the choice of an admin, and not the automatic one.
     */
    public function hasChosenCover(): bool
    {
        return $this->isLocked('cover') || $this->coverSource === CoverSource::Upload;
    }

    /**
     * Whether an admin changed something here.
     */
    public function isCorrected(): bool
    {
        return $this->lockedFields !== [] || $this->hasChosenCover();
    }

    /**
     * Says everything that another row says, but what the row is about.
     *
     * @param static $other
     */
    public function copyFrom(MetadataInterface $other): static
    {
        foreach (get_object_vars($other) as $name => $value) {
            if (!is_object($value) || $value instanceof \UnitEnum || $value instanceof \DateTimeInterface) {
                $this->$name = $value;
            }
        }

        return $this;
    }

    /**
     * Takes what an admin changed in another row, with its locks. The title is not here.
     *
     * @param static $other
     * @param bool   $overwrite also the fields that an admin changed here
     */
    public function adopt(MetadataInterface $other, bool $overwrite = false): static
    {
        foreach (array_diff($other->lockedFields, ['title', 'cover'], $overwrite ? [] : $this->lockedFields) as $field) {
            // "release_date" is $releaseDate
            $property = lcfirst(str_replace('_', '', ucwords($field, '_')));
            $this->$property = $other->$property;
        }
        if ($other->hasChosenCover() && ($overwrite || !$this->hasChosenCover())) {
            $this->setCover($other->coverSource, $other->coverVersion);
        }

        return $this->lock(...$other->lockedFields);
    }
}
