# Changelog

## 1.0.0 (unreleased)

- The first stable version. From here on, a 1.x update can add calls, options and answer fields,
  but it never removes or renames one.
- Coming from 0.13.0, your code needs no change. From an older version, read the notes of the
  versions in between.
- New: ten calls for the sales channels of a season, which keep the same seats on every date for
  members, a sponsor or your own shop. `seasons->createSeasonChannel` makes one,
  `seasons->updateSeasonChannelAssignments` gives it seats, and `seasons->createSeasonAccessLink`
  makes a private link that sells them. Others list, change, give seats back, and end a channel or a
  link.
- New: `seasons->createSeasonBuyerAccessSession` takes `channelIds`, the season channels a buyer may
  take seats from.

## 0.13.0 (2026-12-26)

- Stronger when the API is slow or away for a moment. A call is sent up to five times (was three),
  about 0.5, 1, 2 and 4 seconds apart (was much closer), so an outage of a few seconds no longer
  reaches your code.
- The first try of a read gets 5 seconds, then a second one goes out.
- A kept connection that dies without a word no longer blocks every later call of a long-running
  worker: after a try without an answer the next one opens a new connection.
- `inventory->hold`, `inventory->holdBestAvailable`, `inventory->book`, `inventory->boxOfficeBook`
  and `inventory->release` are sent again after a lost answer or a 5xx. A hold carries a key of its
  own and a booking its `bookingRef`, so nothing is held or booked twice.
- So are `seasons->bookSeasonHold`, `performanceGroups->bookHold`,
  `seasons->commitSeasonRenewalOffer` and `seasons->cancelSeasonBooking`: your action id names each
  of them, so it is made once.
- Every other change is sent again when it never reached the API, and after a 429.
- A refund, or another change with an `Idempotency-Key`, whose first try is still running now waits
  for that answer instead of failing with `idempotency_in_progress`. An answer that says
  `retryable: false` is no longer sent again.
- New: `totalTimeout`, the time limit of the whole call. Default 60 seconds.
- New: `idempotencyKey` on `SeatLayerException` and `ConnectionException`, to finish a failed change
  later with the same key.
- New: `alreadyBooked` on a booking's answer names the seats an earlier call with the same
  `bookingRef` had booked.
- New: `seasons->listSeasonStandingAreas` and `seasons->replaceSeasonStandingAreas` choose the
  standing areas a season sells, and how many places in each.
- New: `seasons->listSeasonTables` and `seasons->replaceSeasonTables` choose the categories whose
  whole tables a season sells. A holder import row takes the guests of each table.
- New: `sessions->createDesignerSession` takes `workspace` and `chart`: your own ids for the
  workspace and the chart. The first call with a new id makes them. `person` says who the session is
  for, by your own id.

## 0.12.0 (2026-12-25)

- New: `inventory->holdBestAvailable`, `inventory->bookBestAvailable` and
  `inventory->blockBestAvailable` take `accessibility`: only seats with at least one of these
  accessibility needs. With `wheelchair`, the companion seat beside the space may be picked too.
- New: when too few other seats were free and the pick holds a wheelchair space or a companion seat
  nobody asked for, the answer has `'onlyWheelchairPlacesLeft' => true`.

## 0.11.0 (2026-12-24)

- New: guest lists. `guests` has 30 calls that put named guests on an event
  (`guests->addEventGuests`), send each one a personal link (`guests->sendEventGuestLinks`), give
  them seats (`guests->giveEventGuestsBestSeats`), take guests from another tool
  (`guests->createEventGuestSource`) and list what changed (`guests->listGuestEvents`).
- New: event prices (`events->updateEventPricing`), a price for single seats
  (`events->updateSeatPrices`), group discounts (`events->replaceEventGroupDiscounts`), group
  bookings (`events->updateEventGroupBookings`) and the tickets scanned at the door
  (`events->listEventCheckIns`).
- New: `events->copy`, `events->end` and `events->unarchive`; `performanceGroups->update`;
  `inventory->blockBestAvailable`; `inventory->listBookingChanges`, which lists each new booking and
  cancellation once; and resale (`inventory->putUpForResale`).
- New: `customers->createCustomerHandoff` signs your own member in to their SeatLayer pages,
  `retrieveMe` reads what your key belongs to, and `charts->createPanoramaManifestJob` prepares 360°
  photos.
- New: `webhooks->sendTest`, `webhooks->rotateSecret` and `webhooks->replayDelivery`.
- New: `Webhook::verifyTimed` checks the `X-SeatLayer-Timed-Signature` header and refuses a delivery
  sent more than five minutes ago. `Webhook::verify` works as before.
- New options: `events->create` takes `salesCloseAt`, `autoEndAt`, `whoCanBook`, `bookingMode` and
  `buyerCheckout`; best available takes `nearLabels` and `preferAisle`; `inventory->book` takes
  `blockRef`; `inventory->block` takes `reason`; `inventory->listBookings` takes `channel`, `from`
  and `to`; `channels->updateChannel` takes `priceOverrides` and `salesEndAt`;
  `performanceGroups->create` takes `inclusionMode`, `selectionMode`, `audience` and `checkoutMode`;
  `orders->listOrders` takes `email` and `number`; `sessions->createDesignerSession` takes `locale`.
  A booking fee can depend on the price or the ticket type (`events->replaceEventBookingFee`), and a
  discount code can be limited to ticket types, a number of tickets, or one use per buyer.
- New options on `seasons`, among them `workspaceId` and `singleTicketsAt`.
- Faster: the client keeps its connection open between reads, so a second read does not pay for a
  new TLS handshake, and it asks for compressed answers. A single-attempt mutation still gets a
  connection of its own, so a connection the server just closed can never send it twice.
- `Retry-After` is honoured on a `503` as well as a `429`: up to 10 and 60 seconds. When the API
  asks for longer, the exception comes back at once instead of blocking your request for that long.
- A success that is not JSON is a `ConnectionException` instead of a raw `JsonException`.
- An idempotency key that ends in a line break is refused.
- PHP 8.5: no more deprecation notices from `curl_close()`.
- The `User-Agent` header carries the version (`seatlayer-php/0.11.0`).
- Docs: answer `401` (not `400`) to a webhook delivery that fails verification.

## 0.9.0 (2026-11-11)

- Season seats: `Seasons::setAsideSeasonBlock()` (`POST /v1/seasons/:key/block`),
  `retrieveSeasonBlock()` and `releaseSeasonBlock()` (`POST /v1/seasons/:key/block/release`). Each
  write answers `job` and `block`; follow the job with `retrieveSeasonBulkJob()` (kinds
  `season_block_set_aside` and `season_block_release`, read by id, not listed). Both writes are
  retried safely with one Idempotency-Key, generated when none is given.
- `inventoryMode` on season create and update (opt a season into season seats), read back on every
  season.
- Webhook names `season.block.ready` and `season.block.released` (`Webhooks` takes any name the
  API accepts).
- A season-seats season's date cancel (`createSeasonAmendment()`) or past date
  (`markSeasonPerformancePast()`) can answer `202` while the date leaves every season seat:
  `Seasons::isDateLeavePending()` recognises it.
- New refusals come through `SeatLayerException` and its subclasses with `errorCode`:
  `season_block_not_enabled`, `block_exists`, `block_not_ready`, `season_not_draft_or_active`,
  `block_selection_empty`, `seat_not_in_block`, `season_block_set_aside`,
  `season_inventory_locked`, `date_leave_in_progress`.
  `inventoryMode` can also answer `season_block_packages` (more than one package),
  `season_block_on_sale`, `season_block_exists` and `invalid_inventory_mode`. The set-aside can
  also answer `season_block_packages`, `season_block_one_package`, `plan_not_published`,
  `season_block_undoing`, `chart_unavailable` and `dates_missing`, and the release
  `release_mismatch`. On `503 season_busy` or `season_not_configured`, send the same request again.

- A date its season cancelled never opens again: `transitionEventSales` to `testable` or `live`
  and `reopen` answer `409 season_date_cancelled`, and `updateEventSeries` with `sales` `on`
  leaves it closed as a failed item of the job (`season_date_cancelled`; not in `failedDates`).
- `createSeasonAmendment` refuses to move (`reschedule`), postpone or replace a cancelled date,
  and `markSeasonPerformancePast` refuses to mark one as taken place:
  `409 performance_cancelled`.
- `updateEventSeries` sends only the prices that change: each date keeps its own price for every
  category (or tier) left out, so weekend and weekday prices keep their difference; its
  `categories` is typed `non-empty-list`.
- A season's `transferCutoffHours` / `returnCutoffHours` of `null` means the club default
  (Settings › Ticket site), or until the date starts when the club has none.
- `createHolderTransfer` and `createHolderReturn` are not stopped by the club's customer switches
  in Settings › Ticket site; cut-offs still apply.
- Cancelling a date voids its tickets as a `date_cancel_void` job, named by
  `Seasons::dateCancelVoidJobId($amendmentId)` (`sbj_void_…`) and followed with
  `retrieveSeasonBulkJob`; `season.ticket.voided` says `date_cancelled` for each season ticket
  it voids.
- A Season package holds 2 to 50 dates. `Seasons::holderImportRowsPerCall($dates)` gives the
  most rows one `createSeasonHolderImport` call takes (100 up to 20 dates, 43 at 50); a call
  with more answers `422 invalid_rows` with `maxRows` in the exception's `body`.
- `updateSeason`'s `singleTicketDates` can carry `jobRefused`, why a `season_singles` job could
  not start; the change stands, and sending `singleTickets` true again opens any date still not
  open. An `updateSeason` retried with its first key and `expectedRevision` is not applied twice.
- A series create given up for its key answers `409 create_abandoned` (a `ConflictException`)
  with a message to send it again with a new idempotency key.

- Added the 39 remaining Season organizer operations to `$seatlayer->seasons`, which now
  has 87: performances and packages (`createSeasonPerformances`, `attachSeasonPerformances`,
  `updateSeasonPlan`, `deleteSeasonPlan`, `publishSeason`, and more), package prices,
  checkout tests, occurrence returns and reclaims, `listSeasonHolders`, season order refunds,
  cancellations and resends, hosted renewals, renewal links, contacts and notices, renewal
  quotes, intents and checkouts, the sales,
  seats and seat-count reports, holder and order CSV exports, and bulk refunds and lapsed-offer
  releases with their jobs.
- Added `$seatlayer->holders` (holder reads and updates, `listCustomers`, session sign-out,
  tickets, and ticket transfers), `$seatlayer->orders` (orders across events and seasons, and
  one event's orders with refund, cancel, resend, and CSV export), and `$seatlayer->eventSeries`
  (plan a series from a schedule, add dates, change every upcoming date).
- Added `holders->createHolderReturn`: give back a holder's seat on one date, one per ticket.
- Added event sales settings to `$seatlayer->events`: buyer checkout, payment gateway, sales
  readiness, preflight and transitions, booking fee, and discount codes.
- Replay-backed operations send an `Idempotency-Key` (yours, or a generated one reused on
  retry), as before; every other new mutation is sent once. The CSV exports return the CSV
  text as a string, and the two `204` deletes return nothing.
- Added `seasons->refundSeasonPerformance` (refund every order of a cancelled date as a job,
  with header replay), `seasons->listSeasonBulkJobs`, and `seasons->retrieveSeasonBulkJob`.
- `replaceSeasonPackagePrices` types `priceTypeKey` on each price (`adult`, `child`,
  `concession`, `senior`, `student`).
- `createSeasonAmendment` types the `postpone` and `cancel` kinds, with `refund` and `reason`.
- `updateSeason` types `checkoutMode`, `transferCutoffHours`, and `returnCutoffHours`.
- `createSeasonHolderImport` documents `holderEmail` and `holderName` on each row.
- `events->list` and `events->listAll` take `seriesKey` to list one event series' dates.
- Added `seasons->retrieveSeasonRenewalQuote`: what renewing an offer costs, and whether SeatLayer checkout can take it now.
- Added `seasons->createSeasonRenewalIntent`: record a holder's intent for a renewal taken by phone or at the box office, so your own checkout can commit.
- Added `seasons->createSeasonRenewalCheckout`: a SeatLayer checkout that renews an offer with no hosted page, with header replay.
- Added `holders->createHolderRenewalCheckout`: the same checkout for one of a holder's offers, with header replay.
- Added `holders->declineHolderRenewalOffer`: decline one of a holder's offers, with an optional reason.
- `seasons->declineSeasonRenewalOffer` takes an optional `$reason`, kept on the offer as `declineReason`.
- `updateSeason` takes `audience` (`embed_only` or `public`).
- `openSeasonSales` answers `warnings` (`checkout_test_missing` until a checkout test or rehearsal has passed) and can refuse with `409 plan_not_published` or `409 checkout_mode_not_chosen`.
- A cancelled date refunds per date only: an amendment's `refund` is `none` or `per_date`, and `refundSeasonPerformance` takes `amount` `per_date` (`full` answers `422 date_refund_per_date_only`; refund a whole order with the order refund).
- `addEventSeriesDates` takes `['retryFailed' => true]` to make the failed dates again (`409 series_busy`, `422 nothing_to_retry`).
- `listOrders` takes `$holderRef` (last argument); orders carry `holderRef` and `customerId`, and `buyer.email` can be null (a box office sale with no email).
- Season holds, give-backs and date cancels can refuse with `performance_cancelled`, `refund_not_started` (503), `missing_manage_capability` (403) or `invalid_refund`; a holder's status can be `reserved`; hosted renewal readiness carries `missingPrices`.
- `eventSeries->createEventSeries` takes `['fromEventKey' => …, 'schedule' => …]`: an event you already set up becomes the first date under its own key, and every other date is a copy of it. It refuses with `404 event_not_found`, or `422 event_has_no_date`, `event_in_season`, `event_in_performance_group`, `event_in_series` or `invalid_request`.
- Every date of an event series carries the series' plain name (`Hamlet`, not `Hamlet · 3 Nov`); tell dates apart by `startsAt`. `updateEventSeries` renames each date that carries the series name, and a series name cannot hold `{n}`, `{date}` or `{time}`.
- Added `seasons->releaseSeasonLapsedOffers`: release the seats of every lapsed renewal offer as a job (`202` with `job`), with header replay. An offer extended before its turn is skipped and keeps its seat.
- `retrieveSeasonHostedRenewals` and `listSeasonRenewalOffers` take `$cursor` and `$limit` (last arguments) and answer `nextCursor`, null on the last page: up to 500 offers a page for hosted renewals (the default), 100 for the offer list. A bad cursor or limit answers `400 invalid_cursor` or `invalid_limit`.
- `createSeasonRenewalOffers` answers `201` with `offers` for 100 contracts or fewer, and `202` with `job` and `batchId` above that: a `renewal_run` job makes the offers. Follow it with `retrieveSeasonBulkJob`, then page the offers with `listSeasonRenewalOffers`.
- `createSeasonHolderImportFromSeason` answers `202` with a `holder_import` `job` when a commit brings across more than 100 holders; the completed job's `summary` has the same counts. Both creates can refuse with `409 job_mismatch` or `503 season_not_configured`, and the bring-across with `503 job_busy`.
- `createSeasonRenewalNotices` takes up to 20,000 offer ids; above that it answers `422 too_many_offer_ids`.
- `createSeasonRenewalNotices` takes `$batchId` (last argument) instead of `$offerIds`: email every open offer one `createSeasonRenewalOffers` batch made, such as the batch a `renewal_run` job made.
- Single tickets on a season: `createSeason` and `updateSeason` take `singleTickets` in their params (default `false`, Season only; anything else answers `422 invalid_single_tickets`). Every season read carries `singleTickets`, and a season on sale may carry `singleTicketsNotOpen`. `updateSeason`, `openSeasonSales` and `resumeSeasonSales` answer `singleTicketDates` (`direction`, `opened`, `closed`, `notOpened`, `jobId`) when they open or stop the dates' own sales; a `season_singles` job does it for more than 12 upcoming dates.

## 0.8.0 (2026-09-10)

- Added Event hosting regions: `$region` on event create, `$defaultRegion` on workspace create and update, and the `EventHostingRegion` constants. Events created without a region run in Western Europe.

## 0.7.0 — 2026-08-30

- Added coverage for all 48 Fixed Renewable Season server
  operations under `$seatlayer->seasons`, with exact path encoding and
  operation-specific retry/idempotency behavior.
- Season allocations are identity-only and the API response declares host
  pricing authority. Buyer rehearsal validation sends no evidence body because
  SeatLayer discovers the retained hold, booking, cancellation, and delivered
  webhook chain automatically.

## 0.6.1

- Documentation only. Refreshes the README, adds frequently asked
  questions, and aligns package metadata. No API or behaviour changes.

## 0.6.0 — 2026-08-23

- Added exact immutable Event configuration binding reads and compare-and-set
  attach/detach through `Events::retrieveConfigurationBinding()` and
  `Events::updateConfigurationBinding()`. Updates remain deliberately
  single-attempt.

## 0.5.0 — 2026-08-21

- Added `performanceGroups`, the trusted server resource for fixed two-to-eight
  performance runs. It creates and activates groups, mints one-time browser
  access, retrieves authoritative group holds, and confirms bookings with
  stable action and order references. Browser-only group routes remain outside
  this secret-key SDK.

- Added `templates->instantiateTemplate()` and the ticket-release lifecycle on
  `events` (`listTicketReleases`, `updateTicketReleases`, and
  `closeTicketRelease`). Template instantiation sends `{}` when no overrides
  are supplied, URI-escapes identifiers, and uses exact-response replay;
  ticket-release writes remain single-attempt.
- **Security/reliability:** Mutations now default to a single attempt. Automatic header-replay
  retries are limited to chart create/copy, template instantiation, event create, and workspace create, preventing
  transient failures from duplicating holds or best-available results and from issuing extra
  show-once credentials.

## 0.2.0 — 2026-08-12

- Added channel allocation management and origin-bound buyer access sessions.
- Added channel-aware hold and booking controls, including explicit privileged override reasons.
- Added paginated booking lifecycle reads and encoded booking retrieval.
- Booking and cancellation calls now reject missing or blank stable booking references.
- Expanded the README with private-sale guidance and direct links across the SeatLayer SDK family.

## 0.1.0 — unreleased

First release of the SeatLayer PHP server SDK.

- `SeatLayer` client with secret-key auth, per-attempt timeouts, and a typed escape hatch.
- Resources: `charts`, `events`, `inventory`, `sessions`, `webhooks`, `workspaces`.
- Automatic `Idempotency-Key` on every mutation, reused across retries so a retried
  booking cannot become two bookings.
- Retries on 429/408/5xx with exponential backoff and full jitter; honours `Retry-After`.
  4xx is never retried.
- Typed exceptions: `AuthException` (with `isModeMismatch()`), `ConflictException`
  (with `conflicts()` and `isSoldOut()`), `RateLimitException`, `ValidationException`,
  `NotFoundException`, `ConnectionException`.
- `Webhook::verify()` — raw-body HMAC-SHA256 verification via `hash_equals`.
- `createManageSession` requires explicit capabilities; the API's default grants
  `event:cancel`, which reverses paid bookings.
- Constructor rejects a `pk_` key by name rather than failing as a 401 later.
- `listAll()` helpers page transparently as Generators.
- No runtime dependencies beyond ext-curl, ext-json and ext-hash.

### Naming note

The error slug is exposed as `$e->errorCode`, not `$e->code`, because PHP's base
`Exception` already owns `$code` as an int and a property cannot be redeclared
readonly. Other SeatLayer SDKs expose the same value as `code`.
