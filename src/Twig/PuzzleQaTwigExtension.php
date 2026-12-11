<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzle_qa_visible()` = the FEED_QA flag for the session (admins always) - every Q&A surface asks it
 * (docs/features/home-feed/phase-5-puzzle-qa.md "The decision points")
 */
final class PuzzleQaTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzle_qa_visible', $this->puzzleQaFeature->isVisible(...)),
        ];
    }
}
