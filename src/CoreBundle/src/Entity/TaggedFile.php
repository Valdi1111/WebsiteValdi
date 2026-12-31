<?php

namespace App\CoreBundle\Entity;

use App\CoreBundle\Repository\TaggedFileRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A tag on a file or a folder of a file manager: one row for each of its tags.
 *
 * As in OpenedFile, a file is known by its path only: moved or renamed outside the file manager, it is another file here.
 *
 * Written and read by TaggedFileRepository, without the entity manager: this class is its table.
 */
#[ORM\UniqueConstraint(name: 'IDX_filemanager_tagged_file_path', columns: ['file_manager', 'path', 'tag_id'])]
#[ORM\Table(name: 'filemanager_tagged_file')]
#[ORM\Entity(repositoryClass: TaggedFileRepository::class)]
class TaggedFile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: FileTag::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private FileTag $tag;

    /** The one of the tag, for the index */
    #[ORM\Column(length: 32)]
    private string $fileManager;

    /** As FileManagerRoot gives it ("/a/b.mkv", "/a" for a folder); the collation tells apart the names the disk tells apart */
    #[ORM\Column(length: OpenedFile::PATH_MAX_LENGTH, options: ['collation' => 'utf8mb4_bin'])]
    private string $path;
}
