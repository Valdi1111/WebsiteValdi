<?php

namespace App\ElementagamesBundle\Service;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Model\Game\GameInterface;
use App\ElementagamesBundle\Model\Sdk\ElementaRole;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Creates/updates the game profiles of an account from the passport role list.
 *
 * The role list covers every Elementa game of the account: only roles whose application id belongs to a game service
 * of this bundle become profiles. Profiles of roles no longer listed are kept (as the other providers do).
 */
class ElementagamesProfileSyncService
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ElementaSdkClient $sdkClient,
        #[AutowireLocator(services: 'elementagames.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param list<ElementaRole>|null $roles roles already fetched
     *
     * @throws ElementagamesAuthException when the session is refused (the account is flagged and flushed first)
     */
    public function syncProfiles(ElementagamesAccount $account, ?array $roles = null): void
    {
        if ($roles === null) {
            $session = ElementaSession::ofAccount($account);
            try {
                $roles = $this->sdkClient->queryRoles($session);
            } catch (ElementagamesAuthException $e) {
                // A re-login while this call ran replaced the tokens read above: ask again with the new ones instead
                // of flagging the fresh session (same guard as the keep-alive)
                if (!$this->tokensChangedMeanwhile($account, $session)) {
                    $this->flagRefused($account);

                    throw $e;
                }
                try {
                    $roles = $this->sdkClient->queryRoles(ElementaSession::ofAccount($account));
                } catch (ElementagamesAuthException $retryError) {
                    $this->flagRefused($account);

                    throw $retryError;
                }
            }
        }

        $gamesByAppId = [];
        /** @var GameInterface $game */
        foreach ($this->locatorByGameBiz as $game) {
            $gamesByAppId[$game::getPassportAppId()] = $game;
        }

        $existing = [];
        foreach ($account->getGameProfiles() as $profile) {
            $existing[(string) $profile->getGameUid()] = $profile;
        }

        foreach ($roles as $role) {
            $game = $gamesByAppId[$role->appId] ?? null;
            if ($game === null) {
                continue;
            }

            $profile = $existing[$role->roleUid] ?? null;
            if ($profile === null) {
                $profile = (new ElementagamesGameProfile())->setGameUid($role->roleUid);
                $account->addGameProfile($profile);
                $this->entityManager->persist($profile);
                $existing[$role->roleUid] = $profile;
            }

            $region = $game->getRegionForServer($role->serverId, $role->serverName);
            $profile
                ->setGameId($game::getGameId())
                ->setGameBiz($game::getGameBiz())
                ->setGameName($game->getGameName())
                ->setNickname($role->roleName)
                ->setLevel($role->level)
                ->setServerId($role->serverId)
                ->setRegionName($role->serverName ?? $region)
                ->setRegion($region)
                ->setParsedRegion($region)
                ->setParsedTimezone($game->getTimezoneForRegion($region))
                ->setAvatarId($role->avatarKey)
                ->setIconUrl($game->getIcon());
        }

        // The role list just accepted the session: a previous refusal no longer applies
        $account
            ->setTokenRefreshFailed(false)
            ->setLastSyncedAt($this->clock->now());

        $this->entityManager->flush();
    }

    private function flagRefused(ElementagamesAccount $account): void
    {
        $account->setTokenRefreshFailed(true);
        $this->entityManager->flush();
    }

    private function tokensChangedMeanwhile(ElementagamesAccount $account, ElementaSession $usedSession): bool
    {
        if ($account->getId() === null) {
            return false;
        }

        $this->entityManager->refresh($account);

        return $account->getChannelToken() !== $usedSession->channelToken
            || $account->getHeiToken() !== $usedSession->heiToken;
    }
}
