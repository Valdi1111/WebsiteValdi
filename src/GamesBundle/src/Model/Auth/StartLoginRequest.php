<?php

namespace App\GamesBundle\Model\Auth;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the login and re-login requests of the providers that ask for an email and a password. The password goes to the
 * login server of the provider and is never stored.
 */
final readonly class StartLoginRequest
{
    #[Assert\NotBlank(message: 'Email address is required.')]
    #[Assert\Email(message: 'Please enter a valid email address.')]
    #[Assert\Length(max: 255)]
    public string $email;

    public function __construct(
        string $email = '',
        #[Assert\NotBlank(message: 'Password is required.')]
        #[\SensitiveParameter]
        public string $password = '',
    ) {
        $this->email = trim($email);
    }
}
