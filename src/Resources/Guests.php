<?php

declare(strict_types=1);

namespace SeatLayer\Resources;

use SeatLayer\HttpClient;

/**
 * Guest lists: the people invited to an event, their links, parties, groups and seats, and
 * the tools they come from.
 *
 * Turn an event into a guest-list event with `whoCanBook` on `events->create()`. Guest lists
 * need an event on SeatLayer checkout or a free one.
 */
final class Guests
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    private static function path(string $eventKey, string $suffix): string
    {
        return '/v1/events/' . HttpClient::encode($eventKey) . $suffix;
    }

    /**
     * Add up to 1,000 guests to an event's guest list, or update them.
     *
     * The same email or the same reference is the same guest, never a second one. Rows that
     * changed nothing come back in `problems`. `$send` decides whether SeatLayer emails new guests
     * their link; left out, the event's own setting decides. Retried safely with one
     * Idempotency-Key.
     *
     * @param list<array{name:string,email:string,phone?:?string,group?:?string,seatsAllowed?:?int,language?:?string,reference?:?string,party?:?string,partyChooser?:bool,seats?:list<string>,extra?:array<string,string>,partner?:?string,dates?:list<string>|null}> $guests
     * @param 'email'|'none'|null $send
     * @return array<string, mixed>
     */
    public function addEventGuests(
        string $eventKey,
        array $guests,
        ?string $send = null,
        ?string $idempotencyKey = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->postWithHeaderReplay(
            self::path($eventKey, '/guests'),
            array_filter([
                'guests' => $guests,
                'send' => $send,
            ], static fn (mixed $value): bool => $value !== null),
            $idempotencyKey,
        );
    }

    /**
     * List an event's guests, one page at a time.
     *
     * @param 'invited'|'opened'|'chosen'|'cancelled'|'not_chosen'|null $status
     * @param 'pending'|null $backInSource
     * @param 'all'|'some'|'none'|null $datesChosen
     * @return array<string, mixed>
     */
    public function listEventGuests(
        string $eventKey,
        ?string $status = null,
        ?string $group = null,
        ?string $source = null,
        ?string $party = null,
        ?string $q = null,
        bool $changed = false,
        bool $givenByTeam = false,
        bool $inParty = false,
        ?string $backInSource = null,
        ?string $partner = null,
        ?string $datesChosen = null,
        ?string $date = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            self::path($eventKey, '/guests'),
            array_filter([
                'status' => $status,
                'group' => $group,
                'source' => $source,
                'party' => $party,
                'q' => $q,
                'changed' => $changed ? 1 : null,
                'givenByTeam' => $givenByTeam ? 1 : null,
                'inParty' => $inParty ? 1 : null,
                'backInSource' => $backInSource,
                'partner' => $partner,
                'datesChosen' => $datesChosen,
                'date' => $date,
                'limit' => $limit,
                'cursor' => $cursor,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Read one guest.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventGuest(string $eventKey, string $guestId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(self::path($eventKey, '/guests/' . HttpClient::encode($guestId)));
    }

    /**
     * Change a guest's details.
     *
     * A new email address gives the guest a new link, and the old one stops. Sent once. Pass
     * `null` to clear a value, or for `partner` to take the guest back.
     *
     * @param array{name?:string,email?:string,phone?:?string,group?:?string,seatsAllowed?:?int,language?:?string,extra?:array<string,string|null>,partner?:?string,dates?:list<string>|null} $params
     * @return array<string, mixed>
     */
    public function updateEventGuest(string $eventKey, string $guestId, array $params): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->patch(
            self::path($eventKey, '/guests/' . HttpClient::encode($guestId)),
            $params,
        );
    }

    /**
     * Remove a guest: their seats are freed and their link stops.
     *
     * The API answers 204. Sent once.
     */
    public function deleteEventGuest(string $eventKey, string $guestId): void
    {
        $this->http->delete(self::path($eventKey, '/guests/' . HttpClient::encode($guestId)));
    }

    /**
     * Give a guest a new link; the old one stops working. Sent once.
     *
     * @return array<string, mixed>
     */
    public function rotateEventGuestLink(string $eventKey, string $guestId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            self::path($eventKey, '/guests/' . HttpClient::encode($guestId) . '/link'),
        );
    }

    /**
     * Import a guest file's rows, or check them first.
     *
     * With `$dryRun` the answer says what the rows would do, and nothing changes. When the answer
     * has `pending`, send the same rows again with a new key. `$send` decides whether SeatLayer
     * emails new guests their link; left out, the event's own setting decides. Retried safely with
     * one Idempotency-Key.
     *
     * @param list<array{name:string,email:string,phone?:?string,group?:?string,seatsAllowed?:?int,language?:?string,reference?:?string,party?:?string,partyChooser?:bool,seats?:list<string>,extra?:array<string,string>,partner?:?string,dates?:list<string>|null}> $rows
     * @param 'email'|'none'|null $send
     * @return array<string, mixed>
     */
    public function importEventGuests(
        string $eventKey,
        array $rows,
        ?bool $removeMissing = null,
        ?string $send = null,
        ?bool $dryRun = null,
        ?string $fileName = null,
        ?string $idempotencyKey = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->postWithHeaderReplay(
            self::path($eventKey, '/guests/import'),
            array_filter([
                'rows' => $rows,
                'removeMissing' => $removeMissing,
                'send' => $send,
                'dryRun' => $dryRun,
                'fileName' => $fileName,
            ], static fn (mixed $value): bool => $value !== null),
            $idempotencyKey,
        );
    }

    /**
     * Count an event's guests by state, source and group.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventGuestSummary(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(self::path($eventKey, '/guests/summary'));
    }

    /** Download an event's guest list as CSV. */
    public function exportEventGuestsCsv(string $eventKey): string
    {
        return $this->http->getText(self::path($eventKey, '/guests.csv'));
    }

    /**
     * Read where each guest group may sit.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventGuestGroups(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(self::path($eventKey, '/guest-groups'));
    }

    /**
     * Replace where each guest group may sit.
     *
     * A group left out has no rule afterwards. Sent once.
     *
     * @param list<array{group:?string,seatTypes:list<string>|null,seatsEach:int,opensAt?:?int}> $groups
     * @return array<string, mixed>
     */
    public function replaceEventGuestGroups(string $eventKey, array $groups): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->put(self::path($eventKey, '/guest-groups'), ['groups' => $groups]);
    }

    /**
     * Make a party of guests who choose together. Sent once.
     *
     * @param list<string> $guestIds
     * @return array<string, mixed>
     */
    public function createEventGuestParty(string $eventKey, array $guestIds, string $chooserId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            self::path($eventKey, '/parties'),
            ['guestIds' => $guestIds, 'chooserId' => $chooserId],
        );
    }

    /**
     * Let another person in a party choose. Sent once.
     *
     * @return array<string, mixed>
     */
    public function updateEventGuestParty(string $eventKey, string $partyId, string $chooserId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->patch(
            self::path($eventKey, '/parties/' . HttpClient::encode($partyId)),
            ['chooserId' => $chooserId],
        );
    }

    /** End a party; each person then chooses alone. The API answers 204. Sent once. */
    public function deleteEventGuestParty(string $eventKey, string $partyId): void
    {
        $this->http->delete(self::path($eventKey, '/parties/' . HttpClient::encode($partyId)));
    }

    /** Take a guest out of a party. The API answers 204. Sent once. */
    public function deleteEventGuestPartyMember(string $eventKey, string $partyId, string $guestId): void
    {
        $this->http->delete(
            self::path($eventKey, '/parties/' . HttpClient::encode($partyId) . '/members/'
                . HttpClient::encode($guestId)),
        );
    }

    /**
     * Email guests their links now.
     *
     * Name the guests by id or by filter. A send bigger than the daily email allowance goes out
     * over the next days. Retried safely with one Idempotency-Key.
     *
     * @param list<string>|null $guestIds
     * @param array{status?:'invited'|'opened'|'chosen'|'cancelled'|'not_chosen',group?:string,source?:string,party?:string,q?:string,changed?:1,givenByTeam?:1,inParty?:1,backInSource?:'pending',partner?:string}|null $filter
     * @return array<string, mixed>
     */
    public function sendEventGuestLinks(
        string $eventKey,
        ?array $guestIds = null,
        ?array $filter = null,
        ?string $idempotencyKey = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->postWithHeaderReplay(
            self::path($eventKey, '/guests/send'),
            array_filter([
                'guestIds' => $guestIds,
                'filter' => $filter,
            ], static fn (mixed $value): bool => $value !== null),
            $idempotencyKey,
        );
    }

    /**
     * Remind guests who have not chosen.
     *
     * A guest gets at most one reminder a week. Retried safely with one Idempotency-Key.
     *
     * @param list<string>|null $guestIds
     * @param array{status?:'invited'|'opened'|'chosen'|'cancelled'|'not_chosen',group?:string,source?:string,party?:string,q?:string,changed?:1,givenByTeam?:1,inParty?:1,backInSource?:'pending',partner?:string}|null $filter
     * @return array<string, mixed>
     */
    public function remindEventGuests(
        string $eventKey,
        ?array $guestIds = null,
        ?array $filter = null,
        ?string $idempotencyKey = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->postWithHeaderReplay(
            self::path($eventKey, '/guests/reminders'),
            array_filter([
                'guestIds' => $guestIds,
                'filter' => $filter,
            ], static fn (mixed $value): bool => $value !== null),
            $idempotencyKey,
        );
    }

    /**
     * Free a guest's seats, so they choose again. Sent once.
     *
     * @return array<string, mixed>
     */
    public function releaseEventGuestSeats(string $eventKey, string $guestId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            self::path($eventKey, '/guests/' . HttpClient::encode($guestId) . '/release'),
        );
    }

    /**
     * Move a guest to other seats in one step. Sent once.
     *
     * @param list<string> $seats
     * @return array<string, mixed>
     */
    public function replaceEventGuestSeats(string $eventKey, string $guestId, array $seats): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            self::path($eventKey, '/guests/' . HttpClient::encode($guestId) . '/move'),
            ['seats' => $seats],
        );
    }

    /**
     * Give one guest these seats.
     *
     * Seats the guest already has are kept. Sent once.
     *
     * @param list<string> $seats
     * @return array<string, mixed>
     */
    public function giveEventGuestSeats(string $eventKey, string $guestId, array $seats): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            self::path($eventKey, '/guests/' . HttpClient::encode($guestId) . '/seats'),
            ['seats' => $seats],
        );
    }

    /**
     * Give the best free seats to guests who have none.
     *
     * One call works through 50 guests at most. While `next` is not null, call again with it as
     * `$cursor`. Sent once.
     *
     * @param list<string>|null $guestIds
     * @param array{status?:'invited'|'opened'|'chosen'|'cancelled'|'not_chosen',group?:string,source?:string,party?:string,q?:string,changed?:1,givenByTeam?:1,inParty?:1,backInSource?:'pending',partner?:string}|null $filter
     * @return array<string, mixed>
     */
    public function giveEventGuestsBestSeats(
        string $eventKey,
        ?array $guestIds = null,
        ?array $filter = null,
        ?string $cursor = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            self::path($eventKey, '/guests/seat'),
            array_filter([
                'guestIds' => $guestIds,
                'filter' => $filter,
                'cursor' => $cursor,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Give guests to a partner, or take them back.
     *
     * A guest in a party brings the whole party. With `$dryRun` nothing changes. Pass `null` for
     * `$partner` to take the guests back. Retried safely with one Idempotency-Key.
     *
     * @param list<string> $guestIds
     * @return array<string, mixed>
     */
    public function giveEventGuestsToPartner(
        string $eventKey,
        array $guestIds,
        ?string $partner,
        ?bool $dryRun = null,
        ?string $idempotencyKey = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->postWithHeaderReplay(
            self::path($eventKey, '/guests/partner'),
            ['guestIds' => $guestIds, 'partner' => $partner]
                + array_filter(['dryRun' => $dryRun], static fn (mixed $value): bool => $value !== null),
            $idempotencyKey,
        );
    }

    /**
     * List what happened to a guest, and who did it.
     *
     * @return array<string, mixed>
     */
    public function listEventGuestHistory(string $eventKey, string $guestId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            self::path($eventKey, '/guests/' . HttpClient::encode($guestId) . '/history'),
        );
    }

    /**
     * List where an event's guests come from.
     *
     * @return array<string, mixed>
     */
    public function listEventGuestSources(string $eventKey): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(self::path($eventKey, '/guest-sources'));
    }

    /**
     * Make a hook address another tool sends guests to.
     *
     * The secret is returned once. Sent once.
     *
     * @param 'hook' $kind
     * @param 'signature'|'token'|'secret'|null $check
     * @return array<string, mixed>
     */
    public function createEventGuestSource(string $eventKey, string $kind, ?string $check = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            self::path($eventKey, '/guest-sources'),
            array_filter([
                'kind' => $kind,
                'check' => $check,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Pause or resume a source, change how its calls are checked, or match its fields.
     *
     * Sent once.
     *
     * @param 'active'|'paused'|null $state
     * @param 'signature'|'token'|'secret'|null $check
     * @param array{email:string,reference?:string,name?:string,firstName?:string,lastName?:string,group?:string,language?:string,seatsAllowed?:string,extra?:array<string,string>,cancel?:array{path:string,value:string}}|null $mapping
     * @return array<string, mixed>
     */
    public function updateEventGuestSource(
        string $eventKey,
        string $sourceId,
        ?string $state = null,
        ?string $check = null,
        ?array $mapping = null,
    ): array {
        /** @var array<string, mixed> */
        return (array) $this->http->patch(
            self::path($eventKey, '/guest-sources/' . HttpClient::encode($sourceId)),
            array_filter([
                'state' => $state,
                'check' => $check,
                'mapping' => $mapping,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * Stop a source for good; its guests stay on the list. Sent once.
     *
     * @return array<string, mixed>
     */
    public function deleteEventGuestSource(string $eventKey, string $sourceId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->delete(
            self::path($eventKey, '/guest-sources/' . HttpClient::encode($sourceId)),
        );
    }

    /**
     * Read the first message a tool sent, to match its fields.
     *
     * @return array<string, mixed>
     */
    public function retrieveEventGuestSourceSample(string $eventKey, string $sourceId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            self::path($eventKey, '/guest-sources/' . HttpClient::encode($sourceId) . '/sample'),
        );
    }

    /**
     * Give a hook address a new address and secret.
     *
     * The secret is returned once. Sent once.
     *
     * @return array<string, mixed>
     */
    public function rotateEventGuestSourceHook(string $eventKey, string $sourceId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->post(
            self::path($eventKey, '/guest-sources/' . HttpClient::encode($sourceId) . '/rotate-hook'),
        );
    }

    /**
     * List recent guest changes, as webhooks send them.
     *
     * @param 'guest.added'|'guest.seat_chosen'|'guest.seat_changed'|'guest.released'|'guest.removed'|null $event
     * @return array<string, mixed>
     */
    public function listGuestEvents(?string $event = null, ?string $eventKey = null, ?int $limit = null): array
    {
        /** @var array<string, mixed> */
        return (array) $this->http->get(
            '/v1/guest-events',
            array_filter([
                'event' => $event,
                'eventKey' => $eventKey,
                'limit' => $limit,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }
}
