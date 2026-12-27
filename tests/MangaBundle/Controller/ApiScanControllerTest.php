<?php

namespace App\Tests\MangaBundle\Controller;

use App\MangaBundle\Controller\ApiScanController;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\ScanProgress;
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
    /** @var list<array{RunCommandMessage, list<string>}> messages and their transports */
    private array $sent = [];

    public function testAScanIsQueuedOnce(): void
    {
        $progress = new ScanProgress(new ArrayAdapter());
        $controller = $this->controller($progress);
        $this->assertSame(['scan' => null], $this->json($controller->get()));

        $response = $controller->start(new MangaFolder(sys_get_temp_dir()), $this->bus());

        $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode());
        $scan = $this->json($response)['scan'];
        $this->assertSame('queued', $scan['status']);
        $this->assertSame($scan['id'], $this->json($controller->start(new MangaFolder(sys_get_temp_dir()), $this->bus()))['scan']['id']);
        $this->assertCount(1, $this->sent, 'Only one waits');
        $this->assertSame('manga:scan', $this->sent[0][0]->input);
        $this->assertFalse($this->sent[0][0]->throwOnFailure, 'Or the queue would scan again');
        $this->assertSame(['core_async'], $this->sent[0][1]);

        $progress->save(['status' => 'completed'] + $progress->start());
        $controller->start(new MangaFolder(sys_get_temp_dir()), $this->bus());
        $this->assertCount(2, $this->sent);
    }

    public function testNothingIsQueuedWithoutTheFolder(): void
    {
        $progress = new ScanProgress(new ArrayAdapter());
        foreach (['', '/nothing/here'] as $folder) {
            try {
                $this->controller($progress)->start(new MangaFolder($folder), $this->bus());
                $this->fail($folder);
            } catch (MangaException $e) {
                $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $e->getStatusCode());
            }
        }
        $this->assertSame([], $this->sent);
        $this->assertNull($progress->get());
    }

    private function controller(ScanProgress $progress): ApiScanController
    {
        $controller = new ApiScanController($progress);
        $controller->setContainer(new Container());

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
