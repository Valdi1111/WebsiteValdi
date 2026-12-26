<?php

namespace App\CoreBundle\Model\Admin;

use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A running messenger:consume process, read by WorkerProcessReader.
 */
final readonly class WorkerProcessView
{
    /**
     * @param list<string> $receivers arguments of messenger:consume that are not options, as written
     * @param int          $memory    resident memory, in bytes
     * @param bool         $outdated  started before the last deploy: it runs the code of before
     */
    public function __construct(
        #[Ignore]
        public array $receivers,
        public int $pid,
        public \DateTimeImmutable $startedAt,
        public int $memory,
        public bool $outdated,
    ) {
    }
}
