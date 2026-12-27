<?php

namespace App\AnimeBundle\Controller;

use App\AnimeBundle\Exception\AnimeUserFacingException;
use App\AnimeBundle\Model\Api\AnimeSettingsInput;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\DownloadRetryPolicy;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\CoreBundle\Service\Admin\ScheduledTaskManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The Settings page of the anime admins (see the README, "Settings page").
 */
#[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
#[Route('/api/settings', name: 'api_settings', format: 'json')]
class ApiSettingsController extends AbstractController
{
    public function __construct(
        private readonly AnimeSettings $settings,
    ) {
    }

    /**
     * {settings, configuration}: the choices of the page, and what the configuration files and the code decide, only
     * to be shown. A secret is only a boolean: whether it is set.
     */
    #[Route('', name: '', methods: ['GET'])]
    public function get(LibraryRoots $roots, ScheduledTaskManager $schedule): Response
    {
        return $this->json([
            'settings' => $this->settings(),
            'configuration' => [
                'trackers' => $this->byTracker(fn(string $tracker): array => [
                    'url' => $this->getParameter("anime.$tracker.url"),
                    'api_url' => $this->getParameter("anime.$tracker.api_url"),
                    'default_user' => $this->settings->defaultTrackerUser($tracker),
                    'client_id' => $this->isSet("anime.$tracker.client_id"),
                    'client_secret' => $this->isSet("anime.$tracker.client_secret"),
                ]),
                'providers' => [
                    'animeworld' => [
                        'url' => $this->getParameter('anime.animeworld.url'),
                        'api_url' => $this->getParameter('anime.animeworld.api_url'),
                        'client_id' => $this->isSet('anime.animeworld.client_id'),
                        'api_key' => $this->isSet('anime.animeworld.api_key'),
                    ],
                    'animeunity' => ['url' => $this->getParameter('anime.animeunity.url')],
                ],
                'folders' => [
                    'series' => $roots->root(Library::series),
                    'temp' => $this->getParameter('anime.temp_folder'),
                    'films' => $roots->isEnabled(Library::films) ? $roots->root(Library::films) : null,
                ],
                'yt_dlp' => $this->getParameter('anime.youtube_dl.bin_path'),
                'schedule' => $this->schedule($schedule),
                'retries' => [
                    'download_delays' => DownloadRetryPolicy::DOWNLOAD_DELAYS,
                    'link_delay' => DownloadRetryPolicy::LINK_DELAY,
                    'link_retries' => DownloadRetryPolicy::LINK_RETRIES,
                ],
            ],
        ]);
    }

    /**
     * Save every choice, and refresh the lists that no longer match them: the ones of a tracker whose user name
     * changed, and the ones of a new main tracker, which may never have been read. Until then the automatic downloads
     * would follow the old lists. Answers {settings, refreshed}, with the trackers whose lists are being refreshed.
     */
    #[Route('', name: '_save', methods: ['PUT'])]
    public function save(
        #[MapRequestPayload]
        AnimeSettingsInput           $input,
        SavedAnimeSettingsRepository $repository,
        MessageBusInterface          $bus,
    ): Response
    {
        $before = $this->settings();
        $users = array_filter(array_map(static fn(?string $user): string => trim((string) $user), $input->trackerUsers), static fn(string $user): bool => $user !== '');
        if (($users[$input->mainTracker] ?? $this->settings->defaultTrackerUser($input->mainTracker)) === null) {
            throw AnimeUserFacingException::badRequest('The main tracker needs a user name.');
        }

        $repository->save($repository->get()
            ->setMainTracker($input->mainTracker)
            ->setMainProvider($input->mainProvider)
            ->setTrackerUsers($users)
            ->setDownloadStatuses(array_map(array_values(...), $input->downloadStatuses)));

        $after = $this->settings();
        $refreshed = array_values(array_filter(AnimeSettingsInput::TRACKERS, fn(string $tracker): bool => $this->settings->trackerUser($tracker) !== null
            && ($after['tracker_users'][$tracker] !== $before['tracker_users'][$tracker]
                || ($tracker === $after['main_tracker'] && $tracker !== $before['main_tracker']))));
        foreach ($refreshed as $tracker) {
            // The manga list is in MangaBundle, which depends on this bundle: only the name of its command is known here
            foreach (['anime:cache-refresh', 'manga:list:refresh'] as $command) {
                $bus->dispatch(new RunCommandMessage("$command --tracker $tracker"), [new TransportNamesStamp('core_async')]);
            }
        }

        return $this->json(['settings' => $after, 'refreshed' => $refreshed]);
    }

    /**
     * @return array{main_tracker: string, main_provider: string, tracker_users: array<string, ?string>, download_statuses: array<string, list<\App\AnimeBundle\Model\ListAnimeStatus>>}
     */
    private function settings(): array
    {
        return [
            'main_tracker' => $this->settings->mainTracker(),
            'main_provider' => $this->settings->mainProvider(),
            // null: the user name of .env
            'tracker_users' => $this->byTracker($this->settings->savedTrackerUser(...)),
            'download_statuses' => $this->byTracker($this->settings->downloadStatuses(...)),
        ];
    }

    /**
     * The scheduled tasks of this bundle, next run first: their command, their cron expression and their next run.
     *
     * @return list<array{task: string, trigger: string, next_run_at: ?\DateTimeImmutable}>
     */
    private function schedule(ScheduledTaskManager $schedule): array
    {
        $tasks = [];
        foreach ($schedule->getViews() as $view) {
            $task = str_replace("'", '', (string) $view->detail);
            if (str_starts_with($task, 'anime:')) {
                $tasks[] = ['task' => $task, 'trigger' => $view->trigger, 'next_run_at' => $view->nextRunAt];
            }
        }

        return $tasks;
    }

    /**
     * @template T
     *
     * @param callable(string): T $value
     *
     * @return array<string, T>
     */
    private function byTracker(callable $value): array
    {
        return array_combine(AnimeSettingsInput::TRACKERS, array_map($value, AnimeSettingsInput::TRACKERS));
    }

    private function isSet(string $parameter): bool
    {
        return !in_array($this->getParameter($parameter), [null, ''], true);
    }
}
