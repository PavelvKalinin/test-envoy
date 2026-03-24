<?php

declare(strict_types=1);

const SOCKET_PATH = '/socket/envoy_proxy.sock';

function fail(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function waitForSocket(string $socketPath, int $timeoutSec = 30): void
{
    $deadline = time() + $timeoutSec;
    while (time() < $deadline) {
        $fp = @stream_socket_client('unix://' . $socketPath, $errno, $errstr, 1);
        if ($fp !== false) {
            fclose($fp);
            return;
        }
        usleep(300000);
    }
    fail("[FAIL] Unix socket not ready: {$socketPath}");
}

function readHeaders($stream): array
{
    $statusLine = fgets($stream);
    if ($statusLine === false) {
        fail('[FAIL] Could not read HTTP status line');
    }

    $headers = '';
    while (($line = fgets($stream)) !== false) {
        if ($line === "\r\n") {
            break;
        }
        $headers .= $line;
    }

    if (!preg_match('/^HTTP\/\d\.\d\s+(\d{3})/', trim($statusLine), $matches)) {
        fail('[FAIL] Bad HTTP status line: ' . trim($statusLine));
    }

    return [(int)$matches[1], trim($statusLine) . "\n" . trim($headers)];
}

function testHttp(): void
{
    $fp = @stream_socket_client('unix://' . SOCKET_PATH, $errno, $errstr, 5);
    if ($fp === false) {
        fail("[FAIL] HTTP test socket connect error: {$errstr} ({$errno})");
    }

    $request = "GET http://example.com/ HTTP/1.1\r\n"
        . "Host: example.com\r\n"
        . "Connection: close\r\n\r\n";
    fwrite($fp, $request);

    [$status, $headerBlock] = readHeaders($fp);
    fclose($fp);

    if ($status < 200 || $status >= 400) {
        fail("[FAIL] HTTP via proxy failed, status={$status}\n{$headerBlock}");
    }
    echo "[OK] PHP HTTP endpoint via proxy socket, status={$status}" . PHP_EOL;
}

function testHttpsConnect(): void
{
    $fp = @stream_socket_client('unix://' . SOCKET_PATH, $errno, $errstr, 5);
    if ($fp === false) {
        fail("[FAIL] HTTPS test socket connect error: {$errstr} ({$errno})");
    }

    $connectRequest = "CONNECT example.com:443 HTTP/1.1\r\n"
        . "Host: example.com:443\r\n"
        . "Connection: keep-alive\r\n\r\n";
    fwrite($fp, $connectRequest);

    [$status, $headerBlock] = readHeaders($fp);
    if ($status !== 200) {
        fclose($fp);
        fail("[FAIL] CONNECT failed, status={$status}\n{$headerBlock}");
    }

    // Minimal HTTPS-path validation in plain PHP:
    // if CONNECT returns 200, Envoy created a tunnel to example.com:443.
    fclose($fp);
    echo "[OK] PHP CONNECT tunnel to HTTPS endpoint established, status={$status}" . PHP_EOL;
}

waitForSocket(SOCKET_PATH, 30);
testHttp();
testHttpsConnect();
echo "[OK] PHP proxy tests passed" . PHP_EOL;
