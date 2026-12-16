<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeaguePuzzleSetItem;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\SetLeaguePuzzleSets;
use SpeedPuzzling\Web\Query\GetLeagueNightPuzzleIds;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeaguePuzzleSetItemRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Checks every entry first, then keeps the rows that stay (changed in place - Doctrine inserts before it deletes),
 * adds the new ones and deletes the rest.
 */
#[AsMessageHandler]
readonly final class SetLeaguePuzzleSetsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeaguePuzzleSetItemRepository $leaguePuzzleSetItemRepository,
        private GetLeagueNightPuzzleIds $getLeagueNightPuzzleIds,
        private PuzzleRepository $puzzleRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws PuzzleNotFound
     */
    public function __invoke(SetLeaguePuzzleSets $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $divisions = [];

        foreach ($this->leagueDivisionRepository->ofLeague($league) as $division) {
            $divisions[$division->id->toString()] = $division;
        }

        $rows = [];
        $known = array_fill_keys($this->getLeagueNightPuzzleIds->ofLeague($league->id->toString()), true);

        foreach ($this->leaguePuzzleSetItemRepository->ofLeague($league) as $row) {
            $rows[($row->leagueDivision?->id->toString() ?? '') . '|' . $row->puzzle->id->toString()] = $row;
            $known[$row->puzzle->id->toString()] = true;
        }

        $wanted = [];
        $perSet = [];

        foreach ($message->entries as $index => $entry) {
            $divisionId = $entry->divisionId !== null ? strtolower($entry->divisionId) : null;
            $puzzleId = strtolower($entry->puzzleId);
            $setKey = $divisionId ?? '';
            $key = $setKey . '|' . $puzzleId;
            $field = sprintf('entries[%d]', $index);

            if ($divisionId !== null && !isset($divisions[$divisionId])) {
                throw new LeagueInputRefused($field . '.divisionId', LeagueInputRefused::UNKNOWN);
            }

            // One set for everybody or one per division - never both
            if (($divisionId === null) !== ($message->entries[0]->divisionId === null)) {
                throw new LeagueInputRefused($field . '.divisionId', LeagueInputRefused::DIVISION_REQUIRED);
            }

            if (!isset($known[$puzzleId])) {
                throw new LeagueInputRefused($field . '.puzzleId', LeagueInputRefused::UNKNOWN);
            }

            if (isset($wanted[$key])) {
                throw new LeagueInputRefused($field, LeagueInputRefused::DUPLICATE);
            }

            if ($entry->copies < 1 || $entry->copies > LeaguePuzzleSetItem::MAX_COPIES) {
                throw new LeagueInputRefused($field . '.copies', LeagueInputRefused::OUT_OF_RANGE);
            }

            $perSet[$setKey] = ($perSet[$setKey] ?? 0) + 1;

            if ($perSet[$setKey] > LeaguePuzzleSetItem::MAX_PUZZLES) {
                throw new LeagueInputRefused('entries', LeagueInputRefused::TOO_MANY);
            }

            $wanted[$key] = [
                $divisionId !== null ? $divisions[$divisionId] : null,
                isset($rows[$key]) ? null : $this->puzzleRepository->get($puzzleId),
                $entry->copies,
                $perSet[$setKey],
            ];
        }

        foreach ($rows as $key => $row) {
            if (!isset($wanted[$key])) {
                $this->leaguePuzzleSetItemRepository->delete($row);
            }
        }

        foreach ($wanted as $key => [$division, $puzzle, $copies, $position]) {
            if ($puzzle !== null) {
                $this->leaguePuzzleSetItemRepository->save(new LeaguePuzzleSetItem(Uuid::uuid7(), $league, $division, $puzzle, $copies, $position));
            } else {
                $rows[$key]->change($copies, $position);
            }
        }
    }
}
