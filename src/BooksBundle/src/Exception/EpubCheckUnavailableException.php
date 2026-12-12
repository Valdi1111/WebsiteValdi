<?php

namespace App\BooksBundle\Exception;

/**
 * EPUBCheck cannot run on this server: its jar or Java is missing (README §6.13). A refusal of the editor (422).
 */
class EpubCheckUnavailableException extends EditorException
{
}
