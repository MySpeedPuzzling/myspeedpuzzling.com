<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Something about a solve recorded in advance that is not possible now (docs/features/online-competitions/venue-parts.md
 * §7) - nothing was written. The reason is a code the pages have words for.
 */
final class OnlineAdvanceRefused extends ConflictHttpException
{
    // For the person
    public const string NOT_ALLOWED = 'not_allowed';
    public const string NO_RECORDING = 'no_recording';
    public const string CONSENT_WITHDRAWN = 'consent_withdrawn';
    public const string NOT_YET = 'not_yet';
    public const string ROUND_STARTED = 'round_started';
    // The days after the round have passed
    public const string WINDOW_OVER = 'window_over';
    // After the round: they were in it while it ran
    public const string TOOK_PART = 'took_part';
    public const string FULL = 'full';
    public const string ONE_TRY = 'one_try';
    public const string HAS_RESULT = 'has_result';
    public const string NO_BOX_PICTURE = 'no_box_picture';
    public const string CODE_EXPIRED = 'code_expired';
    public const string NOT_RUNNING = 'not_running';
    public const string UNDO_OPEN = 'undo_open';
    public const string NO_DONE = 'no_done';
    public const string NO_PIECES = 'no_pieces';
    public const string NO_CONSENT = 'no_consent';
    public const string REPLACED = 'replaced';
    // For the hosts
    public const string CHANGED_MEANWHILE = 'changed_meanwhile';
    public const string STILL_SOLVING = 'still_solving';
    public const string NOT_DECIDABLE = 'not_decidable';
    public const string RECORDING_WITHDRAWN = 'recording_withdrawn';
    public const string NEEDS_A_LOOK = 'needs_a_look';
    public const string INVALID_RESULT = 'invalid_result';
    public const string NO_PUZZLE = 'no_puzzle';
    public const string NO_REASON = 'no_reason';
    public const string HAS_DONE = 'has_done';
    public const string ANSWERED = 'answered';
    public const string OTHER_ACCOUNT = 'other_account';
    public const string NOT_IN_ROUND = 'not_in_round';
    public const string NAME_TAKEN = 'name_taken';

    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct($reason);
    }
}
