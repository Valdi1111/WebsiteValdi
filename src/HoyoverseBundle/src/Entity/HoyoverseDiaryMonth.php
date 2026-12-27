<?php

namespace App\HoyoverseBundle\Entity;

use App\HoyoverseBundle\Model\Diary\DiaryMonthStatus;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * State of the sync of one currency of one month of a profile (see DiaryMonthSync).
 */
#[ORM\Table(name: 'hoyoverse_diary_month')]
#[ORM\UniqueConstraint(name: 'UNIQ_hoyoverse_diary_month', columns: ['hoyoverse_game_profile_id', 'period', 'currency'])]
#[ORM\Entity(repositoryClass: HoyoverseDiaryMonthRepository::class)]
class HoyoverseDiaryMonth
{
    /** A running sync without a new page for this long is over: its message is lost, or no worker runs */
    private const string STALLED_AFTER = '1 hour';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: HoyoverseGameProfile::class)]
    #[ORM\JoinColumn(name: 'hoyoverse_game_profile_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private HoyoverseGameProfile $gameProfile;

    #[ORM\Column(length: 7)]
    private string $period;

    #[ORM\Column(length: 50, enumType: GameDiaryCurrency::class)]
    private GameDiaryCurrency $currency;

    #[ORM\Column(length: 16, enumType: DiaryMonthStatus::class)]
    private DiaryMonthStatus $status = DiaryMonthStatus::Running;

    /** Whether the entries shown are a whole month. A new sync changes it only when it ends */
    #[ORM\Column]
    private bool $complete = false;

    /** Next page to download, 1 when no sync was left halfway */
    #[ORM\Column]
    private int $page = 1;

    /** Download of page 1. Null for the months stored before their state was */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    /** Why the last sync did not end well */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $error = null;

    /** Total of HoYoLAB that the last download was compared with, null when it was not */
    #[ORM\Column(nullable: true)]
    private ?int $officialTotal = null;

    /** Downloads in a row whose entries did not add up */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $mismatches = 0;

    /** Two workers with the same page: the second one to save it fails, and its entries are rolled back */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    public function __construct(HoyoverseGameProfile $gameProfile, GameDiaryCurrency $currency, string $period)
    {
        $this->gameProfile = $gameProfile;
        $this->currency = $currency;
        $this->period = $period;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGameProfile(): HoyoverseGameProfile
    {
        return $this->gameProfile;
    }

    public function getPeriod(): string
    {
        return $this->period;
    }

    public function getCurrency(): GameDiaryCurrency
    {
        return $this->currency;
    }

    /**
     * The status to show: a stalled sync has failed.
     */
    public function getStatusAt(\DateTimeImmutable $now): DiaryMonthStatus
    {
        return $this->status === DiaryMonthStatus::Running && !$this->isRunning($now) ? DiaryMonthStatus::Failed : $this->status;
    }

    public function isRunning(\DateTimeImmutable $now): bool
    {
        return $this->status === DiaryMonthStatus::Running && $this->updatedAt > $now->modify('-' . self::STALLED_AFTER);
    }

    /**
     * Whether pages are left to download: the sync runs, or it failed and its message can be tried again.
     */
    public function isUnfinished(): bool
    {
        return $this->status === DiaryMonthStatus::Running || $this->status === DiaryMonthStatus::Failed;
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    public function getPage(): int
    {
        return $this->page;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getOfficialTotal(): ?int
    {
        return $this->officialTotal;
    }

    public function getMismatches(): int
    {
        return $this->mismatches;
    }

    public function start(\DateTimeImmutable $now): void
    {
        $this->page = 1;
        $this->startedAt = $now;
        $this->resume($now);
    }

    public function resume(\DateTimeImmutable $now): void
    {
        $this->status = DiaryMonthStatus::Running;
        $this->updatedAt = $now;
        $this->error = null;
    }

    public function nextPage(\DateTimeImmutable $now): void
    {
        ++$this->page;
        $this->resume($now);
    }

    /**
     * The last page arrived. A download that does not add up does not replace a complete month.
     */
    public function finish(DiaryMonthStatus $status, ?int $officialTotal, ?string $error, \DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->complete = $status === DiaryMonthStatus::Complete || ($status === DiaryMonthStatus::Mismatch && $this->complete);
        $this->mismatches = $status === DiaryMonthStatus::Mismatch ? $this->mismatches + 1 : 0;
        $this->officialTotal = $officialTotal;
        $this->error = $error;
        $this->page = 1;
        $this->updatedAt = $now;
    }
}
