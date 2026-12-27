<?php

declare(strict_types=1);

if (!function_exists('headers_send')) {
    function headers_send(int $status): void
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [];

        \CrazyGoat\WorkermanBundle\Http\EarlyHints::send($status, $caller['object'] ?? null);
    }
}
