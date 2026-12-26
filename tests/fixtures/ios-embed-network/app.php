<?php

declare(strict_types=1);

// Run with scripts/check-ios-webkit.sh <booted-UDID> tests/fixtures/ios-embed-network/app.php.
// These are the embedded PHP streams, not host PHP, WebKit, curl or a socket shim.
use MyPHP\App;
use MyPHP\Platform\PhoneHost;

App::whenReady(static function (): void {
    try {
        $ipv4 = stream_socket_server('tcp://127.0.0.1:0');
        if (!$ipv4) {
            throw new RuntimeException('Cannot bind IPv4 loopback');
        }
        $port = (int) explode(':', stream_socket_get_name($ipv4, false))[1];
        $ipv6 = stream_socket_server("tcp://[::1]:$port");
        if (!$ipv6) {
            throw new RuntimeException('Cannot bind IPv6 loopback; rebuild the iOS PHP runtime with getaddrinfo');
        }
        foreach (['127.0.0.1', '[::1]', 'localhost'] as $name) {
            $client = stream_socket_client("tcp://$name:$port", timeout: 2);
            if (!$client) {
                throw new RuntimeException("Cannot connect to $name");
            }
            $read = [$ipv4, $ipv6];
            $write = $except = null;
            if (stream_select($read, $write, $except, 2) !== 1) {
                throw new RuntimeException("Expected one local connection for $name");
            }
            $listener = reset($read);
            if ($name === '[::1]' && $listener !== $ipv6 || $name === '127.0.0.1' && $listener !== $ipv4) {
                throw new RuntimeException("Wrong listener for $name");
            }
            $peer = stream_socket_accept($listener, 0);
            stream_set_timeout($peer, 2);
            stream_set_timeout($client, 2);
            if (
                fwrite($client, "ping\n") !== 5
                || fgets($peer) !== "ping\n"
                || fwrite($peer, "pong\n") !== 5
                || fgets($client) !== "pong\n"
            ) {
                throw new RuntimeException("Failed stream exchange for $name");
            }
            fclose($peer);
            fclose($client);
            echo "PASS: PHP Embed $name over " . ($listener === $ipv6 ? 'IPv6' : 'IPv4') . "\n";
        }
        fclose($ipv6);
        fclose($ipv4);
        echo "PASS: iOS WebKit Embed fixture\n";
    } finally {
        App::later(PhoneHost::stop(...));
    }
});
App::run();
