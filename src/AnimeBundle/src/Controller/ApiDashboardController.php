<?php

namespace App\AnimeBundle\Controller;

use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\HiddenSequelRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\ListAnimeSequelsRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\SeasonGaps;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The cards of the Dashboard page (see the README, "Dashboard"), always for the main tracker of the settings: the
 * answers say which one it is.
 */
#[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
#[Route('/api/dashboard', name: 'api_dashboard_', format: 'json')]
class ApiDashboardController extends AbstractController
{
    private const array SEQUEL = ['tracker' => MyAnimeListTracker::TRACKER_NAME . '|' . AniListTracker::TRACKER_NAME, 'id' => '\d+'];

    /**
     * The anime with a season folder that miss some episodes, as the "Not on disk" filter of the season folders table finds
     * them, but each with its own episodes only: {tracker, disk_read, rows}, each row {id, title, status, count, not_out,
     * reasons: [{reason, count, episodes}]}. Title and status are null for an anime that is no longer in the list.
     */
    #[Route('/missing-episodes', name: 'missing_episodes', methods: ['GET'])]
    public function missingEpisodes(Request $request, AnimeSettings $settings, SeasonGaps $gaps, ListAnimeRepository $listAnime): Response
    {
        // The session is locked while a request uses it (PdoSessionHandler): a slow disk would hold the other requests of
        // the user, on every site
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $tracker = $settings->mainTracker();
        $reports = $gaps->forTracker($tracker, true);
        $rows = [];
        foreach ($reports as $id => $report) {
            $own = $report->of($id);
            $holes = $own->holes();
            if ($holes === []) {
                continue;
            }
            $reasons = [];
            foreach (MissingReason::cases() as $reason) {
                $numbers = $reason->isHole() ? $own->numbersWith($reason) : [];
                if ($numbers !== []) {
                    $reasons[] = ['reason' => $reason->value, 'count' => count($numbers), 'episodes' => SeasonGapsReport::ranges($numbers)];
                }
            }
            $rows[$id] = [
                'id' => $id,
                'title' => null,
                'status' => null,
                'count' => count($holes),
                'not_out' => count($own->numbersWith(MissingReason::not_out)),
                'reasons' => $reasons,
            ];
        }
        foreach ($rows === [] ? [] : $listAnime->findBy(['tracker' => $tracker, 'id' => array_keys($rows)]) as $anime) {
            $rows[$anime->getId()]['title'] = $anime->getTitle();
            $rows[$anime->getId()]['status'] = $anime->getStatus();
        }

        return $this->json([
            'tracker' => $tracker,
            // A film is never looked at, so it says nothing about the disk
            'disk_read' => array_all($reports, static fn(SeasonGapsReport $report): bool => $report->skipped !== null || $report->diskRead),
            'rows' => array_values($rows),
        ]);
    }

    /**
     * The sequels of the anime completed or being watched that are not in the list, with any status: {tracker, read, rows},
     * each row {id, title, format, start_date, url, after, hidden}, "after" the titles of the anime it follows. "read" is
     * false until anime:sequels:check has read one anime.
     */
    #[Route('/sequels', name: 'sequels', methods: ['GET'])]
    public function sequels(AnimeSettings $settings, ListAnimeRepository $listAnime, ListAnimeSequelsRepository $sequels, HiddenSequelRepository $hiddenSequels): Response
    {
        $tracker = $settings->mainTracker();
        $read = $sequels->findRead($tracker);
        $list = $listAnime->findTitles();
        $hidden = $hiddenSequels->findIds($tracker);
        $rows = [];
        foreach ($read as $anime) {
            foreach ($anime['sequels'] as $sequel) {
                $id = $sequel['id'];
                if (!isset($list["$tracker:$id"])) {
                    $rows[$id] ??= $sequel + ['after' => [], 'hidden' => in_array($id, $hidden, true)];
                    $rows[$id]['after'][] = $anime['title'];
                }
            }
        }

        return $this->json(['tracker' => $tracker, 'read' => $read !== [], 'rows' => array_values($rows)]);
    }

    #[Route('/sequels/{tracker}/{id}/hide', name: 'sequels_hide', requirements: self::SEQUEL, methods: ['POST'])]
    public function hideSequel(string $tracker, int $id, HiddenSequelRepository $hiddenSequels): Response
    {
        $hiddenSequels->hide($tracker, $id);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/sequels/{tracker}/{id}/restore', name: 'sequels_restore', requirements: self::SEQUEL, methods: ['POST'])]
    public function restoreSequel(string $tracker, int $id, HiddenSequelRepository $hiddenSequels): Response
    {
        $hiddenSequels->restore($tracker, $id);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
