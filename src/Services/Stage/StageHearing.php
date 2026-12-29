<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLiveState;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * How many pages of a round play nobody yet: the browser, or "Hear the hosts", waits for a tap (the heartbeat's `hosts`,
 * docs/features/online-competitions/venue-parts.md §2 "As built: hearing the hosts"). Told to the hosts as "6 may not hear
 * you". Only pages here now; whoever turned the sound off chose it and is not counted. Telemetry: unknown = nobody
 */
final readonly class StageHearing
{
    public function __construct(
        private OnlinePresence $presence,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function waiting(string $roundId): int
    {
        try {
            $beats = $this->presence->forRound($roundId);
        } catch (\Throwable $exception) {
            $this->logger->info('Who may not hear the hosts could not be read', ['exception' => $exception]);

            return 0;
        }

        $sinceMs = RoundClock::milliseconds($this->clock->now()) - OnlineLiveState::PHONE_FRESH_MS;

        return count(array_filter(
            $beats,
            static fn (array $beat): bool => ($beat['hosts'] ?? null) === 'waiting' && is_int($beat['lastSeenMs'] ?? null) && $beat['lastSeenMs'] >= $sinceMs,
        ));
    }
}
