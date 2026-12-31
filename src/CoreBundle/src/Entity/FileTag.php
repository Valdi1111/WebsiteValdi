<?php

namespace App\CoreBundle\Entity;

use App\CoreBundle\Model\FileManager\FileTagColor;
use App\CoreBundle\Repository\FileTagRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A tag of a file manager (FileTagsTrait), the same for all its users. TaggedFile has the files with it.
 *
 * Written and read by FileTagRepository, without the entity manager: this class is its table.
 */
#[ORM\UniqueConstraint(name: 'IDX_filemanager_tag_name', columns: ['file_manager', 'name'])]
#[ORM\Table(name: 'filemanager_tag')]
#[ORM\Entity(repositoryClass: FileTagRepository::class)]
class FileTag
{
    public const int NAME_MAX_LENGTH = 50;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Which root it is of: FileManagerTrait::getFileManagerKey() */
    #[ORM\Column(length: 32)]
    private string $fileManager;

    /** With the collation of the database, which ignores case and accents: "Dub" and "dub" are one tag */
    #[ORM\Column(length: self::NAME_MAX_LENGTH)]
    private string $name;

    #[ORM\Column(length: 16)]
    private FileTagColor $color;
}
