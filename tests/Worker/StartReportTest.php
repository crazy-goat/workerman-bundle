<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\StartReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StartReportTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, int, string}>
     */
    public static function reports(): iterable
    {
        yield 'started' => [StartReport::STARTED . "\n", false, 0, ''];
        yield 'failed' => ["RuntimeException: no\n", false, 1, "Workerman did not start: RuntimeException: no\n"];
        yield 'ended' => ['', true, 1, "Workerman did not start: the server process ended before it was ready. Read /log\n"];
        yield 'limit' => ['', false, 1, "The server did not report its start within 0 seconds. It can still start: run \"status\" and read /log\n"];
    }

    #[DataProvider('reports')]
    public function testTheExitCodeAndTheMessageFollowTheReport(string $sent, bool $closed, int $code, string $message): void
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$report, $channel] = $pair;
        fwrite($channel, $sent);
        if ($closed) {
            fclose($channel);
        }
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($errors);

        self::assertSame($code, StartReport::exitCode($report, 0.2, '/log', $errors));

        rewind($errors);
        self::assertSame($message, stream_get_contents($errors));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function passwords(): iterable
    {
        yield 'url' => ['mysql://app:topsecret@db/x', 'mysql://***@db/x'];
        yield 'url with an at sign' => ['mysql://app:top@secret@db/x', 'mysql://***@db/x'];
        yield 'url with a slash' => ['postgres://u:pa/ss@db/x', 'postgres://***@db/x'];
        yield 'url without a scheme' => ['cannot reach app:topsecret@cache:6379', 'cannot reach ***@cache:6379'];
        yield 'dsn' => ['pgsql:host=db;password=topsecret;port=1', 'pgsql:host=db;password=***;port=1'];
        yield 'colon' => ['password: topsecret', 'password: ***'];
        yield 'json' => ['{"password":"topsecret"}', '{"password":"***"}'];
        yield 'escaped json' => ['{\"password\": \"top secret\"}', '{\"password\": \"***\"}'];
        yield 'array' => ["'client_secret' => 'topsecret'", "'client_secret' => '***'"];
        yield 'query' => ['/v1?api_key=topsecret&x=1', '/v1?api_key=***&x=1'];
        yield 'token' => ['access_token=topsecret', 'access_token=***'];
        yield 'access key' => ['AWS_SECRET_ACCESS_KEY=topsecret', 'AWS_SECRET_ACCESS_KEY=***'];
        yield 'bearer header' => ['Authorization: Bearer topsecret', 'Authorization: Bearer ***'];
        yield 'basic header' => ['authorization: Basic dG9wc2VjcmV0', 'authorization: Basic ***'];
        yield 'bearer alone' => ['rejected Bearer topsecret123', 'rejected Bearer ***'];
    }

    #[DataProvider('passwords')]
    public function testThePasswordIsHidden(string $text, string $expected): void
    {
        self::assertSame($expected, StartReport::hidePasswords($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function harmlessTexts(): iterable
    {
        yield 'class' => ['Class "App\Security\TokenStorage::class" not found'];
        yield 'word' => ['Argument #1 passed: int'];
        yield 'url' => ['cannot reach tcp://127.0.0.1:80'];
    }

    #[DataProvider('harmlessTexts')]
    public function testOtherTextStays(string $text): void
    {
        self::assertSame($text, StartReport::hidePasswords($text));
    }

    public function testTheReasonKeepsTheClassTheFileAndTheLine(): void
    {
        $failure = new \RuntimeException("failed,\npassword=topsecret");

        self::assertSame(
            sprintf('RuntimeException: failed, password=*** in %s:%d', __FILE__, $failure->getLine()),
            StartReport::describe($failure),
        );
    }

    public function testAReportToAClosedReaderDoesNotEndTheProcess(): void
    {
        $code = <<<'PHP'
            require $argv[1];
            pcntl_signal(SIGPIPE, SIG_DFL);
            [$report, $channel] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            fclose($report);
            CrazyGoat\WorkermanBundle\Worker\StartReport::send($channel, 'started');
            echo pcntl_signal_get_handler(SIGPIPE) === SIG_DFL ? 'alive, restored' : 'alive';
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        self::assertSame('alive, restored', $output);
    }
}
