<?php

namespace App\BooksBundle\Exception;

/**
 * An EPUBCheck run did not give a report (README §6.13): EPUBCheck or Java is missing, the run went beyond its time,
 * Java ran out of memory, or the report could not be read. The message is meant for the user: it is the reason the
 * editor shows for the failed run.
 *
 * A book with errors is not one: EPUBCheck then gives its report as usual.
 */
class EpubCheckException extends \RuntimeException
{
}
