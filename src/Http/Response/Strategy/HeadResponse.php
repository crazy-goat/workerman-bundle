<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http\Response\Strategy;

use Workerman\Protocols\Http\Response as WorkermanResponse;

final class HeadResponse extends WorkermanResponse
{
    /**
     * @param array<string, string|list<string|null>> $headers
     */
    public function __construct(
        int $status,
        array $headers,
        public readonly int $contentLength,
        public readonly bool $ofFile = false,
    ) {
        parent::__construct($status, $headers);
    }

    public function __toString(): string
    {
        $wire = parent::__toString();

        if ($this->status === 204 || $this->status === 304) {
            return $this->withoutDefaultContentHeaders($wire);
        }

        $replaced = preg_replace(
            '/\r\nContent-Length: \d+\r\n\r\n$/',
            "\r\nContent-Length: {$this->contentLength}\r\n\r\n",
            $wire,
        );
        if ($replaced === $wire) {
            $replaced = preg_replace(
                '/\r\nContent-Length: \d+\r\nConnection: keep-alive\r\n\r\n$/',
                "\r\nContent-Length: {$this->contentLength}\r\nConnection: keep-alive\r\n\r\n",
                $wire,
            );
        }

        return $replaced ?? $wire;
    }

    private function withoutDefaultContentHeaders(string $wire): string
    {
        $length = $this->status === 304 && $this->contentLength > 0 ? "Content-Length: {$this->contentLength}\r\n" : '';
        $wire = preg_replace('/\r\nContent-Length: \d+\r\n(?=(?:Connection: keep-alive\r\n)?\r\n$)/', "\r\n{$length}", $wire) ?? $wire;

        if (isset($this->headers['Content-Type'])) {
            return $wire;
        }

        return str_replace("\r\nContent-Type: text/html;charset=utf-8\r\n", "\r\n", $wire);
    }
}
