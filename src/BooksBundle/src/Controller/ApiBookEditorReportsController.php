<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Service\Editor\BookReports;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The reports of the EPUB editor (BookReports; BooksBundle README §6.16), for books admins only: broken links, unused
 * files and CSS classes, read from the working copy without changing it. The unused files are deleted through the
 * file operations (README §6.10).
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_reports_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorReportsController extends AbstractBookEditorController
{
    public function __construct(private readonly BookReports $reports)
    {
    }

    /**
     * The reports of the whole book: {links: {broken, not_checked}, files: {available, reason, certain, unused,
     * unread}, classes: {unused, undefined, defined, used, certain, unread, style_problems}, scripts, skipped,
     * not_well_formed, checked} (BookReports::reports()).
     */
    #[Route('/reports', name: 'list', methods: ['GET'])]
    public function reports(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->reports->reports($book)));
    }
}
