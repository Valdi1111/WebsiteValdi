<?php

namespace App\KurogamesBundle\Normalizer;

use App\KurogamesBundle\Entity\KurogamesAccount;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Account as the games SPA reads it: id, email (prefill of the re-login form), added_at, token_expires_at, the
 * session badge fields (token_refresh_failed, last_token_refreshed_at), game_profiles and has_token.
 *
 * Tokens, account uid and device number are never exposed: they are #[Ignore]d on the entity and removed again
 * here, so that a mapping change cannot leak them.
 */
class KurogamesAccountNormalizer implements NormalizerInterface
{
    /** Credentials and identifiers, in both naming styles of the serializer */
    private const array HIDDEN_FIELDS = [
        'auto_token', 'autoToken', 'access_token', 'accessToken', 'account_uid', 'accountUid', 'device_num', 'deviceNum', 'user',
    ];

    public function __construct(
        #[Autowire(service: 'serializer.normalizer.object')]
        private readonly NormalizerInterface $objectNormalizer,
    ) {
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        if (!$data instanceof KurogamesAccount) {
            throw new \InvalidArgumentException(sprintf("The object must be an instance of '%s'.", KurogamesAccount::class));
        }

        $json = $this->objectNormalizer->normalize($data, $format, $context);
        foreach (self::HIDDEN_FIELDS as $field) {
            unset($json[$field]);
        }
        $json['has_token'] = !empty($data->getAutoToken());
        // Wuthering Waves codes are only notified for manual redemption in game: no token is needed,
        // so the profile card shows "Codes" instead of the HoYoverse "Codes (No Token)" warning
        $json['can_redeem_codes'] = true;

        return $json;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof KurogamesAccount;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            KurogamesAccount::class => false,
        ];
    }
}
