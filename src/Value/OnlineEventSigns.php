<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;

/**
 * The signs of life of an event (docs/features/online-competitions/venue.md §2.6): when heartbeats reached us at all. A
 * person's silence is theirs only while we heard others - when nothing was stored from anybody (redis-state or the server
 * stuck, a deploy gone wrong), the silence is ours and counts for nobody:
 *
 * - **An outage** = no sign from anybody for longer than OUTAGE_AFTER_MS, two missed rounds of heartbeats. Noted by the sign
 *   that ends it. Who was silent when it began, or goes silent before the 62 s are over, starts anew at its end: people's
 *   beats come back one after the other.
 * - **The end of a silence** is judged at a sign (`aliveMs`), never at "now": what nobody was heard after proves nothing.
 * - **The hosts' console reads** are a sign only while at most one person is beating: that one person's silence would look
 *   like an outage for ever. With two or more their beats alone count - a console that is answered does not prove that
 *   heartbeats are. Once nobody beat for GONE_AFTER_MS it counts again (two guests gone within a minute, nobody else
 *   there): that silence is then an outage, so everybody has GONE_AFTER_MS more to come back.
 * - `sinceMs`: the first sign of this record - before it nothing is known of anybody (redis-state was emptied).
 *
 * RedisOnlinePresence writes the same rules in Lua (one atomic call per beat); both are held by PersonSilenceScenarios.
 */
final readonly class OnlineEventSigns
{
    public const int OUTAGE_AFTER_MS = 32_000;
    // More than that: the two oldest become one, over what was between them too - it can only keep somebody longer
    public const int MAX_OUTAGES = 10;

    public function __construct(
        public null|int $sinceMs = null,
        public null|int $aliveMs = null,
        public null|string $lastBeatBy = null,
        public null|int $lastBeatMs = null,
        // The last beat of anybody else than $lastBeatBy
        public null|int $othersBeatMs = null,
        /** @var list<array{int, int}> oldest first: [the last sign before, the first after] */
        public array $outages = [],
    ) {
    }

    public function beat(string $participantId, int $nowMs): self
    {
        $signs = $this->sign($nowMs);

        return new self(
            $signs->sinceMs,
            $signs->aliveMs,
            $participantId,
            $nowMs,
            $this->lastBeatBy === $participantId ? $this->othersBeatMs : $this->lastBeatMs,
            $signs->outages,
        );
    }

    public function hostsLooked(int $nowMs): self
    {
        $twoAreBeating = $this->lastBeatMs !== null && $this->othersBeatMs !== null
            && $this->lastBeatMs - $this->othersBeatMs <= OnlinePresence::GONE_AFTER_MS
            && $nowMs - $this->lastBeatMs <= OnlinePresence::GONE_AFTER_MS;

        return $twoAreBeating ? $this : $this->sign($nowMs);
    }

    /**
     * Whether a silence from then to then is the person's being gone: longer than GONE_AFTER_MS while we heard others
     */
    public function isGone(int $fromMs, int $toMs): bool
    {
        $fromMs = max($fromMs, $this->sinceMs ?? $fromMs);
        $goneAfterMs = $fromMs + OnlinePresence::GONE_AFTER_MS;

        foreach ($this->outages as [$begin, $end]) {
            if ($end > $fromMs && $begin < $goneAfterMs) {
                $goneAfterMs = $end + OnlinePresence::GONE_AFTER_MS;
            }
        }

        return $toMs > $goneAfterMs;
    }

    private function sign(int $nowMs): self
    {
        $outages = $this->outages;

        if ($this->aliveMs !== null && $nowMs - $this->aliveMs > self::OUTAGE_AFTER_MS) {
            $outages[] = [$this->aliveMs, $nowMs];

            if (count($outages) > self::MAX_OUTAGES) {
                $outages[1] = [$outages[0][0], $outages[1][1]];
                array_shift($outages);
            }
        }

        return new self($this->sinceMs ?? $nowMs, max($this->aliveMs ?? $nowMs, $nowMs), $this->lastBeatBy, $this->lastBeatMs, $this->othersBeatMs, $outages);
    }
}
