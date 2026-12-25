<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\LibraryUnavailableException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Error answers whose message reaches the user, in the shape of Symfony's problem details. They are answered rather
 * than thrown as HTTP exceptions: without debug, Symfony's error page puts the status text ("Not Found") in detail
 * instead of the message.
 */
trait BookProblemTrait
{
    /**
     * An error answer with its message: {title, status, detail, ...}.
     *
     * @param array<string, mixed> $extra more fields ("reason" of a conflict)
     */
    protected function problem(int $status, string $detail, array $extra = []): JsonResponse
    {
        return new JsonResponse(['title' => Response::$statusTexts[$status] ?? 'Error', 'status' => $status, 'detail' => $detail] + $extra, $status);
    }

    /**
     * The answer for a book whose file is not there: 503 when its library cannot be reached (the file may well be
     * there once the disk is mounted again), else 404. The messages of the exceptions are not sent: they are written for
     * the server side (BookFileLocator logs a library that cannot be reached).
     */
    protected function fileProblem(BookFileNotFoundException $exception): JsonResponse
    {
        return $exception instanceof LibraryUnavailableException
            ? $this->problem(Response::HTTP_SERVICE_UNAVAILABLE, 'The folder of the library cannot be reached: its disk may not be mounted.')
            : $this->problem(Response::HTTP_NOT_FOUND, 'The file of the book is no longer in the library: it was moved, renamed or deleted.');
    }
}
