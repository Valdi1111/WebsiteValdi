<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Repository\ShelfRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The translation groups of the shelves of every library, for the admin who writes the one of a shelf.
 */
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/translation-groups', name: 'api_translation_groups', methods: ['GET'], format: 'json')]
class ApiTranslationGroupsController extends AbstractController
{
    public function __invoke(ShelfRepository $shelfRepository): Response
    {
        return $this->json(['translation_groups' => $shelfRepository->findTranslationGroups()]);
    }
}
