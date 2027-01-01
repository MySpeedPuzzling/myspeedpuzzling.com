<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\RoundRegistration;

/**
 * One pair or team registered as a whole as the database holds it, between two steps of WholeTeamSequencesTest
 */
readonly final class SequenceTeam
{
    /**
     * @param null|string $teamId null = it waits
     * @param null|string $captainId null = the organisers look after it
     * @param list<string> $members rows going in it
     */
    public function __construct(
        public string $id,
        public string $roundId,
        public null|string $teamId,
        public null|string $captainId,
        public int $places,
        public bool $isPaid,
        public array $members,
    ) {
    }

    /** Places nobody has a name for yet */
    public function free(): int
    {
        return $this->members !== [] ? max($this->places - count($this->members), 0) : 0;
    }

    public function isOnly(string $participantId): bool
    {
        return $this->members === [$participantId];
    }
}
