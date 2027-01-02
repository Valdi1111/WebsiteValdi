<?php

namespace App\CoreBundle\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Deletes the expired sessions from the table of PdoSessionHandler. Nothing else does: PHP on Debian and Ubuntu sets
 * session.gc_probability to 0, and its cron job deletes only the sessions kept in files.
 *
 * Do not set gc_probability instead. That DELETE selects the rows by sess_lifetime, and MySQL often reads the whole
 * table for it: it waits for every session in use, and every other request waits for it. A DELETE by primary key locks
 * only its own row, also with a few rows in the table, where MySQL reads the whole table for a list of keys too.
 */
#[AsCronTask('30 3 * * *', transports: 'library_async')]
#[AsCommand(name: 'core:sessions:purge', description: 'Delete the expired sessions from the database')]
class SessionsPurgeCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $now = $this->clock->now()->getTimestamp();
        $deleted = 0;
        foreach ($this->connection->fetchFirstColumn('SELECT sess_id FROM sessions WHERE sess_lifetime < ?', [$now]) as $id) {
            // The time again: a request may have renewed the session meanwhile
            $deleted += $this->connection->executeStatement('DELETE FROM sessions WHERE sess_id = ? AND sess_lifetime < ?', [$id, $now]);
        }
        $io->success(sprintf('%d expired session(s) deleted.', $deleted));

        return Command::SUCCESS;
    }
}
