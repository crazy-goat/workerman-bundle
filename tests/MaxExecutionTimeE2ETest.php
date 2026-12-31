<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/919
 */
#[Group('e2e')]
final class MaxExecutionTimeE2ETest extends WorkerTimeTestCase
{
    public function testRequestsInTimeKeepTheWorker(): void
    {
        $first = $this->start(['max_execution_time' => 2]);

        self::assertStringContainsString("\r\n\r\n$first", $this->exchange('/pid?ms=1200'));
        self::assertStringContainsString("\r\n\r\n$first", $this->exchange('/pid?ms=1200'));
        \usleep(2_500_000);

        self::assertStringContainsString("\r\n\r\n$first", $this->exchange('/pid'), 'The alarm does not fire in the event loop');
        self::assertSame([$first], $this->workers());
        self::assertStringNotContainsString('max_execution_time', $this->log());
    }

    #[TestWith(['/sleeping'])]
    #[TestWith(['/catching'])]
    #[TestWith(['/looping'])]
    #[TestWith(['/fiber'])]
    #[TestWith(['/locked'])]
    public function testSlowRequestGets503AndANewWorker(string $path): void
    {
        $lock = \fopen($this->dir . '/lock', 'c');
        self::assertIsResource($lock);
        \flock($lock, \LOCK_EX);
        $first = $this->start(['max_execution_time' => 1]);

        $response = $this->exchange($path . '?token=secret-value');

        self::assertStringStartsWith('HTTP/1.1 503 ', $response, $this->log());
        $this->waitForWorkers(2);
        self::assertStringContainsString("max_execution_time of 1 s exceeded by GET $path; worker 0 stops. Trace: ", $this->log());
        self::assertStringContainsString('Fixtures/WorkerTimeKernel.php:', $this->log());
        self::assertStringNotContainsString('secret-value', $this->log());
        self::assertStringNotContainsString("\r\n\r\n$first", $this->exchange('/pid'));
        \fclose($lock);
    }

    public function testTheAnswerOfARequestThatTheLimitEndsHasTheRequestId(): void
    {
        $this->start(['max_execution_time' => 1, 'request_id' => true]);

        $response = $this->exchange('/sleeping');

        self::assertStringStartsWith('HTTP/1.1 503 ', $response, $this->log());
        self::assertMatchesRegularExpression('/^X-Request-Id: [0-9a-f]{32}\r$/m', $response);
    }

    public function testAShutdownThatHangsIsKilled(): void
    {
        $this->start(['max_execution_time' => 1]);

        self::assertStringStartsWith('HTTP/1.1 503 ', $this->exchange('/hanging'));
        $this->waitForWorkers(2);
    }

    public function testPipelinedRequestsGetNoWrongAnswer(): void
    {
        $first = $this->start(['max_execution_time' => 1]);

        $response = $this->exchange('/pid', '/sleeping', '/pid');

        self::assertSame(2, \substr_count($response, 'HTTP/1.1 '), $response);
        self::assertStringStartsWith('HTTP/1.1 200 ', $response);
        self::assertStringContainsString("\r\n\r\n{$first}HTTP/1.1 503 ", $response);
    }

    public function testALostSignalEndsTheWorkerAfterTheFullResponse(): void
    {
        $this->start(['max_execution_time' => 1]);

        $response = $this->exchange('/blocked', '/pid');

        self::assertStringStartsWith('HTTP/1.1 200 ', $response);
        self::assertSame(1, \substr_count($response, 'HTTP/1.1 '), 'The next request gets no answer');
        self::assertStringEndsWith("\r\n\r\n" . \str_repeat('x', 500_000), $response);
        $this->waitForWorkers(2);
        self::assertStringContainsString('exceeded by GET /blocked; worker 0 stops. Trace: none, the request has ended', $this->log());
    }

    public function testResponsesThatWaitAreWrittenBeforeTheWorkerExits(): void
    {
        $this->start(['max_execution_time' => 1]);

        $response = $this->exchange('/pid?size=500000', '/sleeping');

        self::assertStringContainsString("\r\n\r\n" . \str_repeat('x', 500_000) . 'HTTP/1.1 503 ', $response);
    }

    public function testRepeatedExpiriesMakeTheRestartDelayGrow(): void
    {
        $this->start(['max_execution_time' => 1, 'restart' => ['delay' => 1]]);

        foreach ([1, 2] as $delay) {
            self::assertStringStartsWith('HTTP/1.1 503 ', $this->exchange('/sleeping'));
            $expired = \microtime(true);
            $this->waitForWorkers($delay + 1);
            self::assertGreaterThan($delay - 0.2, \microtime(true) - $expired);
        }
    }

    public function testAnExpiryOfAHealthyWorkerCausesNoDelay(): void
    {
        $this->start(['max_execution_time' => 1, 'restart' => ['delay' => 30, 'healthy_after' => 1]]);
        \usleep(2_100_000);

        self::assertStringStartsWith('HTTP/1.1 503 ', $this->exchange('/sleeping'));
        $this->waitForWorkers(2);
    }

    public function testStartedStreamIsCutWithoutASecondStatus(): void
    {
        $this->start(['max_execution_time' => 1]);

        $response = $this->exchange('/stream');

        self::assertStringStartsWith('HTTP/1.1 200 ', $response);
        self::assertStringContainsString('first', $response);
        self::assertStringNotContainsString('503', $response);
        self::assertStringEndsNotWith("0\r\n\r\n", $response);
        $this->waitForWorkers(2);
    }

    public function testSlowTerminateKeepsTheSentResponse(): void
    {
        $first = $this->start(['max_execution_time' => '%env(int:WMB_TEST_ONE_SECOND)%']);

        $response = $this->exchange('/terminate');

        self::assertStringStartsWith('HTTP/1.1 200 ', $response);
        self::assertStringEndsWith("\r\n\r\n$first", $response);
        $this->waitForWorkers(2);
    }

    public function testReloadDuringARequestWaitsForTheResponse(): void
    {
        $this->start(['max_execution_time' => 10]);

        $response = $this->exchange('/reload');

        self::assertStringStartsWith('HTTP/1.1 200 ', $response);
        self::assertStringEndsWith('reloading', $response);
        $this->waitForWorkers(2);
    }
}
