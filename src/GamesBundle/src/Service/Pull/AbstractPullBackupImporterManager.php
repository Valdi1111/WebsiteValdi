<?php

namespace App\GamesBundle\Service\Pull;

use App\GamesBundle\Model\Pull\BackupImporterInterface;

/**
 * The backup importers of a provider, by key and by game.
 *
 * @template T of BackupImporterInterface
 */
abstract class AbstractPullBackupImporterManager
{
    /** @var array<string, T> */
    private array $importersByKey = [];

    /**
     * @param iterable<T> $importers
     */
    public function __construct(iterable $importers)
    {
        foreach ($importers as $importer) {
            $this->importersByKey[$importer::getKey()] = $importer;
        }
    }

    /**
     * @return T|null
     */
    public function getByKey(string $key): ?BackupImporterInterface
    {
        return $this->importersByKey[$key] ?? null;
    }

    /**
     * @param class-string|object $gameService
     *
     * @return list<T>
     */
    public function getForGameService(string|object $gameService): array
    {
        return array_values(array_filter(
            $this->importersByKey,
            fn (BackupImporterInterface $importer): bool => $this->supportsGameService($importer, $gameService),
        ));
    }

    /**
     * @param class-string|object $gameService
     */
    public function supportsGameService(BackupImporterInterface $importer, string|object $gameService): bool
    {
        return array_any($importer::getSupportedGameServices(), static fn (string $class): bool => is_a($gameService, $class, true));
    }

    /**
     * What the import drawer needs of each importer of the game.
     *
     * @param class-string|object $gameService
     *
     * @return list<array<string, mixed>>
     */
    public function getMetadataForGameService(string|object $gameService): array
    {
        return array_map($this->describe(...), $this->getForGameService($gameService));
    }

    /**
     * A provider adds the options that its importers have.
     *
     * @param T $importer
     *
     * @return array{key: string, label: string, description: string, accept: string}&array<string, mixed>
     */
    protected function describe(BackupImporterInterface $importer): array
    {
        return [
            'key' => $importer::getKey(),
            'label' => $importer->getLabel(),
            'description' => $importer->getDescription(),
            'accept' => implode(',', $importer->getAcceptedExtensions()),
        ];
    }
}
