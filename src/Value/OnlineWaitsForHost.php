<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whether an entry's result waits for a host in a round that confirms by itself (venue.md §4 "A late Done", "pictures
 * around the finish"; venue-parts.md §2 "Live results: what counts") - nobody decided yet and the finish (or the pieces)
 * will not become the result by itself, because
 * - it came after a host removed the confirmed result (AFTER_REMOVAL, OnlineReviewAssessment::isFinishAfterRemoval());
 * - it reached the server more than OnlineAutoConfirmTiming::MAX_LATE_MS after its own moment (LATE, OnlineLateReport);
 * - a tap of the run says it happened after it reached the server (CLOCK, OnlineReviewAssessment::isClockAhead() - the
 *   flag `clock_ahead` the automatic confirmation stops at);
 * - a camera round has no pictures around the finish once the confirmation had its turn (PICTURES, OnlineFinishPictures
 *   - also what a round nobody filmed (`no_camera`) comes to).
 *
 * The one rule for the puzzler's state and the live board (OnlineBoard: any reason = "waiting for the host", no place).
 * The puzzler's page has words for all but CLOCK (`entry.waitsForHost` with `waitsForPictures` / `waitsAfterRemoval`,
 * OnlineRoundState);
 * on CLOCK it keeps "saved" until a host decides (docs/TODO.md). Not here: a paired device's "Not complete" after the
 * other device's Done (OnlineReviewAssessment's automatic tap is none) - the board does not know the pairing; that
 * finish shows "just now" until the pieces or a host decide (docs/TODO.md).
 */
final readonly class OnlineWaitsForHost
{
    public const string AFTER_REMOVAL = 'after_removal';
    public const string LATE = 'late';
    public const string CLOCK = 'clock';
    public const string PICTURES = 'pictures';

    /**
     * @param bool $decided the entry has an official result, or its online entry is confirmed
     * @param bool $afterRemoval OnlineReviewAssessment::isFinishAfterRemoval() - whatever was decided before it
     * @param list<array{id: string, type: string, device_id: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, pictures: null|OnlineFinishPictures}> $events
     *        the run's finish events of the entry (OnlineEntryEventRepository::finishEventsOfRun())
     * @param int $asOfMs the moment the facts were read
     * @return null|self::AFTER_REMOVAL|self::LATE|self::CLOCK|self::PICTURES
     */
    public static function of(
        bool $confirmsAutomatically,
        bool $decided,
        bool $afterRemoval,
        bool $cameraRound,
        null|int $reportedPieces,
        OnlineFinishRule $rule,
        array $events,
        int $runStartedAtMs,
        int $asOfMs,
    ): null|string {
        if ($confirmsAutomatically && $afterRemoval) {
            return self::AFTER_REMOVAL;
        }

        if ($confirmsAutomatically === false || $decided) {
            return null;
        }

        $late = null;
        // The pictures of a Done get the time its automatic confirmation waits
        $picturesMissing = $rule->finish !== null && $cameraRound;

        if ($rule->finish === null) {
            $late = $reportedPieces === null ? null : OnlineLateReport::ofPiecesOrStop($events, $runStartedAtMs);
        } else {
            foreach ($events as $event) {
                if (strtolower($event['id']) === $rule->finish->eventId) {
                    $late = OnlineLateReport::of(OnlineLateReport::DONE, $rule->finish->eventId, $event['client_ms'], $event['received_at_ms']);
                    $picturesMissing = $picturesMissing && $event['received_at_ms'] + OnlineAutoConfirmTiming::DELAY_MS <= $asOfMs;
                }

                if (in_array(strtolower($event['id']), $rule->finish->tapIds, true) && $event['pictures']?->areEnough($rule->finish->momentMs) === true) {
                    $picturesMissing = false;
                }
            }
        }

        if ($late !== null) {
            return self::LATE;
        }

        if ($rule->finish !== null) {
            foreach (OnlineFinishRule::tapsFromEvents($events) as $tap) {
                if ($tap->undone === false && $tap->arrivalMs !== null && OnlineReviewAssessment::isClockAhead($tap->momentMs, $tap->arrivalMs)) {
                    return self::CLOCK;
                }
            }
        }

        return $picturesMissing ? self::PICTURES : null;
    }
}
