<?php

namespace App\ElementagamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Model\Auth\StartLoginRequest;
use App\ElementagamesBundle\Service\ElementagamesAuthService;
use App\ElementagamesBundle\Service\TencentCaptchaFrameRenderer;
use App\GamesBundle\Model\Auth\LoginStepResult;
use App\GamesBundle\Model\Auth\SubmitCaptchaRequest;
use App\GamesBundle\Security\GameAccountOwnerVoter;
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
 * Email + password login wizard, with a Tencent captcha step when the login server asks for one.
 */
#[IsGranted('ROLE_USER_ELEMENTAGAMES', null, 'Access Denied.')]
#[Route('/accounts', name: 'api_elementagames_accounts_auth_', format: 'json')]
class ApiAccountAuthController extends AbstractController
{
    public function __construct(
        private readonly ElementagamesAuthService $authService,
    ) {
    }

    #[Route('/login/start', name: 'login_start', methods: ['POST'])]
    public function loginStart(
        #[CurrentUser] User $user,
        #[MapRequestPayload] StartLoginRequest $payload,
    ): Response {
        return $this->jsonStepResult($this->authService->startLogin($user, $payload->getEmail(), $payload->getPassword()));
    }

    #[Route('/{account}/relogin/start', name: 'relogin_start', requirements: ['account' => '\d+'], methods: ['POST'])]
    #[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
    public function reloginStart(
        #[CurrentUser] User $user,
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        #[MapRequestPayload] StartLoginRequest $payload,
    ): Response {
        return $this->jsonStepResult($this->authService->startLogin($user, $payload->getEmail(), $payload->getPassword(), $account));
    }

    #[Route('/login/captcha', name: 'login_captcha', methods: ['POST'])]
    public function loginCaptcha(
        #[CurrentUser] User $user,
        #[MapRequestPayload] SubmitCaptchaRequest $payload,
    ): Response {
        return $this->jsonStepResult($this->authService->submitCaptcha($user, $payload->getLoginSessionId(), $payload->getCaptcha()));
    }

    #[Route('/login/captcha-frame', name: 'captcha_frame', methods: ['GET'], format: 'html')]
    public function captchaFrame(
        Request $request,
        #[CurrentUser] User $user,
        TencentCaptchaFrameRenderer $frameRenderer,
    ): Response {
        $loginSessionId = trim($request->query->getString('login_session_id'));
        if ($loginSessionId === '') {
            throw new BadRequestHttpException('Missing login_session_id parameter.');
        }

        return $frameRenderer->createFrameResponse($this->authService->getSessionCaptchaConfig($user, $loginSessionId));
    }

    private function jsonStepResult(LoginStepResult $result): Response
    {
        return $this->json($result, Response::HTTP_OK, context: [
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['gameProfiles'],
        ]);
    }
}
