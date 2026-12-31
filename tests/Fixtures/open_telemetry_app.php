<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry\FileSentryTransport;
use CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry\FileSpanExporter;
use CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry\OpenTelemetryKernel;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

$_SERVER['APP_RUNTIME'] = Runtime::class;

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

$dir = (string) getenv('WMB_OTEL_DIR');

Globals::registerInitializer(static fn(Configurator $configurator): Configurator => $configurator->withTracerProvider(
    new TracerProvider(new BatchSpanProcessor(new FileSpanExporter($dir), Clock::getDefault(), scheduledDelayMillis: 3_600_000)),
));

\Sentry\init([
    'default_integrations' => false,
    'enable_logs' => true,
    'transport' => new FileSentryTransport($dir),
]);

return static fn(): OpenTelemetryKernel => new OpenTelemetryKernel($dir);
