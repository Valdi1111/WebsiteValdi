<?php

namespace App\Tests\GamesBundle\Doctrine;

use App\Migrations\Version20270101224430;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The cache keys of the codes, written by the real adapter, become rows with the answer found in the logs.
 */
class RedeemedCodesMigrationTest extends TestCase
{
    private const string SEED = '_/var/www/example.App_KernelProdContainer';

    /** Folders of the pools with this seed: the names that CachePoolPass gives them */
    private const string HOYOVERSE_FOLDER = 'hoyoverse.redemption_history.cache';
    private const string KUROGAMES_FOLDER = 'kurogames.code_notifications.cache';

    private string $folder;

    /** @var list<string> */
    private array $warnings = [];

    private string $timezone;

    protected function setUp(): void
    {
        // The one of the server: the dates are saved in it, and the lines of the logs have their offset
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Rome');
        $this->folder = sys_get_temp_dir() . '/' . uniqid('codes-migration-', true);
        new Filesystem()->mkdir([$this->folder . '/pools', $this->folder . '/log']);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        new Filesystem()->chmod($this->folder, 0700, recursive: true);
        new Filesystem()->remove($this->folder);
    }

    private function save(string $pool, string $key, string $time): void
    {
        $namespace = substr(str_replace('/', '-', base64_encode(hash('xxh128', $pool . self::SEED . '.' . FilesystemAdapter::class, true))), 0, 10);
        $adapter = new FilesystemAdapter($namespace, 0, $this->folder . '/pools');
        $before = glob($this->folder . '/pools/*/?/?/*') ?: [];
        $adapter->save($adapter->getItem($key)->set(true));
        foreach (array_diff(glob($this->folder . '/pools/*/?/?/*') ?: [], $before) as $file) {
            // What the adapter wrote for an entry without expiry, saved at that time
            $this->assertEqualsWithDelta(time() + 31556952, filemtime($file), 2);
            touch($file, strtotime($time) + 31556952);
        }
    }

    private function log(string $file, string ...$lines): void
    {
        file_put_contents($this->folder . '/log/' . $file, implode("\n", $lines) . "\n");
    }

    /**
     * @return array<string, list<array<int, mixed>>> parameters of the inserts by table
     */
    private function migrate(?string $poolsFolder = null): array
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => 1, 'game_id' => 2, 'game_uid' => '700000001'],
            ['id' => 2, 'game_id' => 1, 'game_uid' => '200000001'],
            ['id' => 5, 'game_id' => 2, 'game_uid' => '700000005'],
        ]);
        $logger = new class($this->warnings) extends AbstractLogger {
            public function __construct(private array &$warnings)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, 'genshin')
            ? new MockResponse('{"active": [], "inactive": [{"code": "OLD", "variants": ["TWIN"], "rewards": ["Primogem ×60"]}]}')
            : new MockResponse('', ['http_code' => 503]), 'https://api.ennead.cc');

        $migration = new Version20270101224430($connection, $logger, $poolsFolder ?? $this->folder . '/pools', self::SEED, $this->folder . '/log', $client);
        $migration->up(new Schema());

        $rows = [];
        foreach ($migration->getSql() as $query) {
            $this->assertSame(1, preg_match('/^INSERT IGNORE INTO (\w+) /', $query->getStatement(), $matches));
            $rows[$matches[1]][] = $query->getParameters();
        }

        return $rows;
    }

    public function testTheFoldersAreTheOnesOfProduction(): void
    {
        // Seen on the server on 2026-12-31
        foreach (['hoyoverse.redemption_history.cache' => 'GnxmRhK6Og', 'kurogames.code_notifications.cache' => 'LfBK4VVaxN'] as $pool => $folder) {
            $seed = '_/var/www/valdi.ovh.App_KernelProdContainer';
            $this->assertSame($folder, substr(str_replace('/', '-', base64_encode(hash('xxh128', $pool . $seed . '.' . FilesystemAdapter::class, true))), 0, 10));
        }
    }

    public function testTheAnswerComesFromTheLogs(): void
    {
        $this->save(self::HOYOVERSE_FOLDER, 'redeemed_1_OLD', '2026-10-01 12:00:00');
        $this->save(self::HOYOVERSE_FOLDER, 'redeemed_1_USED', '2026-09-13 02:00:30');
        $this->save(self::HOYOVERSE_FOLDER, 'redeemed_1_WAIT', '2026-09-20 10:00:00');
        $this->save(self::HOYOVERSE_FOLDER, 'redeemed_1_LOST', '2026-09-21 10:00:00');
        $this->save(self::HOYOVERSE_FOLDER, 'redeemed_5_OLD', '2026-11-22 21:45:10');
        $this->save(self::HOYOVERSE_FOLDER, 'redeemed_5_FAR', '2026-12-04 10:00:00');
        $this->save(self::HOYOVERSE_FOLDER, 'redeemed_9_GONE', '2026-12-04 10:00:00');
        $this->save(self::HOYOVERSE_FOLDER, 'failures_1_OTHER', '2026-12-04 10:00:00');
        $this->log('hoyoverse-genshin-impact.log',
            '[2026-09-13T02:00:30.100000+02:00] hoyoverse_gi.ERROR: Redeem code returned non-zero retcode {"retcode":-2017,"message":"in use"} []',
            '[2026-09-20T10:00:00.100000+02:00] hoyoverse_gi.ERROR: API returned non-zero retcode {"url":"https://example.com/webExchangeCdkeyRisk","uid":"700000001","retcode":-2016} []',
            '[2026-10-01T12:00:00.100000+02:00] hoyoverse.gi.INFO: (700000001) Some One redeemed code: OLD [] []',
            // Same second, another player
            '[2026-11-22T21:45:10.100000+01:00] hoyoverse.gi.ERROR: API returned non-zero retcode {"url":"https://example.com/webExchangeCdkeyRisk","uid":"700000001","retcode":-2003} []',
            '[2026-11-22T21:45:10.200000+01:00] hoyoverse.gi.ERROR: API returned non-zero retcode {"url":"https://example.com/webExchangeCdkeyRisk","uid":"700000005","retcode":-2018} []',
        );
        $this->log('hoyoverse.log', '[2026-12-04T10:00:00.100000+01:00] hoyoverse.INFO: (700000005) Other skipped code FAR: Not in your region (-2008) [] []');

        $rows = $this->migrate()['hoyoverse_redeemed_code'];

        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[5]] <=> [$b[0], $b[5]]);
        $this->assertSame([
            [1, 'USED', 'already_used', -2017, '[]', '2026-09-13 02:00:30'],
            [1, 'LOST', 'uncertain', null, '[]', '2026-09-21 10:00:00'],
            [1, 'OLD', 'redeemed', 0, '["Primogem \u00d760"]', '2026-10-01 12:00:00'],
            [5, 'OLD', 'already_used', -2018, '["Primogem \u00d760"]', '2026-11-22 21:45:10'],
            [5, 'FAR', 'refused', -2008, '[]', '2026-12-04 10:00:00'],
        ], $rows);
        $this->assertSame([], $this->warnings);
    }

    public function testTheCodesThatWereNotifiedAreNotAnnouncedAgain(): void
    {
        $this->save(self::HOYOVERSE_FOLDER, 'manual_redeemed_1_WITH SPACE', '2026-09-13 02:00:00');
        $this->save(self::HOYOVERSE_FOLDER, 'manual_notified_2_NEW', '2027-01-01 10:00:00');
        $this->save(self::HOYOVERSE_FOLDER, 'manual_notified_1_TOKENS', '2026-12-01 10:00:00');
        $this->save(self::KUROGAMES_FOLDER, 'manual_notified_2_GIFT', '2026-12-19 10:00:00');
        $this->save(self::KUROGAMES_FOLDER, 'manual_notified_1_GIFT', '2026-12-20 10:00:00');
        $this->save(self::KUROGAMES_FOLDER, 'token_failure_notified_1', '2026-12-19 10:00:00');

        $rows = $this->migrate();

        $codes = $rows['games_code'];
        usort($codes, static fn (array $a, array $b): int => $a[3] <=> $b[3]);
        $this->assertSame([
            ['hi3', 'WITH SPACE', '[]', '2026-09-13 02:00:00', '2026-09-13 02:00:00'],
            ['gi', 'TOKENS', '[]', '2026-12-01 10:00:00', null],
            ['ww', 'GIFT', '[]', '2026-12-19 10:00:00', '2026-12-19 10:00:00'],
            ['hi3', 'NEW', '[]', '2027-01-01 10:00:00', '2027-01-01 10:00:00'],
        ], $codes);
        $this->assertSame([[1, 'TOKENS', 'not_yet', null, '[]', '2026-12-01 10:00:00']], $rows['hoyoverse_redeemed_code']);
    }

    public function testANewInstallationHasNothingToCopy(): void
    {
        $this->assertSame([], $this->migrate($this->folder . '/missing'));
        $this->assertSame([], $this->warnings);
    }

    public function testAFileThatCannotBeReadIsReported(): void
    {
        $this->save(self::HOYOVERSE_FOLDER, 'redeemed_1_OLD', '2026-10-01 12:00:00');
        foreach (glob($this->folder . '/pools/*/?/?/*') ?: [] as $file) {
            chmod($file, 0);
            if (is_readable($file)) {
                $this->markTestSkipped('root reads every file.');
            }
        }

        $this->assertSame([], $this->migrate());
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('1 cache file(s) cannot be read', $this->warnings[0]);
    }
}
