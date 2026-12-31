<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\RoundResults;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\PuzzlingTeam;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetPublishedRoundResults;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\OfficialEntryTime;
use SpeedPuzzling\Web\Results\PublishedRoundEntrant;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\OfficialEntryProfileState;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\PuzzlersGroup;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\TeamComposition;

/**
 * "Add to my profile" of a round's published official results (docs/features/competitions-management/official-results.md):
 * the add-time form's `?official_entry=<participant_round|team>:<id>` read back on the server. The entry fills the form
 * in only when the round page offers exactly that to this viewer right now (GetPublishedRoundResults decides it for
 * both) - anything else is ignored silently, like an unknown `?competition=`.
 *
 * A `pick` round's entry (competition toolkit A5) adds one chosen puzzle at a time: `&round_puzzle=<competition_round_puzzle
 * id>` names it, its time is the one the round page offers for it (PublishedRoundEntry::puzzleProfileTime()).
 *
 * Nothing about the entry is stored: the player saves an ordinary time, and every rule of the add form (first tries,
 * duplicates, secret puzzles, privacy) runs as for any other.
 *
 * A pair/team entry carries the round's category: the form opens in Pair/Team mode with every person the organiser
 * recorded besides the viewer (linked ones by their code, the others as guests) - never as a solo time, also when the
 * organiser recorded a name only or fewer people than the round needs (the form then asks for them).
 *
 * A linked member hidden from the viewer is never filled in by their code (browser verification of PR #136, privacy):
 * a private player the viewer may not see (the round page shows them by the organiser's name only -
 * PrivateProfileAccess) or a player the viewer blocks (HiddenPlayers - blocks are one-directional, so a player who
 * blocks the viewer is filled in as usual: the blocked side must never be able to tell, docs/features/player-blocklist.md)
 * comes as a guest under the organiser's participant name, which the official results show anyway. A guest becomes that player only with their consent
 * (docs/features/pairs-and-teams/README.md, guest links).
 */
readonly final class OfficialEntryTimePrefill
{
    public function __construct(
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private GetEditionRounds $getEditionRounds,
        private GetPublishedRoundResults $getPublishedRoundResults,
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private RoundNames $roundNames,
    ) {
    }

    /**
     * @param null|int $memberChoice `official_member`: in a pair/team nobody is linked to, the position of the member
     *                               the viewer said is them ("Which one are you?")
     * @param null|string $roundPuzzleId `round_puzzle`: in a `pick` round (competition toolkit A5), the chosen puzzle whose
     *                                   time is added - required there, ignored on every other round
     */
    public function forViewer(string $competitionId, string $officialEntry, string $viewerPlayerId, null|string $viewerName, null|int $memberChoice = null, null|string $roundPuzzleId = null): null|OfficialEntryTime
    {
        $ref = RoundEntryRef::tryFromString($officialEntry);

        if ($ref === null || $this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            return null;
        }

        $entryRound = $this->getPublishedRoundResults->roundOfEntry($competitionId, $ref);

        if ($entryRound === null) {
            return null;
        }

        $round = null;
        foreach ($this->getEditionRounds->forCompetition($competitionId) as $candidate) {
            if ($candidate->id === $entryRound['round_id']) {
                $round = $candidate;
                break;
            }
        }

        if ($round === null) {
            return null;
        }

        $results = $this->getPublishedRoundResults->forRound($round, $viewerPlayerId);
        $entry = $results?->entry($ref->toString());

        if ($results === null || $entry === null) {
            return null;
        }

        if ($round->isPick()) {
            // A pick round: one of the puzzles the entry chose, offered on the round page right now - its own time
            // (PublishedRoundEntry::puzzleProfileTime(), the round page's rule)
            $time = $this->pickedPuzzleTime($entry, $round, $roundPuzzleId);

            if ($time === null) {
                return null;
            }

            [$puzzleId, $seconds, $piecesPlaced] = $time;
            // The pace of a pick round's puzzle is never shown on the round page - nothing kept going to take along
            $keptGoingSeconds = null;
        } else {
            if ($results->profilePuzzleId === null || $entry->profileState !== OfficialEntryProfileState::Offer) {
                return null;
            }

            // A time, or the pieces placed when the round's time ran out (a round with a limit - the form opens with "I
            // didn't finish within the time limit" on, docs/features/competitions-management/unfinished-results-plan.md)
            $unfinished = $entry->result->seconds === null && $entry->result->piecesPlaced !== null && $round->minutesLimit !== null;

            if ($entry->result->seconds === null && $unfinished === false) {
                return null;
            }

            [$puzzleId, $seconds, $piecesPlaced] = [$results->profilePuzzleId, $entry->result->seconds, $unfinished ? $entry->result->piecesPlaced : null];
            // Kept going into the extra time (extra-time.md, group 4): the time the round page works its pace out over
            $keptGoingSeconds = $unfinished ? $results->keptGoingSecondsOf($entry) : null;
        }

        $category = $entry->isTeam ? $round->category : RoundCategory::Solo;
        [$groupPlayers, $memberChoices] = $entry->isTeam
            ? $this->coPuzzlers($entry, strtolower($viewerPlayerId), $viewerName, $memberChoice)
            : [[], []];

        return new OfficialEntryTime(
            puzzleId: $puzzleId,
            seconds: $seconds,
            piecesPlaced: $piecesPlaced,
            finishedAt: self::roundDay($round),
            groupPlayers: $groupPlayers,
            teamName: $entry->isTeam ? $this->teamNameTheFormMaySet($entry, $groupPlayers, $viewerPlayerId) : null,
            roundName: $this->roundNames->shown($round->name, $round->generatedName),
            competitionName: $entryRound['competition_name'],
            // A pair/team row of a round whose category says solo cannot exist - but never a solo form for a team row
            category: $entry->isTeam && $category === RoundCategory::Solo ? RoundCategory::Team : $category,
            memberChoices: $memberChoices,
            roundId: $round->id,
            keptGoingSeconds: $keptGoingSeconds,
        );
    }

    /**
     * The puzzle of a pick round's entry the link names, when the round page offers adding it to this viewer: its
     * catalogue id, its time (null for an unfinished pick-one result) and the pieces placed of such a result.
     *
     * @return null|array{string, null|int, null|int}
     */
    private function pickedPuzzleTime(PublishedRoundEntry $entry, EditionRoundDetail $round, null|string $roundPuzzleId): null|array
    {
        if ($roundPuzzleId === null) {
            return null;
        }

        foreach ($entry->puzzleChips as $chip) {
            if ($chip->roundPuzzleId !== strtolower($roundPuzzleId) || $chip->profileState !== OfficialEntryProfileState::Offer) {
                continue;
            }

            $time = $entry->puzzleProfileTime($chip, $round->puzzlesToSolve ?? 0, $round->minutesLimit !== null);
            $puzzleId = $chip->profilePuzzleId();

            if ($time === null || $puzzleId === null || ($time['seconds'] === null && $time['piecesPlaced'] === null)) {
                return null;
            }

            return [$puzzleId, $time['seconds'], $time['piecesPlaced']];
        }

        return null;
    }

    /**
     * The members besides the viewer - linked ones by their code, the others as guests by the organiser's name - and,
     * when the viewer has to say which one they are, the names to pick from.
     *
     * In a pair/team nobody is linked to, the viewer is one of the names (the round page offers it only to a viewer
     * of one of the names - GetPublishedRoundResults): the one they picked (`$memberChoice`), else the one equal to
     * their own name (ParticipantNameKey, like the round page - one match only). Neither (two members of the viewer's
     * name): nobody is filled in (one of the names is the viewer - listing them all would make a pair of three) and the
     * names are offered to pick from.
     *
     * @return array{list<string>, list<string>}
     */
    private function coPuzzlers(PublishedRoundEntry $entry, string $viewerPlayerId, null|string $viewerName, null|int $memberChoice): array
    {
        $members = $entry->entrants;

        if ($entry->isViewers === false && $members !== []) {
            $viewerKey = $viewerName !== null && trim($viewerName) !== '' ? ParticipantNameKey::of($viewerName) : null;
            $matching = array_keys(array_filter(
                $members,
                static fn (PublishedRoundEntrant $member): bool => $viewerKey !== null && $member->isNameHidden === false && ParticipantNameKey::of($member->recordedName) === $viewerKey,
            ));

            if ($memberChoice !== null && isset($members[$memberChoice])) {
                unset($members[$memberChoice]);
            } elseif (count($matching) === 1) {
                unset($members[$matching[0]]);
            } else {
                return [[], array_map(static fn (PublishedRoundEntrant $member): string => $member->playerName, $members)];
            }
        }

        $groupPlayers = [];

        foreach ($members as $member) {
            if ($member->linkedPlayerId === $viewerPlayerId) {
                continue;
            }

            if ($member->linkedPlayerId === null || $member->linkedPlayerCode === null) {
                $groupPlayers[] = $member->playerName;

                continue;
            }

            $groupPlayers[] = $this->mayFillInByCode($member)
                ? '#' . $member->linkedPlayerCode
                : $member->playerName;
        }

        return [$groupPlayers, []];
    }

    /**
     * The round page shows the member's profile to the viewer (`playerId` - public, or a private player who lets the
     * viewer see them) and the viewer does not block them - exactly what the round page shows them.
     */
    private function mayFillInByCode(PublishedRoundEntrant $member): bool
    {
        return $member->playerId !== null
            && $this->hiddenPlayers->isHidden($member->linkedPlayerId) === false;
    }

    /**
     * The add form may only name a pair/team that has no name yet (PuzzlingTeam::nameIfUnnamed()) - so the organiser's
     * name is offered only when these exact people are no pair/team yet, or an unnamed one. Nobody filled in (a name
     * only, or the viewer still has to say who they are): the name comes along - the people they add decide, the save
     * names that pair/team only when it has no name yet.
     *
     * @param list<string> $groupPlayers
     */
    private function teamNameTheFormMaySet(PublishedRoundEntry $entry, array $groupPlayers, string $viewerPlayerId): null|string
    {
        $name = PuzzlingTeam::cleanName($entry->teamName);

        if ($name === null || $groupPlayers === []) {
            return $name;
        }

        $codes = [];
        foreach ($entry->entrants as $member) {
            if ($member->linkedPlayerId !== null && $member->linkedPlayerCode !== null) {
                $codes['#' . $member->linkedPlayerCode] = $member->linkedPlayerId;
            }
        }

        $puzzlers = [new Puzzler(playerId: $viewerPlayerId, playerName: null, playerCode: null, playerCountry: null, isPrivate: false)];
        foreach ($groupPlayers as $groupPlayer) {
            $puzzlers[] = isset($codes[$groupPlayer])
                ? new Puzzler(playerId: $codes[$groupPlayer], playerName: null, playerCode: null, playerCountry: null, isPrivate: false)
                : new Puzzler(playerId: null, playerName: $groupPlayer, playerCode: null, playerCountry: null, isPrivate: false);
        }

        $existingName = $this->database->fetchOne(
            'SELECT name FROM puzzling_team WHERE composition_key = :key',
            ['key' => TeamComposition::fromGroup(new PuzzlersGroup(null, $puzzlers))->key],
        );

        return is_string($existingName) ? null : $name;
    }

    /**
     * The round's day where it took place - the date the form's "finished" field shows.
     */
    private static function roundDay(EditionRoundDetail $round): DateTimeImmutable
    {
        $localDay = $round->startsAt->setTimezone(new DateTimeZone($round->timezone))->format('Y-m-d');

        return new DateTimeImmutable($localDay);
    }
}
