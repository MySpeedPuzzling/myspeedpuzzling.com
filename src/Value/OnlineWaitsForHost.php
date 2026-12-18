<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whether an entry's result waits for a host in a round that confirms by itself (venue.md §4 "A late Done", "pictures
 * around the finish"): the finish (or the pieces) would have become the result by itself, but reached the server more
 * than OnlineAutoConfirmTiming::MAX_LATE_MS after its own moment (OnlineLateReport), or a camera round has no pictures
 * around the finish (OnlineFinishPictures) once the confirmation had its turn - and nobody decided yet.
 *
 * The one rule for the puzzler's state (`entry.waitsForHost`, OnlineRoundState) and the live board (OnlineBoard) - they
 * never disagree about an entry.
 */
final readonly class OnlineWaitsForHost
{
    public const string LATE = 'late';
    public const string PICTURES = 'pictures';

    /**
     * @param bool $decided the entry has an official result, or its online entry is confirmed
     * @param list<array{id: string, type: string, device_id: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, pictures: null|OnlineFinishPictures}> $events
     *        the run's finish events of the entry (OnlineEntryEventRepository::finishEventsOfRun())
     * @param int $asOfMs the moment the facts were read
     * @return null|self::LATE|self::PICTURES
     */
    public static function of(
        bool $confirmsAutomatically,
        bool $decided,
        bool $cameraRound,
        null|int $reportedPieces,
        OnlineFinishRule $rule,
        array $events,
        int $runStartedAtMs,
        int $asOfMs,
    ): null|string {
        if ($confirmsAutomatically === false || $decided) {
            return null;
        }

        $late = null;
        // The pictures of a Done get the time its automatic confirmation waits
        $picturesMissing = $rule->finish !== null && $cameraRound;

        if ($rule->finish === null) {
            $late = $reportedPieces === null ? null : OnlineLateReport::ofPieces($events, $runStartedAtMs);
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

        if ($late === null && $picturesMissing === false) {
            return null;
        }

        return $late === null ? self::PICTURES : self::LATE;
    }
}
