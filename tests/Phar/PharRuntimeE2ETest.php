<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Phar;

use CrazyGoat\WorkermanBundle\Phar\PharBuilder;
use CrazyGoat\WorkermanBundle\Test\Fixtures\phar_app\src\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1327
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1328
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1329
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1330
 */
#[Group('e2e')]
final class PharRuntimeE2ETest extends TestCase
{
    private const APP = __DIR__ . '/../Fixtures/phar_app';

    private string $dir = '';

    private int $port = 0;

    protected function setUp(): void
    {
        if ((bool) ini_get('phar.readonly')) {
            self::markTestSkipped('phar.readonly is On — cannot build PHARs.');
        }
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->dir = sys_get_temp_dir() . '/wmb1328-' . bin2hex(random_bytes(4));
        $this->port = $this->freePort();

        mkdir($this->dir . '/run', 0700, true);
        $this->copyTree(self::APP, $this->dir . '/project');
        $this->copyTree(\dirname(__DIR__, 2) . '/src', $this->dir . '/project/bundle/src');
        $this->copyTree(\dirname(__DIR__, 2) . '/resources', $this->dir . '/project/bundle/resources');
        file_put_contents($this->dir . '/project/composer.json', '{}');
        mkdir($this->dir . '/project/vendor', 0700);
        rename($this->dir . '/project/autoload.php', $this->dir . '/project/vendor/autoload.php');
        file_put_contents($this->dir . '/project/vendor/repository.php', sprintf(
            '<?php return %s;',
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
        ));
    }

    protected function tearDown(): void
    {
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }

        if (is_file($this->dir . '/run/app.phar')) {
            $this->phar(['workerman:server', 'stop']);
        }
        $master = (int) @file_get_contents($this->dir . '/run/var/run/workerman.pid');
        if ($master > 0) {
            posix_kill($master, \SIGINT);
        }

        $this->removeTree($this->dir);
    }

    public function testReadsDotenvFilesNextToThePharAndRealVariablesWin(): void
    {
        $this->build();
        file_put_contents($this->dir . '/run/.env', "PROBE_A=env\nPROBE_B=env\nPROBE_C=env\nWORKERMAN_RUNTIME_DIR=/nowhere\n");
        file_put_contents($this->dir . '/run/.env.local', "PROBE_B=local\n");
        file_put_contents($this->dir . '/run/.env.prod', "PROBE_C=prod\n");

        $probe = $this->probe(['PROBE_A' => 'real']);

        self::assertSame('real', $probe['PROBE_A']);
        self::assertSame('local', $probe['PROBE_B']);
        self::assertSame('prod', $probe['PROBE_C']);
        self::assertSame('prod', $probe['environment']);
        self::assertFalse($probe['debug']);
        self::assertStringStartsWith(realpath($this->dir . '/run') . '/var/cache/', (string) $probe['cacheDir']);
    }

    public function testDoesNotReadDotenvFileFromWorkingDirectory(): void
    {
        $this->build();
        file_put_contents($this->dir . '/.env', "PROBE_A=cwd\n");

        self::assertNull($this->probe()['PROBE_A']);
    }

    #[DataProvider('debugValues')]
    public function testAppDebugValue(string $value, bool $expected): void
    {
        $this->build();

        self::assertSame($expected, $this->probe(['APP_DEBUG' => $value])['debug']);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function debugValues(): iterable
    {
        yield 'false' => ['false', false];
        yield 'zero' => ['0', false];
        yield 'one' => ['1', true];
        yield 'empty' => ['', false];
    }

    public function testServerCommandsFindTheServerWithDefaultProjectDir(): void
    {
        $this->build();

        $this->assertSucceeds(['workerman:server', 'start', '-d']);
        $this->assertServes();
        self::assertFileExists($this->dir . '/run/var/run/workerman.pid');

        self::assertStringContainsString('Probe server', $this->assertSucceeds(['workerman:server', 'status']));
        $this->assertSucceeds(['workerman:server', 'connections']);
        $this->assertSucceeds(['workerman:server', 'reload']);
        $this->assertServes();
        $this->assertSucceeds(['workerman:server', 'restart', '-d']);
        $this->assertServes();
        $this->assertSucceeds(['workerman:server', 'stop']);

        self::assertFalse(@fsockopen('127.0.0.1', $this->port));
    }

    public function testNewBuildDoesNotUseTheCacheOfTheOldOne(): void
    {
        $this->build();
        $first = $this->probe()['cacheDir'];
        [$code] = $this->phar(['router:match', '/added']);
        self::assertNotSame(0, $code);

        $this->build();
        self::assertSame($first, $this->probe()['cacheDir']);

        file_put_contents($this->dir . '/project/added_route', '');
        $this->build();

        $this->assertSucceeds(['router:match', '/added']);
        self::assertNotSame($first, $this->probe()['cacheDir']);
    }

    public function testInheritedCacheDirOfAnotherBuildIsIgnored(): void
    {
        $this->build();
        $own = $this->probe()['cacheDir'];
        $stale = realpath($this->dir . '/run') . '/var/cache/build-0000000000000000';

        self::assertSame($own, $this->probe(['APP_CACHE_DIR' => $stale])['cacheDir']);
    }

    private function build(): void
    {
        (new PharBuilder($this->dir . '/project', 'prod'))->build(
            ['kernel_class' => Kernel::class],
            $this->dir . '/run/app.phar',
        );
    }

    /**
     * @param array<string, string> $env
     * @return array<string, mixed>
     */
    private function probe(array $env = []): array
    {
        $output = $this->assertSucceeds(['app:probe'], $env);
        $probe = json_decode(trim($output), true);
        self::assertIsArray($probe, $output);

        return $probe;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function assertSucceeds(array $arguments, array $env = []): string
    {
        [$code, $output] = $this->phar($arguments, $env);
        self::assertSame(0, $code, implode(' ', $arguments) . ': ' . $output);

        return $output;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function phar(array $arguments, array $env = []): array
    {
        $inherited = array_filter(
            getenv(),
            static fn(string $name): bool => preg_match('/^(APP_|SYMFONY_|WORKERMAN_|PROBE_)/', $name) !== 1,
            ARRAY_FILTER_USE_KEY,
        );
        $output = $this->dir . '/output';
        $process = proc_open(
            [PHP_BINARY, $this->dir . '/run/app.phar', ...$arguments],
            [1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            $this->dir,
            $env + ['PROBE_LISTEN' => 'http://127.0.0.1:' . $this->port] + $inherited,
        );
        self::assertIsResource($process);
        $code = proc_close($process);

        return [$code, (string) file_get_contents($output)];
    }

    private function assertServes(): void
    {
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $body = @file_get_contents('http://127.0.0.1:' . $this->port . '/probe');
            if ($body === 'ok') {
                $this->addToAssertionCount(1);

                return;
            }
            usleep(100_000);
        }

        self::fail('The server does not answer: ' . @file_get_contents($this->dir . '/run/var/log/workerman.log'));
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function copyTree(string $from, string $to): void
    {
        mkdir($to, 0700, true);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $target = $to . substr($file->getPathname(), \strlen($from));
            $file->isDir() ? mkdir($target, 0700) : copy($file->getPathname(), $target);
        }
    }

    private function removeTree(string $dir): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
