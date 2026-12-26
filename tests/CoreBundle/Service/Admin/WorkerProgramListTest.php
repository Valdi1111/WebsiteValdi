<?php

namespace App\Tests\CoreBundle\Service\Admin;

use App\CoreBundle\Model\Admin\WorkerProgram;
use App\CoreBundle\Service\Admin\TransportRegistry;
use App\CoreBundle\Service\Admin\WorkerProgramList;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

class WorkerProgramListTest extends KernelTestCase
{
    public function testReadsTheProgramsWithTheRulesOfTheSetupScript(): void
    {
        $file = new Filesystem()->tempnam(sys_get_temp_dir(), 'programs');
        // Windows line endings, comments, spaces around the fields, missing last fields, no newline at the end
        file_put_contents($file, implode("\r\n", [
            '# type|name|queue|options|numprocs',
            '',
            'node|node-services|||',
            ' messenger | core | core_async | --limit=100 | 3',
            '  # messenger|disabled|core_chat||',
            'messenger-multi|chat|core_chat|--limit=100| 2 ',
            "messenger|games|elementagames  perfectworld\thoyoverse",
            'messenger-download|anime|anime_episode_download|--limit=1|6',
            'scheduler|all|scheduler_.*|--time-limit=86400|',
        ]));

        try {
            $programs = new WorkerProgramList($file)->getPrograms();
        } finally {
            unlink($file);
        }

        $this->assertEquals([
            // Its template runs one process, whatever the last field says
            new WorkerProgram('website-messenger-core', ['core_async'], 1),
            new WorkerProgram('website-messenger-chat', ['core_chat'], 2),
            new WorkerProgram('website-messenger-games', ['elementagames', 'perfectworld', 'hoyoverse'], 1),
            new WorkerProgram('website-messenger-anime', ['anime_episode_download'], 6),
            new WorkerProgram('website-scheduler-all', ['scheduler_.*'], 1),
        ], $programs);
    }

    /**
     * The background jobs page pairs a process with its program by the queues they read, so two programs cannot read the
     * same one. A queue without a program would never be read on the server.
     */
    public function testOneProgramReadsEachTransport(): void
    {
        $transports = self::getContainer()->get(TransportRegistry::class);
        $programsByTransport = array_fill_keys($transports->getQueueNames(), []);
        foreach (self::getContainer()->get(WorkerProgramList::class)->getPrograms() as $program) {
            foreach ($program->receivers as $receiver) {
                $names = $transports->match($receiver);
                $this->assertNotSame([], $names, sprintf('"%s" of %s is not a transport.', $receiver, $program->name));
                foreach ($names as $name) {
                    $programsByTransport[$name][] = $program->name;
                }
            }
        }

        $this->assertContains('website-scheduler-all', $programsByTransport['scheduler_default']);
        foreach ($programsByTransport as $transport => $programs) {
            $this->assertCount(1, $programs, sprintf('Programs that read "%s": %s.', $transport, implode(', ', $programs)));
        }
    }
}
