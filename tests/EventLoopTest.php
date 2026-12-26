<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Exception\InvalidEventLoopException;
use CrazyGoat\WorkermanBundle\Worker\EventLoop;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Workerman\Events\Event;
use Workerman\Events\Select;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1015
 */
final class EventLoopTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function acceptedConfigs(): iterable
    {
        yield 'not set' => [[], 'auto'];
        yield 'null' => [['event_loop' => null], 'auto'];
        yield 'auto' => [['event_loop' => 'auto'], 'auto'];
        yield 'select' => [['event_loop' => 'select'], 'select'];
        yield 'event, also on a machine without ext-event' => [['event_loop' => 'event'], 'event'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('acceptedConfigs')]
    public function testConfigTreeAccepts(array $config, string $expected): void
    {
        self::assertSame($expected, $this->process($config)['event_loop']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refusedValues(): iterable
    {
        yield 'unknown' => ['fiber'];
        yield 'upper case' => ['SELECT'];
        yield 'class name' => [Select::class];
        yield 'boolean' => [true];
    }

    #[DataProvider('refusedValues')]
    public function testConfigTreeRefuses(mixed $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Allowed values: "auto", "select", "event"');

        $this->process(['event_loop' => $value]);
    }

    #[DataProvider('refusedValues')]
    public function testStartRefusesAValueFromTheEnvironment(mixed $value): void
    {
        $this->expectException(InvalidEventLoopException::class);
        $this->expectExceptionMessage('Allowed values: "auto", "select", "event"');

        EventLoop::fromConfig($value);
    }

    public function testClassOfEachValue(): void
    {
        self::assertNull(EventLoop::fromConfig(null)->workermanClass(true));
        self::assertNull(EventLoop::fromConfig('')->workermanClass(true), 'An empty env variable means auto');
        self::assertNull(EventLoop::fromConfig('auto')->workermanClass(true));
        self::assertSame(Select::class, EventLoop::fromConfig('select')->workermanClass(true));
        self::assertSame(Event::class, EventLoop::fromConfig('event')->workermanClass(true));
    }

    public function testEventWithoutTheExtensionIsRefused(): void
    {
        $this->expectException(InvalidEventLoopException::class);
        $this->expectExceptionMessage('needs the PHP extension "event" (ext-event), which is not loaded');

        EventLoop::Event->workermanClass(false);
    }

    /**
     * @param array<string, mixed> $config
     * @return mixed[]
     */
    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(new WorkermanBundle(), null, 'workerman'), [$config]);
    }
}
