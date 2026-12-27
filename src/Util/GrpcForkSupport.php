<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @internal
 */
final readonly class GrpcForkSupport
{
    private const VARIABLE = 'GRPC_ENABLE_FORK_SUPPORT';

    public static function startupWarning(string|false $environment, string $dotenvNames, string|false $ini): string
    {
        $atStart = \in_array(self::VARIABLE, \explode(',', $dotenvNames), true) ? false : $environment;

        if ($atStart === '0') {
            return '[WARN] grpc extension detected and GRPC_ENABLE_FORK_SUPPORT is 0: the server can fail to start. Set GRPC_ENABLE_FORK_SUPPORT=1 before starting the server — see docs/troubleshooting.md "gRPC Extension and Fork Safety".';
        }

        if (\in_array($atStart, ['1', 'true'], true) || \filter_var($ini, \FILTER_VALIDATE_BOOL)) {
            return '[WARN] grpc extension detected: workers and forked task children are terminated with SIGKILL on completion because grpc_shutdown() can hang in forked children — destructors are skipped for them. See docs/troubleshooting.md "gRPC Extension and Fork Safety".';
        }

        return '[WARN] grpc extension detected but GRPC_ENABLE_FORK_SUPPORT is not set: forked children (scheduler tasks, supervised processes) can deadlock. Set GRPC_ENABLE_FORK_SUPPORT=1 before starting the server (a line in .env is not enough) or grpc.enable_fork_support=1 in php.ini — see docs/troubleshooting.md "gRPC Extension and Fork Safety".';
    }
}
