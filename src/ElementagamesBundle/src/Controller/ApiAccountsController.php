<?php

namespace App\ElementagamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\ElementagamesProfileSyncService;
use App\GamesBundle\Security\GameAccountOwnerVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER_ELEMENTAGAMES', null, 'Access Denied.')]
#[Route('/accounts', name: 'api_elementagames_accounts_', format: 'json')]
class ApiAccountsController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ElementagamesAccountRepository $accountRepository,
    ) {
    }

    #[Route('', name: 'get', methods: ['GET'])]
    public function apiAccountsGet(#[CurrentUser] User $user): Response
    {
        return $this->json($this->accountRepository->findBy(['user' => $user], ['id' => 'ASC']));
    }

    /**
     * Refreshes the game profiles from the passport role list. A refused session flags the account and returns 409.
     */
    #[Route('/{account}/sync', name: 'sync', requirements: ['account' => '\d+'], methods: ['POST'])]
    #[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
    public function apiAccountsSync(
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        ElementagamesProfileSyncService $profileSyncService,
    ): Response {
        $profileSyncService->syncProfiles($account);

        return $this->json($account->getGameProfiles()->toArray());
    }

    /**
     * Removes the account from this site. The session stays listed among the trusted devices of the Elementa User
     * Center until it expires or the user removes it there.
     */
    #[Route('/{account}', name: 'delete', requirements: ['account' => '\d+'], methods: ['DELETE'])]
    #[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
    public function apiAccountsDelete(#[MapEntity(message: 'Account not found.')] ElementagamesAccount $account): Response
    {
        $id = $account->getId();
        $this->entityManager->remove($account);
        $this->entityManager->flush();

        return $this->json(['id' => $id]);
    }
}
