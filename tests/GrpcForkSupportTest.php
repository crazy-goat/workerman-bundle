<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\GrpcForkSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GrpcForkSupportTest extends TestCase
{
    private const NOT_SET = 'GRPC_ENABLE_FORK_SUPPORT is not set';
    private const ZERO = 'GRPC_ENABLE_FORK_SUPPORT is 0';
    private const ENABLED = 'terminated with SIGKILL on completion';

    /**
     * @return iterable<string, array{string|false, string, string|false, string}>
     */
    public static function startStates(): iterable
    {
        yield 'nothing is set' => [false, '', false, self::NOT_SET];
        yield 'real environment' => ['1', 'APP_ENV', false, self::ENABLED];
        yield 'real environment, word' => ['true', '', false, self::ENABLED];
        yield '.env only, without putenv' => [false, 'APP_ENV,GRPC_ENABLE_FORK_SUPPORT', false, self::NOT_SET];
        yield '.env only, with putenv' => ['1', 'APP_ENV,GRPC_ENABLE_FORK_SUPPORT', false, self::NOT_SET];
        yield 'php.ini' => [false, '', '1', self::ENABLED];
        yield 'php.ini off' => [false, '', '0', self::NOT_SET];
        yield 'php.ini and .env' => [false, 'GRPC_ENABLE_FORK_SUPPORT', '1', self::ENABLED];
        yield 'value 0' => ['0', '', false, self::ZERO];
        yield 'value 0 and php.ini' => ['0', '', '1', self::ZERO];
    }

    #[DataProvider('startStates')]
    public function testGivesTheWarningOfTheStateAtTheStartOfPhp(string|false $environment, string $dotenvNames, string|false $ini, string $expected): void
    {
        $warning = GrpcForkSupport::startupWarning($environment, $dotenvNames, $ini);

        foreach ([self::NOT_SET, self::ZERO, self::ENABLED] as $text) {
            self::assertSame($text === $expected, \str_contains($warning, $text), $warning);
        }
    }
}
