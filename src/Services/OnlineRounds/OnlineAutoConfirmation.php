<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Doctrine\DBAL\Exception as DbalException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\OnlineResultRefused;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Results\OnlineReviewEntry;
use SpeedPuzzling\Web\Results\OnlineReviewFlag;
use SpeedPuzzling\Web\Results\OnlineReviewSuggestion;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The automatic confirmation of an online round (docs/features/online-competitions/join-link.md D4, §3.2) - called by
 * AutoConfirmOnlineFinishHandler (one participant) and AutoConfirmOnlineRoundHandler (the safety net, everybody) under
 * the event's participants lock, inside their transaction. Everything is read again here, nothing trusts the moment the
 * message was queued:
 *
 * - the round still confirms automatically (an organiser may have switched it to the review meanwhile; a result its puzzler
 *   took back is withdrawn all the same);
 * - the round entry holds no result at all - an organiser's result always wins, whatever it is (did not start too) -
 *   and the online entry is not confirmed (idempotent: a second delivery finds the first one's confirmation);
 * - the round's results are not published since a person removed a result from this entry (isRemovedFromPublished());
 * - what is confirmed is what the review would suggest (OnlineReviewAssessment - the round's gap marks and detection
 *   included): the last Finished tap that counts - not undone, inside the round - once its undo window is over
 *   (UNDO_WINDOW_MS after the tap, compete_flow.js UNDO_WINDOW_MS: a tap that may still be taken back is never
 *   confirmed) and unless it says it happened later than it arrived (a wrong clock), source `button`, the tapped moment; else the pieces reported at time-up (pieces placed - pieces left
 *   convert through the round puzzle's piece count; unknown = left for the review). A detected raise of hands (camera
 *   rounds with detection `on`) is never confirmed by itself: a person looks at its photo.
 * - Two devices (venue.md §4): the finish is OnlineFinishRule's as the page reads it - taps of different devices within
 *   the undo window are one finish at its earliest moment, confirmed only once the undo window of its last tap passed;
 *   an undo or "Keep puzzling" on any device takes back all of its taps. Only for devices paired with a code; a device
 *   alone is exactly as before: the tap the review suggests, unless the participant continued from it.
 * - "Not complete? Keep puzzling" (`finish.button.continued` naming a tap - the participant's own word that the tap was
 *   not a complete puzzle; the page offers Finished again only after it): such a tap is never confirmed. Came it after the
 *   automatic confirmation of that tap - or an undo that arrived late -, the recorded result is **withdrawn**
 *   (OnlineReviewAssessment::automaticResultTakenBack(), the one rule): the official result is cleared and the online
 *   entry is pending again, so the review, the control room, the puzzler's page and the public results all show an entry
 *   without a decision while they puzzle on, and a next finish that has to wait for a host waits like any first one. A
 *   next finish (or the pieces at time-up) that may be recorded by itself takes its place in one step. Queued at once by
 *   RecordOnlineEntryEventsHandler, also when the round was switched to the review meanwhile. Only while the official
 *   result is still exactly what the automatic confirmation wrote (`from` = that result: an organiser's edit meanwhile is
 *   a conflict, left alone) and no person confirmed, typed or added anything.
 * - A Done or the pieces that reached the server more than MAX_LATE_MS (15 s) after the moment they claim are never
 *   confirmed by themselves, in every round that confirms automatically (OnlineLateReport, venue.md §4): a device that was
 *   offline and one that only says so look the same - a host decides. Judged by the tap whose moment counts and by the
 *   server's first receipt of it.
 * - A Done of a camera round without pictures around it - neither its own photo or burst nor a periodic picture at most
 *   90 s older (OnlineFinishPictures, venue.md §4; one device and two) - is never confirmed by itself: the camera died.
 *   A picture that arrives later (a slow connection) queues the confirmation again (VerifyOnlineMediaHandler).
 * - then OnlineResultConfirmation - the reviewer's own code path - without a reviewer: the official result's write goes
 *   through the organiser who turned online timing on (else the event's creator; neither = left for the review, logged)
 *   - they only authorise it, its "entered by" stays empty ("Automatic (online)", OnlineAutomaticResult) - the
 *   online entry is marked `auto_confirmed_at` ("Recorded automatically" in the review). A refusal of one entry (a
 *   result entered in between - impossible under the lock, a moment after the end) leaves it for the review and the
 *   others go on: the write path plans before it writes, so a refusal leaves nothing behind.
 */
readonly final class OnlineAutoConfirmation
{
    public function __construct(
        private OnlineReview $onlineReview,
        private OnlineResultConfirmation $onlineResultConfirmation,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param null|string $participantId one participant - null: everybody entered in the round
     * @return list<string> the RoundEntryRef strings of the round entries whose result was written
     */
    public function confirmSettled(OnlineRound $onlineRound, null|string $participantId = null): array
    {
        $confirms = $onlineRound->confirmsAutomatically();
        $round = $onlineRound->round;

        if ($participantId === null) {
            $entries = array_map(
                static fn (array $assessed): array => ['entry' => $assessed['entry'], 'assessment' => $assessed['assessment']],
                $this->onlineReview->assessed($round, $onlineRound->detectionMode),
            );
        } else {
            $row = $this->onlineReview->assessedRow($round, $participantId, $onlineRound->detectionMode);
            $entries = $row === null ? [] : [$row];
        }

        $actor = null;
        $now = $this->clock->now();
        $nowMs = RoundClock::milliseconds($now);
        $changed = [];

        $startedAtMs = RoundClock::fromRound($round, $now)->startedAtMs;

        foreach ($entries as ['entry' => $entry, 'assessment' => $assessment]) {
            if ($entry->onlineEntryId === null || $startedAtMs === null) {
                continue;
            }

            // A host removed the result before this finish: they decide about this one too
            if ($entry->afterRemoval) {
                continue;
            }

            $takenBack = $this->isTakenBack($entry, $assessment, $startedAtMs);

            // Decided - by itself or by a person: a person's result always wins
            if ($takenBack === false && ($entry->status === OnlineReviewAssessment::STATUS_CONFIRMED || $entry->official->isNone() === false)) {
                continue;
            }

            $ask = $confirms ? $this->settled($entry, $assessment, $onlineRound, $nowMs) : null;

            if ($ask === null && $takenBack === false) {
                continue;
            }

            $actor ??= $onlineRound->enabledBy ?? $round->competition->addedByPlayer;

            if (!$actor instanceof Player) {
                $this->logger->info('An online round confirms automatically, but nobody can be credited with its results - left for the review.', [
                    'roundId' => $round->id->toString(),
                ]);

                return $changed;
            }

            $roundEntry = $this->participantRoundRepository->get($entry->entryId);
            $onlineEntry = $this->onlineEntryRepository->get($entry->onlineEntryId);

            // A host took back what they had typed over this finish and the results were published since (the confirmation
            // was queued before): they are final without it
            if ($takenBack === false && $this->isRemovedFromPublished($roundEntry, $ask[0], $nowMs)) {
                continue;
            }

            try {
                // Their next finish replaces it at once - without one that may be recorded by itself, nothing is official
                $changedRefs = $ask === null
                    ? $this->onlineResultConfirmation->withdraw($onlineRound, $roundEntry, $onlineEntry, $entry->official, $actor)
                    : $this->onlineResultConfirmation->record(
                        onlineRound: $onlineRound,
                        entry: $roundEntry,
                        onlineEntry: $onlineEntry,
                        decision: $this->onlineResultConfirmation->decide($onlineRound, $onlineEntry, $ask[0], $ask[1], $ask[2], $now),
                        // None while nothing was confirmed; the automatic result it replaces otherwise
                        seenResult: $entry->official,
                        actor: $actor,
                        reviewer: null,
                        now: $now,
                    )->changedEntryRefs;
            } catch (OnlineResultRefused $refused) {
                $this->logger->info('An automatic confirmation was refused - left for the review.', [
                    'roundId' => $round->id->toString(),
                    'participantId' => $entry->participantId,
                    'exception' => $refused,
                ]);

                continue;
            } catch (DbalException $databaseFailure) {
                // The transaction is aborted - nothing more can be written in it; Messenger retries the whole message
                throw $databaseFailure;
            } catch (\LogicException | \DomainException $unexpected) {
                // One entry the checks did not foresee must not keep every other finish of the round unconfirmed (the
                // round-end safety net confirms them all in one message) - a person looks at it in the review
                $this->logger->warning('An automatic confirmation failed unexpectedly - left for the review.', [
                    'roundId' => $round->id->toString(),
                    'participantId' => $entry->participantId,
                    'exception' => $unexpected,
                ]);

                continue;
            }

            foreach ($changedRefs as $ref) {
                $changed[] = $ref;
            }
        }

        return array_values(array_unique($changed));
    }

    /**
     * The automatic result stands on a finish its puzzler took back (OnlineReviewAssessment::automaticResultTakenBack()) and
     * nobody touched it since: an organiser who typed a result - the same one too - or recorded pieces missing or the
     * puzzles solved has made it theirs.
     */
    private function isTakenBack(OnlineReviewEntry $entry, OnlineReviewAssessment $assessment, int $startedAtMs): bool
    {
        if (
            $entry->status !== OnlineReviewAssessment::STATUS_CONFIRMED
            || $entry->autoConfirmedAtMs === null
            || $entry->confirmedSource !== OnlineConfirmedSource::Button->value
            || OnlineReviewAssessment::automaticResultTakenBack($entry->official, $entry->confirmedMomentMs, $assessment->finishRule->takenBackMomentsMs ?? [], $startedAtMs) === false
        ) {
            return false;
        }

        // A person's (published too - a "Keep puzzling" from a phone offline till then) is never reopened
        return !OnlineReviewAssessment::decidedByPerson(OnlineResultConfirmation::entryOf($this->participantRoundRepository->get($entry->entryId)), recordedAutomatically: true);
    }

    /**
     * OnlineReviewAssessment::isRemovedFromPublished() - the puzzler's page and the live board say so then
     */
    private function isRemovedFromPublished(CompetitionParticipantRound $roundEntry, null|int $momentMs, int $nowMs): bool
    {
        $round = $roundEntry->round;
        $officialEntry = $round->category === RoundCategory::Solo ? $roundEntry : $roundEntry->team;

        return $officialEntry !== null && OnlineReviewAssessment::isRemovedFromPublished(
            $round->areResultsPublished(),
            $officialEntry->resultEnteredBy !== null,
            $officialEntry->resultEnteredAt,
            // The pieces are reported at the round's end
            $momentMs ?? RoundClock::fromRound($round, $this->clock->now())->endsAtMs ?? $nowMs,
        );
    }

    /**
     * What may be confirmed for an entry nothing is decided for (or whose automatic result was taken back) - null: nothing
     * settled
     *
     * @return null|array{null|int, OnlineConfirmedSource, null|int} the moment, its source, the pieces placed
     */
    private function settled(OnlineReviewEntry $entry, OnlineReviewAssessment $assessment, OnlineRound $onlineRound, int $nowMs): null|array
    {
        assert($entry->onlineEntryId !== null);
        $suggestion = $entry->suggestion;

        // Claims a moment more than 15 s before it got here (venue.md §4): a host looks at the moment, the arrival and the
        // photos - whatever it is, a Done or the pieces
        if ($assessment->late !== null) {
            return null;
        }

        $tapSuggested = $suggestion->kind === OnlineReviewSuggestion::FINISHED
            && $suggestion->source === OnlineReviewSuggestion::SOURCE_BUTTON
            && $suggestion->momentMs !== null;
        $tap = $tapSuggested ? $assessment->automaticTap : null;

        if ($tap !== null) {
            $momentMs = $tap['momentMs'];

            // Until the undo window of its last tap has passed - a tap of the other device may still take it back
            if ($tap['lastMomentMs'] + OnlineAutoConfirmTiming::UNDO_WINDOW_MS > $nowMs) {
                return null;
            }

            // A tap later than its own arrival: the phone's clock was wrong; a tap on a clock never synced (ready-step.md);
            // or nobody filmed a round that is filmed - a person decides
            if (
                array_any($entry->flags, static fn (OnlineReviewFlag $flag): bool => $flag->code === OnlineReviewFlag::CLOCK_AHEAD
                || $flag->code === OnlineReviewFlag::NO_CAMERA
                || ($flag->code === OnlineReviewFlag::CLOCK_UNSURE && $flag->seconds === null))
            ) {
                return null;
            }

            // A camera round whose finish no picture shows (venue.md §4): asked again when one arrives and at the round's end
            if ($assessment->picturesMissing) {
                return null;
            }

            return [$momentMs, OnlineConfirmedSource::Button, null];
        }

        if ($tapSuggested) {
            // The last tap was followed by "Keep puzzling" and the time ran out: the pieces they reported, when known
            $onlineEntry = $this->onlineEntryRepository->get($entry->onlineEntryId);
            $piecesPlaced = $onlineEntry->reportedPieces === null
                ? null
                : OnlineReviewAssessment::piecesPlaced($onlineEntry->reportedMeasure?->value, $onlineEntry->reportedPieces, $onlineRound->round->singlePuzzlePiecesCount());

            return $piecesPlaced === null ? null : [null, OnlineConfirmedSource::Reviewer, $piecesPlaced];
        }

        if ($suggestion->kind === OnlineReviewSuggestion::UNFINISHED && $suggestion->piecesPlaced !== null) {
            return [null, OnlineConfirmedSource::Reviewer, $suggestion->piecesPlaced];
        }

        return null;
    }
}
