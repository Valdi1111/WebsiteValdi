<?php

namespace App\BooksBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What lets the reader find a bookmark or a note again when its CFI no longer points to the same text (the book was
 * edited, a section was moved): the text around it, as a W3C Web Annotation TextQuoteSelector (the exact text is
 * the entity's own "text"), and the section it belongs to by href, which survives a reordering of the spine.
 */
trait TextAnchorTrait
{
    /** Up to 32 characters right before the anchored text */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $prefix = null;

    /** Up to 32 characters right after the anchored text */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $suffix = null;

    /** Manifest href of the section, from the root of the archive (e.g. "OEBPS/Text/chapter3.xhtml") */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $sectionHref = null;

    #[Groups(['book:note', 'book:bookmark'])]
    public function getPrefix(): ?string
    {
        return $this->prefix;
    }

    public function setPrefix(?string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    #[Groups(['book:note', 'book:bookmark'])]
    public function getSuffix(): ?string
    {
        return $this->suffix;
    }

    public function setSuffix(?string $suffix): static
    {
        $this->suffix = $suffix;

        return $this;
    }

    #[Groups(['book:note', 'book:bookmark'])]
    public function getSectionHref(): ?string
    {
        return $this->sectionHref;
    }

    public function setSectionHref(?string $sectionHref): static
    {
        $this->sectionHref = $sectionHref;

        return $this;
    }
}
