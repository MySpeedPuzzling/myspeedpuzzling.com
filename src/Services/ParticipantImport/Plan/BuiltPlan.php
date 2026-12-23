<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Plan;

use SpeedPuzzling\Web\Results\ParticipantImportRemovals;
use SpeedPuzzling\Web\Results\ParticipantImportRoundSummary;
use SpeedPuzzling\Web\Results\ParticipantImportUnknownRound;
use SpeedPuzzling\Web\Results\ParticipantImportRow;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * What one PlanBuilder run produced - ParticipantImportPlanner turns it into a ParticipantImportPlan.
 */
readonly final class BuiltPlan
{
    /**
     * @param list<ParticipantImportRow> $rows
     * @param list<TranslatableMessage> $warnings
     * @param list<TranslatableMessage> $syncBlockers
     * @param list<TranslatableMessage> $errors nothing can be imported while there are any (a ticket type without a round,
     *                                         a round name nobody said a round for)
     * @param list<ParticipantImportUnknownRound> $unknownRounds round names of the file the event has no round of
     * @param list<ParticipantImportRoundSummary> $roundSummary what the import adds to each round
     */
    public function __construct(
        public array $rows,
        public array $warnings,
        public ParticipantImportRemovals $removals,
        public ParticipantImportOperations $operations,
        public array $syncBlockers,
        public int $activeParticipantsBefore,
        /** sha256 of what full sync keeps because of results */
        public string $resultsGuard,
        public array $errors = [],
        public array $unknownRounds = [],
        public array $roundSummary = [],
    ) {
    }
}
