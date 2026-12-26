<?php

namespace App\CoreBundle\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class SecurityController extends AbstractController
{

    #[Route('/login', name: 'login', priority: 1000)]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        return $this->render('@Core/security/login.html.twig', [
            // last username entered by the user
            'last_username' => $authenticationUtils->getLastUsername(),
            // get the login error if there is one
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    #[Route('/logout', name: 'logout', methods: ['GET'], priority: 1000)]
    public function logout(): Response
    {
        // controller can be blank: it will never be called!
        throw new \RuntimeException('Don\'t forget to activate logout in security.yaml');
    }

    /**
     * Answered by the firewall (switch_user in security.yaml), except when the request names no user
     */
    #[Route('/switch-user', name: 'switch_user', methods: ['POST'], priority: 1000)]
    public function switchUser(): Response
    {
        throw new BadRequestHttpException('Missing "_switch_user".');
    }

}
