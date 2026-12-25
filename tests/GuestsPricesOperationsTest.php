<?php

declare(strict_types=1);

namespace SeatLayer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SeatLayer\SeatLayer;
use SeatLayer\SeatLayerException;

/** The calls added in 0.11.0: each sends exactly the request its contract describes. */
final class GuestsPricesOperationsTest extends TestCase
{
    /** @var list<array{method:string, url:string, headers:array<string,string>, body:?string}> */
    private array $sent = [];

    /** @param list<array{int, string}> $answers */
    private function client(array $answers): SeatLayer
    {
        $this->sent = [];

        return new SeatLayer('sk_test_abc', transport: function (
            string $method,
            string $url,
            array $headers,
            ?string $body,
            float $timeout,
        ) use (&$answers): array {
            /** @var array<string, string> $headers */
            $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            $answer = array_shift($answers);
            self::assertNotNull($answer, 'more requests than answers');

            return ['status' => $answer[0], 'body' => $answer[1], 'headers' => []];
        });
    }

    private static function body(?string $json): mixed
    {
        return $json === null ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{callable(SeatLayer): mixed, string, string, ?array<string, mixed>, ?string}> */
    public static function operations(): array
    {
        return [
            'retrieveMe' => [
                static fn (SeatLayer $sdk): mixed => $sdk->retrieveMe(),
                'GET',
                '/v1/me',
                null,
                null,
            ],
            'createPanoramaManifestJob' => [
                static fn (SeatLayer $sdk): mixed => $sdk->charts->createPanoramaManifestJob(
                    'c/1',
                    text: "scope,key\n",
                    format: 'csv',
                    expectedUpdatedAt: 1798848000000,
                ),
                'POST',
                '/v1/charts/c%2F1/panorama-manifests',
                ['text' => "scope,key\n", 'format' => 'csv', 'expectedUpdatedAt' => 1798848000000],
                null,
            ],
            'retrievePanoramaManifestJob' => [
                static fn (SeatLayer $sdk): mixed => $sdk->charts->retrievePanoramaManifestJob('c/1', 'job/1'),
                'GET',
                '/v1/charts/c%2F1/panorama-manifests/job%2F1',
                null,
                null,
            ],
            'copyEvent' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->copy(
                    'ev a/1',
                    [
                        'name' => 'New name',
                        'slug' => 'gala-2',
                        'startsAt' => null,
                        'copyBlocks' => false,
                        'copyChannels' => true,
                    ],
                    idempotencyKey: 'copy-event-1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/duplicate',
                [
                    'name' => 'New name',
                    'slug' => 'gala-2',
                    'startsAt' => null,
                    'copyBlocks' => false,
                    'copyChannels' => true,
                ],
                'copy-event-1',
            ],
            'endEvent' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->end('ev a/1'),
                'POST',
                '/v1/events/ev%20a%2F1/end',
                null,
                null,
            ],
            'unarchiveEvent' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->unarchive('ev a/1'),
                'POST',
                '/v1/events/ev%20a%2F1/unarchive',
                null,
                null,
            ],
            'retrieveEventPricing' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->retrieveEventPricing('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/pricing',
                null,
                null,
            ],
            'updateEventPricing' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->updateEventPricing(
                    'ev a/1',
                    expectedRevision: 7,
                    categories: [
                        ['key' => 'std', 'price' => 30],
                        ['key' => 'vip', 'price' => null],
                        [
                            'key' => 'circle',
                            'tiers' => [['id' => 'adult', 'price' => 40], ['id' => 'child', 'price' => 20.5]],
                        ],
                    ],
                ),
                'PUT',
                '/v1/events/ev%20a%2F1/pricing',
                [
                    'expectedRevision' => 7,
                    'categories' => [
                        ['key' => 'std', 'price' => 30],
                        ['key' => 'vip', 'price' => null],
                        [
                            'key' => 'circle',
                            'tiers' => [['id' => 'adult', 'price' => 40], ['id' => 'child', 'price' => 20.5]],
                        ],
                    ],
                ],
                null,
            ],
            'listSeatPrices' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->listSeatPrices('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/seat-prices',
                null,
                null,
            ],
            'updateSeatPrices' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->updateSeatPrices(
                    'ev a/1',
                    expectedRevision: 7,
                    set: [
                        ['labels' => ['A-1', 'A-2'], 'price' => 0],
                        ['labels' => ['B-1'], 'tiers' => ['adult' => 150]],
                    ],
                    clear: ['C-1'],
                ),
                'PATCH',
                '/v1/events/ev%20a%2F1/seat-prices',
                [
                    'expectedRevision' => 7,
                    'set' => [
                        ['labels' => ['A-1', 'A-2'], 'price' => 0],
                        ['labels' => ['B-1'], 'tiers' => ['adult' => 150]],
                    ],
                    'clear' => ['C-1'],
                ],
                null,
            ],
            'deleteSeatPrices' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->deleteSeatPrices(
                    'ev a/1',
                    expectedRevision: 7,
                ),
                'DELETE',
                '/v1/events/ev%20a%2F1/seat-prices',
                ['expectedRevision' => 7],
                null,
            ],
            'listEventGroupDiscounts' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->listEventGroupDiscounts('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/group-discounts',
                null,
                null,
            ],
            'replaceEventGroupDiscounts' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->replaceEventGroupDiscounts(
                    'ev a/1',
                    groupDiscounts: [
                        ['minTickets' => 4, 'kind' => 'percent', 'percent' => 10],
                        [
                            'id' => 'gd_1',
                            'minTickets' => 10,
                            'kind' => 'amount',
                            'amountMinor' => 1000,
                            'ticketTypes' => [
                                ['categoryKey' => 'stalls', 'tierId' => null],
                                ['categoryKey' => 'circle', 'tierId' => 'adult'],
                            ],
                            'startsAt' => 1798848000000,
                            'endsAt' => null,
                        ],
                    ],
                ),
                'PUT',
                '/v1/events/ev%20a%2F1/group-discounts',
                [
                    'groupDiscounts' => [
                        ['minTickets' => 4, 'kind' => 'percent', 'percent' => 10],
                        [
                            'id' => 'gd_1',
                            'minTickets' => 10,
                            'kind' => 'amount',
                            'amountMinor' => 1000,
                            'ticketTypes' => [
                                ['categoryKey' => 'stalls', 'tierId' => null],
                                ['categoryKey' => 'circle', 'tierId' => 'adult'],
                            ],
                            'startsAt' => 1798848000000,
                            'endsAt' => null,
                        ],
                    ],
                ],
                null,
            ],
            'retrieveEventGroupBookings' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->retrieveEventGroupBookings('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/group-bookings',
                null,
                null,
            ],
            'updateEventGroupBookings' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->updateEventGroupBookings(
                    'ev a/1',
                    [
                        'enabled' => true,
                        'minSeats' => 10,
                        'maxSeats' => 30,
                        'firstPaymentPercent' => null,
                        'payByDays' => 14,
                        'maxUnpaidSeats' => 0,
                    ],
                ),
                'PUT',
                '/v1/events/ev%20a%2F1/group-bookings',
                [
                    'enabled' => true,
                    'minSeats' => 10,
                    'maxSeats' => 30,
                    'firstPaymentPercent' => null,
                    'payByDays' => 14,
                    'maxUnpaidSeats' => 0,
                ],
                null,
            ],
            'listEventGroups' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->listEventGroups('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/group-bookings/groups',
                null,
                null,
            ],
            'sendGroupLeaderLink' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->sendGroupLeaderLink('ev a/1', 'grp/1'),
                'POST',
                '/v1/events/ev%20a%2F1/group-bookings/groups/grp%2F1/new-link',
                null,
                null,
            ],
            'listEventCheckIns' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->listEventCheckIns(
                    'ev a/1',
                    cursor: 'c/1',
                    limit: 10,
                ),
                'GET',
                '/v1/events/ev%20a%2F1/check-ins?cursor=c%2F1&limit=10',
                null,
                null,
            ],
            'blockBestAvailable' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->blockBestAvailable(
                    'ev a/1',
                    [
                        'qty' => 3,
                        'releaseAt' => 1798848000000,
                        'blockRef' => 'offer-1',
                        'categoryKey' => 'stalls',
                        'zoneId' => 'zone-1',
                        'nearLabels' => ['A-1'],
                        'preferAisle' => true,
                        'accessibility' => ['step-free'],
                        'channelIds' => ['ch_1'],
                        'ignoreChannelRestrictions' => true,
                        'reason' => 'Reseat',
                    ],
                ),
                'POST',
                '/v1/events/ev%20a%2F1/best-available-block',
                [
                    'qty' => 3,
                    'releaseAt' => 1798848000000,
                    'blockRef' => 'offer-1',
                    'categoryKey' => 'stalls',
                    'zoneId' => 'zone-1',
                    'nearLabels' => ['A-1'],
                    'preferAisle' => true,
                    'accessibility' => ['step-free'],
                    'channelIds' => ['ch_1'],
                    'ignoreChannelRestrictions' => true,
                    'reason' => 'Reseat',
                ],
                null,
            ],
            'putUpForResale' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->putUpForResale(
                    'ev a/1',
                    objects: ['A-1', 'A-2'],
                    listingId: 'listing-1',
                ),
                'PUT',
                '/v1/events/ev%20a%2F1/actions/put-up-for-resale',
                ['objects' => ['A-1', 'A-2'], 'listingId' => 'listing-1'],
                null,
            ],
            'removeFromResale' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->removeFromResale(
                    'ev a/1',
                    objects: ['A-1', 'A-2'],
                ),
                'PUT',
                '/v1/events/ev%20a%2F1/actions/remove-from-resale',
                ['objects' => ['A-1', 'A-2']],
                null,
            ],
            'listResaleListings' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->listResaleListings('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/resale-listings',
                null,
                null,
            ],
            'retrieveResaleSummary' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->retrieveResaleSummary(
                    'ev a/1',
                    since: 1798848000000,
                ),
                'GET',
                '/v1/events/ev%20a%2F1/resale-summary?since=1798848000000',
                null,
                null,
            ],
            'listInventoryBookingChanges' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->listBookingChanges(
                    'ev a/1',
                    after: 41,
                    limit: 10,
                ),
                'GET',
                '/v1/events/ev%20a%2F1/booking-changes?after=41&limit=10',
                null,
                null,
            ],
            'rotateWebhookSecret' => [
                static fn (SeatLayer $sdk): mixed => $sdk->webhooks->rotateSecret('wh/1'),
                'POST',
                '/v1/webhooks/wh%2F1/rotate-secret',
                null,
                null,
            ],
            'replayWebhookDelivery' => [
                static fn (SeatLayer $sdk): mixed => $sdk->webhooks->replayDelivery('wh/1', 'del/1'),
                'POST',
                '/v1/webhooks/wh%2F1/deliveries/del%2F1/retry',
                null,
                null,
            ],
            'updatePerformanceGroup' => [
                static fn (SeatLayer $sdk): mixed => $sdk->performanceGroups->update(
                    'pg/1',
                    [
                        'expectedRevision' => 7,
                        'name' => 'New name',
                        'externalRef' => null,
                        'selectionMode' => 'same_seat',
                        'audience' => 'public',
                        'salesState' => 'open',
                        'checkoutMode' => 'integrator',
                    ],
                ),
                'PATCH',
                '/v1/performance-groups/pg%2F1',
                [
                    'expectedRevision' => 7,
                    'name' => 'New name',
                    'externalRef' => null,
                    'selectionMode' => 'same_seat',
                    'audience' => 'public',
                    'salesState' => 'open',
                    'checkoutMode' => 'integrator',
                ],
                null,
            ],
            'createCustomerHandoff' => [
                static fn (SeatLayer $sdk): mixed => $sdk->customers->createCustomerHandoff(
                    email: 'priya@example.com',
                    name: 'New name',
                    memberId: '8821',
                    returnPath: '/spring-gala',
                    host: 'tickets.example.com',
                ),
                'POST',
                '/v1/customer-handoffs',
                [
                    'email' => 'priya@example.com',
                    'name' => 'New name',
                    'memberId' => '8821',
                    'returnPath' => '/spring-gala',
                    'host' => 'tickets.example.com',
                ],
                null,
            ],
            'revokeCustomerHandoffs' => [
                static fn (SeatLayer $sdk): mixed => $sdk->customers->revokeCustomerHandoffs(
                    memberId: '8821',
                    email: 'priya@example.com',
                ),
                'POST',
                '/v1/customer-handoffs/revoke',
                ['memberId' => '8821', 'email' => 'priya@example.com'],
                null,
            ],
            'addEventGuests' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->addEventGuests(
                    'ev a/1',
                    guests: [
                        [
                            'name' => 'Sarah Mitchell',
                            'email' => 'sarah@example.com',
                            'phone' => '+44 20 7946 0000',
                            'group' => 'Diamond',
                            'seatsAllowed' => 2,
                            'language' => 'ko',
                            'reference' => 'CRM-1',
                            'party' => 'table 4',
                            'partyChooser' => true,
                            'seats' => ['H-14-25'],
                            'extra' => ['Country' => 'Korea'],
                            'partner' => 'porg_1',
                            'dates' => ['2027-02-01'],
                        ],
                        ['name' => 'Alex Kim', 'email' => 'alex@example.com', 'phone' => null, 'dates' => null],
                    ],
                    send: 'none',
                    idempotencyKey: 'add-event-guests-1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guests',
                [
                    'guests' => [
                        [
                            'name' => 'Sarah Mitchell',
                            'email' => 'sarah@example.com',
                            'phone' => '+44 20 7946 0000',
                            'group' => 'Diamond',
                            'seatsAllowed' => 2,
                            'language' => 'ko',
                            'reference' => 'CRM-1',
                            'party' => 'table 4',
                            'partyChooser' => true,
                            'seats' => ['H-14-25'],
                            'extra' => ['Country' => 'Korea'],
                            'partner' => 'porg_1',
                            'dates' => ['2027-02-01'],
                        ],
                        ['name' => 'Alex Kim', 'email' => 'alex@example.com', 'phone' => null, 'dates' => null],
                    ],
                    'send' => 'none',
                ],
                'add-event-guests-1',
            ],
            'listEventGuests' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->listEventGuests(
                    'ev a/1',
                    status: 'not_chosen',
                    group: 'Diamond',
                    source: 'api',
                    party: 'pty_1',
                    q: 'sar ah',
                    changed: true,
                    givenByTeam: true,
                    inParty: true,
                    backInSource: 'pending',
                    partner: 'none',
                    datesChosen: 'some',
                    date: '2027-02-01',
                    limit: 10,
                    cursor: 'c/1',
                ),
                'GET',
                '/v1/events/ev%20a%2F1/guests?status=not_chosen&group=Diamond&source=api&party=pty_1&q=sar+ah&changed=1&givenByTeam=1&inParty=1&backInSource=pending&partner=none&datesChosen=some&date=2027-02-01&limit=10&cursor=c%2F1',
                null,
                null,
            ],
            'retrieveEventGuest' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->retrieveEventGuest('ev a/1', 'gst/1'),
                'GET',
                '/v1/events/ev%20a%2F1/guests/gst%2F1',
                null,
                null,
            ],
            'updateEventGuest' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->updateEventGuest(
                    'ev a/1',
                    'gst/1',
                    [
                        'name' => 'New name',
                        'email' => 'priya@example.com',
                        'phone' => null,
                        'group' => 'Diamond',
                        'seatsAllowed' => 2,
                        'language' => null,
                        'extra' => ['Country' => null, 'Diet' => 'vegan'],
                        'partner' => null,
                        'dates' => ['ev_1'],
                    ],
                ),
                'PATCH',
                '/v1/events/ev%20a%2F1/guests/gst%2F1',
                [
                    'name' => 'New name',
                    'email' => 'priya@example.com',
                    'phone' => null,
                    'group' => 'Diamond',
                    'seatsAllowed' => 2,
                    'language' => null,
                    'extra' => ['Country' => null, 'Diet' => 'vegan'],
                    'partner' => null,
                    'dates' => ['ev_1'],
                ],
                null,
            ],
            'deleteEventGuest' => [
                static function (SeatLayer $sdk): void {
                    $sdk->guests->deleteEventGuest('ev a/1', 'gst/1');
                },
                'DELETE',
                '/v1/events/ev%20a%2F1/guests/gst%2F1',
                null,
                null,
            ],
            'rotateEventGuestLink' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->rotateEventGuestLink('ev a/1', 'gst/1'),
                'POST',
                '/v1/events/ev%20a%2F1/guests/gst%2F1/link',
                null,
                null,
            ],
            'importEventGuests' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->importEventGuests(
                    'ev a/1',
                    rows: [
                        [
                            'name' => 'Sarah Mitchell',
                            'email' => 'sarah@example.com',
                            'phone' => '+44 20 7946 0000',
                            'group' => 'Diamond',
                            'seatsAllowed' => 2,
                            'language' => 'ko',
                            'reference' => 'CRM-1',
                            'party' => 'table 4',
                            'partyChooser' => true,
                            'seats' => ['H-14-25'],
                            'extra' => ['Country' => 'Korea'],
                            'partner' => 'porg_1',
                            'dates' => ['2027-02-01'],
                        ],
                        ['name' => 'Alex Kim', 'email' => 'alex@example.com', 'phone' => null, 'dates' => null],
                    ],
                    removeMissing: true,
                    send: 'none',
                    dryRun: true,
                    fileName: 'guests.xlsx',
                    idempotencyKey: 'import-event-guests-1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guests/import',
                [
                    'rows' => [
                        [
                            'name' => 'Sarah Mitchell',
                            'email' => 'sarah@example.com',
                            'phone' => '+44 20 7946 0000',
                            'group' => 'Diamond',
                            'seatsAllowed' => 2,
                            'language' => 'ko',
                            'reference' => 'CRM-1',
                            'party' => 'table 4',
                            'partyChooser' => true,
                            'seats' => ['H-14-25'],
                            'extra' => ['Country' => 'Korea'],
                            'partner' => 'porg_1',
                            'dates' => ['2027-02-01'],
                        ],
                        ['name' => 'Alex Kim', 'email' => 'alex@example.com', 'phone' => null, 'dates' => null],
                    ],
                    'removeMissing' => true,
                    'send' => 'none',
                    'dryRun' => true,
                    'fileName' => 'guests.xlsx',
                ],
                'import-event-guests-1',
            ],
            'retrieveEventGuestSummary' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->retrieveEventGuestSummary('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/guests/summary',
                null,
                null,
            ],
            'exportEventGuestsCsv' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->exportEventGuestsCsv('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/guests.csv',
                null,
                null,
            ],
            'retrieveEventGuestGroups' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->retrieveEventGuestGroups('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/guest-groups',
                null,
                null,
            ],
            'replaceEventGuestGroups' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->replaceEventGuestGroups(
                    'ev a/1',
                    groups: [
                        [
                            'group' => 'Diamond',
                            'seatTypes' => ['vip'],
                            'seatsEach' => 2,
                            'opensAt' => 1798848000000,
                        ],
                        ['group' => null, 'seatTypes' => null, 'seatsEach' => 1],
                    ],
                ),
                'PUT',
                '/v1/events/ev%20a%2F1/guest-groups',
                [
                    'groups' => [
                        [
                            'group' => 'Diamond',
                            'seatTypes' => ['vip'],
                            'seatsEach' => 2,
                            'opensAt' => 1798848000000,
                        ],
                        ['group' => null, 'seatTypes' => null, 'seatsEach' => 1],
                    ],
                ],
                null,
            ],
            'createEventGuestParty' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->createEventGuestParty(
                    'ev a/1',
                    guestIds: ['gst_1', 'gst_2'],
                    chooserId: 'gst_1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/parties',
                ['guestIds' => ['gst_1', 'gst_2'], 'chooserId' => 'gst_1'],
                null,
            ],
            'updateEventGuestParty' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->updateEventGuestParty(
                    'ev a/1',
                    'pty/1',
                    chooserId: 'gst_1',
                ),
                'PATCH',
                '/v1/events/ev%20a%2F1/parties/pty%2F1',
                ['chooserId' => 'gst_1'],
                null,
            ],
            'deleteEventGuestParty' => [
                static function (SeatLayer $sdk): void {
                    $sdk->guests->deleteEventGuestParty('ev a/1', 'pty/1');
                },
                'DELETE',
                '/v1/events/ev%20a%2F1/parties/pty%2F1',
                null,
                null,
            ],
            'deleteEventGuestPartyMember' => [
                static function (SeatLayer $sdk): void {
                    $sdk->guests->deleteEventGuestPartyMember('ev a/1', 'pty/1', 'gst/1');
                },
                'DELETE',
                '/v1/events/ev%20a%2F1/parties/pty%2F1/members/gst%2F1',
                null,
                null,
            ],
            'sendEventGuestLinks' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->sendEventGuestLinks(
                    'ev a/1',
                    filter: ['status' => 'not_chosen', 'group' => 'Diamond', 'changed' => 1],
                    idempotencyKey: 'send-event-guest-links-1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guests/send',
                ['filter' => ['status' => 'not_chosen', 'group' => 'Diamond', 'changed' => 1]],
                'send-event-guest-links-1',
            ],
            'remindEventGuests' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->remindEventGuests(
                    'ev a/1',
                    filter: ['status' => 'not_chosen', 'group' => 'Diamond', 'changed' => 1],
                    idempotencyKey: 'remind-event-guests-1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guests/reminders',
                ['filter' => ['status' => 'not_chosen', 'group' => 'Diamond', 'changed' => 1]],
                'remind-event-guests-1',
            ],
            'releaseEventGuestSeats' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->releaseEventGuestSeats('ev a/1', 'gst/1'),
                'POST',
                '/v1/events/ev%20a%2F1/guests/gst%2F1/release',
                null,
                null,
            ],
            'replaceEventGuestSeats' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->replaceEventGuestSeats(
                    'ev a/1',
                    'gst/1',
                    seats: ['H-14-25', 'H-14-26'],
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guests/gst%2F1/move',
                ['seats' => ['H-14-25', 'H-14-26']],
                null,
            ],
            'giveEventGuestSeats' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->giveEventGuestSeats(
                    'ev a/1',
                    'gst/1',
                    seats: ['H-14-25', 'H-14-26'],
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guests/gst%2F1/seats',
                ['seats' => ['H-14-25', 'H-14-26']],
                null,
            ],
            'giveEventGuestsBestSeats' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->giveEventGuestsBestSeats(
                    'ev a/1',
                    filter: ['status' => 'not_chosen', 'group' => 'Diamond', 'changed' => 1],
                    cursor: 'c/1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guests/seat',
                [
                    'filter' => ['status' => 'not_chosen', 'group' => 'Diamond', 'changed' => 1],
                    'cursor' => 'c/1',
                ],
                null,
            ],
            'giveEventGuestsToPartner' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->giveEventGuestsToPartner(
                    'ev a/1',
                    guestIds: ['gst_1', 'gst_2'],
                    partner: null,
                    dryRun: true,
                    idempotencyKey: 'give-event-guests-to-partner-1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guests/partner',
                ['guestIds' => ['gst_1', 'gst_2'], 'partner' => null, 'dryRun' => true],
                'give-event-guests-to-partner-1',
            ],
            'listEventGuestHistory' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->listEventGuestHistory('ev a/1', 'gst/1'),
                'GET',
                '/v1/events/ev%20a%2F1/guests/gst%2F1/history',
                null,
                null,
            ],
            'listEventGuestSources' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->listEventGuestSources('ev a/1'),
                'GET',
                '/v1/events/ev%20a%2F1/guest-sources',
                null,
                null,
            ],
            'createEventGuestSource' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->createEventGuestSource(
                    'ev a/1',
                    kind: 'hook',
                    check: 'signature',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guest-sources',
                ['kind' => 'hook', 'check' => 'signature'],
                null,
            ],
            'updateEventGuestSource' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->updateEventGuestSource(
                    'ev a/1',
                    'src/1',
                    state: 'paused',
                    check: 'signature',
                    mapping: [
                        'email' => 'answers.email',
                        'firstName' => 'answers.first',
                        'lastName' => 'answers.last',
                        'extra' => ['Country' => 'answers.country'],
                        'cancel' => ['path' => 'status', 'value' => 'cancelled'],
                    ],
                ),
                'PATCH',
                '/v1/events/ev%20a%2F1/guest-sources/src%2F1',
                [
                    'state' => 'paused',
                    'check' => 'signature',
                    'mapping' => [
                        'email' => 'answers.email',
                        'firstName' => 'answers.first',
                        'lastName' => 'answers.last',
                        'extra' => ['Country' => 'answers.country'],
                        'cancel' => ['path' => 'status', 'value' => 'cancelled'],
                    ],
                ],
                null,
            ],
            'deleteEventGuestSource' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->deleteEventGuestSource('ev a/1', 'src/1'),
                'DELETE',
                '/v1/events/ev%20a%2F1/guest-sources/src%2F1',
                null,
                null,
            ],
            'retrieveEventGuestSourceSample' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->retrieveEventGuestSourceSample(
                    'ev a/1',
                    'src/1',
                ),
                'GET',
                '/v1/events/ev%20a%2F1/guest-sources/src%2F1/sample',
                null,
                null,
            ],
            'rotateEventGuestSourceHook' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->rotateEventGuestSourceHook(
                    'ev a/1',
                    'src/1',
                ),
                'POST',
                '/v1/events/ev%20a%2F1/guest-sources/src%2F1/rotate-hook',
                null,
                null,
            ],
            'listGuestEvents' => [
                static fn (SeatLayer $sdk): mixed => $sdk->guests->listGuestEvents(
                    event: 'guest.added',
                    eventKey: 'ev_1',
                    limit: 10,
                ),
                'GET',
                '/v1/guest-events?event=guest.added&eventKey=ev_1&limit=10',
                null,
                null,
            ],
        ];
    }

    /**
     * @param callable(SeatLayer): mixed $call
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('operations')]
    public function testSendsTheRequestItsContractDescribes(
        callable $call,
        string $method,
        string $path,
        ?array $body,
        ?string $key,
    ): void {
        $call($this->client([[200, '{}']]));

        self::assertCount(1, $this->sent);
        self::assertSame($method, $this->sent[0]['method']);
        self::assertSame('https://api.seatlayer.io' . str_replace('+', '%20', $path), str_replace('+', '%20', $this->sent[0]['url']));
        self::assertSame($body, self::body($this->sent[0]['body']));
        self::assertSame($key, $this->sent[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function testCopiesAnEventWithNoBodyWhenNothingIsOverridden(): void
    {
        $this->client([[201, '{}']])->events->copy('ev_1');
        self::assertNull($this->sent[0]['body']);
        self::assertArrayHasKey('Idempotency-Key', $this->sent[0]['headers']);
    }

    public function testReturnsTheCsvAsText(): void
    {
        $csv = "name,email\nSarah,sarah@example.com\n";
        self::assertSame($csv, $this->client([[200, $csv]])->guests->exportEventGuestsCsv('ev_1'));
    }

    public function testRetriesAGuestBatchWithOneKeyAndNeverANewSecret(): void
    {
        $guest = ['name' => 'Sarah', 'email' => 'sarah@example.com'];
        $this->client([[503, '{}'], [201, '{}']])->guests->addEventGuests('ev_1', [$guest]);
        self::assertCount(2, $this->sent);
        self::assertSame($this->sent[0]['headers']['Idempotency-Key'], $this->sent[1]['headers']['Idempotency-Key']);

        foreach ([
            static fn (SeatLayer $sdk): mixed => $sdk->guests->createEventGuestSource('ev_1', 'hook'),
            static fn (SeatLayer $sdk): mixed => $sdk->webhooks->rotateSecret('wh_1'),
            static fn (SeatLayer $sdk): mixed => $sdk->customers->createCustomerHandoff('priya@example.com'),
            static fn (SeatLayer $sdk): mixed => $sdk->events->deleteSeatPrices('ev_1', 1),
        ] as $call) {
            try {
                $call($this->client([[503, '{}'], [200, '{}']]));
                self::fail('a 503 must be raised');
            } catch (SeatLayerException) {
                self::assertCount(1, $this->sent);
            }
        }
    }
}
