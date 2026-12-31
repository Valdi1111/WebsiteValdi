<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\Api\RelinkInput;
use App\BooksBundle\Service\Relink\BookRelinker;
use App\BooksBundle\Service\Relink\ShelfRelinker;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Relink" of the admins, for a book or a shelf that is gone from the disk because it was renamed or moved. The GET answers
 * {candidates}: what it can be now, the likely ones first. The POST, with the id of one of them, answers the id of the book
 * or of the shelf, which stays. Why it cannot be done is in a RelinkException.
 */
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiRelinkController extends AbstractController
{
    #[Route('/books/{book}/relink', name: 'books_id_relink_candidates', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function bookCandidates(#[MapEntity(message: 'Book not found.')] Book $book, BookRelinker $relinker): Response
    {
        return $this->json(['candidates' => $relinker->candidates($book)]);
    }

    #[Route('/books/{book}/relink', name: 'books_id_relink', requirements: ['book' => '\d+'], methods: ['POST'])]
    public function relinkBook(#[MapEntity(message: 'Book not found.')] Book $book, #[MapRequestPayload] RelinkInput $input, BookRelinker $relinker): Response
    {
        $relinker->relink($book, $input->target);

        return $this->json(['id' => $book->getId()]);
    }

    #[Route('/shelves/{shelf}/relink', name: 'shelves_id_relink_candidates', requirements: ['shelf' => '\d+'], methods: ['GET'])]
    public function shelfCandidates(#[MapEntity(message: 'Shelf not found.')] Shelf $shelf, ShelfRelinker $relinker): Response
    {
        return $this->json(['candidates' => $relinker->candidates($shelf)]);
    }

    #[Route('/shelves/{shelf}/relink', name: 'shelves_id_relink', requirements: ['shelf' => '\d+'], methods: ['POST'])]
    public function relinkShelf(#[MapEntity(message: 'Shelf not found.')] Shelf $shelf, #[MapRequestPayload] RelinkInput $input, ShelfRelinker $relinker): Response
    {
        $relinker->relink($shelf, (string) $input->target);

        return $this->json(['id' => $shelf->getId()]);
    }
}
