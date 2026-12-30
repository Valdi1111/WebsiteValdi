<?php

namespace App\CoreBundle\Service\Metadata;

use App\CoreBundle\Model\Metadata\SeriesMetadataInput;
use App\CoreBundle\Model\Metadata\SeriesMetadataInterface;

/**
 * What an admin writes in the metadata of a series. A field that changes is locked, unless the admin also says which ones
 * are. The caller flushes.
 */
final class SeriesMetadataEditor
{
    public static function edit(SeriesMetadataInterface $metadata, SeriesMetadataInput $input): void
    {
        $metadata->edit(
            self::text($input->description),
            self::names($input->authors),
            self::names($input->artists),
            self::names($input->genres),
            $input->status,
            $input->year,
        );
        if ($input->locked !== null) {
            $metadata->setLockedFields($input->locked);
        }
    }

    /**
     * @return string|null null when nothing is written
     */
    public static function text(?string $text): ?string
    {
        $text = trim($text ?? '');

        return $text === '' ? null : $text;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function names(array $names): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), $names), static fn (string $name): bool => $name !== '')));
    }
}
