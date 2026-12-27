<?php

namespace App\AnimeBundle\Model\Api;

use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Service\Provider\AnimeUnityProvider;
use App\AnimeBundle\Service\Provider\AnimeWorldProvider;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/settings: every choice of the Settings page.
 */
readonly class AnimeSettingsInput
{
    public const array TRACKERS = [MyAnimeListTracker::TRACKER_NAME, AniListTracker::TRACKER_NAME];

    /**
     * @param array<string, string|null>  $trackerUsers     user name by tracker; empty or null: the one of .env
     * @param array<string, list<string>> $downloadStatuses list statuses by tracker; none: nothing is downloaded automatically
     */
    public function __construct(
        #[SerializedName('main_tracker')]
        #[Assert\Choice(choices: self::TRACKERS)]
        public string $mainTracker,

        #[SerializedName('main_provider')]
        #[Assert\Choice(choices: [AnimeWorldProvider::PROVIDER_NAME, AnimeUnityProvider::PROVIDER_NAME])]
        public string $mainProvider,

        #[SerializedName('tracker_users')]
        #[Assert\Collection(fields: [
            MyAnimeListTracker::TRACKER_NAME => [new Assert\Type('string'), new Assert\Length(max: 100)],
            AniListTracker::TRACKER_NAME => [new Assert\Type('string'), new Assert\Length(max: 100)],
        ])]
        public array  $trackerUsers,

        #[SerializedName('download_statuses')]
        #[Assert\Collection(fields: [
            MyAnimeListTracker::TRACKER_NAME => new Assert\Choice(callback: [self::class, 'statuses'], multiple: true),
            AniListTracker::TRACKER_NAME => new Assert\Choice(callback: [self::class, 'statuses'], multiple: true),
        ])]
        public array  $downloadStatuses,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function statuses(): array
    {
        return array_column(ListAnimeStatus::cases(), 'value');
    }
}
