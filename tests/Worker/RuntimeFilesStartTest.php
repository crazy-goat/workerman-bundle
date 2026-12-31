<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\MasterFingerprint;
use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Test\CleansUpOnSignal;
use CrazyGoat\WorkermanBundle\Test\Fixtures\RuntimeFilesTask;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[Group('e2e')]
final class RuntimeFilesStartTest extends TestCase
{
    use CleansUpOnSignal;

    private const FILES = ['workerman.pid', 'workerman.log', 'stdout.log'];

    private static string $project = '';

    private string $dir = '';

    private string $run = '';

    private string $user = '';

    private int $port = 0;

    private int $umask = 0;

    private string $pidFile = 'workerman.pid';

    private string $extra = '';

    private string $logs = '';

    private string $listen = '';

    private ?int $logMax = null;

    public static function tearDownAfterClass(): void
    {
        if (self::$project !== '') {
            exec('rm -rf ' . escapeshellarg(self::$project));
            self::$project = '';
        }
    }

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->umask = umask(0022);
        $this->dir = sys_get_temp_dir() . '/runtime-files-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0755);
        chmod($this->dir, 0755);
        $this->run = $this->dir . '/run';
        $this->logs = '';
        $this->listen = '';

        $probe = stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($probe);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        umask($this->umask);
        $this->restoreSignalHandlers();
    }

    private function cleanUp(): void
    {
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }
        if (is_file($this->run . '/' . $this->pidFile)) {
            $this->console(['stop']);
        }
        $this->killServers();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function killServers(): void
    {
        $script = preg_quote($this->project() . '/tests/Fixtures/runtime_files_', '~') . '(?:app|console)\.php';
        $server = sprintf('~^(?:WorkerMan: master process +start_file=%s|\S*php\S* %1$s |WorkerMan: worker process .*127\.0\.0\.1:%d\b)~', $script, $this->port);
        exec('ps -ww -A -o pgid=,command=', $processes);
        foreach ($processes as $process) {
            [$group, $command] = explode(' ', trim($process), 2) + [1 => ''];
            if ((int) $group > 1 && (int) $group !== posix_getpgrp() && preg_match($server, ltrim($command)) === 1) {
                posix_kill(-(int) $group, SIGKILL);
            }
        }
    }

    public function testCleanUpLeavesNoServerWhenThePidFileIsGone(): void
    {
        mkdir($this->run, 0700);
        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);
        $worker = (int) $this->waitForAnotherWorker('');
        $master = (int) file_get_contents($this->run . '/workerman.pid');
        unlink($this->run . '/workerman.pid');

        $this->cleanUp();

        self::assertTrue(Wait::until(static fn(): bool => !posix_kill($master, 0) && !posix_kill($worker, 0), 10));
    }

    public function testADaemonOfAnOrdinaryStartMakesNoWorldWritableFile(): void
    {
        mkdir($this->run, 0700);

        $this->assertServerRuns();
    }

    public function testStatusKeepsAPidFileWithoutTheSuffix(): void
    {
        mkdir($this->run, 0700);
        $this->pidFile = 'app';

        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);
        $worker = $this->waitForAnotherWorker('');
        $master = (string) file_get_contents($this->run . '/app');

        [, $status] = $this->console(['status']);

        self::assertMatchesRegularExpression('/^' . $worker . '\t/m', $status, $this->log());
        self::assertSame($master, @file_get_contents($this->run . '/app'));
        [$code, $output] = $this->console(['stop']);
        self::assertSame(0, $code, $output);
    }

    #[TestWith(['owned by the worker user'])]
    #[TestWith(['owned by root'])]
    #[TestWith(['sticky'])]
    #[TestWith(['group writable'])]
    #[TestWith(['behind a link of root'])]
    #[TestWith(['behind a link of the worker user'])]
    #[TestWith(['behind a link of a deploy user'])]
    public function testRootServesStatusReloadAndRestartWithoutWorldWritableFiles(string $layout): void
    {
        $this->needRoot();
        $release = $this->dir . '/releases/1';
        mkdir($release . '/run', 0755, true);
        match ($layout) {
            'owned by the worker user' => $this->own($release . '/run', 'nobody'),
            'owned by root' => null,
            'sticky' => chmod($release . '/run', 01777),
            'group writable' => chgrp($release . '/run', $this->groupOf('nobody')) && chmod($release . '/run', 0775),
            default => $this->own($release . '/run', 'nobody'),
        };
        if (str_starts_with($layout, 'behind')) {
            symlink($release, $this->dir . '/current');
            $owner = ['behind a link of root' => 'root', 'behind a link of the worker user' => 'nobody'][$layout] ?? 'daemon';
            lchown($this->dir . '/current', $owner);
            if ($owner !== 'root') {
                $this->own($release, $owner);
                $this->own($this->dir . '/releases', $owner);
            }
            $this->run = $this->dir . '/current/run';
        } else {
            $this->run = $release . '/run';
        }
        $this->user = 'nobody';

        $this->assertServerRuns();
    }

    public function testRootReplacesWorldWritableFilesOfAnEarlierStart(): void
    {
        $this->needRoot();
        mkdir($this->run, 0755);
        foreach (['workerman.log', 'stdout.log'] as $name) {
            file_put_contents($this->run . '/' . $name, "EARLIER\n");
            chmod($this->run . '/' . $name, 0666);
        }
        $this->own($this->run, 'nobody');
        $this->user = 'nobody';

        $this->assertServerRuns();

        self::assertStringContainsString('EARLIER', (string) file_get_contents($this->run . '/workerman.log'));
    }

    #[TestWith(['pipe'])]
    #[TestWith(['hard link'])]
    #[TestWith(['dangling link'])]
    public function testRootStartsOverAnUnusableEntryAndKeepsTheTarget(string $entry): void
    {
        $this->needRoot();
        mkdir($this->run, 0755);
        foreach (self::FILES as $name) {
            $target = $this->dir . '/' . $name . '.target';
            if ($entry === 'pipe') {
                posix_mkfifo($this->run . '/' . $name, 0666);
            } else {
                if ($entry === 'hard link') {
                    file_put_contents($target, 'ORIGINAL');
                    chmod($target, 0600);
                    link($target, $this->run . '/' . $name);
                } else {
                    symlink($target, $this->run . '/' . $name);
                    lchown($this->run . '/' . $name, 'nobody');
                }
            }
        }
        $this->own($this->run, 'nobody');
        $this->user = 'nobody';

        $this->assertServerRuns();

        foreach (self::FILES as $name) {
            $target = $this->dir . '/' . $name . '.target';
            if ($entry === 'hard link') {
                self::assertSame('ORIGINAL', file_get_contents($target), $name);
            } else {
                self::assertFileDoesNotExist($target);
            }
        }
    }

    public function testRootDoesNotStartWhenItCannotUseARuntimeFile(): void
    {
        $this->needRoot();
        mkdir($this->dir . '/of-root', 0755);
        symlink($this->dir . '/of-root', $this->run);
        lchown($this->run, 'daemon');
        $this->user = 'nobody';

        [$code, $output] = $this->console(['start', '-d']);

        self::assertNotSame(0, $code, $output);
        self::assertStringContainsString('The server did not start', $output);
        self::assertSame([], glob($this->dir . '/of-root/*'));
        self::assertFalse(@stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $error, 0.5));
    }

    #[TestWith([0755, 'runs'])]
    #[TestWith([01777, 'named'])]
    public function testRootDoesNotStopATaskSilentlyForATaskFileOfAnEarlierUser(int $mode, string $outcome): void
    {
        $this->needRoot();
        mkdir($this->run, 0700);
        $this->own($this->run, $mode === 0755 ? 'nobody' : 'root');
        chmod($this->run, $mode);
        $this->user = 'nobody';
        $this->extra = 'task';
        $stale = $this->run . '/workerman.task.' . hash('xxh64', RuntimeFilesTask::class . '::__invoke') . '.pid';
        file_put_contents($stale, '999999');
        $this->own($stale, 'daemon');

        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);

        $expected = $outcome === 'runs'
            ? fn(): bool => is_file($this->run . '/task.ran')
            : fn(): bool => str_contains($this->log(), 'Remove it: ' . $stale);
        self::assertTrue(Wait::until($expected, 30), $this->log());
    }

    #[TestWith(['made by the bundle'])]
    #[TestWith(['of root'])]
    #[TestWith(['of root, with a log of an earlier start'])]
    public function testRootStartWorkersWriteTheLogAlsoAfterItIsCut(string $layout): void
    {
        $this->needRoot();
        $this->user = 'nobody';
        $this->logMax = 2000;
        $this->logs = $this->dir . '/var/log';
        if ($layout !== 'made by the bundle') {
            mkdir($this->logs, 0755, true);
        }
        if ($layout === 'of root, with a log of an earlier start') {
            file_put_contents($this->logs . '/workerman.log', "EARLIER\n");
            chmod($this->logs . '/workerman.log', 0600);
        }
        $log = $this->logs . '/workerman.log';
        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);
        $worker = $this->waitForAnotherWorker('');
        $this->assertWorkerWrote($log, $worker);
        self::assertStringContainsString('start in DAEMON mode', (string) file_get_contents($log));

        for ($reload = 0; $reload < 15; ++$reload) {
            $this->console(['reload']);
            $worker = $this->waitForAnotherWorker($worker);
            $this->assertWorkerWrote($log, $worker);
        }

        clearstatcache();
        self::assertStringNotContainsString('start in DAEMON mode', (string) file_get_contents($log), 'The log was not cut.');
        self::assertLessThan(4000, filesize($log));
        self::assertSame(0, (int) fileperms($log) & 0002);
        self::assertStringNotContainsString('Permission denied', (string) file_get_contents($this->run . '/stdout.log'));
    }

    public function testRootZeroDowntimeRestartWorkersWriteTheLog(): void
    {
        $this->needRoot();
        $this->user = 'nobody';
        $this->extra = 'reuse_port';
        $this->logs = $this->dir . '/var/log';
        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);
        $first = $this->waitForAnotherWorker('');

        [$code, $output] = $this->console(['workerman:server', 'restart', '-d', '--zero-downtime'], 'runtime_files_console.php');
        self::assertSame(0, $code, $output);

        $this->assertWorkerWrote($this->logs . '/workerman.log', $this->waitForAnotherWorker($first));
    }

    public function testRootWarnsOnceWhenTheLogDirectoryIsMissing(): void
    {
        $this->needRoot();
        $this->user = 'nobody';
        $this->logs = $this->dir . '/var/log';
        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);
        $worker = $this->waitForAnotherWorker('');
        $master = (int) file_get_contents($this->run . '/workerman.pid');
        rename($this->logs, $this->logs . '.old');

        for ($reload = 0; $reload < 2; ++$reload) {
            posix_kill($master, \SIGUSR1);
            $worker = $this->waitForAnotherWorker($worker);
        }

        self::assertDirectoryDoesNotExist($this->logs);
        self::assertSame(1, substr_count((string) file_get_contents($this->run . '/stdout.log'), 'Cannot write to the log file'), $this->log());
        [$code, $output] = $this->console(['stop']);
        self::assertSame(0, $code, $output);
    }

    public function testRootWarnsWhenTheWorkersCannotWriteTheLog(): void
    {
        $this->needRoot();
        $this->user = 'nobody';
        $this->logs = $this->dir . '/closed';
        mkdir($this->logs, 0700);
        file_put_contents($this->logs . '/workerman.log', '');

        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);

        clearstatcache();
        self::assertSame(0700, fileperms($this->logs) & 07777);
        self::assertStringContainsString('[WARN] The workers cannot write to "' . $this->logs . '/workerman.log"', (string) file_get_contents($this->logs . '/workerman.log'));
    }

    public function testStopKeepsTheSocketFileOfAnotherServer(): void
    {
        mkdir($this->run, 0700);
        $socket = $this->run . '/app.sock';
        $this->listen = 'http+unix://' . $socket;
        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);
        self::assertSame('socket', filetype($socket));
        unlink($socket);
        $other = stream_socket_server('unix://' . $socket);
        self::assertIsResource($other);

        [$code, $output] = $this->console(['stop']);

        self::assertSame(0, $code, $output);
        clearstatcache();
        self::assertFileExists($socket);
        fclose($other);
    }

    public function testStatusHasALineForAProcessThatBlocksInItsMethod(): void
    {
        mkdir($this->run, 0700);
        $this->extra = 'busy';
        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);
        $worker = $this->waitForAnotherWorker('');
        self::assertTrue(Wait::until(fn(): bool => (int) @file_get_contents($this->run . '/busy.pid') > 0, 10), $this->log());
        $busy = (int) file_get_contents($this->run . '/busy.pid');

        [$code, $output] = $this->console(['workerman:server', 'status'], 'runtime_files_console.php');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression('/^' . $worker . '\t[\d.]+M /m', $output);
        self::assertMatchesRegularExpression('/^' . $busy . '\tN\/A +none +\[Process\] \S+ +N\/A .*\[busy\]/m', $output);

        [$code, $output] = $this->console(['reload']);
        self::assertSame(0, $code, $output);
        $this->waitForAnotherWorker($worker);
        self::assertTrue(Wait::until(fn(): bool => (int) file_get_contents($this->run . '/busy.pid') !== $busy, 30), $this->log());
        $busy = (int) file_get_contents($this->run . '/busy.pid');
        [$code, $output] = $this->console(['stop']);
        self::assertSame(0, $code, $output);
        self::assertTrue(Wait::until(static fn(): bool => !posix_kill($busy, 0), 10));
    }

    public function testRootKeepsTheGroupAndTheModeOfALogOfAnotherGroup(): void
    {
        $this->needRoot();
        $this->user = 'nobody';
        $this->logs = $this->dir . '/var/log';
        mkdir($this->logs, 0755, true);
        $log = $this->logs . '/workerman.log';
        file_put_contents($log, '');
        chmod($log, 0640);
        chgrp($log, 'daemon');

        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);

        clearstatcache();
        self::assertSame($this->groupOf('daemon'), filegroup($log));
        self::assertSame(0640, fileperms($log) & 07777);
        self::assertStringContainsString('[WARN] The workers cannot write to "' . $log . '"', (string) file_get_contents($log));
    }

    #[TestWith(['runtime_files_app.php', 'stop'])]
    #[TestWith(['runtime_files_app.php', 'reload'])]
    #[TestWith(['runtime_files_console.php', 'stop'])]
    #[TestWith(['runtime_files_console.php', 'reload'])]
    public function testRootSignalsNoOtherProcessThatThePidFileNames(string $script, string $command): void
    {
        $this->needRoot();
        $this->user = 'nobody';
        mkdir($this->run, 0755);
        chown($this->run, 'nobody');
        $victim = proc_open([\PHP_BINARY, '-r', 'sleep(60);'], [], $pipes);
        self::assertIsResource($victim);
        $pid = proc_get_status($victim)['pid'];
        file_put_contents($this->run . '/workerman.pid', (string) $pid);
        file_put_contents($this->run . '/workerman.pid.fingerprint', (new MasterFingerprint($pid, MasterFingerprint::readStartTimeForPid($pid), 0))->toString());

        [$code, $output] = $this->console($script === 'runtime_files_app.php' ? [$command] : ['workerman:server', $command], $script);
        $running = proc_get_status($victim)['running'];
        proc_terminate($victim, SIGKILL);
        proc_close($victim);
        unlink($this->run . '/workerman.pid');

        self::assertTrue($running, $output);
        self::assertSame(1, $code, $output);
    }

    private function assertWorkerWrote(string $log, string $worker): void
    {
        self::assertTrue(
            Wait::until(static fn(): bool => str_contains((string) @file_get_contents($log), ' pid:' . $worker . ' [Server] files "files" started'), 10),
            @file_get_contents($log) . $this->log(),
        );
    }

    private function assertServerRuns(): void
    {
        [$code, $output] = $this->console(['start', '-d']);
        self::assertSame(0, $code, $output);
        $first = $this->waitForAnotherWorker('');
        $this->assertNoFileIsWorldWritable();

        [, $status] = $this->console(['status']);
        self::assertMatchesRegularExpression('/^' . $first . '\t/m', $status, $this->log());

        $client = stream_socket_client('tcp://127.0.0.1:' . $this->port);
        self::assertIsResource($client);
        usleep(200_000);
        [, $connections] = $this->console(['connections']);
        fclose($client);
        self::assertMatchesRegularExpression('/^' . $first . ' +\[Server\] files /m', $connections, $this->log());
        $this->assertNoFileIsWorldWritable();

        $this->console(['reload']);
        $reloaded = $this->waitForAnotherWorker($first);

        [$code, $output] = $this->console(['restart', '-d']);
        self::assertSame(0, $code, $output);
        $this->waitForAnotherWorker($reloaded);
        $this->assertNoFileIsWorldWritable();

        [$code, $output] = $this->console(['stop']);
        self::assertSame(0, $code, $output);
        self::assertTrue(Wait::until(fn(): bool => @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $error, 0.2) === false, 10));
    }

    private function assertNoFileIsWorldWritable(): void
    {
        clearstatcache();
        foreach (self::FILES as $name) {
            self::assertFileExists($this->run . '/' . $name);
        }
        foreach (glob($this->run . '/*') ?: [] as $path) {
            self::assertSame(0, (int) fileperms($path) & 0002, \sprintf('%s has the mode %o', $path, (int) fileperms($path)));
        }
    }

    private function waitForAnotherWorker(string $previous): string
    {
        $answer = '';
        self::assertTrue(Wait::until(function () use ($previous, &$answer): bool {
            $context = stream_context_create(['http' => ['timeout' => 2]]);
            $answer = (string) @file_get_contents('http://127.0.0.1:' . $this->port . '/worker', false, $context);

            return $answer !== '' && $answer !== $previous;
        }, 30), 'No new worker: ' . $this->log());

        return $answer;
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function console(array $arguments, string $script = 'runtime_files_app.php'): array
    {
        $root = $this->project();
        $output = $this->dir . '/command.log';
        file_put_contents($output, '');
        $process = proc_open(
            [\PHP_BINARY, $root . '/tests/Fixtures/' . $script, ...$arguments],
            [1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [...getenv(), 'WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE' => '1', 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_FILES_DIR' => $this->run, 'WMB_FILES_USER' => $this->user, 'WMB_FILES_PORT' => (string) $this->port, 'WMB_FILES_PID' => $this->pidFile, 'WMB_FILES_EXTRA' => $this->extra, 'WMB_FILES_LOGS' => $this->logs, 'WMB_FILES_LISTEN' => $this->listen, ...($this->logMax === null ? [] : ['WMB_FILES_LOG_MAX' => (string) $this->logMax])],
        );
        self::assertIsResource($process);
        $code = -1;
        self::assertTrue(Wait::until(static function () use ($process, &$code): bool {
            $state = proc_get_status($process);
            $code = $state['exitcode'];

            return !$state['running'];
        }, 60), 'The command did not finish: ' . $this->log());
        proc_close($process);

        return [$code, (string) file_get_contents($output)];
    }

    private function project(): string
    {
        $root = \dirname(__DIR__, 2);
        if ($this->user === '') {
            return $root;
        }

        if (self::$project === '') {
            self::$project = sys_get_temp_dir() . '/runtime-files-project-' . bin2hex(random_bytes(4));
            mkdir(self::$project . '/tests/App', 0755, true);
            foreach (['composer.json', 'vendor', 'src', 'tests/Fixtures', 'tests/App/SubprocessCoverage.php'] as $part) {
                exec('cp -R ' . escapeshellarg($root . '/' . $part) . ' ' . escapeshellarg(self::$project . '/' . $part));
            }
            exec('chmod -R a+rX ' . escapeshellarg(self::$project));
        }

        return self::$project;
    }

    private function needRoot(): void
    {
        if (posix_geteuid() !== 0 || posix_getpwnam('nobody') === false || posix_getpwnam('daemon') === false) {
            self::markTestSkipped('Needs root and the users "nobody" and "daemon".');
        }
    }

    private function own(string $path, string $user): bool
    {
        return chown($path, $user);
    }

    private function groupOf(string $user): int
    {
        $account = posix_getpwnam($user);
        self::assertNotFalse($account);

        return $account['gid'];
    }

    private function log(): string
    {
        return @file_get_contents($this->run . '/workerman.log') . @file_get_contents($this->run . '/stdout.log') . @file_get_contents($this->dir . '/command.log');
    }
}
