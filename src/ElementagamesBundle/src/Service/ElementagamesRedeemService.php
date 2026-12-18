<?php

namespace App\ElementagamesBundle\Service;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Model\Game\HasCodeRedeemInterface;
use App\ElementagamesBundle\Model\Gift\GiftHistoryPage;
use App\ElementagamesBundle\Model\Gift\RedeemResult;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Service\Sdk\ElementaGiftClient;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Manual code redemption and redemption history of a game profile, with the account's passport session.
 *
 * Codes are only redeemed when the user asks: there is no automatic redemption (and no code source) for these games.
 */
class ElementagamesRedeemService
{
    /**
     * @param ServiceCollectionInterface<object> $locatorByGameId
     */
    public function __construct(
        private readonly ElementaGiftClient $giftClient,
        private readonly EntityManagerInterface $entityManager,
        #[AutowireLocator(services: 'elementagames.game.id', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameId,
        #[Target('elementagames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $code already normalized (capitals, no spaces)
     *
     * @throws ElementagamesAuthException when the session is refused (the account is flagged and flushed first)
     * @throws ElementagamesApiException  when the game cannot redeem codes or Elementa refuses the code
     */
    public function redeem(ElementagamesGameProfile $profile, string $code): RedeemResult
    {
        $account = $this->accountOf($profile);

        try {
            $result = $this->withSession($account, fn (ElementaSession $session): RedeemResult => $this->giftClient->exchange(
                $session,
                (string) $account->getAccountUid(),
                (string) $profile->getGameUid(),
                (string) $profile->getServerId(),
                $code,
            ));
        } catch (ElementagamesApiException $e) {
            // Elementa's answer codes for a refused code are not documented: each refusal is logged with its code, so
            // that the unknown ones (expired, used up, ...) are learnt from real use. Sessions and outages are not.
            if (!$e instanceof ElementagamesAuthException && $e->getApiCode() !== null) {
                $this->logger->info('Elementa Games code refused.', [
                    'profile_id' => $profile->getId(),
                    'code' => $code,
                    'api_code' => $e->getApiCode(),
                    'message' => $e->getMessage(),
                ]);
            }

            throw $e;
        }

        $this->logger->info('Elementa Games code redeemed by hand.', [
            'profile_id' => $profile->getId(),
            'code' => $code,
            'status' => $result->status,
        ]);

        return $result;
    }

    /**
     * @throws ElementagamesAuthException when the session is refused (the account is flagged and flushed first)
     */
    public function history(ElementagamesGameProfile $profile, int $page): GiftHistoryPage
    {
        $account = $this->accountOf($profile);

        return $this->withSession($account, fn (ElementaSession $session): GiftHistoryPage => $this->giftClient->history(
            $session,
            (string) $account->getAccountUid(),
            (string) $profile->getGameUid(),
            (string) $profile->getServerId(),
            $page,
        ));
    }

    private function accountOf(ElementagamesGameProfile $profile): ElementagamesAccount
    {
        $gameId = (int) $profile->getGameId();
        $game = $this->locatorByGameId->has($gameId) ? $this->locatorByGameId->get($gameId) : null;
        if (!$game instanceof HasCodeRedeemInterface) {
            throw new ElementagamesApiException('This game has no code redemption.');
        }

        $account = $profile->getAccount();
        if (!$account instanceof ElementagamesAccount || empty($account->getChannelToken()) || empty($account->getHeiToken())) {
            throw new ElementagamesAuthException();
        }
        if ($profile->getServerId() === null || $profile->getServerId() === '') {
            throw new ElementagamesApiException('The server of this profile is unknown: sync the profiles first.');
        }

        return $account;
    }

    /**
     * @template T
     *
     * @param callable(ElementaSession): T $call
     *
     * @return T
     */
    private function withSession(ElementagamesAccount $account, callable $call): mixed
    {
        try {
            return $call(ElementaSession::ofAccount($account));
        } catch (ElementagamesAuthException $e) {
            $account->setTokenRefreshFailed(true);
            $this->entityManager->flush();

            throw $e;
        }
    }
}
