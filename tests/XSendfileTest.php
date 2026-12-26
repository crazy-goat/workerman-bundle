<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Http\XSendfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1017
 */
final class XSendfileTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/wmb_xsendfile_' . bin2hex(random_bytes(4));
        mkdir($dir . '/private/sub', 0700, true);
        mkdir($dir . '/private-2', 0700);
        $this->dir = (string) realpath($dir);
        file_put_contents($this->dir . '/private/report.pdf', 'report');
        file_put_contents($this->dir . '/private/sub/100%.txt', 'percent');
        file_put_contents($this->dir . '/private-2/secret.txt', 'secret');
        symlink($this->dir . '/private-2/secret.txt', $this->dir . '/private/out.txt');
        symlink($this->dir . '/private-2', $this->dir . '/private/out-dir');
        symlink($this->dir . '/private/report.pdf', $this->dir . '/private/in.pdf');
        symlink($this->dir . '/private', $this->dir . '/current');
        symlink('/', $this->dir . '/slash');
        posix_mkfifo($this->dir . '/private/fifo', 0600);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRefusedPaths(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['private/report.pdf'];
        yield 'outside' => ['{dir}/private-2/secret.txt'];
        yield 'folder with the root as a prefix' => ['{dir}/private/../private-2/secret.txt'];
        yield 'dot dot that stays inside' => ['{dir}/private/sub/../report.pdf'];
        yield 'encoded dot dot' => ['{dir}/private/%2e%2e/private-2/secret.txt'];
        yield 'encoded name' => ['{dir}/private/report%2Epdf'];
        yield 'symlink out' => ['{dir}/private/out.txt'];
        yield 'symlinked directory out' => ['{dir}/private/out-dir/secret.txt'];
        yield 'NUL' => ["{dir}/private/report.pdf\0.txt"];
        yield 'new line' => ["{dir}/private/report.pdf\n"];
        yield 'directory' => ['{dir}/private/sub'];
        yield 'root itself' => ['{dir}/private'];
        yield 'FIFO' => ['{dir}/private/fifo'];
        yield 'device' => ['/dev/null'];
        yield 'missing' => ['{dir}/private/missing'];
        yield 'file wrapper' => ['file://{dir}/private/report.pdf'];
        yield 'phar wrapper' => ['phar://{dir}/private/report.pdf'];
        yield 'http wrapper' => ['http://example.com/'];
        yield 'php wrapper' => ['php://filter/resource={dir}/private/report.pdf'];
        yield 'nginx URI' => ['/private/report.pdf'];
    }

    #[DataProvider('provideRefusedPaths')]
    public function testRefusedPathGets404AndALogLine(string $path): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<mixed[]> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = $context;
            }
        };
        $source = new Response('app body', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['X-Sendfile' => str_replace('{dir}', $this->dir, $path), 'Cache-Control' => 'public']);
        $source->headers->setCookie(Cookie::create('seen', '1'));

        $response = (new XSendfile(true, 'X-Sendfile', [$this->dir . '/private'], $logger))->apply($source);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('Not Found', $response->getContent());
        self::assertFalse($response->headers->has('X-Sendfile'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertCount(1, $response->headers->getCookies());
        self::assertCount(1, $logger->records);
        self::assertTrue($source->headers->has('X-Sendfile'), 'The response of the application must not change');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideAllowedPaths(): iterable
    {
        yield 'file' => ['private', '{dir}/private/report.pdf', 'private/report.pdf'];
        yield 'root with a slash' => ['private/', '{dir}/private/report.pdf', 'private/report.pdf'];
        yield 'symlinked root' => ['current', '{dir}/private/report.pdf', 'private/report.pdf'];
        yield 'path through the symlinked root' => ['private', '{dir}/current/report.pdf', 'private/report.pdf'];
        yield 'symlink inside the root' => ['private', '{dir}/private/in.pdf', 'private/report.pdf'];
        yield 'literal percent' => ['private', '{dir}/private/sub/100%.txt', 'private/sub/100%.txt'];
    }

    #[DataProvider('provideAllowedPaths')]
    public function testAllowedPathBecomesAFileResponse(string $root, string $path, string $expected): void
    {
        $xSendfile = new XSendfile(true, 'X-Accel-Redirect', [$this->dir . '/missing', $this->dir . '/' . $root]);

        $response = $xSendfile->apply(new Response('', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['X-Accel-Redirect' => str_replace('{dir}', $this->dir, $path)]));

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame($this->dir . '/' . $expected, $response->getFile()->getPathname());
        self::assertFalse($response->headers->has('X-Accel-Redirect'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnusableRoots(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['.'];
        yield 'file system root' => ['/'];
        yield 'symlink to the file system root' => ['{dir}/slash'];
        yield 'missing' => ['{dir}/missing'];
        yield 'file' => ['{dir}/private/report.pdf'];
        yield 'phar' => ['phar://{dir}/private'];
    }

    #[DataProvider('provideUnusableRoots')]
    public function testUnusableRootAllowsNothing(string $root): void
    {
        $root = str_replace('{dir}', $this->dir, $root);

        self::assertNotNull(XSendfile::rootError($root));

        $response = (new XSendfile(true, 'X-Sendfile', [$root]))
            ->apply(new Response('', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['X-Sendfile' => $this->dir . '/private/report.pdf']));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testSeveralValuesAreRefused(): void
    {
        $source = new Response();
        $source->headers->set('X-Sendfile', [$this->dir . '/private/report.pdf', $this->dir . '/private/report.pdf']);

        $response = (new XSendfile(true, 'X-Sendfile', [$this->dir . '/private']))->apply($source);

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($response->headers->has('X-Sendfile'));
    }

    public function testOtherStatusKeepsTheAnswerWithoutTheHeader(): void
    {
        $xSendfile = new XSendfile(true, 'X-Sendfile', [$this->dir . '/private']);

        foreach ([201, 204, 206, 302, 304, 403, 500] as $status) {
            $response = $xSendfile->apply(new Response('body', $status, ['X-Sendfile' => $this->dir . '/private/report.pdf']));

            self::assertSame($status, $response->getStatusCode());
            self::assertNotInstanceOf(BinaryFileResponse::class, $response);
            self::assertFalse($response->headers->has('X-Sendfile'));
        }
    }

    public function testStreamedAndBinaryResponsesAlsoLoseTheHeader(): void
    {
        $xSendfile = new XSendfile(true, 'X-Sendfile', [$this->dir . '/private']);
        $headers = ['X-Sendfile' => $this->dir . '/private/report.pdf'];
        $sources = [
            new StreamedResponse(static function (): never {
                self::fail('The callback must not run');
            }, \Symfony\Component\HttpFoundation\Response::HTTP_OK, $headers),
            new BinaryFileResponse($this->dir . '/private-2/secret.txt', \Symfony\Component\HttpFoundation\Response::HTTP_OK, $headers),
        ];

        foreach ($sources as $source) {
            $response = $xSendfile->apply($source);

            self::assertInstanceOf(BinaryFileResponse::class, $response);
            self::assertSame($this->dir . '/private/report.pdf', $response->getFile()->getPathname());
            self::assertFalse($response->headers->has('X-Sendfile'));
        }
    }

    public function testContentTypeOfTheApplicationWinsOverTheFileName(): void
    {
        $xSendfile = new XSendfile(true, 'X-Sendfile', [$this->dir . '/private']);
        $path = $this->dir . '/private/report.pdf';

        $types = [
            'application/pdf' => [],
            'image/png' => ['Content-Type' => 'image/png'],
        ];
        foreach ($types as $expected => $headers) {
            $response = $xSendfile->apply(new Response('', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['X-Sendfile' => $path] + $headers));
            self::assertSame($expected, $response->headers->get('Content-Type'));
        }

        $prepared = new Response('', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['X-Sendfile' => $path]);
        $prepared->prepare(Request::create('/'));
        self::assertSame('application/pdf', $xSendfile->apply($prepared)->headers->get('Content-Type'));
    }

    public function testDisabledOptionChangesNothing(): void
    {
        $xSendfile = new XSendfile(false, 'X-Sendfile', [$this->dir . '/private']);
        $response = new Response('', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['X-Sendfile' => $this->dir . '/private/report.pdf']);
        $request = Request::create('/', \Symfony\Component\HttpFoundation\Request::METHOD_GET, [], [], [], ['HTTP_X_SENDFILE_TYPE' => 'X-Sendfile']);

        $xSendfile->removeClientHeaders($request);

        self::assertSame($response, $xSendfile->apply($response));
        self::assertSame('X-Sendfile', $request->headers->get('X-Sendfile-Type'));
    }

    public function testClientHandOffHeadersAreRemoved(): void
    {
        $request = Request::create('/', \Symfony\Component\HttpFoundation\Request::METHOD_GET, [], [], [], ['HTTP_X_SENDFILE_TYPE' => 'X-Accel-Redirect', 'HTTP_X_ACCEL_MAPPING' => '/=/x']);

        (new XSendfile(true, 'X-Sendfile', []))->removeClientHeaders($request);

        self::assertFalse($request->headers->has('X-Sendfile-Type'));
        self::assertFalse($request->headers->has('X-Accel-Mapping'));
        self::assertNull($request->server->get('HTTP_X_SENDFILE_TYPE'));
        self::assertNull($request->server->get('HTTP_X_ACCEL_MAPPING'));
    }
}
