<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RuntimeModeE2ETest extends KernelTestCase
{
    public function testHttpWorkerRunsInWebMode(): void
    {
        $response = BoundedHttpClient::create()->request('GET', TestPorts::url(TestPorts::http(), '/runtime_mode'));

        self::assertSame('web=1 worker=1', (string) $response->getBody());
    }
}
