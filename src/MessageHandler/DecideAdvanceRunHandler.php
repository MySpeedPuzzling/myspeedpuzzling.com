<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\DecideAdvanceRun;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunEvidence;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DecideAdvanceRunHandler
{
    public function __construct(
        private OnlineAdvanceRunRepository $runRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private PlayerRepository $playerRepository,
        private AdvanceRunEvidence $advanceRunEvidence,
        private OnlineRoundEndSafetyNet $onlineRoundEndSafetyNet,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineAdvanceRunNotFound
     * @throws OnlineAdvanceRefused
     */
    public function __invoke(DecideAdvanceRun $message): OnlineAdvanceRun
    {
        $run = $this->runRepository->getToChange($message->roundId, $message->runId);
        $round = $run->onlineEntry->entry->round;

        if ($round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new OnlineAdvanceRunNotFound();
        }

        if ($run->status !== $message->seenStatus) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::CHANGED_MEANWHILE);
        }

        if ($run->mayBeDecided() === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_DECIDABLE);
        }

        $host = $this->playerRepository->get($message->actingPlayerId);
        $now = $this->clock->now();

        if ($message->accept === false) {
            $reason = trim($message->reason ?? '');

            if ($reason === '') {
                throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_REASON);
            }

            $run->refuse(mb_substr($reason, 0, OnlineAdvanceRun::REASON_MAX_LENGTH), $host, $now);

            return $run;
        }

        if ($run->isConsentWithdrawn()) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::RECORDING_WITHDRAWN);
        }

        // What the host's page did not say (a picture that failed its check meanwhile) is looked at first
        if (array_diff($this->advanceRunEvidence->of($run)['looks'], $message->looks) !== []) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NEEDS_A_LOOK);
        }

        // Another try was begun after this one: only the last recording counts. One only given is closed by accepting
        if ($this->runRepository->latestOf($run->onlineEntry->id->toString()) !== $run) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_DECIDABLE);
        }

        [$seconds, $piecesPlaced] = $this->result($run, $message);
        $run->accept($seconds, $piecesPlaced, [$seconds, $piecesPlaced] !== self::sentResult($run), $host, $now);

        // Accepted after the round's end it becomes official a moment later - and while the round runs, at its end
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound !== null) {
            $this->onlineRoundEndSafetyNet->planAdvanceRelease($onlineRound, $now);
        }

        return $run;
    }

    /**
     * @return array{null|int, null|int} seconds or pieces placed
     *
     * @throws OnlineAdvanceRefused
     */
    private function result(OnlineAdvanceRun $run, DecideAdvanceRun $message): array
    {
        if ($message->seconds !== null && $message->piecesPlaced !== null) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::INVALID_RESULT);
        }

        $round = $run->onlineEntry->entry->round;
        $seconds = $message->seconds;
        $pieces = $message->piecesPlaced;

        if ($seconds === null && $pieces === null) {
            [$seconds, $pieces] = self::sentResult($run);

            // "150 left" of a puzzle nobody has added yet
            if ($seconds === null && $pieces === null && $run->reportedPieces !== null) {
                throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_PUZZLE);
            }
        }

        $mostSeconds = min(RoundEntryResult::MAX_SECONDS, ($round->minutesLimit ?? OnlineAdvanceRun::NO_LIMIT_MINUTES) * 60);
        $total = $round->singlePuzzlePiecesCount();

        if (
            ($seconds === null && $pieces === null)
            || ($seconds !== null && ($seconds < 1 || $seconds > $mostSeconds))
            || ($pieces !== null && ($pieces < 0 || ($total !== null && $pieces >= $total)))
        ) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::INVALID_RESULT);
        }

        return [$seconds, $pieces];
    }

    /**
     * The person's own result - kept apart from a corrected one when it is decided (the round's pieces may change later)
     *
     * @return array{null|int, null|int} seconds or pieces placed
     */
    private static function sentResult(OnlineAdvanceRun $run): array
    {
        $seconds = $run->sentSeconds();

        return [$seconds, $seconds !== null || $run->reportedPieces === null
            ? null
            : OnlineReviewAssessment::piecesPlaced($run->reportedMeasure?->value, $run->reportedPieces, $run->onlineEntry->entry->round->singlePuzzlePiecesCount())];
    }
}
