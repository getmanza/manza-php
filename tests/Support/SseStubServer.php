<?php

declare(strict_types=1);

namespace Manza\Tests\Support;

/**
 * A local HTTP server for the listen stream tests (mirror of manza-ruby's
 * spec/support/sse_stub_server.rb). Cassettes cannot hold a server-sent
 * event stream and a Guzzle mock hands back a buffered body, so these tests
 * talk to a real socket, served by a child PHP process
 * (tests/Support/sse_stub_server.php). Each connection runs the next script;
 * the connection closes when the script ends (a dropped stream).
 */
final class SseStubServer
{
    public const STREAM_HEADER = "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n";

    /** @var resource */
    private $process;
    private readonly string $dir;
    private readonly string $address;

    /**
     * A script that opens an event stream and writes each part, flushing
     * between them, then drops the connection.
     *
     * @return list<array{string, string|int}>
     */
    public static function stream(string ...$parts): array
    {
        $steps = [['write', self::STREAM_HEADER]];
        foreach ($parts as $part) {
            $steps[] = ['write', $part];
        }

        return $steps;
    }

    /**
     * The header of an event stream sent with `Transfer-Encoding: chunked`,
     * the usual HTTP/1.1 framing for a body of unknown length.
     */
    public const CHUNKED_STREAM_HEADER = "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\n\r\n";

    /** One HTTP chunk; an empty string is the terminating chunk. */
    public static function chunk(string $data): string
    {
        return $data === '' ? "0\r\n\r\n" : dechex(\strlen($data)) . "\r\n{$data}\r\n";
    }

    /**
     * A script that answers with a status and a JSON body.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     * @return list<array{string, string|int}>
     */
    public static function status(int $code, ?array $body = null, array $headers = []): array
    {
        $payload = $body === null ? '' : json_encode($body, \JSON_THROW_ON_ERROR);
        $lines = ["HTTP/1.1 {$code} Status", 'Content-Type: application/json', 'Content-Length: ' . \strlen($payload), 'Connection: close'];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        return [['write', implode("\r\n", $lines) . "\r\n\r\n" . $payload]];
    }

    /**
     * @param array<string, mixed>|string $data
     */
    public static function frame(string $event, array|string $data, ?string $id = null): string
    {
        $lines = [];
        if ($id !== null) {
            $lines[] = "id: {$id}";
        }
        $lines[] = "event: {$event}";
        $lines[] = 'data: ' . (\is_string($data) ? $data : json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

        return implode("\n", $lines) . "\n\n";
    }

    /**
     * @param list<array{string, string|int}> ...$scripts
     */
    public function __construct(array ...$scripts)
    {
        $dir = sys_get_temp_dir() . '/manza-sse-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->dir = $dir;
        // Writes travel base64-encoded: a test may split a UTF-8 character.
        $encoded = array_map(
            static fn (array $steps): array => array_map(
                static fn (array $step): array => $step[0] === 'write' ? ['write', base64_encode((string) $step[1])] : $step,
                $steps,
            ),
            array_values($scripts),
        );
        file_put_contents("{$dir}/scripts.json", json_encode($encoded, \JSON_THROW_ON_ERROR));
        touch("{$dir}/requests.jsonl");

        $process = proc_open(
            [\PHP_BINARY, __DIR__ . '/sse_stub_server.php', "{$dir}/scripts.json", "{$dir}/requests.jsonl"],
            [1 => ['pipe', 'w'], 2 => ['file', "{$dir}/stderr.log", 'a']],
            $pipes,
        );
        if (!\is_resource($process)) {
            throw new \RuntimeException('could not start the SSE stub server');
        }
        $this->process = $process;

        $address = fgets($pipes[1]);
        if ($address === false || trim($address) === '') {
            $stderr = (string) file_get_contents("{$dir}/stderr.log");
            $this->stop();

            throw new \RuntimeException("the SSE stub server did not start: {$stderr}");
        }
        $this->address = trim($address);
    }

    public function baseUrl(): string
    {
        return "http://{$this->address}";
    }

    /**
     * The requests served so far, lowercase header names plus "path".
     *
     * @return list<array<string, string|null>>
     */
    public function requests(): array
    {
        $lines = file("{$this->dir}/requests.jsonl", \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [];

        return array_map(static fn (string $line): array => json_decode($line, true, 512, \JSON_THROW_ON_ERROR), $lines);
    }

    public function stop(): void
    {
        if (\is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        foreach (glob("{$this->dir}/*") ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }
}
