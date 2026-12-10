<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleQa;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Exceptions\PuzzleQaRefused;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\PuzzleQaLanguage;
use SpeedPuzzling\Web\Value\PuzzleQaText;

/**
 * The rules every Q&A write checks (docs/features/home-feed/phase-5-puzzle-qa.md "Who may write"), in one place for the
 * handlers - the decision; the controllers answer the same refusals before dispatching. A refusal the writer is shown is
 * PuzzleQaRefused (a translation key), anything else the not-found answer (PuzzleQaNotWritable).
 */
readonly final class PuzzleQaWriteGate
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private GetPuzzleQaWriteContext $context,
        private PuzzleQaFeature $puzzleQaFeature,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The writer may write on the puzzle: Q&A on for them, not muted, the puzzle approved and not secret
     */
    public function writer(string $playerId, null|string $puzzleId): Player
    {
        $player = $this->playerRepository->get($playerId);

        if ($this->puzzleQaFeature->isOnFor($player->isAdmin) === false) {
            throw new PuzzleQaNotWritable();
        }

        if ($puzzleId !== null && $this->context->puzzleOpen($puzzleId) === false) {
            throw new PuzzleQaNotWritable();
        }

        if ($player->isMessagingMuted($this->clock->now())) {
            throw new PuzzleQaRefused('puzzle_qa.error.muted');
        }

        return $player;
    }

    public function text(string $typed, PuzzleQaKind $kind): PuzzleQaText
    {
        return PuzzleQaText::tryFrom($typed, $kind)
            ?? throw new PuzzleQaRefused(PuzzleQaText::isTooLong($typed, $kind) ? 'puzzle_qa.error.too_long' : 'puzzle_qa.error.empty');
    }

    public function language(string $typed, Player $writer): string
    {
        return PuzzleQaLanguage::tryFrom($typed, $writer->country) ?? throw new PuzzleQaRefused('puzzle_qa.error.failed');
    }

    public function noOpenQuestion(string $playerId, string $puzzleId): void
    {
        if ($this->context->openQuestionOf($playerId, $puzzleId) !== null) {
            throw new PuzzleQaRefused('puzzle_qa.error.open_question');
        }
    }

    public function solved(string $playerId, string $puzzleId): void
    {
        if ($this->context->hasSolved($playerId, $puzzleId) === false) {
            throw new PuzzleQaRefused('puzzle_qa.error.tip_needs_solve');
        }
    }
}
