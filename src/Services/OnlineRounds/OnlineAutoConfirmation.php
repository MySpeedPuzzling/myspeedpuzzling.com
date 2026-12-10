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
 *   confirmed), source `button`, the tapped moment; else the pieces reported at time-up (pieces placed - pieces left
 *   convert through the round puzzle's piece count; unknown = left for the review). A detected raise of hands (camera
 *   rounds with detection `on`) is never confirmed by itself: a person looks at its photo.
 * - then OnlineResultConfirmation - the reviewer's own code path - without a reviewer: the official result is credited
 *   to the organiser who turned online timing on (else the event's creator; neither = left for the review, logged), the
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
                static fn (array $assessed): OnlineReviewEntry => $assessed['entry'],
                $this->onlineReview->assessed($round, $onlineRound->detectionMode),
            );
        } else {
            $row = $this->onlineReview->row($round, $participantId, $onlineRound->detectionMode);
            $entries = $row === null ? [] : [$row];
        }

        $actor = null;
        $now = $this->clock->now();
        $nowMs = RoundClock::milliseconds($now);
        $changed = [];

        foreach ($entries as $entry) {
            $ask = self::settled($entry, $nowMs);

            if ($ask === null || $entry->onlineEntryId === null) {
                continue;
            }

            $actor ??= $onlineRound->enabledBy ?? $round->competition->addedByPlayer;

            if (!$actor instanceof Player) {
                $this->logger->info('An online round confirms automatically, but nobody can be credited with its results - left for the review.', [
                    'roundId' => $round->id->toString(),
                ]);

                return $changed;
            }

            [$momentMs, $source, $pieces] = $ask;
            $roundEntry = $this->participantRoundRepository->get($entry->entryId);
            $onlineEntry = $this->onlineEntryRepository->get($entry->onlineEntryId);

            try {
                $decision = $this->onlineResultConfirmation->decide($onlineRound, $onlineEntry, $momentMs, $source, $pieces, $now);
                $confirmed = $this->onlineResultConfirmation->record(
                    onlineRound: $onlineRound,
                    entry: $roundEntry,
                    onlineEntry: $onlineEntry,
                    decision: $decision,
                    seenResult: RoundEntryResult::none(),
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
     * What may be confirmed for the entry now - null: nothing (a result there, confirmed, nothing settled)
     *
     * @return null|array{null|int, OnlineConfirmedSource, null|int} the moment, its source, the pieces placed
     */
    private static function settled(OnlineReviewEntry $entry, int $nowMs): null|array
    {
        if ($entry->official->isNone() === false || $entry->status === OnlineReviewAssessment::STATUS_CONFIRMED) {
            return null;
        }

        $suggestion = $entry->suggestion;

        if (
            $suggestion->kind === OnlineReviewSuggestion::FINISHED
            && $suggestion->source === OnlineReviewSuggestion::SOURCE_BUTTON
            && $suggestion->momentMs !== null
            && $suggestion->momentMs + OnlineAutoConfirmTiming::UNDO_WINDOW_MS <= $nowMs
        ) {
            return [$suggestion->momentMs, OnlineConfirmedSource::Button, null];
        }

        if ($suggestion->kind === OnlineReviewSuggestion::UNFINISHED && $suggestion->piecesPlaced !== null) {
            return [null, OnlineConfirmedSource::Reviewer, $suggestion->piecesPlaced];
        }

        return null;
    }
}
