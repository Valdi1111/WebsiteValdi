<?php

namespace App\KurogamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Auth\SubmitCaptchaRequest;
use App\GamesBundle\Security\GameAccountOwnerVoter;
use App\GamesBundle\Service\GeetestService;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Model\Auth\KurogamesLoginStepResult;
use App\KurogamesBundle\Model\Auth\StartLoginRequest;
use App\KurogamesBundle\Service\KurogamesAuthService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * Email + password login wizard, with a GeeTest v4 captcha step when Kuro asks for one.
 */
#[IsGranted('ROLE_USER_KUROGAMES', null, 'Access Denied.')]
#[Route('/accounts', name: 'api_kurogames_accounts_auth_', format: 'json')]
class ApiAccountAuthController extends AbstractController
{
    public function __construct(
        private readonly KurogamesAuthService $authService,
        private readonly GeetestService $geetestService,
    ) {
    }

    #[Route('/login/start', name: 'login_start', methods: ['POST'])]
    public function loginStart(
        #[CurrentUser] User $user,
        #[MapRequestPayload] StartLoginRequest $payload,
    ): Response {
        return $this->jsonStepResult($this->authService->startLogin($user, $payload->email, $payload->password));
    }

    #[Route('/{account}/relogin/start', name: 'relogin_start', requirements: ['account' => '\d+'], methods: ['POST'])]
    #[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
    public function reloginStart(
        #[CurrentUser] User $user,
        #[MapEntity(message: 'Account not found.')] KurogamesAccount $account,
        #[MapRequestPayload] StartLoginRequest $payload,
    ): Response {
        return $this->jsonStepResult($this->authService->startLogin($user, $payload->email, $payload->password, $account));
    }

    #[Route('/login/captcha', name: 'login_captcha', methods: ['POST'])]
    public function loginCaptcha(
        #[CurrentUser] User $user,
        #[MapRequestPayload] SubmitCaptchaRequest $payload,
    ): Response {
        return $this->jsonStepResult($this->authService->submitCaptcha($user, $payload->getLoginSessionId(), $payload->getCaptcha()));
    }

    #[Route('/login/geetest-frame', name: 'geetest_frame', methods: ['GET'], format: 'html')]
    public function geetestFrame(
        Request $request,
        #[CurrentUser] User $user,
    ): Response {
        $loginSessionId = trim($request->query->getString('login_session_id'));
        if ('' === $loginSessionId) {
            throw new BadRequestHttpException('Missing login_session_id parameter.');
        }

        return $this->geetestService->createFrameResponse($this->authService->getSessionCaptchaConfig($user, $loginSessionId), 4);
    }

    /**
     * 201 when the login created the account, 200 otherwise (captcha step, re-login, account already linked).
     */
    private function jsonStepResult(KurogamesLoginStepResult $result): Response
    {
        return $this->json($result, $result->isCreated() ? Response::HTTP_CREATED : Response::HTTP_OK, context: [
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['gameProfiles'],
        ]);
    }
}
