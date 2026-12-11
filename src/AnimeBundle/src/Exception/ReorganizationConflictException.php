<?php

namespace App\AnimeBundle\Exception;

use App\AnimeBundle\Model\Reorganization\ReorganizationPlan;
use RuntimeException;

/**
 * A season folder operation was not executed: the preview changed or has blocking errors (the API answers 409 with
 * the new preview). Nothing was touched.
 */
class ReorganizationConflictException extends RuntimeException
{
    public function __construct(string $message, private readonly ?ReorganizationPlan $plan = null)
    {
        parent::__construct($message);
    }

    public function getPlan(): ?ReorganizationPlan
    {
        return $this->plan;
    }
}
