<?php

namespace App\Tests\BooksBundle\Message;

use App\BooksBundle\Message\RunEpubCheckMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * An EPUBCheck run goes to the "books_editor" queue (#[AsMessage], README §6.13), the one its worker consumes, and is
 * not handled in the web request. The test environment keeps that queue in memory.
 */
class RunEpubCheckMessageRoutingTest extends KernelTestCase
{
    public function testARunIsSentToTheBooksEditorQueue(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $transport = $container->get('messenger.transport.books_editor');
        $this->assertInstanceOf(InMemoryTransport::class, $transport);

        $container->get(MessageBusInterface::class)->dispatch(new RunEpubCheckMessage(5, 'abc123'));

        $this->assertCount(1, $transport->getSent());
        $this->assertEquals(new RunEpubCheckMessage(5, 'abc123'), $transport->getSent()[0]->getMessage());
    }
}
