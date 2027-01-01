<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\PuzzleChess;

/**
 * Where a game stands after its last entry: assets/puzzle_chess/game.js once more. Both have to say the same about every list, so a
 * rule changes in both, with a game in tests/puzzle-chess-games.json
 */
final class PuzzleChessStanding
{
    public private(set) PuzzleChessState $state = PuzzleChessState::Ready;
    /** @var null|0|1 the side */
    public private(set) null|int $turn = null;
    /** @var array{int, int} milliseconds */
    public private(set) array $used = [0, 0];
    /** @var array{int, int} */
    public private(set) array $pieces = [0, 0];
    /** The side whose time was up first */
    public private(set) null|int $out = null;
    /** Whose phone the game goes on on */
    public private(set) null|int $alone = null;
    /** The step "take back" would name */
    public private(set) null|int $lastTurn = null;

    /**
     * @param array{null|int, null|int} $limits
     */
    private function __construct(
        public private(set) array $limits,
    ) {
    }

    /**
     * @param array{null|int, null|int} $limits
     * @param list<PuzzleChessEntry> $entries
     *
     * @return null|self null when an entry was not allowed where it stands
     */
    public static function after(array $limits, array $entries): null|self
    {
        $standing = new self($limits);
        /** @var list<array{step: int, entry: PuzzleChessEntry, isUndone: bool}> $kept */
        $kept = [];

        foreach ($entries as $step => $entry) {
            if ($entry->type !== PuzzleChessEntryType::Back) {
                if ($standing->add($entry) === false) {
                    return null;
                }

                $kept[] = ['step' => $step, 'entry' => $entry, 'isUndone' => false];

                continue;
            }

            $turn = self::lastTurnIn($kept);

            if ($standing->state !== PuzzleChessState::Paused || $turn === null || $kept[$turn]['step'] !== $entry->of) {
                return null;
            }

            // That turn never happened: its time stays, the change of sides goes. So everything after it is played again
            $kept[$turn]['isUndone'] = true;
            $standing = new self($limits);

            foreach ($kept as ['entry' => $again, 'isUndone' => $isUndone]) {
                if ($standing->add($again, $isUndone) === false) {
                    return null;
                }
            }
        }

        $turn = self::lastTurnIn($kept);
        $standing->lastTurn = $turn === null ? null : $kept[$turn]['step'];

        return $standing;
    }

    /**
     * It has a result: all pieces are in, or somebody's time is up and they left it at that
     */
    public function isOver(): bool
    {
        return $this->state === PuzzleChessState::Finished || $this->state === PuzzleChessState::Out;
    }

    public function isTie(): bool
    {
        return $this->out === null && $this->state === PuzzleChessState::Finished && self::seconds($this->used[0]) === self::seconds($this->used[1]);
    }

    /**
     * @return null|int the side, null for a tie and for a game that goes on
     */
    public function winner(): null|int
    {
        if ($this->out !== null) {
            return 1 - $this->out;
        }

        if ($this->state !== PuzzleChessState::Finished || $this->isTie()) {
            return null;
        }

        return $this->used[0] > $this->used[1] ? 1 : 0;
    }

    /**
     * The seconds people read. Two sides that show the same time are a tie
     */
    public static function seconds(int $milliseconds): int
    {
        return intdiv($milliseconds, 1000);
    }

    private function add(PuzzleChessEntry $entry, bool $isUndone = false): bool
    {
        if ($entry->type->isAllowedIn($this->state) === false) {
            return false;
        }

        if ($entry->type->endsAStretch() && $this->addTime($entry) === false) {
            return false;
        }

        if ($isUndone) {
            return true;
        }

        switch ($entry->type) {
            case PuzzleChessEntryType::Start:
                if ($entry->side !== 0 && $entry->side !== 1) {
                    return false;
                }

                $this->turn = $entry->side;
                $this->state = PuzzleChessState::Running;
                break;

            case PuzzleChessEntryType::Turn:
                if ($entry->side === null || $entry->side !== $this->turn) {
                    return false;
                }

                $this->pieces[$this->turn]++;
                $this->turn = 1 - $this->turn;
                break;

            case PuzzleChessEntryType::Pause:
                $this->state = PuzzleChessState::Paused;
                break;

            case PuzzleChessEntryType::Go:
                $this->state = PuzzleChessState::Running;
                break;

            case PuzzleChessEntryType::Out:
                $this->out ??= $this->turn;
                $this->state = PuzzleChessState::Out;
                break;

            case PuzzleChessEntryType::NoLimit:
                $this->limits = [null, null];
                $this->state = PuzzleChessState::Running;
                break;

            case PuzzleChessEntryType::Finish:
                $this->pieces[(int) $this->turn]++;
                $this->state = PuzzleChessState::Finished;
                break;

            case PuzzleChessEntryType::Drop:
                $this->state = PuzzleChessState::Dropped;
                break;

            case PuzzleChessEntryType::Alone:
                $this->alone = $entry->by;
                break;

            case PuzzleChessEntryType::Back:
                return false;
        }

        return true;
    }

    private function addTime(PuzzleChessEntry $entry): bool
    {
        if ($entry->tookMs === null || $entry->tookMs < 0 || $this->turn === null) {
            return false;
        }

        $limit = $this->limits[$this->turn];
        $left = $limit === null ? null : $limit - $this->used[$this->turn];

        // At zero the entry is "out", never a turn or a pause
        if ($entry->type === PuzzleChessEntryType::Out ? $entry->tookMs !== $left : $left !== null && $entry->tookMs >= $left) {
            return false;
        }

        $this->used[$this->turn] += $entry->tookMs;

        return true;
    }

    /**
     * @param list<array{step: int, entry: PuzzleChessEntry, isUndone: bool}> $kept
     */
    private static function lastTurnIn(array $kept): null|int
    {
        return array_find_key(array_reverse($kept, true), static fn (array $one): bool => $one['entry']->type === PuzzleChessEntryType::Turn && $one['isUndone'] === false);
    }
}
