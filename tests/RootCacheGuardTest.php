<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\ConfigCacheGuardConfig;
use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\Exception\InvalidCacheDirectoryException;
use CrazyGoat\WorkermanBundle\RootCacheGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RootCacheGuardTest extends TestCase
{
    private string $dir = '';

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/root-cache-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var/cache', 0755, true);
        foreach (['', '/var', '/var/cache'] as $path) {
            chmod($this->dir . $path, 0755);
        }
        ConfigCacheGuardConfig::set(false);
    }

    protected function tearDown(): void
    {
        ConfigCacheGuardConfig::reset();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testAnotherUserThanRootIsNotChecked(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('This test needs a user other than the superuser.');
        }
        chmod($this->dir . '/var/cache', 0777);

        self::assertNull($this->refusal());
    }

    public function testRootAcceptsADirectoryThatOnlyRootCanChange(): void
    {
        $this->needRoot();

        self::assertNull($this->refusal());
        self::assertNull($this->refusal('/var/cache/missing/prod'));
        self::assertSame([], $this->warnings);
    }

    #[DataProvider('unsafeLayouts')]
    public function testRootRefusesADirectoryThatAnotherUserCanChange(string $changed, int $mode, string $owner, string $cache): void
    {
        $this->needRoot();
        chmod($this->dir . $changed, $mode);
        chown($this->dir . $changed, $owner);

        self::assertStringContainsString($this->dir . $cache, (string) $this->refusal($cache));
        self::assertNull($this->refusal($cache, true));
        self::assertCount(1, $this->warnings);

        ConfigCacheGuardConfig::set(true);
        self::assertNull($this->refusal($cache));
    }

    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function unsafeLayouts(): iterable
    {
        yield 'owner of the cache' => ['/var/cache', 0755, 'nobody', '/var/cache'];
        yield 'owner of a parent' => ['/var', 0755, 'nobody', '/var/cache'];
        yield 'everybody can write' => ['/var/cache', 0777, 'root', '/var/cache'];
        yield 'missing cache in a directory of the user' => ['/var', 0755, 'nobody', '/var/missing/prod'];
    }

    public function testRootMakesAMissingDirectoryInAStickyDirectoryItself(): void
    {
        $this->needRoot();
        chmod($this->dir . '/var', 01777);

        self::assertNull($this->refusal('/var/new/prod'));
        clearstatcache();
        self::assertSame(0, fileowner($this->dir . '/var/new'));
        self::assertSame(0, fileperms($this->dir . '/var/new') & 0022);

        mkdir($this->dir . '/var/taken', 0755);
        chown($this->dir . '/var/taken', 'nobody');
        self::assertNotNull($this->refusal('/var/taken/prod'));
        self::assertDirectoryDoesNotExist($this->dir . '/var/taken/prod');
    }

    #[DataProvider('codeFiles')]
    public function testRootRefusesCodeOfAnotherUserInItsOwnDirectory(string $file): void
    {
        $this->needRoot();
        @mkdir(\dirname($this->dir . '/var/cache' . $file), 0755);
        file_put_contents($this->dir . '/var/cache' . $file, '<?php');
        chmod($this->dir . '/var/cache' . $file, 0644);
        self::assertNull($this->refusal());

        chown($this->dir . '/var/cache' . $file, 'nobody');

        self::assertNotNull($this->refusal());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function codeFiles(): iterable
    {
        yield 'container' => ['/App_KernelProdContainer.php'];
        yield 'container part' => ['/ContainerAbc/getService.php'];
    }

    public function testRootMakesNoDirectoryThroughALinkOfAnotherUser(): void
    {
        $this->needRoot();
        chmod($this->dir . '/var/cache', 01777);
        symlink($this->dir . '/var/cache', $this->dir . '/link');
        lchown($this->dir . '/link', 'nobody');

        self::assertNotNull($this->refusal('/link/made/prod'));
        self::assertSame(['.', '..'], scandir($this->dir . '/var/cache'));
    }

    public function testRootRefusesALinkOfAnotherUser(): void
    {
        $this->needRoot();
        symlink($this->dir . '/var/cache', $this->dir . '/link');
        lchown($this->dir . '/link', 'nobody');

        self::assertNotNull($this->refusal('/link'));
    }

    public function testRootDoesNotRunACacheFileInADirectoryOfAnotherUser(): void
    {
        $this->needRoot();
        mkdir($this->dir . '/var/cache/workerman', 0700);
        file_put_contents($this->dir . '/var/cache/workerman/config.cache.php', '<?php throw new \LogicException("The cache file ran");');
        chown($this->dir . '/var', 'nobody');

        $this->expectException(InvalidCacheDirectoryException::class);

        (new ConfigLoader($this->dir, $this->dir . '/var/cache', false))->getWorkermanConfig();
    }

    private function refusal(string $cache = '/var/cache', bool $debug = false): ?string
    {
        return RootCacheGuard::refusal($debug, function (string $message): void {
            $this->warnings[] = $message;
        }, $this->dir . $cache, '');
    }

    private function needRoot(): void
    {
        if (posix_geteuid() !== 0) {
            self::markTestSkipped('This test needs root.');
        }
    }
}
