<?php

declare(strict_types=1);

namespace SeatLayer\Resources;

use SeatLayer\HttpClient;

/**
 * Fixed multi-performance runs, trusted hold inspection, and host-authorized booking.
 *
 * This resource uses a secret key. Give only the one-time token returned by
 * createBuyerAccessSession() to PerformanceGroupPicker in the browser.
 */
final class PerformanceGroups
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    private static function path(string $performanceGroupKey, string $suffix = ''): string
    {
        return '/v1/performance-groups/' . HttpClient::encode($performanceGroupKey) . $suffix;
    }

    /** @return array<string, mixed> */
    public function list(
        ?string $workspaceId = null,
        ?string $externalRef = null,
        ?string $state = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/performance-groups', array_filter([
            'workspaceId' => $workspaceId,
            'externalRef' => $externalRef,
            'state' => $state,
            'limit' => $limit,
            'cursor' => $cursor,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * Create a draft run. The same idempotency key safely replays the original response.
     *
     * `$inclusionMode` `flexible_dates` lets a buyer choose some of the dates; the default sells
     * the whole run. `$selectionMode` is the same seat on every date or a seat for each.
     * `$checkoutMode` `seatlayer` lets SeatLayer checkout sell it.
     *
     * @param list<string> $eventKeys
     * @param 'fixed'|'flexible_dates'|null $inclusionMode
     * @param 'same_seat'|'per_performance'|null $selectionMode
     * @param 'private'|'unlisted'|'public'|null $audience
     * @param 'seatlayer'|'integrator'|null $checkoutMode
     * @return array<string, mixed>
     */
    public function create(
        string $name,
        array $eventKeys,
        ?string $externalRef = null,
        ?string $idempotencyKey = null,
        ?string $inclusionMode = null,
        ?string $selectionMode = null,
        ?string $audience = null,
        ?string $checkoutMode = null,
    ): array {
        $body = array_filter([
            'name' => $name,
            'eventKeys' => $eventKeys,
            'externalRef' => $externalRef,
            'inclusionMode' => $inclusionMode,
            'selectionMode' => $selectionMode,
            'audience' => $audience,
            'checkoutMode' => $checkoutMode,
        ], static fn (mixed $value): bool => $value !== null);

        /** @var array<string, mixed> */
        return (array) $this->http->postWithHeaderReplay('/v1/performance-groups', $body, $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function retrieve(string $performanceGroupKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(self::path($performanceGroupKey));
    }

    /**
     * Update a performance group's name and sales settings.
     *
     * The expected revision stops two writers overwriting each other. Sent once. Pass `null` for
     * `externalRef` or `checkoutMode` to clear it.
     *
     * @param array{expectedRevision:int,name?:string,externalRef?:?string,selectionMode?:'same_seat'|'per_performance',audience?:'private'|'unlisted'|'public',salesState?:'closed'|'open'|'paused',checkoutMode?:'seatlayer'|'integrator'|null} $params
     * @return array<string, mixed>
     */
    public function update(string $performanceGroupKey, array $params): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->patch(self::path($performanceGroupKey), $params);
    }

    /** Delete a draft only; activated runs remain available for audit. */
    public function delete(string $performanceGroupKey): void
    {
        $this->http->delete(self::path($performanceGroupKey));
    }

    /**
     * Start activation. If lifecycleOperation.terminal is false, poll retrieveLifecycle().
     *
     * @return array<string, mixed>
     */
    public function activate(string $performanceGroupKey, int $expectedRevision): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(self::path($performanceGroupKey, '/activate'), [
            'expectedRevision' => $expectedRevision,
        ]);
    }

    /**
     * Stop new group sales. Poll retrieveLifecycle() until the close becomes terminal.
     *
     * @return array<string, mixed>
     */
    public function close(string $performanceGroupKey, int $expectedRevision): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(self::path($performanceGroupKey, '/close'), [
            'expectedRevision' => $expectedRevision,
        ]);
    }

    /** @return array<string, mixed> */
    public function retrieveLifecycle(string $performanceGroupKey, string $operationId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(self::path(
            $performanceGroupKey,
            '/lifecycle/' . HttpClient::encode($operationId),
        ));
    }

    /**
     * Reveal one origin-bound browser bearer. This call remains single-attempt.
     *
     * @param array<string, list<string>>|null $channelIdsByEvent
     * @return array<string, mixed>
     */
    public function createBuyerAccessSession(
        string $performanceGroupKey,
        string $allowedOrigin,
        bool $includePublic,
        ?array $channelIdsByEvent = null,
        ?int $expiresInSeconds = null,
        ?int $maxQuantity = null,
        ?string $buyerRef = null,
        ?string $partnerRef = null,
    ): array {
        $body = array_filter([
            'allowedOrigin' => $allowedOrigin,
            'includePublic' => $includePublic,
            'channelIdsByEvent' => $channelIdsByEvent,
            'expiresInSeconds' => $expiresInSeconds,
            'maxQuantity' => $maxQuantity,
            'buyerRef' => $buyerRef,
            'partnerRef' => $partnerRef,
        ], static fn (mixed $value): bool => $value !== null);

        /** @var array<string, mixed> */
        return (array) $this->http->post(self::path($performanceGroupKey, '/buyer-access-sessions'), $body);
    }

    /** @return array<string, mixed> */
    public function listBuyerAccessSessions(string $performanceGroupKey, ?int $limit = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            self::path($performanceGroupKey, '/buyer-access-sessions'),
            $limit === null ? null : ['limit' => $limit],
        );
    }

    /** @return array<string, mixed> */
    public function revokeBuyerAccessSession(string $performanceGroupKey, string $sessionId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->delete(self::path(
            $performanceGroupKey,
            '/buyer-access-sessions/' . HttpClient::encode($sessionId),
        ));
    }

    /** @return array<string, mixed> */
    public function retrieveHold(string $performanceGroupKey, string $operationId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(self::path(
            $performanceGroupKey,
            '/holds/' . HttpClient::encode($operationId),
        ));
    }

    /**
     * Confirm an already-authorized payment. `$bookActionId` names the booking, so the SDK sends it
     * again after a lost answer and it is made once. Keep both IDs for a call of your own later, and
     * poll retrieveBooking() while pending.
     *
     * @return array<string, mixed>
     */
    public function bookHold(
        string $performanceGroupKey,
        string $operationId,
        string $bookActionId,
        string $bookingRef,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->postSafeToRepeat(self::path(
            $performanceGroupKey,
            '/holds/' . HttpClient::encode($operationId) . '/book',
        ), ['bookActionId' => $bookActionId, 'bookingRef' => $bookingRef]);
    }

    /** @return array<string, mixed> */
    public function retrieveBooking(string $performanceGroupKey, string $actionId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(self::path(
            $performanceGroupKey,
            '/bookings/' . HttpClient::encode($actionId),
        ));
    }
}
