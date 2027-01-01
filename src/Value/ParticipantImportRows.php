<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * An uploaded participant list after the column mapping (ColumnMapping::toRows()). Travels in the
 * ApplyParticipantImport message, so the handler never reads the file again.
 */
readonly final class ParticipantImportRows
{
    /**
     * @param list<ParticipantImportRowData> $rows in file order, rows with no value at all left out
     * @param list<string> $unmappedHeaders headers of the columns nobody imports (shown as "Not imported")
     * @param bool $roundsMapped a Rounds or Round column is mapped - full sync may take people out of rounds
     * @param array<string, string> $roundChoices
     */
    public function __construct(
        public array $rows,
        public array $unmappedHeaders = [],
        public bool $roundsMapped = false,
        /**
         * A ticketing roster (ColumnMapping::$captainCarriesTicket): the first member of a team row is its captain - a
         * late partner of a pair the organiser renamed on the site is never put into a pair of their own. Not part of
         * hash(): only a roster's rows carry it, and they always do
         */
        public bool $captainCarriesTicket = false,
        /**
         * Round names of the file the event has no round of, and the round the organiser chose for each
         * (RoundNameChoices: keyOf() => round id | NONE). Not part of hash(): the plan's fingerprint carries what the
         * names resolve to (a guessed round included), so a preview and its confirm hash alike
         */
        public array $roundChoices = [],
    ) {
    }

    /**
     * @param list<ParticipantImportRowData> $rows
     */
    public function withRows(array $rows): self
    {
        return new self($rows, $this->unmappedHeaders, $this->roundsMapped, $this->captainCarriesTicket, $this->roundChoices);
    }

    /**
     * @param array<string, string> $roundChoices RoundNameChoices::keyOf() => round id | RoundNameChoices::NONE
     */
    public function withRoundChoices(array $roundChoices): self
    {
        return new self($this->rows, $this->unmappedHeaders, $this->roundsMapped, $this->captainCarriesTicket, $roundChoices);
    }

    /**
     * Part of the import's fingerprint: the same file with the same mapping gives the same hash.
     */
    public function hash(): string
    {
        return hash('sha256', json_encode([
            array_map(static fn (ParticipantImportRowData $row): array => $row->toArray(), $this->rows),
            $this->roundsMapped,
        ], JSON_THROW_ON_ERROR));
    }
}
