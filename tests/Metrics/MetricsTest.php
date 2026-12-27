<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Metrics;

use CrazyGoat\WorkermanBundle\Metrics\MetricsEndpoint;
use CrazyGoat\WorkermanBundle\Metrics\MetricsRenderer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MetricsTest extends TestCase
{
    public function testLabelsAndReasonsCannotBreakTheFormat(): void
    {
        $text = (new MetricsRenderer())->render([[
            'server' => "a\"b\\c\nd",
            'worker' => 0,
            'values' => ['requests' => '7"} 1', 'reloads' => ['ttl' => 2, 'x"} 9' => 1]],
        ]]);

        self::assertStringContainsString('workerman_requests_total{server="a\"b\\\\c\nd",worker="0"} 7' . "\n", $text);
        self::assertStringContainsString('reason="ttl"} 2', $text);
        self::assertStringNotContainsString('x"}', $text);
    }

    public function testTheEndpointIsOffByDefault(): void
    {
        self::assertNull(MetricsEndpoint::fromConfig([], '/nowhere'));
        self::assertNull(MetricsEndpoint::fromConfig(['metrics' => ['enabled' => false]], '/nowhere'));
    }

    #[TestWith(['127.0.0.1:9100', true])]
    #[TestWith(['[::1]:9100', true])]
    #[TestWith(['localhost:9100', true])]
    #[TestWith(['9100', false])]
    #[TestWith(['127.0.0.1:0', false])]
    #[TestWith(['127.0.0.1:70000', false])]
    #[TestWith(['http://127.0.0.1:9100', false])]
    public function testAddress(string $listen, bool $valid): void
    {
        self::assertSame($valid, MetricsEndpoint::isAddress($listen));
    }

    public function testAnAddressFromTheEnvironmentIsCheckedAtStart(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        MetricsEndpoint::fromConfig(['metrics' => ['enabled' => true, 'listen' => 'nonsense']], '/nowhere');
    }
}
