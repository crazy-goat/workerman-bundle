<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\MasterFingerprint;
use PHPUnit\Framework\TestCase;

final class MasterFingerprintTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/workerman_fingerprint_test_' . uniqid();
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testCaptureReturnsValidFingerprint(): void
    {
        $fingerprint = MasterFingerprint::capture();

        $this->assertGreaterThan(0, $fingerprint->pid, 'Captured PID must be positive');
        $this->assertGreaterThanOrEqual(0, $fingerprint->startTime, 'Captured start time must be non-negative');
        $this->assertGreaterThanOrEqual(0, $fingerprint->uid, 'Captured UID must be non-negative');
    }

    public function testToStringProducesPipeSeparatedFormat(): void
    {
        $fingerprint = new MasterFingerprint(1234, 5678, 1000);

        $this->assertSame('1234|5678|1000', $fingerprint->toString());
    }

    public function testFromStringParsesValidFormat(): void
    {
        $fingerprint = MasterFingerprint::fromString('1234|5678|1000');

        $this->assertNotNull($fingerprint);
        $this->assertSame(1234, $fingerprint->pid);
        $this->assertSame(5678, $fingerprint->startTime);
        $this->assertSame(1000, $fingerprint->uid);
    }

    public function testFromStringReturnsNullForEmptyString(): void
    {
        $this->assertNull(MasterFingerprint::fromString(''));
        $this->assertNull(MasterFingerprint::fromString('   '));
    }

    public function testFromStringReturnsNullForMalformedFormat(): void
    {
        $this->assertNull(MasterFingerprint::fromString('1234'));
        $this->assertNull(MasterFingerprint::fromString('1234|5678'));
        $this->assertNull(MasterFingerprint::fromString('1234|5678|1000|extra'));
    }

    public function testFromStringReturnsNullForNonNumericFields(): void
    {
        $this->assertNull(MasterFingerprint::fromString('abc|5678|1000'));
        $this->assertNull(MasterFingerprint::fromString('1234|xyz|1000'));
        $this->assertNull(MasterFingerprint::fromString('1234|5678|abc'));
    }

    public function testFromStringReturnsNullForZeroOrNegativePid(): void
    {
        $this->assertNull(MasterFingerprint::fromString('0|5678|1000'));
        $this->assertNull(MasterFingerprint::fromString('-1|5678|1000'));
    }

    public function testWriteToCreatesFileWithCorrectContent(): void
    {
        $fingerprint = new MasterFingerprint(1234, 5678, 1000);
        $path = $this->tmpDir . '/test.fingerprint';

        $fingerprint->writeTo($path);

        $this->assertFileExists($path);
        $this->assertSame('1234|5678|1000', file_get_contents($path));
    }

    public function testWriteToCreatesFileWith0600Permissions(): void
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $this->markTestSkipped('Permission test requires POSIX');
        }

        $fingerprint = new MasterFingerprint(1234, 5678, 1000);
        $path = $this->tmpDir . '/perms.fingerprint';

        $fingerprint->writeTo($path);

        $perms = fileperms($path) & 0777;
        $this->assertSame(0600, $perms, 'Fingerprint file must have 0600 permissions');
    }

    public function testWriteToOverwritesExistingFile(): void
    {
        $path = $this->tmpDir . '/overwrite.fingerprint';
        file_put_contents($path, 'old|content|here');

        $fingerprint = new MasterFingerprint(1234, 5678, 1000);
        $fingerprint->writeTo($path);

        $this->assertSame('1234|5678|1000', file_get_contents($path));
    }

    public function testWriteToCreatesDirectoryIfMissing(): void
    {
        $path = $this->tmpDir . '/subdir/test.fingerprint';

        $fingerprint = new MasterFingerprint(1234, 5678, 1000);
        $fingerprint->writeTo($path);

        $this->assertFileExists($path);
    }

    public function testWriteToThrowsWhenDirectoryCannotBeCreated(): void
    {
        $readOnlyDir = $this->makeReadOnlyDir();
        $path = $readOnlyDir . '/missing/test.fingerprint';

        try {
            $thrown = null;
            try {
                (new MasterFingerprint(1234, 5678, 1000))->writeTo($path);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }

            $this->assertNotNull($thrown, 'writeTo() must throw when the directory cannot be created');
            $this->assertStringContainsString('Unable to create directory', $thrown->getMessage());
            $this->assertSame([], $this->tempFilesIn($readOnlyDir));
        } finally {
            chmod($readOnlyDir, 0700);
        }
    }

    public function testWriteToThrowsWhenTempFileCannotBeCreated(): void
    {
        $readOnlyDir = $this->makeReadOnlyDir();
        $path = $readOnlyDir . '/test.fingerprint';

        try {
            $thrown = null;
            try {
                (new MasterFingerprint(1234, 5678, 1000))->writeTo($path);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }

            $this->assertNotNull($thrown, 'writeTo() must throw when the temp file cannot be created');
            $this->assertStringContainsString('Unable to create fingerprint temp file', $thrown->getMessage());
            $this->assertSame([], $this->tempFilesFor($path));
        } finally {
            chmod($readOnlyDir, 0700);
        }
    }

    public function testWriteToRemovesTempFileWhenRenameFails(): void
    {
        $target = $this->tmpDir . '/existing-directory';
        mkdir($target, 0700);

        $thrown = null;
        try {
            (new MasterFingerprint(1234, 5678, 1000))->writeTo($target);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'writeTo() must throw when the target is an existing directory');
        $this->assertStringContainsString('Unable to rename fingerprint temp file', $thrown->getMessage());
        $this->assertSame([], $this->tempFilesFor($target));
        $this->assertDirectoryExists($target);
    }

    public function testWriteToNamesTempFileWhenRenameAndUnlinkBothFail(): void
    {
        MasterFingerprintFailureStreamWrapper::register();
        MasterFingerprintFailureStreamWrapper::reset(unlinkFails: true);

        $logFile = $this->tmpDir . '/error.log';
        ini_set('error_log', $logFile);
        try {
            try {
                (new MasterFingerprint(1234, 5678, 1000))->writeTo('fingerprintfail://root/test.fingerprint');
                self::fail('Expected a RuntimeException when rename and unlink both fail.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Unable to rename fingerprint temp file', $e->getMessage());
                self::assertMatchesRegularExpression(
                    '#fingerprintfail://root/\.test\.fingerprint\.[0-9a-f]+\.tmp#',
                    $e->getMessage(),
                );
            }
        } finally {
            ini_restore('error_log');
        }

        $logContent = @file_get_contents($logFile);
        self::assertIsString($logContent, 'Failed to read error_log capture file.');
        self::assertMatchesRegularExpression(
            '#fingerprintfail://root/\.test\.fingerprint\.[0-9a-f]+\.tmp#',
            $logContent,
        );
        self::assertCount(1, MasterFingerprintFailureStreamWrapper::unlinkedPaths());
    }

    public function testWriteToThrowsAndCleansTempFileWhenChmodFails(): void
    {
        MasterFingerprintFailureStreamWrapper::register();
        MasterFingerprintFailureStreamWrapper::reset(chmodFails: true);

        $thrown = null;
        try {
            (new MasterFingerprint(1234, 5678, 1000))->writeTo('fingerprintfail://root/test.fingerprint');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'writeTo() must throw when chmod() fails');
        $this->assertStringContainsString('Unable to chmod fingerprint temp file', $thrown->getMessage());
        $this->assertCleanedUpWrapperTempFile();
    }

    public function testWriteToThrowsAndCleansTempFileWhenWriteFails(): void
    {
        MasterFingerprintFailureStreamWrapper::register();
        MasterFingerprintFailureStreamWrapper::reset(writeFails: true);

        $thrown = null;
        try {
            (new MasterFingerprint(1234, 5678, 1000))->writeTo('fingerprintfail://root/test.fingerprint');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'writeTo() must throw when fwrite() writes fewer bytes than expected');
        $this->assertStringContainsString('Unable to write fingerprint temp file', $thrown->getMessage());
        $this->assertCleanedUpWrapperTempFile();
    }

    private function assertCleanedUpWrapperTempFile(): void
    {
        $this->assertSame([], MasterFingerprintFailureStreamWrapper::openFiles(), 'The temp stream must be closed');
        $unlinked = MasterFingerprintFailureStreamWrapper::unlinkedPaths();
        $this->assertCount(1, $unlinked, 'The inner catch must unlink the temp file exactly once');
        $this->assertMatchesRegularExpression(
            '#^fingerprintfail://root/\.test\.fingerprint\.[0-9a-f]+\.tmp$#',
            $unlinked[0],
        );
        $this->assertSame(
            [['close', $unlinked[0]], ['unlink', $unlinked[0]]],
            MasterFingerprintFailureStreamWrapper::streamEvents(),
            'The temp stream must be closed by the production fclose() before it is unlinked',
        );
    }

    public function testReadFromReturnsNullWhenFileDoesNotExist(): void
    {
        $path = $this->tmpDir . '/nonexistent.fingerprint';

        $this->assertNull(MasterFingerprint::readFrom($path));
    }

    public function testReadFromReturnsNullWhenFileIsEmpty(): void
    {
        $path = $this->tmpDir . '/empty.fingerprint';
        file_put_contents($path, '');

        $this->assertNull(MasterFingerprint::readFrom($path));
    }

    public function testReadFromReturnsNullWhenFileIsMalformed(): void
    {
        $path = $this->tmpDir . '/malformed.fingerprint';
        file_put_contents($path, 'garbage');

        $this->assertNull(MasterFingerprint::readFrom($path));
    }

    public function testReadFromReturnsParsedFingerprint(): void
    {
        $path = $this->tmpDir . '/valid.fingerprint';
        file_put_contents($path, '1234|5678|1000');

        $fingerprint = MasterFingerprint::readFrom($path);

        $this->assertNotNull($fingerprint);
        $this->assertSame(1234, $fingerprint->pid);
        $this->assertSame(5678, $fingerprint->startTime);
        $this->assertSame(1000, $fingerprint->uid);
    }

    public function testWriteThenReadRoundTrip(): void
    {
        $original = new MasterFingerprint(42, 9999, 500);
        $path = $this->tmpDir . '/roundtrip.fingerprint';

        $original->writeTo($path);
        $loaded = MasterFingerprint::readFrom($path);

        $this->assertNotNull($loaded);
        $this->assertSame($original->pid, $loaded->pid);
        $this->assertSame($original->startTime, $loaded->startTime);
        $this->assertSame($original->uid, $loaded->uid);
    }

    public function testCaptureWriteReadRoundTrip(): void
    {
        $captured = MasterFingerprint::capture();
        $path = $this->tmpDir . '/capture.fingerprint';

        $captured->writeTo($path);
        $loaded = MasterFingerprint::readFrom($path);

        $this->assertNotNull($loaded);
        $this->assertSame($captured->pid, $loaded->pid);
        $this->assertSame($captured->startTime, $loaded->startTime);
        $this->assertSame($captured->uid, $loaded->uid);
    }

    private function makeReadOnlyDir(): string
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $this->markTestSkipped('Permission test requires POSIX');
        }

        if (\function_exists('posix_getuid') && \posix_getuid() === 0) {
            $this->markTestSkipped('Permission test cannot work as root');
        }

        $dir = $this->tmpDir . '/read-only-' . \bin2hex(\random_bytes(4));
        mkdir($dir, 0700, true);
        chmod($dir, 0500);

        if (is_writable($dir)) {
            chmod($dir, 0700);
            $this->markTestSkipped('Directory is still writable after chmod');
        }

        return $dir;
    }

    /**
     * @return list<string>
     */
    private function tempFilesFor(string $path): array
    {
        return $this->tempFilesIn(\dirname($path), \basename($path));
    }

    /**
     * @return list<string>
     */
    private function tempFilesIn(string $directory, ?string $basename = null): array
    {
        $pattern = $basename === null
            ? $directory . '/.*.tmp'
            : $directory . '/.' . $basename . '.*.tmp';
        $files = \glob($pattern);

        return \is_array($files) ? $files : [];
    }

    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                @rmdir($file->getRealPath());
            } else {
                @unlink($file->getRealPath());
            }
        }

        @rmdir($path);
    }
}

final class MasterFingerprintFailureStreamWrapper
{
    private const PROTOCOL = 'fingerprintfail';

    private static bool $registered = false;

    private static bool $chmodFails = false;

    private static bool $writeFails = false;

    private static bool $unlinkFails = false;

    /** @var array<string, true> */
    private static array $openFiles = [];

    /** @var list<string> */
    private static array $unlinkedPaths = [];

    /** @var list<array{0: string, 1: string}> */
    private static array $streamEvents = [];

    /**
     * @var resource|null
     */
    public $context;

    private string $path = '';

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        if (!@\stream_wrapper_register(self::PROTOCOL, self::class)) {
            throw new \RuntimeException('Unable to register the fingerprint failure stream wrapper.');
        }

        self::$registered = true;
    }

    public static function reset(bool $chmodFails = false, bool $writeFails = false, bool $unlinkFails = false): void
    {
        self::$chmodFails = $chmodFails;
        self::$writeFails = $writeFails;
        self::$unlinkFails = $unlinkFails;
        self::$openFiles = [];
        self::$unlinkedPaths = [];
        self::$streamEvents = [];
    }

    /**
     * @return list<string>
     */
    public static function openFiles(): array
    {
        return \array_keys(self::$openFiles);
    }

    /**
     * @return list<string>
     */
    public static function unlinkedPaths(): array
    {
        return self::$unlinkedPaths;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function streamEvents(): array
    {
        return self::$streamEvents;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        if (!\str_starts_with($path, self::PROTOCOL . '://')) {
            return false;
        }

        return ['mode' => 0040700] + \array_fill(0, 13, 0);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (!\str_starts_with($mode, 'x')) {
            return false;
        }

        $this->path = $path;
        self::$openFiles[$path] = true;

        if (($options & \STREAM_USE_PATH) === \STREAM_USE_PATH) {
            $openedPath = $path;
        }

        return true;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        if ($option === \STREAM_META_ACCESS) {
            return !self::$chmodFails;
        }

        return true;
    }

    public function stream_write(string $data): int
    {
        if (self::$writeFails) {
            return 0;
        }

        return \strlen($data);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        self::$streamEvents[] = ['close', $this->path];
        unset(self::$openFiles[$this->path]);
    }

    public function unlink(string $path): bool
    {
        self::$unlinkedPaths[] = $path;
        self::$streamEvents[] = ['unlink', $path];

        if (self::$unlinkFails) {
            return false;
        }

        return true;
    }
}
