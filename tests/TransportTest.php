<?php

declare(strict_types=1);

namespace SeatLayer\Tests;

use PHPUnit\Framework\TestCase;
use SeatLayer\ConflictException;
use SeatLayer\ConnectionException;
use SeatLayer\HttpClient;
use SeatLayer\RateLimitException;
use SeatLayer\SeatLayer;
use SeatLayer\SeatLayerException;

/** The transport against a real socket: cut answers, waits, and the kept-open connection. */
final class TransportTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $log = '';

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            unlink($this->log);
            $this->server = null;
        }
    }

    private function serve(string ...$answers): SeatLayer
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'seatlayer');
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/server.php', $this->log, ...array_values($answers)],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->server = $process;

        return new SeatLayer('sk_test_abc', 'http://' . trim((string) fgets($pipes[1])));
    }

    /** @return list<string> "<connection number> <METHOD> <path>" for every request that arrived. */
    private function arrived(): array
    {
        return file($this->log, FILE_IGNORE_NEW_LINES) ?: [];
    }

    /**
     * @param list<array{int, array<string, string>}> $answers
     * @param list<string> $sent
     */
    private function answering(array $answers, array &$sent): SeatLayer
    {
        return new SeatLayer('sk_test_abc', transport: function (
            string $method,
            string $url,
            array $headers,
        ) use (&$answers, &$sent): array {
            $sent[] = $headers['User-Agent'];
            [$status, $responseHeaders] = array_shift($answers) ?? [500, []];

            return ['status' => $status, 'body' => '{"events":[]}', 'headers' => $responseHeaders];
        });
    }

    public function testRetriesAReadWhoseAnswerWasCut(): void
    {
        $client = $this->serve('cut', 'ok');

        self::assertSame(['events' => []], $client->events->list());
        self::assertCount(2, $this->arrived());
    }

    public function testSendsAMutationOnceWhenItsAnswerIsLost(): void
    {
        $client = $this->serve('cut', 'drop');
        foreach (['POST /v1/events/gala/close', 'DELETE /v1/events/gala'] as $index => $request) {
            try {
                $index === 0 ? $client->events->close('gala') : $client->events->delete('gala');
                self::fail('expected a ConnectionException');
            } catch (ConnectionException) {
                self::assertCount($index + 1, $this->arrived());
                self::assertStringEndsWith($request, $this->arrived()[$index]);
            }
        }
    }

    public function testKeepsTheStatusOfACutErrorAnswer(): void
    {
        $client = $this->serve('cut409');

        $this->expectException(ConflictException::class);
        $client->events->close('gala');
    }

    public function testReportsASuccessThatIsNotJsonAsAConnectionException(): void
    {
        $client = new SeatLayer('sk_test_abc', transport: static fn (): array => [
            'status' => 200, 'body' => '<html>', 'headers' => [],
        ]);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessageMatches('/not JSON/');
        $client->events->close('gala');
    }

    public function testReadsShareOneConnection(): void
    {
        $client = $this->serve('ok');
        $client->events->list();
        $client->events->list();
        $client->events->retrieve('gala');

        self::assertSame(['1 GET /v1/events', '1 GET /v1/events', '1 GET /v1/events/gala'], $this->arrived());
    }

    public function testAReadAsksAgainWhenTheServerClosedTheKeptConnection(): void
    {
        $client = $this->serve('ok', 'drop', 'ok');
        $client->events->list();

        self::assertSame(['events' => []], $client->events->list());
        self::assertCount(3, $this->arrived());
    }

    public function testAMutationNeverGoesOutOnAUsedConnection(): void
    {
        $client = $this->serve('ok');
        $client->events->list();
        $client->events->close('gala');
        $client->events->delete('gala');

        self::assertSame(
            ['1 GET /v1/events', '2 POST /v1/events/gala/close', '3 DELETE /v1/events/gala'],
            $this->arrived(),
        );
    }

    public function testWaitsWhatA503AsksFor(): void
    {
        $sent = [];
        Waits::$seconds = [];
        $this->answering([[503, ['retry-after' => '5']], [200, []]], $sent)->events->list();

        self::assertCount(1, Waits::$seconds);
        $waited = array_sum(Waits::$seconds);
        self::assertGreaterThanOrEqual(5.0, $waited);
        self::assertLessThanOrEqual(6.0, $waited);
        self::assertCount(2, $sent);
    }

    public function testGivesALongWaitBackAtOnce(): void
    {
        foreach ([503 => '11', 429 => '61'] as $status => $retryAfter) {
            $sent = [];
            $client = $this->answering([[$status, ['retry-after' => $retryAfter]]], $sent);
            try {
                $client->events->list();
                self::fail('expected an exception');
            } catch (SeatLayerException $error) {
                self::assertSame($status, $error->status);
                if ($error instanceof RateLimitException) {
                    self::assertSame(61.0, $error->retryAfterSeconds);
                }
                self::assertCount(1, $sent);
            }
        }
    }

    public function testRefusesAnIdempotencyKeyEndingInALineBreak(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HttpClient::assertValidIdempotencyKey("order-1\n");
    }

    public function testSendsThePackageVersionInTheUserAgent(): void
    {
        $sent = [];
        $this->answering([[200, []]], $sent)->ready();
        $changelog = (string) file_get_contents(__DIR__ . '/../CHANGELOG.md');

        self::assertSame(['seatlayer-php/' . HttpClient::VERSION], $sent);
        self::assertStringStartsWith("# Changelog\n\n## " . HttpClient::VERSION, $changelog);
    }
}
