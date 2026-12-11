<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * What a season folder operation does.
 */
enum ReorganizationKind: string
{
    /** New association: the series' downloads move into the folder, numbered with the offset */
    case create = 'create';

    /** Folder and/or offset changed: the downloads move and are renumbered */
    case edit = 'edit';

    /** Association removed, files left where they are */
    case delete_keep = 'delete_keep';

    /** Association removed, files moved back to the temp folder with the provider names (offset 0) */
    case delete_temp = 'delete_temp';

    public function isDelete(): bool
    {
        return $this === self::delete_keep || $this === self::delete_temp;
    }
}
