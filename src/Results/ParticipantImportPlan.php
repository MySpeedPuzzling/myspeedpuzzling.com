<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\ParticipantImportMode;
use SpeedPuzzling\Web\Value\ParticipantImportRowAction;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * What confirming an import will do - made by ParticipantImportPlanner without writing anything, shown on the
 * preview, and made again by the confirm handler, which applies it only when its fingerprint is still the same.
 */
readonly final class ParticipantImportPlan
{
    /**
     * @param list<ParticipantImportRow> $rows every row of the file, in file order
     * @param list<TranslatableMessage> $warnings grouped (one per kind and value, rows listed in the message)
     * @param list<TranslatableMessage> $errors nothing can be imported while there are errors (e.g. no name column)
     * @param object $operations what ParticipantImportApplier writes - opaque to everybody else
     * @param list<TranslatableMessage> $syncBlockers why full sync cannot be chosen (design doc D7b) - empty = it can
     * @param list<ParticipantImportUnknownRound> $unknownRounds round names of the file the event has no round of - the preview's choices
     * @param list<ParticipantImportRoundSummary> $roundSummary what the import adds to each round - the confirm button's summary
     */
    public function __construct(
        public ParticipantImportMode $mode,
        public array $rows,
        public array $warnings,
        public array $errors,
        public ParticipantImportRemovals $removals,
        public object $operations,
        /** sha256 of the mapped rows, the mode and the event's state version (design doc D8) */
        public string $fingerprint,
        public array $syncBlockers = [],
        /** Active participants of the event before the import - for the "large removal" confirmation (D7) */
        public int $activeParticipantsBefore = 0,
        public array $unknownRounds = [],
        public array $roundSummary = [],
    ) {
    }

    /**
     * The `roundNames` parameter: the round each unknown round name stands for (chosen or guessed), so the confirm
     * applies exactly what the preview showed.
     *
     * @return array<string, string>
     */
    public function roundNamesQuery(): array
    {
        $query = [];

        foreach ($this->unknownRounds as $unknown) {
            if ($unknown->choice !== null) {
                $query[$unknown->key] = $unknown->choice;
            }
        }

        ksort($query);

        return $query;
    }

    public function count(ParticipantImportRowAction $action): int
    {
        return count(array_filter($this->rows, static fn (ParticipantImportRow $row): bool => $row->action === $action));
    }

    public function canBeApplied(): bool
    {
        return $this->errors === []
            && ($this->mode === ParticipantImportMode::Update || $this->syncBlockers === []);
    }

    /**
     * Full sync removing more than a quarter of the event's people (and at least 10): the organiser types the
     * number instead of ticking a checkbox (D7).
     */
    public function isLargeRemoval(): bool
    {
        $removed = $this->removedPeople();

        return $this->mode === ParticipantImportMode::Sync
            && $removed >= 10
            && $removed * 4 > $this->activeParticipantsBefore;
    }

    /**
     * People full sync takes off the event (organiser's and self-joined participants not in the file) - what
     * "Update only" lists as kept.
     */
    public function removedPeople(): int
    {
        return count($this->removals->participants) + count($this->removals->selfJoined);
    }

    /**
     * Full sync removes what is listed; "Update only" keeps it.
     */
    public function removesAnything(): bool
    {
        return $this->mode === ParticipantImportMode::Sync && !$this->removals->isEmpty();
    }
}
