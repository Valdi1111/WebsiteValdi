<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverImage;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * What the actions on the metadata and on the covers have in common.
 */
trait MetadataRequestTrait
{
    /**
     * An action that asks MangaBaka something: its errors get a message for the user.
     *
     * @template T
     *
     * @param \Closure(): T $action
     *
     * @return T
     */
    private function ask(\Closure $action): mixed
    {
        try {
            return $action();
        } catch (HttpClientException|\UnexpectedValueException $e) {
            throw MetadataException::unavailable('MangaBaka does not answer as it should: try again later.', $e);
        }
    }

    /**
     * @return string the content of the image that was sent
     */
    private static function uploaded(mixed $file): string
    {
        if (!$file instanceof UploadedFile) {
            throw MetadataException::invalid('Choose an image to upload.');
        }
        if ($file->getError() === UPLOAD_ERR_INI_SIZE || ($file->isValid() && $file->getSize() > CoverImage::MAX_BYTES)) {
            throw MetadataException::invalid(sprintf('The image is too large: %d MB at most.', CoverImage::MAX_BYTES / 1024 / 1024));
        }
        if (!$file->isValid()) {
            throw MetadataException::invalid($file->getErrorMessage());
        }

        return $file->getContent();
    }
}
