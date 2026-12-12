<?php

namespace App\CoreBundle\Service\Mercure;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Security\BearerTokenRequestMatcher;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * The one Mercure authorization cookie of the site ("mercureAuthorization"), with every topic the logged-in user may
 * receive, from every bundle (see src/CoreBundle/src/Service/Mercure/README.md).
 *
 * The hub lives on its own subdomain, so the cookie is shared by all the sites (anime, books, games, videos): a cookie
 * with only the topics of one page would take the access of the pages open in other tabs away at their next
 * reconnection. Every bundle therefore declares its topics (MercureTopicProviderInterface) and every place that sets
 * the cookie sets all of them: the pages when they load, the refresh route (POST /api/mercure/refresh) and the game
 * pull routes (a profile created a moment ago needs its topic at once).
 *
 * - The JWT and the cookie expire together, LIFETIME seconds after they are set: the pages renew them before.
 * - A cookie too big for the browser (MAX_TOKEN_BYTES) loses the topics of the providers that can be dropped; set()
 *   says which topics were granted, so that their pages poll instead.
 * - A user with no topic gets the cookie cleared.
 * - Never set twice in one request (Authorization throws), never on a request authenticated by an API token (no
 *   browser), and never breaks the page: any error is logged and the page goes on without the cookie.
 */
class MercureCookie
{
    /** Lifetime of the JWT and of the cookie, in seconds */
    public const int LIFETIME = 3600;

    /** Above this size of the JWT, the topics that can be dropped are left out (browsers refuse cookies over 4 KB) */
    public const int MAX_TOKEN_BYTES = 3500;

    /** Request attribute holding the topics granted by the cookie already set during the request */
    private const string ATTRIBUTE = '_core_mercure_cookie';

    /**
     * @param iterable<MercureTopicProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(MercureTopicProviderInterface::TAG)]
        private readonly iterable               $providers,
        private readonly Authorization          $authorization,
        private readonly Security               $security,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly LoggerInterface        $logger,
    ) {
    }

    /**
     * Set the cookie for the logged-in user on the response of $request.
     *
     * @return list<string>|null the topic selectors granted (empty: the cookie was cleared), or null when no cookie was
     *         set (nobody is logged in, an API token request, or an error)
     */
    public function set(Request $request): ?array
    {
        if ($request->attributes->has(self::ATTRIBUTE)) {
            return $request->attributes->get(self::ATTRIBUTE);
        }
        $user = $this->security->getUser();
        // A request with an API token comes from a script, not a browser: no cookie
        if (!$user instanceof User || new BearerTokenRequestMatcher()->matches($request)) {
            return null;
        }

        try {
            [$topics, $droppable] = $this->topics($user);
            if ($topics === []) {
                $this->authorization->clearCookie($request);
                $request->attributes->set(self::ATTRIBUTE, []);

                return [];
            }

            $claims = ['exp' => new \DateTimeImmutable('+' . self::LIFETIME . ' seconds')];
            $size = strlen((string) $this->authorization->createCookie($request, $topics, [], $claims)->getValue());
            if ($size > self::MAX_TOKEN_BYTES && $droppable !== []) {
                $kept = array_values(array_diff($topics, $droppable));
                $this->logger->error('The Mercure cookie of user #{user} is {size} bytes: the topics of {count} game profile(s) and the like are left out (their pages poll).', [
                    'user' => $user->getId(),
                    'size' => $size,
                    'count' => count($topics) - count($kept),
                ]);
                $topics = $kept;
            }

            $this->authorization->setCookie($request, $topics, [], $claims);
            $request->attributes->set(self::ATTRIBUTE, $topics);

            return $topics;
        } catch (\Throwable $e) {
            $this->logger->error('The Mercure cookie could not be set: {error}', ['error' => $e->getMessage(), 'exception' => $e]);

            return null;
        }
    }

    /**
     * Clear the cookie on the response of $request (logout). Never throws.
     */
    public function clear(Request $request): void
    {
        try {
            $this->authorization->clearCookie($request);
            $request->attributes->set(self::ATTRIBUTE, []);
        } catch (\Throwable $e) {
            $this->logger->warning('The Mercure cookie could not be cleared: {error}', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Every topic of the user, and the ones that can be dropped. A provider that fails is left out (logged).
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function topics(User $user): array
    {
        $roles = $this->roleHierarchy->getReachableRoleNames($user->getRoles());
        $topics = [];
        $droppable = [];
        foreach ($this->providers as $provider) {
            try {
                $given = array_values(array_unique($provider->topicsFor($user, $roles)));
            } catch (\Throwable $e) {
                $this->logger->error('The Mercure topics of {provider} could not be read: {error}', ['provider' => $provider::class, 'error' => $e->getMessage(), 'exception' => $e]);
                continue;
            }
            array_push($topics, ...$given);
            if ($provider->canBeDropped()) {
                array_push($droppable, ...$given);
            }
        }

        return [array_values(array_unique($topics)), array_values(array_unique($droppable))];
    }
}
