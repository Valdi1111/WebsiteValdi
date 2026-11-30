<?php

namespace App\KurogamesBundle\Model\Auth;

use App\GamesBundle\Model\Auth\LoginStepResult;
use App\GamesBundle\Model\Game\GameAccountInterface;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Login step result that also tells whether the login created a new account (HTTP 201) or updated an existing
 * one (HTTP 200). The flag only drives the status code and is not serialized.
 */
class KurogamesLoginStepResult extends LoginStepResult
{
    /**
     * @param array<string, mixed>|null $captcha
     */
    public function __construct(
        string $status,
        ?string $loginSessionId = null,
        ?array $captcha = null,
        ?GameAccountInterface $account = null,
        ?string $message = null,
        private readonly bool $created = false,
    ) {
        parent::__construct($status, $loginSessionId, $captcha, $account, $message);
    }

    #[Ignore]
    public function isCreated(): bool
    {
        return $this->created;
    }
}
