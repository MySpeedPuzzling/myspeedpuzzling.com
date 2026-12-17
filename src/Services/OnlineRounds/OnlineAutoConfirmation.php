<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Doctrine\DBAL\Exception as DbalException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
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
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * The automatic confirmation of an online round (docs/features/online-competitions/join-link.md D4, §3.2) - called by
 * AutoConfirmOnlineFinishHandler (one participant) and AutoConfirmOnlineRoundHandler (the safety net, everybody) under
 * the event's participants lock, inside their transaction. Everything is read again here, nothing trusts the moment the
 * message was queued:
 *
 * - the round still confirms automatically (an organiser may have switched it to the review meanwhile);
 * - the round entry holds no result at all - an organiser's result always wins, whatever it is (did not start too) -
 *   and the online entry is not confirmed (idempotent: a second delivery finds the first one's confirmation);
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
 *   not a complete puzzle; the page offers Finished again only after it): such a tap is never confirmed, and an automatic
 *   confirmation of it gives way to the participant's next counting tap (always a later, slower time - nothing to gain)
 *   or, without one, to the pieces they reported at time-up. Only while the official result is still exactly what the
 *   automatic confirmation wrote (`from` = that result: an organiser's edit meanwhile is a conflict, left alone) and no
 *   person confirmed anything (organiser guide feedback 2026-12-12: the second tap used to be ignored).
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
        if ($onlineRound->confirmsAutomatically() === false) {
            return [];
        }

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

            $ask = $this->settled($entry, $assessment, $onlineRound, $startedAtMs, $nowMs);

            if ($ask === null) {
                continue;
            }

            $actor ??= $onlineRound->enabledBy ?? $round->competition->addedByPlayer;

            if (!$actor instanceof Player) {
                $this->logger->info('An online round confirms automatically, but nobody can be credited with its results - left for the review.', [
                    'roundId' => $round->id->toString(),
                ]);

                return $changed;
            }

            [$momentMs, $source, $pieces, $seenResult] = $ask;
            $roundEntry = $this->participantRoundRepository->get($entry->entryId);
            $onlineEntry = $this->onlineEntryRepository->get($entry->onlineEntryId);

            try {
                $decision = $this->onlineResultConfirmation->decide($onlineRound, $onlineEntry, $momentMs, $source, $pieces, $now);
                $confirmed = $this->onlineResultConfirmation->record(
                    onlineRound: $onlineRound,
                    entry: $roundEntry,
                    onlineEntry: $onlineEntry,
                    decision: $decision,
                    // None while nothing was confirmed; the automatic result it replaces otherwise
                    seenResult: $seenResult ?? RoundEntryResult::none(),
                    actor: $actor,
                    reviewer: null,
                    now: $now,
                );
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

            foreach ($confirmed->changedEntryRefs as $ref) {
                $changed[] = $ref;
            }
        }

        return array_values(array_unique($changed));
    }

    /**
     * What may be confirmed for the entry now - null: nothing (a person's result there, confirmed by a person, nothing
     * settled)
     *
     * @return null|array{null|int, OnlineConfirmedSource, null|int, null|RoundEntryResult} the moment, its source, the pieces
     *                                                                                  placed, the result it replaces
     */
    private function settled(OnlineReviewEntry $entry, OnlineReviewAssessment $assessment, OnlineRound $onlineRound, int $startedAtMs, int $nowMs): null|array
    {
        assert($entry->onlineEntryId !== null);
        $suggestion = $entry->suggestion;
        $confirmedMomentMs = $entry->confirmedMomentMs;
        $automaticTap = $entry->status === OnlineReviewAssessment::STATUS_CONFIRMED
            && $entry->autoConfirmedAtMs !== null
            && $entry->confirmedSource === OnlineConfirmedSource::Button->value
            && $confirmedMomentMs !== null;
        $seenResult = null;

        if ($automaticTap) {
            // What the automatic confirmation wrote - anything else there is a person's, and a person's result always wins
            $seenResult = RoundEntryResult::finished(intdiv($confirmedMomentMs - $startedAtMs, 1000));

            if ($entry->official->equals($seenResult) === false) {
                return null;
            }
        } elseif ($entry->official->isNone() === false || $entry->status === OnlineReviewAssessment::STATUS_CONFIRMED) {
            return null;
        }

        $tapSuggested = $suggestion->kind === OnlineReviewSuggestion::FINISHED
            && $suggestion->source === OnlineReviewSuggestion::SOURCE_BUTTON
            && $suggestion->momentMs !== null;
        // The finish as the participant's page stands on it (OnlineFinishRule, venue.md §4): of whichever device of the
        // entry, "Keep puzzling" on any of them taking back every tap of that finish
        $rule = $assessment->finishRule;
        $continued = $rule->continuedMomentsMs ?? [];
        $finish = $rule?->finish;

        // The automatic result stands unless the participant said its finish was not complete
        if ($automaticTap && in_array($confirmedMomentMs, $continued, true) === false) {
            return null;
        }

        // Which tap, and the last one of its finish: with paired devices the finish their pages stand on - a device alone is
        // exactly as before two devices, the tap the review suggests unless the participant continued from it
        [$momentMs, $lastMomentMs] = match (true) {
            $assessment->paired => ($tapSuggested || $automaticTap) && $finish !== null ? [$finish->momentMs, $finish->lastMomentMs] : [null, null],
            $tapSuggested && in_array($suggestion->momentMs, $continued, true) === false => [
                $suggestion->momentMs,
                $finish?->momentMs === $suggestion->momentMs ? $finish->lastMomentMs : $suggestion->momentMs,
            ],
            default => [null, null],
        };

        if ($momentMs !== null) {
            // Until the undo window of its last tap has passed - a tap of the other device may still take it back
            if ($lastMomentMs + OnlineAutoConfirmTiming::UNDO_WINDOW_MS > $nowMs) {
                return null;
            }

            // A tap later than its own arrival: the phone's clock was wrong; or nobody filmed a round that is filmed - a
            // person decides
            if (array_any($entry->flags, static fn (OnlineReviewFlag $flag): bool => $flag->code === OnlineReviewFlag::CLOCK_AHEAD || $flag->code === OnlineReviewFlag::NO_CAMERA)) {
                return null;
            }

            // Their next tap - for an automatic result to replace, a later one (a tap is never confirmed twice)
            if ($automaticTap && $momentMs <= $confirmedMomentMs) {
                return null;
            }

            return [$momentMs, OnlineConfirmedSource::Button, null, $seenResult];
        }

        if ($tapSuggested || $automaticTap) {
            // The last tap was followed by "Keep puzzling" and the time ran out: the pieces they reported, when known
            $onlineEntry = $this->onlineEntryRepository->get($entry->onlineEntryId);
            $piecesPlaced = $onlineEntry->reportedPieces === null
                ? null
                : OnlineReviewAssessment::piecesPlaced($onlineEntry->reportedMeasure?->value, $onlineEntry->reportedPieces, $onlineRound->round->singlePuzzlePiecesCount());

            return $piecesPlaced === null ? null : [null, OnlineConfirmedSource::Reviewer, $piecesPlaced, $seenResult];
        }

        if ($suggestion->kind === OnlineReviewSuggestion::UNFINISHED && $suggestion->piecesPlaced !== null) {
            return [null, OnlineConfirmedSource::Reviewer, $suggestion->piecesPlaced, $seenResult];
        }

        return null;
    }
}
