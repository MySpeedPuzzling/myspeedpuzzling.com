<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

/**
 * Who went on from a round that is over to the next one, and who still stays there (docs/features/online-competitions/
 * README.md §5.4, OnlineAccess::roundToStayOn()):
 * - a person's tap on "Get ready for …" (record()): from then on their link opens the next round, after a reload and in every
 *   browser;
 * - everybody at once, one moment per round they went on to (recordForEverybody()): the host's "Bring everyone to this round"
 *   (EveryoneToNextRound), a countdown of it, a start moved later once it was time to get ready;
 * - whose open page stays with a round before this one, as their heartbeat says (stays(), staying()) - for the hosts.
 * A moment is believed only for rounds that ended before it - so it never speaks of a later round nor of a round run again
 * after a Reset.
 *
 * Choices about pages, not facts of the event: they live in redis-state. Lost (or not readable), the page is the result with
 * its button again until it is time to get ready - no start is missed.
 */
interface NextRoundTaps
{
    // "End now" stores the end rounded up to the next whole second (CompetitionRound::endStopwatch()), so a tap right after
    // it may come before the stored end - and only a moment that is not older than the end counts
    public const int END_ROUNDED_UP_MS = 1000;

    /**
     * @throws \Throwable when it is not stored
     */
    public function record(string $participantId, string $nextRoundId, int $atMs): void;

    /**
     * Never takes an earlier moment over a later one
     *
     * @param bool $onlyIfKnown only moves a moment that is there
     *
     * @throws \Throwable when it is not stored
     */
    public function recordForEverybody(string $nextRoundId, int $atMs, bool $onlyIfKnown = false): void;

    /**
     * The later of the person's own moment and everybody's of that round. Never throws.
     *
     * @return null|int epoch ms, the server's clock
     */
    public function lastOf(string $participantId, string $nextRoundId): null|int;

    /**
     * Everybody's moment alone: the hosts did something for that round (recordForEverybody()) - a page that waits because
     * somebody is in the middle of something goes there without waiting. Never throws.
     *
     * @return null|int epoch ms, the server's clock
     */
    public function calledAt(string $nextRoundId): null|int;

    /**
     * The person's open page stays with $roundId while $nextRoundId is next for them (every heartbeat of such a page)
     */
    public function stays(string $participantId, string $nextRoundId, string $roundId, int $nowMs): void;

    /**
     * Whose open page stays with an earlier round while this one is next for them: heard of within
     * OnlinePresence::GONE_AFTER_MS, and not called on since
     *
     * @return array<string, array{roundId: string, seenMs: int}> by participant id
     */
    public function staying(string $nextRoundId, int $nowMs): array;
}
