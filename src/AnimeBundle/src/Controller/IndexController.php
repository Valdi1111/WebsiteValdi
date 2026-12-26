<?php

namespace App\AnimeBundle\Controller;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\CoreBundle\Service\Mercure\MercureCookie;
use Symfony\Component\Mercure\Discovery;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The one page of the anime app, whatever the address below it: React Router takes it from there.
 */
#[IsGranted('ROLE_USER_ANIME', null, 'Access Denied.')]
class IndexController extends AbstractController
{

    /**
     * The page is told which libraries exist (by key, never by path), so that its menu lists their file managers at
     * once: the films one only when it is configured.
     */
    #[Route('/{path}', name: 'index', requirements: ['path' => '^(?!api/).*'], methods: ['GET'], priority: -10)]
    public function index(Request $request, Discovery $discovery, MercureCookie $mercureCookie, LibraryRoots $roots): Response
    {
        $discovery->addLink($request);
        // The one Mercure cookie of the site, with every topic of the user (see the CoreBundle Mercure README)
        $mercureCookie->set($request);

        return $this->render('@Anime/index.html.twig', [
            'libraries' => array_map(static fn (Library $library): string => $library->value, $roots->enabled()),
        ]);
    }

}
