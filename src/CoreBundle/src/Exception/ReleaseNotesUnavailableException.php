<?php

namespace App\CoreBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * GitHub did not give the release notes. A 503 whose message is shown to the user, also in production.
 */
class ReleaseNotesUnavailableException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('GitHub did not answer: try again in a few minutes.', 0, $previous);
    }

    public function getStatusCode(): int
    {
        return Response::HTTP_SERVICE_UNAVAILABLE;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
