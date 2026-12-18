<?php

namespace App\ElementagamesBundle\Command;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\ElementagamesProfileSyncService;
use App\GamesBundle\Command\AbstractFetchGameProfilesCommand;
use App\GamesBundle\Model\Game\GameAccountInterface;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * A refused session flags the account (token_refresh_failed) before the failure is reported, as the sync endpoint does.
 *
 * @extends AbstractFetchGameProfilesCommand<ElementagamesAccount>
 */
#[AsCommand(
    name: 'elementagames:fetch-game-profiles',
    description: 'Fetch the game profiles of Elementa Games accounts from the passport role list'
)]
class ElementagamesFetchGameProfilesCommand extends AbstractFetchGameProfilesCommand
{
    public function __construct(
        private readonly ElementagamesAccountRepository $accountRepository,
        private readonly ElementagamesProfileSyncService $profileSyncService,
    ) {
        parent::__construct();
    }

    protected function getProviderName(): string
    {
        return 'Elementa Games';
    }

    protected function getAccountRepository(): ElementagamesAccountRepository
    {
        return $this->accountRepository;
    }

    protected function fetchGameProfiles(GameAccountInterface $account): array
    {
        \assert($account instanceof ElementagamesAccount);

        $this->profileSyncService->syncProfiles($account);

        return $account->getGameProfiles()->toArray();
    }
}
