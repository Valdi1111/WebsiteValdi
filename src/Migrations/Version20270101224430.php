<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Until now the codes that the site had processed were the keys of two cache pools, in var/share. This migration copies them
 * to the database while the workers are stopped (website-deploy.sh), so that no code is sent or announced again. Without
 * those pools, as in a new installation, it does nothing.
 *
 * - A file of a pool has the key on its second line. Its modification time is the one when it was saved, plus a year.
 * - The keys do not say what HoYoverse answered. The logs do: a success, and since v1.19.3 a refusal, has a line with the code.
 *   The older refusals have a line without it, written in the same second as the key.
 */
final class Version20270101224430 extends AbstractMigration
{
    private const string HOYOVERSE_POOL = 'hoyoverse.redemption_history.cache';
    private const string KUROGAMES_POOL = 'kurogames.code_notifications.cache';

    /** What FilesystemCommonTrait adds to the modification time of an entry without expiry */
    private const int NO_EXPIRY_SECONDS = 31556952;

    /** Game id => slug of the game, its name in the log file, its name in the source of the codes */
    private const array HOYOVERSE_GAMES = [
        0 => ['tot', 'tears-of-themis', 'themis'],
        1 => ['hi3', 'honkai-impact-3rd', 'honkai'],
        2 => ['gi', 'genshin-impact', 'genshin'],
        6 => ['hsr', 'honkai-star-rail', 'starrail'],
        8 => ['zzz', 'zenless-zone-zero', 'zenless'],
    ];

    /** Their codes are redeemed in the game */
    private const array MANUAL_GAMES = ['tot', 'hi3'];

    /** The account was asked to wait: older versions took it for an expired code */
    private const int COOLDOWN = -2016;

    private const array OUTCOMES = [
        -2011 => 'by_hand',
        -2014 => 'by_hand',
        -2015 => 'by_hand',
        -2017 => 'already_used',
        -2018 => 'already_used',
        -2021 => 'by_hand',
    ];

    private int $unreadableFiles = 0;

    public function __construct(
        Connection $connection,
        LoggerInterface $logger,
        #[Autowire('%kernel.share_dir%/pools/app')]
        private readonly ?string $poolsFolder = null,
        #[Autowire('%cache.prefix.seed%')]
        private readonly string $poolsSeed = '',
        #[Autowire('%kernel.logs_dir%')]
        private readonly ?string $logsFolder = null,
        #[Target('games.redeemable_codes.client')]
        private readonly ?HttpClientInterface $codesClient = null,
    ) {
        parent::__construct($connection, $logger);
    }

    public function getDescription(): string
    {
        return 'Copy the redeem codes already processed from the cache to the database';
    }

    public function up(Schema $schema): void
    {
        $hoyoverse = $this->readPool(self::HOYOVERSE_POOL);
        $kurogames = $this->readPool(self::KUROGAMES_POOL);
        $this->warnIf($this->unreadableFiles > 0, sprintf('%d cache file(s) cannot be read: their codes are not copied, and can be sent or announced again.', $this->unreadableFiles));
        if ($hoyoverse === [] && $kurogames === []) {
            return;
        }

        $profiles = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, game_id, game_uid FROM hoyoverse_game_profile') as $profile) {
            if (isset(self::HOYOVERSE_GAMES[$profile['game_id']])) {
                $profiles[$profile['id']] = [...self::HOYOVERSE_GAMES[$profile['game_id']], (string) $profile['game_uid']];
            }
        }
        $rewards = $this->readRewards();
        $answers = $this->readAnswers();

        /** @var array<string, array{game: string, code: string, seen: int, announced: bool}> $gameCodes */
        $gameCodes = [];
        $addGameCode = static function (string $game, string $code, int $time, bool $isAnnounced) use (&$gameCodes): void {
            $known = $gameCodes[$game . ' ' . $code] ?? null;
            $gameCodes[$game . ' ' . $code] = [
                'game' => $game,
                'code' => $code,
                'seen' => min($time, $known['seen'] ?? $time),
                'announced' => $isAnnounced || ($known['announced'] ?? false),
            ];
        };
        $redeemedCodes = [];
        $counts = [];

        foreach ($hoyoverse as [$kind, $id, $code, $time]) {
            if ($kind === 'manual_redeemed') {
                $addGameCode(self::HOYOVERSE_GAMES[$id][0] ?? '', $code, $time, true);
                continue;
            }
            if (!isset($profiles[$id])) {
                $counts['of a deleted profile'] = ($counts['of a deleted profile'] ?? 0) + 1;
                continue;
            }

            [$game, $logName, , $uid] = $profiles[$id];
            $isManual = in_array($game, self::MANUAL_GAMES, true);
            $addGameCode($game, $code, $time, $isManual);
            if ($isManual) {
                continue;
            }

            [$outcome, $answerCode] = $kind === 'manual_notified' ? ['not_yet', null] : $this->findAnswer($answers, $logName, $uid, $code, $time);
            if ($answerCode === self::COOLDOWN) {
                $counts['stopped by a cooldown, to send again'] = ($counts['stopped by a cooldown, to send again'] ?? 0) + 1;
                continue;
            }
            // A code can be both notified and redeemed later
            if ($outcome !== 'not_yet' || !isset($redeemedCodes[$id . ' ' . $code])) {
                $redeemedCodes[$id . ' ' . $code] = [$id, $code, $outcome, $answerCode, $rewards[$game][$code] ?? [], $time];
            }
        }
        foreach ($kurogames as [$kind, , $code, $time]) {
            if ($kind === 'manual_notified') {
                $addGameCode('ww', rawurldecode($code), $time, true);
            }
        }

        // Not active: the first run of the task activates the ones that the source still lists
        foreach ($gameCodes as ['game' => $game, 'code' => $code, 'seen' => $time, 'announced' => $isAnnounced]) {
            if ($game !== '') {
                $this->addSql(
                    'INSERT IGNORE INTO games_code (game, code, rewards, seen_at, active, announced_at) VALUES (?, ?, ?, ?, 0, ?)',
                    [$game, $code, json_encode($rewards[$game][$code] ?? [], JSON_THROW_ON_ERROR), self::date($time), $isAnnounced ? self::date($time) : null],
                );
                $counts['of a game'] = ($counts['of a game'] ?? 0) + 1;
            }
        }
        foreach ($redeemedCodes as [$id, $code, $outcome, $answerCode, $codeRewards, $time]) {
            $this->addSql(
                'INSERT IGNORE INTO hoyoverse_redeemed_code (hoyoverse_game_profile_id, code, outcome, answer_code, rewards, processed_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $code, $outcome, $answerCode, json_encode($codeRewards, JSON_THROW_ON_ERROR), self::date($time)],
            );
            $counts['of a profile, ' . $outcome] = ($counts['of a profile, ' . $outcome] ?? 0) + 1;
        }
        foreach ($counts as $what => $count) {
            $this->write(sprintf('Redeem codes %s: %d', $what, $count));
        }
    }

    public function down(Schema $schema): void
    {
        // The migration before this one drops the tables, and the cache files are still there
    }

    /**
     * @return list<array{string, int, string, int}> kind of the key, profile or game id, code, time it was saved
     */
    private function readPool(string $pool): array
    {
        if ($this->poolsFolder === null) {
            return [];
        }

        // As CachePoolPass names it
        $folder = $this->poolsFolder . '/' . substr(str_replace('/', '-', base64_encode(hash('xxh128', $pool . $this->poolsSeed . '.' . FilesystemAdapter::class, true))), 0, 10);
        $keys = [];
        foreach (glob($folder . '/?/?/*') ?: [] as $file) {
            $handle = @fopen($file, 'r');
            if ($handle === false) {
                ++$this->unreadableFiles;
                continue;
            }
            fgets($handle);
            $key = rawurldecode(rtrim((string) fgets($handle)));
            fclose($handle);
            if (preg_match('/^(redeemed|manual_redeemed|manual_notified)_(\d+)_(.+)$/', $key, $matches)) {
                $keys[] = [$matches[1], (int) $matches[2], $matches[3], (int) filemtime($file) - self::NO_EXPIRY_SECONDS];
            }
        }

        return $keys;
    }

    /**
     * @return array<string, array<string, list<string>>> rewards by slug of the game and code. Without the source of the
     *                                                    codes the rewards stay unknown
     */
    private function readRewards(): array
    {
        $rewards = [];
        foreach (self::HOYOVERSE_GAMES as [$game, , $sourceName]) {
            try {
                $body = $this->codesClient?->request('GET', sprintf('/mihoyo/%s/codes', $sourceName))->toArray() ?? [];
                foreach ([...$body['active'] ?? [], ...$body['inactive'] ?? []] as $row) {
                    foreach ([$row['code'], ...$row['variants'] ?? []] as $code) {
                        $rewards[$game][mb_strtoupper($code)] = $row['rewards'];
                    }
                }
            } catch (\Throwable) {
                // An error here would stop the deploy with the workers off
            }
        }

        return $rewards;
    }

    /**
     * @return array{byCode: array<string, int>, byTime: array<string, array<int, list<array{int, ?string}>>>}
     *         retcode by "uid code"; retcodes and UIDs, when the line has one, by log name and second
     */
    private function readAnswers(): array
    {
        $answers = ['byCode' => [], 'byTime' => []];
        foreach (glob($this->logsFolder . '/hoyoverse*.log') ?: [] as $file) {
            $logName = substr(basename($file, '.log'), strlen('hoyoverse-'));
            foreach (new \SplFileObject($file) as $line) {
                if (preg_match('/: \((\d+)\) .* redeemed code: (.+?) \[/', $line, $matches)) {
                    $answers['byCode'][$matches[1] . ' ' . mb_strtoupper($matches[2])] = 0;
                } elseif (preg_match('/: \((\d+)\) .* skipped code (.+?): .* \((-\d+)\) \[/', $line, $matches)) {
                    $answers['byCode'][$matches[1] . ' ' . mb_strtoupper($matches[2])] ??= (int) $matches[3];
                } elseif (preg_match('/^\[([^]]+)].*(?:webExchangeCdkey|Redeem code returned).*?"retcode":(-20\d\d)/', $line, $matches)) {
                    $uid = preg_match('/"uid":"?(\d+)/', $line, $uidMatches) ? $uidMatches[1] : null;
                    $answers['byTime'][$logName][strtotime($matches[1])][] = [(int) $matches[2], $uid];
                }
            }
        }

        return $answers;
    }

    /**
     * @param array{byCode: array<string, int>, byTime: array<string, array<int, list<array{int, ?string}>>>} $answers
     *
     * @return array{string, ?int} value of CodeOutcome, retcode
     */
    private function findAnswer(array $answers, string $logName, string $uid, string $code, int $time): array
    {
        $retcode = $answers['byCode'][$uid . ' ' . $code] ?? null;
        // The key is written right after the line
        foreach ($retcode === null ? [$time, $time - 1] : [] as $second) {
            $retcode ??= array_find($answers['byTime'][$logName][$second] ?? [], static fn (array $answer): bool => $answer[1] === null || $answer[1] === $uid)[0] ?? null;
        }

        return [match ($retcode) {
            null => 'uncertain',
            0 => 'redeemed',
            default => self::OUTCOMES[$retcode] ?? 'refused',
        }, $retcode];
    }

    private static function date(int $time): string
    {
        return date('Y-m-d H:i:s', $time);
    }
}
