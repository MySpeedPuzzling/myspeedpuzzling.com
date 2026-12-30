<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet\Undo;

use SpeedPuzzling\Web\Results\ParticipantsSheet\ApprovalRows;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Plan\SheetApproval;

/**
 * What an approval finds, noted before it writes: the rows, and which row the phone number and the answers come from -
 * never what they are.
 */
readonly final class ApprovalBefore
{
    /**
     * @param array<string, list<string>> $answersFrom participant id => the questions whose answer goes along from that row
     */
    public function __construct(
        public SheetApproval $approval,
        public ApprovalRows $rows,
        public null|string $phoneFrom,
        public array $answersFrom,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function forReceipt(ApprovalRows $after): array
    {
        return [
            'participant' => $this->approval->participantId,
            'player' => $this->approval->playerId,
            'released' => $this->approval->releasedIds,
            'phoneFrom' => $this->phoneFrom,
            'answersFrom' => $this->answersFrom,
            'before' => $this->rows->toArray(),
            'after' => $after->toArray(),
        ];
    }
}
