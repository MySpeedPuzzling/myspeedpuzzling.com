<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\VenueAttendanceRow;
use SpeedPuzzling\Web\Results\VenueCandidateFacts;
use SpeedPuzzling\Web\Results\VenueFormPlacements;
use SpeedPuzzling\Web\Results\VenueNameCandidate;
use SpeedPuzzling\Web\Results\VenueNamedPartner;
use SpeedPuzzling\Web\Results\VenuePartnersToConfirm;
use SpeedPuzzling\Web\Results\VenueSolvedAhead;
use SpeedPuzzling\Web\Results\VenueTeamTogether;
use SpeedPuzzling\Web\Results\VenueWaitingCheckIn;
use SpeedPuzzling\Web\Results\VenueWaitingTeam;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Services\OnlineVenue\VenuePartnerQuestion;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamPlanner;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\LinkRequestStatus;
use SpeedPuzzling\Web\Value\OnlineJoinPartnerSlots;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use SpeedPuzzling\Web\Value\VenueCheckInVia;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * The hosts' attendance view of an event at the online venue (docs/features/online-competitions/venue.md §3) - organiser
 * tooling behind ONLINE_ROUNDS_MANAGE: the check-ins waiting for an answer (each with the participants its name may be,
 * VenueNameMatcher), and every person going with their arrival (`checkedInAt`). Organiser names only, a linked account is
 * a mark - no profile's identity, so nothing to withhold. Pairs and teams (venue-parts.md §9): whom a waiting person named
 * and who that may be, whose pair a host has to confirm while they are in already, who "came with" somebody, who is here
 * without a partner. Two statements, two more while somebody waits or has partners to confirm, and the rounds and the pairs
 * when partners were named.
 *
 * @phpstan-import-type VenuePerson from GetVenueNameCandidates
 */
readonly final class GetVenueAttendance
{
    public function __construct(
        private Connection $database,
        private GetVenueNameCandidates $getVenueNameCandidates,
        private GetPartnersAtEvent $getPartnersAtEvent,
        private GetVenueSolvedAhead $getVenueSolvedAhead,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{waiting: list<VenueWaitingCheckIn>, toConfirm: list<VenuePartnersToConfirm>, people: list<VenueAttendanceRow>, facts: array<string, VenueCandidateFacts>, changesAtMs: null|int}
     *     changesAtMs = when a round with such a question begins or is over by its clock: the list is another one then,
     *     and nothing is pushed at that moment
     */
    public function ofCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return ['waiting' => [], 'toConfirm' => [], 'people' => [], 'facts' => [], 'changesAtMs' => null];
        }

        $competitionId = strtolower($competitionId);
        $going = CompetitionParticipantGoing::sql('cp');
        // The round stays with the substitute when their check-in is taken back
        $substituted = GetVenueReplacement::substitutedStatuses();
        $joinLink = ParticipantSource::JoinLink->value;
        $viaJoinLink = ParticipantLinkMethod::JoinLink->value;
        $solo = RoundCategory::Solo->value;
        $stopped = RoundStopwatchStatus::STOPPED;
        $asked = LinkRequestStatus::Pending->value;

        $people = [];

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cp.id,
    cp.name,
    cp.checked_in_at,
    cp.player_id IS NOT NULL AS has_account,
    -- How they got in (venue.md §3 "As built: the door"): their latest check-in that let them in; none = their personal
    -- link (opened, never through the venue's door); check-ins from before the door's switches say nothing
    (
        SELECT r.via
        FROM online_check_in_request r
        WHERE r.participant_id = cp.id AND r.status IN ('admitted', 'accepted')
        ORDER BY r.decided_at DESC NULLS LAST, r.id DESC
        LIMIT 1
    ) AS came_via,
    -- ... and whether a check-in of theirs still in was their own "Yes, I'm …" to a free name of the list
    -- (VenueDoorSignedIn::PickOrJoin) - a later check-in by their account does not make it less so; a take-back ends it
    EXISTS (
        SELECT 1
        FROM online_check_in_request r
        WHERE r.participant_id = cp.id AND r.status = 'admitted' AND r.linked_account
    ) AS picked_their_name,
    EXISTS (SELECT 1 FROM online_check_in_request r WHERE r.participant_id = cp.id AND r.status IN ('admitted', 'accepted')) AS came_through_door,
    cp.online_link_confirmed_at IS NOT NULL AS link_opened,
    (
        cp.source = '{$joinLink}'
        OR cp.connected_via = '{$viaJoinLink}'
        OR EXISTS (SELECT 1 FROM online_check_in_request r WHERE r.participant_id = cp.id AND r.created_participant)
    ) AS not_on_list,
    (
        SELECT string_agg(DISTINCT substitute.name, ', ')
        FROM online_check_in_request r
        INNER JOIN competition_participant substitute ON substitute.id = r.participant_id AND substitute.deleted_at IS NULL
        WHERE r.replaces_id = cp.id AND r.status IN ({$substituted})
    ) AS replaced_by,
    (
        SELECT string_agg(DISTINCT original.name, ', ')
        FROM online_check_in_request r
        INNER JOIN competition_participant original ON original.id = r.replaces_id
        WHERE r.participant_id = cp.id AND r.status IN ({$substituted})
    ) AS instead_of,
    (
        SELECT string_agg(round.name, ', ' ORDER BY round.starts_at, round.id)
        FROM competition_participant_round entry
        INNER JOIN competition_round round ON round.id = entry.round_id
        INNER JOIN online_round online ON online.round_id = round.id
        WHERE entry.participant_id = cp.id
    ) AS rounds,
    EXISTS (
        SELECT 1
        FROM participant_link_request asked
        INNER JOIN competition_participant_round place ON place.participant_id = asked.participant_id
        INNER JOIN competition_join_invite invite ON invite.participant_round_id = place.id AND invite.invited_player_id = asked.player_id AND invite.answer IS NULL
        WHERE asked.participant_id = cp.id AND asked.status = '{$asked}'
    ) AS account_asks,
    (
        SELECT json_agg(json_build_object('id', round.id, 'name', round.name, 'startsAt', round.starts_at, 'entered', EXISTS (
            SELECT 1 FROM competition_participant_round place WHERE place.participant_id = cp.id AND place.round_id = round.id
        )) ORDER BY round.starts_at, round.id)
        FROM competition_round round
        INNER JOIN online_round online ON online.round_id = round.id
        WHERE round.competition_id = cp.competition_id
            AND round.category <> '{$solo}'
            AND (round.stopwatch_started_at IS NULL OR round.stopwatch_started_at > CAST(:now AS timestamp))
            AND round.stopwatch_status IS DISTINCT FROM '{$stopped}'
            AND NOT EXISTS (
                SELECT 1
                FROM competition_participant_round entry
                INNER JOIN competition_participant_round mate ON mate.team_id = entry.team_id AND mate.id <> entry.id
                INNER JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
                WHERE entry.participant_id = cp.id AND entry.round_id = round.id
            )
    ) AS without_partner
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND {$going}
ORDER BY cp.name, cp.id
SQL,
            ['competitionId' => $competitionId, 'now' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );

        $checkIns = $this->checkIns($competitionId);
        $cameWith = self::cameWith($checkIns, $rows);
        /** @var array<string, string> $names */
        $names = array_column($rows, 'name', 'id');
        $roundsOf = [];
        $rounds = array_any($checkIns, static fn (array $row): bool => $row['status'] === VenueCheckInStatus::Pending->value ? $row['teams'] !== '[]' : $row['partners_to_confirm'] !== '[]') ? $this->teamRounds($competitionId) : [];
        $asking = array_values(array_filter($checkIns, static fn (array $row): bool => $row['status'] !== VenueCheckInStatus::Pending->value && $row['partners_to_confirm'] !== '[]' && isset($names[$row['participant_id'] ?? ''])));
        // Who plays with whom already: what may be answered, and who can not be chosen any more
        $mates = $rounds === [] ? [] : $this->getPartnersAtEvent->matesOf(array_keys($names));
        $inCheckIns = array_values(array_filter($checkIns, static fn (array $row): bool => $row['status'] !== VenueCheckInStatus::Pending->value && $row['participant_id'] !== null));
        $placements = VenueFormPlacements::from(array_map(static fn (array $row): array => GetVenueFormPlacements::checkIn([
            'participant_id' => (string) $row['participant_id'],
            'name' => $names[(string) $row['participant_id']] ?? $row['typed_name'],
            'came_with' => $row['came_with'],
        ]), $inCheckIns));
        $questions = [];

        // Who has nobody by their own word (or a host's no), and whose partners a host has to say
        foreach ($checkIns as $row) {
            if ($row['status'] === VenueCheckInStatus::Pending->value || $row['participant_id'] === null) {
                continue;
            }

            /** @var list<string> $open */
            $open = json_decode($row['partners_to_confirm'], true, flags: JSON_THROW_ON_ERROR);

            foreach (VenueTeam::listFrom(json_decode($row['teams'], true, flags: JSON_THROW_ON_ERROR)) as $team) {
                $round = $rounds[$team->roundId] ?? null;

                if (
                    $round !== null
                    // Open until the round is over: only then nothing is left to decide and the question goes by itself
                    && $round['ended'] === false
                    && in_array($team->roundId, $open, true)
                    && isset($names[$row['participant_id']])
                    && self::questionOf($team, $round, $row['participant_id'], $mates, $placements) !== null
                ) {
                    $questions[$row['id']][] = $team;
                    $roundsOf[$row['participant_id']][$team->roundId] = 'asked';
                } elseif ($team->later) {
                    $roundsOf[$row['participant_id']][$team->roundId] ??= 'nobody';
                }
            }
        }

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, checked_in_at: null|string, has_account: bool, came_via: null|string, picked_their_name: bool, came_through_door: bool, link_opened: bool, not_on_list: bool, replaced_by: null|string, instead_of: null|string, rounds: null|string, account_asks: bool, without_partner: null|string} $row */
            /** @var list<array{id: string, name: string, startsAt: string, entered: bool}> $alone */
            $alone = $row['without_partner'] !== null ? json_decode($row['without_partner'], true, flags: JSON_THROW_ON_ERROR) : [];
            $withoutPartner = [];

            foreach ($alone as $round) {
                $said = $roundsOf[$row['id']][strtolower($round['id'])] ?? null;

                if ($said === 'nobody' || ($said === null && $round['entered'])) {
                    $withoutPartner[] = ['id' => $round['id'], 'name' => $round['name'], 'startsAt' => $round['startsAt']];
                }
            }

            $people[] = new VenueAttendanceRow(
                participantId: strtolower($row['id']),
                name: $row['name'],
                checkedInAt: $row['checked_in_at'] !== null ? new DateTimeImmutable($row['checked_in_at']) : null,
                hasAccount: (bool) $row['has_account'],
                notOnList: (bool) $row['not_on_list'],
                replacedBy: $row['replaced_by'],
                insteadOf: $row['instead_of'],
                rounds: $row['replaced_by'] !== null || $row['instead_of'] !== null ? $row['rounds'] : null,
                cameWith: $row['checked_in_at'] === null ? ($cameWith[strtolower($row['id'])] ?? null) : null,
                withoutPartner: $withoutPartner,
                accountAsks: (bool) $row['account_asks'],
                cameVia: match (true) {
                    $row['came_via'] !== null => VenueCheckInVia::tryFrom($row['came_via'])?->value,
                    // Here without the door: their personal link brought them
                    $row['checked_in_at'] !== null && (bool) $row['came_through_door'] === false && (bool) $row['link_opened'] => VenueAttendanceRow::VIA_PERSONAL_LINK,
                    default => null,
                },
                pickedTheirName: (bool) $row['picked_their_name'],
            );
        }

        $pending = array_filter($checkIns, static fn (array $row): bool => $row['status'] === VenueCheckInStatus::Pending->value);
        $waiting = [];
        // Only where there is something to answer: who solved one of those rounds in advance
        $solvedAhead = $this->getVenueSolvedAhead->ofRounds($pending === [] && $questions === [] ? [] : array_keys($rounds));
        $candidates = $pending === [] && $questions === [] ? [] : $this->getVenueNameCandidates->ofCompetition($competitionId);

        foreach ($pending as $row) {
            $matches = VenueNameMatcher::matchAmong($candidates, $row['instead_of_name'] ?? $row['typed_name']);
            $mayBe = $matches->all();
            // The one the check-in found, whatever the organiser calls them (a signed-in player's own row)
            $found = $row['instead_of_name'] === null ? strtolower($row['participant_id'] ?? '') : '';

            if ($found !== '' && array_any($mayBe, static fn (VenueNameCandidate $candidate): bool => $candidate->participantId === $found) === false) {
                $person = array_find($candidates, static fn (array $person): bool => $person['id'] === $found);
                $mayBe = $person !== null ? [VenueNameCandidate::of($person), ...$mayBe] : $mayBe;
            }

            $single = array_find($mayBe, static fn (VenueNameCandidate $candidate): bool => $candidate->participantId === $found);
            $ownIds = explode(',', $row['own_ids'] ?? '');
            $sameName = array_filter(
                VenueNameMatcher::matchAmong($candidates, $row['typed_name'])->exact,
                static fn (VenueNameCandidate $candidate): bool => in_array($candidate->participantId, $ownIds, true) === false,
            );
            $suggested = match (true) {
                $mayBe === [] => VenueTeamPlanner::NEW_PERSON,
                // A place kept for an invited account is taken only by a host's own choice
                $single !== null && $single->invited === false && ($single->linked === false || $row['signed_in']) => $single->participantId,
                default => null,
            };
            $waiting[] = new VenueWaitingCheckIn(
                id: strtolower($row['id']),
                typedName: $row['typed_name'],
                signedIn: (bool) $row['signed_in'],
                insteadOfName: $row['instead_of_name'],
                candidates: $mayBe,
                createdAt: new DateTimeImmutable($row['created_at']),
                nameTaken: $sameName !== [],
                teams: self::teamsOf($rounds === [] ? [] : VenueTeam::listFrom(json_decode($row['teams'], true, flags: JSON_THROW_ON_ERROR)), $rounds, $candidates, $solvedAhead, self::whoMayAsk($mayBe, $suggested, $row['instead_of_name'] !== null), $mates, $placements),
                suggested: $suggested,
            );
        }

        // Whose round runs already comes first at the door too
        usort($waiting, static fn (VenueWaitingCheckIn $a, VenueWaitingCheckIn $b): int => ($b->runningRound() !== null) <=> ($a->runningRound() !== null));
        $toConfirm = [];

        foreach ($asking as $row) {
            if (isset($questions[$row['id']])) {
                $participantId = (string) $row['participant_id'];
                $teams = self::teamsOf($questions[$row['id']], $rounds, $candidates, $solvedAhead, [$participantId => $names[$participantId]], $mates, $placements, $participantId);

                // The round that runs is a question of its own: one tap, whatever else they named partners for. So is one where they
                // are in a pair by somebody's form: its "no" leaves them there
                $running = array_filter($teams, static fn (VenueWaitingTeam $team): bool => $team->isAQuestionOfItsOwn());
                $toCome = array_values(array_filter($teams, static fn (VenueWaitingTeam $team): bool => $team->isAQuestionOfItsOwn() === false));

                foreach ([...array_map(static fn (VenueWaitingTeam $team): array => [$team], array_values($running)), $toCome] as $asked) {
                    if ($asked !== []) {
                        $toConfirm[] = new VenuePartnersToConfirm(requestId: strtolower($row['id']), name: $names[$participantId], teams: $asked);
                    }
                }
            }
        }

        return ['waiting' => $waiting, 'toConfirm' => $toConfirm, 'people' => $people, 'facts' => $this->factsOf([...$waiting, ...$toConfirm], $people, $placements), 'changesAtMs' => self::nextChange([...$waiting, ...$toConfirm], $rounds)];
    }

    /**
     * The check-ins waiting, and those that said something about partners
     *
     * @return list<array{id: string, status: string, participant_id: null|string, came_with: string, teams: string, partners_to_confirm: string, typed_name: string, signed_in: bool, instead_of_name: null|string, created_at: string, own_ids: null|string}>
     */
    private function checkIns(string $competitionId): array
    {
        /** @var list<array{id: string, status: string, participant_id: null|string, came_with: string, teams: string, partners_to_confirm: string, typed_name: string, signed_in: bool, instead_of_name: null|string, created_at: string, own_ids: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            // own_ids: the row a signed-in player keeps however the host lets them in (AnswerVenueCheckInRequestHandler)
            'SELECT r.id, r.status, r.participant_id, r.came_with, r.teams, r.partners_to_confirm, r.typed_name, r.player_id IS NOT NULL AS signed_in, r.instead_of_name, r.created_at,
                (
                    SELECT string_agg(CAST(own.id AS text), \',\')
                    FROM competition_participant own
                    WHERE own.competition_id = r.competition_id
                        AND own.player_id = r.player_id
                        AND (r.instead_of_name IS NOT NULL OR own.source = :selfJoined)
                ) AS own_ids
             FROM online_check_in_request r
             WHERE r.competition_id = :competitionId
                AND (r.status = :pending OR (r.status IN (:admitted, :accepted) AND (r.came_with <> \'[]\' OR r.teams <> \'[]\')))
             ORDER BY r.created_at, r.id',
            [
                'competitionId' => $competitionId,
                'pending' => VenueCheckInStatus::Pending->value,
                'admitted' => VenueCheckInStatus::Admitted->value,
                'accepted' => VenueCheckInStatus::Accepted->value,
                'selfJoined' => ParticipantSource::SelfJoined->value,
            ],
        );

        return $rows;
    }

    /**
     * Who brought whom along (OnlineCheckInRequest::$cameWith)
     *
     * @param list<array{status: string, participant_id: null|string, came_with: string, ...}> $checkIns
     * @param list<array<string, mixed>> $people
     *
     * @return array<string, string> participant id => the name of who checked in
     */
    private static function cameWith(array $checkIns, array $people): array
    {
        $names = array_column($people, 'name', 'id');
        $cameWith = [];

        foreach ($checkIns as $checkIn) {
            $by = $names[$checkIn['participant_id'] ?? ''] ?? null;

            if ($checkIn['status'] === VenueCheckInStatus::Pending->value || is_string($by) === false) {
                continue;
            }

            /** @var list<array{participants: list<array{id: string}>}> $rounds */
            $rounds = json_decode($checkIn['came_with'], true, flags: JSON_THROW_ON_ERROR);

            foreach ($rounds as $round) {
                foreach ($round['participants'] as $participant) {
                    $cameWith[$participant['id']] = $by;
                }
            }
        }

        return $cameWith;
    }

    /**
     * @return array<string, array{name: string, category: RoundCategory, teamSize: null|int, running: bool, ended: bool, mayMove: bool, changesAtMs: null|int}> round id => the
     *     event's pair and team rounds with online timing
     */
    private function teamRounds(string $competitionId): array
    {
        /** @var list<array{id: string, name: string, category: string, team_size: null|int, stopwatch_status: null|string, stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, minutes_limit: null|int, extra_minutes: null|int}> $rows */
        $rows = $this->database->fetchAllAssociative(
            "SELECT round.id, round.name, round.category, round.team_size, round.stopwatch_status, round.stopwatch_started_at, round.stopwatch_stopped_at, round.minutes_limit, online.extra_minutes
             FROM competition_round round
             INNER JOIN online_round online ON online.round_id = round.id
             WHERE round.competition_id = :competitionId
                AND round.category <> :solo",
            [
                'competitionId' => $competitionId,
                'solo' => RoundCategory::Solo->value,
            ],
        );
        $rounds = [];
        $now = $this->clock->now();
        $moment = static fn (null|string $utc): null|DateTimeImmutable => $utc === null ? null : new DateTimeImmutable($utc, new \DateTimeZone('UTC'));

        foreach ($rows as $row) {
            // With its extra time after the limit (extra-time.md): it runs - and changes - until the extra time's end
            $clock = RoundClock::fromStopwatch($row['stopwatch_status'], $moment($row['stopwatch_started_at']), $moment($row['stopwatch_stopped_at']), $row['minutes_limit'] ?? 0, $now, $row['extra_minutes']);
            $rounds[strtolower($row['id'])] = ['name' => $row['name'], 'category' => RoundCategory::from($row['category']), 'teamSize' => $row['team_size'], 'running' => $clock->status === RoundClock::RUNNING || $clock->isInExtraTime(), 'ended' => $clock->isOverForEverybody(), 'mayMove' => $clock->status === RoundClock::WAITING || $clock->status === RoundClock::SCHEDULED, 'changesAtMs' => match (true) {
                $clock->status === RoundClock::SCHEDULED => $clock->startedAtMs,
                $clock->status === RoundClock::RUNNING => $clock->finalEndsAtMs(),
                $clock->isInExtraTime() => $clock->extraEndsAtMs,
                default => null,
            }];
        }

        return $rounds;
    }

    /**
     * @param list<VenueWaitingCheckIn|VenuePartnersToConfirm> $asking
     * @param array<string, array{changesAtMs: null|int, ...}> $rounds
     */
    private static function nextChange(array $asking, array $rounds): null|int
    {
        $moments = [];

        foreach ($asking as $one) {
            foreach ($one->teams as $team) {
                $moments[] = $rounds[$team->roundId]['changesAtMs'] ?? null;
            }
        }

        $moments = array_filter($moments, static fn (null|int $moment): bool => $moment !== null);

        return $moments === [] ? null : min($moments);
    }

    /**
     * @param list<VenueTeam> $typed
     * @param array<string, array{name: string, category: RoundCategory, teamSize: null|int, running: bool, ended: bool, mayMove: bool, changesAtMs: null|int}> $rounds
     * @param list<VenuePerson> $candidates
     * @param array<array-key, string> $askers who typed them: participant id => name - several while a host has not said
     * @param array<string, array<string, array{team: string, names: array<string, string>}>> $mates participant id => round id => whom
     *     they play with already (GetPartnersAtEvent::matesOf())
     * @param null|string $own who typed them, where that is known: never their own partner, and nothing to ask about those they
     *     play with
     *
     * @return list<VenueWaitingTeam>
     */
    private static function teamsOf(array $typed, array $rounds, array $candidates, VenueSolvedAhead $solvedAhead, array $askers, array $mates, VenueFormPlacements $placements, null|string $own = null): array
    {
        $teams = [];
        $candidates = $own === null ? $candidates : array_values(array_filter($candidates, static fn (array $person): bool => $person['id'] !== $own));

        foreach ($typed as $team) {
            if (isset($rounds[$team->roundId]) === false) {
                continue;
            }

            $round = $rounds[$team->roundId];
            $partners = [];
            $together = $round['ended'] ? [] : self::togetherOf($team, $round, $askers, $mates, $placements);
            // An organiser's pair stays: nobody else is preselected beside it, the line above says why
            $stays = count($askers) === 1 && $together !== [] && $together[0]->by === null;
            $places = OnlineJoinPartnerSlots::ofCategory($round['category'], $round['teamSize'])->count;

            foreach ($team->members as $index => $member) {
                // A deleted account took its name along
                if ($member->name === '' || VenuePartnerQuestion::isAmong($member->name, array_values($mates[$own ?? ''][$team->roundId]['names'] ?? []))) {
                    continue;
                }

                $matches = VenueNameMatcher::matchAmong($candidates, $member->name);
                $unavailable = [];

                foreach ($matches->all() as $candidate) {
                    $theirs = $mates[$candidate->participantId][$team->roundId]['names'] ?? [];

                    if (count($theirs) >= $places && array_intersect_key($theirs, $askers) === []) {
                        $unavailable[] = $candidate->participantId;
                    }
                }

                $free = $matches->theOneFree()?->participantId;
                $partners[$index] = new VenueNamedPartner(
                    name: $member->name,
                    candidates: $matches->all(),
                    suggested: match (true) {
                        $stays => VenueTeamPlanner::NOBODY,
                        $matches->isEmpty() => VenueTeamPlanner::NEW_PERSON,
                        default => in_array($free, $unavailable, true) ? null : $free,
                    },
                    nameTaken: $matches->exact !== [],
                    unavailable: $unavailable,
                );
            }

            if ($partners !== []) {
                $teams[] = new VenueWaitingTeam($team->roundId, $round['name'], $team->teamName, $partners, $round['running'], $round['ended'], $solvedAhead->reasons($team->roundId, $askers, $partners), $together);
            }
        }

        return $teams;
    }

    /**
     * The question a person's names are in this round (VenuePartnerQuestion) - null: none
     *
     * @param array{name: string, category: RoundCategory, teamSize: null|int, mayMove: bool, ...} $round
     * @param array<string, array<string, array{team: string, names: array<string, string>}>> $mates
     *
     * @return null|VenuePartnerQuestion::JOIN|VenuePartnerQuestion::MOVE
     */
    private static function questionOf(VenueTeam $team, array $round, string $participantId, array $mates, VenueFormPlacements $placements): null|string
    {
        $theirs = $mates[$participantId][$team->roundId]['names'] ?? [];

        return VenuePartnerQuestion::of($team, array_values($theirs), $round['category'], $round['teamSize'], $placements->whoPutTogether($participantId, array_keys($theirs), $mates[$participantId][$team->roundId]['team'] ?? '') !== null, $round['mayMove']);
    }

    /**
     * Who of those that may have typed the names plays with somebody else already: by a form (a yes takes them apart), or by
     * the organiser's list, which stays
     *
     * @param array{name: string, category: RoundCategory, teamSize: null|int, mayMove: bool, ...} $round
     * @param array<array-key, string> $askers
     * @param array<string, array<string, array{team: string, names: array<string, string>}>> $mates
     *
     * @return list<VenueTeamTogether>
     */
    private static function togetherOf(VenueTeam $team, array $round, array $askers, array $mates, VenueFormPlacements $placements): array
    {
        $together = [];

        foreach ($askers as $id => $name) {
            $theirs = $mates[$id][$team->roundId]['names'] ?? [];
            $question = $theirs === [] ? VenuePartnerQuestion::JOIN : self::questionOf($team, $round, (string) $id, $mates, $placements);

            if ($question === VenuePartnerQuestion::MOVE || ($question === null && VenuePartnerQuestion::isAboutNobodyNew($team, array_values($theirs)) === false)) {
                $together[] = new VenueTeamTogether($name, array_values($theirs), $question === null ? null : $placements->whoPutTogether((string) $id, array_keys($theirs), $mates[$id][$team->roundId]['team'] ?? ''));
            }
        }

        return $together;
    }

    /**
     * Who somebody at the door may be, as far as their partners are concerned - a substitute brings no solve of their own
     *
     * @param list<VenueNameCandidate> $mayBe
     *
     * @return array<string, string> participant id => name
     */
    private static function whoMayAsk(array $mayBe, null|string $suggested, bool $isSubstitute): array
    {
        $who = [];

        foreach ($isSubstitute || $suggested === VenueTeamPlanner::NEW_PERSON ? [] : $mayBe as $candidate) {
            if ($suggested === null || $candidate->participantId === $suggested) {
                $who[$candidate->participantId] = $candidate->name;
            }
        }

        return $who;
    }

    /**
     * What tells the people a check-in may be apart ("Let in as Marie Dupont" twice): the country, the organiser's own
     * number and the rounds with the table - as the organiser entered them
     *
     * @param list<VenueWaitingCheckIn|VenuePartnersToConfirm> $waiting
     * @param list<VenueAttendanceRow> $attendance
     *
     * @return array<string, VenueCandidateFacts> participant id => facts
     */
    private function factsOf(array $waiting, array $attendance, VenueFormPlacements $placements): array
    {
        $ids = [];

        foreach ($waiting as $checkIn) {
            foreach ($checkIn instanceof VenueWaitingCheckIn ? $checkIn->candidates : [] as $candidate) {
                $ids[$candidate->participantId] = $candidate->participantId;
            }

            foreach ($checkIn->teams as $team) {
                foreach ($team->partners as $partner) {
                    foreach ($partner->candidates as $candidate) {
                        $ids[$candidate->participantId] = $candidate->participantId;
                    }
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cp.id, cp.country, cp.external_id, entry.team_id, round.id AS round_id, round.name AS round_name, COALESCE(entry.table_number, team.table_number) AS table_number,
    (
        SELECT string_agg(person.name, ', ' ORDER BY person.name)
        FROM competition_participant_round mate
        INNER JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
        WHERE mate.team_id = entry.team_id AND mate.id <> entry.id
    ) AS plays_with
FROM competition_participant cp
LEFT JOIN competition_participant_round entry ON entry.participant_id = cp.id
LEFT JOIN competition_round round ON round.id = entry.round_id
LEFT JOIN competition_team team ON team.id = entry.team_id
WHERE cp.id IN (:ids)
ORDER BY cp.id, round.starts_at, round.id
SQL,
            ['ids' => array_values($ids)],
            ['ids' => ArrayParameterType::STRING],
        );

        $replacedBy = [];

        foreach ($attendance as $person) {
            $replacedBy[$person->participantId] = $person->isReplaced() ? $person->replacedBy : null;
        }

        $people = [];

        foreach ($rows as $row) {
            /** @var array{id: string, country: null|string, external_id: null|string, round_id: null|string, round_name: null|string, table_number: null|int, plays_with: null|string, team_id: null|string} $row */
            $id = strtolower($row['id']);
            $people[$id] ??= ['country' => $row['country'], 'externalId' => $row['external_id'], 'rounds' => [], 'replacedBy' => $replacedBy[$id] ?? null];

            if ($row['round_id'] !== null && $row['round_name'] !== null) {
                $people[$id]['rounds'][] = ['id' => strtolower($row['round_id']), 'name' => $row['round_name'], 'table' => $row['table_number'], 'with' => $row['plays_with'], 'by' => $row['plays_with'] === null ? null : $placements->placedBy($id, $row['team_id'] ?? '')];
            }
        }

        return array_map(static fn (array $person): VenueCandidateFacts => new VenueCandidateFacts(
            country: CountryCode::fromCode($person['country']),
            externalId: $person['externalId'],
            rounds: $person['rounds'],
            replacedBy: $person['replacedBy'],
        ), $people);
    }
}
