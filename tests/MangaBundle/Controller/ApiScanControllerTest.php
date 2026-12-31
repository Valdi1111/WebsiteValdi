<?php

namespace App\Tests\MangaBundle\Controller;

use App\MangaBundle\Controller\ApiScanController;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\ScanProgress;
use App\MangaBundle\Service\ScanStarter;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

class ApiScanControllerTest extends TestCase
{
    private ScanProgress $progress;

    /** @var list<array{RunCommandMessage, list<string>}> messages and their transports */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->progress = new ScanProgress(new ArrayAdapter());
    }

    public function testAScanIsQueuedOnce(): void
    {
        $library = MangaFixture::library(5, sys_get_temp_dir());
        $this->assertSame(['scan' => null], $this->json($this->controller($library)->get($this->progress)));

        $response = $this->start($library);

        $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode());
        $scan = $this->json($response)['scan'];
        $this->assertSame('queued', $scan['status']);
        $this->assertSame(['scan' => $scan], $this->json($this->controller($library)->get($this->progress)));
        $this->assertSame($scan['id'], $this->json($this->start($library))['scan']['id']);
        $this->assertCount(1, $this->sent, 'Only one waits');
        $this->assertSame('manga:scan --library=5', $this->sent[0][0]->input);
        $this->assertFalse($this->sent[0][0]->throwOnFailure, 'Or the queue would scan again');
        $this->assertSame(['library_async'], $this->sent[0][1]);

        $progress = $this->progress->of($library);
        $progress->save(['status' => 'completed'] + $progress->start());
        $this->start($library);
        $this->assertCount(2, $this->sent);
    }

    public function testEachLibraryHasItsOwnScan(): void
    {
        $this->start(MangaFixture::library(5, sys_get_temp_dir()));
        $other = MangaFixture::library(6, sys_get_temp_dir());
        $this->assertSame(['scan' => null], $this->json($this->controller($other)->get($this->progress)));

        $this->start($other);

        $this->assertSame(['manga:scan --library=5', 'manga:scan --library=6'], array_map(static fn (array $sent): string => $sent[0]->input, $this->sent));
    }

    public function testNothingIsQueuedWithoutTheFolder(): void
    {
        $library = MangaFixture::library(folder: '/nothing/here');
        try {
            $this->start($library);
            $this->fail();
        } catch (MangaException $e) {
            $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $e->getStatusCode());
        }
        $this->assertSame([], $this->sent);
        $this->assertNull($this->progress->of($library)->get());
    }

    private function start(Library $library): Response
    {
        return $this->controller($library)->start(new MangaFolder(), new ScanStarter($this->progress, $this->bus()));
    }

    private function controller(Library $library): ApiScanController
    {
        $controller = new ApiScanController();
        $controller->setContainer(new Container());
        $controller->setLibrary($library);

        return $controller;
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message, array $stamps): Envelope {
            $transports = array_find($stamps, static fn (object $stamp): bool => $stamp instanceof TransportNamesStamp);
            $this->sent[] = [$message, $transports->getTransportNames()];

            return new Envelope($message, $stamps);
        });

        return $bus;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
