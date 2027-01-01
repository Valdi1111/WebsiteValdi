<?php

namespace App\GryphlineBundle\Service;

use App\GamesBundle\Model\GameNotes\GameNotesDailies;
use App\GamesBundle\Model\GameNotes\GameNotesProgressMetric;
use App\GamesBundle\Model\GameNotes\GameNotesWeeklies;
use App\GryphlineBundle\Entity\GryphlineAccount;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportUnavailableException;
use App\GryphlineBundle\Model\Code\GiftCodeAnswer;
use App\GryphlineBundle\Model\Game\CheckInTrait;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Model\Game\HasCheckInInterface;
use App\GamesBundle\Model\Game\HasCheckInStatusInterface;
use App\GamesBundle\Model\Game\HasDailiesInterface;
use App\GamesBundle\Model\Game\HasManualPullsInterface;
use App\GamesBundle\Model\Game\HasNotesInterface;
use App\GamesBundle\Model\Game\HasStaminaInterface;
use App\GamesBundle\Model\Game\HasWeekliesInterface;
use App\GryphlineBundle\Model\Game\GryphlinePullTrait;
use App\GryphlineBundle\Model\Game\HasAutoPullImportInterface;
use App\GryphlineBundle\Model\Game\HasCodeRedemptionInterface;
use App\GryphlineBundle\Model\Game\NotesTrait;
use App\GryphlineBundle\Model\Notes\ArknightsEndfieldNotes;
use App\GamesBundle\Model\GameNotes\GameNotesStamina;
use App\GamesBundle\Model\Game\RuntimeAccountDataInterface;
use App\GryphlineBundle\Model\RuntimeAccountData;
use App\GryphlineBundle\Model\SkportSessionCredentials;
use App\GryphlineBundle\Service\Catalog\AkeCatalog;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @implements HasNotesInterface<ArknightsEndfieldNotes>
 */
#[AutoconfigureTag(name: 'gryphline.game.biz', attributes: ['key' => self::GAME_BIZ])]
#[AutoconfigureTag(name: 'gryphline.game.id', attributes: ['key' => self::GAME_ID])]
class ArknightsEndfieldService implements GameInterface, HasCheckInInterface, HasCheckInStatusInterface, HasNotesInterface, HasStaminaInterface, HasDailiesInterface, HasWeekliesInterface, HasCodeRedemptionInterface, HasAutoPullImportInterface, HasManualPullsInterface
{
    use CheckInTrait;
    use NotesTrait;
    use GryphlinePullTrait;

    public const int GAME_ID = 3;
    public const string GAME_BIZ = 'endfield';
    public const string GAME_NAME = 'Arknights: Endfield';
    public const string GAME_ICON = 'https://static.skport.com/asset/game/endfield_d7c90672bc2f53dd8f3eb9fea06b3cfd.png';

    /** Call of the redemption page of the game (ef-webview.gryphline.com/page/giftcode) */
    private const string REDEEM_CODE_URL = 'https://game-hub.gryphline.com/giftcode/api/redeem';

    /**
     * Timezone of the servers by getParsedTimezone() of the profile. Not gryphline.timezones, which are the hours of
     * the player for the reminders: the players of Europe are on the American server.
     */
    private const array SERVER_TIMEZONES = [
        'US_EU' => '-05:00',
        'SEA' => '+08:00',
    ];

    public function __construct(
        #[Target('gryphline.skport.client')]
        private readonly HttpClientInterface $skportClient,
        private readonly HttpClientInterface $httpClient,
        private readonly SkportSignerService $signerService,
        private readonly SkportAuthService $authService,
        private readonly SkportUtilsService $skportUtils,
        private readonly DenormalizerInterface $denormalizer,
        private readonly ObjectMapperInterface $objectMapper,
        #[Target('gryphline.ake')]
        private readonly LoggerInterface $logger,
        /** Banner data of the pull records (rerun weapon banners); optional so tests can leave it out */
        private readonly ?AkeCatalog $catalog = null,
    ) {
    }

    public function getCatalog(): ?AkeCatalog
    {
        return $this->catalog;
    }

    public static function getGameId(): int
    {
        return self::GAME_ID;
    }

    public static function getGameBiz(): string
    {
        return self::GAME_BIZ;
    }

    public function getGameName(): string
    {
        return self::GAME_NAME;
    }

    public function getIcon(): ?string
    {
        return self::GAME_ICON;
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    public function getSkportUtils(): SkportUtilsService
    {
        return $this->skportUtils;
    }

    public function getSkportClient(): HttpClientInterface
    {
        return $this->skportClient;
    }

    public function getSignerService(): SkportSignerService
    {
        return $this->signerService;
    }

    public function getAuthService(): SkportAuthService
    {
        return $this->authService;
    }

    public function getDenormalizer(): DenormalizerInterface
    {
        return $this->denormalizer;
    }

    public function getUrlNotes(): string
    {
        return '/api/v1/game/endfield/card/detail';
    }

    public function getNotesClass(): string
    {
        return ArknightsEndfieldNotes::class;
    }

    /**
     * One stamina point every 7 min 12 s (checked in game, and against the full time of real notes).
     */
    public function getRegenRate(): int
    {
        return 432;
    }

    public function getMaxStamina(): int
    {
        return 360;
    }

    public function getStaminaData(RuntimeAccountDataInterface $account): GameNotesStamina
    {
        /** @var ArknightsEndfieldNotes $notes */
        $notes = $this->getNotes($account);

        return new GameNotesStamina()
            ->setCurrentStamina($notes->getCurStamina())
            ->setMaxStamina($notes->getMaxStamina() ?? $this->getMaxStamina())
            ->setStaminaRecoverTime($notes->getStaminaRecoveryTime())
            ->setFullAt($notes->getStaminaFullAt());
    }

    public function getDailiesData(RuntimeAccountDataInterface $account): GameNotesDailies
    {
        /** @var ArknightsEndfieldNotes $notes */
        $notes = $this->getNotes($account);

        return new GameNotesDailies()
            ->addDaily(
                new GameNotesProgressMetric()
                    ->setName('Daily Activation')
                    ->setCurrentValue($notes->getDailyActivation())
                    ->setMaxValue($notes->getMaxDailyActivation() ?? 100)
            );
    }

    public function getWeekliesData(RuntimeAccountDataInterface $account): GameNotesWeeklies
    {
        /** @var ArknightsEndfieldNotes $notes */
        $notes = $this->getNotes($account);
        $timezone = self::SERVER_TIMEZONES[$account->getGameProfile()->getParsedTimezone()] ?? null;

        return new GameNotesWeeklies()
            ->setResetsAt($timezone !== null ? $notes->weeklyResetAfterFetch(new \DateTimeZone($timezone)) : null)
            ->addWeekly(
                new GameNotesProgressMetric()
                    ->setName('Weekly Mission')
                    ->setCurrentValue($notes->getWeeklyScore())
                    ->setMaxValue($notes->getWeeklyTotal() ?? 10)
            );
    }

    public function ensureCredentials(RuntimeAccountDataInterface $account, bool $force = false): SkportSessionCredentials
    {
        if (!$account instanceof RuntimeAccountData) {
            throw new \InvalidArgumentException(sprintf('Expected %s, got %s', RuntimeAccountData::class, get_debug_type($account)));
        }

        $creds = $account->getCredentials();
        if ($force || $creds === null || $creds->isExpired()) {
            $creds = $this->authService->getOrRefreshCredentials($account->getAccount(), force: $force);
            $account->setCredentials($creds);
        }

        return $creds;
    }

    public function getHttpClient(): HttpClientInterface
    {
        return $this->httpClient;
    }

    public function getObjectMapper(): ObjectMapperInterface
    {
        return $this->objectMapper;
    }

    public function getRedeemCodesPath(): string
    {
        return '/codes/endfield';
    }

    public function getRedeemCodeInstructions(): string
    {
        return 'Redeem in game: Settings → Platform & Account → Exchange Code.';
    }

    public function redeemCode(GryphlineGameProfile $profile, string $u8Token, string $code): GiftCodeAnswer
    {
        try {
            $body = $this->httpClient->request(Request::METHOD_POST, self::REDEEM_CODE_URL, [
                'json' => [
                    'channelId' => '6',
                    'code' => $code,
                    'confirm' => false,
                    'platform' => 'Windows',
                    'serverId' => (string) $profile->getServerId(),
                    'token' => $u8Token,
                ],
                'timeout' => 10,
            ])->toArray();
        } catch (HttpClientExceptionInterface) {
            throw new SkportUnavailableException();
        }
        if (!is_int($body['code'] ?? null)) {
            throw new SkportUnavailableException();
        }

        return new GiftCodeAnswer($body['code'], is_string($body['msg'] ?? null) ? $body['msg'] : '');
    }
}
