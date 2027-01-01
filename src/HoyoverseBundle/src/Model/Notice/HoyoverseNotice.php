<?php

namespace App\HoyoverseBundle\Model\Notice;

/**
 * An in-game notice of a HoYoverse game (HoyoverseNoticeClient).
 */
final readonly class HoyoverseNotice
{
    /**
     * @param ?int         $type  tab of the notice, null when the game is read without the list
     * @param ?string      $tag   label on the notice in its tab
     * @param list<string> $lines text of the notice, its times followed by "(server time)" or "(UTC+8)"
     */
    public function __construct(
        public int $id,
        public string $title,
        public string $subtitle,
        public ?string $imageUrl,
        public array $lines,
        public ?int $type = null,
        public ?string $tag = null,
    ) {
    }
}
