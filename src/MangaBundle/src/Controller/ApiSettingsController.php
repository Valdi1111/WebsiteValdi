<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\MangaBundle\Model\Api\SettingsInput;
use App\MangaBundle\Service\PlainNumberUpdater;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What a library sets for its series that have no setting of their own: {reading_mode, reading_direction,
 * plain_number}.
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
            'reading_mode' => $this->library->getReadingMode(),
            'reading_direction' => $this->library->getReadingDirection(),
            'plain_number' => $this->library->getPlainNumber(),
        ]);
    }

    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('', name: 'edit', methods: ['PUT'])]
    public function edit(#[MapRequestPayload] SettingsInput $input, PlainNumberUpdater $updater, EntityManagerInterface $entityManager): Response
    {
        $isChanged = $this->library->getPlainNumber() !== $input->plainNumber;
        $this->library->setReadingMode($input->readingMode)->setReadingDirection($input->readingDirection)->setPlainNumber($input->plainNumber);
        if ($isChanged) {
            $updater->updateLibrary($this->library);
        }
        $entityManager->flush();

        return $this->get();
    }
}
