#!/usr/bin/env php
<?php

declare(strict_types=1);

$exitCode = 0;
$appDir = dirname(__DIR__) . '/e2e';

putenv('APP_CACHE_DIR');
putenv('APP_LOG_DIR');

/**
 * @return array{0: list<string>, 1: int}
 */
function pharExec(string $pharPath, string $cmd, bool $quiet = false): array
{
    $c = sprintf(
        'APP_RUNTIME=CrazyGoat\WorkermanBundle\Runtime APP_ENV=test %s -d phar.readonly=0 %s workerman:server %s 2>&1',
        PHP_BINARY,
        escapeshellarg($pharPath),
        $cmd,
    );
    $out = [];
    exec($c, $out, $ret);
    return [$out, $ret];
}

/**
 * @return array{0: int, 1: string, 2: string}
 */
function httpGet(string $url, int $timeout = 5): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$code, (string) $body, $err];
}

function assertEq(mixed $expected, mixed $actual, string $msg): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("{$msg}: expected {$expected}, got " . var_export($actual, true));
    }
}

function assertRuntimeDirs(string $body, string $runtimeDir): void
{
    $data = json_decode($body, true);
    $cacheDir = (string) ($data['cache_dir'] ?? '');
    $logDir = (string) ($data['log_dir'] ?? '');

    if (preg_match('#^' . preg_quote($runtimeDir, '#') . '/var/cache/build-[0-9a-f]+-[0-9a-f]+/test$#', $cacheDir) !== 1) {
        throw new \RuntimeException('The kernel does not use the cache directory of the PHAR build: ' . $cacheDir);
    }
    assertEq($runtimeDir . '/var/log', $logDir, 'Log directory of the kernel');
}

/**
 * @param array{0: list<string>, 1: int} $result
 */
function assertCommandSucceeds(array $result, string $msg): void
{
    [$out, $ret] = $result;
    if ($ret !== 0) {
        throw new \RuntimeException($msg . ' (exit ' . $ret . '): ' . implode("\n", $out));
    }
}

/**
 * @return array{0: int, 1: string}
 */
function waitForHealth(string $url, int $attempts = 20): array
{
    for ($i = 0; $i < $attempts; ++$i) {
        [$code, $body, $err] = httpGet($url, 2);
        if ($code === 200) {
            return [$code, $body];
        }
        usleep(250_000);
    }

    throw new \RuntimeException('HTTP health check did not become ready: ' . ($err ?? 'no response'));
}

try {
    echo "=== PHAR E2E Integration Test ===\n\n";

    echo "1) Installing dependencies...\n";
    foreach (['vendor/crazy-goat', 'var', 'build'] as $stale) {
        exec('rm -rf ' . escapeshellarg($appDir . '/' . $stale), $out, $ret);
        if ($ret !== 0) {
            throw new \RuntimeException('Cannot remove ' . $appDir . '/' . $stale);
        }
    }
    $out = [];
    exec('composer update --no-interaction --working-dir=' . escapeshellarg($appDir) . ' 2>&1', $out, $ret);
    if ($ret !== 0) {
        throw new \RuntimeException('Composer install failed (exit ' . $ret . '): ' . implode("\n", $out));
    }

    echo "\n2) Building PHAR...\n";
    $pharPath = $appDir . '/build/test-app.phar';
    $out = [];
    exec(sprintf(
        'php -d phar.readonly=0 %s/console workerman:build:phar -o %s/build --filename test-app.phar 2>&1',
        escapeshellarg($appDir),
        escapeshellarg($appDir),
    ), $out, $ret);
    if ($ret !== 0 || !file_exists($pharPath)) {
        throw new \RuntimeException('PHAR build failed (exit ' . $ret . '): ' . implode("\n", $out));
    }
    $size = filesize($pharPath);
    echo "   PHAR: {$pharPath} (" . number_format((float) ($size === false ? 0 : $size)) . " bytes)\n";

    echo "\n3) Starting server...\n";
    [$out, $ret] = pharExec($pharPath, 'start -d');
    assertCommandSucceeds([$out, $ret], 'PHAR start failed');
    echo "   " . (trim(implode("\n   ", $out)) ?: 'Started') . "\n";

    echo "\n4) HTTP GET /health...\n";
    [$code, $body] = waitForHealth('http://127.0.0.1:8887/health');
    assertEq(200, $code, 'HTTP status');
    $data = json_decode($body, true);
    assertEq('ok', $data['status'] ?? null, 'Response status');
    assertRuntimeDirs($body, $appDir . '/build');
    echo "   HTTP/{$code}: {$body}\n";

    echo "\n5) Server status...\n";
    [$out, $ret] = pharExec($pharPath, 'status');
    assertCommandSucceeds([$out, $ret], 'PHAR status failed');
    if (!str_contains(implode("\n", $out), 'Integration test server')) {
        throw new \RuntimeException('PHAR status does not show the server: ' . implode("\n", $out));
    }

    echo "\n6) Reloading server...\n";
    [$out, $ret] = pharExec($pharPath, 'reload');
    assertCommandSucceeds([$out, $ret], 'PHAR reload failed');
    echo "   " . trim(implode("\n   ", $out)) . "\n";

    echo "\n7) HTTP after reload...\n";
    [$code, $body] = waitForHealth('http://127.0.0.1:8887/health');
    assertEq(200, $code, 'HTTP status after reload');
    assertEq('ok', json_decode($body, true)['status'] ?? null, 'Response status after reload');
    echo "   HTTP/{$code}: {$body}\n";

    echo "\n8) Restarting server...\n";
    [$out, $ret] = pharExec($pharPath, 'restart -d');
    assertCommandSucceeds([$out, $ret], 'PHAR restart failed');
    echo "   " . (trim(implode("\n   ", $out)) ?: 'Restarted') . "\n";

    echo "\n9) HTTP after restart...\n";
    [$code, $body] = waitForHealth('http://127.0.0.1:8887/health');
    assertEq(200, $code, 'HTTP status after restart');
    assertEq('ok', json_decode($body, true)['status'] ?? null, 'Response status after restart');
    echo "   HTTP/{$code}: {$body}\n";

    echo "\n10) Stopping server...\n";
    [$out, $ret] = pharExec($pharPath, 'stop');
    assertCommandSucceeds([$out, $ret], 'PHAR stop failed');
    echo "   " . trim(implode("\n   ", $out)) . "\n";

    echo "\n11) Verifying server is stopped...\n";
    [$code, , ] = httpGet('http://127.0.0.1:8887/health', 2);
    if ($code !== 0) {
        throw new \RuntimeException('Server still responding after stop (HTTP ' . $code . ')');
    }
    echo "   Server stopped (connection refused) — OK\n";

    echo "\n=== PASSED ===\n";

} catch (\Throwable $e) {
    echo "\n!!! FAILED: {$e->getMessage()}\n";
    $exitCode = 1;
} finally {
    if (isset($pharPath) && file_exists($pharPath)) {
        exec(sprintf(
            'APP_RUNTIME=CrazyGoat\WorkermanBundle\Runtime %s -d phar.readonly=0 %s workerman:server stop 2>&1',
            PHP_BINARY,
            escapeshellarg($pharPath),
        ));
        sleep(1);
    }
}

exit($exitCode);
