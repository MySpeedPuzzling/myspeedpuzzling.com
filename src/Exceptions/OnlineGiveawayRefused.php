<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A giveaway write that is not done (docs/features/online-competitions/venue-parts.md §6) - nothing written:
 * - saving: `no_title`, `title_too_long`, `no_prize`, `prize_name`, `prize_pieces`, `too_many_prizes`, `prize_in_use`
 *   (a prize somebody holds may not go, nor fall below what is held), `removed`;
 * - drawing: `nobody_left` (nobody in the pool), `too_few_people` (fewer than asked), `too_few_pieces` (more winners
 *   than pieces), `invalid_count`, `removed`;
 * - replacing: `replaced` (already), `nobody_left`;
 * - choosing: `not_your_turn`, `gone` (no piece of it left), `already_chosen`, `replaced`, `not_yours` (another
 *   participant's draw), `removed`.
 */
final class OnlineGiveawayRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct('Online giveaway refused: ' . $reason);
    }
}
