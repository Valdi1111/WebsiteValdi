<?php

namespace App\CoreBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A library cannot be added, renamed or deleted because of what is already there: another library with that name or on
 * that folder (or above or below it), something still in it. The message is meant for the user.
 */
class LibraryConflictException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
