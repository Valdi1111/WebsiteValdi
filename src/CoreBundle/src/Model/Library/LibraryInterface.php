<?php

namespace App\CoreBundle\Model\Library;

/**
 * The entity of a library: a name and a folder of the server, both unique within the site (AbstractLibraryManager).
 */
interface LibraryInterface
{
    public function getId(): ?int;

    public function getName(): ?string;

    public function setName(string $name): static;

    /**
     * The absolute path of the folder, with its links resolved when the library was added.
     */
    public function getBasePath(): ?string;
}
