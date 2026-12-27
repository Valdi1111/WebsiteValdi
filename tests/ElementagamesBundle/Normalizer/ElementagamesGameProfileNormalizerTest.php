<?php

namespace App\Tests\ElementagamesBundle\Normalizer;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Normalizer\ElementagamesGameProfileNormalizer;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Profile normalizer around an object normalizer double that records its context (the serializer of the container is
 * covered by ElementagamesSerializationTest).
 */
class ElementagamesGameProfileNormalizerTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $contexts contexts the object normalizer receives
     */
    private function createNormalizer(array &$contexts): ElementagamesGameProfileNormalizer
    {
        $objectNormalizer = new class($contexts) implements NormalizerInterface, DenormalizerInterface {
            /**
             * @param list<array<string, mixed>> $contexts
             */
            public function __construct(private array &$contexts)
            {
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                $this->contexts[] = $context;

                return ['id' => 1, 'game_id' => SilverPalaceService::GAME_ID];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return true;
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                $this->contexts[] = $context;

                return $context[AbstractNormalizer::OBJECT_TO_POPULATE] ?? null;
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
        $game = new SilverPalaceService(new NullLogger());

        return new ElementagamesGameProfileNormalizer(
            $objectNormalizer,
            new ServiceLocator([(string) SilverPalaceService::GAME_ID => static fn (): SilverPalaceService => $game]),
        );
    }

    public function testProfilesRedeemCodesAndHaveAnImportOnlyPullTracker(): void
    {
        $contexts = [];
        $result = $this->createNormalizer($contexts)->normalize(
            (new ElementagamesGameProfile())->setGameId(SilverPalaceService::GAME_ID)->setParsedTimezone('Etc/GMT-1')
        );

        self::assertIsArray($result);
        self::assertTrue($result['supports_code_redeem']);
        self::assertTrue($result['supports_pulls']);
        self::assertFalse($result['supports_manual_pulls'], 'No missing pulls feature');
        self::assertFalse($result['supports_pull_sync'], 'File imports only');
        self::assertSame('Etc/GMT-1', $result['timezone']);
    }

    public function testActiveAndTheReminderAreWritable(): void
    {
        $contexts = [];
        $profile = (new ElementagamesGameProfile())->setGameId(SilverPalaceService::GAME_ID);

        $this->createNormalizer($contexts)->denormalize(['active' => false, 'notificationPlatforms' => ['discord']], ElementagamesGameProfile::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $profile,
        ]);

        self::assertSame(['active', 'notificationPlatforms', 'pullsReminder', 'pullsReminderDays'], $contexts[0][AbstractNormalizer::ATTRIBUTES]);
    }

    public function testOnlyElementaProfilesAreSupported(): void
    {
        $contexts = [];
        $normalizer = $this->createNormalizer($contexts);

        self::assertTrue($normalizer->supportsNormalization(new ElementagamesGameProfile()));
        self::assertFalse($normalizer->supportsNormalization(new HoyoverseGameProfile()));
        self::assertTrue($normalizer->supportsDenormalization([], ElementagamesGameProfile::class));
        self::assertFalse($normalizer->supportsDenormalization([], HoyoverseGameProfile::class));
    }
}
