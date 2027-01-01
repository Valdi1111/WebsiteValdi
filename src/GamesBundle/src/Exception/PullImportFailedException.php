<?php

namespace App\GamesBundle\Exception;

/**
 * A backup import that wrote nothing: every banner of the file failed. The message is made of the banner errors
 * of the import service, which are meant for the user.
 */
class PullImportFailedException extends \RuntimeException
{
}
