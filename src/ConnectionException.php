<?php

declare(strict_types=1);

namespace SeatLayer;

/** The request never got an answer: DNS, TLS, socket, or timeout. The code is curl's error number. */
class ConnectionException extends \RuntimeException
{
    /**
     * The `Idempotency-Key` the call was sent with, when the API replays it. The
     * change may have been made. Send the same call with this key to find out: it
     * never happens twice.
     */
    public ?string $idempotencyKey = null;
}
