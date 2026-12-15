<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * How long one web request may wait for a FAILING object storage in total - per request, not per operation
 * (docs/features/photo-uploads/README.md §4.3). A form with five photos used to wait 6.5 seconds for each of them.
 *
 * Only lost time counts: operations that failed, or took a whole idle timeout to succeed. A healthy object costs nothing,
 * however many of them a request reads. Failures stick to single objects, so one of them never shuts out the others:
 *
 * 1. until FULL_SECONDS are lost - what one stuck object costs, two idle timeouts - everything is asked as always;
 * 2. then each operation gets one attempt with SHORT_IDLE_SECONDS. A healthy object is served: reads take 100 ms, p95
 *    260 ms, p99 1.1 s (production, 2026-12-02 to 12-15);
 * 3. when TOTAL_SECONDS are lost - four or five different objects failed, that is an outage - the storage is not asked
 *    any more: writes and deletes go straight to the spool, reads fail at once. One operation can not get there
 *    alone, it ends after ObjectStorageHttpClientFactory::MAX_DURATION_SECONDS. 12 seconds also stay below the 20 after
 *    which the form tells the player that saving takes long.
 *
 * Only while somebody waits for an answer, a main request being handled: consumers, crons, the spool's drain and whatever
 * runs after the response have no limit. The state belongs to one request - hence ResetInterface (FrankenPHP worker mode).
 */
final class ObjectStoragePatience implements ResetInterface
{
    public const float FULL_SECONDS = 6.0;

    public const float SHORT_IDLE_SECONDS = 1.5;

    public const float TOTAL_SECONDS = 12.0;

    // Less than this is no time to answer in
    private const float LEAST_SECONDS = 0.2;

    private float $lost = 0.0;

    private null|float $startedAt = null;

    public function __construct(
        private readonly RequestStack $requestStack,
        // A monotonic one (config/services.php): it measures durations, never tells the time
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * An operation inside another one (a copy made by reading and writing) is part of it.
     *
     * @template T
     * @param \Closure(\Closure(): void): T $operation gets a callback to call when the storage failed, whatever the
     *        operation answers then (a write that was spooled)
     * @return T
     */
    public function measure(\Closure $operation): mixed
    {
        $failed = false;
        $storageFailed = static function () use (&$failed): void {
            $failed = true;
        };

        if ($this->startedAt !== null || $this->isSomebodyWaiting() === false) {
            return $operation($storageFailed);
        }

        $this->startedAt = $this->now();

        try {
            return $operation($storageFailed);
        } finally {
            $took = $this->now() - $this->startedAt;
            $this->startedAt = null;

            if ($failed || $took >= ObjectStorageHttpClientFactory::IDLE_TIMEOUT_SECONDS) {
                $this->lost += $took;
            }
        }
    }

    /**
     * The limits of the next request to the storage - options of the retrying HTTP client; none = its own.
     *
     * @return array{timeout?: float, max_duration?: float, max_retries?: int}
     * @throws ObjectStorageNotAsked
     */
    public function limits(): array
    {
        if ($this->isSomebodyWaiting() === false) {
            return [];
        }

        // What the running operation has taken so far counts too: it is asking again because something failed
        $lost = $this->lost + ($this->startedAt !== null ? $this->now() - $this->startedAt : 0.0);
        $left = self::TOTAL_SECONDS - $lost;

        if ($left < self::LEAST_SECONDS) {
            throw new ObjectStorageNotAsked();
        }

        // Of all attempts together: the HTTP client takes the first one's time off the retry's
        $limits = ['max_duration' => min($left, ObjectStorageHttpClientFactory::MAX_DURATION_SECONDS)];

        if ($lost >= self::FULL_SECONDS) {
            $limits['timeout'] = min($left, self::SHORT_IDLE_SECONDS);
            $limits['max_retries'] = 0;
        }

        return $limits;
    }

    public function reset(): void
    {
        $this->lost = 0.0;
        $this->startedAt = null;
    }

    private function isSomebodyWaiting(): bool
    {
        return $this->requestStack->getMainRequest() !== null;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
