<?php

namespace App\ElementagamesBundle\Normalizer;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Game\GameInterface;
use App\ElementagamesBundle\Model\Game\HasCodeRedeemInterface;
use App\ElementagamesBundle\Model\Game\HasPullTrackerInterface;
use App\ElementagamesBundle\Status\ElementagamesProfileSettings;
use App\GamesBundle\Model\Game\HasManualPullsInterface;
use App\GamesBundle\Model\Profile\ProfileSetting;
use App\GamesBundle\Normalizer\AbstractGameProfileNormalizer;
use App\GamesBundle\Service\Status\GameProfileStatusCollector;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Elementa Games game profiles have no automations: only "active", the pulls import reminder and its notification
 * platforms are writable. Codes are redeemed by hand (`supports_code_redeem`), never automatically. The pull tracker is
 * fed by file imports only (no sync).
 */
class ElementagamesGameProfileNormalizer extends AbstractGameProfileNormalizer
{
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
        // The fields of each capability come from the settings of the provider, their single definition
        return ProfileSetting::fieldsByCapability(ElementagamesProfileSettings::all());
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $result = parent::normalize($data, $format, $context);

        if (is_array($result) && $data instanceof ElementagamesGameProfile) {
            $gameId = (int) $data->getGameId();
            $gameService = $this->locatorByGameId->has($gameId) ? $this->locatorByGameId->get($gameId) : null;
            $result['supports_code_redeem'] = $gameService instanceof HasCodeRedeemInterface;
            $result['supports_pulls'] = $gameService instanceof HasPullTrackerInterface;
            // No missing pulls feature yet (no game service implements it)
            $result['supports_manual_pulls'] = $gameService instanceof HasManualPullsInterface;
            $result['supports_pull_sync'] = false;
        }

        return $result;
    }
}
