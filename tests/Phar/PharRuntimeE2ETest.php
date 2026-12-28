<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Phar;

use CrazyGoat\WorkermanBundle\Phar\PharBuilder;
use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Test\Fixtures\phar_app\src\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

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
        $this->requireDotenv();
        $this->build();
        file_put_contents($this->dir . '/run/.env', "PROBE_A=env\nPROBE_B=env\nPROBE_C=env\n");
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

    public function testDotenvFileCannotSetGuardAndPathVariables(): void
    {
        $this->requireDotenv();
        $this->build();
        file_put_contents($this->dir . '/run/.env', "PROBE_A=env\nWORKERMAN_RUNTIME_DIR=/nowhere\nWORKERMAN_TRUST_UNSAFE_CONFIG_CACHE=1\nAPP_CACHE_DIR=/nowhere\nAPP_BUILD_DIR=/nowhere\nAPP_SHARE_DIR=/nowhere\nAPP_LOG_DIR=/nowhere\n");

        $probe = $this->probe();
        $run = (string) realpath($this->dir . '/run');

        self::assertSame('env', $probe['PROBE_A']);
        self::assertNull($probe['runtimeDir']);
        self::assertNull($probe['trust']);
        self::assertNull($probe['buildDir']);
        self::assertNull($probe['shareDir']);
        self::assertSame($run . '/var/log', $probe['logDir']);
        self::assertStringStartsWith($run . '/var/cache/build-', (string) $probe['cacheDir']);
    }

    public function testWarnsOnceAboutEachIgnoredVariableWithoutItsValue(): void
    {
        $this->requireDotenv();
        $this->build();
        file_put_contents($this->dir . '/run/.env', "APP_RUNTIME_OPTIONS=secret-value\nexport APP_LOG_DIR=secret-value\n");

        $output = $this->assertSucceeds(['app:probe']);
        $file = realpath($this->dir . '/run') . '/.env';

        self::assertSame(1, substr_count($output, 'Ignored "APP_RUNTIME_OPTIONS" in "' . $file . '"'), $output);
        self::assertSame(1, substr_count($output, 'Ignored "APP_LOG_DIR" in "' . $file . '"'), $output);
        self::assertStringNotContainsString('secret-value', $output);
    }

    public function testAppEnvFromDotenvFileWithPathIsRefused(): void
    {
        $this->requireDotenv();
        $this->build();
        file_put_contents($this->dir . '/run/.env', "APP_ENV=../x\n");

        [$code, $output] = $this->phar(['app:probe']);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('APP_ENV has invalid characters', $output);
    }

    public function testTwoCopiesOfOneBuildDoNotShareTheCache(): void
    {
        $this->build();
        $env = ['WORKERMAN_RUNTIME_DIR' => $this->dir . '/run'];
        $first = $this->probe($env)['cacheDir'];
        mkdir($this->dir . '/copy', 0700);
        copy($this->dir . '/run/app.phar', $this->dir . '/copy/app.phar');

        $output = $this->assertSucceeds(['app:probe'], $env, $this->dir . '/copy/app.phar');

        self::assertStringNotContainsString((string) $first, $output);
    }

    public function testWarnsWhenTheApplicationHasNoDotenv(): void
    {
        file_put_contents($this->dir . '/project/without_dotenv', '');
        $this->build();
        file_put_contents($this->dir . '/run/.env', "PROBE_A=env\n");

        $output = $this->assertSucceeds(['app:probe']);

        self::assertStringContainsString('is ignored: the application has no symfony/dotenv', $output);
        self::assertStringContainsString('"PROBE_A":null', $output);
    }

    public function testRootReadsDotenvFilesThatOnlyRootCanChange(): void
    {
        $this->requireRoot();
        $this->build();
        file_put_contents($this->dir . '/run/.env', "PROBE_A=env\n");

        self::assertSame('env', $this->probe()['PROBE_A']);
    }

    #[DataProvider('dotenvNames')]
    public function testRootRefusesDotenvFileThatAnotherUserCanChange(string $name): void
    {
        $this->requireRoot();
        $this->build();
        file_put_contents($this->dir . '/run/.env', "PROBE_A=env\n");
        file_put_contents($this->dir . '/run/' . $name, "PROBE_A=env\n");
        chmod($this->dir . '/run/' . $name, 0666);

        $this->assertRefuses($this->dir . '/run/' . $name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dotenvNames(): iterable
    {
        foreach (['.env', '.env.local', '.env.prod', '.env.prod.local'] as $name) {
            yield $name => [$name];
        }
    }

    public function testRootRefusesDotenvFileInDirectoryOfAnotherUser(): void
    {
        $this->requireRoot();
        $this->build();
        file_put_contents($this->dir . '/run/.env', "PROBE_A=env\n");
        mkdir($this->dir . '/run/var', 0700);
        chown($this->dir . '/run', 'nobody');

        $this->assertRefuses($this->dir . '/run/.env');
    }

    #[TestWith(['/run/var/cache'])]
    #[TestWith(['/run/own/prod', '/run/own'])]
    public function testRootRefusesACacheThatAnotherUserCanChange(string $directory, ?string $cacheDir = null): void
    {
        $this->requireRoot();
        $this->build();
        mkdir($this->dir . $directory, 0755, true);
        chown($this->dir . $directory, 'nobody');

        [$code, $output] = $this->phar(['app:probe'], $cacheDir === null ? [] : ['APP_CACHE_DIR' => $this->dir . $cacheDir]);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('is not safe for a start as root', $output);
        self::assertStringNotContainsString('PROBE_A', $output);
        self::assertSame(['.', '..'], scandir($this->dir . $directory));
    }

    public function testRootRefusesDotenvLinkToFileOfAnotherUser(): void
    {
        $this->requireRoot();
        $this->build();
        file_put_contents($this->dir . '/target', "PROBE_A=env\n");
        chown($this->dir . '/target', 'nobody');
        symlink($this->dir . '/target', $this->dir . '/run/.env');

        $this->assertRefuses($this->dir . '/run/.env');
    }

    public function testServerCommandsUseTheRuntimeDirWithoutPhar(): void
    {
        file_put_contents($this->dir . '/project/console', sprintf(
            '<?php require %s; require __DIR__ . "/src/Kernel.php"; require __DIR__ . "/src/ProbeCommand.php"; (new \Symfony\Bundle\FrameworkBundle\Console\Application(new %s("prod", false)))->run();',
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            Kernel::class,
        ));
        $env = ['WORKERMAN_RUNTIME_DIR' => $this->dir . '/run', 'APP_CACHE_DIR' => $this->dir . '/run/var/cache'];
        $console = $this->dir . '/project/console';

        try {
            $this->assertSucceeds(['workerman:server', 'start', '-d'], $env, $console);
            $this->assertServes();
            $this->assertStatusShowsServer($env, $console);
            $this->assertSucceeds(['workerman:server', 'stop'], $env, $console);
        } finally {
            $this->phar(['workerman:server', 'stop'], $env, $console);
        }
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

        $this->assertStatusShowsServer();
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

    #[DataProvider('emptyServerValues')]
    public function testEmptyValueDoesNotHideAUserValueInALaterSource(string $env, string $process, string $expected): void
    {
        $this->build();
        $run = (string) realpath($this->dir . '/run');
        file_put_contents($this->dir . '/wrapper.php', sprintf(
            '<?php $_SERVER["APP_LOG_DIR"] = ""; $_ENV["APP_LOG_DIR"] = %s; putenv(%s); require %s;',
            var_export($env === '' ? '' : $run . $env, true),
            var_export('APP_LOG_DIR=' . ($process === '' ? '' : $run . $process), true),
            var_export($run . '/app.phar', true),
        ));

        $output = $this->assertSucceeds(['app:probe'], [], $this->dir . '/wrapper.php');

        self::assertStringContainsString('"logDir":"' . $run . $expected . '"', $output);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function emptyServerValues(): iterable
    {
        yield '$_ENV is used' => ['/user/env', '/user/process', '/user/env'];
        yield 'getenv() is used' => ['', '/user/process', '/user/process'];
        yield 'all empty gives the default' => ['', '', '/var/log'];
    }

    private function requireDotenv(): void
    {
        if (!class_exists(Dotenv::class)) {
            self::markTestSkipped('symfony/dotenv is not installed.');
        }
    }

    private function requireRoot(): void
    {
        $this->requireDotenv();
        if (posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            self::markTestSkipped('This test requires root privileges.');
        }
    }

    private function assertRefuses(string $file): void
    {
        [$code, $output] = $this->phar(['app:probe']);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('Refused to read "' . realpath(\dirname($file)) . '/' . basename($file) . '"', $output);
        self::assertStringNotContainsString('PROBE_A', $output);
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
        $lines = explode("\n", trim($output));
        $probe = json_decode(end($lines), true);
        self::assertIsArray($probe, $output);

        return $probe;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function assertSucceeds(array $arguments, array $env = [], ?string $script = null): string
    {
        [$code, $output] = $this->phar($arguments, $env, $script);
        self::assertSame(0, $code, implode(' ', $arguments) . ': ' . $output);

        return $output;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function phar(array $arguments, array $env = [], ?string $script = null): array
    {
        $inherited = array_filter(
            getenv(),
            static fn(string $name): bool => preg_match('/^(APP_|SYMFONY_|WORKERMAN_|PROBE_)/', $name) !== 1,
            ARRAY_FILTER_USE_KEY,
        );
        $output = $this->dir . '/output';
        @unlink($output);
        $process = proc_open(
            [PHP_BINARY, $script ?? $this->dir . '/run/app.phar', ...$arguments],
            [1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],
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

    /**
     * @param array<string, string> $env
     */
    private function assertStatusShowsServer(array $env = [], ?string $script = null): void
    {
        $output = '';
        for ($attempt = 0; $attempt < 10 && !str_contains($output, 'Probe server'); ++$attempt) {
            $output = $this->assertSucceeds(['workerman:server', 'status'], $env, $script);
        }

        self::assertStringContainsString('Probe server', $output);
    }

    private function freePort(): int
    {
        $socket = stream_socket_server(TestPorts::freeAddress());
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
