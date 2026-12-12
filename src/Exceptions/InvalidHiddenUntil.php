<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * The moment a hidden result should be shown is not one it may have (docs/features/hidden-results.md §15): the reason
 * is the translation key of the form's message (`hidden_results.form.error.<reason>`).
 */
final class InvalidHiddenUntil extends \Exception
{
    public const string UNKNOWN_ZONE = 'unknown_zone';
    public const string UNPARSABLE = 'unparsable';
    public const string TOO_SOON = 'too_soon';
    public const string TOO_LATE = 'too_late';
    public const string ROUND_NOT_PICKABLE = 'round_not_pickable';
    public const string NOTHING_CHOSEN = 'nothing_chosen';

    public function __construct(
        readonly public string $reason,
    ) {
        parent::__construct('The time to show a hidden result is refused: ' . $reason);
    }
}
