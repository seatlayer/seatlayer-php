<?php

declare(strict_types=1);

/**
 * A keep-alive HTTP server for TransportTest: php server.php <log file> <answer>...
 *
 * Request N gets answer N, and the last answer repeats. `ok` answers, `cut` and
 * `cut409` stop half-way through the body, `drop` closes without an answer. Each
 * request is logged as "<connection number> <METHOD> <path>".
 */
$arguments = $_SERVER['argv'];
$log = $arguments[1];
$answers = array_slice($arguments, 2);
$bodies = [
    'ok' => "HTTP/1.1 200 OK\r\nContent-Length: 13\r\n\r\n{\"events\":[]}",
    'cut' => "HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n{\"events\":",
    'cut409' => "HTTP/1.1 409 Conflict\r\nContent-Length: 100\r\n\r\n{\"error\":",
    'drop' => '',
];

$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo stream_socket_get_name($server, false), "\n";

$open = [];
$connections = 0;
$count = 0;
do {
    $ready = [$server, ...array_values($open)];
    $write = $except = null;
    $changed = stream_select($ready, $write, $except, null);
    foreach ($ready as $stream) {
        if ($stream === $server) {
            $open[++$connections] = stream_socket_accept($server) ?: exit(1);
            continue;
        }
        $number = (int) array_search($stream, $open, true);
        $line = fgets($stream);
        if ($line === false) {
            fclose($stream);
            unset($open[$number]);
            continue;
        }
        $length = 0;
        while (($header = trim((string) fgets($stream))) !== '') {
            if (stripos($header, 'content-length:') === 0) {
                $length = (int) substr($header, 15);
            }
        }
        if ($length > 0) {
            fread($stream, $length);
        }
        [$method, $path] = explode(' ', $line);
        file_put_contents($log, "$number $method $path\n", FILE_APPEND);
        $answer = $answers[min($count++, count($answers) - 1)];
        fwrite($stream, $bodies[$answer]);
        if ($answer !== 'ok') {
            fclose($stream);
            unset($open[$number]);
        }
    }
} while ($changed !== false);
