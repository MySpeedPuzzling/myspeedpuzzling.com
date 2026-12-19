<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Value\League\LeagueDivisionPuzzleChoice;
use SpeedPuzzling\Web\Value\League\LeagueEntrantFromEntry;
use SpeedPuzzling\Web\Value\League\LeagueEntrantUpsert;
use SpeedPuzzling\Web\Value\League\LeagueNamedItem;
use SpeedPuzzling\Web\Value\League\LeaguePlannedPuzzleChoice;
use SpeedPuzzling\Web\Value\League\LeaguePuzzleSetEntry;
use SpeedPuzzling\Web\Value\League\LeagueRoundToAdd;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use SpeedPuzzling\Web\Value\League\LeagueWeekSetting;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * The lists in the league endpoints' bodies (docs/features/internal-api.md "Leagues") read into the league messages'
 * own inputs - shape only (types, ids, unknown keys, sizes the column holds); what the league takes is the handlers'
 * call (their refusals: LeagueApiRefusal). A wrong shape is a 400 with `errors` naming the item (`weeks[2].rounds[0].
 * roundId`), like InternalApiInput.
 */
final class LeagueApiBody
{
    /** One list in a body - above any league's own limit, so the handler's `too_many` decides */
    public const int MAX_ITEMS = 2000;

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>>
     *
     * @throws InternalApiInvalidInput
     */
    public static function objects(array $body, string $field, bool $required = true): array
    {
        $value = $body[$field] ?? null;

        if ($value === null && $required === false) {
            return [];
        }

        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_ITEMS) {
            throw new InternalApiInvalidInput([$field => sprintf('must be a list of objects (at most %d).', self::MAX_ITEMS)]);
        }

        $items = [];

        foreach ($value as $index => $item) {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                throw new InternalApiInvalidInput([sprintf('%s[%d]', $field, $index) => 'must be an object.']);
            }

            /** @var array<string, mixed> $item */
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Divisions or sides: `[{"id"?, "name"}]` - an `id` keeps that one (renamed, moved), no id = a new one.
     *
     * @param array<string, mixed> $body
     *
     * @return list<LeagueNamedItem>
     *
     * @throws InternalApiInvalidInput
     */
    public static function namedItems(array $body, string $field): array
    {
        $items = [];

        foreach (self::objects($body, $field) as $index => $item) {
            $input = self::item($item, ['id', 'name', 'shortName']);
            // A division's mark (moving-divisions.md Part 1): left out = kept, null or "" = none
            $shortName = $input->has('shortName') ? $input->string('shortName') : false;
            $items[] = new LeagueNamedItem($input->id('id'), $input->string('name', required: true) ?? '', $shortName);
            self::throwIfInvalid($input, sprintf('%s[%d]', $field, $index));
        }

        return $items;
    }

    /**
     * SetLeagueWeeks' whole list: `[{"id"?, "name"?, "startsOn"?, "counts"?, "rounds": [{"roundId", "divisionId"?,
     * "makeUp"?, "place"?, "sideId"?}]}]`. A night that leaves out `place` / `sideId` keeps what it has (`$kept`, by
     * round and division) - a client that does not know them never erases them; `null` clears.
     *
     * @param array<string, mixed> $body
     * @param array<string, array{place: null|string, sideId: null|string}> $kept "roundId|divisionId" (lower case) => stored
     *
     * @return list<LeagueWeekSetting>
     *
     * @throws InternalApiInvalidInput
     */
    public static function weeks(array $body, array $kept = []): array
    {
        $weeks = [];

        foreach (self::objects($body, 'weeks') as $index => $week) {
            $prefix = sprintf('weeks[%d]', $index);
            $input = self::item($week, ['id', 'name', 'startsOn', 'counts', 'rounds']);
            $startsOn = $input->date('startsOn');
            $id = $input->id('id');
            $name = $input->string('name', maxLength: 80);
            $counts = $input->bool('counts') ?? true;
            self::throwIfInvalid($input, $prefix);

            $rounds = [];

            foreach (self::objects($week, 'rounds', required: false) as $roundIndex => $round) {
                $rounds[] = self::weekRound($round, sprintf('%s.rounds[%d]', $prefix, $roundIndex), $kept);
            }

            $weeks[] = new LeagueWeekSetting(id: $id, name: $name, startsOn: $startsOn instanceof DateTimeImmutable ? $startsOn : null, counts: $counts, rounds: $rounds);
        }

        return $weeks;
    }

    /**
     * The stored place and side of each mapped night, keyed as weeks() looks them up
     *
     * @param list<LeagueWeekSetting> $settings
     *
     * @return array<string, array{place: null|string, sideId: null|string}>
     */
    public static function keptPlaces(array $settings): array
    {
        $kept = [];

        foreach ($settings as $week) {
            foreach ($week->rounds as $round) {
                $kept[self::nightKey($round->roundId, $round->leagueDivisionId)] = ['place' => $round->placeName(), 'sideId' => $round->sideId];
            }
        }

        return $kept;
    }

    private static function nightKey(string $roundId, null|string $divisionId): string
    {
        return strtolower($roundId) . '|' . strtolower((string) $divisionId);
    }

    /**
     * AddRoundsToLeague: `[{"roundId", "divisionId"?, "makeUp"?, "weekId"?, "place"?, "sideId"?}]` - no week = by puzzle (an earlier week's = its make-up; the same puzzles in three or more weeks = no make-ups), then by date.
     *
     * @param array<string, mixed> $body
     *
     * @return list<LeagueRoundToAdd>
     *
     * @throws InternalApiInvalidInput
     */
    public static function roundsToAdd(array $body): array
    {
        $rounds = [];

        foreach (self::objects($body, 'rounds') as $index => $item) {
            $prefix = sprintf('rounds[%d]', $index);
            $input = self::item($item, ['roundId', 'divisionId', 'makeUp', 'weekId', 'place', 'sideId']);
            $weekId = $input->id('weekId');
            self::throwIfInvalid($input, $prefix);
            unset($item['weekId']);
            $rounds[] = new LeagueRoundToAdd(self::weekRound($item, $prefix), $weekId);
        }

        return $rounds;
    }

    /**
     * UpsertLeagueEntrants: `[{"tickets": [...], "name", "divisionId"?, "groupId"?}]`.
     *
     * @param array<string, mixed> $body
     *
     * @return list<LeagueEntrantUpsert>
     *
     * @throws InternalApiInvalidInput
     */
    public static function entrantUpserts(array $body): array
    {
        $entrants = [];

        foreach (self::objects($body, 'entrants') as $index => $item) {
            $prefix = sprintf('entrants[%d]', $index);
            $input = self::item($item, ['tickets', 'name', 'divisionId', 'groupId']);
            $tickets = $input->stringList('tickets') ?? [];

            if ($tickets === [] && $input->hasError('tickets') === false) {
                $input->addError('tickets', 'needs at least one ticket - a team without one is added by POST …/entrants.');
            }

            $entrant = new LeagueEntrantUpsert($tickets, $input->string('name', required: true) ?? '', $input->id('divisionId'), $input->id('groupId'));
            self::throwIfInvalid($input, $prefix);
            $entrants[] = $entrant;
        }

        return $entrants;
    }

    /**
     * AddLeagueEntrantsFromEntries: `[{"entry", "name", "divisionId"?, "groupId"?}]` - a new team id each (UUIDv7).
     *
     * @param array<string, mixed> $body
     *
     * @return list<LeagueEntrantFromEntry>
     *
     * @throws InternalApiInvalidInput
     */
    public static function entrantsFromEntries(array $body): array
    {
        $teams = [];

        foreach (self::objects($body, 'teams') as $index => $item) {
            $prefix = sprintf('teams[%d]', $index);
            $input = self::item($item, ['entry', 'name', 'divisionId', 'groupId']);
            $entry = RoundEntryRef::tryFromString($item['entry'] ?? null);

            if ($entry === null) {
                $input->addError('entry', 'must be an entry: "participant_round:<id>" or "team:<id>".');
            }

            $name = $input->string('name', required: true);
            $divisionId = $input->id('divisionId');
            $groupId = $input->id('groupId');
            self::throwIfInvalid($input, $prefix);
            assert($entry !== null);
            $teams[] = new LeagueEntrantFromEntry(entrantId: Uuid::uuid7(), entry: $entry, name: (string) $name, divisionId: $divisionId, groupId: $groupId);
        }

        return $teams;
    }

    /**
     * A round entry: `participant_round:<id>` or `team:<id>` (as the organiser view's `unlinked[].entry` names it).
     *
     * @throws InternalApiInvalidInput
     */
    public static function entry(mixed $value, string $field): RoundEntryRef
    {
        return RoundEntryRef::tryFromString($value)
            ?? throw new InternalApiInvalidInput([$field => 'must be an entry: "participant_round:<id>" or "team:<id>".']);
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, array{place: null|string, sideId: null|string}> $kept
     *
     * @throws InternalApiInvalidInput
     */
    private static function weekRound(array $item, string $prefix, array $kept = []): LeagueWeekRoundSetting
    {
        $input = self::item($item, ['roundId', 'divisionId', 'makeUp', 'place', 'sideId']);
        $roundId = $input->id('roundId', required: true) ?? '';
        $divisionId = $input->id('divisionId');
        $stored = $kept[self::nightKey($roundId, $divisionId)] ?? ['place' => null, 'sideId' => null];
        $place = $input->has('place') ? $input->string('place', maxLength: LeagueWeekRound::PLACE_MAX_LENGTH) : $stored['place'];
        $sideId = $input->has('sideId') ? $input->id('sideId') : $stored['sideId'];
        $round = new LeagueWeekRoundSetting($roundId, $divisionId, $input->bool('makeUp') ?? false, place: $place, sideId: $sideId);
        self::throwIfInvalid($input, $prefix);

        return $round;
    }

    /**
     * "Puzzles this season" choices: `[{"divisionId", "puzzleId", "shown": true|false|null}]` - null (or left out) = back
     * to automatic.
     *
     * @param array<string, mixed> $body
     *
     * @return list<LeagueDivisionPuzzleChoice>
     *
     * @throws InternalApiInvalidInput
     */
    public static function divisionPuzzleChoices(array $body): array
    {
        $choices = [];

        foreach (self::objects($body, 'choices', required: false) as $index => $item) {
            $input = self::item($item, ['divisionId', 'puzzleId', 'shown']);
            $divisionId = $input->id('divisionId', required: true);
            $puzzleId = $input->id('puzzleId', required: true);
            $shown = $input->bool('shown');
            self::throwIfInvalid($input, sprintf('choices[%d]', $index));
            $choices[] = new LeagueDivisionPuzzleChoice((string) $divisionId, (string) $puzzleId, $shown);
        }

        return $choices;
    }

    /**
     * The puzzle plan's sets: `[{"divisionId"?, "puzzleId", "copies"}]` - a puzzle as the plan names it (its key).
     *
     * @param array<string, mixed> $body
     *
     * @return list<LeaguePuzzleSetEntry>
     *
     * @throws InternalApiInvalidInput
     */
    public static function puzzleSetEntries(array $body, LeaguePuzzlePlan $plan): array
    {
        $entries = [];

        foreach (self::objects($body, 'entries') as $index => $item) {
            $input = self::item($item, ['divisionId', 'puzzleId', 'copies']);
            $divisionId = $input->id('divisionId');
            $puzzleId = (string) $input->id('puzzleId', required: true);
            $copies = $input->int('copies', required: true);
            self::throwIfInvalid($input, sprintf('entries[%d]', $index));
            $entries[] = new LeaguePuzzleSetEntry($divisionId, $plan->puzzleIdByKey($puzzleId) ?? $puzzleId, (int) $copies);
        }

        return $entries;
    }

    /**
     * Places of the puzzle plan: `[{"entrantId", "roundId", "puzzleId"}]` - `puzzleId` must be sent, null empties the place.
     *
     * @param array<string, mixed> $body
     *
     * @return list<LeaguePlannedPuzzleChoice>
     *
     * @throws InternalApiInvalidInput
     */
    public static function plannedPuzzleChoices(array $body, LeaguePuzzlePlan $plan): array
    {
        $choices = [];

        foreach (self::objects($body, 'choices') as $index => $item) {
            $input = self::item($item, ['entrantId', 'roundId', 'puzzleId']);
            $entrantId = $input->id('entrantId', required: true);
            $roundId = $input->id('roundId', required: true);
            $puzzleId = $input->id('puzzleId');

            if ($input->has('puzzleId') === false) {
                $input->addError('puzzleId', 'is required - null empties the place.');
            }

            self::throwIfInvalid($input, sprintf('choices[%d]', $index));
            $choices[] = new LeaguePlannedPuzzleChoice((string) $entrantId, (string) $roundId, $puzzleId !== null ? $plan->puzzleIdByKey($puzzleId) ?? $puzzleId : null);
        }

        return $choices;
    }

    /**
     * @param array<string, mixed> $item
     * @param list<string> $fields
     */
    private static function item(array $item, array $fields): InternalApiInput
    {
        return new InternalApiInput($item, $fields);
    }

    /**
     * @throws InternalApiInvalidInput the item's errors, named with their place in the body
     */
    private static function throwIfInvalid(InternalApiInput $input, string $prefix): void
    {
        try {
            $input->throwIfInvalid();
        } catch (InternalApiInvalidInput $invalid) {
            $errors = [];

            foreach ($invalid->errors as $field => $error) {
                $errors[$prefix . '.' . $field] = $error;
            }

            throw new InternalApiInvalidInput($errors);
        }
    }
}
