<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\PublishRoundResults;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineRoundPublishedByItself;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A venue round publishes its official results by itself (docs/features/online-competitions/venue-parts.md §2
 * "Publishing", Jan 2026-12-17) - through the host's own message, PublishRoundResults, under the participants lock. The
 * rule, read again at every ask:
 *
 * - only a round whose switch is on and which records its results automatically (OnlineRound::publishesItselfNow() -
 *   never in review mode), whose results were never published: a round the host published is done, one the host
 *   unpublished is never published by itself again (CompetitionRound::$resultsFirstPublishedAt);
 * - only once its clock ended, at the end this chain was planned for (a new start, End or Reset has its own chain);
 * - **nothing waits for a host** - no finish or reported pieces without an official result (OnlineBoard: just now,
 *   waiting, unfinished) - and either every entry has its official result or the time-up questions had their
 *   TIME_UP_QUESTIONS_MS: published;
 * - else asked again every ASK_EVERY_MS; at GIVE_UP_MS after the end it is published all the same - a result still
 *   waiting then shows "Waiting for the organiser" without a time on the page and appears on the public results once a
 *   host confirms it (a confirmed result of a published round is public at once).
 *
 * @see \SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet the first ask, at the round's end
 */
#[AsMessageHandler]
readonly final class PublishOnlineRoundWhenDoneHandler
{
    public const int FIRST_ASK_AFTER_END_MS = 45_000;
    public const int TIME_UP_QUESTIONS_MS = 5 * 60_000;
    public const int ASK_EVERY_MS = 2 * 60_000;
    public const int GIVE_UP_MS = 30 * 60_000;

    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineBoard $onlineBoard,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PublishOnlineRoundWhenDone $message): null|OnlineRoundPublishedByItself
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            return null;
        }

        $round = $onlineRound->round;

        if ($onlineRound->publishesItselfNow() === false || $round->resultsFirstPublishedAt !== null) {
            return null;
        }

        $now = $this->clock->now();
        $clock = RoundClock::fromRound($round, $now);

        if ($clock->hasEnded() === false || $clock->endsAtMs !== $message->endsAtMs) {
            return null;
        }

        $sinceEndMs = RoundClock::milliseconds($now) - $message->endsAtMs;

        if (self::mayPublish($this->onlineBoard->fresh($round->id->toString()), $sinceEndMs) === false) {
            $this->messageBus->dispatch($message, [new DelayStamp(self::nextAskInMs($sinceEndMs)), new DispatchAfterCurrentBusStamp()]);

            return null;
        }

        // Read before the publish lets them out (world-series-rules.md §7), as PublishRoundResultsController does
        $picturesCameOut = $round->keepsPicturesUnboxed();
        $this->messageBus->dispatch(new PublishRoundResults($round->competition->id->toString(), $round->id->toString()));

        return new OnlineRoundPublishedByItself($round->id->toString(), $picturesCameOut);
    }

    /**
     * The rule above, from the board as the database has it now
     *
     * @param null|array{counts: array{total: int, finished: int, unfinished: int, puzzling: int}, rows: list<array{state: string}>} $board
     */
    public static function mayPublish(null|array $board, int $sinceEndMs): bool
    {
        if ($sinceEndMs >= self::GIVE_UP_MS) {
            return true;
        }

        if ($board === null) {
            return false;
        }

        $official = 0;

        foreach ($board['rows'] as $row) {
            if ($row['state'] !== OnlineBoard::OFFICIAL) {
                // A finish or the pieces without an official result: it waits for a host, or for its automatic confirmation
                return false;
            }

            $official++;
        }

        $counts = $board['counts'];
        $didNotStart = $counts['total'] - $counts['finished'] - $counts['unfinished'] - $counts['puzzling'];

        return $official + $didNotStart >= $counts['total'] || $sinceEndMs >= self::TIME_UP_QUESTIONS_MS;
    }

    /**
     * Every ASK_EVERY_MS - and at the moments the rule changes (the time-up questions' end, the last chance)
     */
    public static function nextAskInMs(int $sinceEndMs): int
    {
        $next = $sinceEndMs + self::ASK_EVERY_MS;

        foreach ([self::TIME_UP_QUESTIONS_MS, self::GIVE_UP_MS] as $moment) {
            if ($sinceEndMs < $moment && $moment < $next) {
                $next = $moment;
            }
        }

        return max(1000, $next - $sinceEndMs);
    }
}
