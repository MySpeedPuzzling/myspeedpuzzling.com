<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Results\VenueTogetherQuestion;

/**
 * A host puts somebody into a pair/team that plays or has finished already, and has not confirmed what that means: nothing
 * changed, the questions go to the host (AnswersTheHost::askTheHost())
 */
final class VenueTogetherNotConfirmed extends \Exception
{
    /**
     * @param non-empty-list<VenueTogetherQuestion> $questions
     */
    public function __construct(
        public readonly array $questions,
    ) {
        parent::__construct('Online venue: the pair or team plays already');
    }
}
