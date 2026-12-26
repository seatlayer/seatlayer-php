<?php

declare(strict_types=1);

namespace SeatLayer\Resources;

use SeatLayer\HttpClient;

/**
 * Holds, booking, blocking, availability.
 *
 * Two complete flows, both first-class:
 *
 *   browser holds → retrieveHold for authoritative pricing → charge → book(holdId:)
 *   backend books labels directly — box office, phone sales, comps
 *
 * Never price from what the browser tells you. retrieveHold is the authoritative
 * answer, which is why it is a separate call.
 */
final class Inventory
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    private function path(string $eventKey, string $suffix): string
    {
        return '/v1/events/' . HttpClient::encode($eventKey) . $suffix;
    }

    /**
     * A hold carries a key of its own in the body, made for this call: the API answers
     * a second try with the hold the first one made. The caller's key stays the header
     * it always was, which the API reads for standing places only.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function sendHold(string $path, array $body, ?string $idempotencyKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->postSafeToRepeat(
            $path,
            $body + ['idempotencyKey' => HttpClient::uuidV4()],
            $idempotencyKey,
        );
    }

    /**
     * A booking is made once per `$bookingRef`, however often it arrives. When a try
     * before this answer already made it, `booked` still names its objects.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function sendBooking(string $path, array $body, ?string $idempotencyKey): array
    {
        /** @var array<string, mixed> $result */
        $result = (array) $this->http->postSafeToRepeat($path, $body, $idempotencyKey, $repeated);
        if ($repeated === true && is_array($result['booked'] ?? null) && is_array($result['alreadyBooked'] ?? null)) {
            $result['booked'] = [...$result['booked'], ...$result['alreadyBooked']];
        }

        return $result;
    }

    /**
     * Hold objects by label for a short time.
     *
     * Safe when an answer gets lost: the SDK sends the same hold again and gets the one
     * it already made. A call with `$replaceHoldId` is sent once.
     *
     * @param list<string>|null $labels
     * @param list<array<string, mixed>>|null $selections
     * @param list<string>|null $channelIds
     * @return array<string, mixed>
     */
    public function hold(
        string $eventKey,
        ?array $labels = null,
        ?array $selections = null,
        ?int $ttlMs = null,
        ?string $replaceHoldId = null,
        ?string $idempotencyKey = null,
        ?array $channelIds = null,
        ?bool $ignoreChannelRestrictions = null,
        ?string $reason = null,
    ): array {
        $body = array_filter([
            'labels' => $labels,
            'selections' => $selections,
            'ttlMs' => $ttlMs,
            'replaceHoldId' => $replaceHoldId,
            'channelIds' => $channelIds,
            'ignoreChannelRestrictions' => $ignoreChannelRestrictions,
            'reason' => $reason,
        ], static fn (mixed $v): bool => $v !== null);

        $path = $this->path($eventKey, '/hold');
        if ($replaceHoldId === null) {
            return $this->sendHold($path, $body, $idempotencyKey);
        }

        /** @var array<string, mixed> */
        return (array) $this->http->post($path, $body, $idempotencyKey);
    }

    /**
     * Ask us to pick the best free objects and hold them.
     *
     * The picker is the one the buyer widget uses, so a phone order and a web
     * order get the same answer for the same inventory. `qty` above the server cap
     * is clamped, not rejected. `$nearLabels` picks seats close to these ones, and
     * `$preferAisle` starts from the aisle. `$accessibility` picks only seats with at least one of
     * these needs, such as `['wheelchair']`. Safe when an answer gets lost, like `hold()`.
     *
     * @param list<string>|null $channelIds
     * @param list<string>|null $nearLabels
     * @param list<string>|null $accessibility
     * @return array<string, mixed>
     */
    public function holdBestAvailable(
        string $eventKey,
        int $qty,
        ?string $categoryKey = null,
        ?string $zoneId = null,
        ?int $ttlMs = null,
        ?string $idempotencyKey = null,
        ?array $channelIds = null,
        ?bool $ignoreChannelRestrictions = null,
        ?string $reason = null,
        ?array $nearLabels = null,
        ?bool $preferAisle = null,
        ?array $accessibility = null,
    ): array {
        $body = array_filter([
            'qty' => $qty,
            'categoryKey' => $categoryKey,
            'zoneId' => $zoneId,
            'ttlMs' => $ttlMs,
            'channelIds' => $channelIds,
            'ignoreChannelRestrictions' => $ignoreChannelRestrictions,
            'reason' => $reason,
            'nearLabels' => $nearLabels,
            'preferAisle' => $preferAisle,
            'accessibility' => $accessibility,
        ], static fn (mixed $v): bool => $v !== null);

        return $this->sendHold($this->path($eventKey, '/best-available'), $body, $idempotencyKey);
    }

    /**
     * Pick and book in one call — the box-office shape.
     *
     * Prefer this over hold-then-book when payment is already taken: a failure
     * between two calls would strand inventory until the TTL expired. `$nearLabels` picks seats
     * close to these ones, and `$preferAisle` starts from the aisle. `$accessibility` picks only
     * seats with at least one of these needs, such as `['wheelchair']`.
     *
     * @param list<string>|null $channelIds
     * @param list<string>|null $nearLabels
     * @param list<string>|null $accessibility
     * @return array<string, mixed>
     */
    public function bookBestAvailable(
        string $eventKey,
        int $qty,
        string $bookingRef,
        ?string $categoryKey = null,
        ?string $zoneId = null,
        ?string $idempotencyKey = null,
        ?array $channelIds = null,
        ?bool $ignoreChannelRestrictions = null,
        ?string $reason = null,
        ?array $nearLabels = null,
        ?bool $preferAisle = null,
        ?array $accessibility = null,
    ): array {
        $body = array_filter([
            'qty' => $qty,
            'bookingRef' => self::normaliseBookingRef($bookingRef),
            'categoryKey' => $categoryKey,
            'zoneId' => $zoneId,
            'channelIds' => $channelIds,
            'ignoreChannelRestrictions' => $ignoreChannelRestrictions,
            'reason' => $reason,
            'nearLabels' => $nearLabels,
            'preferAisle' => $preferAisle,
            'accessibility' => $accessibility,
        ], static fn (mixed $v): bool => $v !== null);

        /** @var array<string, mixed> */
        return (array) $this->http->post($this->path($eventKey, '/best-available-book'), $body, $idempotencyKey);
    }

    /**
     * Push an active hold's expiry out by a fresh window before it lapses.
     *
     * Use this rather than release-and-re-hold when an order is taking longer than
     * the checkout window — invoiced sales, a phone order on hold. Releasing first
     * hands the seats to whoever is racing for them in between. A hold that is
     * gone, expired, or at its renewal cap answers 409 `cannot_extend`.
     *
     * @param list<string>|null $channelIds
     * @return array<string, mixed>
     */
    public function extendHold(
        string $eventKey,
        string $holdId,
        ?int $ttlMs = null,
        ?array $channelIds = null,
        ?bool $ignoreChannelRestrictions = null,
        ?string $reason = null,
    ): array
    {
        $body = array_filter([
            'holdId' => $holdId,
            'ttlMs' => $ttlMs,
            'channelIds' => $channelIds,
            'ignoreChannelRestrictions' => $ignoreChannelRestrictions,
            'reason' => $reason,
        ], static fn (mixed $v): bool => $v !== null);

        /** @var array<string, mixed> */
        return (array) $this->http->post($this->path($eventKey, '/extend'), $body);
    }

    /**
     * Authoritative items and prices. Charge from this, not the browser.
     *
     * @return array<string, mixed>
     */
    public function retrieveHold(string $eventKey, string $holdId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get($this->path($eventKey, '/holds/' . HttpClient::encode($holdId)));
    }

    /**
     * Free a hold early. Sent again when an answer gets lost: `released` is then empty
     * if the first try had already freed the labels.
     *
     * @param list<string> $labels
     */
    public function release(string $eventKey, array $labels, string $holdId): mixed
    {
        return $this->http->postSafeToRepeat($this->path($eventKey, '/release'), ['labels' => $labels, 'holdId' => $holdId]);
    }

    /**
     * Book held seats, or seats by label.
     *
     * `$blockRef` books seats you set aside with `blockBestAvailable()`: send it with `$labels`
     * and without `$holdId`. A booking whose answer gets lost is sent again: one `$bookingRef`
     * books each seat once.
     *
     * @param list<string>|null $labels
     * @param list<string>|null $channelIds
     * @return array<string, mixed>
     */
    public function book(
        string $eventKey,
        ?string $holdId = null,
        ?array $labels = null,
        ?string $bookingRef = null,
        ?string $idempotencyKey = null,
        ?array $channelIds = null,
        ?bool $ignoreChannelRestrictions = null,
        ?string $reason = null,
        ?string $blockRef = null,
    ): array {
        $body = array_filter([
            'holdId' => $holdId,
            'labels' => $labels,
            'bookingRef' => self::normaliseBookingRef($bookingRef),
            'channelIds' => $channelIds,
            'ignoreChannelRestrictions' => $ignoreChannelRestrictions,
            'reason' => $reason,
            'blockRef' => $blockRef,
        ], static fn (mixed $v): bool => $v !== null);

        return $this->sendBooking($this->path($eventKey, '/book'), $body, $idempotencyKey);
    }

    /**
     * @param list<string> $labels
     * @return array<string, mixed>
     */
    public function boxOfficeBook(
        string $eventKey,
        array $labels,
        string $bookingRef,
        ?string $idempotencyKey = null,
    ): array {
        return $this->sendBooking(
            $this->path($eventKey, '/box-book'),
            ['labels' => $labels, 'bookingRef' => self::normaliseBookingRef($bookingRef)],
            $idempotencyKey,
        );
    }

    /**
     * Reverse a booking. Requires a key with cancel authority.
     *
     * @param list<string> $labels
     */
    public function unbook(string $eventKey, array $labels, string $bookingRef): mixed
    {
        return $this->http->post($this->path($eventKey, '/unbook'), [
            'labels' => $labels,
            'bookingRef' => self::normaliseBookingRef($bookingRef),
        ]);
    }

    /**
     * Hold inventory back from sale (house seats, production holds). `$reason` is kept in the
     * event's log, up to 280 characters.
     *
     * @param list<string> $labels
     */
    public function block(
        string $eventKey,
        array $labels,
        ?int $releaseAt = null,
        ?string $reason = null,
    ): mixed {
        return $this->http->post($this->path($eventKey, '/block'), array_filter([
            'labels' => $labels,
            'releaseAt' => $releaseAt,
            'reason' => $reason,
        ], static fn (mixed $v): bool => $v !== null));
    }

    /** @param list<string> $labels */
    public function unblock(string $eventKey, array $labels): mixed
    {
        return $this->http->post($this->path($eventKey, '/unblock'), ['labels' => $labels]);
    }

    public function unblockAll(string $eventKey): mixed
    {
        return $this->http->post($this->path($eventKey, '/unblock-all'));
    }

    /**
     * Pick the best free objects and block them until a set time.
     *
     * Sent once. Times are epoch milliseconds. Send the same `blockRef` with the labels to book
     * these seats later. `accessibility` picks only seats with at least one of these needs, such as
     * `['wheelchair']`.
     *
     * @param array{qty:int,releaseAt:int,blockRef:string,categoryKey?:string,zoneId?:string,nearLabels?:list<string>,preferAisle?:bool,accessibility?:list<string>,channelIds?:list<string>,ignoreChannelRestrictions?:bool,reason?:string} $params
     * @return array<string, mixed>
     */
    public function blockBestAvailable(string $eventKey, array $params): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post($this->path($eventKey, '/best-available-block'), $params);
    }

    public function retrieveAvailability(string $eventKey): mixed
    {
        return $this->http->get($this->path($eventKey, '/availability'));
    }

    /** @param array<string, mixed> $rules */
    public function updateAvailability(string $eventKey, array $rules): mixed
    {
        return $this->http->post($this->path($eventKey, '/availability'), ['rules' => $rules]);
    }

    /**
     * One page of inventory booking lifecycles, newest first.
     *
     * `$channel` is a sales channel's id, or `public` for seats sold with no channel. `$from` and
     * `$to` bound the booking time, in epoch milliseconds.
     *
     * @return array<string, mixed>
     */
    public function listBookings(
        string $eventKey,
        ?string $query = null,
        ?string $state = null,
        ?int $limit = null,
        ?string $cursor = null,
        ?string $channel = null,
        ?int $from = null,
        ?int $to = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->get($this->path($eventKey, '/bookings'), [
            'q' => $query,
            'state' => $state,
            'limit' => $limit,
            'cursor' => $cursor,
            'channel' => $channel,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /** @return array<string, mixed> */
    public function retrieveBooking(string $eventKey, string $bookingRef): array
    {
        $ref = self::normaliseBookingRef($bookingRef);

        /** @var array<string, mixed> */
        return (array) $this->http->get($this->path($eventKey, '/bookings/' . HttpClient::encode($ref)));
    }

    /**
     * Put booked objects up for resale. Sent once.
     *
     * @param list<string> $objects
     * @return array<string, mixed>
     */
    public function putUpForResale(string $eventKey, array $objects, ?string $listingId = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->put(
            $this->path($eventKey, '/actions/put-up-for-resale'),
            array_filter([
                'objects' => $objects,
                'listingId' => $listingId,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Take objects off the resale market. Sent once.
     *
     * @param list<string> $objects
     * @return array<string, mixed>
     */
    public function removeFromResale(string $eventKey, array $objects): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->put(
            $this->path($eventKey, '/actions/remove-from-resale'),
            ['objects' => $objects],
        );
    }

    /**
     * List the objects on the resale market now.
     *
     * @return array<string, mixed>
     */
    public function listResaleListings(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get($this->path($eventKey, '/resale-listings'));
    }

    /**
     * Count the resale market, and the seats resold since a time.
     *
     * Times are epoch milliseconds.
     *
     * @return array<string, mixed>
     */
    public function retrieveResaleSummary(string $eventKey, ?int $since = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            $this->path($eventKey, '/resale-summary'),
            array_filter(['since' => $since], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * List booking and cancellation activity after a checkpoint, oldest first.
     *
     * Keep the `checkpoint` of one answer and send it as `$after` the next time to read only what
     * is new.
     *
     * @return array<string, mixed>
     */
    public function listBookingChanges(string $eventKey, ?int $after = null, ?int $limit = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            $this->path($eventKey, '/booking-changes'),
            array_filter([
                'after' => $after,
                'limit' => $limit,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    private static function normaliseBookingRef(?string $bookingRef): string
    {
        $value = $bookingRef === null ? '' : trim($bookingRef);
        if ($value === '') {
            throw new \InvalidArgumentException(
                'bookingRef is required and must be a non-empty stable reference.'
            );
        }

        return $value;
    }
}
