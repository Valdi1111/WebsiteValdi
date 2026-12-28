<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Service\Dashboard;
use App\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The home page, over every library.
 */
#[IsGranted('ROLE_USER_BOOKS', null, 'Access Denied.')]
class ApiDashboardController extends AbstractController
{
    /**
     * {continue, libraries: [{id, name, items}]}, from the user's progress and the last books added (Dashboard).
     */
    #[Route('/api/dashboard', name: 'api_dashboard', methods: ['GET'], format: 'json')]
    public function get(#[CurrentUser] User $user, Dashboard $dashboard): Response
    {
        return $this->json($dashboard->get($user));
    }
}
