<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\RedisOnlinePresence;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StudioInviteStatus;

/**
 * Whether the guests of a studio are still there (docs/features/online-competitions/venue.md §2.6 "A guest who is
 * gone"), by the heartbeats of their link - RealtimeKit tells us nothing when somebody disappears:
 *
 * - **Gone** = for longer than OnlinePresence::GONE_AFTER_MS none of the link's devices beat - now, or at any time since
 *   they joined: somebody who was gone that long and came back is no guest any more, whoever looked meanwhile. Anything
 *   shorter (a reload, a tunnel, a phone locked for a moment) changes nothing.
 * - The person, never one device or one round: a second device is enough, and a page that moved on to the next round is
 *   still a page.
 * - What presence does not know is no reason to end anybody: redis-state down, or restarted (a joined guest without any
 *   beat) - until a beat of theirs would be forgotten anyway.
 */
final readonly class StudioGuestPresence
{
    private const int FORGOTTEN_AFTER_MS = RedisOnlinePresence::TTL_SECONDS * 1000;

    public function __construct(
        private OnlinePresence $onlinePresence,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * When a guest on air was there last, if they are gone - null: still there, not known, or not on air at all
     */
    public function lostAtMs(StudioInvite $invite): null|int
    {
        if ($invite->status !== StudioInviteStatus::Joined || $invite->answeredAt === null) {
            return null;
        }

        $participantId = $invite->participant->id->toString();

        return $this->lostOf($invite->round->competition->id->toString(), [
            $participantId => RoundClock::milliseconds($invite->answeredAt),
        ])[$participantId] ?? null;
    }

    /**
     * One presence read, and none at all while everybody joined a moment ago
     *
     * @param array<string, int> $joinedAtMs lower-case participant id => when they joined the studio
     * @return array<string, int> only who is gone => when they were there last
     */
    public function lostOf(string $competitionId, array $joinedAtMs): array
    {
        $nowMs = RoundClock::milliseconds($this->clock->now());
        $joinedAtMs = array_filter($joinedAtMs, static fn (int $joinedMs): bool => $nowMs - $joinedMs > OnlinePresence::GONE_AFTER_MS);

        if ($joinedAtMs === []) {
            return [];
        }

        try {
            $seen = $this->onlinePresence->lastSeenOfPeople($competitionId, array_keys($joinedAtMs));
        } catch (\Throwable $e) {
            $this->logger->info('Whether the studio\'s guests are still there could not be read', ['exception' => $e]);

            return [];
        }

        $lost = [];

        foreach ($joinedAtMs as $participantId => $joinedMs) {
            $person = $seen[$participantId] ?? null;

            if ($person === null) {
                if ($nowMs - $joinedMs > self::FORGOTTEN_AFTER_MS) {
                    $lost[$participantId] = $joinedMs;
                }

                continue;
            }

            foreach ([$person['gap'], [$person['lastMs'], $nowMs]] as $silence) {
                if ($silence !== null && $silence[1] - max($silence[0], $joinedMs) > OnlinePresence::GONE_AFTER_MS) {
                    $lost[$participantId] = max($silence[0], $joinedMs);

                    break;
                }
            }
        }

        return $lost;
    }
}
