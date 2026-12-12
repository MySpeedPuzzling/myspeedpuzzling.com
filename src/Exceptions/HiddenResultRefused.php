<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A hidden result is not saved: the player holds too many waiting ones, or one of them is already a first try of the
 * puzzle. The reason is the translation key's last part (`hidden_results.form.error.<reason>`).
 */
final class HiddenResultRefused extends \Exception
{
    public const string TOO_MANY = 'too_many';
    public const string FIRST_TRY_WAITING = 'first_try_waiting';
    // The new puzzle typed with it can not be kept secret (docs/features/hidden-results.md §18) - fails closed
    public const string PUZZLE_NOT_SECRET = 'puzzle_not_secret';

    public function __construct(
        readonly public string $reason,
    ) {
        parent::__construct('The hidden result is refused: ' . $reason);
    }
}
