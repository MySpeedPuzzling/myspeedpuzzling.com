<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Validator\Exception\ValidationException;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Value\HiddenResultLimits;
use SpeedPuzzling\Web\Value\HiddenUntil;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * A refused hidden result of API v1 (docs/features/hidden-results.md §4) as a 422 violation on the field at fault -
 * `hidden_until` or `hidden_until_round_id` (whichever was sent) for the moment, the cap and the kill switch. Nothing was
 * saved. ValidationException logs at info, never Sentry.
 */
final class HiddenResultViolation
{
    public static function switchedOff(string $field): ValidationException
    {
        return self::violation($field, 'Hidden results are switched off right now - nothing was saved. Send the result without hidden_until / hidden_until_round_id to save it shown at once, or try again later.');
    }

    public static function from(null|\Throwable $refusal, string $field): null|ValidationException
    {
        return match (true) {
            $refusal instanceof InvalidHiddenUntil => self::violation($field, self::momentMessage($refusal->reason)),
            $refusal instanceof HiddenResultRefused => self::violation($field, self::refusalMessage($refusal->reason)),
            $refusal instanceof CanNotAssembleEmptyGroup => self::violation('group_players', 'group_players names nobody but you - leave it empty for a solo result.'),
            default => null,
        };
    }

    private static function momentMessage(string $reason): string
    {
        return match ($reason) {
            InvalidHiddenUntil::UNPARSABLE => 'hidden_until must be an ISO 8601 date-time with its offset, e.g. 2026-12-14T10:00:00+01:00 or 2026-12-14T09:00:00Z - the API never guesses a time zone.',
            InvalidHiddenUntil::TOO_SOON => sprintf('hidden_until must be at least %d seconds from now.', HiddenUntil::MIN_SECONDS_AHEAD),
            InvalidHiddenUntil::TOO_LATE => sprintf('hidden_until can be at most %d days from now.', HiddenUntil::MAX_DAYS),
            InvalidHiddenUntil::ROUND_NOT_PICKABLE => sprintf('hidden_until_round_id must be a competition round with a start time that is still ahead (at most %d days from now), of an event you can see or organise.', HiddenUntil::MAX_DAYS),
            default => 'This moment cannot hide a result.',
        };
    }

    private static function refusalMessage(string $reason): string
    {
        return match ($reason) {
            HiddenResultRefused::TOO_MANY => sprintf('You have %d results waiting to be shown already - show or delete one first (GET /api/v1/me/hidden-results).', HiddenResultLimits::MAX_PER_PLAYER),
            HiddenResultRefused::FIRST_TRY_WAITING => 'A first attempt of this puzzle is already waiting to be shown - send first_attempt=false.',
            default => 'This result cannot be hidden.',
        };
    }

    private static function violation(string $field, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([
            new ConstraintViolation($message, null, [], null, $field, null),
        ]));
    }
}
