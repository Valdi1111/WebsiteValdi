<?php

namespace App\ElementagamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureCookie;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Message\Profile\ImportPullsBackupMessage;
use App\ElementagamesBundle\Model\Game\GameInterface;
use App\ElementagamesBundle\Model\Game\HasPullTrackerInterface;
use App\ElementagamesBundle\Repository\ElementagamesPullRepository;
use App\ElementagamesBundle\Service\Pull\ElementagamesPullCardBuilder;
use App\ElementagamesBundle\Service\Pull\PullBackupImporterManager;
use App\ElementagamesBundle\Service\Pull\PullBackupImportService;
use App\ElementagamesBundle\Service\Pull\PullOperationTracker;
use App\ElementagamesBundle\Service\Pull\SilverPalacePullStatsCalculator;
use App\GamesBundle\Model\Pull\Card\PullCardQuery;
use App\GamesBundle\Security\GameAccountOwnerVoter;
use App\GamesBundle\Service\Pull\Card\PullCardLimiter;
use App\GamesBundle\Service\Pull\Card\PullCardRenderer;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Pull tracker of a game profile, fed by file imports only (silver-palace-exporter): overview, list, import, import
 * status and shareable card. Same paths and route names as the other providers' pull endpoints.
 */
#[IsGranted('ROLE_USER_ELEMENTAGAMES', null, 'Access Denied.')]
#[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
#[Route('/accounts/{account}/gameProfiles/{gameProfile}/pulls', name: 'api_elementagames_game_profiles_pulls_', requirements: ['account' => '\d+', 'gameProfile' => '\d+'], format: 'json')]
class ApiGameProfilePullsController extends AbstractController
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameId
     */
    public function __construct(
        #[AutowireLocator(services: 'elementagames.game.id', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameId,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * Backup import: the file is checked (format, role, server) before anything is queued. The shared import drawer
     * sends a single file as "file" (the importer takes one file).
     */
    #[Route('/import-backup', name: 'import_backup', methods: ['POST'])]
    public function apiGameProfilePullsImportBackup(
        Request $req,
        #[CurrentUser] User $user,
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] ElementagamesGameProfile $gameProfile,
        PullBackupImporterManager $importerManager,
        PullBackupImportService $importService,
        PullOperationTracker $operationTracker,
        MessageBusInterface $bus,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $gameService = $this->getPullTrackerGame($gameProfile);

        $importerKey = trim($req->request->getString('importer'));
        $importer = $importerManager->getByKey($importerKey);
        if ($importer === null || !$importerManager->supportsGameService($importer, $gameService)) {
            throw new BadRequestHttpException(sprintf('Importer "%s" is not supported for %s.', $importerKey, $gameService->getGameName()));
        }

        /** @var list<mixed> $files */
        $files = $req->files->has('file') ? [$req->files->get('file')] : array_values($req->files->all('files'));
        if ($files === [] || count($files) > $importer->getMaxFiles()) {
            throw new BadRequestHttpException($importer->getMaxFiles() > 1
                ? sprintf('Please upload between 1 and %d files.', $importer->getMaxFiles())
                : 'Please upload one export file.');
        }
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                throw new BadRequestHttpException('Please upload a valid export file.');
            }
            if ($file->getSize() > PullBackupImporterManager::MAX_UPLOAD_BYTES) {
                throw new BadRequestHttpException(sprintf('"%s" exceeds the maximum allowed size of %d MB.', $file->getClientOriginalName(), PullBackupImporterManager::MAX_UPLOAD_BYTES / 1048576));
            }
            $extension = '.' . strtolower($file->getClientOriginalExtension());
            if (!in_array($extension, $importer->getAcceptedExtensions(), true)) {
                throw new BadRequestHttpException(sprintf('Unsupported file extension "%s". Expected: %s.', $extension, implode(', ', $importer->getAcceptedExtensions())));
            }
        }

        if ($operationTracker->hasActiveBackupImport((int) $gameProfile->getId())) {
            throw new ConflictHttpException('A backup import is already in progress for this profile.');
        }

        $tempDir = $this->projectDir . '/var/tmp/elementagames_pull_imports';
        if (!is_dir($tempDir) && !@mkdir($tempDir, 0775, true) && !is_dir($tempDir)) {
            throw new \RuntimeException('Failed to create the temporary upload directory.');
        }

        $filePaths = [];
        try {
            foreach ($files as $file) {
                // Server-generated names only: the client file name is never used on disk
                $tempFilename = Uuid::v4()->toRfc4122() . '.' . ltrim($importer->getAcceptedExtensions()[0] ?? '.dat', '.');
                $file->move($tempDir, $tempFilename);
                $filePath = $tempDir . '/' . $tempFilename;
                $filePaths[] = $filePath;

                try {
                    $inspection = $importer->inspect($filePath);
                } catch (\InvalidArgumentException $e) {
                    throw new BadRequestHttpException(sprintf('%s: %s', $file->getClientOriginalName(), $e->getMessage()));
                }

                $mismatch = $inspection->getProfileMismatch($gameProfile->getGameUid(), $gameProfile->getServerId());
                if ($mismatch !== null) {
                    throw new BadRequestHttpException(sprintf('%s: %s', $file->getClientOriginalName(), $mismatch));
                }
            }

            $banners = $importService->buildBannerProgress($importer, $filePaths);
            $operation = $operationTracker->startBackupImport(
                (int) $gameProfile->getId(),
                $user->getId(),
                $importerKey,
                $importer->getLabel(),
                array_sum(array_column($banners, 'total')),
                $banners,
            );

            $bus->dispatch(new ImportPullsBackupMessage(
                operationId: (string) $operation['id'],
                gameProfileId: (int) $gameProfile->getId(),
                importerKey: $importerKey,
                filePaths: $filePaths,
            ));
        } catch (\Throwable $e) {
            foreach ($filePaths as $filePath) {
                @unlink($filePath);
            }
            if (isset($operation)) {
                $operationTracker->failOperation((string) $operation['id'], 'The import could not be queued.');
            }

            throw $e;
        }

        return $this->json([
            'success' => true,
            'message' => 'Pull import queued in background.',
            'operation' => $operation,
        ], Response::HTTP_ACCEPTED);
    }

    #[Route('/operations/{operationId}', name: 'operation_status', requirements: ['operationId' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function apiGameProfilePullsOperationStatus(
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] ElementagamesGameProfile $gameProfile,
        string $operationId,
        PullOperationTracker $operationTracker,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);

        $operation = $operationTracker->getOperation($operationId);
        if ($operation === null || (int) ($operation['profile_id'] ?? 0) !== (int) $gameProfile->getId()) {
            throw new NotFoundHttpException('Pull operation not found.');
        }

        return $this->json(['operation' => $operation]);
    }

    #[Route('/overview', name: 'overview', methods: ['GET'])]
    public function apiGameProfilePullsOverview(
        Request $req,
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] ElementagamesGameProfile $gameProfile,
        ElementagamesPullRepository $pullRepository,
        SilverPalacePullStatsCalculator $statsCalculator,
        PullBackupImporterManager $importerManager,
        PullOperationTracker $operationTracker,
        MercureCookie $mercureCookie,
        PullItemIconUrlBuilder $iconUrlBuilder,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $gameService = $this->getPullTrackerGame($gameProfile);

        // The one Mercure cookie of the site (see the CoreBundle Mercure README), with the user's topic of this provider,
        // which gets the updates of all their profiles (the page keeps those of this one). Without a cookie (it could
        // not be set) the page gets no topic and polls
        $mercureTopic = $operationTracker->getUserTopic((int) $account->getUser()?->getId());
        if (!in_array($mercureTopic, $mercureCookie->set($req) ?? [], true)) {
            $mercureTopic = null;
        }

        $rarityConfig = $gameService->getRarityConfig();
        $banners = [];
        $monthly = [];
        $totalPulls = 0;
        foreach ($gameService->getBannerGroups($pullRepository->findPoolNames($gameProfile)) as $bannerGroup) {
            $computed = $statsCalculator->compute(
                $pullRepository->findBannerRows($gameProfile, $bannerGroup['key']),
                $bannerGroup,
                $rarityConfig,
                $gameService->getBannerPullLabels($bannerGroup['key']),
            );

            $banners[] = $this->enrichSummaryIcons($iconUrlBuilder, $gameService, $computed['summary']);
            $totalPulls += $computed['summary']['total_pulls'];

            foreach ($computed['monthly'] as $month => $counts) {
                $monthly[$month] ??= ['month' => (string) $month, 'total' => 0, 's_count' => 0, 'a_count' => 0];
                $monthly[$month]['total'] += $counts['total'];
                $monthly[$month]['s_count'] += $counts['s_count'];
                $monthly[$month]['a_count'] += $counts['a_count'];
            }
        }
        ksort($monthly);

        return $this->json([
            'profile' => $gameProfile,
            'rarity_config' => $rarityConfig,
            'total_pulls' => $totalPulls,
            'banners' => $banners,
            'monthly_timeline' => array_values($monthly),
            'available_backup_importers' => $importerManager->getMetadataForGameService($gameService),
            'mercure_topic' => $mercureTopic,
            'active_operation' => $operationTracker->getActiveOperationForProfile((int) $gameProfile->getId()),
        ]);
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function apiGameProfilePullsList(
        Request $req,
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] ElementagamesGameProfile $gameProfile,
        ElementagamesPullRepository $pullRepository,
        SilverPalacePullStatsCalculator $statsCalculator,
        PullItemIconUrlBuilder $iconUrlBuilder,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $gameService = $this->getPullTrackerGame($gameProfile);

        $bannerGroups = $gameService->getBannerGroups($pullRepository->findPoolNames($gameProfile));
        $bannerKey = $req->query->getString('banner', $req->query->getString('category')) ?: (string) array_key_first($bannerGroups);
        $bannerGroup = $bannerGroups[$bannerKey] ?? throw new BadRequestHttpException(sprintf('Unknown banner "%s".', $bannerKey));

        $rarities = [];
        foreach (explode(',', $req->query->getString('rarities')) as $rarity) {
            $rarity = trim($rarity);
            if (ctype_digit($rarity)) {
                $rarities[] = (int) $rarity;
            }
        }
        $page = max(1, $req->query->getInt('page', 1));
        $limit = min(100, max(5, $req->query->getInt('limit', 15)));

        $rarityConfig = $gameService->getRarityConfig();
        $computed = $statsCalculator->compute(
            $pullRepository->findBannerRows($gameProfile, $bannerGroup['key']),
            $bannerGroup,
            $rarityConfig,
            $gameService->getBannerPullLabels($bannerGroup['key']),
        );
        $result = $statsCalculator->filterAndPaginate($computed['items'], $rarities, $req->query->getString('search') ?: null, $page, $limit);

        return $this->json([
            'banner' => $this->enrichSummaryIcons($iconUrlBuilder, $gameService, $computed['summary']),
            'rarity_config' => $rarityConfig,
            'items' => $iconUrlBuilder->enrichPullRows($gameService, $result['items']),
            'total' => $result['total'],
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    /**
     * The shareable pulls card (PNG download): one banner, or every banner with pulls; see PullCardQuery.
     */
    #[Route('/card', name: 'card', methods: ['GET'])]
    public function apiGameProfilePullsCard(
        #[CurrentUser] User $user,
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] ElementagamesGameProfile $gameProfile,
        ElementagamesPullCardBuilder $cardBuilder,
        PullCardRenderer $cardRenderer,
        PullCardLimiter $cardLimiter,
        #[MapQueryString]
        PullCardQuery $query = new PullCardQuery(),
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $cardLimiter->consume($user);

        try {
            $card = $cardBuilder->build($gameProfile, $query->banner, $query->all, $query->player);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        }

        return $cardRenderer->renderResponse($card);
    }

    /**
     * Images of the 5★ pulls of a banner summary (recent_s_pulls and oldest_s).
     *
     * @param array<string, mixed> $summary
     *
     * @return array<string, mixed>
     */
    private function enrichSummaryIcons(PullItemIconUrlBuilder $iconUrlBuilder, GameInterface $gameService, array $summary): array
    {
        $summary['recent_s_pulls'] = $iconUrlBuilder->enrichPullRows($gameService, $summary['recent_s_pulls']);
        if ($summary['oldest_s'] !== null) {
            $summary['oldest_s'] = $iconUrlBuilder->enrichPullRows($gameService, [$summary['oldest_s']])[0];
        }

        return $summary;
    }

    private function assertProfileOfAccount(ElementagamesAccount $account, ElementagamesGameProfile $gameProfile): void
    {
        if ($gameProfile->getAccount()?->getId() !== $account->getId()) {
            throw new NotFoundHttpException('Game profile not found.');
        }
    }

    private function getPullTrackerGame(ElementagamesGameProfile $gameProfile): GameInterface&HasPullTrackerInterface
    {
        $gameId = (int) $gameProfile->getGameId();
        $gameService = $this->locatorByGameId->has($gameId) ? $this->locatorByGameId->get($gameId) : null;
        if (!$gameService instanceof GameInterface || !$gameService instanceof HasPullTrackerInterface) {
            throw new BadRequestHttpException('This game profile does not support pull tracking.');
        }

        return $gameService;
    }
}
