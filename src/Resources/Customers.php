<?php

declare(strict_types=1);

namespace SeatLayer\Resources;

use SeatLayer\HttpClient;

/** Sign customers in to your ticket site from your own website, and out again. */
final class Customers
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * Make a one-use link that signs a customer in to your ticket site.
     *
     * Send only an email address your own site has confirmed. The link works once, for 60 seconds.
     * Sent once.
     *
     * @return array<string, mixed>
     */
    public function createCustomerHandoff(
        string $email,
        ?string $name = null,
        ?string $memberId = null,
        ?string $returnPath = null,
        ?string $host = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/customer-handoffs',
            array_filter([
                'email' => $email,
                'name' => $name,
                'memberId' => $memberId,
                'returnPath' => $returnPath,
                'host' => $host,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Sign a customer out of your ticket site and end their unused links.
     *
     * Name the customer by `$memberId` or by `$email`. Sent once.
     *
     * @return array<string, mixed>
     */
    public function revokeCustomerHandoffs(?string $memberId = null, ?string $email = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/customer-handoffs/revoke',
            array_filter([
                'memberId' => $memberId,
                'email' => $email,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }
}
