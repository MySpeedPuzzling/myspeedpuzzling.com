<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Entity\StudioInvite;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * An invitation to the studio, or an answer to one, was refused (InviteToStudio, AnswerStudioInvite,
 * docs/features/online-competitions/contracts/phase-1b.md §4) - thrown before anything was written, so nothing is
 * committed. `reason` is the endpoints' error code (409):
 * - `video_unavailable`: the round's live video is off;
 * - `not_entered`: the participant is not entered in the round;
 * - `solved_ahead`: their camera stays off until a round they solved in advance has ended (AdvanceCamera);
 * - `already_invited`: the participant has an open invitation in the round (`invite` = that one) - one at a time;
 * - `invite_not_open`: the invitation was answered differently or ended already;
 * - `invite_expired`: nobody answered it within StudioInvite::EXPIRES_AFTER_SECONDS.
 * An HTTP exception, so UnwrapHttpExceptionMiddleware hands it to the controller as itself.
 */
final class StudioInviteRefused extends ConflictHttpException
{
    public const string VIDEO_UNAVAILABLE = 'video_unavailable';
    public const string NOT_ENTERED = 'not_entered';
    public const string SOLVED_AHEAD = 'solved_ahead';
    public const string ALREADY_INVITED = 'already_invited';
    public const string NOT_OPEN = 'invite_not_open';
    public const string EXPIRED = 'invite_expired';
    // The lounge's rule, for the studio and the stage alike: nobody still solving is brought on air, nor somebody a host
    // took out of the venue
    public const string STILL_SOLVING = 'still_solving';
    public const string TAKEN_OUT = 'taken_out';
    // The stage (venue-parts.md §3 "People on the stage", StageGuestRules): StageGuests::MAX people stand there or are asked;
    // the lounge's own refusals pass as they are - `closed`, `taken_out`, `still_solving`, `not_in_room`
    public const string STAGE_FULL = 'stage_full';

    private function __construct(
        readonly public string $reason,
        readonly public null|StudioInvite $invite = null,
    ) {
        parent::__construct(sprintf('The studio invitation was refused (%s). Nothing was changed.', $reason));
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }

    /**
     * One open invitation per participant and round - this one
     */
    public static function alreadyInvited(StudioInvite $open): self
    {
        return new self(self::ALREADY_INVITED, $open);
    }
}
