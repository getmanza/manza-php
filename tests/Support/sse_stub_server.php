<?php

declare(strict_types=1);

/*
 * The child process behind Manza\Tests\Support\SseStubServer: a local HTTP
 * server for the listen stream tests. It prints its "host:port" on stdout,
 * then serves one connection per script and exits. A script is a list of
 * steps: ["write", base64 text], ["sleep", milliseconds] or ["wait", path] (block
 * until the test creates that file; after 5 seconds the script is abandoned
 * and the connection dropped, so a client that buffers fails instead of
 * passing late). The connection closes when the script ends (a dropped
 * stream). Each request is appended to the requests file as one JSON line:
 * lowercase header names plus "path".
 *
 *   php sse_stub_server.php <scripts.json> <requests.jsonl>
 */

[, $scriptsFile, $requestsFile] = $argv;

$scripts = json_decode((string) file_get_contents($scriptsFile), true, 512, \JSON_THROW_ON_ERROR);

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(\STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
fwrite(\STDOUT, stream_socket_get_name($server, false) . "\n");
fflush(\STDOUT);

foreach ($scripts as $steps) {
    $conn = @stream_socket_accept($server, 30);
    if ($conn === false) {
        break;
    }

    $request = ['path' => null];
    $requestLine = fgets($conn);
    if ($requestLine !== false) {
        $request['path'] = explode(' ', trim($requestLine))[1] ?? null;
        while (($line = fgets($conn)) !== false && $line !== "\r\n") {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $request[strtolower(trim($name))] = trim($value);
        }
    }
    file_put_contents($requestsFile, json_encode($request, \JSON_THROW_ON_ERROR) . "\n", \FILE_APPEND | \LOCK_EX);

    foreach ($steps as [$op, $arg]) {
        if ($op === 'write') {
            @fwrite($conn, (string) base64_decode($arg, true));
            @fflush($conn);
        } elseif ($op === 'sleep') {
            usleep($arg * 1000);
        } elseif ($op === 'wait') {
            $deadline = microtime(true) + 5;
            while (!file_exists($arg) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            if (!file_exists($arg)) {
                break;
            }
        }
    }

    fclose($conn);
}

fclose($server);
