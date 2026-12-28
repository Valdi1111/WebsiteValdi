<?php

namespace App\Tests\CoreBundle\ReleaseNotes;

use App\CoreBundle\DependencyInjection\AppVersion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

class AppVersionTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/app-version-'.bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->folder);
        $this->git('init', '--quiet');
        $this->commit();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    public function testIsTheTagOfTheCheckedOutCommit(): void
    {
        $this->git('tag', 'v2.17.0');
        $this->commit();
        $this->git('tag', 'v2.18.0');

        $this->assertSame('v2.18.0', AppVersion::read($this->folder));
    }

    public function testIsTheLastTagWhenTheBranchWentOn(): void
    {
        $this->git('tag', 'v2.18.0');
        $this->commit();

        $this->assertSame('v2.18.0', AppVersion::read($this->folder));
    }

    public function testIsNullWithoutTags(): void
    {
        $this->assertNull(AppVersion::read($this->folder));
    }

    private function commit(): void
    {
        $this->git('commit', '--quiet', '--allow-empty', '--message=Test');
    }

    private function git(string ...$arguments): void
    {
        (new Process(
            ['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false', ...$arguments],
            $this->folder,
        ))->mustRun();
    }
}
