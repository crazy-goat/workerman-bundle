<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidCacheDirectoryException;
use CrazyGoat\WorkermanBundle\Worker\RouteCacheCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\Config\Resource\FileResource;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1377
 */
final class RouteCacheCheckTest extends TestCase
{
    private string $dir = '';

    private int $mask = 0;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix') || \posix_geteuid() !== 0) {
            self::markTestSkipped('pcntl, posix and root are required.');
        }

        $this->mask = \umask(0022);
        $this->dir = \sys_get_temp_dir() . '/wmb1377c-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir);
        \chmod($this->dir, 0755);
    }

    protected function tearDown(): void
    {
        if ($this->dir === '') {
            return;
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
        \umask($this->mask);
    }

    public function testRootRefusesAMissingDirectoryThatTheUserCannotCreate(): void
    {
        $this->expectException(InvalidCacheDirectoryException::class);

        $this->check($this->dir . '/missing/routes', false);
    }

    public function testRootAcceptsAMissingDirectoryThatTheUserCanCreate(): void
    {
        \chown($this->dir, 'nobody');

        $this->check($this->dir . '/missing/routes', false);
        $this->addToAssertionCount(1);
    }

    public function testRootAcceptsACacheUri(): void
    {
        $this->check('file://' . $this->dir, false);
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{bool, int, bool}>
     */
    public static function routeCaches(): iterable
    {
        yield 'debug, current' => [true, -10, false];
        yield 'debug, out of date' => [true, 10, true];
        yield 'no debug, older than its resource' => [false, 10, false];
    }

    #[DataProvider('routeCaches')]
    public function testRootChecksTheAgeOfTheRouteCacheWithDebugOnly(bool $debug, int $resourceAge, bool $refused): void
    {
        $resource = $this->dir . '/routes.php';
        \touch($resource, \time() - 10);
        (new ConfigCache($this->dir . '/url_matching_routes.php', true))->write('<?php return [];', [new FileResource($resource)]);
        \touch($resource, \time() + $resourceAge);
        if ($refused) {
            $this->expectException(InvalidCacheDirectoryException::class);
        }

        $this->check($this->dir, $debug);
        $this->addToAssertionCount(1);
    }

    private function check(string $directory, bool $debug): void
    {
        RouteCacheCheck::assertUsable(['route_cache_dir' => $directory, 'servers' => [[]], 'user' => 'nobody'], $debug);
    }
}
