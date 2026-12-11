<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * What happens to one download in a season folder operation.
 */
enum ReorganizationAction: string
{
    /** Already where and how it should be */
    case none = 'none';

    /** File moved to another folder, same name */
    case move = 'move';

    /** File renamed in the same folder */
    case rename = 'rename';

    /** File moved and renamed */
    case move_rename = 'move_rename';

    /** No file on disk (queued, failed, without link, or missing): only the record changes */
    case db_only = 'db_only';
}
