<?php

namespace App\VideosBundle\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\CoreBundle\Service\Mercure\MercureCookie;
use Symfony\Component\Mercure\Discovery;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER_VIDEOS', null, 'Access Denied.')]
class IndexController extends AbstractController
{

    #[Route('/{path}', name: 'index', requirements: ['path' => '^(?!api/).*'], methods: ['GET'], priority: -10)]
    public function index(Request $request, Discovery $discovery, MercureCookie $mercureCookie): Response
    {
        $discovery->addLink($request);
        // The one Mercure cookie of the site, with every topic of the user (see the CoreBundle Mercure README)
        $mercureCookie->set($request);
        return $this->render('@Videos/index.html.twig');
    }

}
