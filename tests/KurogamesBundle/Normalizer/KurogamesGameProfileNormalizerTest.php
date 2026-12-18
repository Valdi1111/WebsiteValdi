<?php

namespace App\Tests\KurogamesBundle\Normalizer;

use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\KurogamesBundle;
use App\KurogamesBundle\Normalizer\KurogamesAccountNormalizer;
use App\KurogamesBundle\Normalizer\KurogamesGameProfileNormalizer;
use App\KurogamesBundle\Service\WutheringWavesService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class KurogamesGameProfileNormalizerTest extends TestCase
{
    /**
     * Object normalizer double recording the context it receives.
     */
    private function createObjectNormalizer(array &$contexts): NormalizerInterface&DenormalizerInterface
    {
        return new class($contexts) implements NormalizerInterface, DenormalizerInterface {
            public function __construct(private array &$contexts)
            {
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                $this->contexts[] = $context;

                return ['id' => 1, 'game_id' => WutheringWavesService::GAME_ID];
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
    }

    private function createNormalizer(array &$contexts): KurogamesGameProfileNormalizer
    {
        $game = new WutheringWavesService(new NullLogger());

        return new KurogamesGameProfileNormalizer(
            $this->createObjectNormalizer($contexts),
            new ServiceLocator([(string) WutheringWavesService::GAME_ID => static fn () => $game]),
            KurogamesBundle::DEFAULT_TIMEZONES,
        );
    }

    public function testPullTrackerWithoutServerSideSync(): void
    {
        $contexts = [];
        $profile = (new KurogamesGameProfile())->setGameId(WutheringWavesService::GAME_ID)->setRegion('Europe')->updateParsedTimezone();

        $result = $this->createNormalizer($contexts)->normalize($profile);

        $this->assertTrue($result['supports_pulls']);
        $this->assertTrue($result['supports_manual_pulls']);
        $this->assertFalse($result['supports_pull_sync']);
        // The timezone key of the profile (its region) is resolved to the real timezone of the server
        $this->assertSame('Etc/GMT-1', $result['timezone']);
    }

    public function testSettingsOfMissingCapabilitiesAreNotWritable(): void
    {
        $contexts = [];
        $profile = (new KurogamesGameProfile())->setGameId(WutheringWavesService::GAME_ID);

        $this->createNormalizer($contexts)->denormalize(['active' => false, 'nickname' => 'Hacked', 'server_id' => 'x'], KurogamesGameProfile::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $profile,
        ]);

        $writable = $contexts[0][AbstractNormalizer::ATTRIBUTES];
        $this->assertContains('active', $writable);
        $this->assertContains('notificationPlatforms', $writable);
        $this->assertNotContains('nickname', $writable);
        $this->assertNotContains('serverId', $writable);
        $this->assertNotContains('gameUid', $writable);
    }

    public function testAccountNeverExposesItsCredentials(): void
    {
        foreach (['user', 'accountUid', 'autoToken', 'accessToken', 'deviceNum'] as $property) {
            $this->assertNotEmpty(
                (new \ReflectionProperty(KurogamesAccount::class, $property))->getAttributes(Ignore::class),
                sprintf('KurogamesAccount::$%s must be #[Ignore]d', $property),
            );
        }

        $objectNormalizer = $this->createStub(NormalizerInterface::class);
        $objectNormalizer->method('normalize')->willReturn(['id' => 1, 'email' => 'player@example.com', 'token_refresh_failed' => false]);
        $normalizer = new KurogamesAccountNormalizer($objectNormalizer);

        $account = (new KurogamesAccount())->setAutoToken('AUTO-TOKEN')->setAccessToken('ACCESS-TOKEN');
        $this->assertTrue($normalizer->supportsNormalization($account));
        $this->assertSame(['id' => 1, 'email' => 'player@example.com', 'token_refresh_failed' => false, 'has_token' => true, 'can_redeem_codes' => true], $normalizer->normalize($account));
    }
}
