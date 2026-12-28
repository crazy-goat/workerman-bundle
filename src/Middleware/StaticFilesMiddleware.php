<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Middleware;

use CrazyGoat\WorkermanBundle\Exception\StaticFileMiddlewareException;
use CrazyGoat\WorkermanBundle\Http\AcceptEncoding;
use CrazyGoat\WorkermanBundle\Http\ByteRange;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\HeadResponse;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\NotModifiedResponse;
use CrazyGoat\WorkermanBundle\Util\PathHash;
use Workerman\Protocols\Http\Response;

final readonly class StaticFilesMiddleware implements MiddlewareInterface
{
    private const LEAK_EXTENSIONS = [
        'php',
        'phar',
        'phtml',
        'phps',
        'inc',
        'sql',
        'log',
        'pem',
        'key',
        'crt',
        'sqlite',
        'sqlite3',
        'db',
    ];

    private const RESIDUE_EXTENSIONS = [
        'bak',
        'orig',
        'rej',
        'save',
        'swp',
        'swo',
        'tmp',
        'old',
        'dist',
    ];

    private const BLOCKED_FILENAMES = [
        '.htaccess',
        '.htpasswd',
        'composer.json',
        'composer.lock',
        'package.json',
    ];

    /**
     * @var array<string, string>
     */
    private const PRECOMPRESSED_SUFFIXES = [
        'br' => '.br',
        'gzip' => '.gz',
    ];

    private const HTTP_DATE_FORMATS = ['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'];

    private const CACHE_MAX_SIZE = 1024;
    private const CACHE_TTL = 60;
    private const CACHE_NEGATIVE_TTL = 5;
    private const CACHE_KEY_MAX_BYTES = 512;

    private string $rootRealPath;
    /** @var string[] */
    private array $allowedExtensions;
    /** @var string[] */
    private array $precompressed;


    /**
     * @param string[] $allowedExtensions
     * @param string[] $precompressed
     */
    public function __construct(string $rootDirectory, array $allowedExtensions = [], private bool $followSymlinks = false, array $precompressed = [])
    {
        if (rtrim(trim($rootDirectory), '/') === '') {
            throw new StaticFileMiddlewareException(
                'The root directory of the static files middleware must not be empty or "/".',
            );
        }

        if ($this->isPharPath($rootDirectory)) {
            $this->rootRealPath = rtrim($rootDirectory, '\\/');
        } else {
            $resolved = realpath($rootDirectory);
            if ($resolved === false) {
                throw new StaticFileMiddlewareException(
                    sprintf('Root directory does not exist: %s', $rootDirectory),
                );
            }
            $this->rootRealPath = $resolved;
        }
        $this->allowedExtensions = array_map(strtolower(...), $allowedExtensions);
        $this->precompressed = array_values(array_intersect(
            array_unique(array_map(strtolower(...), $precompressed)),
            array_keys(self::PRECOMPRESSED_SUFFIXES),
        ));
    }

    public function __invoke(Request $request, callable $next): Response
    {
        $method = $request->method();
        $isHead = strcasecmp($method, 'HEAD') === 0;

        if (!$isHead && strcasecmp($method, 'GET') !== 0) {
            return $next($request);
        }

        $path = rawurldecode($request->path());
        clearstatcache();

        if ($this->isAllowlistExtensionMismatch($path)) {
            $filePath = $this->getPublicPathFile($path);
            if ($filePath !== false && is_file($filePath)) {
                return new Response(404);
            }

            return $next($request);
        }

        $filePath = $this->getPublicPathFile($path);
        if ($filePath === false || !is_file($filePath)) {
            return $next($request);
        }

        if ($this->isFilePathBlocked($filePath)) {
            return new Response(404);
        }

        $fileMtime = filemtime($filePath);
        if ($fileMtime === false) {
            if ($isHead) {
                return $this->headResponse($filePath, []);
            }

            return (new Response())->withFile($filePath);
        }

        [$servePath, $serveMtime, $contentEncoding] = $this->resolveRepresentation($request, $filePath, $fileMtime);
        $etag = $this->generateEtag($servePath, $serveMtime, $contentEncoding);
        $vary = $this->precompressed === [] ? [] : ['Vary' => 'Accept-Encoding'];

        $headers = [
            'Last-Modified' => $this->formatHttpDate($serveMtime),
            'ETag' => $etag,
            'Cache-Control' => 'public, max-age=3600, must-revalidate',
        ] + $vary;

        if ($this->isNotModified($request, $etag, $serveMtime)) {
            return new NotModifiedResponse($headers);
        }

        if ($contentEncoding !== null) {
            $headers['Content-Encoding'] = $contentEncoding;
            $headers['Content-Type'] = (new Response())->getMimeType(strtolower(pathinfo($filePath, PATHINFO_EXTENSION)));
        }

        if ($isHead) {
            return $this->headResponse($servePath, $headers);
        }

        return $this->fileResponse($request, $servePath, $headers);
    }

    /**
     * @param array<string, string> $headers
     */
    private function fileResponse(Request $request, string $servePath, array $headers): Response
    {
        $size = (int) filesize($servePath);
        $validators = isset($headers['Vary']) ? [$headers['ETag']] : [$headers['ETag'], $headers['Last-Modified']];
        $range = ByteRange::of($request, $size, $validators);

        if ($range instanceof \CrazyGoat\WorkermanBundle\Http\ByteRange && !$range->isSatisfiable()) {
            $vary = isset($headers['Vary']) ? ['Vary' => $headers['Vary']] : [];

            return new Response(416, ['Content-Range' => "bytes */{$size}", 'Accept-Ranges' => 'bytes'] + $vary);
        }

        $response = (new Response())->withFile($servePath, $range->offset ?? 0, $range->length ?? 0);
        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }

        return $response;
    }

    /**
     * @return array{string, int, string|null}
     */
    private function resolveRepresentation(Request $request, string $filePath, int $fileMtime): array
    {
        $variant = $this->precompressed === [] ? null : $this->selectPrecompressedVariant($request, $filePath);
        $variantMtime = $variant === null ? false : filemtime($variant['path']);

        if ($variant === null || $variantMtime === false) {
            return [$filePath, $fileMtime, null];
        }

        return [$variant['path'], $variantMtime, $variant['encoding']];
    }

    /**
     * @return array{path: string, encoding: string}|null
     */
    private function selectPrecompressedVariant(Request $request, string $filePath): ?array
    {
        $acceptEncoding = $request->header('accept-encoding');
        if (!is_string($acceptEncoding) || $acceptEncoding === '') {
            return null;
        }

        $qualities = AcceptEncoding::qualities($acceptEncoding);

        foreach ($this->precompressed as $encoding) {
            if (($qualities[$encoding] ?? $qualities['*'] ?? 0.0) <= 0.0) {
                continue;
            }
            $variantPath = $filePath . self::PRECOMPRESSED_SUFFIXES[$encoding];
            if (!is_file($variantPath) || $this->isFilePathBlocked($variantPath, false)) {
                continue;
            }
            $servedPath = $this->resolveVariantTarget($variantPath, self::PRECOMPRESSED_SUFFIXES[$encoding]);
            if ($servedPath === false) {
                continue;
            }

            return ['path' => $servedPath, 'encoding' => $encoding];
        }

        return null;
    }

    private function resolveVariantTarget(string $variantPath, string $suffix): string|false
    {
        if ($this->isPharPath($this->rootRealPath)) {
            return $variantPath;
        }

        if (!$this->followSymlinks && is_link($variantPath)) {
            return false;
        }

        $resolved = $this->resolveLinkFree($variantPath);

        if ($resolved === false || !str_starts_with($resolved, $this->rootRealPath . DIRECTORY_SEPARATOR)) {
            return false;
        }

        if ($resolved === $variantPath) {
            return $resolved;
        }

        return $this->isLinkTargetBlocked($resolved, $suffix) ? false : $resolved;
    }

    private function isLinkTargetBlocked(string $target, string $suffix): bool
    {
        if ($this->isFilePathBlocked($target, false)) {
            return true;
        }

        if (!$this->isFilePathBlocked($target)) {
            return false;
        }

        return !str_ends_with($target, $suffix) || $this->isFilePathBlocked(substr($target, 0, -strlen($suffix)));
    }

    /**
     * @param array<string, string> $headers
     */
    private function headResponse(string $filePath, array $headers): Response
    {
        $size = filesize($filePath);
        if ($size === false) {
            return new Response(404);
        }

        $mime = $headers['Content-Type'] ?? (new Response())->getMimeType(pathinfo($filePath, PATHINFO_EXTENSION));
        $headers['Content-Type'] = $mime;
        $headers['Accept-Ranges'] = 'bytes';
        if ($mime === 'application/octet-stream') {
            $baseName = (string) preg_replace('/["\\\\\x00-\x1F\x7F]/', '', basename($filePath));
            $headers['Content-Disposition'] = 'attachment; filename="' . ($baseName !== '' ? $baseName : 'unknown') . '"';
        }

        return new HeadResponse(200, $headers, $size, ofFile: true);
    }

    private function isNotModified(Request $request, string $etag, int $fileMtime): bool
    {
        $ifNoneMatch = $request->header('if-none-match');
        if (is_string($ifNoneMatch)) {
            if (trim($ifNoneMatch) === '*') {
                return true;
            }

            preg_match_all('/"[^"]*"/', $ifNoneMatch, $matches);

            return in_array($etag, $matches[0], true);
        }

        $ifModifiedSince = $request->header('if-modified-since');
        if (!is_string($ifModifiedSince)) {
            return false;
        }

        $since = $this->parseHttpDate($ifModifiedSince);

        return $since !== null && $since >= $fileMtime;
    }

    private function parseHttpDate(string $value): ?int
    {
        if (str_contains($value, "\0")) {
            return null;
        }

        $value = str_replace('  ', ' ', $value);
        foreach (self::HTTP_DATE_FORMATS as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
            if ($date !== false && $date->format($format) === $value) {
                return $date->getTimestamp();
            }
        }

        return null;
    }

    private function generateEtag(string $filePath, int $fileMtime, ?string $contentEncoding = null): string
    {
        $validator = sprintf('%x-%x-%s', $fileMtime, (int) filesize($filePath), PathHash::of($filePath));

        return $contentEncoding === null ? "\"{$validator}\"" : "\"{$validator}-{$contentEncoding}\"";
    }

    private function formatHttpDate(int $timestamp): string
    {
        return gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';
    }

    private function isFilePathBlocked(string $filePath, bool $applyAllowlist = true): bool
    {
        $relativePath = substr($filePath, strlen($this->rootRealPath));
        $relativePath = str_replace('\\', '/', $relativePath);

        $components = explode('/', ltrim($relativePath, '/'));
        $lastIndex = array_key_last($components);
        foreach ($components as $index => $component) {
            if ($component === '') {
                continue;
            }
            if ($this->isComponentBlocked($component, $index === $lastIndex, $applyAllowlist)) {
                return true;
            }
        }

        return false;
    }

    private function isComponentBlocked(string $name, bool $isFile = false, bool $applyAllowlist = true): bool
    {
        if (str_starts_with($name, '.')) {
            return true;
        }

        if (str_ends_with($name, '~') || (str_starts_with($name, '#') && str_ends_with($name, '#'))) {
            return true;
        }

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        $firstDot = strpos($name, '.');
        if ($firstDot !== false) {
            $chain = strtolower(substr($name, $firstDot + 1));
            foreach (explode('.', $chain) as $segment) {
                if (in_array($segment, self::LEAK_EXTENSIONS, true)) {
                    return true;
                }
            }
        }

        if ($isFile && in_array($ext, self::RESIDUE_EXTENSIONS, true)) {
            return true;
        }

        if (in_array(strtolower($name), self::BLOCKED_FILENAMES, true)) {
            return true;
        }

        return $isFile && $applyAllowlist && $this->allowedExtensions !== [] && !in_array($ext, $this->allowedExtensions, true);
    }

    private function getPublicPathFile(string $path): string|false
    {
        if (str_contains($path, "\0") || str_contains($path, '%00') || str_contains($path, '\\')) {
            return false;
        }

        $resolved = $this->resolveRealPath($path);

        if ($resolved === false) {
            return false;
        }

        if (!str_starts_with($resolved . DIRECTORY_SEPARATOR, $this->rootRealPath . DIRECTORY_SEPARATOR)) {
            return false;
        }

        return $resolved;
    }

    private function isAllowlistExtensionMismatch(string $path): bool
    {
        if ($this->allowedExtensions === [] || $path === '' || str_ends_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0") || str_contains($path, '%00')) {
            return false;
        }

        $basename = basename($path);
        if ($basename === '' || str_starts_with($basename, '.')) {
            return false;
        }

        $extension = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
        if ($extension === '' || in_array($extension, self::LEAK_EXTENSIONS, true)
            || in_array($extension, self::RESIDUE_EXTENSIONS, true)
        ) {
            return false;
        }

        return !in_array($extension, $this->allowedExtensions, true);
    }

    private function resolveRealPath(string $cacheKey): string|false
    {
        $now = time();

        if (strlen($cacheKey) > self::CACHE_KEY_MAX_BYTES) {
            return $this->probeRealPath($cacheKey);
        }

        $cache = &StaticFilesRealPathCache::all();

        $cacheIndex = $cacheKey . "\0" . ($this->followSymlinks ? '1' : '0') . "\0" . $this->rootRealPath;

        if (isset($cache[$cacheIndex])) {
            $cached = $cache[$cacheIndex];
            $ttl = $cached['path'] === false ? self::CACHE_NEGATIVE_TTL : self::CACHE_TTL;
            if ($now - $cached['time'] < $ttl && !$this->isReplacedByLink($cached['path'])) {
                return $this->cacheStore($cache, $cacheIndex, $cached['path'], $cached['time']);
            }
            unset($cache[$cacheIndex]);
        }

        return $this->cacheStore($cache, $cacheIndex, $this->probeRealPath($cacheKey), $now);
    }

    private function probeRealPath(string $cacheKey): string|false
    {
        $path = $this->joinPaths($this->rootRealPath, $cacheKey);

        if ($this->isPharPath($this->rootRealPath)) {
            return file_exists($path) ? $path : false;
        }

        if (!$this->followSymlinks && $this->containsLink($cacheKey)) {
            return false;
        }

        return $this->resolveLinkFree($path);
    }

    private function resolveLinkFree(string $path): string|false
    {
        $resolved = realpath($path);
        if (!$this->isReplacedByLink($resolved)) {
            return $resolved;
        }

        clearstatcache(true);
        $resolved = realpath($path);

        return $this->isReplacedByLink($resolved) ? false : $resolved;
    }

    private function isReplacedByLink(string|false $cachedPath): bool
    {
        if ($cachedPath === false || $this->isPharPath($this->rootRealPath)
            || !str_starts_with($cachedPath, $this->rootRealPath . DIRECTORY_SEPARATOR)
        ) {
            return false;
        }

        $relativePath = substr($cachedPath, strlen($this->rootRealPath));

        return $this->containsLink(str_replace(DIRECTORY_SEPARATOR, '/', $relativePath));
    }

    private function containsLink(string $relativePath): bool
    {
        $checkPath = $this->rootRealPath;
        foreach (explode('/', ltrim($relativePath, '/')) as $component) {
            if ($component === '' || $component === '.') {
                continue;
            }
            $checkPath .= DIRECTORY_SEPARATOR . $component;
            if (is_link($checkPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array{path: string|false, time: int}> $cache
     */
    private function cacheStore(array &$cache, string $index, string|false $path, int $now): string|false
    {
        unset($cache[$index]);
        $cache[$index] = [
            'path' => $path,
            'time' => $now,
        ];

        if (count($cache) > self::CACHE_MAX_SIZE) {
            $oldest = array_key_first($cache);
            if ($oldest !== null) {
                unset($cache[$oldest]);
            }
        }

        return $path;
    }

    private function joinPaths(string $root, string $path): string
    {
        return rtrim($root, '\\/') . DIRECTORY_SEPARATOR . ltrim($path, '\\/');
    }

    private function isPharPath(string $path): bool
    {
        return str_starts_with($path, 'phar://');
    }
}
