<?php

namespace App\KurogamesBundle\Command;

use App\GamesBundle\Command\AbstractFetchGameProfilesCommand;
use App\GamesBundle\Model\Game\GameAccountInterface;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Service\KurogamesProfileSyncService;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * @extends AbstractFetchGameProfilesCommand<KurogamesAccount>
 */
#[AsCommand(
    name: 'kurogames:fetch-game-profiles',
    description: 'Fetch the game profiles of Kuro Games accounts from the launcher role list',
)]
class KurogamesFetchGameProfilesCommand extends AbstractFetchGameProfilesCommand
{
    public function __construct(
        private readonly KurogamesAccountRepository $accountRepository,
        private readonly KurogamesProfileSyncService $profileSyncService,
    ) {
        parent::__construct();
    }

    protected function getProviderName(): string
    {
        return 'Kuro Games';
    }

    protected function getAccountRepository(): KurogamesAccountRepository
    {
        return $this->accountRepository;
    }

    protected function fetchGameProfiles(GameAccountInterface $account): array
    {
        \assert($account instanceof KurogamesAccount);

        return $this->profileSyncService->syncProfiles($account);
    }

    protected function getExtraColumns(): array
    {
        return [
            'GameId' => static fn (KurogamesGameProfile $profile): ?int => $profile->getGameId(),
            'Server' => static fn (KurogamesGameProfile $profile): ?string => $profile->getRegion(),
            'ServerId' => static fn (KurogamesGameProfile $profile): ?string => $profile->getServerId(),
        ];
    }
}
