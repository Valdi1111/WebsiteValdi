<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Security\BearerTokenRequestMatcher;
use App\CoreBundle\Service\Mercure\MercureCookie;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The Mercure authorization cookie of the site, renewed by the pages (useMercureSubscription): before it expires, and
 * when the hub refuses a connection (see src/CoreBundle/src/Service/Mercure/README.md). On every host of the site:
 * the cookie belongs to the hub's parent domain.
 *
 * A JSON route, so that a lost session answers 401 instead of a redirect to the login page. No CSRF token: it only
 * gives the logged-in user the cookie the pages already give them.
 */
#[IsGranted('IS_AUTHENTICATED', null, 'Access Denied.')]
#[Route('/api/mercure', name: 'api_mercure_', format: 'json')]
class ApiMercureController extends AbstractController
{
    /**
     * Sets the cookie with every topic of the user: {count} topic selectors (0: the user has none, the cookie is
     * cleared and the page stops subscribing). 503 when the cookie could not be set (the page tries again later); 400
     * with an API token (no browser, no cookie).
     */
    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    public function apiMercureRefresh(Request $request, MercureCookie $cookie): JsonResponse
    {
        if (new BearerTokenRequestMatcher()->matches($request)) {
            return $this->json(['detail' => 'The Mercure cookie is for the pages of the site, not for API tokens.'], Response::HTTP_BAD_REQUEST);
        }
        $topics = $cookie->set($request);
        if ($topics === null) {
            return $this->json(['detail' => 'The Mercure authorization could not be renewed.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->json(['count' => count($topics)]);
    }
}
