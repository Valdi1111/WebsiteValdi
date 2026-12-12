<?php

namespace App\AnimeBundle\Model\Api;

use App\AnimeBundle\Model\Library\RemovedPlan;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the library check removed mark route and of its preview: an action on some downloads.
 */
readonly class LibraryRemovedInput
{
    public function __construct(
        /** "mark", "unmark" or "redownload" */
        #[Assert\Choice(choices: RemovedPlan::ACTIONS)]
        public string  $action = RemovedPlan::MARK,

        /** @var list<int> */
        #[Assert\Count(max: 500)]
        #[Assert\All([new Assert\Type('integer'), new Assert\Positive()])]
        public array   $ids = [],

        /** Fingerprint of the preview being applied (required to execute) */
        public ?string $fingerprint = null,
    ) {
    }
}
