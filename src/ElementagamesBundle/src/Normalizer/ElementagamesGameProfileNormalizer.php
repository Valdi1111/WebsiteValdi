<?php

namespace App\ElementagamesBundle\Normalizer;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Game\GameInterface;
use App\GamesBundle\Normalizer\AbstractGameProfileNormalizer;
use App\GamesBundle\Service\Status\GameProfileStatusCollector;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Elementa Games game profiles expose no automation settings: only "active" is writable.
 */
class ElementagamesGameProfileNormalizer extends AbstractGameProfileNormalizer
{
    /**
     * notificationPlatforms is part of the base writable fields but hidden for this provider (no notifications yet).
     */
    public const array BASE_WRITABLE_FIELDS = ['active'];

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameId
     */
    public function __construct(
        #[Autowire(service: 'serializer.normalizer.object')]
        NormalizerInterface&DenormalizerInterface $objectNormalizer,
        #[AutowireLocator(services: 'elementagames.game.id', indexAttribute: 'key')]
        ServiceCollectionInterface $locatorByGameId,
        #[Autowire(lazy: true)]
        ?GameProfileStatusCollector $statusCollector = null,
    ) {
        parent::__construct($objectNormalizer, $locatorByGameId, $statusCollector);
    }

    protected function getSupportedClass(): string
    {
        return ElementagamesGameProfile::class;
    }

    protected function getConditionalSettings(): array
    {
        return [];
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $result = parent::normalize($data, $format, $context);

        if (is_array($result) && $data instanceof ElementagamesGameProfile) {
            // No pull tracker yet
            $result['supports_pulls'] = false;
            $result['supports_manual_pulls'] = false;
            $result['supports_pull_sync'] = false;
        }

        return $result;
    }
}
