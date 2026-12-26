<?php

declare(strict_types=1);

namespace SeatLayer;

use SeatLayer\Resources\Charts;
use SeatLayer\Resources\Channels;
use SeatLayer\Resources\Customers;
use SeatLayer\Resources\Events;
use SeatLayer\Resources\EventSeries;
use SeatLayer\Resources\Guests;
use SeatLayer\Resources\Holders;
use SeatLayer\Resources\Inventory;
use SeatLayer\Resources\Orders;
use SeatLayer\Resources\PerformanceGroups;
use SeatLayer\Resources\Seasons;
use SeatLayer\Resources\Sessions;
use SeatLayer\Resources\Templates;
use SeatLayer\Resources\Webhooks;
use SeatLayer\Resources\Workspaces;

/**
 * The SeatLayer client.
 *
 * Secret-key only. This package must never run anywhere a ticket buyer can reach
 * it — browser surfaces get short-lived scoped tokens minted via $sessions.
 */
final class SeatLayer
{
    public readonly Charts $charts;
    public readonly Channels $channels;
    public readonly Events $events;
    public readonly EventSeries $eventSeries;
    public readonly Holders $holders;
    public readonly Customers $customers;
    public readonly Guests $guests;
    public readonly Inventory $inventory;
    public readonly Orders $orders;
    public readonly PerformanceGroups $performanceGroups;
    public readonly Seasons $seasons;
    public readonly Sessions $sessions;
    public readonly Templates $templates;
    public readonly Webhooks $webhooks;
    public readonly Workspaces $workspaces;

    /** `live` or `test`, derived from the key prefix. */
    public readonly string $mode;

    private readonly HttpClient $http;

    /**
     * @param int $maxRetries The most times one call is sent, the first included; 1 turns repeats off.
     * @param float $timeout The time limit of one try, in seconds. The first try of a read gets at most 5.
     * @param null|float $totalTimeout The time limit of the whole call, with every try and wait: 60 seconds,
     *     or `$timeout` when that is longer. Only the wait a 429 asks for may go past that default; a limit
     *     you set is never passed.
     * @param null|callable(string, string, array<string, string>, ?string, float): array{status:int, body:string, headers:array<string,string>} $transport
     */
    public function __construct(
        string $secretKey,
        string $baseUrl = HttpClient::DEFAULT_BASE_URL,
        int $maxRetries = HttpClient::DEFAULT_MAX_RETRIES,
        float $timeout = HttpClient::DEFAULT_TIMEOUT,
        ?callable $transport = null,
        ?float $totalTimeout = null,
    ) {
        $this->http = new HttpClient($secretKey, $baseUrl, $maxRetries, $timeout, $transport, $totalTimeout);
        $this->mode = $this->http->mode;

        $this->charts = new Charts($this->http);
        $this->channels = new Channels($this->http);
        $this->events = new Events($this->http);
        $this->eventSeries = new EventSeries($this->http);
        $this->holders = new Holders($this->http);
        $this->customers = new Customers($this->http);
        $this->guests = new Guests($this->http);
        $this->inventory = new Inventory($this->http);
        $this->orders = new Orders($this->http);
        $this->performanceGroups = new PerformanceGroups($this->http);
        $this->seasons = new Seasons($this->http);
        $this->sessions = new Sessions($this->http);
        $this->templates = new Templates($this->http);
        $this->webhooks = new Webhooks($this->http);
        $this->workspaces = new Workspaces($this->http);
    }

    /** Dependency-aware readiness probe. */
    public function ready(bool $deep = false): mixed
    {
        return $this->http->get('/health/ready', $deep ? ['deep' => '1'] : null);
    }

    /**
     * Check the secret key and read the organization, mode and scopes it belongs to.
     *
     * @return array<string, mixed>
     */
    public function retrieveMe(): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/me');
    }

    /**
     * Escape hatch for surface this SDK does not wrap yet. Reads retain transport
     * retries. Raw mutations are sent once; a supplied Idempotency-Key is forwarded
     * but never enables automatic retries.
     *
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|null $body
     */
    public function request(
        string $method,
        string $path,
        ?array $query = null,
        ?array $body = null,
        ?string $idempotencyKey = null,
    ): mixed {
        return $this->http->request($method, $path, $query, $body, $idempotencyKey);
    }
}
