<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http\Response\Strategy;

use Workerman\Protocols\Http\Response as WorkermanResponse;

/**
 * @internal
 */
final class StaticFileResponse extends WorkermanResponse
{
    /**
     * @param array<string, mixed> $headers
     */
    public function withHeaders(array $headers): static
    {
        unset($headers['Accept-Ranges']);

        return parent::withHeaders($headers);
    }
}
