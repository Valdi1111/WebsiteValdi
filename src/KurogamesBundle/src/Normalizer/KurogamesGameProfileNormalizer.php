<?php

namespace App\KurogamesBundle\Normalizer;

use App\GamesBundle\Model\Profile\ProfileSetting;
use App\GamesBundle\Normalizer\AbstractGameProfileNormalizer;
use App\GamesBundle\Service\Status\GameProfileStatusCollector;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Status\KurogamesProfileSettings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * The pull tracker is fed by pasted convene history URLs and backup files: there is no server-side sync, because
 * the record id of the history only exists once the player opens it in game.
 */
class KurogamesGameProfileNormalizer extends AbstractGameProfileNormalizer
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameId
     * @param array<string, string>                     $timezones
     */
    public function __construct(
        #[Autowire(service: 'serializer.normalizer.object')]
        NormalizerInterface&DenormalizerInterface $objectNormalizer,
        #[AutowireLocator(services: 'kurogames.game.id', indexAttribute: 'key')]
        ServiceCollectionInterface $locatorByGameId,
        #[Autowire(param: 'kurogames.timezones')]
        private readonly array $timezones = [],
        #[Autowire(lazy: true)]
        ?GameProfileStatusCollector $statusCollector = null,
    ) {
        parent::__construct($objectNormalizer, $locatorByGameId, $statusCollector);
    }

    protected function getSupportedClass(): string
    {
        return KurogamesGameProfile::class;
    }

    protected function getConditionalSettings(): array
    {
        // The fields of each capability come from the settings of the provider, their single definition
        return ProfileSetting::fieldsByCapability(KurogamesProfileSettings::all());
    }

    protected function getTimezoneMap(): array
    {
        return $this->timezones;
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $result = parent::normalize($data, $format, $context);

        if (\is_array($result) && $data instanceof KurogamesGameProfile) {
            $result['supports_pulls'] = true;
            // Manual S pulls and declared pities (missing history)
            $result['supports_manual_pulls'] = true;
            $result['supports_pull_sync'] = false;
        }

        return $result;
    }
}
