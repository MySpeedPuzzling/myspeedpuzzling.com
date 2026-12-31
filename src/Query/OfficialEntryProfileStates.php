<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\EditionRoundPuzzle;
use SpeedPuzzling\Web\Results\PublishedEntryPuzzle;
use SpeedPuzzling\Web\Results\PublishedRoundEntrant;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Results\RoundEntriesOfViewer;
use SpeedPuzzling\Web\Results\ViewerTimeInRound;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\OfficialEntryProfileState;
use SpeedPuzzling\Web\Value\SolvingTime;

/**
 * "Add to my profile": what an official entry (or one puzzle of a `pick` round's entry) offers the signed-in viewer -
 * the one rule of the round page and the add form's pre-fill (GetPublishedRoundResults) and of the player's own list of
 * an event's times (OwnOfficialTimes), so no two of them ever disagree
 * (docs/features/competitions-management/official-results.md "Add to my profile").
 *
 * One statement for any number of rounds, and only when a row of theirs could offer something.
 */
readonly final class OfficialEntryProfileStates
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * @param list<RoundEntriesOfViewer> $rounds published ones - a `pick` round's entries with their chips
     * @return list<RoundEntriesOfViewer> the same, in the same order, with the states
     */
    public function of(array $rounds, string $viewerPlayerId): array
    {
        $viewerPlayerId = strtolower($viewerPlayerId);
        $asked = [];

        foreach ($rounds as $index => $round) {
            if (self::mayOffer($round)) {
                $asked[$index] = strtolower($round->round->id);
            }
        }

        $times = $this->timesInRounds(array_values($asked), $viewerPlayerId);

        foreach ($asked as $index => $roundId) {
            $round = $rounds[$index];
            $viewer = self::viewer($round);
            $timesInRound = $times[$roundId] ?? [];

            if ($round->round->isPick()) {
                $rounds[$index] = $round->with(self::withPuzzleProfileStates($round->entries, $round->round, $timesInRound, $viewer));

                continue;
            }

            [$entries, $linkableTimeIds] = self::withProfileStates($round->entries, $timesInRound, $viewer, $round->round->minutesLimit !== null);
            $rounds[$index] = $round->with($entries, $linkableTimeIds);
        }

        return array_values($rounds);
    }

    /**
     * The round's one puzzle, once the viewer sees it - its piece count is the round's
     */
    public static function onlyPuzzle(EditionRoundDetail $round, int $roundPuzzlesCount): null|EditionRoundPuzzle
    {
        return $roundPuzzlesCount === 1 && count($round->puzzles) === 1 ? array_values($round->puzzles)[0] : null;
    }

    /**
     * The puzzle a round's result is logged on - null for a round of several puzzles, and while its picture is hidden
     */
    public static function profilePuzzleId(EditionRoundDetail $round, int $roundPuzzlesCount): null|string
    {
        $onlyPuzzle = self::onlyPuzzle($round, $roundPuzzlesCount);

        return $onlyPuzzle !== null && $onlyPuzzle->imageHidden === false ? $onlyPuzzle->puzzleId : null;
    }

    private static function mayOffer(RoundEntriesOfViewer $round): bool
    {
        $viewer = self::viewer($round);
        $roundHasTimeLimit = $round->round->minutesLimit !== null;

        if ($round->round->isPick()) {
            return array_any(
                $round->entries,
                static fn (PublishedRoundEntry $entry): bool => self::offersPuzzles($entry, $viewer, $round->round->puzzlesToSolve ?? 0, $roundHasTimeLimit),
            );
        }

        return self::profilePuzzleId($round->round, $round->view->roundPuzzlesCount) !== null
            && self::candidates($round->entries, $viewer, $roundHasTimeLimit) !== [];
    }

    /**
     * @return array{has_entry: bool, name: null|string, country: null|string}
     */
    private static function viewer(RoundEntriesOfViewer $round): array
    {
        return [
            'has_entry' => $round->view->viewerHasEntry,
            'name' => $round->view->viewerName,
            'country' => $round->view->viewerCountry,
        ];
    }

    /**
     * A shared puzzle (docs/features/competitions-management/shared-puzzles-and-divisions.md §2.4 row 15): the viewer has
     * no time in this round, but one on its puzzle in this event and category that no round holds yet (the rule could
     * not tell which round it belongs to) - the rows that would offer "Add to my profile" offer "This is my time - link
     * it to <round>" instead (OfficialEntryProfileState::LinkToRound): a second "Add to my profile" would save the
     * same solve twice - only on a row whose result the time has (its seconds, or the pieces placed of an unfinished
     * one); any other row keeps "Add to my profile" (never link another round's solve).
     *
     * @param list<PublishedRoundEntry> $entries
     * @param list<ViewerTimeInRound> $times
     * @param array{has_entry: bool, name: null|string, country: null|string} $viewer
     * @return array{list<PublishedRoundEntry>, array<string, string>} the entries, and per row (entry ref) the viewer's
     *     time its LinkToRound links
     */
    private static function withProfileStates(array $entries, array $times, array $viewer, bool $roundHasTimeLimit): array
    {
        $candidates = self::candidates($entries, $viewer, $roundHasTimeLimit);
        $shownInRound = array_values(array_filter($times, static fn (ViewerTimeInRound $time): bool => $time->inRound && $time->waiting === false));

        if ($shownInRound === []) {
            $linkable = [];

            $entries = array_map(static function (PublishedRoundEntry $entry) use ($candidates, $times, &$linkable): PublishedRoundEntry {
                if (in_array($entry, $candidates, true) === false) {
                    return $entry;
                }

                // Only a time whose result is this row's (its seconds, or the pieces placed of an unfinished one) - never
                // another round's solve; any other row keeps "Add to my profile"
                foreach ($times as $time) {
                    if ($time->waiting === false && $time->hasResultOf($entry->result)) {
                        $linkable[$entry->ref->toString()] = $time->timeId;

                        return $entry->withProfileState(OfficialEntryProfileState::LinkToRound);
                    }
                }

                return $entry->withProfileState(self::offerUnlessWaiting($times, $entry, $entry->result->seconds, $entry->result->piecesPlaced));
            }, $entries);

            return [$entries, $linkable];
        }

        return [array_map(static function (PublishedRoundEntry $entry) use ($candidates, $shownInRound): PublishedRoundEntry {
            if (in_array($entry, $candidates, true) === false) {
                return $entry;
            }

            // The viewer's own entry is the one on their profile, whatever their result says - an unfinished one is their
            // result of the round too, a second one is never offered beside it. Of the entries nobody is linked to, the one
            // whose result the viewer logged (its time, or the pieces placed) - the rest offer nothing any more
            if ($entry->isViewers || array_any($shownInRound, static fn (ViewerTimeInRound $time): bool => $time->hasResultOf($entry->result))) {
                return $entry->withProfileState(OfficialEntryProfileState::OnProfile);
            }

            return $entry;
        }, $entries), []];
    }

    /**
     * What a row offers a viewer with no shown result of the round: "Add to my profile", unless their own result of it
     * waits to be shown ("Don't show this result yet", docs/features/hidden-results.md) - adding it again would save the
     * same solve twice. Saved for this very round it is the viewer's own entry's, whatever it says (as a shown result of
     * the round is), and nobody else's row is offered any more; one no round holds is only the row's with its result.
     *
     * @param list<ViewerTimeInRound> $times on the row's puzzle
     */
    private static function offerUnlessWaiting(array $times, PublishedRoundEntry $entry, null|int $seconds, null|int $piecesPlaced): null|OfficialEntryProfileState
    {
        $waiting = array_filter($times, static fn (ViewerTimeInRound $time): bool => $time->waiting);
        $ofRound = array_filter($waiting, static fn (ViewerTimeInRound $time): bool => $time->inRound);

        if (($ofRound !== [] && $entry->isViewers) || array_any($waiting, static fn (ViewerTimeInRound $time): bool => $time->has($seconds, $piecesPlaced))) {
            return OfficialEntryProfileState::Waiting;
        }

        return $ofRound === [] ? OfficialEntryProfileState::Offer : null;
    }

    /**
     * "Add to my profile" per chosen puzzle of a `pick` round (A-round-formats.md §2.7) for the viewer's entry - or an
     * unlinked one that may be theirs (the same rule as a one-puzzle round). A puzzle offers its own time
     * (PublishedRoundEntry::puzzleProfileTime()); it says "On your profile" once the viewer has a time on that puzzle in
     * the round (an unfinished one too) - on an unlinked entry only the result that entry's puzzle has.
     *
     * @param list<PublishedRoundEntry> $entries
     * @param list<ViewerTimeInRound> $times
     * @param array{has_entry: bool, name: null|string, country: null|string} $viewer
     * @return list<PublishedRoundEntry>
     */
    private static function withPuzzleProfileStates(array $entries, EditionRoundDetail $round, array $times, array $viewer): array
    {
        $toSolve = $round->puzzlesToSolve ?? 0;
        $roundHasTimeLimit = $round->minutesLimit !== null;

        // Times in the round and waiting ones only - a pick round offers no link of an unlinked time (one puzzle at a time
        // is added)
        $viewerTimes = array_values(array_filter(
            $times,
            static fn (ViewerTimeInRound $time): bool => $time->inRound || $time->waiting,
        ));

        return array_map(static function (PublishedRoundEntry $entry) use ($viewer, $viewerTimes, $toSolve, $roundHasTimeLimit): PublishedRoundEntry {
            if (self::offersPuzzles($entry, $viewer, $toSolve, $roundHasTimeLimit) === false) {
                return $entry;
            }

            return $entry->withPuzzleChips(array_map(static function (PublishedEntryPuzzle $chip) use ($entry, $viewerTimes, $toSolve, $roundHasTimeLimit): PublishedEntryPuzzle {
                $time = $entry->puzzleProfileTime($chip, $toSolve, $roundHasTimeLimit);

                if ($time === null) {
                    return $chip;
                }

                $onPuzzle = array_values(array_filter(
                    $viewerTimes,
                    static fn (ViewerTimeInRound $viewerTime): bool => $viewerTime->puzzleId === $chip->profilePuzzleId(),
                ));
                $shown = array_filter($onPuzzle, static fn (ViewerTimeInRound $viewerTime): bool => $viewerTime->waiting === false);

                if ($shown === []) {
                    return $chip->withProfileState(self::offerUnlessWaiting($onPuzzle, $entry, $time['seconds'], $time['piecesPlaced']));
                }

                if ($entry->isViewers || array_any($shown, static fn (ViewerTimeInRound $viewerTime): bool => $viewerTime->has($time['seconds'], $time['piecesPlaced']))) {
                    return $chip->withProfileState(OfficialEntryProfileState::OnProfile);
                }

                return $chip;
            }, $entry->puzzleChips));
        }, $entries);
    }

    /**
     * The entries of a one-puzzle round that may be the viewer's: a finished one, or one that did not finish within the
     * round's time limit - a round with a limit only, the only one an unfinished result can be recorded against
     * (docs/features/competitions-management/unfinished-results-plan.md "Refined 2026-11-16" rule 8)
     *
     * @param list<PublishedRoundEntry> $entries
     * @param array{has_entry: bool, name: null|string, country: null|string} $viewer
     * @return array<int, PublishedRoundEntry>
     */
    private static function candidates(array $entries, array $viewer, bool $roundHasTimeLimit): array
    {
        return array_filter(
            $entries,
            static fn (PublishedRoundEntry $entry): bool => ($entry->result->isFinished() || ($roundHasTimeLimit && $entry->result->isUnfinished()))
                && self::mayBeViewers($entry, $viewer),
        );
    }

    /**
     * An entry of a `pick` round that may be the viewer's, with a puzzle whose own time can be added
     *
     * @param array{has_entry: bool, name: null|string, country: null|string} $viewer
     */
    private static function offersPuzzles(PublishedRoundEntry $entry, array $viewer, int $toSolve, bool $roundHasTimeLimit): bool
    {
        return self::mayBeViewers($entry, $viewer) && array_any(
            $entry->puzzleChips,
            static fn (PublishedEntryPuzzle $chip): bool => $entry->puzzleProfileTime($chip, $toSolve, $roundHasTimeLimit) !== null,
        );
    }

    /**
     * The organiser linked the viewer to an entry of the round (ranked or not): that one is theirs. Otherwise an entry
     * nobody is linked to with a person of the viewer's name may be - and a pair/team the organiser typed by its name
     * only (no member names to tell whose it is; without a name either it is offered to nobody) - never everybody's unlinked row for every visitor.
     *
     * A pair/team result played with somebody missing or with a substitute (official-results.md "Who played") is
     * nobody's to add: it does not say which of the people listed played, and the missing one must never get it offered
     * as their own. Whoever played adds their time themselves.
     *
     * @param array{has_entry: bool, name: null|string, country: null|string} $viewer
     */
    private static function mayBeViewers(PublishedRoundEntry $entry, array $viewer): bool
    {
        if ($entry->lineUp !== null) {
            return false;
        }

        return $entry->isViewers || (
            $viewer['has_entry'] === false
            && $entry->hasLinkedPlayer() === false
            && (($entry->isTeam && $entry->entrants === [] && $entry->teamName !== null) || self::hasViewersName($entry, $viewer))
        );
    }

    /**
     * Every time the viewer has in each round - their own or one they took part in - with its puzzle, and (`inRound`
     * false) every one of theirs on a puzzle of the round in its event and category that no round holds (a puzzle
     * several rounds share whose round the rule could not tell - shared-puzzles-and-divisions.md §2.4 row 15), latest
     * first. A time without seconds (unfinished) counts as one too, so seconds may be null.
     *
     * With them (`waiting`) the ones that wait to be shown ("Don't show this result yet") on a puzzle of the round: saved
     * for this round, or for no round with this event or none, by as many people as the round's category says. The
     * viewer's own and a partner's with them in it, as their "Hidden for now" block lists them (GetHiddenResults: a
     * tracker they block is left out). Only the viewer themselves ever reads anything of it. None at an online event: its
     * pages stay as they are until the events of February 2027 are over (docs/TODO.md).
     *
     * @param list<string> $roundIds
     * @return array<string, list<ViewerTimeInRound>> per round id
     */
    private function timesInRounds(array $roundIds, string $viewerPlayerId): array
    {
        if ($roundIds === []) {
            return [];
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('waiting.player_id');
        $isOnline = EventIsOnline::sql('viewer_event', 'viewer_series');

        /** @var list<array{round_id: string, id: string, puzzle_id: string, seconds_to_solve: null|int|string, pieces_placed: null|int|string, in_round: bool, waiting: bool, waiting_time: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH viewer_round AS (
    SELECT competition_round.id, competition_round.competition_id, competition_round.category, {$isOnline} AS is_online
    FROM competition_round
    INNER JOIN competition viewer_event ON viewer_event.id = competition_round.competition_id
    LEFT JOIN competition_series viewer_series ON viewer_series.id = viewer_event.series_id
    WHERE competition_round.id IN (:roundIds)
)
SELECT viewer_round.id AS round_id, pst.id, pst.puzzle_id, pst.seconds_to_solve, pst.pieces_placed, pst.competition_round_id IS NOT NULL AS in_round,
    false AS waiting, NULL::text AS waiting_time, pst.tracked_at AS saved_at
FROM viewer_round
INNER JOIN puzzle_solving_time pst ON (
    pst.competition_round_id = viewer_round.id
    OR (
        pst.competition_round_id IS NULL
        AND pst.competition_id = viewer_round.competition_id
        AND pst.puzzling_type = viewer_round.category
        AND pst.puzzle_id IN (SELECT viewer_round_puzzle.puzzle_id FROM competition_round_puzzle viewer_round_puzzle WHERE viewer_round_puzzle.round_id = viewer_round.id)
    )
)
WHERE pst.player_id = :viewerId
    OR (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:viewerId AS UUID)))
UNION ALL
SELECT viewer_round.id, waiting.id, waiting.puzzle_id, NULL, (waiting.payload ->> 'pieces_placed')::int, waiting.payload ->> 'round_id' IS NOT NULL,
    true, waiting.payload ->> 'time', waiting.created_at
FROM hidden_result waiting
INNER JOIN viewer_round ON viewer_round.is_online = false
WHERE (waiting.player_id = :viewerId OR waiting.member_player_ids @> jsonb_build_array(CAST(:viewerId AS text)))
    {$notHidden}
    AND waiting.puzzle_id IN (SELECT viewer_round_puzzle.puzzle_id FROM competition_round_puzzle viewer_round_puzzle WHERE viewer_round_puzzle.round_id = viewer_round.id)
    AND CASE
        WHEN waiting.payload ->> 'round_id' IS NOT NULL THEN lower(waiting.payload ->> 'round_id') = viewer_round.id::text
        ELSE lower(COALESCE(waiting.payload ->> 'competition_id', viewer_round.competition_id::text)) = viewer_round.competition_id::text
            AND viewer_round.category = CASE CASE WHEN jsonb_typeof(waiting.payload -> 'group_players') = 'array' THEN jsonb_array_length(waiting.payload -> 'group_players') ELSE 0 END WHEN 0 THEN 'solo' WHEN 1 THEN 'duo' ELSE 'team' END
    END
ORDER BY saved_at DESC, id DESC
SQL,
            ['roundIds' => $roundIds, 'viewerId' => $viewerPlayerId],
            ['roundIds' => ArrayParameterType::STRING],
        );

        $times = [];

        foreach ($rows as $row) {
            $times[strtolower($row['round_id'])][] = new ViewerTimeInRound(
                timeId: strtolower($row['id']),
                puzzleId: strtolower($row['puzzle_id']),
                // A waiting unfinished result's time is the total they needed afterwards - its result is the pieces placed
                seconds: $row['waiting']
                    ? ($row['pieces_placed'] === null ? SolvingTime::fromUserInput($row['waiting_time'])->seconds : null)
                    : ($row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null),
                piecesPlaced: $row['pieces_placed'] !== null ? (int) $row['pieces_placed'] : null,
                inRound: $row['in_round'],
                waiting: $row['waiting'],
            );
        }

        return $times;
    }

    /**
     * A person of an unlinked row - the one of a solo row, any member of a pair/team - has the viewer's name, spelled
     * the way the participant import compares names (ParticipantNameKey), and no other country.
     *
     * @param array{has_entry: bool, name: null|string, country: null|string} $viewer
     */
    private static function hasViewersName(PublishedRoundEntry $entry, array $viewer): bool
    {
        if ($viewer['name'] === null || trim($viewer['name']) === '') {
            return false;
        }

        $viewerKey = ParticipantNameKey::of($viewer['name']);
        $viewerCountry = CountryCode::fromCode($viewer['country']);

        return array_any(
            $entry->entrants,
            static fn (PublishedRoundEntrant $entrant): bool => $entrant->isNameHidden === false
                && ParticipantNameKey::of($entrant->recordedName) === $viewerKey
                && ($entrant->playerCountry === null || $viewerCountry === null || $entrant->playerCountry === $viewerCountry),
        );
    }
}
