<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The "Show to others" switch of a saved result as the add/edit form sent it (docs/features/result-photos.md §1, §3) -
 * a step of its own after the form's save, like the photos (ResultPhotosForm::saveSubmitted()), never one of the form's
 * own handlers. Only the player who added the result owns the switch; anybody else's value changes nothing. The same
 * value twice changes nothing (the form's automatic resend).
 *
 * Under the result's photos lock (ArrangeResultPhotos): the form's save and its resend write one after the other.
 */
readonly final class SetResultPhotosPublic implements SerializedByLock
{
    public function __construct(
        public string $solvingTimeId,
        public string $playerId,
        public bool $public,
    ) {
    }

    public function lockKey(): string
    {
        return 'result-photos-' . strtolower($this->solvingTimeId);
    }
}
