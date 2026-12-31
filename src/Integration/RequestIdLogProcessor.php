<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Integration;

use CrazyGoat\WorkermanBundle\Http\RequestId;

/**
 * @internal
 */
final class RequestIdLogProcessor
{
    /**
     * @param array<string, mixed>|\ArrayAccess<string, mixed> $record
     * @return array<string, mixed>|\ArrayAccess<string, mixed>
     */
    public function __invoke(array|\ArrayAccess $record): array|\ArrayAccess
    {
        $id = RequestId::current();
        if ($id !== null) {
            $record['extra']['request_id'] = $id;
        }

        return $record;
    }
}
