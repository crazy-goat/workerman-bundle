<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Exception\InvalidCronExpressionException;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\CronExpressionTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\DateTimeTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\JitterTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\PeriodicalTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\TriggerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(\CrazyGoat\WorkermanBundle\Scheduler\Trigger\TriggerFactory::class)]
final class TriggerFactoryTest extends TestCase
{
    public function testCreateFromInteger(): void
    {
        $trigger = TriggerFactory::create(60);

        $this->assertInstanceOf(PeriodicalTrigger::class, $trigger);
    }

    public function testNumericStringIsReadAsSeconds(): void
    {
        $trigger = TriggerFactory::create('60');

        $this->assertInstanceOf(PeriodicalTrigger::class, $trigger);
        $this->assertSame((string) TriggerFactory::create(60), (string) $trigger);

        $now = new \DateTimeImmutable('2026-01-01 00:00:00');
        $this->assertEquals($now->modify('+60 seconds'), $trigger->getNextRunDate($now));
    }

    public function testNumericStringWithJitterIsReadAsSeconds(): void
    {
        $this->assertInstanceOf(JitterTrigger::class, TriggerFactory::create('60', 5));
    }

    public function testCreateFromIso8601DateTime(): void
    {
        $trigger = TriggerFactory::create('2024-12-25T10:00:00+00:00');

        $this->assertInstanceOf(DateTimeTrigger::class, $trigger);

        $now = new \DateTimeImmutable('2024-12-20 12:00:00');
        $nextRun = $trigger->getNextRunDate($now);
        $this->assertInstanceOf(\DateTimeImmutable::class, $nextRun);
        $this->assertSame('2024-12-25 10:00:00', $nextRun->format('Y-m-d H:i:s'));
    }

    public function testCreateFromCronExpressionFiveParts(): void
    {
        $trigger = TriggerFactory::create('* * * * *');

        $this->assertInstanceOf(CronExpressionTrigger::class, $trigger);
    }

    public function testCreateFromCronExpressionWithAtPrefix(): void
    {
        $trigger = TriggerFactory::create('@daily');

        $this->assertInstanceOf(CronExpressionTrigger::class, $trigger);
    }

    public function testCreateFromIso8601Duration(): void
    {
        $trigger = TriggerFactory::create('PT1H');

        $this->assertInstanceOf(PeriodicalTrigger::class, $trigger);
    }

    public function testCreateFromRelativeDateString(): void
    {
        $trigger = TriggerFactory::create('+1 hour');

        $this->assertInstanceOf(PeriodicalTrigger::class, $trigger);
    }

    public function testCreateFromDateInterval(): void
    {
        $interval = new \DateInterval('PT30M');
        $trigger = TriggerFactory::create($interval);

        $this->assertInstanceOf(PeriodicalTrigger::class, $trigger);
    }

    public function testCreateFromDateTimeImmutable(): void
    {
        $dateTime = new \DateTimeImmutable('2024-12-25 10:00:00');
        $trigger = TriggerFactory::create($dateTime);

        $this->assertInstanceOf(DateTimeTrigger::class, $trigger);
    }

    public function testCreateWithJitter(): void
    {
        $trigger = TriggerFactory::create(60, 5);

        $this->assertInstanceOf(JitterTrigger::class, $trigger);
    }

    public function testCreateWithoutJitterReturnsBaseTrigger(): void
    {
        $trigger = TriggerFactory::create(60, 0);

        $this->assertInstanceOf(PeriodicalTrigger::class, $trigger);
    }

    #[DataProvider('cronExpressionProvider')]
    public function testCronExpressionDetection(string $expression): void
    {
        $trigger = TriggerFactory::create($expression);

        $this->assertInstanceOf(
            CronExpressionTrigger::class,
            $trigger,
            "Expression '{$expression}' should be detected as cron expression",
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cronExpressionProvider(): array
    {
        return [
            'every minute' => ['* * * * *'],
            'every hour' => ['0 * * * *'],
            'daily at midnight' => ['0 0 * * *'],
            'weekly' => ['0 0 * * 0'],
            'monthly' => ['0 0 1 * *'],
            'complex' => ['*/5 9-17 * * 1-5'],
            'with @yearly' => ['@yearly'],
            'with @monthly' => ['@monthly'],
            'with @weekly' => ['@weekly'],
            'with @daily' => ['@daily'],
            'with @hourly' => ['@hourly'],
            'minute 0 hour 0 day 1 month 1 weekday Monday (no asterisks)' => ['0 0 1 1 1'],
        ];
    }

    public function testSixFieldsThatAreNoIntervalAreReadAsACronExpression(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid cron expression "1 2 3 4 5 6"');

        TriggerFactory::create('1 2 3 4 5 6');
    }

    public function testInvalidCronExpressionThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid interval');

        TriggerFactory::create('* * * *');
    }

    public function testInvalidIso8601StringFallsThroughToPeriodicalAndThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid interval');

        TriggerFactory::create('not-a-date-or-interval');
    }

    public function testZeroIntervalThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid interval');

        TriggerFactory::create(0);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function wrongCronExpressions(): iterable
    {
        yield 'five fields' => ['61 * * * *'];
        yield 'six fields' => ['* * * * * nope'];
    }

    #[DataProvider('wrongCronExpressions')]
    public function testAWrongCronExpressionIsNamed(string $expression): void
    {
        $this->expectException(InvalidCronExpressionException::class);
        $this->expectExceptionMessage(sprintf('Invalid cron expression "%s"', $expression));

        TriggerFactory::create($expression);
    }

    public function testAnIntervalOfSixWordsStaysAnInterval(): void
    {
        $this->assertInstanceOf(PeriodicalTrigger::class, TriggerFactory::create('1 day 2 hours 3 minutes'));
    }

    public function testAMissingCronPackageIsNamed(): void
    {
        $code = <<<'PHP'
            $loader = require $argv[1];
            $loader->setPsr4('Cron\\', []);
            try {
                CrazyGoat\WorkermanBundle\Scheduler\Trigger\TriggerFactory::create('*/5 * * * *');
            } catch (InvalidArgumentException $e) {
                echo $e::class, ': ', $e->getMessage();
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $code, '--', \dirname(__DIR__) . '/vendor/autoload.php'],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $this->assertStringContainsString('InvalidCronExpressionException: Cannot use the cron expression "*/5 * * * *"', $output);
        $this->assertStringContainsString('"dragonmantank/cron-expression" is not installed', $output);
    }
}
