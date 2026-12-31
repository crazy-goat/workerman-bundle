<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Exception\StaticFileMiddlewareException;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\HeadResponse;
use CrazyGoat\WorkermanBundle\Middleware\RootDirectory;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesRealPathCache;
use CrazyGoat\WorkermanBundle\Util\PathHash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\Protocols\Http\Response;

final class StaticFilesMiddlewareTest extends TestCase
{
    private string $rootDirectory;

    protected function setUp(): void
    {
        $this->rootDirectory = __DIR__ . '/data/public';
        if (!is_dir($this->rootDirectory)) {
            mkdir($this->rootDirectory, 0777, true);
        }
        file_put_contents($this->rootDirectory . '/test.txt', 'test file content');
        StaticFilesRealPathCache::resetCache();
        RootDirectory::allowMissing(false);
    }

    protected function tearDown(): void
    {
        if (file_exists($this->rootDirectory . '/test.txt')) {
            unlink($this->rootDirectory . '/test.txt');
        }
        if (is_dir($this->rootDirectory)) {
            rmdir($this->rootDirectory);
        }
    }

    #[DataProvider('invalidCharacterProvider')]
    public function testInvalidCharactersPassToNext(string $path): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest($path);
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(200);
        };

        $response = $middleware($request, $next);

        $this->assertTrue($called, "Next should be called for invalid path: $path");
        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCharacterProvider(): array
    {
        return [
            'NUL byte in path' => ["/test.txt\0"],
            'URL-encoded NUL prefix' => ['/%00/../etc/passwd'],
            'backslash in path' => ['/..\\test.txt'],
            'encoded backslash in path' => ['/%5C/../etc/passwd'],
        ];
    }

    public function testPrefixCollisionBlocked(): void
    {
        $siblingDir = dirname($this->rootDirectory) . '/public-other';
        @mkdir($siblingDir, 0777, true);

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/../public-other/test.txt');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(200);
            };

            $response = $middleware($request, $next);

            $this->assertTrue($called, 'Next should be called for prefix collision path');
            $this->assertEquals(200, $response->getStatusCode());
        } finally {
            if (is_dir($siblingDir)) {
                rmdir($siblingDir);
            }
        }
    }

    public function testMissingRootDirectoryThrows(): void
    {
        $this->expectException(StaticFileMiddlewareException::class);
        $this->expectExceptionMessage('Root directory does not exist');

        new StaticFilesMiddleware('/no/such/dir');
    }

    public function testSymlinkEscapingBlocked(): void
    {
        $targetDir = __DIR__ . '/data/outside';
        $linkPath = $this->rootDirectory . '/escape_link';

        try {
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0777, true);
            }
            file_put_contents($targetDir . '/secret.txt', 'secret content');

            if (!file_exists($linkPath)) {
                symlink($targetDir, $linkPath);
            }

            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/escape_link/secret.txt');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(200);
            };

            $response = $middleware($request, $next);

            $this->assertTrue($called, 'Next should be called for symlink escaping path');
            $this->assertEquals(200, $response->getStatusCode());
        } finally {
            if (file_exists($linkPath)) {
                unlink($linkPath);
            }
            if (file_exists($targetDir . '/secret.txt')) {
                unlink($targetDir . '/secret.txt');
            }
            if (is_dir($targetDir)) {
                rmdir($targetDir);
            }
        }
    }

    public function testSymlinkInsideRootAllowedWhenFollowSymlinksEnabled(): void
    {
        $linkPath = $this->rootDirectory . '/linked';
        $subDir = $this->rootDirectory . '/subdir';

        try {
            if (!is_dir($subDir)) {
                mkdir($subDir, 0777, true);
            }
            file_put_contents($subDir . '/linked_file.txt', 'linked content');

            if (!file_exists($linkPath)) {
                symlink($subDir, $linkPath);
            }

            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], true);

            $request = $this->createRequest('/linked/linked_file.txt');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $middleware($request, $next);

            $this->assertFalse($called, 'Next should not be called for symlink inside root when followSymlinks enabled');
        } finally {
            if (file_exists($linkPath)) {
                unlink($linkPath);
            }
            if (file_exists($subDir . '/linked_file.txt')) {
                unlink($subDir . '/linked_file.txt');
            }
            if (is_dir($subDir)) {
                rmdir($subDir);
            }
        }
    }

    public function testSymlinkInsideRootBlockedByDefault(): void
    {
        $linkPath = $this->rootDirectory . '/linked';
        $subDir = $this->rootDirectory . '/subdir';

        try {
            if (!is_dir($subDir)) {
                mkdir($subDir, 0777, true);
            }
            file_put_contents($subDir . '/linked_file.txt', 'linked content');

            if (!file_exists($linkPath)) {
                symlink($subDir, $linkPath);
            }

            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/linked/linked_file.txt');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertTrue($called, 'Next should be called for symlink when followSymlinks is disabled');
            $this->assertEquals(404, $response->getStatusCode());
        } finally {
            if (file_exists($linkPath)) {
                unlink($linkPath);
            }
            if (file_exists($subDir . '/linked_file.txt')) {
                unlink($subDir . '/linked_file.txt');
            }
            if (is_dir($subDir)) {
                rmdir($subDir);
            }
        }
    }

    public function testRegularFileStillServedWithFollowSymlinksDisabled(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(404);
        };

        $middleware($request, $next);

        $this->assertFalse($called, 'Next should not be called for regular file with followSymlinks disabled');
    }

    public function testSymlinkEscapingBlockedWithFollowSymlinksEnabled(): void
    {
        $targetDir = __DIR__ . '/data/outside';
        $linkPath = $this->rootDirectory . '/escape_link';

        try {
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0777, true);
            }
            file_put_contents($targetDir . '/secret.txt', 'secret content');

            if (!file_exists($linkPath)) {
                symlink($targetDir, $linkPath);
            }

            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], true);

            $request = $this->createRequest('/escape_link/secret.txt');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(200);
            };

            $response = $middleware($request, $next);

            $this->assertTrue($called, 'Next should be called for symlink escaping path even with followSymlinks enabled');
            $this->assertEquals(200, $response->getStatusCode());
        } finally {
            if (file_exists($linkPath)) {
                unlink($linkPath);
            }
            if (file_exists($targetDir . '/secret.txt')) {
                unlink($targetDir . '/secret.txt');
            }
            if (is_dir($targetDir)) {
                rmdir($targetDir);
            }
        }
    }

    #[DataProvider('pathTraversalProvider')]
    public function testPathTraversalBlocked(string $path): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest($path);
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(200);
        };

        $response = $middleware($request, $next);

        $this->assertTrue($called, "Next should be called for path: $path");
        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pathTraversalProvider(): array
    {
        return [
            'classic path traversal' => ['../../../etc/passwd'],
            'pattern with dots and slashes' => ['....//etc/passwd'],
            'multiple dot combinations' => ['....//....//etc/passwd'],
            'url encoded dots' => ['%2e%2e%2f%2e%2e%2f%2e%2e%2fetc%2fpasswd'],
            'double url encoded' => ['%252e%252e%252f%252e%252e%252f%252e%252e%252fetc%252fpasswd'],
            'path traversal in middle' => ['test.txt/../../../etc/passwd'],
            'dot dot slash at start' => ['../readme.txt'],
        ];
    }

    public function testValidFileServed(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(404);
        };

        $middleware($request, $next);

        $this->assertFalse($called, "Next should not be called for valid file");
    }

    public function testPercentEncodedSpaceAndUtf8NamesAreServed(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $spaceFile = $this->rootDirectory . '/hello world.txt';
        $utf8File = $this->rootDirectory . '/' . rawurldecode('za%C5%BC%C3%B3%C5%82%C4%87.txt');
        file_put_contents($spaceFile, 'space content');
        file_put_contents($utf8File, 'utf8 content');

        try {
            $next = (static fn(Request $request): Response => new Response(404));

            $spaceResponse = $middleware($this->createRequest('/hello%20world.txt'), $next);
            $this->assertSame(200, $spaceResponse->getStatusCode(), 'A %20-encoded space name must be served');

            $utf8Response = $middleware($this->createRequest('/za%C5%BC%C3%B3%C5%82%C4%87.txt'), $next);
            $this->assertSame(200, $utf8Response->getStatusCode(), 'A percent-encoded UTF-8 name must be served');
        } finally {
            if (file_exists($spaceFile)) {
                unlink($spaceFile);
            }
            if (file_exists($utf8File)) {
                unlink($utf8File);
            }
        }
    }

    #[DataProvider('encodedTraversalProvider')]
    public function testEncodedTraversalAndDoubleEncodingPassToNext(string $path): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest($path);
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(200);
        };

        $response = $middleware($request, $next);

        $this->assertTrue($called, "Next should be called for encoded path: $path");
        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function encodedTraversalProvider(): array
    {
        return [
            'encoded dot-dot slash' => ['/%2e%2e/test.txt'],
            'encoded NUL' => ['/%00/test.txt'],
            'double-encoded dots stay a literal name' => ['/%252e%252e/test.txt'],
            'encoded backslash' => ['/%5C..%5Ctest.txt'],
        ];
    }

    public function testNonExistentFilePassesToNext(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/nonexistent.txt');
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(404);
        };

        $response = $middleware($request, $next);

        $this->assertTrue($called, "Next should be called for non-existent file");
        $this->assertEquals(404, $response->getStatusCode());
    }

    public function testSymlinkNegativeCacheRespectsMaxSize(): void
    {
        $linkPath = $this->rootDirectory . '/assets';
        $subDir = $this->rootDirectory . '/realdir';

        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $next = fn(Request $req): Response => new Response(404);

        try {
            if (!is_dir($subDir)) {
                mkdir($subDir, 0777, true);
            }
            if (!file_exists($linkPath)) {
                symlink($subDir, $linkPath);
            }

            $cacheCount = static fn(): int => count(StaticFilesRealPathCache::cache());

            $maxSizeReflection = new \ReflectionClassConstant(StaticFilesMiddleware::class, 'CACHE_MAX_SIZE');
            $maxSize = $maxSizeReflection->getValue();
            assert(is_int($maxSize));

            $requestAt = fn(int $i): Request => $this->createRequest(sprintf('/assets/pad-%d.css', $i));
            $batchSize = 5 * $maxSize;

            for ($i = 0; $i < $batchSize; $i++) {
                $middleware($requestAt($i), $next);
            }
            $countAfterFirstBatch = $cacheCount();

            $this->assertLessThanOrEqual($maxSize, $countAfterFirstBatch, 'Negative cache must never exceed CACHE_MAX_SIZE');

            for ($i = $batchSize; $i < 2 * $batchSize; $i++) {
                $middleware($requestAt($i), $next);
            }
            $this->assertSame($countAfterFirstBatch, $cacheCount(), 'Cache size must stay stable across batches');

            $called = false;
            $nextBlocking = function (Request $req) use (&$called): Response {
                $called = true;

                return new Response(404);
            };
            $middleware($requestAt(0), $nextBlocking);

            $this->assertTrue($called, 'Symlink-traversing path should still be rejected');
        } finally {
            if (file_exists($linkPath)) {
                unlink($linkPath);
            }
            if (is_dir($subDir)) {
                rmdir($subDir);
            }
        }
    }

    public function testEvictionRemovesLeastRecentlyUsedEntry(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $next = fn(Request $req): Response => new Response(404);

        $cache = static fn(): array => StaticFilesRealPathCache::cache();

        $maxSizeReflection = new \ReflectionClassConstant(StaticFilesMiddleware::class, 'CACHE_MAX_SIZE');
        $maxSize = $maxSizeReflection->getValue();
        assert(is_int($maxSize));

        $indexOf = fn(string $path): string => $path . "\0" . '0' . "\0" . realpath($this->rootDirectory);

        $paths = [];
        for ($i = 0; $i <= $maxSize; $i++) {
            $paths[$i] = sprintf('/lru-pad-%d.css', $i);
            $middleware($this->createRequest($paths[$i]), $next);
        }

        $this->assertCount($maxSize, $cache(), 'Cache must stay bounded at CACHE_MAX_SIZE');

        $oldest = $paths[1];
        $secondOldest = $paths[2];
        $this->assertArrayHasKey($indexOf($oldest), $cache());
        $this->assertArrayHasKey($indexOf($secondOldest), $cache());

        $middleware($this->createRequest($oldest), $next);

        $middleware($this->createRequest('/lru-evictor.css'), $next);

        $this->assertArrayHasKey($indexOf($oldest), $cache(), 'The most recently used entry must survive eviction');
        $this->assertArrayNotHasKey($indexOf($secondOldest), $cache(), 'The least-recently-used entry must be evicted');
        $this->assertCount($maxSize, $cache(), 'Cache must stay bounded at CACHE_MAX_SIZE');
    }

    public function testStaleCacheEntryIsRemovedAndPathResolvedAgain(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $next = fn(Request $req): Response => new Response(404);

        $this->assertSame(200, $middleware($this->createRequest('/test.txt'), $next)->getStatusCode());

        $cacheIndex = '/test.txt' . "\0" . '0' . "\0" . realpath($this->rootDirectory);
        $cache = &StaticFilesRealPathCache::all();
        $this->assertArrayHasKey($cacheIndex, $cache);
        $this->assertSame($this->rootDirectory . '/test.txt', $cache[$cacheIndex]['path']);

        $ttlReflection = new \ReflectionClassConstant(StaticFilesMiddleware::class, 'CACHE_TTL');
        $ttl = $ttlReflection->getValue();
        assert(is_int($ttl));

        $cache[$cacheIndex]['time'] = time() - $ttl - 1;
        unlink($this->rootDirectory . '/test.txt');

        $called = false;
        $nextTracking = function (Request $req) use (&$called): Response {
            $called = true;

            return new Response(404);
        };

        $response = $middleware($this->createRequest('/test.txt'), $nextTracking);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertTrue($called, 'The stale entry must be discarded and the path probed again');
        $this->assertFalse($cache[$cacheIndex]['path'], 'A re-probe of the deleted file must store a negative entry');
    }

    public function testImplausiblyLongPathSkippedFromCacheButStillServed(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $next = fn(Request $req): Response => new Response(404);

        $indexOf = fn(string $path): string => $path . "\0" . '0' . "\0" . realpath($this->rootDirectory);

        $segments = array_fill(0, 5, str_repeat('q', 110));
        $deepDir = implode('/', $segments);
        $servedPath = '/' . $deepDir . '/asset.txt';

        $directory = $this->rootDirectory . '/' . $deepDir;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory . '/asset.txt', 'long-path payload');

        try {
            $response = $middleware($this->createRequest($servedPath), $next);
            $this->assertSame(200, $response->getStatusCode(), 'A file under an implausibly long path must still be served');
            $this->assertArrayNotHasKey(
                $indexOf($servedPath),
                StaticFilesRealPathCache::cache(),
                'Implausibly long served-path keys must never enter the cache',
            );

            $missingPath = '/' . str_repeat('x', 600);
            $this->assertSame(404, $middleware($this->createRequest($missingPath), $next)->getStatusCode());
            $this->assertArrayNotHasKey(
                $indexOf($missingPath),
                StaticFilesRealPathCache::cache(),
                'Implausibly long negative keys must never enter the cache',
            );
        } finally {
            @unlink($directory . '/asset.txt');

            $dir = $directory;
            while ($segments !== []) {
                if (is_dir($dir)) {
                    @rmdir($dir);
                }
                array_pop($segments);
                $dir = $this->rootDirectory . ($segments === [] ? '' : '/' . implode('/', $segments));
            }
        }
    }

    public function testSymlinkRejectionHitKeepsFixedTtl(): void
    {
        $linkPath = $this->rootDirectory . '/assets';
        $subDir = $this->rootDirectory . '/realdir';

        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        try {
            if (!is_dir($subDir)) {
                mkdir($subDir, 0777, true);
            }
            if (!file_exists($linkPath)) {
                symlink($subDir, $linkPath);
            }

            $path = '/assets/secret.txt';
            $called = 0;
            $next = function (Request $req) use (&$called): Response {
                $called++;

                return new Response(404);
            };

            $cacheIndex = function () use ($middleware, $path): string {
                $rootRealPathReflection = new \ReflectionProperty($middleware, 'rootRealPath');
                $rootRealPath = $rootRealPathReflection->getValue($middleware);
                assert(is_string($rootRealPath));

                return $path . "\0" . '0' . "\0" . $rootRealPath;
            };

            $storedTime = function () use ($cacheIndex): ?int {
                $entry = StaticFilesRealPathCache::cache()[$cacheIndex()] ?? null;

                return is_array($entry) && is_int($entry['time']) ? $entry['time'] : null;
            };

            $middleware($this->createRequest($path), $next);
            $timeAfterWarm = $storedTime();
            $this->assertNotNull($timeAfterWarm, 'Rejected path should be present in the negative cache');

            sleep(1);
            $middleware($this->createRequest($path), $next);

            $this->assertSame($timeAfterWarm, $storedTime(), 'A cache hit must not refresh the TTL timestamp');
            $this->assertSame(2, $called, 'Every symlink-traversing request must fall through to $next');
        } finally {
            if (file_exists($linkPath)) {
                unlink($linkPath);
            }
            if (is_dir($subDir)) {
                rmdir($subDir);
            }
        }
    }

    private function createRequest(string $path, string $method = 'GET'): Request
    {
        $buffer = "$method $path HTTP/1.1\r\nHost: localhost\r\n\r\n";
        return new Request($buffer);
    }

    public function testDotfilePathComponentBlockedReturns404(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $hiddenDir = $this->rootDirectory . '/.hidden';
        if (!is_dir($hiddenDir)) {
            mkdir($hiddenDir, 0777, true);
        }
        file_put_contents($hiddenDir . '/test.txt', 'hidden file');

        try {
            $request = $this->createRequest('/.hidden/test.txt');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for dotfile path component');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for dotfile');
        } finally {
            unlink($hiddenDir . '/test.txt');
            rmdir($hiddenDir);
        }
    }

    public function testNestedHtaccessBlockedReturns404(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $nestedDir = $this->rootDirectory . '/nested';
        mkdir($nestedDir);
        file_put_contents($nestedDir . '/.htaccess', 'deny all');

        try {
            $request = $this->createRequest('/nested/.htaccess');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for nested .htaccess');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for nested .htaccess');

            $rootPathReflection = new \ReflectionProperty($middleware, 'rootRealPath');
            $rootPath = $rootPathReflection->getValue($middleware);
            $this->assertIsString($rootPath);
            $pathReflection = new \ReflectionMethod($middleware, 'isFilePathBlocked');
            $this->assertTrue($pathReflection->invoke($middleware, $rootPath . '\\nested\\.htaccess'));
        } finally {
            unlink($nestedDir . '/.htaccess');
            rmdir($nestedDir);
        }
    }

    public function testDotfileBlockedReturns404(): void
    {
        $dotfile = $this->rootDirectory . '/.secret';
        file_put_contents($dotfile, 'secret');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/.secret');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for dotfile');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404');
        } finally {
            unlink($dotfile);
        }
    }

    public function testPhpFileBlockedReturns404(): void
    {
        $phpFile = $this->rootDirectory . '/malicious.php';
        file_put_contents($phpFile, '<?php echo "hacked";');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/malicious.php');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for .php file');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for .php');
        } finally {
            unlink($phpFile);
        }
    }

    public function testEnvironFileBlockedReturns404(): void
    {
        $envFile = $this->rootDirectory . '/.env';
        file_put_contents($envFile, 'DB_PASSWORD=secret');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/.env');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for .env file');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for .env');
        } finally {
            unlink($envFile);
        }
    }

    public function testEnvironProdFileBlockedReturns404(): void
    {
        $envProdFile = $this->rootDirectory . '/.env.prod';
        file_put_contents($envProdFile, 'DB_PASSWORD=prod-secret');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/.env.prod');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for .env.prod file');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for .env.prod');
        } finally {
            unlink($envProdFile);
        }
    }

    public function testComposerFilesBlockedReturns404(): void
    {
        $composerFile = $this->rootDirectory . '/composer.json';
        file_put_contents($composerFile, '{"name": "test"}');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/composer.json');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for composer.json');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for composer.json');
        } finally {
            unlink($composerFile);
        }
    }

    public function testComposerLockBlockedReturns404(): void
    {
        $composerLockFile = $this->rootDirectory . '/composer.lock';
        file_put_contents($composerLockFile, '{"packages": []}');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/composer.lock');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for composer.lock');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for composer.lock');
        } finally {
            unlink($composerLockFile);
        }
    }

    public function testGitBlobBlockedReturns404(): void
    {
        $gitDir = $this->rootDirectory . '/.git';
        if (!is_dir($gitDir)) {
            mkdir($gitDir, 0777, true);
        }
        file_put_contents($gitDir . '/HEAD', 'ref: refs/heads/main');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/.git/HEAD');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for .git/HEAD');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for .git objects');
        } finally {
            unlink($gitDir . '/HEAD');
            rmdir($gitDir);
        }
    }

    #[DataProvider('blockedExtensionProvider')]
    public function testBlockedExtensionsReturn404(string $fileName, string $extension): void
    {
        $file = $this->rootDirectory . '/' . $fileName;
        file_put_contents($file, 'x');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/' . $fileName);
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, "Next should NOT be called for .$extension file");
            $this->assertEquals(404, $response->getStatusCode(), "Should return 404 for .$extension");
        } finally {
            unlink($file);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function blockedExtensionProvider(): array
    {
        return [
            'PHP file' => ['test.php', 'php'],
            'PHAR file' => ['app.phar', 'phar'],
            'PHTML file' => ['index.phtml', 'phtml'],
            'PHP source-highlight file' => ['index.phps', 'phps'],
            'Legacy include file' => ['config.inc', 'inc'],
            'Backup file' => ['index.php.bak', 'bak'],
            'Patch original file' => ['index.php.orig', 'orig'],
            'Rejected patch hunk' => ['index.php.rej', 'rej'],
            'Interrupted save' => ['config.php.save', 'save'],
            'Vim swap file' => ['index.php.swp', 'swp'],
            'Vim swap file (newer)' => ['index.php.swo', 'swo'],
            'Temp file' => ['config.php.tmp', 'tmp'],
            'Old version' => ['config.php.old', 'old'],
            'Distribution template' => ['config.inc.dist', 'dist'],
            'Plain distribution template' => ['config.dist', 'dist'],
            'Exported backup' => ['export.bak', 'bak'],
            'SQL dump' => ['backup.sql', 'sql'],
            'Log file' => ['app.log', 'log'],
            'PEM private key' => ['id_rsa.pem', 'pem'],
            'SSH key' => ['id_rsa.key', 'key'],
            'Certificate' => ['server.crt', 'crt'],
            'SQLite database' => ['app.sqlite', 'sqlite'],
            'SQLite3 database' => ['app.sqlite3', 'sqlite3'],
            'Database file' => ['app.db', 'db'],
        ];
    }

    #[DataProvider('blockedExtensionProvider')]
    public function testBlockedExtensionsTakePrecedenceOverAllowlist(string $fileName, string $extension): void
    {
        $file = $this->rootDirectory . '/' . $fileName;
        file_put_contents($file, 'x');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [$extension]);
            $request = $this->createRequest('/' . $fileName);
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, "Next should NOT be called for .$extension file");
            $this->assertEquals(404, $response->getStatusCode(), "Should return 404 for .$extension");
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('backupSuffixFileProvider')]
    public function testBackupSuffixFilesBlockedReturn404(string $fileName): void
    {
        $file = $this->rootDirectory . '/' . $fileName;
        file_put_contents($file, '<?php $DB_PASS = "s3cr3t";');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/' . $fileName);
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, "Next should NOT be called for backup-suffix file: $fileName");
            $this->assertEquals(404, $response->getStatusCode(), "Should return 404 for backup-suffix file: $fileName");
        } finally {
            unlink($file);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function backupSuffixFileProvider(): array
    {
        return [
            'vim backup of PHP file' => ['index.php~'],
            'vim backup of stylesheet' => ['style.css~'],
        ];
    }

    public function testEmacsAutosaveSuffixBlocked(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $reflection = new \ReflectionMethod($middleware, 'isComponentBlocked');

        $this->assertTrue($reflection->invoke($middleware, '#index.php#'));
        $this->assertTrue($reflection->invoke($middleware, '#style.css#'));
    }

    #[DataProvider('compoundExtensionProvider')]
    public function testCompoundExtensionBlockedReturn404(string $fileName): void
    {
        $file = $this->rootDirectory . '/' . $fileName;
        file_put_contents($file, '<?php $DB_PASS = "s3cr3t";');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/' . $fileName);
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, "Next should NOT be called for compound-extension file: $fileName");
            $this->assertEquals(404, $response->getStatusCode(), "Should return 404 for compound-extension file: $fileName");
        } finally {
            unlink($file);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function compoundExtensionProvider(): array
    {
        return [
            'PHP source with backup extension' => ['x.php.bak'],
            'blocked segment before a safe extension' => ['x.php.txt'],
            'compressed PHAR' => ['x.phar.gz'],
            'PHP source with save suffix' => ['config.php.save'],
            'PHTML with orig suffix' => ['index.phtml.orig'],
            'compressed SQL dump' => ['secrets.sql.gz'],
        ];
    }

    public function testLegitimateCompoundExtensionsStillServed(): void
    {
        $files = ['app.js.map', 'font.woff2', 'lib.tar.gz', 'app.dist.js'];
        foreach ($files as $fileName) {
            file_put_contents($this->rootDirectory . '/' . $fileName, 'x');
        }

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);
            $next = fn(Request $req): Response => new Response(404);

            foreach ($files as $fileName) {
                $response = $middleware($this->createRequest('/' . $fileName), $next);
                $this->assertSame(200, $response->getStatusCode(), "Legitimate asset should be served: $fileName");
            }
        } finally {
            foreach ($files as $fileName) {
                @unlink($this->rootDirectory . '/' . $fileName);
            }
        }
    }

    public function testResidueSuffixDirectoriesAreNotBlocked(): void
    {
        $dir = $this->rootDirectory . '/assets.dist';
        $backupDir = $this->rootDirectory . '/backup.bak';
        mkdir($dir);
        mkdir($backupDir);
        file_put_contents($dir . '/logo.png', 'png');
        file_put_contents($backupDir . '/style.css', 'css');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);
            $next = fn(Request $req): Response => new Response(404);

            foreach (['/assets.dist/logo.png', '/backup.bak/style.css'] as $path) {
                $response = $middleware($this->createRequest($path), $next);
                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    "Asset under a residue-suffix directory should be served: $path",
                );
            }
        } finally {
            @unlink($dir . '/logo.png');
            @unlink($backupDir . '/style.css');
            @rmdir($dir);
            @rmdir($backupDir);
        }
    }

    public function testBackupFileBlockedIsIndistinguishableFromMissingFile(): void
    {
        $blockedFile = $this->rootDirectory . '/index.php~';
        file_put_contents($blockedFile, '<?php $DB_PASS = "s3cr3t";');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);
            $next = fn(Request $req): Response => new Response(404);

            $blockedResponse = $middleware($this->createRequest('/index.php~'), $next);
            $missingResponse = $middleware($this->createRequest('/missing'), $next);

            $this->assertSame($missingResponse->getStatusCode(), $blockedResponse->getStatusCode());
            $this->assertSame($missingResponse->rawBody(), $blockedResponse->rawBody());
        } finally {
            unlink($blockedFile);
        }
    }

    public function testAllowedExtensionsWhitelistServing(): void
    {
        $cssFile = $this->rootDirectory . '/style.css';
        file_put_contents($cssFile, 'body { color: red; }');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);

            $request = $this->createRequest('/style.css');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for allowed extension');
        } finally {
            unlink($cssFile);
        }
    }

    public function testAllowedExtensionsWhitelistBlocking(): void
    {
        $jsonFile = $this->rootDirectory . '/data.json';
        file_put_contents($jsonFile, '{"key": "value"}');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);

            $request = $this->createRequest('/data.json');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for disallowed extension');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for disallowed extension');
        } finally {
            unlink($jsonFile);
        }
    }

    public function testAllowlistMismatchFallsThroughWhenNoFileExists(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css']);
        $nextCalled = false;
        $response = $middleware($this->createRequest('/assets/image.png'), static function (Request $request) use (&$nextCalled): Response {
            $nextCalled = true;

            return new Response(200);
        });

        self::assertTrue($nextCalled);
        self::assertSame(200, $response->getStatusCode());

        $mismatch = new \ReflectionMethod($middleware, 'isAllowlistExtensionMismatch');
        self::assertFalse($mismatch->invoke($middleware, '/assets/image.css'));
        self::assertTrue($mismatch->invoke($middleware, '/assets.dist/logo.png'));
        self::assertFalse($mismatch->invoke($middleware, '/assets/.hidden'));
        self::assertFalse($mismatch->invoke($middleware, '/assets/no-extension'));
        self::assertFalse($mismatch->invoke($middleware, '/assets/'));
        self::assertFalse($mismatch->invoke($middleware, "/assets/invalid\0.png"));
        self::assertFalse($mismatch->invoke($middleware, '/assets/invalid%00.png'));
    }

    public function testAllowlistMismatchDoesNotShadowAppRoutes(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);

        foreach (['/sitemap.xml', '/feed.json', '/api/export.csv', '/users/john.doe'] as $path) {
            $nextCalled = false;
            $response = $middleware($this->createRequest($path), static function (Request $request) use (&$nextCalled): Response {
                $nextCalled = true;

                return new Response(200);
            });

            self::assertTrue($nextCalled, "Next should be called for $path");
            self::assertSame(200, $response->getStatusCode(), "App route $path should not get 404");
        }
    }

    public function testAllowlistFastPathDoesNotChangeDirectoryComponentSemantics(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory, ['png']);
        $directory = $this->rootDirectory . '/assets.dist';
        mkdir($directory);
        $file = $directory . '/logo.png';
        file_put_contents($file, 'image');

        try {
            $nextCalled = false;
            $response = $middleware($this->createRequest('/assets.dist/logo.png'), static function (Request $request) use (&$nextCalled): Response {
                $nextCalled = true;

                return new Response(404);
            });

            self::assertFalse($nextCalled);
            self::assertSame(200, $response->getStatusCode());
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function testAllowlistedFileInSubdirectoryIsServed(): void
    {
        $subDir = $this->rootDirectory . '/assets/css';
        mkdir($subDir, 0777, true);
        $cssFile = $subDir . '/app.css';
        file_put_contents($cssFile, 'body { color: red; }');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);

            $request = $this->createRequest('/assets/css/app.css');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for allowlisted file in subdirectory');
            $this->assertEquals(200, $response->getStatusCode(), 'Allowlisted file in subdirectory should be served');
        } finally {
            unlink($cssFile);
            rmdir($subDir);
            rmdir(dirname($subDir));
        }
    }

    public function testExtensionlessFileInSubdirectoryIsBlockedWithAllowlist(): void
    {
        $subDir = $this->rootDirectory . '/subdir';
        mkdir($subDir, 0777, true);
        $secretFile = $subDir . '/Dockerfile';
        file_put_contents($secretFile, 'sensitive content');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);

            $request = $this->createRequest('/subdir/Dockerfile');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for extensionless file in subdirectory');
            $this->assertEquals(404, $response->getStatusCode(), 'Extensionless file in subdirectory should be blocked');
        } finally {
            unlink($secretFile);
            rmdir($subDir);
        }
    }

    public function testAllowlistedFileServedUnderResidueSuffixDirectory(): void
    {
        $dir = $this->rootDirectory . '/assets.dist';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/logo.png', 'png');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);

            $request = $this->createRequest('/assets.dist/logo.png');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for allowlisted file under residue-suffix directory');
            $this->assertEquals(200, $response->getStatusCode(), 'Allowlisted file under residue-suffix directory should be served');
        } finally {
            @unlink($dir . '/logo.png');
            @rmdir($dir);
        }
    }

    #[DataProvider('extensionlessFileProvider')]
    public function testExtensionlessFilesAreBlockedWithAllowlist(string $fileName): void
    {
        $file = $this->rootDirectory . '/' . $fileName;
        file_put_contents($file, 'sensitive content');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);

            $request = $this->createRequest('/' . $fileName);
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, "Next should NOT be called for extensionless file: $fileName");
            $this->assertEquals(404, $response->getStatusCode(), "Should return 404 for extensionless file: $fileName");
        } finally {
            unlink($file);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function extensionlessFileProvider(): array
    {
        return [
            'Dockerfile' => ['Dockerfile'],
            'SSH private key' => ['id_rsa'],
            'Database dump' => ['dump'],
        ];
    }

    public function testFileNameEndingWithDotIsBlockedByAllowlist(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);

        if (DIRECTORY_SEPARATOR === '\\') {
            $reflection = new \ReflectionMethod($middleware, 'isComponentBlocked');
            $this->assertTrue($reflection->invoke($middleware, 'index.php.'));

            return;
        }

        $file = $this->rootDirectory . '/index.php.';
        file_put_contents($file, 'sensitive content');

        try {
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($this->createRequest('/index.php.'), $next);

            $this->assertFalse($called, 'Next should NOT be called for a filename ending in a dot');
            $this->assertEquals(404, $response->getStatusCode());
        } finally {
            unlink($file);
        }
    }

    public function testAllowlistBlockedFileIsIndistinguishableFromMissingFile(): void
    {
        $blockedFile = $this->rootDirectory . '/Dockerfile';
        file_put_contents($blockedFile, 'sensitive content');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['css', 'js', 'png']);
            $next = fn(Request $req): Response => new Response(404);

            $blockedResponse = $middleware($this->createRequest('/Dockerfile'), $next);
            $missingResponse = $middleware($this->createRequest('/missing'), $next);

            $this->assertSame($missingResponse->getStatusCode(), $blockedResponse->getStatusCode());
            $this->assertSame($missingResponse->rawBody(), $blockedResponse->rawBody());
        } finally {
            unlink($blockedFile);
        }
    }

    public function testValidFileStillServed(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(404);
        };

        $middleware($request, $next);

        $this->assertFalse($called, 'Next should not be called for valid file');
    }

    public function testValidFileStillServedWithAllowlist(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory, ['txt', 'css', 'js']);

        $request = $this->createRequest('/test.txt');
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(404);
        };

        $middleware($request, $next);

        $this->assertFalse($called, 'Next should not be called for valid file with allowlist');
    }

    public function testUpperCaseComposerJsonBlocked(): void
    {
        $composerFile = $this->rootDirectory . '/Composer.json';
        file_put_contents($composerFile, '{"name": "test"}');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/Composer.json');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for uppercase Composer.json');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for uppercase Composer.json');
        } finally {
            unlink($composerFile);
        }
    }

    public function testMixedCasePackageJsonBlocked(): void
    {
        $packageFile = $this->rootDirectory . '/Package.json';
        file_put_contents($packageFile, '{"name": "test"}');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/Package.json');
            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertFalse($called, 'Next should NOT be called for Package.json');
            $this->assertEquals(404, $response->getStatusCode(), 'Should return 404 for Package.json');
        } finally {
            unlink($packageFile);
        }
    }

    public function testFileServedWithCacheHeaders(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $next = fn(): Response => new Response(404);

        $response = $middleware($request, $next);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertNotNull($response->getHeader('Last-Modified'));
        $this->assertNotNull($response->getHeader('ETag'));
        $this->assertEquals('public, max-age=3600, must-revalidate', $response->getHeader('Cache-Control'));
    }

    public function testNotModifiedWhenEtagMatches(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $next = fn(): Response => new Response(404);

        $response = $middleware($request, $next);
        $etag = $response->getHeader('ETag');
        assert(is_string($etag));

        $requestWithEtag = $this->createRequest('/test.txt');
        $requestWithEtag->setHeader('If-None-Match', $etag);

        $response304 = $middleware($requestWithEtag, $next);

        $this->assertEquals(304, $response304->getStatusCode());
    }

    public function testNotModifiedWhenIfNoneMatchWildcard(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $request->setHeader('If-None-Match', '*');

        $response = $middleware($request, fn(): Response => new Response(404));

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->rawBody(), 'A 304 response must not carry a body');
    }

    public function testNotModifiedWhenIfModifiedSinceFresh(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $next = fn(): Response => new Response(404);

        $response = $middleware($request, $next);
        $lastModified = $response->getHeader('Last-Modified');
        assert(is_string($lastModified));

        $requestWithIMS = $this->createRequest('/test.txt');
        $requestWithIMS->setHeader('If-Modified-Since', $lastModified);

        $response304 = $middleware($requestWithIMS, $next);

        $this->assertEquals(304, $response304->getStatusCode());
    }

    public function testNotModifiedWhenIfModifiedSinceAfterModification(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $next = fn(): Response => new Response(404);

        $futureDate = gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT';

        $requestWithIMS = $this->createRequest('/test.txt');
        $requestWithIMS->setHeader('If-Modified-Since', $futureDate);

        $response304 = $middleware($requestWithIMS, $next);

        $this->assertEquals(304, $response304->getStatusCode());
    }

    public function testModifiedWhenEtagDoesNotMatch(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $next = fn(): Response => new Response(404);

        $requestWithBadEtag = $this->createRequest('/test.txt');
        $requestWithBadEtag->setHeader('If-None-Match', '"non-matching-etag"');

        $response = $middleware($requestWithBadEtag, $next);

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testModifiedWhenIfModifiedSinceOlder(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $next = fn(): Response => new Response(404);

        $oldDate = gmdate('D, d M Y H:i:s', 0) . ' GMT';
        $requestWithOldIMS = $this->createRequest('/test.txt');
        $requestWithOldIMS->setHeader('If-Modified-Since', $oldDate);

        $response = $middleware($requestWithOldIMS, $next);

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function conditionalRequestProvider(): iterable
    {
        $future = 'If-Modified-Since: Fri, 01 Jan 2100 00:00:00 GMT';

        yield 'matching tag' => [['If-None-Match: {etag}'], 304];
        yield 'weak tag' => [['If-None-Match: W/{etag}'], 304];
        yield 'wildcard' => [['If-None-Match: *'], 304];
        yield 'list' => [['If-None-Match: "a", W/{etag} ,"b"'], 304];
        yield 'list with empty elements and no spaces' => [['If-None-Match: ,"a",,{etag},'], 304];
        yield 'comma inside another tag' => [['If-None-Match: "a,b", {etag}'], 304];
        yield 'several header lines' => [['If-None-Match: "a"', 'If-None-Match: {etag}'], 304];
        yield 'other tag' => [['If-None-Match: "other"'], 200];
        yield 'other tag and fresh date' => [['If-None-Match: "other"', $future], 200];
        yield 'empty value and fresh date' => [['If-None-Match:', $future], 200];
        yield 'unquoted tag and fresh date' => [['If-None-Match: {opaque}', $future], 200];
        yield 'unterminated tag' => [['If-None-Match: "{opaque}'], 200];
        yield 'matching tag and old date' => [['If-None-Match: {etag}', 'If-Modified-Since: Thu, 01 Jan 1970 00:00:00 GMT'], 304];
        yield 'date in the future' => [[$future], 304];
        yield 'rfc850 date' => [['If-Modified-Since: Friday, 01-Jan-38 00:00:00 GMT'], 304];
        yield 'asctime date' => [['If-Modified-Since: Fri Jan  1 00:00:00 2100'], 304];
        yield 'old date' => [['If-Modified-Since: Thu, 01 Jan 1970 00:00:00 GMT'], 200];
        yield 'not a date' => [['If-Modified-Since: garbage'], 200];
        yield 'empty date' => [['If-Modified-Since:'], 200];
        yield 'wrong weekday' => [['If-Modified-Since: Mon, 01 Jan 2100 00:00:00 GMT'], 200];
        yield 'day that does not exist' => [['If-Modified-Since: Wed, 31 Feb 2100 00:00:00 GMT'], 200];
        yield 'date with a NUL byte' => [["If-Modified-Since: Fri, 01 Jan 2100 00:00:00 GMT\0"], 200];
        yield 'relative time' => [['If-Modified-Since: tomorrow'], 200];
        yield 'two date lines' => [[$future, $future], 200];
        yield 'impossible date' => [['If-Modified-Since: Fri, 99 Foo 2100 00:00:00 GMT'], 200];
    }

    /**
     * @param list<string> $headerLines
     */
    #[DataProvider('conditionalRequestProvider')]
    public function testConditionalRequest(array $headerLines, int $expectedStatus): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $next = fn(): Response => new Response(404);
        $etag = $middleware($this->createRequest('/test.txt'), $next)->getHeader('ETag');
        assert(is_string($etag));

        $lines = strtr(implode("\r\n", $headerLines), ['{etag}' => $etag, '{opaque}' => trim($etag, '"')]);
        $response = $middleware(new Request("GET /test.txt HTTP/1.1\r\nHost: localhost\r\n{$lines}\r\n\r\n"), $next);

        $this->assertSame($expectedStatus, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, list<string>, string|null}>
     */
    public static function notModifiedRepresentationProvider(): iterable
    {
        yield 'GET' => ['GET', [], null];
        yield 'HEAD' => ['HEAD', [], null];
        yield 'precompressed plain' => ['GET', ['br'], null];
        yield 'precompressed br' => ['GET', ['br'], 'br'];
    }

    /**
     * @param list<string> $precompressed
     */
    #[DataProvider('notModifiedRepresentationProvider')]
    public function testNotModifiedHasTheValidatorsOfTheOkResponse(string $method, array $precompressed, ?string $acceptEncoding): void
    {
        file_put_contents($this->rootDirectory . '/test.txt.br', 'fake-br-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, $precompressed);
            $next = fn(): Response => new Response(404);
            $request = $this->createRequest('/test.txt', $method);
            if ($acceptEncoding !== null) {
                $request->setHeader('Accept-Encoding', $acceptEncoding);
            }
            $ok = $middleware($request, $next);
            $etag = $ok->getHeader('ETag');
            assert(is_string($etag));

            $request->setHeader('If-None-Match', $etag);
            $notModified = $middleware($request, $next);

            $this->assertSame(304, $notModified->getStatusCode());
            foreach (['ETag', 'Last-Modified', 'Cache-Control', 'Vary'] as $name) {
                $this->assertSame($ok->getHeader($name), $notModified->getHeader($name), $name);
            }
            $wire = (string) $notModified;
            $this->assertStringNotContainsString('Content-', $wire);
            $this->assertStringEndsWith("\r\n\r\n", $wire);
            $this->assertSame(1, substr_count($wire, "\r\n\r\n"));
        } finally {
            unlink($this->rootDirectory . '/test.txt.br');
        }
    }

    public function testEtagOfAPrecompressedVariantDoesNotValidateThePlainFile(): void
    {
        file_put_contents($this->rootDirectory . '/test.txt.br', 'fake-br-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br']);
            $next = fn(): Response => new Response(404);
            $request = $this->createRequest('/test.txt');
            $request->setHeader('Accept-Encoding', 'br');
            $etag = $middleware($request, $next)->getHeader('ETag');
            assert(is_string($etag));

            $plain = $this->createRequest('/test.txt');
            $plain->setHeader('If-None-Match', $etag);

            $this->assertSame(200, $middleware($plain, $next)->getStatusCode());
        } finally {
            unlink($this->rootDirectory . '/test.txt.br');
        }
    }

    public function testEtagChangesWithTheSizeWhenTheModificationTimeIsTheSame(): void
    {
        $file = $this->rootDirectory . '/test.txt';
        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $next = fn(): Response => new Response(404);
        touch($file, 1_600_000_000);
        $before = $middleware($this->createRequest('/test.txt'), $next)->getHeader('ETag');
        assert(is_string($before));

        file_put_contents($file, 'a longer test file content');
        touch($file, 1_600_000_000);
        $request = $this->createRequest('/test.txt');
        $request->setHeader('If-None-Match', $before);
        $response = $middleware($request, $next);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame($before, $response->getHeader('ETag'));
    }

    public function testEtagHidesThePathBehindTheSecretAndKeepsTwoRootsApart(): void
    {
        $other = sys_get_temp_dir() . '/wmb-etag-' . bin2hex(random_bytes(4));
        mkdir($other);
        file_put_contents($other . '/test.txt', 'test file content');
        $file = (string) realpath($this->rootDirectory . '/test.txt');
        touch($file, 1_600_000_000);
        touch($other . '/test.txt', 1_600_000_000);
        $next = fn(): Response => new Response(404);
        $etag = function (string $root) use ($next): string {
            $value = (new StaticFilesMiddleware($root))($this->createRequest('/test.txt'), $next)->getHeader('ETag');
            assert(is_string($value));

            return $value;
        };

        try {
            PathHash::useSecret('first secret');
            $first = $etag($this->rootDirectory);
            $second = $etag($other);
            PathHash::useSecret('second secret');
            $rekeyed = $etag($this->rootDirectory);
            PathHash::useSecret('first secret');
            $again = $etag($this->rootDirectory);
        } finally {
            PathHash::useSecret(null);
            unlink($other . '/test.txt');
            rmdir($other);
        }

        $this->assertStringNotContainsString(sprintf('%x"', crc32($file)), $first);
        $this->assertNotSame($first, $second);
        $this->assertNotSame($first, $rekeyed);
        $this->assertSame($first, $again);
    }

    public function testRewrittenFileIsSeenAfterANotModifiedResponse(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);
        $next = fn(): Response => new Response(404);
        $etag = $middleware($this->createRequest('/test.txt'), $next)->getHeader('ETag');
        assert(is_string($etag));
        $request = $this->createRequest('/test.txt');
        $request->setHeader('If-None-Match', $etag);
        $this->assertSame(304, $middleware($request, $next)->getStatusCode());
        $this->assertSame(304, $middleware($request, $next)->getStatusCode(), 'The first 304 loads classes, and that replaces the cached stat');

        $rewrite = 'file_put_contents($argv[1], "a longer test file content");';
        $process = proc_open([PHP_BINARY, '-r', $rewrite, $this->rootDirectory . '/test.txt'], [], $pipes);
        assert(is_resource($process));
        $this->assertSame(0, proc_close($process), 'Another process must rewrite the file: PHP clears its own stat cache on a write');

        $this->assertSame(200, $middleware($request, $next)->getStatusCode());
    }

    public function testHeadReturnsHeadersOnlyWithContentLength(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(500);
        };

        $response = $middleware($this->createRequest('/test.txt', 'HEAD'), $next);

        $this->assertFalse($called, 'Next should NOT be called for HEAD on a static file');
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertInstanceOf(HeadResponse::class, $response);

        $getResponse = $middleware($this->createRequest('/test.txt'), $next);
        $this->assertEquals($getResponse->getHeader('ETag'), $response->getHeader('ETag'));
        $this->assertEquals($getResponse->getHeader('Last-Modified'), $response->getHeader('Last-Modified'));
        $this->assertEquals($getResponse->getHeader('Cache-Control'), $response->getHeader('Cache-Control'));
        $this->assertSame('bytes', $response->getHeader('Accept-Ranges'));

        $wire = (string) $response;
        $this->assertSame(1, substr_count($wire, 'Content-Length:'), 'must emit exactly one Content-Length');
        $this->assertStringContainsString("Content-Length: 17\r\n", $wire);
        $this->assertStringNotContainsString('test file content', $wire);

        $this->assertSame('text/plain', $response->getHeader('Content-Type'));
        $this->assertSame(1, substr_count($wire, 'Content-Type:'), 'must emit exactly one Content-Type');
    }

    public function testHeadOnUnknownExtensionSendsOctetStreamAndAttachment(): void
    {
        $filePath = $this->rootDirectory . '/data.unknownext';
        file_put_contents($filePath, 'binary');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $response = $middleware(
                $this->createRequest('/data.unknownext', 'HEAD'),
                fn(): Response => new Response(500),
            );

            $this->assertInstanceOf(HeadResponse::class, $response);
            $this->assertSame('application/octet-stream', $response->getHeader('Content-Type'));
            $this->assertSame('attachment; filename="data.unknownext"', $response->getHeader('Content-Disposition'));
            $this->assertStringContainsString("Content-Length: 6\r\n", (string) $response);
        } finally {
            unlink($filePath);
        }
    }

    public function testHeadWithMatchingEtagReturns304(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $next = fn(): Response => new Response(404);

        $getResponse = $middleware($this->createRequest('/test.txt'), $next);
        $etag = $getResponse->getHeader('ETag');
        assert(is_string($etag));

        $request = $this->createRequest('/test.txt', 'HEAD');
        $request->setHeader('If-None-Match', $etag);

        $response = $middleware($request, $next);

        $this->assertEquals(304, $response->getStatusCode());
    }

    #[DataProvider('nonGetHeadMethodProvider')]
    public function testNonGetHeadMethodsPassToNext(string $method): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt', $method);
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(200);
        };

        $response = $middleware($request, $next);

        $this->assertTrue($called, "Next should be called for $method request to a static path");
        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonGetHeadMethodProvider(): array
    {
        return [
            'POST' => ['POST'],
            'PUT' => ['PUT'],
            'DELETE' => ['DELETE'],
            'PATCH' => ['PATCH'],
        ];
    }

    public function testNonGetHeadMethodOnBlockedFilePassesToNextWithoutContent(): void
    {
        $envFile = $this->rootDirectory . '/.env';
        file_put_contents($envFile, 'DB_PASSWORD=secret');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $called = false;
            $next = function (Request $req) use (&$called): Response {
                $called = true;
                return new Response(404);
            };

            $response = $middleware($this->createRequest('/.env', 'POST'), $next);

            $this->assertTrue($called, 'Next should be called for POST to a blocked path');
            $this->assertStringNotContainsString('DB_PASSWORD', (string) $response);
        } finally {
            unlink($envFile);
        }
    }

    public function testConstructWithPharPathDoesNotThrow(): void
    {
        $middleware = new StaticFilesMiddleware('phar:///test/app.phar/public');

        $this->assertInstanceOf(StaticFilesMiddleware::class, $middleware);
    }

    public function testJoinPathsWithRootTrailingSlash(): void
    {
        $middleware = new StaticFilesMiddleware('phar:///test/app.phar/public');

        $reflection = new \ReflectionMethod($middleware, 'joinPaths');
        $result = $reflection->invoke($middleware, 'phar:///test/app.phar/public/', '/sub/file.txt');

        $this->assertSame('phar:///test/app.phar/public' . DIRECTORY_SEPARATOR . 'sub/file.txt', $result);
    }

    public function testJoinPathsWithRequestPathMissingLeadingSlash(): void
    {
        $middleware = new StaticFilesMiddleware('phar:///test/app.phar/public');

        $reflection = new \ReflectionMethod($middleware, 'joinPaths');

        $result = $reflection->invoke($middleware, 'phar:///test/app.phar/public', 'sub/file.txt');

        $this->assertSame('phar:///test/app.phar/public' . DIRECTORY_SEPARATOR . 'sub/file.txt', $result);
    }

    public function testJoinPathsWithBothRootTrailingSlashAndNoLeadingSlash(): void
    {
        $middleware = new StaticFilesMiddleware('phar:///test/app.phar/public');

        $reflection = new \ReflectionMethod($middleware, 'joinPaths');

        $result = $reflection->invoke($middleware, 'phar:///test/app.phar/public/', 'sub/file.txt');

        $this->assertSame('phar:///test/app.phar/public' . DIRECTORY_SEPARATOR . 'sub/file.txt', $result);
    }

    public function testJoinPathsWithRootNoTrailingSlashAndLeadingSlash(): void
    {
        $middleware = new StaticFilesMiddleware('phar:///test/app.phar/public');

        $reflection = new \ReflectionMethod($middleware, 'joinPaths');

        $result = $reflection->invoke($middleware, 'phar:///test/app.phar/public', '/sub/file.txt');

        $this->assertSame('phar:///test/app.phar/public' . DIRECTORY_SEPARATOR . 'sub/file.txt', $result);
    }

    public function testJoinPathsWithPharPathHavingTrailingSlashConstructed(): void
    {
        $middleware = new StaticFilesMiddleware('phar:///test/app.phar/public/');

        $reflection = new \ReflectionProperty($middleware, 'rootRealPath');
        $rootRealPath = $reflection->getValue($middleware);

        $this->assertStringEndsNotWith('/', $rootRealPath);
        $this->assertStringEndsNotWith('\\', $rootRealPath);
    }

    public function testJoinPathsWithFilesystemRoot(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $reflection = new \ReflectionMethod($middleware, 'joinPaths');

        $root = realpath($this->rootDirectory);
        $result = $reflection->invoke($middleware, $root . '/', '/test.txt');

        $this->assertSame($root . DIRECTORY_SEPARATOR . 'test.txt', $result);
    }

    public function testPharPathNonExistentFilePassesToNext(): void
    {
        $middleware = new StaticFilesMiddleware('phar:///test/app.phar/public');

        $request = $this->createRequest('/test.txt');
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(404);
        };

        $response = $middleware($request, $next);

        $this->assertTrue($called, 'Next should be called for non-existent file in phar path');
        $this->assertEquals(404, $response->getStatusCode());
    }

    public function testNormalPathStillWorksAfterPharChanges(): void
    {
        $middleware = new StaticFilesMiddleware($this->rootDirectory);

        $request = $this->createRequest('/test.txt');
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(404);
        };

        $middleware($request, $next);

        $this->assertFalse($called, 'Next should not be called for valid file after phar changes');
    }

    public function testPharPathInvalidCharactersStillBlocked(): void
    {
        $middleware = new StaticFilesMiddleware('phar:///test/app.phar/public');

        $request = $this->createRequest("/test.txt\0");
        $called = false;
        $next = function (Request $req) use (&$called): Response {
            $called = true;
            return new Response(200);
        };

        $response = $middleware($request, $next);

        $this->assertTrue($called, 'Next should be called for NUL byte path in phar');
        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testPrecompressedBrVariantServedWhenClientAcceptsIt(): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'console.log("plain");');
        file_put_contents($this->rootDirectory . '/app.js.br', 'fake-br-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br', 'gzip']);

            $request = $this->createRequest('/app.js');
            $request->setHeader('Accept-Encoding', 'br, gzip');
            $next = fn(): Response => new Response(404);

            $response = $middleware($request, $next);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('br', $response->getHeader('Content-Encoding'));
            $this->assertSame('Accept-Encoding', $response->getHeader('Vary'));

            $head = (string) $response;
            $this->assertStringContainsString('Content-Type: application/javascript', $head);
            $this->assertStringNotContainsString('Content-Disposition: attachment', $head);

            $brPath = realpath($this->rootDirectory . '/app.js.br');
            assert(is_string($brPath));
            $brMtime = filemtime($brPath);
            assert(is_int($brMtime));
            $this->assertSame(sprintf('"%x-%x-%s-br"', $brMtime, filesize($brPath), PathHash::of($brPath)), $response->getHeader('ETag'));

            $plainResponse = $middleware($this->createRequest('/app.js'), $next);
            $this->assertNotSame($plainResponse->getHeader('ETag'), $response->getHeader('ETag'));
        } finally {
            @unlink($this->rootDirectory . '/app.js');
            @unlink($this->rootDirectory . '/app.js.br');
        }
    }

    public function testPlainFileServedWhenClientSendsNoAcceptEncoding(): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'console.log("plain");');
        file_put_contents($this->rootDirectory . '/app.js.br', 'fake-br-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br', 'gzip']);

            $request = $this->createRequest('/app.js');
            $next = fn(): Response => new Response(404);

            $response = $middleware($request, $next);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertNull($response->getHeader('Content-Encoding'));
            $this->assertSame('Accept-Encoding', $response->getHeader('Vary'));

            $plainPath = realpath($this->rootDirectory . '/app.js');
            assert(is_string($plainPath));
            $plainMtime = filemtime($plainPath);
            assert(is_int($plainMtime));
            $this->assertSame(sprintf('"%x-%x-%s"', $plainMtime, filesize($plainPath), PathHash::of($plainPath)), $response->getHeader('ETag'));
        } finally {
            @unlink($this->rootDirectory . '/app.js');
            @unlink($this->rootDirectory . '/app.js.br');
        }
    }

    public function testPrecompressedDefaultsToDisabled(): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'console.log("plain");');
        file_put_contents($this->rootDirectory . '/app.js.br', 'fake-br-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory);

            $request = $this->createRequest('/app.js');
            $request->setHeader('Accept-Encoding', 'br, gzip');
            $next = fn(): Response => new Response(404);

            $response = $middleware($request, $next);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertNull($response->getHeader('Content-Encoding'));
            $this->assertNull($response->getHeader('Vary'));
        } finally {
            @unlink($this->rootDirectory . '/app.js');
            @unlink($this->rootDirectory . '/app.js.br');
        }
    }

    public function testLoneGzipFileWithoutPlainFileIsNotServed(): void
    {
        file_put_contents($this->rootDirectory . '/lonely.js.gz', 'fake-gz-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br', 'gzip']);

            $request = $this->createRequest('/lonely.js');
            $request->setHeader('Accept-Encoding', 'gzip');
            $called = false;
            $next = function () use (&$called): Response {
                $called = true;

                return new Response(404);
            };

            $response = $middleware($request, $next);

            $this->assertTrue($called, 'A missing plain file must fall through to $next even when a lone .gz exists');
            $this->assertSame(404, $response->getStatusCode());
        } finally {
            @unlink($this->rootDirectory . '/lonely.js.gz');
        }
    }

    public function testPhpGzVariantStaysBlocked(): void
    {
        file_put_contents($this->rootDirectory . '/x.php', '<?php // source');
        file_put_contents($this->rootDirectory . '/x.php.gz', 'fake-gz-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br', 'gzip']);

            $request = $this->createRequest('/x.php');
            $request->setHeader('Accept-Encoding', 'gzip');
            $next = fn(): Response => new Response(404);

            $response = $middleware($request, $next);

            $this->assertSame(404, $response->getStatusCode());
        } finally {
            @unlink($this->rootDirectory . '/x.php');
            @unlink($this->rootDirectory . '/x.php.gz');
        }
    }

    public function testPrecompressedFollowsConfiguredOrderNotClientOrder(): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'console.log("plain");');
        file_put_contents($this->rootDirectory . '/app.js.br', 'fake-br-bytes');
        file_put_contents($this->rootDirectory . '/app.js.gz', 'fake-gz-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['gzip', 'br']);

            $request = $this->createRequest('/app.js');
            $request->setHeader('Accept-Encoding', 'br, gzip');
            $next = fn(): Response => new Response(404);

            $response = $middleware($request, $next);

            $this->assertSame('gzip', $response->getHeader('Content-Encoding'));
        } finally {
            @unlink($this->rootDirectory . '/app.js');
            @unlink($this->rootDirectory . '/app.js.br');
            @unlink($this->rootDirectory . '/app.js.gz');
        }
    }

    public function testPrecompressedSkipsZeroQualityEncoding(): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'console.log("plain");');
        file_put_contents($this->rootDirectory . '/app.js.br', 'fake-br-bytes');
        file_put_contents($this->rootDirectory . '/app.js.gz', 'fake-gz-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br', 'gzip']);

            $request = $this->createRequest('/app.js');
            $request->setHeader('Accept-Encoding', 'br;q=0, gzip');
            $next = fn(): Response => new Response(404);

            $response = $middleware($request, $next);

            $this->assertSame('gzip', $response->getHeader('Content-Encoding'));
        } finally {
            @unlink($this->rootDirectory . '/app.js');
            @unlink($this->rootDirectory . '/app.js.br');
            @unlink($this->rootDirectory . '/app.js.gz');
        }
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function wildcardAcceptEncodings(): iterable
    {
        yield 'any encoding takes the first variant' => ['*', 'br'];
        yield 'an excluded encoding is not taken by the wildcard' => ['br;q=0, *', 'gzip'];
        yield 'a wildcard of quality 0 takes no variant' => ['*;q=0', null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wildcardAcceptEncodings')]
    public function testPrecompressedFollowsTheWildcard(string $acceptEncoding, ?string $encoding): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'console.log("plain");');
        file_put_contents($this->rootDirectory . '/app.js.br', 'fake-br-bytes');
        file_put_contents($this->rootDirectory . '/app.js.gz', 'fake-gz-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br', 'gzip']);

            $request = $this->createRequest('/app.js');
            $request->setHeader('Accept-Encoding', $acceptEncoding);
            $next = fn(): Response => new Response(404);

            $response = $middleware($request, $next);

            $this->assertSame($encoding, $response->getHeader('Content-Encoding'));
        } finally {
            @unlink($this->rootDirectory . '/app.js');
            @unlink($this->rootDirectory . '/app.js.br');
            @unlink($this->rootDirectory . '/app.js.gz');
        }
    }

    public function testPrecompressedVariantSupportsConditionalRequests(): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'console.log("plain");');
        file_put_contents($this->rootDirectory . '/app.js.br', 'fake-br-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br']);

            $request = $this->createRequest('/app.js');
            $request->setHeader('Accept-Encoding', 'br');
            $next = fn(): Response => new Response(404);

            $response = $middleware($request, $next);
            $etag = $response->getHeader('ETag');
            assert(is_string($etag));

            $conditional = $this->createRequest('/app.js');
            $conditional->setHeader('Accept-Encoding', 'br');
            $conditional->setHeader('If-None-Match', $etag);

            $notModified = $middleware($conditional, $next);

            $this->assertSame(304, $notModified->getStatusCode());
            $this->assertSame('Accept-Encoding', $notModified->getHeader('Vary'));
        } finally {
            @unlink($this->rootDirectory . '/app.js');
            @unlink($this->rootDirectory . '/app.js.br');
        }
    }

    public function testSymlinkedPrecompressedVariantIsNotServed(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'wmb-secret');
        assert(is_string($outside));
        file_put_contents($this->rootDirectory . '/app.js', 'plain');
        symlink($outside, $this->rootDirectory . '/app.js.br');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br']);
            $request = $this->createRequest('/app.js');
            $request->setHeader('Accept-Encoding', 'br');

            $response = $middleware($request, fn(): Response => new Response(404));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertNull($response->getHeader('Content-Encoding'));
        } finally {
            @unlink($this->rootDirectory . '/app.js.br');
            @unlink($this->rootDirectory . '/app.js');
            @unlink($outside);
        }
    }

    public function testHeadRequestDescribesPrecompressedVariant(): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'console.log("plain");');
        file_put_contents($this->rootDirectory . '/app.js.br', 'br-bytes');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], false, ['br']);
            $request = new Request("HEAD /app.js HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n");

            $wire = (string) $middleware($request, fn(): Response => new Response(404));

            $this->assertStringContainsString('Content-Encoding: br', $wire);
            $this->assertStringContainsString('Vary: Accept-Encoding', $wire);
            $this->assertStringContainsString('Content-Length: 8', $wire);
            $this->assertStringContainsString('Content-Type: application/javascript', $wire);
        } finally {
            @unlink($this->rootDirectory . '/app.js.br');
            @unlink($this->rootDirectory . '/app.js');
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function replacedByLinkProvider(): iterable
    {
        yield 'file' => ['/cached/nested/a.txt', '/cached/nested/a.txt'];
        yield 'parent directory' => ['/cached/nested/a.txt', '/cached/nested'];
        yield 'top directory' => ['/cached/nested/a.txt', '/cached'];
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function replacedByLinkAndModeProvider(): iterable
    {
        foreach (self::replacedByLinkProvider() as $name => [$path, $replaced]) {
            yield $name => [$path, $replaced, false];
            yield $name . ', follow links' => [$path, $replaced, true];
        }
    }

    #[DataProvider('replacedByLinkAndModeProvider')]
    public function testCachedPathReplacedByLinkIsNotServed(string $path, string $replaced, bool $followSymlinks): void
    {
        $outside = $this->rootDirectory . '-outside';
        $this->removeTree($outside);
        mkdir($this->rootDirectory . '/cached/nested', 0777, true);
        mkdir($outside . '/nested', 0777, true);
        file_put_contents($this->rootDirectory . '/cached/nested/a.txt', 'public');
        file_put_contents($outside . '/nested/a.txt', 'secret');
        file_put_contents($outside . '/a.txt', 'secret');
        $targets = ['/cached/nested/a.txt' => '/a.txt', '/cached/nested' => '/nested', '/cached' => ''];

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], $followSymlinks);
            $next = fn(Request $req): Response => new Response(418);
            $this->assertSame(200, $middleware($this->createRequest($path), $next)->getStatusCode());

            $this->replaceWithLinkFromOutside($this->rootDirectory . $replaced, $outside . $targets[$replaced], $outside . '/moved');

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $this->assertSame(418, $middleware($this->createRequest($path), $next)->getStatusCode());
            }
        } finally {
            $this->removeTree($this->rootDirectory . '/cached');
            $this->removeTree($outside);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyRootProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'slash' => ['/'];
        yield 'slashes' => ['//'];
        yield 'whitespace only' => ['   '];
    }

    #[DataProvider('emptyRootProvider')]
    public function testEmptyRootDirectoryIsRefused(string $root): void
    {
        $this->expectException(StaticFileMiddlewareException::class);
        $this->expectExceptionMessage('must not be empty or "/"');

        new StaticFilesMiddleware($root);
    }

    public function testPrecompressedVariantNeedsOnlyThePlainExtensionInTheAllowlist(): void
    {
        file_put_contents($this->rootDirectory . '/app.js', 'plain');
        file_put_contents($this->rootDirectory . '/app.js.br', 'compressed');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['js'], false, ['br']);
            $next = fn(Request $req): Response => new Response(418);

            $response = $middleware(new Request("GET /app.js HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n"), $next);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('br', $response->getHeader('Content-Encoding'));
            $this->assertSame(404, $middleware($this->createRequest('/app.js.br'), $next)->getStatusCode());
        } finally {
            unlink($this->rootDirectory . '/app.js');
            unlink($this->rootDirectory . '/app.js.br');
        }
    }

    public function testLinkInsideRootIsServedOnColdAndWarmCache(): void
    {
        $tree = $this->rootDirectory . '/linked-tree';
        mkdir($tree . '/real', 0777, true);
        file_put_contents($tree . '/real/a.txt', 'first');
        file_put_contents($tree . '/real/b.txt', 'second');
        symlink($tree . '/real', $tree . '/dir');
        symlink($tree . '/real/a.txt', $tree . '/file.txt');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], true);

            foreach (['/linked-tree/dir/a.txt', '/linked-tree/file.txt'] as $path) {
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $this->assertServes($middleware, $path, $tree . '/real/a.txt');
                }
            }

            $this->replaceWithLinkFromOutside($tree . '/real/a.txt', $tree . '/real/b.txt', $tree . '/real/moved.txt');

            $this->assertServes($middleware, '/linked-tree/dir/a.txt', $tree . '/real/b.txt');
            $this->assertServes($middleware, '/linked-tree/file.txt', $tree . '/real/b.txt');
        } finally {
            $this->removeTree($tree);
        }
    }

    public function testRealDirectoryBehindALinkReplacedByALinkOutsideIsNotServed(): void
    {
        $tree = $this->rootDirectory . '/linked-tree';
        $outside = $this->rootDirectory . '-outside';
        $this->removeTree($outside);
        mkdir($tree . '/real', 0777, true);
        mkdir($outside, 0777, true);
        file_put_contents($tree . '/real/a.txt', 'public');
        file_put_contents($outside . '/a.txt', 'secret');
        symlink($tree . '/real', $tree . '/dir');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], true);
            $this->assertServes($middleware, '/linked-tree/dir/a.txt', $tree . '/real/a.txt');

            $this->replaceWithLinkFromOutside($tree . '/real', $outside, $tree . '/moved');

            $response = $middleware($this->createRequest('/linked-tree/dir/a.txt'), fn(Request $req): Response => new Response(418));
            $this->assertSame(418, $response->getStatusCode());
        } finally {
            $this->removeTree($tree);
            $this->removeTree($outside);
        }
    }

    public function testTargetOfALinkReplacedByALinkToABlockedFileIsNotServed(): void
    {
        $tree = $this->rootDirectory . '/linked-tree';
        mkdir($tree, 0777, true);
        file_put_contents($tree . '/a.txt', 'public');
        file_put_contents($tree . '/.env', 'secret');
        symlink($tree . '/a.txt', $tree . '/alias.txt');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], true);
            $this->assertServes($middleware, '/linked-tree/alias.txt', $tree . '/a.txt');

            $this->replaceWithLinkFromOutside($tree . '/a.txt', $tree . '/.env', $tree . '/moved.txt');

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $response = $middleware($this->createRequest('/linked-tree/alias.txt'), fn(Request $req): Response => new Response(418));
                $this->assertSame(404, $response->getStatusCode());
            }
        } finally {
            $this->removeTree($tree);
        }
    }

    public function testExpiredCacheEntryDoesNotTrustTheRealpathCacheOfPhp(): void
    {
        $file = $this->rootDirectory . '/stale.txt';
        $outside = $this->rootDirectory . '-outside.txt';
        file_put_contents($file, 'public');
        file_put_contents($outside, 'secret');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, [], true);
            $this->assertServes($middleware, '/stale.txt', $file);

            $this->replaceWithLinkFromOutside($file, $outside, $file . '.moved');
            StaticFilesRealPathCache::resetCache();

            $response = $middleware($this->createRequest('/stale.txt'), fn(Request $req): Response => new Response(418));
            $this->assertSame(418, $response->getStatusCode());
        } finally {
            $this->removeTree($file);
            $this->removeTree($file . '.moved');
            $this->removeTree($outside);
        }
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function linkedVariantProvider(): iterable
    {
        yield 'dotfile' => ['.env', 'app.js', null];
        yield 'blocked extension' => ['secret.php', 'app.js', null];
        yield 'file outside of the allowlist' => ['packed.bin', 'app.js', null];
        yield 'compressed file outside of the allowlist' => ['packed.bin.br', 'app.js', null];
        yield 'compressed file without a type' => ['packed.br', 'app.js', null];
        yield 'versioned compressed file' => ['app.3f2a.js.br', 'app.js', 'br'];
        yield 'file in the allowlist' => ['other.js', 'app.js', 'br'];
    }

    #[DataProvider('linkedVariantProvider')]
    public function testLinkedVariantIsCheckedAgainstTheBlockedAndAllowedFiles(string $target, string $plain, ?string $encoding): void
    {
        $tree = $this->rootDirectory . '/linked-tree';
        mkdir($tree, 0777, true);
        file_put_contents($tree . '/' . $plain, 'plain');
        file_put_contents($tree . '/' . $target, 'target');
        symlink($tree . '/' . $target, $tree . '/' . $plain . '.br');

        try {
            $middleware = new StaticFilesMiddleware($this->rootDirectory, ['js'], true, ['br']);
            $request = new Request("GET /linked-tree/{$plain} HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n");

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $response = $middleware($request, fn(Request $req): Response => new Response(418));

                $this->assertSame(200, $response->getStatusCode());
                $this->assertSame($encoding, $response->getHeader('Content-Encoding'));
                $this->assertSame(realpath($tree . '/' . ($encoding === null ? $plain : $target)), $response->file['file'] ?? null);
            }
        } finally {
            $this->removeTree($tree);
        }
    }

    private function assertServes(StaticFilesMiddleware $middleware, string $path, string $file): void
    {
        $response = $middleware($this->createRequest($path), fn(Request $req): Response => new Response(418));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(realpath($file), $response->file['file'] ?? null);
    }

    private function replaceWithLinkFromOutside(string $path, string $target, string $moveTo): void
    {
        foreach ([['mv', $path, $moveTo], ['ln', '-s', $target, $path]] as $command) {
            $process = proc_open($command, [], $pipes);
            $this->assertNotFalse($process);
            $this->assertSame(0, proc_close($process));
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->removeTree($path . '/' . $entry);
        }
        rmdir($path);
    }
}
