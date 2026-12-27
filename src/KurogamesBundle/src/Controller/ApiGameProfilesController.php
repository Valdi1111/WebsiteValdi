<?php

namespace App\KurogamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureCookie;
use App\GamesBundle\Model\Pull\Card\PullCardQuery;
use App\GamesBundle\Model\Pull\Manual\CreateManualPullRequest;
use App\GamesBundle\Model\Pull\Manual\DeclarePityRequest;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GamesBundle\Security\GameAccountOwnerVoter;
use App\GamesBundle\Service\Pull\Card\PullCardLimiter;
use App\GamesBundle\Service\Pull\Card\PullCardRenderer;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Message\Profile\ImportConveneRecordsMessage;
use App\KurogamesBundle\Message\Profile\ImportPullsBackupMessage;
use App\KurogamesBundle\Model\ConveneUrl;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\Pull\ImportConveneUrlRequest;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\Pull\KurogamesPullCardBuilder;
use App\KurogamesBundle\Service\Pull\KurogamesPullStatsCalculator;
use App\KurogamesBundle\Service\Pull\ManualPullService;
use App\KurogamesBundle\Service\Pull\PullBackupImporterManager;
use App\KurogamesBundle\Service\Pull\PullBackupImportService;
use App\KurogamesBundle\Service\Pull\PullOperationTracker;
use App\KurogamesBundle\Service\Pull\WwConveneBanners;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_USER_KUROGAMES', null, 'Access Denied.')]
#[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
#[Route('/accounts/{account}', name: 'api_kurogames_game_profiles_', requirements: ['account' => '\d+'], format: 'json')]
class ApiGameProfilesController extends AbstractController
{
    private const int MAX_BACKUP_UPLOAD_BYTES = 26214400; // 25 MiB, as the other providers
    private const int MAX_CONVENE_URL_LENGTH = 2048;
    private const string QUEUE_FAILED_MESSAGE = 'The import could not be queued. Please try again in a moment.';

    /**
     * The game service locator and the project directory serve the pull actions (same constructor as the other
     * providers).
     *
     * @param ServiceLocator<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        #[AutowireLocator(services: 'kurogames.game.biz', indexAttribute: 'key')]
        private readonly ServiceLocator $locatorByGameBiz,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    #[Route('/gameProfiles', name: 'get', methods: ['GET'])]
    public function apiGameProfilesGet(#[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account): Response
    {
        return $this->json($account->getGameProfiles()->toArray());
    }

    #[Route('/gameProfiles/{gameProfile}', name: 'id_get', requirements: ['gameProfile' => '\d+'], methods: ['GET'])]
    public function apiGameProfilesIdGet(
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);

        return $this->json($gameProfile);
    }

    #[Route('/gameProfiles/{gameProfile}/settings', name: 'update_settings', requirements: ['gameProfile' => '\d+'], methods: ['PATCH'])]
    public function apiGameProfilesUpdateSettings(
        Request $req,
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        DenormalizerInterface $denormalizer,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);

        $denormalizer->denormalize($req->getPayload()->all(), KurogamesGameProfile::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $gameProfile,
        ]);

        $this->entityManager->flush();

        return $this->json($gameProfile);
    }

    /**
     * Import from the convene history URL written by the game in its log: the thirteen banner types are read one
     * after the other in the background (see ImportConveneRecordsHandler). The URL, whose record id is a
     * credential lasting about an hour, waits next to the operation in the cache of the tracker for as long as
     * the import runs: the queued messages only name the operation.
     */
    #[Route('/gameProfiles/{gameProfile}/pulls/import-url', name: 'pulls_import_url', requirements: ['gameProfile' => '\d+'], methods: ['POST'])]
    public function apiGameProfilePullsImportUrl(
        #[CurrentUser] User $user,
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        #[MapRequestPayload] ImportConveneUrlRequest $payload,
        PullOperationTracker $operationTracker,
        MessageBusInterface $bus,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $this->getGameService($gameProfile);

        if (\strlen($payload->url) > self::MAX_CONVENE_URL_LENGTH) {
            throw new UnprocessableEntityHttpException('This is not a convene history URL.');
        }

        try {
            $url = ConveneUrl::fromString($payload->url);
        } catch (\InvalidArgumentException $e) {
            // The message never quotes the URL
            throw new UnprocessableEntityHttpException($e->getMessage());
        }

        if ($url->playerId !== (string) $gameProfile->getGameUid()) {
            throw new UnprocessableEntityHttpException(\sprintf('This link belongs to another player (UID %s): open the Convene History in game with the account of this profile.', $url->playerId));
        }
        if (0 !== strcasecmp($url->serverId, (string) $gameProfile->getServerId())) {
            throw new UnprocessableEntityHttpException('This link belongs to another server than the one of this profile.');
        }

        $profileId = (int) $gameProfile->getId();
        // An import that stopped responding is closed here, and does not block this one
        if (null !== $operationTracker->getLiveOperationForProfile($profileId)) {
            throw new ConflictHttpException('A pull import is already in progress for this profile.');
        }

        $operation = $operationTracker->startSyncOperation($profileId, $user->getId(), PullOperationKind::POWERSHELL_IMPORT, WwConveneBanners::getNamesByKey());

        $operationId = (string) $operation['id'];

        try {
            $operationTracker->storeConveneUrl($operationId, trim($payload->url));
            // First link of the chain: each banner type queues the next one
            $bus->dispatch(new ImportConveneRecordsMessage($operationId, $profileId, WwConveneBanners::types()[0]));
        } catch (\Throwable) {
            // Nothing of the failure is kept: the exception may quote the message or the URL
            $operationTracker->failOperation($operationId, 'The import could not be queued.');
            $operationTracker->forgetConveneUrl($operationId);

            throw new KurogamesException(self::QUEUE_FAILED_MESSAGE, null, Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->json([
            'success' => true,
            'message' => 'Convene history import queued in background.',
            'operation' => $operation,
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * Backup file import (e.g. a wuwatracker export): the file is validated before anything is queued.
     */
    #[Route('/gameProfiles/{gameProfile}/pulls/import-backup', name: 'pulls_import_backup', requirements: ['gameProfile' => '\d+'], methods: ['POST'])]
    public function apiGameProfilePullsImportBackup(
        Request $req,
        #[CurrentUser] User $user,
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        PullBackupImporterManager $importerManager,
        PullOperationTracker $operationTracker,
        MessageBusInterface $bus,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $gameService = $this->getGameService($gameProfile);

        $importerKey = trim($req->request->getString('importer'));
        $importer = $importerManager->getByKey($importerKey);
        if (null === $importer || !$importerManager->supportsGameService($importer, $gameService)) {
            throw new BadRequestHttpException(\sprintf('Importer "%s" is not supported for %s.', $importerKey, $gameService->getGameName()));
        }

        $file = $req->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new BadRequestHttpException('Please upload a valid backup file.');
        }
        if ($file->getSize() > self::MAX_BACKUP_UPLOAD_BYTES) {
            throw new BadRequestHttpException('Backup file exceeds the maximum allowed size of 25 MB.');
        }
        $extension = '.'.strtolower($file->getClientOriginalExtension());
        if (!\in_array($extension, $importer->getAcceptedExtensions(), true)) {
            throw new BadRequestHttpException(\sprintf('Unsupported file extension "%s". Expected: %s.', $extension, implode(', ', $importer->getAcceptedExtensions())));
        }

        $profileId = (int) $gameProfile->getId();
        // An import that stopped responding is closed here, and does not block this one
        if (null !== $operationTracker->getLiveOperationForProfile($profileId)) {
            throw new ConflictHttpException('A pull import is already in progress for this profile.');
        }

        $tempDir = $this->projectDir.'/var/tmp/kurogames_pull_imports';
        if (!is_dir($tempDir) && !@mkdir($tempDir, 0775, true) && !is_dir($tempDir)) {
            throw new \RuntimeException('Failed to create the temporary upload directory.');
        }

        // Server-generated name only: the client file name is never used on disk
        $tempFilename = Uuid::v4()->toRfc4122().'.'.ltrim($importer->getAcceptedExtensions()[0] ?? '.dat', '.');
        $file->move($tempDir, $tempFilename);
        $filePath = $tempDir.'/'.$tempFilename;

        try {
            try {
                // The file is decoded once here: the progress is built from the same inspection
                $inspection = $importer->inspect($filePath);
            } catch (\InvalidArgumentException $e) {
                throw new BadRequestHttpException($e->getMessage());
            }
            if (null !== $inspection->gameUid && $inspection->gameUid !== $gameProfile->getGameUid()) {
                throw new BadRequestHttpException(\sprintf('This export belongs to another player (UID %s).', $inspection->gameUid));
            }

            $operation = $operationTracker->startBackupImport($profileId, $user->getId(), $importerKey, $importer->getLabel(), $inspection->getTotalCount(), PullBackupImportService::buildBannerProgress($inspection));
        } catch (\Throwable $e) {
            @unlink($filePath);

            throw $e;
        }

        try {
            $bus->dispatch(new ImportPullsBackupMessage(
                operationId: (string) $operation['id'],
                gameProfileId: $profileId,
                importerKey: $importerKey,
                filePath: $filePath,
            ));
        } catch (\Throwable) {
            @unlink($filePath);
            $operationTracker->failOperation((string) $operation['id'], 'The import could not be queued.');

            throw new KurogamesException(self::QUEUE_FAILED_MESSAGE, null, Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->json([
            'success' => true,
            'message' => 'Pull import queued in background.',
            'operation' => $operation,
        ], Response::HTTP_ACCEPTED);
    }

    #[Route('/gameProfiles/{gameProfile}/pulls/operations/{operationId}', name: 'pulls_operation_status', requirements: ['gameProfile' => '\d+'], methods: ['GET'])]
    public function apiGameProfilePullsOperationStatus(
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        string $operationId,
        PullOperationTracker $operationTracker,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);

        $operation = $operationTracker->getOperation($operationId);
        if (null === $operation || (int) ($operation['profile_id'] ?? 0) !== (int) $gameProfile->getId()) {
            throw new NotFoundHttpException('Pull operation not found.');
        }

        return $this->json(['operation' => $operation]);
    }

    /**
     * The four main banners are always listed; the other banner types only once they hold pulls.
     */
    #[Route('/gameProfiles/{gameProfile}/pulls/overview', name: 'pulls_overview', requirements: ['gameProfile' => '\d+'], methods: ['GET'])]
    public function apiGameProfilePullsOverview(
        Request $req,
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        KurogamesPullRepository $pullRepository,
        KurogamesPullStatsCalculator $statsCalculator,
        PullItemIconUrlBuilder $iconUrlBuilder,
        PullBackupImporterManager $importerManager,
        PullOperationTracker $operationTracker,
        MercureCookie $mercureCookie,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $gameService = $this->getGameService($gameProfile);

        // The one Mercure cookie of the site (see the CoreBundle Mercure README), with the user's topic of this provider,
        // which gets the updates of all their profiles (the page keeps those of this one). Without a cookie (it could
        // not be set) the page gets no topic and polls
        $mercureTopic = $operationTracker->getUserTopic((int) $account->getUser()?->getId());
        if (!\in_array($mercureTopic, $mercureCookie->set($req) ?? [], true)) {
            $mercureTopic = null;
        }

        $timezone = WwConveneBanners::findServerTimezone($gameService, $gameProfile);
        $usedTypes = $pullRepository->findUsedCardPoolTypes($gameProfile);

        $banners = [];
        $monthly = [];
        $totalPulls = 0;
        foreach (WwConveneBanners::getBannerGroups() as $bannerKey => $bannerGroup) {
            $cardPoolType = (int) $bannerKey;
            $isUsed = \in_array($cardPoolType, $usedTypes, true);
            if (!$isUsed && !\in_array($cardPoolType, WwConveneBanners::MAIN_TYPES, true)) {
                continue;
            }

            $computed = $statsCalculator->compute($isUsed ? $pullRepository->findBannerRows($gameProfile, $cardPoolType) : [], $bannerGroup, $timezone);

            $summary = $this->enrichSummaryIcons($iconUrlBuilder, $gameService, $computed['summary']);
            $banners[] = $summary;
            $totalPulls += $summary['total_pulls'];

            foreach ($computed['monthly'] as $month => $counts) {
                $monthly[$month] ??= ['month' => $month, 'total' => 0, 's_count' => 0, 'a_count' => 0];
                $monthly[$month]['total'] += $counts['total'];
                $monthly[$month]['s_count'] += $counts['s_count'];
                $monthly[$month]['a_count'] += $counts['a_count'];
            }
        }
        ksort($monthly);

        return $this->json([
            'profile' => $gameProfile,
            'rarity_config' => WwConveneBanners::getRarityConfig(),
            'total_pulls' => $totalPulls,
            'banners' => $banners,
            'monthly_timeline' => array_values($monthly),
            'available_backup_importers' => $importerManager->getMetadataForGameService($gameService),
            'mercure_topic' => $mercureTopic,
            // Stale-aware: an import that stopped responding must not keep the import buttons disabled
            'active_operation' => $operationTracker->getLiveOperationForProfile((int) $gameProfile->getId()),
        ]);
    }

    #[Route('/gameProfiles/{gameProfile}/pulls', name: 'pulls_list', requirements: ['gameProfile' => '\d+'], methods: ['GET'])]
    public function apiGameProfilePullsList(
        Request $req,
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        KurogamesPullRepository $pullRepository,
        KurogamesPullStatsCalculator $statsCalculator,
        PullItemIconUrlBuilder $iconUrlBuilder,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $gameService = $this->getGameService($gameProfile);

        $bannerGroups = WwConveneBanners::getBannerGroups();
        $bannerKey = $req->query->getString('banner', $req->query->getString('category')) ?: (string) array_key_first($bannerGroups);
        $bannerGroup = $bannerGroups[$bannerKey] ?? throw new BadRequestHttpException(\sprintf('Unknown banner "%s".', $bannerKey));

        // Non-negative integers only: 0 selects the filler rows (unknown pulls)
        $rarities = [];
        foreach (explode(',', $req->query->getString('rarities')) as $rarity) {
            $rarity = trim($rarity);
            if (ctype_digit($rarity)) {
                $rarities[] = (int) $rarity;
            }
        }
        $page = max(1, $req->query->getInt('page', 1));
        $limit = min(100, max(5, $req->query->getInt('limit', 15)));

        $computed = $statsCalculator->compute(
            $pullRepository->findBannerRows($gameProfile, (int) $bannerKey),
            $bannerGroup,
            WwConveneBanners::findServerTimezone($gameService, $gameProfile),
        );
        // An empty key is the entry of the pulls outside every known banner
        $pool = $req->query->has('pool') ? $req->query->getString('pool') : null;
        $result = $statsCalculator->filterAndPaginate($computed['items'], $rarities, $req->query->getString('search') ?: null, $page, $limit, $pool);

        return $this->json([
            'banner' => $this->enrichSummaryIcons($iconUrlBuilder, $gameService, $computed['summary']),
            'rarity_config' => WwConveneBanners::getRarityConfig(),
            'items' => $iconUrlBuilder->enrichPullRows($gameService, $result['items']),
            'total' => $result['total'],
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    /**
     * The shareable pulls card (PNG download): one banner, or every banner with pulls; see PullCardQuery.
     */
    #[Route('/gameProfiles/{gameProfile}/pulls/card', name: 'pulls_card', requirements: ['gameProfile' => '\d+'], methods: ['GET'])]
    public function apiGameProfilePullsCard(
        #[CurrentUser] User $user,
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        KurogamesPullCardBuilder $cardBuilder,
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
     * 5-star items a manual S of the banner can be, from the catalog; an item it does not know yet
     * is typed by hand (its type is implied by the banner).
     */
    #[Route('/gameProfiles/{gameProfile}/pulls/manual/suggestions', name: 'pulls_manual_suggestions', requirements: ['gameProfile' => '\d+'], methods: ['GET'])]
    public function apiGameProfilePullsManualSuggestions(
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        ManualPullService $manualPullService,
        PullItemIconUrlBuilder $iconUrlBuilder,
        #[MapQueryParameter] string $banner = '',
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $gameService = $this->getGameService($gameProfile);

        return $this->json([
            'items' => $iconUrlBuilder->enrichPullRows($gameService, $manualPullService->getSuggestions($banner)),
            'allow_free_text' => true,
            'item_types' => [],
        ]);
    }

    #[Route('/gameProfiles/{gameProfile}/pulls/manual', name: 'pulls_manual_create', requirements: ['gameProfile' => '\d+'], methods: ['POST'])]
    public function apiGameProfilePullsManualCreate(
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        #[MapRequestPayload] CreateManualPullRequest $payload,
        ManualPullService $manualPullService,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $this->getGameService($gameProfile);

        $pull = $manualPullService->createManualS($gameProfile, $payload);

        return $this->json(['success' => true, 'pull_id' => $pull->getId()], Response::HTTP_CREATED);
    }

    #[Route('/gameProfiles/{gameProfile}/pulls/{pull}/declared-pity', name: 'pulls_declared_pity', requirements: ['gameProfile' => '\d+', 'pull' => '\d+'], methods: ['PATCH'])]
    public function apiGameProfilePullsDeclaredPity(
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        #[MapEntity(message: 'Pull not found.')] KurogamesPull $pull,
        #[MapRequestPayload] DeclarePityRequest $payload,
        ManualPullService $manualPullService,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $this->getGameService($gameProfile);
        $this->assertPullOfProfile($gameProfile, $pull);

        $manualPullService->declarePity($gameProfile, $pull, $payload->pity);

        return $this->json(['success' => true]);
    }

    #[Route('/gameProfiles/{gameProfile}/pulls/{pull}', name: 'pulls_manual_delete', requirements: ['gameProfile' => '\d+', 'pull' => '\d+'], methods: ['DELETE'])]
    public function apiGameProfilePullsManualDelete(
        #[MapEntity(message: 'Kuro Games account not found.')] KurogamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] KurogamesGameProfile $gameProfile,
        #[MapEntity(message: 'Pull not found.')] KurogamesPull $pull,
        ManualPullService $manualPullService,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);
        $this->getGameService($gameProfile);
        $this->assertPullOfProfile($gameProfile, $pull);

        $manualPullService->deleteManual($gameProfile, $pull);

        return $this->json(['success' => true]);
    }

    /**
     * Icons of the S pulls of a banner summary (recent_s_pulls and oldest_s) and of the featured items of its
     * phases (pools[].featured).
     *
     * @param array<string, mixed> $summary
     *
     * @return array<string, mixed>
     */
    private function enrichSummaryIcons(PullItemIconUrlBuilder $iconUrlBuilder, GameInterface $gameService, array $summary): array
    {
        $summary['recent_s_pulls'] = $iconUrlBuilder->enrichPullRows($gameService, $summary['recent_s_pulls']);
        if (isset($summary['oldest_s'])) {
            $summary['oldest_s'] = $iconUrlBuilder->enrichPullRows($gameService, [$summary['oldest_s']])[0];
        }
        foreach ($summary['pools'] ?? [] as $index => $pool) {
            if (!empty($pool['featured'])) {
                $summary['pools'][$index]['featured'] = $iconUrlBuilder->enrichPullRows($gameService, $pool['featured']);
            }
        }

        return $summary;
    }

    /**
     * Game service of the profile: every Kuro Games game of the bundle has the convene tracker.
     */
    private function getGameService(KurogamesGameProfile $gameProfile): GameInterface
    {
        $gameBiz = (string) $gameProfile->getGameBiz();
        $gameService = $this->locatorByGameBiz->has($gameBiz) ? $this->locatorByGameBiz->get($gameBiz) : null;
        if (!$gameService instanceof GameInterface) {
            throw new BadRequestHttpException('This game profile does not support pull tracking.');
        }

        return $gameService;
    }

    private function assertPullOfProfile(KurogamesGameProfile $gameProfile, KurogamesPull $pull): void
    {
        if ($pull->getGameProfile() !== $gameProfile) {
            throw new NotFoundHttpException('Pull not found.');
        }
    }

    private function assertProfileOfAccount(KurogamesAccount $account, KurogamesGameProfile $gameProfile): void
    {
        if ($gameProfile->getAccount() !== $account) {
            throw new BadRequestHttpException('Game profile does not belong to this account.');
        }
    }
}
