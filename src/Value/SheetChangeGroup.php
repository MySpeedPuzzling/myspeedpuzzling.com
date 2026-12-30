<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Changes the server applies all together or not at all - one organiser action (typing a pair into the new row, a
 * paste, a move), with the page's own id to answer it by.
 */
readonly final class SheetChangeGroup
{
    /**
     * @param non-empty-list<SheetChange> $changes
     */
    public function __construct(
        public string $id,
        public array $changes,
        public null|SheetUndoneGroup $undoes = null,
    ) {
    }

    /**
     * What a change set's receipt keeps of the request: the group in the wire format, without phone numbers.
     *
     * @return array{id: string, changes: list<array<string, null|string|int|bool>>, undoes?: array{changeset: string, group: string}}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'changes' => array_map(static fn (SheetChange $change): array => $change->forReceipt()->toArray(), $this->changes),
            ...($this->undoes !== null ? ['undoes' => $this->undoes->toArray()] : []),
        ];
    }
}
