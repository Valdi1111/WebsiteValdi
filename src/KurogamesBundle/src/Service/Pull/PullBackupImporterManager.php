<?php

namespace App\KurogamesBundle\Service\Pull;

use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\Pull\PullBackupImporterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

class PullBackupImporterManager
{
    /** @var array<string, PullBackupImporterInterface> */
    private array $importersByKey = [];

    /**
     * @param iterable<PullBackupImporterInterface> $importers
     */
    public function __construct(
        #[AutowireIterator('kurogames.pull_backup_importer')]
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
     *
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
        $gameClass = \is_object($gameService) ? $gameService::class : $gameService;
        foreach ($importer::getSupportedGameServices() as $supportedClass) {
            if ($gameClass === $supportedClass || is_subclass_of($gameClass, $supportedClass)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Frontend metadata of the importers supporting the given game service (single-file uploads).
     *
     * @param class-string<GameInterface>|GameInterface $gameService
     *
     * @return list<array{key: string, label: string, description: string, accepted_extensions: list<string>, accept: string}>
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
            ],
            $this->getForGameService($gameService),
        );
    }
}
