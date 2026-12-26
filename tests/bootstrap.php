<?php

declare(strict_types=1);

namespace SeatLayer\Tests {
    /** How long each wait of the SDK would have been, in seconds. */
    final class Waits
    {
        /** @var list<float> */
        public static array $seconds = [];
    }
}

namespace SeatLayer {
    use SeatLayer\Tests\Waits;

    /** Takes the place of PHP's own inside the SDK, so tests record a wait instead of sitting it out. */
    function usleep(int $microseconds): void
    {
        Waits::$seconds[] = $microseconds / 1_000_000;
    }
}

namespace {
    require __DIR__ . '/../vendor/autoload.php';
}
