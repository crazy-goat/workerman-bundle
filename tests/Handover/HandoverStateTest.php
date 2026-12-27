<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Handover;

use CrazyGoat\WorkermanBundle\Handover\HandoverState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HandoverStateTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?int, bool}>
     */
    public static function cgroups(): iterable
    {
        yield 'container' => ["0::/\n", null, false];
        yield 'login session' => ["0::/user.slice/user-1000.slice/session-3.scope\n", null, false];
        yield 'main process of a service' => ["0::/system.slice/app.service\n", 42, true];
        yield 'child of a service, like a CI runner' => ["0::/system.slice/runner.service\n", 7, false];
        yield 'systemd cannot be asked' => ["0::/system.slice/app.service\n", null, true];
        yield 'cgroup v1' => ["2:cpu:/\n1:name=systemd:/system.slice/app.service\n", 42, true];
    }

    #[DataProvider('cgroups')]
    public function testOnlyTheMainProcessOfAServiceIsRefused(string $cgroup, ?int $mainPid, bool $expected): void
    {
        self::assertSame($expected, HandoverState::isMainProcessOfService($cgroup, 42, static fn(): ?int => $mainPid));
    }

    public function testAUserServiceIsAskedForInTheUserManager(): void
    {
        $asked = [];
        HandoverState::isMainProcessOfService("0::/user.slice/user@1000.service/app.slice/app.service\n", 42, static function (string $unit, bool $user) use (&$asked): int {
            $asked = [$unit, $user];

            return 1;
        });

        self::assertSame(['app.service', true], $asked);
    }

    public function testTheServerBlockerNamesTheServer(): void
    {
        $server = static fn(array $server): array => ['servers' => [['name' => 'web', ...$server]]];

        self::assertNull(HandoverState::serverBlocker($server(['listen' => 'http://127.0.0.1:80', 'reuse_port' => true])));
        self::assertStringContainsString('"web" does not have "reuse_port: true"', (string) HandoverState::serverBlocker($server(['listen' => 'http://127.0.0.1:80'])));
        self::assertStringContainsString('"web" listens on a Unix socket', (string) HandoverState::serverBlocker($server(['listen' => 'http+unix:///run/app.sock', 'reuse_port' => true])));
    }
}
