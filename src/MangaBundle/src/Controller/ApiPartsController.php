<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Api\PartInput;
use App\MangaBundle\Model\Api\PartsBulkInput;
use App\MangaBundle\Model\Api\PartsInput;
use App\MangaBundle\Model\Api\ProgressInput;
use App\MangaBundle\Model\Pages\SmallPage;
use App\MangaBundle\Model\PageType;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\PageSizeReader;
use App\MangaBundle\Service\ReadingMarks;
use App\MangaBundle\Service\SeriesView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The volumes and the chapters of a library: their pages for the reader, and the progress of the user. The shape of the
 * answers is in the README of the bundle.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/parts', name: 'api_libraries_id_parts_', requirements: ['library' => '\d+'], format: 'json')]
class ApiPartsController extends AbstractController
{
    use LibraryRouteTrait;

    private const int YEAR = 31536000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PartRepository         $partRepository,
        private readonly ProgressRepository     $progressRepository,
        private readonly MangaFolder            $folder,
        private readonly SeriesView             $view,
        private readonly ReadingMarks           $marks,
    ) {
    }

    /**
     * What the reader needs: the part, its pages as they are on the disk now, its series, and the parts before and
     * after it that can be read.
     */
    #[Route('/{part}', name: 'id', requirements: ['part' => '\d+'], methods: ['GET'])]
    public function get(
        #[CurrentUser] User                           $user,
        #[MapEntity(message: 'Part not found.')] Part $part,
        PageSizeReader                                $sizeReader,
        SeriesMetadataRepository                      $metadataRepository,
    ): Response {
        $pages = $this->folder->openPart($part);
        if ($pages->count() === 0) {
            throw MangaException::unreadable('There are no images in this part.');
        }
        $sizes = $sizeReader->read($part, $pages);
        $series = $part->getSeries();
        $mode = $series->resolveReadingMode();
        if ($mode === ReadingMode::Automatic) {
            $mode = ReadingMode::fromPages($sizes);
        }
        $direction = $series->resolveReadingDirection();
        if ($direction === ReadingDirection::Automatic) {
            $direction = ReadingDirection::fromSeries($mode, $metadataRepository->find($series->getId())?->getType() ?? $series->getLibrary()->getContent()->type());
        }
        $previous = $next = null;
        foreach ($this->partRepository->findBySeries($series) as $other) {
            if (!$other->isPresent() || $other->getError() !== null) {
                continue;
            }
            if ($other->getPosition() < $part->getPosition()) {
                $previous = $other;
            } elseif ($next === null && $other->getPosition() > $part->getPosition()) {
                $next = $other;
            }
        }
        $link = static fn (?Part $other): ?array => $other === null ? null : ['id' => $other->getId(), 'label' => $other->getLabel()];

        return $this->json([
            ...$this->view->part($part, $this->progressRepository->findByParts($user, [$part])[$part->getId()] ?? null),
            'page_count' => $pages->count(),
            'version' => $pages->getVersion(),
            'pages' => $sizes,
            'reading_mode' => $mode,
            'reading_direction' => $direction,
            'series' => ['id' => $series->getId(), 'title' => $series->getTitle()],
            'previous' => $link($previous),
            'next' => $link($next),
        ]);
    }

    /**
     * The image of a page, from 1. With the `version` of the part in `v` the browser keeps it and never asks again,
     * without it asks each time whether it changed. With `small` it is the one for a phone (SmallPage).
     */
    #[Route('/{part}/pages/{page}', name: 'id_page', requirements: ['part' => '\d+', 'page' => '[1-9]\d{0,5}'], methods: ['GET'])]
    public function page(
        Request                                       $request,
        #[MapEntity(message: 'Part not found.')] Part $part,
        int                                           $page,
    ): Response {
        // The session is locked while a request uses it (PdoSessionHandler): the reader asks for several pages at once
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $pages = $this->folder->openPart($part);
        if ($page > $pages->count()) {
            throw MangaException::notFound('Page not found.');
        }

        $small = $request->query->getBoolean('small');
        $response = new StreamedResponse();
        $response->setEtag($pages->getPageHash($page) . ($small ? '-small' : ''));
        $response->setPrivate();
        if ($request->query->getString('v') === $pages->getVersion()) {
            $response->setMaxAge(self::YEAR)->setImmutable();
        } else {
            $response->headers->addCacheControlDirective('no-cache');
        }
        // Else the session listener would forbid the browser to keep it
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        if ($response->isNotModified($request)) {
            return $response;
        }

        $stream = $pages->open($page);
        $start = (string) stream_get_contents($stream, $small ? null : 8192);
        $size = $pages->getPageSize($page);
        if ($small && ($content = SmallPage::from($start)) !== null) {
            $start = $content;
            $size = strlen($content);
        }
        // By the content: a page of HTML called "1.jpg" would run in the browser
        [$type] = PageType::detect($start) ?? throw MangaException::unreadable('This page is not an image.');
        $response->headers->set('Content-Type', $type);
        $response->headers->set('Content-Length', (string) $size);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // With $pages, which must stay while its stream is read
        $response->setCallback(static function () use ($pages, $stream, $start, $size): void {
            echo $start;
            stream_copy_to_stream($stream, fopen('php://output', 'w'), max(0, $size - strlen($start)));
        });

        return $response;
    }

    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/{part}', name: 'id_edit', requirements: ['part' => '\d+'], methods: ['PUT'])]
    public function edit(
        #[CurrentUser] User                           $user,
        #[MapEntity(message: 'Part not found.')] Part $part,
        #[MapRequestPayload] PartInput                $input,
    ): Response {
        $locked = $input->locked ?? array_keys(array_filter([
            'kind' => $part->isLocked('kind') || $part->getKind() !== $input->kind,
            'number' => $part->isLocked('number') || $part->getNumber() !== $input->number,
        ]));
        $part->setKind($input->kind)
            ->setNumber($input->number)
            ->setFixedPosition($input->fixedPosition)
            // The locks of the other fields are not in this form
            ->setLockedFields([...array_diff($part->getLockedFields(), PartInput::LOCKS), ...array_intersect(PartInput::LOCKS, $locked)]);
        // The places of the others change too
        PartOrder::apply($this->partRepository->findBySeries($part->getSeries()));
        $this->entityManager->flush();

        return $this->json($this->view->detail($user, $part->getSeries()));
    }

    /**
     * Gives several parts the same kind, and locks it: the setting of the library does not change it any more. Or takes
     * them out of the counts, or back in.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('', name: 'edit', methods: ['PUT'])]
    public function editSeveral(#[MapRequestPayload] PartsBulkInput $input): Response
    {
        $parts = $this->partRepository->findInLibrary($this->library, $input->parts);
        $series = [];
        foreach ($parts as $part) {
            $part->setCounted($input->counted ?? $part->isCounted());
            if ($input->kind !== null) {
                $part->setKind($input->kind)->setLockedFields([...$part->getLockedFields(), 'kind']);
                $series[$part->getSeries()->getId()] = $part->getSeries();
            }
        }
        foreach ($series as $item) {
            PartOrder::apply($this->partRepository->findBySeries($item));
        }
        $this->entityManager->flush();

        return $this->json(['parts' => array_map(static fn (Part $part): ?int => $part->getId(), $parts)]);
    }

    #[Route('/{part}/progress', name: 'id_progress', requirements: ['part' => '\d+'], methods: ['PUT'])]
    public function progress(
        #[CurrentUser] User                           $user,
        #[MapEntity(message: 'Part not found.')] Part $part,
        #[MapRequestPayload] ProgressInput            $input,
    ): Response {
        $this->marks->of($user, $part)->read($input->page, $input->finished, $input->offset);
        $this->entityManager->flush();

        return $this->json(['id' => $part->getId()]);
    }

    /**
     * Marks some parts as read, or as if the user had never opened them. The ones of another library stay as they are.
     */
    #[Route('/mark-{type}', name: 'mark', requirements: ['type' => 'read|unread'], methods: ['PUT'])]
    public function mark(#[CurrentUser] User $user, #[MapRequestPayload] PartsInput $input, string $type): Response
    {
        $parts = $this->partRepository->findInLibrary($this->library, $input->parts);
        $this->marks->mark($user, $parts, $type === 'read');
        $this->entityManager->flush();

        return $this->json(['parts' => array_map(static fn (Part $part): ?int => $part->getId(), $parts)]);
    }
}
