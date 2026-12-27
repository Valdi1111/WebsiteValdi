<?php

namespace App\MangaBundle\Controller;

use App\MangaBundle\Entity\Library;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;

/**
 * The {library} of the routes of a controller, which needs #[ResolveEntityFromRoute(setter: 'setLibrary')].
 */
trait LibraryRouteTrait
{
    private Library $library;

    public function setLibrary(#[MapEntity(id: 'library', message: 'Library not found.')] Library $library): void
    {
        $this->library = $library;
    }
}
