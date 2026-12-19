<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A result its owner asked not to show yet (docs/features/hidden-results.md): saved as a waiting row instead of a
 * result. Nothing here depends on the request, so API v1 (P2) dispatches the same message.
 */
readonly final class SaveHiddenResult implements SerializedByLock
{
    /**
     * @param null|list<string> $photoRefs the photo row as sent (ResultPhotoRef strings) - null = the form did not show it
     */
    public function __construct(
        // The future result's id - the form's `time_id`
        public UuidInterface $hiddenResultId,
        public string $playerId,
        public string $puzzleId,
        public HiddenUntil $hiddenUntil,
        // Every field of the add message plus the custom values and the "Show to others" switch; photos are filled in
        // by the handler once copied
        public HiddenResultPayload $payload,
        public null|UploadedFile $cover = null,
        public null|UploadedImageMetadata $coverBrowserMetadata = null,
        public null|array $photoRefs = null,
        // A stopwatch save finishes the stopwatch now, not at the release
        public null|string $stopwatchId = null,
        // The add form created the puzzle secret with this save (docs/features/hidden-results.md §18): the row owns its
        // secrecy - the far-future hide dates while it waits, revealed with the result
        public bool $keepsPuzzleSecret = false,
        // An online round's confirmed result on its way to the profile (AddOnlineResultToProfile, docs/features/
        // online-competitions/venue-parts.md §1): the round whose puzzle the organiser still keeps secret. Names where
        // the handler looks for the proof - the player's confirmed result in that round (GetOnlineProfileFacts) - and is
        // never a proof itself
        public null|string $onlineRoundId = null,
    ) {
    }

    public function lockKey(): string
    {
        return self::lockKeyOf($this->hiddenResultId->toString());
    }

    public static function lockKeyOf(string $hiddenResultId): string
    {
        return 'hidden-result-' . strtolower($hiddenResultId);
    }
}
