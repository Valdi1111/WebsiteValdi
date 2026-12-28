<?php

namespace App\MangaBundle\Command;

use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Service\CoverUrlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Makes the covers that are not there yet, after each scan. Made by the pages that ask for them, those of a new series
 * would keep every PHP-FPM process busy, and the reader would wait.
 *
 * The core_async worker has other tasks: a run stops after a minute and queues the next one, which goes on after the last
 * part (--after), so a cover that cannot be made is tried once.
 */
#[AsCommand(name: 'manga:covers:warmup', description: 'Make the covers of the volumes and the chapters that are not there yet')]
class MangaCoversWarmupCommand extends Command
{
    private const int MAX_SECONDS = 60;
    /** The parts are let go after this many: a long run keeps a flat memory */
    private const int CLEAR_EVERY = 50;

    public function __construct(
        private readonly PartRepository         $partRepository,
        private readonly FilterService          $filterService,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface    $bus,
        private readonly ClockInterface         $clock,
    ) {
        parent::__construct();
    }

    public static function queue(MessageBusInterface $bus, int $after = 0): void
    {
        $bus->dispatch(new RunCommandMessage("manga:covers:warmup --after=$after", throwOnFailure: false), [new TransportNamesStamp('core_async')]);
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only the parts with a higher id')]
        int $after = 0,
    ): int {
        $end = $this->clock->now()->modify(sprintf('+%d seconds', self::MAX_SECONDS));
        $parts = $this->partRepository->findWithCover($after);
        $made = $done = 0;
        $errors = [];
        foreach ($parts as $id => $first) {
            if ($this->clock->now() >= $end) {
                self::queue($this->bus, $after);
                $io->note(sprintf('%d part(s) left for the next run.', count($parts) - $done));
                break;
            }
            // The page of a series shows the cover of its first part larger
            foreach ($first ? CoverUrlGenerator::FILTERS : [CoverUrlGenerator::FILTER_THUMB] as $filter) {
                try {
                    $made += (int) $this->filterService->warmUpCache((string) $id, $filter);
                } catch (\Exception $e) {
                    $errors[] = [$id, $filter, $e->getMessage()];
                }
            }
            $after = $id;
            if (++$done % self::CLEAR_EVERY === 0) {
                $this->entityManager->clear();
            }
        }

        if ($errors !== []) {
            $io->table(['Part', 'Filter', 'Error'], $errors);
        }
        $io->success(sprintf('%d part(s): %d image(s) made, %d error(s).', $done, $made, count($errors)));

        return Command::SUCCESS;
    }
}
