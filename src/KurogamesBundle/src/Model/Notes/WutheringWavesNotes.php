<?php

namespace App\KurogamesBundle\Model\Notes;

use App\GamesBundle\Model\GameNotes\GameNotes;
use App\GamesBundle\Model\GameNotes\GameNotesFetchedAtTrait;

/**
 * "Base" block of the launcher role data (queryRole) of a Wuthering Waves profile.
 *
 * The data is the last save of the game server, not the live state: while the player is in game it can be a few
 * minutes behind (spent Waveplates, daily activity), and it is exact once the game is closed. Energy is the
 * exception: the server computes its regeneration, so it is current at any time.
 */
final class WutheringWavesNotes implements GameNotes
{
    use GameNotesFetchedAtTrait;

    public function __construct(
        /** Waveplates */
        public readonly ?int $energy = null,
        public readonly ?int $maxEnergy = null,
        /** Epoch milliseconds (UTC) at which the Waveplates will be full; 0 when they already are */
        public readonly ?int $energyRecoverTime = null,
        /** Waveplate Crystals */
        public readonly ?int $storeEnergy = null,
        public readonly ?int $maxStoreEnergy = null,
        /** Epoch milliseconds (UTC) at which the Waveplate Crystals will be full; 0 when they already are */
        public readonly ?int $storeEnergyRecoverTime = null,
        /** Daily activity points */
        public readonly ?int $liveness = null,
        public readonly ?int $livenessMax = null,
        public readonly ?bool $livenessUnlocked = null,
        /** Weekly boss challenges still available this week (not the ones done) */
        public readonly ?int $weeklyChallengesLeft = null,
    ) {
    }

    /**
     * @param array<string, mixed> $base "Base" of the queryRole payload
     */
    public static function fromBase(array $base): self
    {
        $unlock = $base['LivenessUnlock'] ?? null;

        return new self(
            energy: self::intOrNull($base['Energy'] ?? null),
            maxEnergy: self::intOrNull($base['MaxEnergy'] ?? null),
            energyRecoverTime: self::intOrNull($base['EnergyRecoverTime'] ?? null),
            storeEnergy: self::intOrNull($base['StoreEnergy'] ?? null),
            maxStoreEnergy: self::intOrNull($base['MaxStoreEnergy'] ?? null),
            storeEnergyRecoverTime: self::intOrNull($base['StoreEnergyRecoverTime'] ?? null),
            liveness: self::intOrNull($base['Liveness'] ?? null),
            livenessMax: self::intOrNull($base['LivenessMaxCount'] ?? null),
            livenessUnlocked: \is_bool($unlock) ? $unlock : null,
            weeklyChallengesLeft: self::intOrNull($base['WeeklyInstCount'] ?? null),
        );
    }

    /**
     * When the Waveplates will be full: already an instant, so it needs no fetch time (like the maxTs of
     * Endfield). Null when they are full (0) or when Kuro does not send it.
     */
    public function getEnergyFullAt(): ?\DateTimeImmutable
    {
        return self::instant($this->energyRecoverTime);
    }

    public function getStoreEnergyFullAt(): ?\DateTimeImmutable
    {
        return self::instant($this->storeEnergyRecoverTime);
    }

    private static function instant(?int $milliseconds): ?\DateTimeImmutable
    {
        return null !== $milliseconds && $milliseconds > 0 ? new \DateTimeImmutable('@'.intdiv($milliseconds, 1000)) : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return \is_int($value) || (\is_string($value) && is_numeric($value)) || \is_float($value) ? (int) $value : null;
    }
}
