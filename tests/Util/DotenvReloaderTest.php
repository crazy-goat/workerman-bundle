<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Util;

use CrazyGoat\WorkermanBundle\Util\DotenvReloader;
use PHPUnit\Framework\TestCase;
use Workerman\Worker;

final class DotenvReloaderTest extends TestCase
{
    private string $dir = '';

    /** @var array<mixed> */
    private array $server = [];

    /** @var array<mixed> */
    private array $env = [];

    private string $logFile = '';

    /** @var array<string, string> */
    private array $processEnv = [];

    /** @var resource */
    private $outputStream;

    protected function setUp(): void
    {
        $this->processEnv = \getenv();
        $this->server = $_SERVER;
        $this->env = $_ENV;
        $this->logFile = Worker::$logFile;
        $this->outputStream = Worker::$outputStream;
        $this->dir = \sys_get_temp_dir() . '/wmb1011-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        Worker::$logFile = $this->dir . '/workerman.log';
        $stream = \fopen('php://memory', 'w');
        self::assertIsResource($stream);
        Worker::$outputStream = $stream;
        DotenvReloader::configure([]);
        unset($_SERVER['SYMFONY_DOTENV_PATH'], $_ENV['SYMFONY_DOTENV_PATH']);
        $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'dev';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_ENV = $this->env;
        Worker::$logFile = $this->logFile;
        Worker::$outputStream = $this->outputStream;
        DotenvReloader::configure([]);
        foreach (['WMB_A', 'SYMFONY_DOTENV_VARS', 'SYMFONY_DOTENV_PATH', 'APP_ENV', 'APP_DEBUG'] as $name) {
            \putenv(isset($this->processEnv[$name]) ? $name . '=' . $this->processEnv[$name] : $name);
        }
        foreach (['/.env', '/.env.local', '/.env.local.php', '/custom.env', '/extra.env', '/workerman.log'] as $file) {
            if (\is_file($this->dir . $file)) {
                \unlink($this->dir . $file);
            }
        }
        \rmdir($this->dir);
    }

    public function testReadsTheFilesAgainButKeepsTheAppEnv(): void
    {
        $this->loadedFromDotenv(['APP_ENV' => 'dev', 'WMB_A' => 'old']);
        \file_put_contents($this->dir . '/.env', "APP_ENV=prod\nWMB_A=new\n");

        DotenvReloader::reload($this->dir);

        self::assertSame('new', $_SERVER['WMB_A']);
        self::assertSame('new', $_ENV['WMB_A']);
        self::assertSame('dev', $_SERVER['APP_ENV']);
    }

    public function testDoesNothingWhenNoDotenvFileWasLoaded(): void
    {
        unset($_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS']);
        \file_put_contents($this->dir . '/.env', "WMB_A=new\n");

        DotenvReloader::reload($this->dir);

        self::assertArrayNotHasKey('WMB_A', $_SERVER);
    }

    public function testBrokenFileKeepsAllOldValuesAndDoesNotLogTheContent(): void
    {
        $this->loadedFromDotenv(['WMB_A' => 'old']);
        \putenv('WMB_A=old');
        \putenv('SYMFONY_DOTENV_VARS=WMB_A');
        \file_put_contents($this->dir . '/.env', "WMB_A=new\nWMB_ADDED=1\n");
        \file_put_contents($this->dir . '/.env.local', "WMB_SECRET=\"hunter2\n");

        DotenvReloader::reload($this->dir);

        self::assertSame('old', $_SERVER['WMB_A']);
        self::assertSame('old', $_ENV['WMB_A']);
        self::assertSame('old', \getenv('WMB_A'));
        self::assertArrayNotHasKey('WMB_ADDED', $_SERVER);
        self::assertFalse(\getenv('WMB_ADDED'));
        $log = (string) \file_get_contents($this->dir . '/workerman.log');
        self::assertMatchesRegularExpression('~keeps the old env values: syntax error in ".+/\.env\.local" on line \d+\.~', $log);
        self::assertStringNotContainsString('hunter2', $log);
    }

    public function testUpdatesTheProcessEnvWhenPutenvIsInUse(): void
    {
        $this->loadedFromDotenv(['WMB_A' => 'old']);
        \putenv('WMB_A=old');
        \putenv('SYMFONY_DOTENV_VARS=WMB_A');
        \file_put_contents($this->dir . '/.env', "WMB_A=new\n");

        DotenvReloader::reload($this->dir);

        self::assertSame('new', \getenv('WMB_A'));
        self::assertSame('dev', \getenv('APP_ENV'));
    }

    public function testReadsTheNewValueAtEachReload(): void
    {
        $this->loadedFromDotenv(['WMB_A' => 'old']);

        foreach (['first', 'second'] as $value) {
            \file_put_contents($this->dir . '/.env', 'WMB_A=' . $value . "\n");
            DotenvReloader::reload($this->dir);

            self::assertSame($value, $_SERVER['WMB_A']);
        }
    }

    public function testUsesTheDotenvPathAndTheExtraPathsOfTheRuntime(): void
    {
        $this->loadedFromDotenv(['WMB_A' => 'old', 'WMB_B' => 'old']);
        \file_put_contents($this->dir . '/custom.env', "WMB_A=custom\nWMB_B=custom\n");
        \file_put_contents($this->dir . '/extra.env', "WMB_B=extra\n");
        DotenvReloader::configure([
            'project_dir' => $this->dir,
            'dotenv_path' => 'custom.env',
            'dotenv_extra_paths' => [$this->dir . '/extra.env'],
        ]);

        DotenvReloader::reload('/nonexistent');

        self::assertSame('custom', $_SERVER['WMB_A']);
        self::assertSame('extra', $_SERVER['WMB_B']);
    }

    public function testReadsEnvLocalPhp(): void
    {
        $this->loadedFromDotenv(['WMB_A' => 'old']);
        \file_put_contents($this->dir . '/.env', "WMB_A=plain\n");
        \file_put_contents($this->dir . '/.env.local.php', "<?php return ['WMB_A' => 'dumped'];");

        DotenvReloader::reload($this->dir);

        self::assertSame('dumped', $_SERVER['WMB_A']);
    }

    /**
     * @param array<string, string> $values
     */
    private function loadedFromDotenv(array $values): void
    {
        foreach ($values as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
        $_SERVER['SYMFONY_DOTENV_VARS'] = $_ENV['SYMFONY_DOTENV_VARS'] = \implode(',', \array_keys($values));
    }
}
