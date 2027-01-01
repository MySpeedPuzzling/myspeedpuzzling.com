<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

/**
 * What an approval may write, as rows by id (GetApprovalRows) - read before it and after it, and once more when it is
 * taken back. Ids, moments and states only: kept with the change trail for 90 days, so never a phone number, an answer or
 * a claim token.
 *
 * @phpstan-type Row array<string, null|string|int|bool>
 */
readonly final class ApprovalRows
{
    /**
     * @param array<string, Row> $people
     * @param array<string, Row> $entries their places in rounds
     * @param array<string, Row> $registrations their rounds and payments
     * @param array<string, Row> $requests the link requests for the name and of the player
     * @param array<string, Row> $spots round id (or the event's) => how many are going, and how many may
     * @param array<string, Row> $teams whole pairs and teams one person registered, theirs or with them in it
     */
    public function __construct(
        public array $people,
        public array $entries,
        public array $registrations,
        public array $requests,
        public array $spots,
        public array $teams = [],
    ) {
    }

    /**
     * @return array{people: array<string, Row>, entries: array<string, Row>, registrations: array<string, Row>, requests: array<string, Row>, spots: array<string, Row>, teams?: array<string, Row>}
     */
    public function toArray(): array
    {
        return [
            'people' => $this->people,
            'entries' => $this->entries,
            'registrations' => $this->registrations,
            'requests' => $this->requests,
            'spots' => $this->spots,
            ...($this->teams !== [] ? ['teams' => $this->teams] : []),
        ];
    }

    /**
     * @param array<mixed> $kept
     */
    public static function fromArray(array $kept): self
    {
        return new self(
            self::rows($kept['people'] ?? null),
            self::rows($kept['entries'] ?? null),
            self::rows($kept['registrations'] ?? null),
            self::rows($kept['requests'] ?? null),
            self::rows($kept['spots'] ?? null),
            self::rows($kept['teams'] ?? null),
        );
    }

    /**
     * The columns the approval wrote: of a row it changed those that differ, of one it made or removed all of them
     *
     * @param array<string, Row> $before
     * @param array<string, Row> $after
     *
     * @return array<string, list<string>> row id => its columns
     */
    public static function written(array $before, array $after): array
    {
        $written = [];

        foreach ($before + $after as $id => $row) {
            $columns = array_values(array_filter(
                array_keys($row),
                static fn (string $column): bool => isset($before[$id], $after[$id]) === false || ($before[$id][$column] ?? null) !== ($after[$id][$column] ?? null),
            ));

            if ($columns !== []) {
                $written[$id] = $columns;
            }
        }

        return $written;
    }

    /**
     * @return array<string, Row>
     */
    private static function rows(mixed $kept): array
    {
        $rows = [];

        foreach (is_array($kept) ? $kept : [] as $id => $row) {
            foreach (is_array($row) ? $row : [] as $column => $value) {
                $rows[(string) $id][(string) $column] = $value === null || is_int($value) || is_bool($value) || is_string($value) ? $value : null;
            }
        }

        return $rows;
    }
}
