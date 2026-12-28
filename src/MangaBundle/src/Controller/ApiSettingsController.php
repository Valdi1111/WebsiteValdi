<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\MangaBundle\Model\Api\SettingsInput;
use App\MangaBundle\Service\MetadataRefreshStarter;
use App\MangaBundle\Service\PlainNumberUpdater;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What a library sets for its series that have no setting of their own: {reading_mode, reading_direction,
 * plain_number}, and what it holds: {content}.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/settings', name: 'api_libraries_id_settings_', requirements: ['library' => '\d+'], format: 'json')]
class ApiSettingsController extends AbstractController
{
    use LibraryRouteTrait;

    #[Route('', name: 'get', methods: ['GET'])]
    public function get(): Response
    {
        return $this->json([
            'content' => $this->library->getContent(),
            'reading_mode' => $this->library->getReadingMode(),
            'reading_direction' => $this->library->getReadingDirection(),
            'plain_number' => $this->library->getPlainNumber(),
        ]);
    }

    /**
     * When what the library holds changes, the series without a match are looked for again.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('', name: 'edit', methods: ['PUT'])]
    public function edit(#[MapRequestPayload] SettingsInput $input, PlainNumberUpdater $updater, MetadataRefreshStarter $refreshStarter, EntityManagerInterface $entityManager): Response
    {
        $isOtherContent = $this->library->getContent() !== $input->content;
        $isChanged = $this->library->getPlainNumber() !== $input->plainNumber;
        $this->library->setContent($input->content)->setReadingMode($input->readingMode)->setReadingDirection($input->readingDirection)->setPlainNumber($input->plainNumber);
        if ($isChanged) {
            $updater->updateLibrary($this->library);
        }
        $entityManager->flush();
        if ($isOtherContent) {
            $refreshStarter->startNew($this->library, again: true);
        }

        return $this->get();
    }
}
