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
 * - Its size does not depend on what the user owns: the providers give a few topics each (templates, or one topic per
 *   user), never one per item.
 * - A user with no topic gets the cookie cleared; not when a provider failed (it might have had some): no cookie then.
 * - Failures to set it are warnings (a misconfigured hub would log one per page load); a failing provider is an error.
 * - Never set twice in one request (Authorization throws), never on a request authenticated by an API token (no
 *   browser), and never breaks the page: any error is logged and the page goes on without the cookie.
 */
class MercureCookie
{
    /** Lifetime of the JWT and of the cookie, in seconds */
    public const int LIFETIME = 3600;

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
            [$topics, $failed] = $this->topics($user);
            // A provider that failed may have had topics: never clear the cookie on a guess (the page tries later)
            if ($topics === [] && $failed) {
                return null;
            }
            if ($topics === []) {
                $this->authorization->clearCookie($request);
                $request->attributes->set(self::ATTRIBUTE, []);

                return [];
            }

            $this->authorization->setCookie($request, $topics, [], ['exp' => new \DateTimeImmutable('+' . self::LIFETIME . ' seconds')]);
            $request->attributes->set(self::ATTRIBUTE, $topics);

            return $topics;
        } catch (\Throwable $e) {
            // A warning: a misconfigured hub would otherwise flood the log with errors, one per page load
            $this->logger->warning('The Mercure cookie could not be set: {error}', ['error' => $e->getMessage(), 'exception' => $e]);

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
     * Every topic of the user, and whether a provider failed (it is left out, logged).
     *
     * @return array{0: list<string>, 1: bool}
     */
    private function topics(User $user): array
    {
        $roles = $this->roleHierarchy->getReachableRoleNames($user->getRoles());
        $topics = [];
        $failed = false;
        foreach ($this->providers as $provider) {
            try {
                $given = array_values(array_unique($provider->topicsFor($user, $roles)));
            } catch (\Throwable $e) {
                $this->logger->error('The Mercure topics of {provider} could not be read: {error}', ['provider' => $provider::class, 'error' => $e->getMessage(), 'exception' => $e]);
                $failed = true;
                continue;
            }
            array_push($topics, ...$given);
        }

        return [array_values(array_unique($topics)), $failed];
    }
}
