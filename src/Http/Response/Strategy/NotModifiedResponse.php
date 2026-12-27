<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http\Response\Strategy;

use Workerman\Protocols\Http\Response as WorkermanResponse;

/**
 * @internal
 */
final class NotModifiedResponse extends WorkermanResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(array $headers)
    {
        parent::__construct(304, $headers);
    }

    public function __toString(): string
    {
        $wire = str_replace("\r\nContent-Length: 0\r\n", "\r\n", parent::__toString());

        if (isset($this->headers['Content-Type'])) {
            return $wire;
        }

        return str_replace("\r\nContent-Type: text/html;charset=utf-8\r\n", "\r\n", $wire);
    }
}
