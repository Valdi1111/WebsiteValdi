<?php

namespace App\Tests\CoreBundle\Mercure;

use App\CoreBundle\Service\Mercure\MercureCookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * A MercureCookie for controller tests: set() grants exactly the given topics and marks the request, so a test can
 * check that the route set the cookie (MercureCookieTest covers the real one).
 */
trait MercureCookieDoubleTrait
{
    /** Request attribute set by the double when the route sets the cookie */
    private const string MERCURE_COOKIE_SET = '_test_mercure_cookie_set';

    private function mercureCookie(string ...$granted): MercureCookie
    {
        $cookie = $this->createStub(MercureCookie::class);
        $cookie->method('set')->willReturnCallback(static function (Request $request) use ($granted): array {
            $request->attributes->set(self::MERCURE_COOKIE_SET, true);

            return array_values($granted);
        });

        return $cookie;
    }
}
