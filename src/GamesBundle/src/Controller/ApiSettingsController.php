<?php

namespace App\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Entity\GamesSettings;
use App\GamesBundle\Model\Settings\UpdateGamesSettingsRequest;
use App\GamesBundle\Repository\GamesSettingsRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings of the user for the whole games site.
 */
#[IsGranted('ROLE_USER_GAMES', null, 'Access Denied.')]
#[Route('/api/settings', name: 'api_settings_', format: 'json')]
class ApiSettingsController extends AbstractController
{
    public function __construct(private readonly GamesSettingsRepository $settingsRepository)
    {
    }

    #[Route('', name: 'get', methods: ['GET'])]
    public function get(#[CurrentUser] User $user): JsonResponse
    {
        return $this->json(self::view($this->settingsRepository->getOrDefault($user)));
    }

    #[Route('', name: 'update', methods: ['PUT'])]
    public function update(
        #[CurrentUser] User $user,
        #[MapRequestPayload] UpdateGamesSettingsRequest $request,
    ): JsonResponse
    {
        $settings = $this->settingsRepository->getOrDefault($user)
            ->setNotificationPlatforms($request->notificationPlatforms)
            ->setCheckInNotification($request->checkInNotification);
        $this->settingsRepository->save($settings);

        return $this->json(self::view($settings));
    }

    /**
     * @return array<string, mixed>
     */
    private static function view(GamesSettings $settings): array
    {
        $user = $settings->getUser();

        return [
            'notification_platforms' => $settings->getNotificationPlatforms(),
            'check_in_notification' => $settings->getCheckInNotification()->value,
            // Nothing is sent to a platform whose account is not linked on the profile page
            'linked' => [
                'discord' => !empty($user->getDiscordUserId()),
                'telegram' => !empty($user->getTelegramChatId()),
            ],
        ];
    }
}
