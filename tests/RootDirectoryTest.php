<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Exception\StaticFileMiddlewareException;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Middleware\RootDirectory;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesRealPathCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\Protocols\Http\Response;
use Workerman\Worker;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1243
 */
final class RootDirectoryTest extends TestCase
{
    private string $dir;

    private string $logFile = '';

    private bool $daemonize = false;

    private int $now = 1000;

    protected function setUp(): void
    {
        RootDirectory::useClock(fn(): int => $this->now);
        $this->dir = sys_get_temp_dir() . '/wmb1243-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->logFile = Worker::$logFile;
        $this->daemonize = Worker::$daemonize;
        Worker::$logFile = $this->dir . '/workerman.log';
        Worker::$daemonize = true;
        StaticFilesRealPathCache::resetCache();
        RootDirectory::allowMissing();
    }

    protected function tearDown(): void
    {
        RootDirectory::allowMissing(false);
        RootDirectory::useClock(null);
        Worker::$logFile = $this->logFile;
        Worker::$daemonize = $this->daemonize;
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testARootThatIsMissingAtTheStartIsFoundLaterAndLoggedOncePerChange(): void
    {
        $middleware = new StaticFilesMiddleware($this->dir . '/public');

        self::assertSame(['next', 'next'], $this->getTwice($middleware));

        $this->createRoot('public', 'one');

        self::assertSame(['one', 'one'], $this->getTwice($middleware));

        exec('rm -rf ' . escapeshellarg($this->dir . '/public'));
        $this->now += 60;

        self::assertSame(['next', 'next'], $this->getTwice($middleware));

        $log = (string) file_get_contents($this->dir . '/workerman.log');
        self::assertSame(2, substr_count($log, 'does not exist'), $log);
        self::assertSame(1, substr_count($log, 'middleware exists again'), $log);
    }

    public function testAFlappingRootWritesABoundedNumberOfLinesAndLogsTheLastState(): void
    {
        $middleware = new StaticFilesMiddleware($this->dir . '/public');

        for ($flip = 0; $flip < 50; ++$flip) {
            if ($flip % 2 === 0) {
                $this->createRoot('public', 'one');
                self::assertSame('one', $this->get($middleware, '/file.txt'));
            } else {
                exec('rm -rf ' . escapeshellarg($this->dir . '/public'));
                self::assertSame('next', $this->get($middleware, '/file.txt'));
            }
        }
        $this->createRoot('public', 'one');
        $this->get($middleware, '/file.txt');

        self::assertSame(['does not exist', 'exists again'], $this->loggedStates());

        $this->now += 59;
        $this->get($middleware, '/file.txt');
        self::assertCount(2, $this->loggedStates());

        exec('rm -rf ' . escapeshellarg($this->dir . '/public'));
        $this->now += 1;
        $this->get($middleware, '/file.txt');
        self::assertSame(['does not exist', 'exists again', 'does not exist'], $this->loggedStates());
    }

    public function testTheLastStateIsLoggedAfterTheWindow(): void
    {
        $middleware = new StaticFilesMiddleware($this->dir . '/public');
        $this->createRoot('public', 'one');
        $this->get($middleware, '/file.txt');
        exec('rm -rf ' . escapeshellarg($this->dir . '/public'));
        $this->get($middleware, '/file.txt');
        self::assertCount(2, $this->loggedStates());

        $this->now += 60;
        $this->get($middleware, '/file.txt');

        self::assertSame(['does not exist', 'exists again', 'does not exist'], $this->loggedStates());
    }

    public function testAFileThatWasMissingBeforeTheRootWasLostIsFoundAfterItReturns(): void
    {
        $this->createRoot('public', 'one');
        $middleware = new StaticFilesMiddleware($this->dir . '/public');
        self::assertSame('next', $this->get($middleware, '/new.txt'));

        exec('rm -rf ' . escapeshellarg($this->dir . '/public'));
        self::assertSame(['next'], [$this->get($middleware, '/new.txt')]);
        $this->createRoot('public', 'one');
        file_put_contents($this->dir . '/public/new.txt', 'new');

        self::assertSame('new', $this->get($middleware, '/new.txt'));
    }

    public function testARootThatIsASymlinkToTheFilesystemRootIsRefusedByTheConstructor(): void
    {
        RootDirectory::allowMissing(false);
        symlink('/', $this->dir . '/public');

        $this->expectException(StaticFileMiddlewareException::class);
        $this->expectExceptionMessage('resolves to "/"');

        new StaticFilesMiddleware($this->dir . '/public');
    }

    /**
     * @return list<string>
     */
    private function loggedStates(): array
    {
        preg_match_all('/middleware (does not exist|exists again)/', (string) file_get_contents($this->dir . '/workerman.log'), $matches);

        return $matches[1];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedPaths(): iterable
    {
        yield 'traversal' => ['/../secret.txt'];
        yield 'encoded traversal' => ['/%2e%2e/secret.txt'];
        yield 'symlink out of the root' => ['/out.txt'];
        yield 'symlinked directory' => ['/up/secret.txt'];
        yield 'dotfile' => ['/.env'];
        yield 'php file' => ['/index.php'];
    }

    #[DataProvider('refusedPaths')]
    public function testARootThatIsFoundLateKeepsTheProtections(string $path): void
    {
        $middleware = new StaticFilesMiddleware($this->dir . '/public');
        self::assertSame('next', $this->get($middleware, $path));

        $this->createRoot('public', 'one');
        file_put_contents($this->dir . '/secret.txt', 'secret');
        file_put_contents($this->dir . '/public/.env', 'secret');
        file_put_contents($this->dir . '/public/index.php', 'secret');
        symlink($this->dir . '/secret.txt', $this->dir . '/public/out.txt');
        symlink($this->dir, $this->dir . '/public/up');

        self::assertSame('one', $this->get($middleware, '/file.txt'));
        self::assertStringNotContainsString('secret', $this->get($middleware, $path));
    }

    public function testARootThatBecomesASymlinkIsResolvedAgain(): void
    {
        $this->createRoot('public', 'one');
        $middleware = new StaticFilesMiddleware($this->dir . '/public');
        self::assertSame('one', $this->get($middleware, '/file.txt'));

        exec('rm -rf ' . escapeshellarg($this->dir . '/public'));
        $this->createRoot('release', 'two');
        symlink($this->dir . '/release', $this->dir . '/public');

        file_put_contents($this->dir . '/release/other.txt', 'other');
        clearstatcache(true);
        self::assertSame('other', $this->get($middleware, '/other.txt'));
    }

    public function testARootThatBecomesASymlinkToTheFilesystemRootServesNothing(): void
    {
        $middleware = new StaticFilesMiddleware($this->dir . '/public');
        symlink('/', $this->dir . '/public');

        self::assertSame('next', $this->get($middleware, '/etc/hosts'));
        self::assertSame(['does not exist'], $this->loggedStates());
    }

    private function createRoot(string $name, string $content): void
    {
        mkdir($this->dir . '/' . $name);
        file_put_contents($this->dir . '/' . $name . '/file.txt', $content);
    }

    /**
     * @return list<string>
     */
    private function getTwice(StaticFilesMiddleware $middleware): array
    {
        return [$this->get($middleware, '/file.txt'), $this->get($middleware, '/file.txt')];
    }

    private function get(StaticFilesMiddleware $middleware, string $path): string
    {
        $response = $middleware(
            new Request("GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n"),
            static fn(): Response => new Response(200, [], 'next'),
        );

        return $response->file === null ? $response->rawBody() : (string) file_get_contents($response->file['file']);
    }
}
