<?php

namespace App\AnimeBundle\Exception;

use RuntimeException;

/**
 * yt-dlp was stopped because an admin cancelled the download.
 */
class DownloadCancelledException extends RuntimeException
{
}
