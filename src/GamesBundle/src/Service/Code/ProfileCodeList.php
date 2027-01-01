<?php

namespace App\GamesBundle\Service\Code;

use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\GamesBundle\Model\Game\HasCodeRedemptionInterface;
use App\GamesBundle\Model\Profile\ProfileSetting;
use App\GamesBundle\Repository\GameCodeRepository;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

/**
 * The codes of a profile for its page, from the database only: the active ones that the player has to redeem by hand, and
 * the others that the site or the player dealt with.
 */
class ProfileCodeList
{
    /**
     * The source keeps some expired codes in its list for months. After this time a code is in "older": it may be one that
     * never expires.
     */
    private const string RECENT = '-60 days';

    public function __construct(
        private readonly GameProfileRegistry $profiles,
        private readonly GameCodeRepository $gameCodes,
        private readonly RedeemedCodes $redeemedCodes,
        private readonly PropertyAccessorInterface $propertyAccessor,
        private readonly ClockInterface $clock,
    ) {
    }

    public function supports(GameProfileInterface $profile): bool
    {
        return $this->findGameService($profile) instanceof HasCodeNotificationsInterface;
    }

    /**
     * @return array{
     *     instructions: ?string,
     *     to_redeem: list<array{code: string, rewards: list<string>, seen_at: string}>,
     *     older: list<array{code: string, rewards: list<string>, seen_at: string}>,
     *     history: list<array{code: string, rewards: list<string>, outcome: string, answer_code: ?int, date: string, can_undo: bool}>,
     * }
     */
    public function of(GameProfileInterface $profile): array
    {
        $redeemedCodes = $this->redeemedCodes->of($profile);
        $game = $this->findGameService($profile);
        $isRedeemedBySite = $game instanceof HasCodeRedemptionInterface;
        $isTriedBySite = $isRedeemedBySite && $this->hasTask($profile);
        $recent = $this->clock->now()->modify(self::RECENT);

        // A code that the player typed is saved without its rewards
        $withoutRewards = array_filter($redeemedCodes, static fn (RedeemedCodeInterface $code): bool => $code->getRewards() === []);
        $list = ['to_redeem' => [], 'older' => []];
        $gameCodes = [];
        foreach ($this->findGameCodes($profile, array_map(static fn (RedeemedCodeInterface $code): string => $code->getCode(), array_values($withoutRewards))) as $code) {
            $key = RedeemCode::key($code->getCode());
            $gameCodes[$key] = $code;
            $redeemed = $redeemedCodes[$key] ?? null;
            // Without a row, a code that the site tries is waiting for its turn
            $isLeftToPlayer = $redeemed === null ? !$isTriedBySite : $redeemed->isLeftToPlayer();
            if ($code->isActive() && $isLeftToPlayer) {
                $list[$code->getSeenAt() >= $recent ? 'to_redeem' : 'older'][] = [
                    'code' => $code->getCode(),
                    'rewards' => $code->getRewards(),
                    'seen_at' => $code->getSeenAt()->format(\DateTimeInterface::ATOM),
                ];
                unset($redeemedCodes[$key]);
            }
        }

        $history = [];
        foreach ($redeemedCodes as $key => $code) {
            $history[] = self::describe($code, $gameCodes[$key] ?? null);
        }
        usort($history, static fn (array $a, array $b): int => strtotime($b['date']) <=> strtotime($a['date']));

        return [
            // Where the player redeems the codes, for a game whose codes the site does not redeem
            'instructions' => $game instanceof HasCodeNotificationsInterface && !$isRedeemedBySite ? $game->getRedeemCodeInstructions() : null,
            ...$list,
            'history' => $history,
        ];
    }

    /**
     * The player redeemed an active code by hand.
     *
     * @return bool false when the game has no such code
     */
    public function confirm(GameProfileInterface $profile, string $code): bool
    {
        $gameCode = array_find(
            $this->findGameCodes($profile),
            static fn (GameCode $gameCode): bool => RedeemCode::key($gameCode->getCode()) === RedeemCode::key($code),
        );
        if ($gameCode === null) {
            return false;
        }
        $this->redeemedCodes->confirm($profile, $gameCode->toRedeemCode());

        return true;
    }

    public function undoConfirmation(GameProfileInterface $profile, string $code): void
    {
        $this->redeemedCodes->undoConfirmation($profile, $code);
    }

    private function findGameService(GameProfileInterface $profile): ?object
    {
        return $this->profiles->providerOf($profile)?->findGameService($profile);
    }

    /**
     * Whether the "code_redeem" task runs for the profile.
     */
    private function hasTask(GameProfileInterface $profile): bool
    {
        $setting = array_find($this->profiles->providerOf($profile)?->getSettings() ?? [], static fn (ProfileSetting $setting): bool => $setting->key === 'code_redeem');

        return $profile->isActive() === true && $setting !== null && $this->propertyAccessor->getValue($profile, $setting->field) === true;
    }

    /**
     * @param list<string> $codes
     *
     * @return list<GameCode> the active codes of the game of the profile, and these ones
     */
    private function findGameCodes(GameProfileInterface $profile, array $codes = []): array
    {
        return $this->gameCodes->findActiveOr((string) $this->profiles->describe($profile)?->slug, $codes);
    }

    /**
     * @param GameCode|null $gameCode null for a code that is not active any more and has its own rewards
     *
     * @return array{code: string, rewards: list<string>, outcome: string, answer_code: ?int, date: string, can_undo: bool}
     */
    private static function describe(RedeemedCodeInterface $code, ?GameCode $gameCode): array
    {
        return [
            'code' => $code->getCode(),
            'rewards' => $code->getRewards() ?: $gameCode?->getRewards() ?? [],
            'outcome' => match (true) {
                $code->getConfirmedAt() !== null => 'confirmed',
                // Left to the player, and the source does not list it any more
                $code->isLeftToPlayer() => 'missed',
                default => ($code->getOutcome() ?? CodeOutcome::Uncertain)->value,
            },
            'answer_code' => $code->getAnswerCode(),
            'date' => ($code->getConfirmedAt() ?? $code->getProcessedAt() ?? throw new \LogicException('A code is saved with a date.'))->format(\DateTimeInterface::ATOM),
            // A code that is not active could not be marked again
            'can_undo' => $code->getConfirmedAt() !== null && $gameCode?->isActive() === true,
        ];
    }
}
