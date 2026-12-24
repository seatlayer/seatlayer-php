<?php

declare(strict_types=1);

namespace SeatLayer\Resources;

use SeatLayer\HttpClient;

final class Webhooks
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /** @return array<string, mixed> */
    public function list(): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/webhooks');
    }

    /**
     * @param list<string> $events
     * @return array<string, mixed>
     */
    public function create(string $url, array $events): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post('/v1/webhooks', ['url' => $url, 'events' => $events]);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function update(string $webhookId, array $fields): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->patch('/v1/webhooks/' . HttpClient::encode($webhookId), $fields);
    }

    public function delete(string $webhookId): mixed
    {
        return $this->http->delete('/v1/webhooks/' . HttpClient::encode($webhookId));
    }

    /**
     * Replace a webhook's signing secret.
     *
     * The new secret is returned once; the webhook and its history stay as they are. Sent once.
     *
     * @return array<string, mixed>
     */
    public function rotateSecret(string $webhookId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post('/v1/webhooks/' . HttpClient::encode($webhookId) . '/rotate-secret');
    }

    /** @return array<string, mixed> */
    public function listDeliveries(
        string $webhookId,
        ?int $limit = null,
        ?string $status = null,
        ?int $before = null,
    ): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            '/v1/webhooks/' . HttpClient::encode($webhookId) . '/deliveries',
            ['limit' => $limit, 'status' => $status, 'before' => $before],
        );
    }

    /**
     * Send one stored delivery again, to its own webhook only. Sent once.
     *
     * @return array<string, mixed>
     */
    public function replayDelivery(string $webhookId, string $deliveryId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/webhooks/' . HttpClient::encode($webhookId) . '/deliveries/'
                . HttpClient::encode($deliveryId) . '/retry',
        );
    }
}
