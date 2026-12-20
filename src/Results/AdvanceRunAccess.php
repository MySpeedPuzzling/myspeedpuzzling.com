<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\OnlineAccessContext;

/**
 * Whose solve in advance a request is about, once it was found to be open for them (Services\OnlineAdvance\AdvanceRunApi)
 */
final readonly class AdvanceRunAccess
{
    public function __construct(
        public OnlineAccessContext $context,
        public CompetitionParticipant $participant,
        public OnlineRound $onlineRound,
        public string $competitionId,
        public string $roundId,
        // The request's JSON object - empty for a read
        /** @var array<string, mixed> */
        public array $body = [],
    ) {
    }

    /**
     * The run the page speaks of - null: none named, or no id
     */
    public function runId(): null|string
    {
        $runId = $this->body['runId'] ?? null;

        return is_string($runId) && CanonicalUuid::isValid($runId) ? strtolower($runId) : null;
    }
}
