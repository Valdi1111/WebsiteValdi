<?php

namespace App\AnimeBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the library check Relink route and of its preview: the chosen file of each download.
 */
readonly class LibraryRelinkInput
{
    public function __construct(
        /** @var list<array{download_id: int, library?: string, folder: string, file: string}> library: "series" when missing */
        #[Assert\Count(max: 500)]
        #[Assert\All([
            new Assert\Collection(fields: [
                'download_id' => [new Assert\NotNull(), new Assert\Type('integer'), new Assert\Positive()],
                'library' => new Assert\Optional([new Assert\Choice(choices: ['series', 'films'])]),
                'folder' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Length(min: 1, max: 255)],
                'file' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Length(min: 1, max: 255)],
            ]),
        ])]
        public array   $rows = [],

        /** Fingerprint of the preview being applied (required to execute) */
        public ?string $fingerprint = null,
    ) {
    }
}
