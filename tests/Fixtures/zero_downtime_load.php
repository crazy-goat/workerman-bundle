<?php

declare(strict_types=1);

[, $port, $clients, $mode, $stopFile] = $argv;
$keepAlive = $mode === 'keepalive';

function request(mixed &$socket, int $port, bool $keepAlive): ?string
{
    $error = '';
    $socket ??= @stream_socket_client('tcp://127.0.0.1:' . $port, $code, $error, 5) ?: null;
    if ($socket === null) {
        return 'connect: ' . $error;
    }
    stream_set_timeout($socket, 10);
    $close = $keepAlive ? '' : "Connection: close\r\n";
    if (@fwrite($socket, "GET /release HTTP/1.1\r\nHost: localhost\r\n" . $close . "\r\n") === false) {
        return 'write';
    }
    $head = '';
    while (($line = fgets($socket)) !== false && $line !== "\r\n") {
        $head .= $line;
    }
    if (!str_starts_with($head, 'HTTP/1.1 200') || preg_match('/Content-Length: (\d+)/i', $head, $length) !== 1) {
        return 'response: ' . ($head === '' ? 'empty' : trim(strtok($head, "\n")));
    }
    $body = (string) stream_get_contents($socket, (int) $length[1]);
    if (strlen($body) !== (int) $length[1]) {
        return 'body';
    }
    if (!$keepAlive || stripos($head, 'Connection: close') !== false) {
        fclose($socket);
        $socket = null;
    }

    return null;
}

$results = [];
for ($i = 0; $i < (int) $clients; ++$i) {
    $results[$i] = $stopFile . '.' . getmypid() . '.' . $i;
    if (pcntl_fork() === 0) {
        $socket = null;
        $total = 0;
        $errors = [];
        while (!file_exists($stopFile)) {
            ++$total;
            $error = request($socket, (int) $port, $keepAlive);
            if ($error !== null) {
                $errors[] = $error;
                $socket = null;
            }
        }
        file_put_contents($results[$i], json_encode([$total, $errors]));
        exit(0);
    }
}
while (pcntl_wait($status) > 0);

$total = 0;
$errors = [];
foreach ($results as $file) {
    [$count, $failed] = json_decode((string) file_get_contents($file), true);
    unlink($file);
    $total += $count;
    $errors = [...$errors, ...$failed];
}
echo json_encode(['total' => $total, 'failed' => count($errors), 'errors' => array_count_values($errors)]), "\n";
