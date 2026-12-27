<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * The thumbnails of the images and the videos of a file manager, as WebP.
 *
 * - A thumbnail is made at the first request and kept by path, size and modification time of the file: a file that
 *   changes gets a new one. The entries that expired are removed by cache:pool:prune, which every deploy runs.
 * - The server is a Raspberry Pi: two are made at the same time at most, whoever asks for them. The other requests wait
 *   for their turn, and give up after a while.
 * - A file that gives no thumbnail (broken, in a format the tools do not read, too large) is remembered for a day, so
 *   that a folder does not try it again at every view.
 */
class ThumbnailMaker
{
    /** Longest side, in px. A smaller image keeps its size */
    public const int SIZE = 320;
    public const int KEEP_SECONDS = 90 * 86400;
    public const int KEEP_FAILURE_SECONDS = 86400;

    private const int AT_ONCE = 2;
    private const int QUALITY = 75;

    // The formats handed to ImageMagick, by what the file holds and not by its name: ImageMagick alone would also follow
    // the ones that open other files (SVG, MVG)
    private const array FORMATS = [
        IMAGETYPE_JPEG => 'jpeg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_GIF => 'gif',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_AVIF => 'avif',
        IMAGETYPE_TIFF_II => 'tiff',
        IMAGETYPE_TIFF_MM => 'tiff',
    ];

    // Nothing can stop ImageMagick once it reads, so these limit its time and its memory (8 bytes for each pixel).
    // A JPEG is reduced while it is read, so the photos of a phone with 200 megapixels are fine
    private const int MAX_PIXELS = 32_000_000;
    private const int MAX_JPEG_PIXELS = 200_000_000;

    public function __construct(
        #[Target('core.file_thumbnails.cache')]
        private readonly CacheItemPoolInterface $thumbnails,
        private readonly LockFactory $lockFactory,
        private readonly string $ffmpegPath = 'ffmpeg',
        private readonly string $ffprobePath = 'ffprobe',
        private readonly int $processTimeout = 15,
        private readonly float $maxWait = 20.0,
    ) {
    }

    /**
     * @param string $path an existing file
     * @param string $type its type in the file manager (FileManagerTrait::getFileType())
     *
     * @return ?string null when this file has no thumbnail
     *
     * @throws FileManagerException 503 when the thumbnails of other files take too long
     */
    public function get(string $path, string $type): ?string
    {
        if ($type !== 'image' && $type !== 'video') {
            return null;
        }
        $key = hash('xxh128', $path . "\0" . filesize($path) . "\0" . filemtime($path));
        $item = $this->thumbnails->getItem($key);
        if ($item->isHit()) {
            return $item->get();
        }

        $turn = $this->waitForTurn();
        try {
            // Another request may have made it meanwhile
            $item = $this->thumbnails->getItem($key);
            if (!$item->isHit()) {
                $thumbnail = $type === 'image' ? $this->fromImage($path) : $this->fromVideo($path);
                $item->set($thumbnail)->expiresAfter($thumbnail === null ? self::KEEP_FAILURE_SECONDS : self::KEEP_SECONDS);
                $this->thumbnails->save($item);
            }
        } finally {
            $turn->release();
        }

        return $item->get();
    }

    /**
     * @throws FileManagerException
     */
    private function waitForTurn(): SharedLockInterface
    {
        $deadline = microtime(true) + $this->maxWait;
        do {
            for ($i = 0; $i < self::AT_ONCE; ++$i) {
                $lock = $this->lockFactory->createLock('file_manager_thumbnail_' . $i);
                if ($lock->acquire()) {
                    return $lock;
                }
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw FileManagerException::unavailable('Too many thumbnails are being made: try again later.');
    }

    private function fromImage(string $path): ?string
    {
        // Reads the header only
        $size = @getimagesize($path);
        $format = $size === false ? null : self::FORMATS[$size[2]] ?? null;
        if ($format === null || $size[0] * $size[1] > ($format === 'jpeg' ? self::MAX_JPEG_PIXELS : self::MAX_PIXELS)) {
            return null;
        }

        try {
            $image = new \Imagick();
            // The JPEG decoder reduces the image to a half, a fourth or an eighth, but not below this size
            $image->setOption('jpeg:size', sprintf('%1$dx%1$d', 2 * self::SIZE));
            // The first frame. The format in front also keeps the name from being read as a pattern ("%d") or a list ("[1]")
            $image->readImage($format . ':' . $path . '[0]');
            $image->autoOrient();
            if (max($image->getImageWidth(), $image->getImageHeight()) > self::SIZE) {
                $image->thumbnailImage(self::SIZE, self::SIZE, true);
            }
            $image->setImageFormat('webp');
            $image->setImageCompressionQuality(self::QUALITY);

            return $image->getImageBlob();
        } catch (\ImagickException) {
            return null;
        }
    }

    /**
     * The frame at a fifth of the video: the beginning is often black, or the same for every episode.
     */
    private function fromVideo(string $path): ?string
    {
        $duration = $this->run([
            $this->ffprobePath, '-v', 'error', '-protocol_whitelist', 'file',
            '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', '-i', $path,
        ]);

        return $this->run([
            // -noaccurate_seek: the nearest key frame, with nothing else to decode
            $this->ffmpegPath, '-v', 'error', '-nostdin', '-noaccurate_seek', '-ss', sprintf('%.2F', (float) $duration / 5),
            // A file that is a playlist must not open anything on the network
            '-protocol_whitelist', 'file', '-i', $path,
            '-frames:v', '1', '-an', '-sn', '-dn',
            '-vf', sprintf("scale=w='min(%1\$d,iw)':h='min(%1\$d,ih)':force_original_aspect_ratio=decrease", self::SIZE),
            '-c:v', 'libwebp', '-quality', (string) self::QUALITY, '-f', 'webp', 'pipe:1',
        ]);
    }

    /**
     * @param list<string> $command
     *
     * @return ?string null when it fails, writes nothing or takes too long
     */
    private function run(array $command): ?string
    {
        $process = new Process($command, env: ['LC_ALL' => 'C.UTF-8'], timeout: $this->processTimeout);
        try {
            $process->run();
        } catch (ProcessException) {
            return null;
        }

        return $process->isSuccessful() && $process->getOutput() !== '' ? $process->getOutput() : null;
    }
}
