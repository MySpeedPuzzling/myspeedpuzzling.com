<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * "Reveal the puzzles" of a stopwatch start (now or scheduled) - the website's checkbox plus the list its page showed:
 * reveal_puzzles: true needs expected_round_puzzle_ids = exactly the round puzzles it would reveal now (the round's
 * reveals_on_stopwatch_start), else nothing starts (409). Unticked (the default) reveals nothing; a list without
 * reveal_puzzles: true is refused, never ignored.
 */
trait StopwatchRevealFields
{
    public bool $revealPuzzles = false;

    /** @var null|list<string> */
    public null|array $expectedRoundPuzzleIds = null;

    #[Assert\Callback]
    public function validateRevealFields(ExecutionContextInterface $context): void
    {
        if ($this->revealPuzzles === false) {
            if ($this->expectedRoundPuzzleIds !== null) {
                $context->buildViolation('expected_round_puzzle_ids is only for a start with reveal_puzzles: true - leave it out, or send reveal_puzzles: true.')
                    ->atPath('expected_round_puzzle_ids')
                    ->addViolation();
            }

            return;
        }

        $ids = $this->expectedRoundPuzzleIds;

        if ($ids === null || $ids === []) {
            $context->buildViolation('reveal_puzzles: true needs expected_round_puzzle_ids - the round puzzles you expect it to reveal (the round\'s reveals_on_stopwatch_start).')
                ->atPath('expected_round_puzzle_ids')
                ->addViolation();

            return;
        }

        if (count(array_unique(array_map(strtolower(...), $ids))) !== count($ids)) {
            $context->buildViolation('expected_round_puzzle_ids lists a round puzzle twice.')
                ->atPath('expected_round_puzzle_ids')
                ->addViolation();
        }
    }
}
