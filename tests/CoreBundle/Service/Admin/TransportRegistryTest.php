<?php

namespace App\Tests\CoreBundle\Service\Admin;

use App\CoreBundle\Service\Admin\TransportRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

class TransportRegistryTest extends KernelTestCase
{
    private static function registry(): TransportRegistry
    {
        return self::getContainer()->get(TransportRegistry::class);
    }

    public function testMatchesTheArgumentsOfMessengerConsume(): void
    {
        $this->assertSame(['core_async'], self::registry()->match('core_async'));
        // The whole name, not a part of it
        $this->assertSame([], self::registry()->match('core'));
        $this->assertEqualsCanonicalizing(['hoyoverse', 'hoyoverse_pulls'], self::registry()->match('hoyoverse(_pulls)?'));
        $this->assertContains('scheduler_default', self::registry()->match('scheduler_.*'));
        // The value of an option, and an invalid regular expression
        $this->assertSame([], self::registry()->match('100'));
        $this->assertSame([], self::registry()->match('('));
    }

    public function testTheQueuesHoldNeitherTheFailedMessagesNorTheSchedules(): void
    {
        $queues = self::registry()->getQueueNames();

        $this->assertContains('core_async', $queues);
        $this->assertContains('anime_episode_download', $queues);
        $this->assertNotContains('core_failed', $queues);
        $this->assertNotContains('anime_episode_download_failed', $queues);
        $this->assertSame([], preg_grep('/^scheduler_/', $queues));
    }

    /**
     * MessageQueueReader finds the rows of a transport by its name. Read from the configuration files: the test
     * environment replaces some transports.
     */
    public function testTheQueueNameOfATransportIsItsName(): void
    {
        $queueNames = [];
        foreach (glob(\dirname(__DIR__, 4).'/{config/packages,src/*/config/packages}/*.yaml', GLOB_BRACE) as $file) {
            $config = Yaml::parseFile($file, Yaml::PARSE_CUSTOM_TAGS);
            foreach ($config['messenger']['transports'] ?? [] as $name => $transport) {
                $queueNames[$name] = $transport instanceof TaggedValue || is_string($transport) ? null : $transport['options']['queue_name'] ?? null;
            }
        }

        foreach (self::registry()->getQueueNames() as $name) {
            $this->assertArrayHasKey($name, $queueNames);
            $this->assertSame($name, $queueNames[$name]);
        }
    }
}
