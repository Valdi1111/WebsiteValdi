<?php

namespace App\ElementagamesBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * The login server wants a captcha before it accepts the credentials (code 1030).
 */
class ElementagamesCaptchaRequiredException extends ElementagamesApiException
{
    public const int CODE = 1030;

    public function __construct(private readonly ?string $verifierType)
    {
        parent::__construct('Security verification required.', self::CODE, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Captcha kind asked by the server: "tianyuIntl" (Tencent Captcha global) for the global site.
     */
    public function getVerifierType(): ?string
    {
        return $this->verifierType;
    }
}
