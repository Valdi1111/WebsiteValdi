<?php

namespace App\BooksBundle\EventListener;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The {book} and the {shelf} of every route under /api/libraries/{library} must belong to that library; those of
 * another one are "not found", as if the id did not exist.
 *
 * It looks at the arguments of the action, so a new action is covered as soon as it takes a Book or a Shelf
 * (LibraryRoutesTest checks that every route with a {book} or a {shelf} does). It runs after #[IsGranted]
 * (ControllerAttributesListener, -10000), so that nobody without the role learns which books a library has, and before
 * the body of the request is read (RequestPayloadValueResolver, -10100).
 */
#[AsEventListener(priority: -10050)]
class BookLibraryListener
{
    public function __invoke(ControllerArgumentsEvent $event): void
    {
        $library = $event->getRequest()->attributes->get('library');
        if ($library === null) {
            return;
        }
        foreach ($event->getArguments() as $argument) {
            if (($argument instanceof Book || $argument instanceof Shelf) && $argument->getLibraryId() !== (int) $library) {
                throw new NotFoundHttpException($argument instanceof Book ? 'Book not found.' : 'Shelf not found.');
            }
        }
    }
}
