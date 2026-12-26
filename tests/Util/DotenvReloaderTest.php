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

    /** @var resource */
    private $outputStream;

    protected function setUp(): void
    {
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
        foreach (['/.env', '/workerman.log'] as $file) {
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

    public function testBrokenFileKeepsTheOldValueAndLogs(): void
    {
        $this->loadedFromDotenv(['WMB_A' => 'old']);
        \file_put_contents($this->dir . '/.env', "WMB_A=\"unterminated\n");

        DotenvReloader::reload($this->dir);

        self::assertSame('old', $_SERVER['WMB_A']);
        self::assertStringContainsString('keeps old env values', (string) \file_get_contents($this->dir . '/workerman.log'));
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
