<?php

namespace App\ElementagamesBundle\Service;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Model\Game\HasCodeRedeemInterface;
use App\ElementagamesBundle\Model\Gift\RedeemResult;
use App\GamesBundle\Model\Code\CodeRedeemerInterface;
use App\GamesBundle\Model\Code\CodeRedeemResult;
use App\GamesBundle\Model\Game\GameProfileInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Codes typed by the user in the chat, redeemed as the "Redeem Codes" page does.
 */
class ElementagamesCodeRedeemer implements CodeRedeemerInterface
{
    /**
     * @param ServiceCollectionInterface<object> $locatorByGameId
     */
    public function __construct(
        private readonly ElementagamesRedeemService $redeemService,
        #[AutowireLocator(services: 'elementagames.game.id', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameId,
    ) {
    }

    public function supports(GameProfileInterface $profile): bool
    {
        if (!$profile instanceof ElementagamesGameProfile) {
            return false;
        }
        $gameId = (int) $profile->getGameId();

        return $this->locatorByGameId->has($gameId) && $this->locatorByGameId->get($gameId) instanceof HasCodeRedeemInterface;
    }

    public function redeem(GameProfileInterface $profile, string $code): CodeRedeemResult
    {
        if (!$profile instanceof ElementagamesGameProfile) {
            throw new \InvalidArgumentException('Not an Elementa Games profile.');
        }

        try {
            $result = $this->redeemService->redeem($profile, $code);
        } catch (ElementagamesApiException $e) {
            // Its messages are written for the user
            return CodeRedeemResult::refused($e->getMessage());
        }

        return $result->status === RedeemResult::REDEEMED ? CodeRedeemResult::redeemed($result->message) : CodeRedeemResult::refused($result->message);
    }
}
