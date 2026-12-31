<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

/**
 * The pair or team somebody wants to be in: what "Put together" in the participants sheet starts from (registration.md "Own questions")
 */
readonly final class ParticipantsSheetWantedTeam implements \JsonSerializable
{
    public function __construct(
        public string $name = '',
        /** @var list<ParticipantsSheetNamedPerson> */
        public array $people = [],
    ) {
    }

    /**
     * @return array{name?: string, people: list<ParticipantsSheetNamedPerson>}
     */
    public function jsonSerialize(): array
    {
        return [...($this->name !== '' ? ['name' => $this->name] : []), 'people' => $this->people];
    }
}
