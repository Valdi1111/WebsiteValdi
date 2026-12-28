<?php

namespace App\Tests\MangaBundle\Service\Convert;

use App\MangaBundle\Service\Convert\RarExtractor;
use App\Tests\MangaBundle\MangaFixture;

/**
 * A script in the place of `unrar`: it checks how it is called, and "extracts" a folder of the test.
 */
trait FakeUnrarTrait
{
    private MangaFixture $tools;

    /**
     * A file that only starts as a RAR archive.
     */
    private static function rar(string $text = ''): string
    {
        return "Rar!\x1A\x07\x01\x00" . $text;
    }

    /**
     * @param array<string, string> $entries what the archives hold: content by name
     * @param string                $after   shell commands that follow
     */
    private function unrar(array $entries, string $after = '', int $timeout = 10): RarExtractor
    {
        $id = bin2hex(random_bytes(4));
        mkdir($this->tools->root . "/$id");
        foreach ($entries as $name => $content) {
            $this->tools->file("$id/$name", $content);
        }
        $program = $this->tools->file("$id.sh", <<<SH
            #!/bin/sh
            [ "$1 $2 $3 $4 $5" = "x -p- -y -idq --" ] || exit 90
            head -c 4 "$6" | grep -q 'Rar!' || exit 91
            case "$7" in */) ;; *) exit 92 ;; esac
            cp -R '{$this->tools->root}/$id/.' "$7"
            $after
            SH);
        chmod($program, 0755);

        return new RarExtractor($program, $timeout);
    }
}
