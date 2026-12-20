<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetRoundsWithOnlineTiming;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Tells the open participant pages of an online round that its live board moved (docs/features/online-competitions/
 * venue-parts.md §0 "Live updates", §2): a Done, an undo or "Keep puzzling", the pieces at time-up, a result confirmed by
 * itself or by a host, typed at the results desk or in the participants sheet, withdrawn, an entry taken out, publish
 * and unpublish.
 *
 * - The board's cached answer goes first (OnlineBoard::forget()) - a page reading in the next second gets the new one;
 * - then a public Mercure update on the round's stopwatch topic `{type: "online.board", roundId}` - no data (the topic
 *   is public), every phone of the event follows it already. A page waits a random 0-2 s and reads `board` at most once
 *   per 3 s (assets/online/board_panel.js); a message with a `type` is never a stopwatch state - the other pages of the
 *   topic let it pass (round_state.js pushAction()).
 *
 * Nothing for a round without online timing. Called after the commit - by OfficialResultsLiveUpdates (every write of
 * official results, publishing), by ApiEventsController (a phone's finish events) and after a change of the event's
 * participants (eventChanged(), SignalOnlinePeopleChangedHandler). A Mercure failure never fails the write: it is logged (warning) and the pages catch up on
 * their next read (every 20 s without a live stream).
 */
final readonly class OnlineBoardSignal
{
    public const string MESSAGE_TYPE = 'online.board';

    public function __construct(
        private HubInterface $hub,
        private OnlineBoard $onlineBoard,
        private GetRoundsWithOnlineTiming $getRoundsWithOnlineTiming,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A round whose online timing is known - no statement
     */
    public function changed(string $roundId): void
    {
        try {
            $roundId = strtolower($roundId);
            $this->onlineBoard->forget($roundId);

            $this->hub->publish(new Update(
                OfficialResultsSubscription::stopwatchTopic($roundId),
                json_encode([
                    'type' => self::MESSAGE_TYPE,
                    'roundId' => $roundId,
                ], JSON_THROW_ON_ERROR),
                private: false,
            ));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not signal an online round\'s live board', [
                'round_id' => $roundId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * A round that may have no online timing (official results of any round) - one statement
     */
    public function changedIfOnline(string $roundId): void
    {
        try {
            $online = $this->getRoundsWithOnlineTiming->amongRounds([$roundId]);
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not read whether a round has online timing for its live board', [
                'round_id' => $roundId,
                'exception' => $exception,
            ]);

            return;
        }

        foreach ($online as $onlineRoundId) {
            $this->changed($onlineRoundId);
        }
    }

    /**
     * Every online round of an event - the participants sheet saves an event at once (one statement)
     */
    public function eventChanged(string $competitionId): void
    {
        try {
            $online = $this->getRoundsWithOnlineTiming->ofCompetition($competitionId);
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not read the online rounds of an event for their live boards', [
                'competition_id' => $competitionId,
                'exception' => $exception,
            ]);

            return;
        }

        foreach ($online as $roundId) {
            $this->changed($roundId);
        }
    }
}
