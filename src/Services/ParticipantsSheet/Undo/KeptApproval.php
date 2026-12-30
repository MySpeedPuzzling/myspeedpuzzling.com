<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet\Undo;

use SpeedPuzzling\Web\Results\ParticipantsSheet\ApprovalRows;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Plan\SheetApproval;

/**
 * An approval as its receipt keeps it (ApprovalBefore::forReceipt()).
 */
readonly final class KeptApproval
{
    /**
     * @param array<string, list<string>> $answersFrom
     */
    public function __construct(
        public SheetApproval $approval,
        public ApprovalRows $before,
        public ApprovalRows $after,
        public null|string $phoneFrom,
        public array $answersFrom,
    ) {
    }

    /**
     * @param array<mixed> $kept
     */
    public static function fromReceipt(array $kept): null|self
    {
        $participantId = $kept['participant'] ?? null;
        $playerId = $kept['player'] ?? null;

        if (!is_string($participantId) || !is_string($playerId) || !is_array($kept['before'] ?? null) || !is_array($kept['after'] ?? null)) {
            return null;
        }

        $answersFrom = [];

        foreach (is_array($kept['answersFrom'] ?? null) ? $kept['answersFrom'] : [] as $rowId => $questionIds) {
            $answersFrom[(string) $rowId] = self::strings($questionIds);
        }

        return new self(
            new SheetApproval($participantId, $playerId, self::strings($kept['released'] ?? null)),
            ApprovalRows::fromArray($kept['before']),
            ApprovalRows::fromArray($kept['after']),
            is_string($kept['phoneFrom'] ?? null) ? $kept['phoneFrom'] : null,
            $answersFrom,
        );
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], is_string(...)));
    }
}
