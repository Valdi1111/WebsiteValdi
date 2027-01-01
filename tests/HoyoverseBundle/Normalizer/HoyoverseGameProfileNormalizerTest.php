<?php

namespace App\Tests\HoyoverseBundle\Normalizer;

use App\GamesBundle\Model\Game\RarityConfig;
use App\GamesBundle\Model\Game\RarityTierConfig;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Normalizer\HoyoverseGameProfileNormalizer;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\HoyoverseBundle\Service\HoyolabUtilsService;
use App\HoyoverseBundle\Service\HonkaiImpact3rdService;
use App\HoyoverseBundle\Service\HonkaiStarRailService;
use App\HoyoverseBundle\Service\ZenlessZoneZeroService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Capability flags consumed by the shared games SPA (PullsPage, GameProfileCard).
 */
class HoyoverseGameProfileNormalizerTest extends TestCase
{
    private function createDummyObjectNormalizer(int $gameId): NormalizerInterface&DenormalizerInterface
    {
        return new class($gameId) implements NormalizerInterface, DenormalizerInterface {
            public ?array $normalizeContext = null;

            public function __construct(private readonly int $gameId)
            {
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                $this->normalizeContext = $context;
                return ['id' => 1, 'game_id' => $this->gameId];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return true;
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                return $data;
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return true;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }
        };
    }

    private function normalizeFor(int $gameId, object $gameService): array
    {
        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($gameService);

        $normalizer = new HoyoverseGameProfileNormalizer($this->createDummyObjectNormalizer($gameId), $locator);
        $result = $normalizer->normalize((new HoyoverseGameProfile())->setGameId($gameId));
        $this->assertIsArray($result);

        return $result;
    }

    public function testStokenGameSupportsAutomaticPullSync(): void
    {
        $gameService = $this->createStub(GenshinImpactService::class);
        $gameService->method('getRarityConfig')->willReturn(new RarityConfig(
            new RarityTierConfig(5, '5★', '5★'),
            new RarityTierConfig(4, '4★', '4★'),
            new RarityTierConfig(3, '3★', '3★'),
            'Wishes',
            'Wish',
            false,
        ));

        $result = $this->normalizeFor(GenshinImpactService::GAME_ID, $gameService);

        $this->assertTrue($result['supports_pulls']);
        $this->assertTrue($result['supports_manual_pulls']);
        $this->assertTrue($result['supports_pull_sync']);
        $this->assertTrue($result['supports_powershell_pulls']);
        $this->assertSame('Wishes', $result['pull_label']);
        $this->assertArrayNotHasKey('supports_stoken_pulls', $result);
    }

    public function testPowershellOnlyGameHasNoAutomaticPullSync(): void
    {
        $result = $this->normalizeFor(HonkaiStarRailService::GAME_ID, $this->createStub(HonkaiStarRailService::class));

        $this->assertFalse($result['supports_pull_sync']);
        $this->assertTrue($result['supports_powershell_pulls']);
        $this->assertTrue($result['supports_manual_pulls']);
    }

    public function testEndgameSettingsAreExposedOnlyForGamesWithEndgames(): void
    {
        foreach ([
            [ZenlessZoneZeroService::GAME_ID, $this->createStub(ZenlessZoneZeroService::class), true],
            [GenshinImpactService::GAME_ID, $this->createStub(GenshinImpactService::class), true],
            [HonkaiStarRailService::GAME_ID, $this->createStub(HonkaiStarRailService::class), true],
        ] as [$gameId, $gameService, $supported]) {
            $locator = $this->createStub(ServiceCollectionInterface::class);
            $locator->method('has')->willReturn(true);
            $locator->method('get')->willReturn($gameService);
            $objectNormalizer = $this->createDummyObjectNormalizer($gameId);

            (new HoyoverseGameProfileNormalizer($objectNormalizer, $locator))->normalize((new HoyoverseGameProfile())->setGameId($gameId));

            $ignored = $objectNormalizer->normalizeContext[AbstractNormalizer::IGNORED_ATTRIBUTES] ?? [];
            foreach (['endgamesCheck', 'endgamesSettings'] as $field) {
                $this->assertSame(!$supported, in_array($field, $ignored, true), sprintf('%s for game %d', $field, $gameId));
            }
        }
    }

    public function testGameWithoutPullTrackerHasNoManualPulls(): void
    {
        $result = $this->normalizeFor(HonkaiImpact3rdService::GAME_ID, $this->createStub(HonkaiImpact3rdService::class));

        $this->assertFalse($result['supports_pulls']);
        $this->assertFalse($result['supports_manual_pulls']);
    }

    private function createCookieUtils(): HoyolabCookieUtilsService
    {
        $metadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new HoyolabCookieUtilsService(
            new MockHttpClient(),
            new NullLogger(),
            new Serializer([new ObjectNormalizer($metadataFactory, new MetadataAwareNameConverter($metadataFactory))]),
            $this->createStub(HoyolabUtilsService::class),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeWithCookie(int $gameId, object $gameService, ?string $cookie, ?HoyolabCookieUtilsService $cookieUtils): array
    {
        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($gameService);
        $profile = (new HoyoverseGameProfile())->setGameId($gameId);
        if ($cookie !== null) {
            $profile->setAccount((new HoyoverseAccount())->setCookie($cookie));
        }

        return (new HoyoverseGameProfileNormalizer($this->createDummyObjectNormalizer($gameId), $locator, cookieUtils: $cookieUtils))->normalize($profile);
    }

    public function testCodesNeedAGameWithWebRedemptionAndTheTokensOfTheRedemption(): void
    {
        $flag = fn (int $gameId, object $gameService, ?string $cookie): bool
            => $this->normalizeWithCookie($gameId, $gameService, $cookie, $this->createCookieUtils())['supports_code_redeem'];
        $genshin = new GenshinImpactService(new NullLogger());
        $hoyolab = 'ltoken_v2=v2_test; ltuid_v2=100000001; ltmid_v2=mid_test';
        $redemption = $hoyolab.'; cookie_token_v2=v2_cookie; account_mid_v2=mid_test; account_id_v2=100000001';

        $this->assertTrue($flag(GenshinImpactService::GAME_ID, $genshin, $redemption));
        $this->assertFalse($flag(GenshinImpactService::GAME_ID, $genshin, $hoyolab), 'Only the tokens of HoYoLAB');
        $this->assertFalse($flag(GenshinImpactService::GAME_ID, $genshin, null), 'No account');
        $this->assertFalse($flag(HonkaiImpact3rdService::GAME_ID, new HonkaiImpact3rdService(new NullLogger()), $redemption), 'Codes only in the game');
    }

    /**
     * The setting of the codes is a redemption for these games and a notification for the others.
     */
    public function testOnlySomeGamesHaveAWebRedemption(): void
    {
        $flag = fn (int $gameId, object $gameService): bool => $this->normalizeWithCookie($gameId, $gameService, null, $this->createCookieUtils())['has_web_redemption'];

        $this->assertTrue($flag(GenshinImpactService::GAME_ID, new GenshinImpactService(new NullLogger())));
        $this->assertFalse($flag(HonkaiImpact3rdService::GAME_ID, new HonkaiImpact3rdService(new NullLogger())));
    }

    public function testSRankHistoryImportNeedsTheGameAndAUsableHoyolabCookie(): void
    {
        $cookieUtils = $this->createCookieUtils();
        $flag = fn (int $gameId, object $gameService, ?string $cookie, ?HoyolabCookieUtilsService $cookieUtils): bool
            => $this->normalizeWithCookie($gameId, $gameService, $cookie, $cookieUtils)['supports_s_rank_history_import'];
        $zzz = new ZenlessZoneZeroService(new NullLogger());
        $valid = 'ltoken_v2=v2_test; ltuid_v2=100000001; ltmid_v2=mid_test';

        $this->assertTrue($flag(ZenlessZoneZeroService::GAME_ID, $zzz, $valid, $cookieUtils));
        $this->assertFalse($flag(ZenlessZoneZeroService::GAME_ID, $zzz, 'ltoken_v2=v2_test', $cookieUtils), 'Incomplete cookie');
        $this->assertFalse($flag(ZenlessZoneZeroService::GAME_ID, $zzz, null, $cookieUtils), 'No account');
        $this->assertFalse($flag(GenshinImpactService::GAME_ID, new GenshinImpactService(new NullLogger()), $valid, $cookieUtils), 'No official S-rank history');
        $this->assertFalse($flag(ZenlessZoneZeroService::GAME_ID, $zzz, $valid, null), 'Without the cookie service');
    }
}
