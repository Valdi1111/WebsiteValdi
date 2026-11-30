<?php

namespace App\KurogamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Security\GameAccountOwnerVoter;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Service\KurogamesProfileSyncService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER_KUROGAMES', null, 'Access Denied.')]
#[Route('/accounts', name: 'api_kurogames_accounts_', format: 'json')]
class ApiAccountsController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly KurogamesAccountRepository $accountRepository,
    ) {
    }

    #[Route('', name: 'get', methods: ['GET'])]
    public function apiAccountsGet(#[CurrentUser] User $user): Response
    {
        return $this->json($this->accountRepository->findBy(['user' => $user], ['id' => 'ASC']));
    }

    /**
     * Refreshes the game profiles from the launcher role list. A session refused by Kuro flags the account and
     * returns 409 (a new login is needed); an outage returns 502 and changes nothing.
     */
    #[Route('/{account}/sync', name: 'sync', requirements: ['account' => '\d+'], methods: ['POST'])]
    #[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
    public function apiAccountsSync(
        #[MapEntity(message: 'Account not found.')] KurogamesAccount $account,
        KurogamesProfileSyncService $profileSyncService,
    ): Response {
        return $this->json($profileSyncService->syncProfiles($account));
    }

    #[Route('/{account}', name: 'delete', requirements: ['account' => '\d+'], methods: ['DELETE'])]
    #[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
    public function apiAccountsDelete(#[MapEntity(message: 'Account not found.')] KurogamesAccount $account): Response
    {
        $id = $account->getId();
        $this->entityManager->remove($account);
        $this->entityManager->flush();

        return $this->json(['id' => $id]);
    }
}
