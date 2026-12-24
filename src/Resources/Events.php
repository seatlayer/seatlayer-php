<?php

declare(strict_types=1);

namespace SeatLayer\Resources;

use Generator;
use SeatLayer\HttpClient;
use SeatLayer\EventHostingRegion;

final class Events
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * One page of events.
     *
     * Live availability `counts` cost one round-trip per event server-side. They
     * are on by default because most callers want them; pass `counts: false` when
     * paging a whole catalogue, where you almost certainly do not. `seriesKey` lists
     * only the dates of one event series.
     *
     * @return array<string, mixed>
     */
    public function list(
        ?string $workspaceId = null,
        ?string $externalRef = null,
        ?int $limit = null,
        ?string $cursor = null,
        bool $counts = true,
        ?string $seriesKey = null,
    ): array {
        $query = [
            'workspaceId' => $workspaceId,
            'externalRef' => $externalRef,
            'limit' => $limit,
            'cursor' => $cursor,
        ];
        if (!$counts) {
            $query['counts'] = '0';
        }
        $query['seriesKey'] = $seriesKey;

        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events', $query);
    }

    /**
     * Every event, paging transparently. Defaults to `counts: false` — you are
     * walking the whole list, so per-event availability is rarely what you want
     * and always what it costs.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function listAll(
        ?string $workspaceId = null,
        ?string $externalRef = null,
        ?int $limit = null,
        bool $counts = false,
        ?string $seriesKey = null,
    ): Generator {
        $cursor = null;
        do {
            $page = $this->list($workspaceId, $externalRef, $limit, $cursor, $counts, $seriesKey);
            $events = $page['events'] ?? [];
            if (is_array($events)) {
                foreach ($events as $event) {
                    if (is_array($event)) {
                        yield $event;
                    }
                }
            }
            $next = $page['nextCursor'] ?? null;
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
    }

    /**
     * Create an event from a chart.
     *
     * `$buyerCheckout` `seatlayer` lets SeatLayer checkout take the payment, and `$bookingMode`
     * `free` makes bookings nobody pays for; either makes an event that starts in setup, with
     * sales closed. Without them your server books the seats, and the event is live at once.
     * `$whoCanBook` is for guest lists: `guests` or `both` (guests first) need one of those two,
     * or the API answers `422 who_can_book_needs_seatlayer_checkout`. `$salesCloseAt` and
     * `$autoEndAt` are epoch milliseconds or an ISO 8601 time with an offset.
     *
     * @param 'anyone'|'guests'|'both'|null $whoCanBook
     * @param 'paid'|'free'|null $bookingMode
     * @param 'seatlayer'|'integrator'|null $buyerCheckout
     * @return array<string, mixed>
     */
    public function create(
        string $chartId,
        ?string $name = null,
        ?string $slug = null,
        ?int $startsAt = null,
        ?string $venue = null,
        ?string $externalRef = null,
        ?string $currency = null,
        ?string $idempotencyKey = null,
        ?string $description = null,
        ?int $endsAt = null,
        ?string $timezone = null,
        ?string $locale = null,
        ?string $posterAssetId = null,
        ?string $mode = null,
        ?string $region = null,
        int|string|null $salesCloseAt = null,
        int|string|null $autoEndAt = null,
        ?string $whoCanBook = null,
        ?string $bookingMode = null,
        ?string $buyerCheckout = null,
    ): array {
        EventHostingRegion::assert($region);
        $body = array_filter([
            'chartId' => $chartId,
            'name' => $name,
            'slug' => $slug,
            'startsAt' => $startsAt,
            'venue' => $venue,
            'externalRef' => $externalRef,
            'currency' => $currency,
            'description' => $description,
            'endsAt' => $endsAt,
            'timezone' => $timezone,
            'locale' => $locale,
            'posterAssetId' => $posterAssetId,
            'mode' => $mode,
            'region' => $region,
            'salesCloseAt' => $salesCloseAt,
            'autoEndAt' => $autoEndAt,
            'whoCanBook' => $whoCanBook,
            'bookingMode' => $bookingMode,
            'buyerCheckout' => $buyerCheckout,
        ], static fn (mixed $v): bool => $v !== null);

        /** @var array<string, mixed> */
        return (array) $this->http->postWithHeaderReplay('/v1/events', $body, $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function retrieve(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey));
    }

    /** Read the Event's exact immutable configuration binding and audit history.
     *
     * @return array<string, mixed>
     */
    public function retrieveConfigurationBinding(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            '/v1/events/' . HttpClient::encode($eventKey) . '/event-configuration',
        );
    }

    /**
     * Bind an exact published version, or pass null to detach.
     *
     * This compare-and-set mutation remains single-attempt because the public
     * operation does not promise exact response replay.
     *
     * @param array{id: string, version: int}|null $configuration
     * @return array<string, mixed>
     */
    public function updateConfigurationBinding(
        string $eventKey,
        int $expectedRevision,
        ?array $configuration,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->put(
            '/v1/events/' . HttpClient::encode($eventKey) . '/event-configuration',
            [
                'expectedRevision' => $expectedRevision,
                'configuration' => $configuration,
            ],
        );
    }

    /**
     * Change an event. Only the fields you give change, and null clears one that can be empty.
     *
     * `expectedEventRevision` refuses the change with `409 event_revision_conflict` when someone
     * else changed the event first, and `notifyBuyers` true emails ticket holders about a new
     * time or venue. `whoCanBook` and the fields after it are for guest lists.
     *
     * @param array{name?:string,description?:?string,startsAt?:?int,endsAt?:?int,doorsAt?:?int,timezone?:?string,venue?:?string,currency?:?string,locale?:?string,externalRef?:?string,salesOpenAt?:int|string|null,salesCloseAt?:int|string|null,autoEndAt?:int|string|null,sectionStates?:array<string,'open'|'closed'|'hidden'>,maxTicketsPerOrder?:?int,maxTicketsPerBuyer?:?int,membersOnly?:bool,expectedEventRevision?:int,notifyBuyers?:bool,whoCanBook?:'anyone'|'guests'|'both',seatChoice?:array<string,mixed>,guestLinks?:array<string,mixed>,parties?:array<string,mixed>,teamSeats?:'fixed'|'changeable',guestDates?:array<string,mixed>,guestInstructions?:array<string,string>}|array<string,mixed> $fields
     * @return array<string, mixed>
     */
    public function update(string $eventKey, array $fields): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->patch('/v1/events/' . HttpClient::encode($eventKey), $fields);
    }

    public function delete(string $eventKey): mixed
    {
        return $this->http->delete('/v1/events/' . HttpClient::encode($eventKey));
    }

    /**
     * Upload raw PNG, JPEG, or WebP poster bytes (maximum 5 MiB).
     *
     * @return array<string, mixed>
     */
    public function updatePoster(
        string $eventKey,
        string $bytes,
        string $contentType = 'application/octet-stream',
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->putBinary(
            '/v1/events/' . HttpClient::encode($eventKey) . '/poster',
            $bytes,
            $contentType,
        );
    }

    /** @return array<string, mixed> */
    public function deletePoster(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->delete('/v1/events/' . HttpClient::encode($eventKey) . '/poster');
    }

    /** Move a live event onto the latest published version of its chart. */
    public function updateChart(
        string $eventKey,
        ?bool $acknowledgeDroppedAssignments = null,
        ?string $reason = null,
    ): mixed
    {
        return $this->http->post(
            '/v1/events/' . HttpClient::encode($eventKey) . '/update-chart',
            array_filter([
                'acknowledgeDroppedAssignments' => $acknowledgeDroppedAssignments,
                'reason' => $reason,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /** Stop buyer sales. Existing holds keep their TTL. */
    public function close(string $eventKey): mixed
    {
        return $this->http->post('/v1/events/' . HttpClient::encode($eventKey) . '/close');
    }

    /**
     * Open a paused event's sales again. A date its season cancelled never opens again:
     * `409 season_date_cancelled`.
     */
    public function reopen(string $eventKey): mixed
    {
        return $this->http->post('/v1/events/' . HttpClient::encode($eventKey) . '/reopen');
    }

    public function archive(string $eventKey): mixed
    {
        return $this->http->post('/v1/events/' . HttpClient::encode($eventKey) . '/archive');
    }

    /**
     * Restore an archived event.
     *
     * Buyer sales stay paused until you open them again. Sent once.
     *
     * @return array<string, mixed>
     */
    public function unarchive(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post('/v1/events/' . HttpClient::encode($eventKey) . '/unarchive');
    }

    /**
     * End an event: no more sales anywhere, the box office included. Sent once.
     *
     * @return array<string, mixed>
     */
    public function end(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post('/v1/events/' . HttpClient::encode($eventKey) . '/end');
    }

    /**
     * Copy an event and its settings, and optionally its blocked seats and channels.
     *
     * Retried safely with one Idempotency-Key. Times are epoch milliseconds. Pass `null` for
     * `startsAt` to leave the copy without a start.
     *
     * @param array{name?:string,slug?:string,startsAt?:?int,copyBlocks?:bool,copyChannels?:bool} $params
     * @return array<string, mixed>
     */
    public function copy(string $eventKey, array $params = [], ?string $idempotencyKey = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->postWithHeaderReplay(
            '/v1/events/' . HttpClient::encode($eventKey) . '/duplicate',
            $params === [] ? null : $params,
            $idempotencyKey,
        );
    }

    public function retrieveHoldTtl(string $eventKey): mixed
    {
        return $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/hold-ttl');
    }

    public function updateHoldTtl(string $eventKey, ?int $holdTtlMs): mixed
    {
        return $this->http->post(
            '/v1/events/' . HttpClient::encode($eventKey) . '/hold-ttl',
            ['holdTtlMs' => $holdTtlMs],
        );
    }

    /** @return array<string, mixed> */
    public function listTicketReleases(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/releases');
    }

    /**
     * Replace every ticket release for an event.
     *
     * This is deliberately single-attempt: unlike template instantiation, the
     * route does not promise exact idempotent-response replay.
     *
     * @param list<array<string, mixed>> $releases
     * @return array<string, mixed>
     */
    public function updateTicketReleases(string $eventKey, array $releases): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->put(
            '/v1/events/' . HttpClient::encode($eventKey) . '/releases',
            ['releases' => $releases],
        );
    }

    /**
     * Close one release while preserving its audit provenance.
     *
     * @return array<string, mixed>
     */
    public function closeTicketRelease(string $eventKey, string $releaseId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/events/' . HttpClient::encode($eventKey) . '/releases/' . HttpClient::encode($releaseId) . '/close',
        );
    }

    public function retrieveReport(string $eventKey): mixed
    {
        return $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/report');
    }

    public function retrieveLog(string $eventKey, ?int $limit = null, ?int $before = null): mixed
    {
        return $this->http->get(
            '/v1/events/' . HttpClient::encode($eventKey) . '/log',
            ['limit' => $limit, 'before' => $before],
        );
    }

    /**
     * Retrieve who takes payment for an event, and what blocks a change.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventBuyerCheckout(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/buyer-checkout');
    }

    /**
     * Choose SeatLayer checkout or your own for an event.
     *
     * A compare-and-set on `$expectedRevision`, sent once.
     *
     * @param 'seatlayer'|'integrator' $buyerCheckout
     * @return array<string, mixed>
     */
    public function replaceEventBuyerCheckout(string $eventKey, string $buyerCheckout, int $expectedRevision): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->put(
            '/v1/events/' . HttpClient::encode($eventKey) . '/buyer-checkout',
            ['buyerCheckout' => $buyerCheckout, 'expectedRevision' => $expectedRevision],
        );
    }

    /**
     * Retrieve an event's payment gateway and the ones it could use, optionally checked
     * against another currency.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventPaymentGateway(string $eventKey, ?string $currency = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            '/v1/events/' . HttpClient::encode($eventKey) . '/payment-gateway',
            array_filter(['currency' => $currency], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Assign one of the organization's connected gateways to an event. Sent once.
     *
     * @param array{connectionId?:?string,provider?:?string} $params
     * @return array<string, mixed>
     */
    public function replaceEventPaymentGateway(string $eventKey, array $params = []): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->putObject(
            '/v1/events/' . HttpClient::encode($eventKey) . '/payment-gateway',
            $params,
        );
    }

    /**
     * Retrieve what an event still needs before its next sales step.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventSalesReadiness(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/sales/readiness');
    }

    /**
     * Record a test order as the event's sales preflight. Sent once.
     *
     * @return array<string, mixed>
     */
    public function preflightEventSales(string $eventKey, string $orderId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/events/' . HttpClient::encode($eventKey) . '/sales/preflight',
            ['orderId' => $orderId],
        );
    }

    /**
     * Move an event's sales to testable, live, paused or ended.
     *
     * A compare-and-set on `$expectedRevision`, sent once. A date its season cancelled never
     * opens again: moving it to `testable` or `live` answers `409 season_date_cancelled`.
     *
     * @param 'setup'|'testable'|'live'|'paused'|'ended' $to
     * @return array<string, mixed>
     */
    public function transitionEventSales(
        string $eventKey,
        string $to,
        int $expectedRevision,
        ?string $reason = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/events/' . HttpClient::encode($eventKey) . '/sales/transition',
            array_filter([
                'to' => $to,
                'expectedRevision' => $expectedRevision,
                'reason' => $reason,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Retrieve an event's booking fee.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventBookingFee(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/booking-fee');
    }

    /**
     * Set an event's booking fee in minor units, or pass null to clear it. Sent once.
     *
     * `$bookingFeeRule` makes the fee depend on the price or the ticket type: `percentBp` (500 is
     * 5%), `lowestMinor`, `highestMinor` and `types`, all optional. `$bookingFeeMinor` is then the
     * fixed part. Left out, a saved rule stays while the number does not change; `$clearRule` goes
     * back to a fixed amount.
     *
     * @param array{percentBp?:?int,lowestMinor?:?int,highestMinor?:?int,types?:list<array{categoryKey:string,tierId?:?string,fixedMinor?:?int,percentBp?:?int}>|null}|null $bookingFeeRule
     * @return array<string, mixed>
     */
    public function replaceEventBookingFee(
        string $eventKey,
        ?int $bookingFeeMinor,
        ?array $bookingFeeRule = null,
        bool $clearRule = false,
    ): array {
        $body = ['bookingFeeMinor' => $bookingFeeMinor];
        if ($bookingFeeRule !== null || $clearRule) {
            $body['bookingFeeRule'] = $clearRule ? null : $bookingFeeRule;
        }

        /** @var array<string, mixed> */
        return (array) $this->http->put('/v1/events/' . HttpClient::encode($eventKey) . '/booking-fee', $body);
    }

    /**
     * List an event's discount codes.
     *
     * @return array<string, mixed>
     */
    public function listEventDiscountCodes(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/discount-codes');
    }

    /**
     * Create a discount code for an event. Sent once.
     *
     * `ticketTypes` limits the code to some ticket types, `minTickets` asks for a number of
     * tickets in the order, and `oncePerCustomer` lets each buyer use it once.
     *
     * @param array{code:string,kind:'percent'|'amount',percent?:int,amountMinor?:int,startsAt?:?int,endsAt?:?int,maxUses?:?int,active?:bool,ticketTypes?:list<array{categoryKey:string,tierId?:?string}>|null,minTickets?:?int,oncePerCustomer?:bool} $params
     * @return array<string, mixed>
     */
    public function createEventDiscountCode(string $eventKey, array $params): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/events/' . HttpClient::encode($eventKey) . '/discount-codes',
            $params,
        );
    }

    /**
     * Change or pause a discount code. Sent once.
     *
     * @param array{code?:string,kind?:'percent'|'amount',percent?:int,amountMinor?:int,startsAt?:?int,endsAt?:?int,maxUses?:?int,active?:bool,state?:'active'|'paused',ticketTypes?:list<array{categoryKey:string,tierId?:?string}>|null,minTickets?:?int,oncePerCustomer?:bool} $params
     * @return array<string, mixed>
     */
    public function updateEventDiscountCode(string $eventKey, string $codeId, array $params): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->patch(
            '/v1/events/' . HttpClient::encode($eventKey) . '/discount-codes/' . HttpClient::encode($codeId),
            $params,
        );
    }

    /**
     * End a discount code for good.
     *
     * @return array<string, mixed>
     */
    public function endEventDiscountCode(string $eventKey, string $codeId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/events/' . HttpClient::encode($eventKey) . '/discount-codes/' . HttpClient::encode($codeId) . '/end',
        );
    }

    /** Delete a discount code nobody has used. The API answers 204. */
    public function deleteEventDiscountCode(string $eventKey, string $codeId): void
    {
        $this->http->delete(
            '/v1/events/' . HttpClient::encode($eventKey) . '/discount-codes/' . HttpClient::encode($codeId),
        );
    }

    /**
     * Read the event's ticket-type prices and their revision.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventPricing(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/pricing');
    }

    /**
     * Replace the event's ticket-type prices.
     *
     * Send every category once. The expected revision stops two writers overwriting each other.
     * Sent once.
     *
     * @param list<array{key:string,price?:int|float|null,tiers?:list<array{id:string,price:int|float}>}> $categories
     * @return array<string, mixed>
     */
    public function updateEventPricing(string $eventKey, int $expectedRevision, array $categories): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->put(
            '/v1/events/' . HttpClient::encode($eventKey) . '/pricing',
            ['expectedRevision' => $expectedRevision, 'categories' => $categories],
        );
    }

    /**
     * List the seats that have their own price.
     *
     * @return array<string, mixed>
     */
    public function listSeatPrices(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/seat-prices');
    }

    /**
     * Set or clear the price of single seats.
     *
     * Send only the seats that change. Clears apply before sets. Sent once.
     *
     * @param list<array{labels:list<string>,price?:int|float,tiers?:array<string,int|float>}>|null $set
     * @param list<string>|null $clear
     * @return array<string, mixed>
     */
    public function updateSeatPrices(
        string $eventKey,
        int $expectedRevision,
        ?array $set = null,
        ?array $clear = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->patch(
            '/v1/events/' . HttpClient::encode($eventKey) . '/seat-prices',
            array_filter([
                'expectedRevision' => $expectedRevision,
                'set' => $set,
                'clear' => $clear,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Clear every seat's own price. Sent once.
     *
     * @return array<string, mixed>
     */
    public function deleteSeatPrices(string $eventKey, int $expectedRevision): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->delete(
            '/v1/events/' . HttpClient::encode($eventKey) . '/seat-prices',
            null,
            ['expectedRevision' => $expectedRevision],
        );
    }

    /**
     * List the event's group discounts.
     *
     * @return array<string, mixed>
     */
    public function listEventGroupDiscounts(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/group-discounts');
    }

    /**
     * Replace the event's group discounts.
     *
     * A discount left out is gone; orders that used it stay as they are. Sent once.
     *
     * @param list<array{id?:string,minTickets:int,kind:'percent'|'amount',percent?:?int,amountMinor?:?int,ticketTypes?:list<array{categoryKey:string,tierId?:?string}>|null,startsAt?:?int,endsAt?:?int}> $groupDiscounts
     * @return array<string, mixed>
     */
    public function replaceEventGroupDiscounts(string $eventKey, array $groupDiscounts): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->put(
            '/v1/events/' . HttpClient::encode($eventKey) . '/group-discounts',
            ['groupDiscounts' => $groupDiscounts],
        );
    }

    /**
     * Read the event's group booking settings.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventGroupBookings(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get('/v1/events/' . HttpClient::encode($eventKey) . '/group-bookings');
    }

    /**
     * Change the event's group booking settings.
     *
     * A setting left out stays as it is. Sent once. Pass `null` for `firstPaymentPercent` when a
     * group pays for every seat at once.
     *
     * @param array{enabled?:bool,minSeats?:int,maxSeats?:int,firstPaymentPercent?:?int,payByDays?:int,maxUnpaidSeats?:int} $params
     * @return array<string, mixed>
     */
    public function updateEventGroupBookings(string $eventKey, array $params): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->put(
            '/v1/events/' . HttpClient::encode($eventKey) . '/group-bookings',
            $params,
        );
    }

    /**
     * List the event's groups with what is paid and still to pay.
     *
     * @return array<string, mixed>
     */
    public function listEventGroups(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            '/v1/events/' . HttpClient::encode($eventKey) . '/group-bookings/groups',
        );
    }

    /**
     * Email a group's leader a new link and end the old one. Sent once.
     *
     * @return array<string, mixed>
     */
    public function sendGroupLeaderLink(string $eventKey, string $groupId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            '/v1/events/' . HttpClient::encode($eventKey) . '/group-bookings/groups/'
                . HttpClient::encode($groupId) . '/new-link',
        );
    }

    /**
     * List the tickets let in at the door, newest first.
     *
     * @return array<string, mixed>
     */
    public function listEventCheckIns(string $eventKey, ?string $cursor = null, ?int $limit = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            '/v1/events/' . HttpClient::encode($eventKey) . '/check-ins',
            array_filter([
                'cursor' => $cursor,
                'limit' => $limit,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }
}
