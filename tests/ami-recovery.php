<?php

require dirname(__DIR__) . '/web/app/Services/AmiClient.php';

use App\Services\AmiClient;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$client = new AmiClient('127.0.0.1', 1, 'test', 'test');
try {
    $client->connect();
    throw new LogicException('Expected connection failure.');
} catch (RuntimeException $e) {
    check(!$client->isConnected(), 'Failed connect must clear socket state.');
}

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
(new ReflectionProperty($client, 'socket'))->setValue($client, $pair[0]);
fclose($pair[1]);
fread($pair[0], 1);
check(!$client->isConnected(), 'Closed peer must be detected.');
$client->close();
$client->close();

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
stream_set_blocking($pair[0], false);
(new ReflectionProperty($client, 'socket'))->setValue($client, $pair[0]);
$client->originate('timeout-test', 'Local/test', 'test', 's', 1, []);
$originate = fread($pair[1], 4096);
check(str_contains($originate, "Timeout: 45000\r\n"), 'Originate must use a 45-second timeout.');
$client->checkHeartbeat();
$ping = fread($pair[1], 4096);
preg_match('/ActionID: ([^\r\n]+)/', $ping, $match);
check(isset($match[1]), 'Heartbeat must send a correlated Ping.');
fwrite($pair[1], "Response: Success\r\nActionID: {$match[1]}\r\nPing: Pong\r\n\r\n");
$client->readEvents(0.2);
check((new ReflectionProperty($client, 'pendingPing'))->getValue($client) === null, 'Pong must clear pending heartbeat.');
(new ReflectionProperty($client, 'pendingPing'))->setValue($client, 'expired');
(new ReflectionProperty($client, 'lastPingAt'))->setValue($client, microtime(true) - 16);
try {
    $client->checkHeartbeat();
    throw new LogicException('Expected heartbeat timeout.');
} catch (RuntimeException $e) {
    check(!$client->isConnected(), 'Heartbeat timeout must close socket.');
}
fclose($pair[1]);

if (!function_exists('pcntl_fork')) {
    throw new RuntimeException('pcntl is required for the reconnect test.');
}
$server = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($server, false);
$port = (int) substr(strrchr($address, ':'), 1);
$pid = pcntl_fork();
if ($pid === 0) {
    for ($i = 0; $i < 2; $i++) {
        $peer = stream_socket_accept($server, 5);
        if (!$peer) {
            exit(1);
        }
        stream_set_timeout($peer, 3);
        fwrite($peer, "Asterisk Call Manager/5.0\r\n");
        $request = '';
        while (!str_contains($request, "\r\n\r\n") && ($line = fgets($peer)) !== false) {
            $request .= $line;
        }
        fwrite($peer, "Response: Success\r\nMessage: Authentication accepted\r\n\r\n");
        fclose($peer);
    }
    fclose($server);
    exit(0);
}
fclose($server);
$client = new AmiClient('127.0.0.1', $port, 'test', 'test');
$client->connect();
$client->readEvents(0.2);
check(!$client->isConnected(), 'Server disconnect must clear the socket.');
$client->reconnect();
$client->close();
pcntl_waitpid($pid, $status);
check(pcntl_wexitstatus($status) === 0, 'Mock AMI server failed.');
echo "PASS: connection failure, disconnect, cleanup, Ping/Pong, timeout, and reconnect.\n";
