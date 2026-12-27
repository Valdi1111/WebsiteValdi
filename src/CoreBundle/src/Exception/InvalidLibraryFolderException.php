<?php

namespace App\CoreBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A folder cannot become a library: adding is switched off, or the folder is missing, not readable or outside the
 * allowed folders (LibraryRoots). The message is meant for the admins of the site, who are the only ones to get it.
 */
class InvalidLibraryFolderException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return Response::HTTP_BAD_REQUEST;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
