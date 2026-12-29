<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A suggestion of the viewer's own that waits for review - taken back as a whole, whatever it changes.
 */
readonly final class OwnWaitingSuggestion
{
    /**
     * @param array<string, string> $places part of the form (PuzzleProposalField::formPlace()) => what they suggested there
     * @param null|string $parts the labels of everything it changes, for the question before it is taken back; null = one thing
     */
    public function __construct(
        public string $changeRequestId,
        public array $places,
        public null|string $parts,
        // "This picture is wrong" - the form does not ask it again while it waits
        public bool $saysBoxPictureWrong,
    ) {
    }
}
