<?php

namespace App\KurogamesBundle\Service;

use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Creates/updates the game profiles of an account from the launcher role list ("queryPlayerInfo"): one role per
 * server region.
 *
 * Profiles are matched by game UID and never deleted (pulls and settings hang off them), even when the launcher
 * stops listing a role.
 */
class KurogamesProfileSyncService
{
    private const int NICKNAME_MAX_LENGTH = 50;
    private const int REGION_MAX_LENGTH = 50;

    public function __construct(
        private readonly KurogamesSessionService $sessionService,
        private readonly KurogamesSdkClient $sdkClient,
        private readonly WutheringWavesService $game,
        private readonly EntityManagerInterface $entityManager,
        #[Target('kurogames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<KurogamesGameProfile> The game profiles of the account after the sync
     *
     * @throws KurogamesAuthException        when Kuro refuses the session (the account is flagged by the session service)
     * @throws KurogamesUnavailableException when Kuro cannot be reached (nothing is changed)
     * @throws KurogamesException
     */
    public function syncProfiles(KurogamesAccount $account): array
    {
        $players = $this->sdkClient->queryPlayerInfo($this->sessionService->getOauthCode($account));

        $existing = [];
        foreach ($account->getGameProfiles() as $profile) {
            $existing[(string) $profile->getGameUid()] = $profile;
        }

        foreach ($players as $player) {
            $profile = $existing[$player->roleId] ?? null;
            if (null === $profile) {
                $profile = (new KurogamesGameProfile())->setGameUid($player->roleId);
                $account->addGameProfile($profile);
                $this->entityManager->persist($profile);
                $existing[$player->roleId] = $profile;
            }

            // Only "Europe" was seen live: an unknown key keeps its profile, and the server region is then
            // derived from the first digit of the UID
            $region = mb_substr($player->region, 0, self::REGION_MAX_LENGTH);
            $serverRegion = null !== $this->game->getServerId($region)
                ? $region
                : $this->game->getRegionForUid($player->roleId);
            if ($serverRegion !== $region) {
                $this->logger->warning('Kuro launcher role list has an unknown region key.', [
                    'account_id' => $account->getId(),
                    'region' => $region,
                    'resolved_region' => $serverRegion,
                ]);
            }

            $profile
                ->setGameId($this->game::getGameId())
                ->setGameBiz($this->game::getGameBiz())
                ->setGameName($this->game->getGameName())
                ->setNickname(null !== $player->roleName ? mb_substr($player->roleName, 0, self::NICKNAME_MAX_LENGTH) : null)
                ->setLevel($player->level)
                // The raw key of the response: "queryRole" expects it back
                ->setRegion($region)
                ->setRegionName($serverRegion ?? $region)
                ->setServerId($this->game->getServerId($serverRegion) ?? '')
                ->setParsedRegion($serverRegion ?? $region)
                // Region key of kurogames.timezones; "UTC" leaves the profile out of the regional tasks
                ->setParsedTimezone($serverRegion ?? 'UTC')
                // The launcher role list has no avatar image: the card shows the game's icon
                ->setIconUrl($this->game->getIcon());
        }

        $this->entityManager->flush();

        return array_values($account->getGameProfiles()->toArray());
    }
}
