<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SessionTest extends KernelTestCase
{
    public function testSessionValueDoesNotLeakToARequestWithoutTheCookie(): void
    {
        $client = BoundedHttpClient::create();

        $write = $client->request('GET', $this->url('/session/write/secret'));
        self::assertSame(200, $write->getStatusCode());
        $cookie = $this->sessionCookie($write->getHeaderLine('Set-Cookie'));
        self::assertNotSame('', $cookie, 'Writing to the session must send a Set-Cookie header');

        $withCookie = $client->request('GET', $this->url('/session/read'), ['headers' => ['Cookie' => $cookie]]);
        self::assertSame('secret', (string) $withCookie->getBody());

        $anonymous = $client->request('GET', $this->url('/session/read'));
        self::assertSame('empty', (string) $anonymous->getBody(), 'A request without the session cookie must not see another request\'s data');
    }

    public function testSessionMigrateChangesTheCookie(): void
    {
        $client = BoundedHttpClient::create();

        $write = $client->request('GET', $this->url('/session/write/secret'));
        $before = $this->sessionCookie($write->getHeaderLine('Set-Cookie'));

        $migrate = $client->request('GET', $this->url('/session/migrate'), ['headers' => ['Cookie' => $before]]);
        self::assertSame(200, $migrate->getStatusCode());
        $after = $this->sessionCookie($migrate->getHeaderLine('Set-Cookie'));

        self::assertNotSame('', $after);
        self::assertNotSame($before, $after, 'migrate() must issue a new session id');
    }

    private function url(string $path): string
    {
        return TestPorts::url(TestPorts::http(), $path);
    }

    private function sessionCookie(string $header): string
    {
        if (preg_match('/^([^=]+=[^;]+)/', $header, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }
}
