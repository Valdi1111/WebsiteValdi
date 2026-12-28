<?php

namespace App\MangaBundle\EventListener;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The {series} and the {part} of every route under /api/libraries/{library} must belong to that library; those of
 * another one are "not found", as if the id did not exist. So are the ones that a .mangaignore covers: no page has them.
 *
 * It looks at the arguments of the action, so a new action is covered as soon as it takes a Series or a Part
 * (LibraryRoutesTest checks that every route with a {series} or a {part} does). It runs after #[IsGranted]
 * (ControllerAttributesListener, -10000), so that nobody without the role learns which series a library has, and before
 * the body of the request is read (RequestPayloadValueResolver, -10100).
 */
#[AsEventListener(priority: -10050)]
class MangaLibraryListener
{
    public function __invoke(ControllerArgumentsEvent $event): void
    {
        $library = $event->getRequest()->attributes->get('library');
        if ($library === null) {
            return;
        }
        foreach ($event->getArguments() as $argument) {
            $series = $argument instanceof Part ? $argument->getSeries() : $argument;
            if (!$series instanceof Series) {
                continue;
            }
            if ($series->getLibraryId() !== (int) $library || in_array(DiskState::Ignored, [$argument->getState(), $series->getState()], true)) {
                throw new NotFoundHttpException($argument instanceof Part ? 'Part not found.' : 'Series not found.');
            }
        }
    }
}
