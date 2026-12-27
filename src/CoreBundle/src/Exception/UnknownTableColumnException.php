<?php

namespace App\CoreBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A table was asked to filter or sort by a column that its configuration does not have.
 */
class UnknownTableColumnException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function __construct()
    {
        parent::__construct('This table has no such column to filter or sort by.');
    }

    public function getStatusCode(): int
    {
        return Response::HTTP_BAD_REQUEST;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
