<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Reboot\FileMonitorWatcher;

use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\FileMonitorWatcher;
use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\InotifyMonitorWatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Workerman\Events\EventInterface;
use Workerman\Worker;

/** @psalm-suppress PropertyNotSetInConstructor */
final class InotifyMonitorWatcherTest extends TestCase
{
    private const IN_CREATE = 256;
    private const IN_MODIFY = 2;
    private const IN_DELETE = 512;
    private const IN_IGNORED = 32768;
    private const IN_ISDIR = 1073741824;

    private ?EventInterface $originalEvent = null;
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->originalEvent = Worker::$globalEvent;
    }

    protected function tearDown(): void
    {
        Worker::$globalEvent = $this->originalEvent;

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
    }

    public function testIsFlagSetExactMatch(): void
    {
        $watcher = $this->createWatcherInstance();

        $this->assertTrue(
            $this->invokeIsFlagSet($watcher, self::IN_CREATE, self::IN_CREATE),
            'isFlagSet should return true when mask exactly matches the flag',
        );
    }

    public function testIsFlagSetMultipleFlagsAllSet(): void
    {
        $watcher = $this->createWatcherInstance();

        $this->assertTrue(
            $this->invokeIsFlagSet($watcher, self::IN_CREATE | self::IN_MODIFY, self::IN_CREATE | self::IN_MODIFY),
            'isFlagSet should return true when all bits in flag are set in mask',
        );
    }

    public function testIsFlagSetSubsetOfBits(): void
    {
        $watcher = $this->createWatcherInstance();

        $this->assertTrue(
            $this->invokeIsFlagSet($watcher, self::IN_CREATE | self::IN_MODIFY | self::IN_DELETE, self::IN_MODIFY),
            'isFlagSet should return true when mask has the flag bit set (subset check)',
        );
    }

    public function testIsFlagSetFlagNotInMask(): void
    {
        $watcher = $this->createWatcherInstance();

        $this->assertFalse(
            $this->invokeIsFlagSet($watcher, self::IN_CREATE | self::IN_MODIFY, self::IN_DELETE),
            'isFlagSet should return false when mask does not have the flag bit set',
        );
    }

    public function testIsFlagSetZeroMask(): void
    {
        $watcher = $this->createWatcherInstance();

        $this->assertFalse(
            $this->invokeIsFlagSet($watcher, 0, self::IN_CREATE),
            'isFlagSet should return false when mask is zero',
        );
    }

    public function testIsFlagSetInIgnoredVsInCreateIsDir(): void
    {
        $watcher = $this->createWatcherInstance();

        $this->assertFalse(
            $this->invokeIsFlagSet($watcher, self::IN_IGNORED, self::IN_CREATE | self::IN_ISDIR),
            'IN_IGNORED should not match a IN_CREATE|IN_ISDIR check',
        );
    }

    public function testStartIsNoOpWhenInotifyNotAvailable(): void
    {
        if (function_exists('inotify_init')) {
            $this->markTestSkipped('Inotify is available on this system; this test checks the no-extension path');
        }

        $watcher = $this->createWatcherInstance();

        Worker::$globalEvent = null;
        $watcher->start();

        $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');
        $this->assertCount(0, $pathByWd, 'pathByWd should be empty when inotify is not available');
    }

    #[RequiresPhpExtension('inotify')]
    public function testStartInitializesInotifyAndRegistersHandler(): void
    {
        $tmpDir = $this->createTempDir();

        $eventLoop = $this->createMock(EventInterface::class);
        $eventLoop->expects($this->once())
            ->method('onReadable')
            ->with($this->isType('resource'), $this->isType('callable'));
        $eventLoop->expects($this->once())
            ->method('delay')
            ->with($this->isType('float'), $this->isType('callable'))
            ->willReturn(1);

        Worker::$globalEvent = $eventLoop;

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir);

        $watcher->start();

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->assertIsResource($fd, 'start() should create an inotify file descriptor');
    }

    #[RequiresPhpExtension('inotify')]
    public function testStartWatchesOnlyTopLevelDirectories(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/sub1', 0700);
        mkdir($tmpDir . '/sub1/sub2', 0700);
        mkdir($tmpDir . '/other', 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');

        $this->assertCount(2, $pathByWd, 'start() should watch the root directory and, for its name, the parent');
        $this->assertContains($tmpDir, $pathByWd, 'pathByWd should contain the root source directory');
    }

    #[RequiresPhpExtension('inotify')]
    public function testDeferredWalkWatchesAllSubdirectories(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/sub1', 0700);
        mkdir($tmpDir . '/sub1/sub2', 0700);
        mkdir($tmpDir . '/other', 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        $this->invokeDeferredWalk($watcher);

        $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');

        $this->assertCount(5, $pathByWd, 'pathByWd should contain tmpDir, its parent, sub1, sub2, and other');
        $this->assertContains($tmpDir, $pathByWd, 'pathByWd should contain the root source directory');
        $this->assertContains($tmpDir . '/sub1', $pathByWd, 'pathByWd should contain sub1 directory');
        $this->assertContains($tmpDir . '/sub1/sub2', $pathByWd, 'pathByWd should contain sub1/sub2 directory');
        $this->assertContains($tmpDir . '/other', $pathByWd, 'pathByWd should contain other directory');
    }

    #[RequiresPhpExtension('inotify')]
    public function testOnNotifyTriggersReloadOnCreateEvent(): void
    {
        $tmpDir = $this->createTempDir();

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        file_put_contents($tmpDir . '/newfile.php', '<?php');
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $this->assertNotNull(
            $this->getPrivateProperty($watcher, 'reloadCallback'),
            'reloadCallback should be set after processing a matching CREATE event',
        );
    }

    #[RequiresPhpExtension('inotify')]
    public function testOnNotifyTriggersReloadOnModifyEvent(): void
    {
        $tmpDir = $this->createTempDir();

        file_put_contents($tmpDir . '/existing.php', '<?php // v1');

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        file_put_contents($tmpDir . '/existing.php', '<?php // v2');
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $this->assertNotNull(
            $this->getPrivateProperty($watcher, 'reloadCallback'),
            'reloadCallback should be set after processing a matching MODIFY event',
        );
    }

    #[RequiresPhpExtension('inotify')]
    public function testOnNotifyDoesNotTriggerReloadForNonMatchingFile(): void
    {
        $tmpDir = $this->createTempDir();

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        file_put_contents($tmpDir . '/data.csv', 'a,b,c');
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $this->assertNull(
            $this->getPrivateProperty($watcher, 'reloadCallback'),
            'reloadCallback should remain null for non-matching file events',
        );
    }

    #[RequiresPhpExtension('inotify')]
    public function testOnNotifyIgnoresInIgnoredAndRemovesPath(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/subdir', 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        $this->invokeDeferredWalk($watcher);

        $pathByWdBefore = $this->getPrivateProperty($watcher, 'pathByWd');
        $this->assertNotEmpty($pathByWdBefore, 'pathByWd should have entries before removal');

        rmdir($tmpDir . '/subdir');
        clearstatcache();
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $pathByWdAfterFirst = $this->getPrivateProperty($watcher, 'pathByWd');
        $this->assertCount(
            count($pathByWdBefore) - 1,
            $pathByWdAfterFirst,
            'pathByWd should have one fewer entry after IN_IGNORED for subdir',
        );

        rmdir($tmpDir);
        clearstatcache();
        $this->waitForInotifyEvents($watcher);

        $this->invokeOnNotify($watcher, $fd);

        $pathByWdAfterSecond = $this->getPrivateProperty($watcher, 'pathByWd');
        $this->assertCount(
            count($pathByWdAfterFirst) - 1,
            $pathByWdAfterSecond,
            'pathByWd should have one fewer entry after IN_IGNORED for root dir',
        );
    }

    #[RequiresPhpExtension('inotify')]
    public function testOnNotifyWatchesNewlyCreatedSubdirectory(): void
    {
        $tmpDir = $this->createTempDir();

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        $pathByWdBefore = $this->getPrivateProperty($watcher, 'pathByWd');
        $dirCountBefore = count($pathByWdBefore);

        mkdir($tmpDir . '/newsub');
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $pathByWdAfter = $this->getPrivateProperty($watcher, 'pathByWd');
        $this->assertCount(
            $dirCountBefore + 1,
            $pathByWdAfter,
            'pathByWd should have one more entry after a new subdirectory is created',
        );
        $this->assertContains($tmpDir . '/newsub', $pathByWdAfter, 'newsub should be in pathByWd after creation');
    }

    #[RequiresPhpExtension('inotify')]
    public function testOnNotifySkipsAlreadyScheduledReload(): void
    {
        $tmpDir = $this->createTempDir();

        $delayCount = 0;
        $eventLoop = $this->createMock(EventInterface::class);
        $eventLoop->method('onReadable')->willReturnCallback(function (): void {
        });
        $eventLoop->method('delay')->willReturnCallback(function () use (&$delayCount): int {
            ++$delayCount;

            return $delayCount;
        });

        Worker::$globalEvent = $eventLoop;

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);

        $watcher->start();

        file_put_contents($tmpDir . '/a.php', '<?php');
        file_put_contents($tmpDir . '/b.php', '<?php');
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');

        $this->invokeOnNotify($watcher, $fd);
        $this->assertSame(2, $delayCount, 'First onNotify should schedule one reload (total: 1 from start + 1 from onNotify)');

        $this->invokeOnNotify($watcher, $fd);
        $this->assertSame(2, $delayCount, 'Second onNotify should NOT schedule another reload while callback is set');
    }

    #[RequiresPhpExtension('inotify')]
    public function testPathByWdPopulatedAfterStart(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/alpha', 0700);
        mkdir($tmpDir . '/beta', 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        $this->invokeDeferredWalk($watcher);

        $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');

        $this->assertContains($tmpDir, $pathByWd, 'Root directory should be in pathByWd');
        $this->assertContains($tmpDir . '/alpha', $pathByWd, 'alpha subdirectory should be in pathByWd');
        $this->assertContains($tmpDir . '/beta', $pathByWd, 'beta subdirectory should be in pathByWd');

        foreach ($pathByWd as $wd => $path) {
            $this->assertIsInt($wd, 'Watch descriptor should be an integer');
            $this->assertDirectoryExists($path, 'Each path in pathByWd should be an existing directory');
        }
    }

    #[RequiresPhpExtension('inotify')]
    public function testInIgnoredCleanupRunsWhileReloadIsPending(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/subdir', 0700);

        $delayCount = 0;
        $eventLoop = $this->createMock(EventInterface::class);
        $eventLoop->method('onReadable')->willReturnCallback(function (): void {
        });
        $eventLoop->method('delay')->willReturnCallback(function () use (&$delayCount): int {
            ++$delayCount;

            return $delayCount;
        });

        Worker::$globalEvent = $eventLoop;

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);

        $watcher->start();
        $this->invokeDeferredWalk($watcher);

        file_put_contents($tmpDir . '/a.php', '<?php');
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $this->assertNotNull(
            $this->getPrivateProperty($watcher, 'reloadCallback'),
            'precondition: a reload must be pending before the subdirectory is deleted',
        );
        $delaysBefore = $delayCount;

        rmdir($tmpDir . '/subdir');
        clearstatcache();
        $this->waitForInotifyEvents($watcher);
        $this->invokeOnNotify($watcher, $fd);

        $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');
        $watchedPaths = $this->getPrivateProperty($watcher, 'watchedPaths');
        $this->assertNotContains(
            $tmpDir . '/subdir',
            $pathByWd,
            'IN_IGNORED cleanup must run while a reload is pending',
        );
        $this->assertArrayNotHasKey(
            $tmpDir . '/subdir',
            $watchedPaths,
            'watchedPaths must be cleaned while a reload is pending',
        );
        $this->assertNotNull(
            $this->getPrivateProperty($watcher, 'reloadCallback'),
            'the pending reload must stay armed',
        );
        $this->assertSame($delaysBefore, $delayCount, 'no additional reload may be scheduled');
        $this->assertMapsConsistent($watcher);
    }

    #[RequiresPhpExtension('inotify')]
    public function testDeletedDirectoryIsWatchedAgainAfterRecreation(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/subdir', 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();
        $this->invokeDeferredWalk($watcher);

        rmdir($tmpDir . '/subdir');
        clearstatcache();
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $this->assertNotContains(
            $tmpDir . '/subdir',
            $this->getPrivateProperty($watcher, 'pathByWd'),
            'deleted directory must be cleaned from pathByWd',
        );
        $this->assertArrayNotHasKey(
            $tmpDir . '/subdir',
            $this->getPrivateProperty($watcher, 'watchedPaths'),
            'deleted directory must be cleaned from watchedPaths',
        );

        mkdir($tmpDir . '/subdir', 0700);
        $this->waitForInotifyEvents($watcher);
        $this->invokeOnNotify($watcher, $fd);

        $this->assertContains(
            $tmpDir . '/subdir',
            $this->getPrivateProperty($watcher, 'pathByWd'),
            'recreated directory must be watched again',
        );
        $this->assertArrayHasKey(
            $tmpDir . '/subdir',
            $this->getPrivateProperty($watcher, 'watchedPaths'),
            'recreated directory must be recorded as watched',
        );
        $this->assertMapsConsistent($watcher);
    }

    #[RequiresPhpExtension('inotify')]
    public function testEventWithUnknownWatchDescriptorIsSkipped(): void
    {
        $tmpDir = $this->createTempDir();

        $unrecordedDir = $tmpDir . '/unrecorded';
        mkdir($unrecordedDir, 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        $fd = $this->getPrivateProperty($watcher, 'fd');
        \assert(\is_resource($fd));

        \inotify_add_watch($fd, $unrecordedDir, self::IN_CREATE | self::IN_ISDIR);

        $pathByWdBefore = $this->getPrivateProperty($watcher, 'pathByWd');
        $watchedPathsBefore = $this->getPrivateProperty($watcher, 'watchedPaths');

        mkdir($unrecordedDir . '/child', 0700);
        $this->waitForInotifyEvents($watcher);
        $this->invokeOnNotify($watcher, $fd);

        $this->assertSame(
            $pathByWdBefore,
            $this->getPrivateProperty($watcher, 'pathByWd'),
            'an event for an unknown watch descriptor must not register a watch',
        );
        $this->assertSame(
            $watchedPathsBefore,
            $this->getPrivateProperty($watcher, 'watchedPaths'),
            'an event for an unknown watch descriptor must not touch watchedPaths',
        );
    }

    #[RequiresPhpExtension('inotify')]
    public function testMovedInDirectoryWithPreExistingChildrenIsWatched(): void
    {
        $tmpDir = $this->createTempDir();

        $staging = sys_get_temp_dir() . '/inotify_staging_' . bin2hex(random_bytes(4));
        mkdir($staging . '/nested', 0700, true);
        file_put_contents($staging . '/nested/cache.php', '<?php');

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        rename($staging, $tmpDir . '/moved');
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');
        $watchedPaths = $this->getPrivateProperty($watcher, 'watchedPaths');
        $this->assertContains($tmpDir . '/moved', $pathByWd, 'moved-in directory must be watched');
        $this->assertContains(
            $tmpDir . '/moved/nested',
            $pathByWd,
            'pre-existing child of a moved-in directory must be watched',
        );
        $this->assertArrayHasKey($tmpDir . '/moved', $watchedPaths);
        $this->assertArrayHasKey($tmpDir . '/moved/nested', $watchedPaths);
        $this->assertMapsConsistent($watcher);
    }

    #[RequiresPhpExtension('inotify')]
    public function testMovingWatchedDirectoryKeepsMapsConsistent(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/alpha', 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();
        $this->invokeDeferredWalk($watcher);

        rename($tmpDir . '/alpha', $tmpDir . '/beta');
        clearstatcache();
        $this->waitForInotifyEvents($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        $this->invokeOnNotify($watcher, $fd);

        $this->assertContains($tmpDir . '/beta', $this->getPrivateProperty($watcher, 'pathByWd'));
        $this->assertNotContains($tmpDir . '/alpha', $this->getPrivateProperty($watcher, 'pathByWd'));
        $watchedPaths = $this->getPrivateProperty($watcher, 'watchedPaths');
        $this->assertArrayHasKey($tmpDir . '/beta', $watchedPaths);
        $this->assertArrayNotHasKey($tmpDir . '/alpha', $watchedPaths);
        $this->assertMapsConsistent($watcher);
    }

    #[RequiresPhpExtension('inotify')]
    public function testMovedOutDirectoryIsDroppedAndRewatchedOnReturn(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/subdir', 0700);
        mkdir($tmpDir . '/subdir/nested', 0700);

        $outside = sys_get_temp_dir() . '/inotify_outside_' . bin2hex(random_bytes(4));
        mkdir($outside, 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();
        $this->invokeDeferredWalk($watcher);

        $fd = $this->getPrivateProperty($watcher, 'fd');
        \assert(\is_resource($fd));

        try {
            rename($tmpDir . '/subdir', $outside . '/subdir');
            clearstatcache();
            $this->waitForInotifyEvents($watcher);
            $this->invokeOnNotify($watcher, $fd);

            $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');
            $watchedPaths = $this->getPrivateProperty($watcher, 'watchedPaths');
            $this->assertNotContains($tmpDir . '/subdir', $pathByWd, 'moved-out directory must leave pathByWd');
            $this->assertNotContains($tmpDir . '/subdir/nested', $pathByWd, 'its watched children must leave pathByWd too');
            $this->assertArrayNotHasKey($tmpDir . '/subdir', $watchedPaths, 'moved-out directory must leave watchedPaths');
            $this->assertArrayNotHasKey(
                $tmpDir . '/subdir/nested',
                $watchedPaths,
                'its watched children must leave watchedPaths too',
            );
            $this->assertMapsConsistent($watcher);

            rename($outside . '/subdir', $tmpDir . '/subdir');
            clearstatcache();
            $this->waitForInotifyEvents($watcher);
            $this->invokeOnNotify($watcher, $fd);

            $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');
            $watchedPaths = $this->getPrivateProperty($watcher, 'watchedPaths');
            $this->assertContains($tmpDir . '/subdir', $pathByWd, 'moved-back directory must be watched again');
            $this->assertContains($tmpDir . '/subdir/nested', $pathByWd, 'moved-back child must be watched again');
            $this->assertArrayHasKey($tmpDir . '/subdir', $watchedPaths);
            $this->assertArrayHasKey($tmpDir . '/subdir/nested', $watchedPaths);
            $this->assertMapsConsistent($watcher);
        } finally {
            $this->removeDirectory($outside);
        }
    }

    #[RequiresPhpExtension('inotify')]
    public function testMovedOutMatchingFileTriggersReload(): void
    {
        $tmpDir = $this->createTempDir();
        file_put_contents($tmpDir . '/gone.php', '<?php');

        $outside = sys_get_temp_dir() . '/inotify_outside_' . bin2hex(random_bytes(4));
        mkdir($outside, 0700);

        $worker = $this->createMock(Worker::class);
        $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
        $this->setUpEventLoop();

        $watcher->start();

        try {
            rename($tmpDir . '/gone.php', $outside . '/gone.php');
            $this->waitForInotifyEvents($watcher);

            $fd = $this->getPrivateProperty($watcher, 'fd');
            $this->invokeOnNotify($watcher, $fd);

            $this->assertNotNull(
                $this->getPrivateProperty($watcher, 'reloadCallback'),
                'a matching file moved out of the tree must schedule a reload',
            );
        } finally {
            $this->removeDirectory($outside);
        }
    }

    public function testFailedInitializationIsSafeEvenWhenLoggingFails(): void
    {
        $code = <<<'PHP'
function inotify_init() { trigger_error('inotify init failed', E_USER_WARNING); return false; }
require $argv[1];
Workerman\Worker::$outputStream = fopen('php://stdout', 'w');
Workerman\Worker::$logFile = '/nonexistent/inotify-test/workerman.log';
Workerman\Worker::$globalEvent = new Workerman\Events\Select();
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$reflection = new ReflectionClass(CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\InotifyMonitorWatcher::class);
$watcher = $reflection->newInstanceWithoutConstructor();
$watcher->start();
echo "START_RETURNED";
PHP;
        $process = new \Symfony\Component\Process\Process([
            ...\CrazyGoat\WorkermanBundle\Test\IsolatedPhp::command(),
            '-r', $code, \dirname(__DIR__, 3) . '/vendor/autoload.php',
        ]);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertStringContainsString('START_RETURNED', $process->getOutput());
    }

    #[RequiresPhpExtension('inotify')]
    public function testFailedAddWatchWritesNoMapsAndLogsWarningOnce(): void
    {
        $tmpDir = $this->createTempDir();
        $logFile = $tmpDir . '/workerman.log';
        $originalLogFile = Worker::$logFile;
        $originalOutputStream = Worker::$outputStream;
        $testStream = \fopen('php://temp', 'w+');
        if ($testStream === false) {
            self::fail('Unable to open temp stream for test');
        }
        Worker::$outputStream = $testStream;
        Worker::$logFile = $logFile;

        try {
            $worker = $this->createMock(Worker::class);
            $watcher = $this->createWatcherWithSourceDir($worker, $tmpDir, ['*.php']);
            $this->setUpEventLoop();

            $watcher->start();

            $fd = $this->getPrivateProperty($watcher, 'fd');

            mkdir($tmpDir . '/ghost', 0700);
            $this->waitForInotifyEvents($watcher);
            rmdir($tmpDir . '/ghost');
            clearstatcache();
            $this->waitForInotifyEvents($watcher);

            $this->invokeOnNotify($watcher, $fd);

            $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');
            $this->assertSame(
                [$tmpDir, \dirname($tmpDir)],
                array_values($pathByWd),
                'a failed add_watch must not pollute pathByWd',
            );
            $this->assertArrayNotHasKey(
                $tmpDir . '/ghost',
                $this->getPrivateProperty($watcher, 'watchedPaths'),
                'a failed add_watch must not mark the path as watched',
            );

            $log = (string) file_get_contents($logFile);
            $this->assertStringContainsString('ghost', $log, 'the warning must name the failed path');
            $this->assertStringContainsString('max_user_watches', $log, 'the warning must point to the watch limit');

            mkdir($tmpDir . '/ghost', 0700);
            $this->waitForInotifyEvents($watcher);
            rmdir($tmpDir . '/ghost');
            clearstatcache();
            $this->waitForInotifyEvents($watcher);

            $this->invokeOnNotify($watcher, $fd);

            $log = (string) file_get_contents($logFile);
            $this->assertSame(1, substr_count($log, 'ghost'), 'the warning must be logged at most once per path');
        } finally {
            Worker::$logFile = $originalLogFile;
            Worker::$outputStream = $originalOutputStream;
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function removedAncestorProvider(): iterable
    {
        yield 'parent' => ['/a/b', false];
        yield 'grandparent' => ['/a', false];
        yield 'parent, recreated before the events are read' => ['/a/b', true];
    }

    #[RequiresPhpExtension('inotify')]
    #[DataProvider('removedAncestorProvider')]
    public function testSourceDirIsWatchedAgainAfterAncestorIsRecreated(string $removed, bool $atOnce): void
    {
        $tmpDir = $this->createTempDir();
        $sourceDir = $tmpDir . '/a/b/src';
        mkdir($sourceDir, 0700, true);

        $watcher = $this->createWatcherWithSourceDir($this->createMock(Worker::class), $sourceDir);
        $this->setUpEventLoop();
        $watcher->start();

        $this->removeDirectory($tmpDir . $removed);
        if (!$atOnce) {
            $this->processEvents($watcher);
        }
        mkdir($sourceDir, 0700, true);
        $this->processEvents($watcher);
        $this->clearPendingReload($watcher);

        file_put_contents($sourceDir . '/new.php', '<?php');
        $this->processEvents($watcher);

        $this->assertNotNull($this->getPrivateProperty($watcher, 'reloadCallback'));
    }

    #[RequiresPhpExtension('inotify')]
    public function testSourceDirCreatedStepByStepIsWatchedAgain(): void
    {
        $tmpDir = $this->createTempDir();
        $sourceDir = $tmpDir . '/a/b/src';
        mkdir($sourceDir, 0700, true);

        $watcher = $this->createWatcherWithSourceDir($this->createMock(Worker::class), $sourceDir);
        $this->setUpEventLoop();
        $watcher->start();

        $this->removeDirectory($tmpDir . '/a');
        $this->processEvents($watcher);

        foreach (['/a', '/a/b', '/a/b/src'] as $path) {
            mkdir($tmpDir . $path, 0700);
            $this->processEvents($watcher);
        }
        $this->clearPendingReload($watcher);

        file_put_contents($sourceDir . '/new.php', '<?php');
        $this->processEvents($watcher);

        $this->assertNotNull($this->getPrivateProperty($watcher, 'reloadCallback'));
    }

    #[RequiresPhpExtension('inotify')]
    public function testSourceFileIsWatchedAgainAfterItsParentIsRecreated(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/a', 0700);
        file_put_contents($tmpDir . '/a/settings.ini', 'v1');

        $watcher = $this->createWatcherWithSourceDir($this->createMock(Worker::class), $tmpDir . '/a/settings.ini');
        $this->setUpEventLoop();
        $watcher->start();

        $this->removeDirectory($tmpDir . '/a');
        $this->processEvents($watcher);
        mkdir($tmpDir . '/a', 0700);
        $this->processEvents($watcher);
        $this->clearPendingReload($watcher);

        file_put_contents($tmpDir . '/a/settings.ini', 'v2');
        $this->processEvents($watcher);

        $this->assertNotNull($this->getPrivateProperty($watcher, 'reloadCallback'));
    }

    #[RequiresPhpExtension('inotify')]
    public function testUnrelatedChangesInAWatchedAncestorDoNotReload(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir . '/a/src', 0700, true);

        $watcher = $this->createWatcherWithSourceDir($this->createMock(Worker::class), $tmpDir . '/a/src');
        $this->setUpEventLoop();
        $watcher->start();

        $this->removeDirectory($tmpDir . '/a');
        $this->processEvents($watcher);
        $this->clearPendingReload($watcher);

        mkdir($tmpDir . '/other', 0700);
        file_put_contents($tmpDir . '/other.php', '<?php');
        mkdir($tmpDir . '/a', 0700);
        file_put_contents($tmpDir . '/a/sibling.php', '<?php');
        $this->processEvents($watcher);

        $this->assertNull($this->getPrivateProperty($watcher, 'reloadCallback'));
    }

    private function processEvents(InotifyMonitorWatcher $watcher): void
    {
        $fd = $this->getPrivateProperty($watcher, 'fd');
        self::assertIsResource($fd);
        stream_set_blocking($fd, false);
        for ($read = [$fd], $write = null, $except = null; stream_select($read, $write, $except, 0, 100000) > 0; $read = [$fd]) {
            $this->invokeOnNotify($watcher, $fd);
        }
    }

    private function clearPendingReload(InotifyMonitorWatcher $watcher): void
    {
        (new \ReflectionProperty($watcher, 'reloadCallback'))->setValue($watcher, null);
    }

    private function setUpEventLoop(): void
    {
        $eventLoop = $this->createMock(EventInterface::class);
        $eventLoop->method('onReadable')->willReturnCallback(function (): void {
        });
        $eventLoop->method('delay')->willReturn(1);
        Worker::$globalEvent = $eventLoop;
    }

    private function waitForInotifyEvents(InotifyMonitorWatcher $watcher): void
    {
        $fd = $this->getPrivateProperty($watcher, 'fd');
        self::assertIsResource($fd, 'watcher must expose an inotify fd');

        $read = [$fd];
        $write = null;
        $except = null;
        $ready = @\stream_select($read, $write, $except, 1);

        self::assertNotFalse($ready, 'stream_select() on the inotify fd failed (interrupted?)');
        self::assertGreaterThan(
            0,
            $ready,
            'no inotify event became readable within 1s of the triggering syscall',
        );
    }

    private function createTempDir(): string
    {
        $this->tempDir = sys_get_temp_dir() . '/inotify_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0700, true);

        return $this->tempDir;
    }

    private function getPrivateProperty(object $object, string $property): mixed
    {
        $reflection = new \ReflectionProperty($object, $property);

        return $reflection->getValue($object);
    }

    private function invokeIsFlagSet(InotifyMonitorWatcher $watcher, int $check, int $flag): bool
    {
        $reflection = new \ReflectionMethod(InotifyMonitorWatcher::class, 'isFlagSet');

        /** @var bool */
        return $reflection->invoke($watcher, $check, $flag);
    }

    private function invokeDeferredWalk(InotifyMonitorWatcher $watcher): void
    {
        $reflection = new \ReflectionMethod(InotifyMonitorWatcher::class, 'deferredWalk');
        $reflection->invoke($watcher);
    }

    private function invokeOnNotify(InotifyMonitorWatcher $watcher, mixed $fd): void
    {
        $reflection = new \ReflectionMethod(InotifyMonitorWatcher::class, 'onNotify');
        $reflection->invoke($watcher, $fd);
    }

    private function createWatcherInstance(): InotifyMonitorWatcher
    {
        $reflection = new \ReflectionClass(InotifyMonitorWatcher::class);

        return $reflection->newInstanceWithoutConstructor();
    }

    /**
     * @param string[] $filePattern
     */
    private function createWatcherWithSourceDir(
        Worker $worker,
        string $sourceDir,
        array $filePattern = ['*.php'],
    ): InotifyMonitorWatcher {
        $watcher = FileMonitorWatcher::create($worker, [$sourceDir], $filePattern);
        self::assertInstanceOf(InotifyMonitorWatcher::class, $watcher);

        return $watcher;
    }

    private function assertMapsConsistent(InotifyMonitorWatcher $watcher): void
    {
        $pathByWd = $this->getPrivateProperty($watcher, 'pathByWd');
        $watchedPaths = $this->getPrivateProperty($watcher, 'watchedPaths');

        $this->assertCount(
            count($pathByWd),
            $watchedPaths,
            'pathByWd and watchedPaths must have equal sizes',
        );

        foreach ($pathByWd as $wd => $path) {
            $this->assertIsInt($wd, 'watch descriptors must be integers');
            $this->assertArrayHasKey($path, $watchedPaths, sprintf('path "%s" must be recorded as watched', $path));
        }
    }

    private function removeDirectory(string $dir): void
    {
        $files = \glob($dir . '/*');
        if (\is_array($files)) {
            foreach ($files as $file) {
                if (\is_dir($file)) {
                    $this->removeDirectory($file);
                } else {
                    \unlink($file);
                }
            }
        }
        @\rmdir($dir);
    }
}
