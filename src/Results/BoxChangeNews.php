<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxWentIn;

/**
 * What came of a change of a box the reader suggested, for the bell and the push. The puzzles are counted, not named: one
 * may be kept secret by a competition since.
 */
readonly final class BoxChangeNews
{
    /**
     * @param null|string $boxId Null once the box is undone
     */
    public function __construct(
        public null|string $boxId,
        public string $name,
        public null|string $reason = null,
        public bool $boxGone = false,
        public null|PuzzleBoxWentIn $wentIn = null,
    ) {
    }

    public static function fromJson(string $json): self
    {
        /** @var array{boxId: null|string, name: string, reason: null|string, boxGone: null|bool, wentIn: null|array<string, mixed>} $data */
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new self(
            $data['boxId'],
            $data['name'],
            $data['reason'],
            $data['boxGone'] === true,
            $data['wentIn'] !== null ? PuzzleBoxWentIn::fromArray($data['wentIn']) : null,
        );
    }

    /**
     * @return 'approved'|'approved_with_changes'|'declined'|'already_applied'|'box_gone' Of notifications.puzzle_box_change.*
     */
    public function outcome(null|NotificationType $type): string
    {
        return match ($type) {
            NotificationType::PuzzleBoxChangeDeclined => 'declined',
            NotificationType::PuzzleBoxChangeClosed => $this->boxGone ? 'box_gone' : 'already_applied',
            default => $this->wentIn !== null && $this->wentIn->withChanges ? 'approved_with_changes' : 'approved',
        };
    }

    /**
     * @return list<array{key: string, parameters: array<string, int|string>}> Of notifications.puzzle_box_change.part.*
     */
    public function wentInParts(): array
    {
        $parts = [];

        if ($this->wentIn?->name !== null) {
            $parts[] = ['key' => 'name', 'parameters' => ['%name%' => $this->wentIn->name]];
        }

        if ($this->wentIn?->otherNames !== null) {
            $parts[] = ['key' => 'other_names', 'parameters' => []];
        }

        foreach (['puzzles_count' => $this->wentIn?->puzzlesCount, 'added' => count($this->wentIn->added ?? []), 'removed' => count($this->wentIn->removed ?? [])] as $key => $count) {
            if ($count !== null && $count > 0) {
                $parts[] = ['key' => $key, 'parameters' => ['%count%' => $count]];
            }
        }

        return $parts;
    }
}
