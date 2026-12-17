<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * "One at a time" around a RealtimeKit call that makes something (a meeting, somebody's participant, a host's id) -
 * without ever keeping a PHP worker waiting for long: who does not get the lock within its few tries is refused as busy
 * (`video_unreachable` 503) and asks again, instead of queueing behind a slow API.
 */
final readonly class LiveVideoLocks
{
    // Longer than the calls it is held for (RealtimeKitApi::MAX_DURATION_SECONDS each)
    public const float TTL_SECONDS = 20.0;
    // The second device of one person waits for the first: at most a second
    public const int SHORT_WAIT_TRIES = 10;
    private const int TRY_EVERY_MS = 100;

    public function __construct(
        private LockFactory $lockFactory,
    ) {
    }

    /**
     * @param int $tries 1 = never waits
     *
     * @throws RealtimeKitRequestFailed somebody else holds it
     */
    public function take(string $operation, string $name, int $tries = 1): LockInterface
    {
        $lock = $this->lockFactory->createLock('live-video-' . $name, self::TTL_SECONDS);

        for ($try = 1; $lock->acquire() === false; $try++) {
            if ($try >= $tries) {
                throw RealtimeKitRequestFailed::busy($operation);
            }

            usleep(self::TRY_EVERY_MS * 1000);
        }

        return $lock;
    }
}
