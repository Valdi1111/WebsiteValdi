<?php

namespace App\ElementagamesBundle\Service\Pull;

use App\ElementagamesBundle\Model\Game\GameInterface;
use App\ElementagamesBundle\Model\Pull\PullBackupImporterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

class PullBackupImporterManager
{
    /** @var array<string, PullBackupImporterInterface> */
    private array $importersByKey = [];

    /**
     * @param iterable<PullBackupImporterInterface> $importers
     */
    public function __construct(
        #[AutowireIterator('elementagames.pull_backup_importer')]
        iterable $importers,
    ) {
        foreach ($importers as $importer) {
            $this->importersByKey[$importer::getKey()] = $importer;
        }
    }

    public function getByKey(string $key): ?PullBackupImporterInterface
    {
        return $this->importersByKey[$key] ?? null;
    }

    /**
     * @param class-string<GameInterface>|GameInterface $gameService
     * @return list<PullBackupImporterInterface>
     */
    public function getForGameService(string|GameInterface $gameService): array
    {
        return array_values(array_filter(
            $this->importersByKey,
            fn (PullBackupImporterInterface $importer): bool => $this->supportsGameService($importer, $gameService),
        ));
    }

    /**
     * @param class-string<GameInterface>|GameInterface $gameService
     */
    public function supportsGameService(PullBackupImporterInterface $importer, string|GameInterface $gameService): bool
    {
        $gameClass = is_object($gameService) ? $gameService::class : $gameService;
        foreach ($importer::getSupportedGameServices() as $supportedClass) {
            if ($gameClass === $supportedClass || is_subclass_of($gameClass, $supportedClass)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Largest export file accepted: a six-month history is well under 1 MiB, and the cap keeps the decoded file far
     * from the memory limit (the other providers accept 25 MiB, for multi-game backups).
     */
    public const int MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

    /**
     * Frontend metadata of the importers supporting the given game service.
     * "multiple"/"max_files" switch the shared import drawer to multi-file upload; "max_size_mb" is the size it shows.
     *
     * @param class-string<GameInterface>|GameInterface $gameService
     * @return list<array{key: string, label: string, description: string, accepted_extensions: list<string>, accept: string, multiple: bool, max_files: int, max_size_mb: int}>
     */
    public function getMetadataForGameService(string|GameInterface $gameService): array
    {
        return array_map(
            static fn (PullBackupImporterInterface $importer): array => [
                'key' => $importer::getKey(),
                'label' => $importer->getLabel(),
                'description' => $importer->getDescription(),
                'accepted_extensions' => $importer->getAcceptedExtensions(),
                'accept' => implode(',', $importer->getAcceptedExtensions()),
                'multiple' => $importer->getMaxFiles() > 1,
                'max_files' => $importer->getMaxFiles(),
                'max_size_mb' => intdiv(self::MAX_UPLOAD_BYTES, 1024 * 1024),
            ],
            $this->getForGameService($gameService),
        );
    }
}
