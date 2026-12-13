<?php

namespace App\Tests\CoreBundle\Service\FileManager;

use App\CoreBundle\Service\FileManager\FileMetadataReader;
use App\Tests\CoreBundle\TestImages;
use App\VideosBundle\Controller\ApiFilesController as VideosApiFilesController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests for FileMetadataReader (native PHP images + EXIF, ffprobe via symfony/process for video/audio,
 * graceful degradation when ffprobe is absent/failing/timing out) and FileManagerTrait fmInfo()/fmMeta().
 */
class FileMetadataReaderTest extends TestCase
{
    private string $tempDir;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir() . '/core-fm-meta-test-' . bin2hex(random_bytes(4));
        $this->fs->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->tempDir);
    }

    public function testReadsPngImageDimensionsAndMimeType(): void
    {
        $path = TestImages::image($this->tempDir, 'png', 320, 180);
        $reader = new FileMetadataReader('/nonexistent/ffprobe');

        $this->assertSame([
            ['label' => 'Width', 'value' => '320 px'],
            ['label' => 'Height', 'value' => '180 px'],
            ['label' => 'MIME type', 'value' => 'image/png'],
        ], $reader->read($path, 'image'));
    }

    public function testReadsJpegExifMetadata(): void
    {
        $path = $this->createJpegWithExif(640, 480);
        $reader = new FileMetadataReader('/nonexistent/ffprobe');

        $items = $this->indexByLabel($reader->read($path, 'image'));

        $this->assertSame('640 px', $items['Width']);
        $this->assertSame('480 px', $items['Height']);
        $this->assertSame('image/jpeg', $items['MIME type']);
        $this->assertSame('2025-06-14 18:30:00', $items['Taken']);
        $this->assertSame('Canon EOS R6', $items['Camera']);
        $this->assertSame('f/2.8', $items['Aperture']);
        $this->assertSame('1/250 s', $items['Exposure']);
        $this->assertSame('800', $items['ISO']);
        $this->assertSame('50 mm', $items['Focal length']);
    }

    public function testCorruptImageAndSvgWithoutDimensionsReturnEmptyWithoutError(): void
    {
        $svg = $this->tempDir . '/vector.svg';
        $this->fs->dumpFile($svg, '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $corrupt = $this->tempDir . '/broken.jpg';
        $this->fs->dumpFile($corrupt, 'not a jpeg');

        $reader = new FileMetadataReader('/nonexistent/ffprobe');

        $this->assertSame([], $reader->read($svg, 'image'));
        $this->assertSame([], $reader->read($corrupt, 'image'));
    }

    public function testReadsVideoMetadataViaFfprobeProcess(): void
    {
        $videoFile = $this->tempDir . '/Re:Zero Episode 01.mkv';
        $this->fs->dumpFile($videoFile, 'stub');
        $argsLog = $this->tempDir . '/ffprobe-args.log';

        $payload = json_encode([
            'streams' => [
                // Attached cover art must be skipped in favour of the real video stream
                [
                    'codec_type' => 'video',
                    'codec_name' => 'mjpeg',
                    'width' => 600,
                    'height' => 900,
                    'disposition' => ['attached_pic' => 1],
                ],
                [
                    'codec_type' => 'video',
                    'codec_name' => 'hevc',
                    'width' => 1920,
                    'height' => 1080,
                    'avg_frame_rate' => '24000/1001',
                    'r_frame_rate' => '24000/1001',
                    'disposition' => ['attached_pic' => 0],
                ],
                [
                    'codec_type' => 'audio',
                    'codec_name' => 'aac',
                    'channels' => 2,
                    'channel_layout' => 'stereo',
                    'tags' => ['language' => 'jpn'],
                ],
                [
                    'codec_type' => 'audio',
                    'codec_name' => 'ac3',
                    'channels' => 6,
                    'channel_layout' => '5.1(side)',
                    'tags' => ['language' => 'ita'],
                ],
                [
                    'codec_type' => 'subtitle',
                    'codec_name' => 'ass',
                    'tags' => ['language' => 'ita', 'title' => 'Italian'],
                ],
                [
                    'codec_type' => 'subtitle',
                    'codec_name' => 'subrip',
                    'tags' => ['language' => 'eng'],
                ],
                [
                    'codec_type' => 'subtitle',
                    'codec_name' => 'subrip',
                    'tags' => ['language' => 'eng'],
                ],
            ],
            'format' => [
                'duration' => '1452.4',
                'bit_rate' => '4250000',
                'tags' => [
                    'TITLE' => 'The End of the Beginning',
                    'creation_time' => '2025-03-10T12:00:00.000000Z',
                    'genre' => 'Anime',
                    'comment' => '10-bit encode',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $fakeFfprobe = $this->createFakeFfprobe(sprintf(
            "printf '%%s\\n' \"\$@\" > %s\ncat <<'JSON'\n%s\nJSON\n",
            escapeshellarg($argsLog),
            $payload,
        ));

        $reader = new FileMetadataReader($fakeFfprobe);
        $this->assertTrue($reader->isMediaProbeAvailable());
        $this->assertSame(['audio' => true, 'image' => true, 'video' => true], $reader->supportedTypes());

        $items = $this->indexByLabel($reader->read($videoFile, 'video'));

        $this->assertSame('The End of the Beginning', $items['Title']);
        $this->assertSame('24:12', $items['Duration']);
        $this->assertSame('1920 × 1080', $items['Resolution']);
        $this->assertSame('HEVC', $items['Video codec']);
        $this->assertSame('23.98 fps', $items['Frame rate']);
        $this->assertSame('4.25 Mbps', $items['Bitrate']);
        $this->assertSame(['jpn (AAC Stereo)', 'ita (AC3 5.1)'], $items['Audio']);
        $this->assertSame(['ita — Italian', 'eng (SUBRIP)', 'eng (SUBRIP) #2'], $items['Subtitles']);
        $this->assertSame('Anime', $items['Genre']);
        $this->assertSame('2025-03-10', $items['Date']);
        $this->assertSame('10-bit encode', $items['Comment']);

        $recordedArgs = explode("\n", trim((string) file_get_contents($argsLog)));
        $this->assertSame(
            ['-v', 'quiet', '-print_format', 'json', '-show_format', '-show_streams', '-i', realpath($videoFile)],
            $recordedArgs,
        );
    }

    public function testReadsAudioMetadataFromFormatAndStreamTags(): void
    {
        $audioFile = $this->tempDir . '/track.ogg';
        $this->fs->dumpFile($audioFile, 'stub');

        // Vorbis/Opus files store tags on the audio stream rather than format
        $payload = json_encode([
            'streams' => [
                [
                    'codec_type' => 'audio',
                    'codec_name' => 'opus',
                    'sample_rate' => '48000',
                    'channels' => 2,
                    'channel_layout' => 'stereo',
                    'tags' => [
                        'TITLE' => 'Opening Theme',
                        'ARTIST' => 'Composer Name',
                        'ALBUM' => 'Original Soundtrack',
                        'TRACK' => '01/12',
                        'DATE' => '2024',
                        'GENRE' => 'Soundtrack',
                    ],
                ],
            ],
            'format' => [
                'duration' => '215.2',
                'bit_rate' => '192000',
            ],
        ], JSON_THROW_ON_ERROR);

        $fakeFfprobe = $this->createFakeFfprobe("cat <<'JSON'\n{$payload}\nJSON\n");
        $reader = new FileMetadataReader($fakeFfprobe);

        $items = $this->indexByLabel($reader->read($audioFile, 'audio'));

        $this->assertSame('Opening Theme', $items['Title']);
        $this->assertSame('Composer Name', $items['Artist']);
        $this->assertSame('Original Soundtrack', $items['Album']);
        $this->assertSame('01/12', $items['Track']);
        $this->assertSame('2024', $items['Date']);
        $this->assertSame('Soundtrack', $items['Genre']);
        $this->assertSame('3:35', $items['Duration']);
        $this->assertSame('OPUS', $items['Audio codec']);
        $this->assertSame('192 kbps', $items['Bitrate']);
        $this->assertSame('48 kHz', $items['Sample rate']);
        $this->assertSame('Stereo', $items['Channels']);
    }

    public function testMissingFfprobeDisablesMediaFeaturesAndReturnsEmpty(): void
    {
        $videoFile = $this->tempDir . '/clip.mp4';
        $this->fs->dumpFile($videoFile, 'stub');

        $reader = new FileMetadataReader('/nonexistent/ffprobe');

        $this->assertFalse($reader->isMediaProbeAvailable());
        $this->assertSame(['audio' => false, 'image' => true, 'video' => false], $reader->supportedTypes());
        $this->assertSame([], $reader->read($videoFile, 'video'));
        $this->assertSame([], $reader->read($videoFile, 'audio'));
        $this->assertSame([], $reader->read($videoFile, 'code'));
    }

    public function testFailingInvalidJsonAndTimedOutFfprobeReturnEmptyGracefully(): void
    {
        $videoFile = $this->tempDir . '/clip.mp4';
        $this->fs->dumpFile($videoFile, 'stub');

        $failing = $this->createFakeFfprobe("echo 'boom' >&2\nexit 1\n", 'ffprobe-fail');
        $invalidJson = $this->createFakeFfprobe("echo 'not json'\n", 'ffprobe-badjson');
        $slow = $this->createFakeFfprobe("sleep 3\n", 'ffprobe-slow');

        $this->assertSame([], (new FileMetadataReader($failing))->read($videoFile, 'video'));
        $this->assertSame([], (new FileMetadataReader($invalidJson))->read($videoFile, 'video'));
        $this->assertSame([], (new FileMetadataReader($slow, timeout: 1))->read($videoFile, 'video'));
    }

    public function testGetFileTypeIsCaseInsensitive(): void
    {
        $this->assertSame('video', VideosApiFilesController::getFileType('MKV'));
        $this->assertSame('video', VideosApiFilesController::getFileType('WEBM'));
        $this->assertSame('audio', VideosApiFilesController::getFileType('FLAC'));
        $this->assertSame('audio', VideosApiFilesController::getFileType('OPUS'));
        $this->assertSame('image', VideosApiFilesController::getFileType('JPG'));
        $this->assertSame('image', VideosApiFilesController::getFileType('AVIF'));
    }

    public function testControllerFmInfoAndFmMetaUseMetadataReader(): void
    {
        $imagePath = TestImages::image($this->tempDir, 'png', 100, 50);
        $imageName = basename($imagePath);
        $this->fs->dumpFile($this->tempDir . '/clip.mp4', 'stub');

        $controller = new VideosApiFilesController($this->tempDir);
        $controller->setContainer(new Container());

        $unavailable = new FileMetadataReader('/nonexistent/ffprobe');
        $infoResponse = $controller->fmInfo(Request::create('/info', 'GET'), $unavailable);
        $this->assertSame(Response::HTTP_OK, $infoResponse->getStatusCode());
        $info = json_decode((string) $infoResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['audio' => false, 'image' => true, 'video' => false], $info['features']['meta']);

        $imageMeta = $controller->fmMeta(Request::create('/meta', 'GET', ['id' => '/' . $imageName]), $unavailable);
        $this->assertSame(Response::HTTP_OK, $imageMeta->getStatusCode());
        $this->assertSame([
            ['label' => 'Width', 'value' => '100 px'],
            ['label' => 'Height', 'value' => '50 px'],
            ['label' => 'MIME type', 'value' => 'image/png'],
        ], json_decode((string) $imageMeta->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $videoMeta = $controller->fmMeta(Request::create('/meta', 'GET', ['id' => '/clip.mp4']), $unavailable);
        $this->assertSame(Response::HTTP_OK, $videoMeta->getStatusCode());
        $this->assertSame([], json_decode((string) $videoMeta->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    private function createFakeFfprobe(string $body, string $name = 'ffprobe-fake'): string
    {
        $path = $this->tempDir . '/' . $name;
        $this->fs->dumpFile($path, "#!/bin/sh\n" . $body);
        chmod($path, 0755);

        return $path;
    }

    /**
     * @param list<array{label: string, value: string|list<string>}> $items
     *
     * @return array<string, string|list<string>>
     */
    private function indexByLabel(array $items): array
    {
        $indexed = [];
        foreach ($items as $item) {
            $this->assertArrayNotHasKey($item['label'], $indexed, sprintf('Duplicate label "%s".', $item['label']));
            $indexed[$item['label']] = $item['value'];
        }

        return $indexed;
    }

    /**
     * Builds a real JPEG with a big-endian EXIF APP1 segment containing IFD0 (Make, Model)
     * and EXIF SubIFD (DateTimeOriginal, ExposureTime, FNumber, ISOSpeedRatings, FocalLength).
     */
    private function createJpegWithExif(int $width, int $height): string
    {
        $image = new \Imagick();
        $image->newImage($width, $height, new \ImagickPixel('#3366cc'), 'jpeg');
        $jpeg = $image->getImageBlob();

        $make = "Canon\x00";
        $model = "Canon EOS R6\x00";
        $dateTime = "2025:06:14 18:30:00\x00";

        // Layout inside TIFF (offsets from start of TIFF header "MM\x00\x2A..."):
        // 0..7:   TIFF header (8 bytes)
        // 8..49:  IFD0: count(2) + 3 entries(36) + nextIFD(4) = 42 bytes
        // 50..:   IFD0 data (Make, Model) + EXIF SubIFD + EXIF data
        $makeOffset = 50;
        $modelOffset = $makeOffset + strlen($make);
        $exifIfdOffset = $modelOffset + strlen($model);
        // EXIF SubIFD: count(2) + 5 entries(60) + nextIFD(4) = 66 bytes
        $exifDataOffset = $exifIfdOffset + 66;
        $exposureOffset = $exifDataOffset;           // 8 bytes rational (1/250)
        $fnumberOffset = $exposureOffset + 8;        // 8 bytes rational (28/10)
        $dateOffset = $fnumberOffset + 8;            // 20 bytes ASCII
        $focalOffset = $dateOffset + strlen($dateTime); // 8 bytes rational (500/10)

        $ifd0 = pack('n', 3)
            . pack('nnNN', 0x010F, 2, strlen($make), $makeOffset)      // Make
            . pack('nnNN', 0x0110, 2, strlen($model), $modelOffset)    // Model
            . pack('nnNN', 0x8769, 4, 1, $exifIfdOffset)               // ExifIFDPointer
            . pack('N', 0);

        $exifIfd = pack('n', 5)
            . pack('nnNN', 0x829A, 5, 1, $exposureOffset)              // ExposureTime
            . pack('nnNN', 0x829D, 5, 1, $fnumberOffset)               // FNumber
            . pack('nnNn', 0x8827, 3, 1, 800) . "\x00\x00"             // ISOSpeedRatings = 800
            . pack('nnNN', 0x9003, 2, strlen($dateTime), $dateOffset)  // DateTimeOriginal
            . pack('nnNN', 0x920A, 5, 1, $focalOffset)                 // FocalLength
            . pack('N', 0);

        $tiff = "MM\x00\x2A" . pack('N', 8)
            . $ifd0
            . $make
            . $model
            . $exifIfd
            . pack('NN', 1, 250)      // ExposureTime = 1/250
            . pack('NN', 28, 10)      // FNumber = 2.8
            . $dateTime
            . pack('NN', 500, 10);    // FocalLength = 50

        $app1 = "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\x00\x00" . $tiff;

        $path = $this->tempDir . '/photo.jpg';
        file_put_contents($path, substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2));

        return $path;
    }
}
