<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\TeamWishState;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetTeamWish;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetCompetition;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetOnlineLink;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetPerson;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetPlace;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetPlayer;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetRegistration;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetRound;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetState;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetTeam;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RegistrationAnswersOfEvent;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Services\CompetitionToolkit\RoundPuzzleFormats;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\PlannedRoundPuzzles;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLinkUrl;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\ParticipantsSheet\SheetAnswerReminders;
use SpeedPuzzling\Web\Services\RegistrationAnswersForOrganisers;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundBadgeColor;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\TableLabels;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The participants spreadsheet of one event (docs/features/competitions-management/participants-spreadsheet.md) - the
 * state its page embeds and its state endpoint answers (ParticipantsSheetState). Organiser tooling behind
 * COMPETITION_EDIT: every participant of the event is listed (removed ones too), with the organiser's own record.
 *
 * Privacy (contract O9): a participant row is never hidden - blocking must not make a participant unassignable - but
 * the linked MySpeedPuzzling profile's identity is withheld when the viewer blocks that player (HiddenPlayers - the
 * viewer's own blocks only, the blocked side must never be able to tell) or the profile is private to the viewer
 * (PrivateProfileAccess, the allow list included; nobody is private to themselves) - ParticipantsSheetPlayer.
 *
 * Eight statements for any event size: the version (first - GetParticipantsSheetVersion), the event, its rounds, its
 * people with their profiles, their places in rounds, the pairs/teams, the rounds in which linked players have
 * times of their own (the results guard the sheet shows), and the pending link requests (GetParticipantLinkRequests,
 * participant-linking.md §7.1 - the claimant's snapshot, never the profile). An event with a `pick` round (competition toolkit A4) pays
 * RoundPuzzleFormats' two statements more for those rounds' `puzzleFormat`; its entries carry their `puzzles` - and one more
 * when it is "pick 1" (PlannedRoundPuzzles: a league night's puzzle plan, `plannedPuzzles`). An event with questions of its
 * organiser pays three more for them and the answers (RegistrationAnswersForOrganisers), one for those asked for on a free place, and
 * up to five for who can be asked by e-mail while people can still answer (AnswerReminders).
 */
readonly final class GetParticipantsSheetState
{
    public function __construct(
        private Connection $database,
        private GetRoundRegistrations $getRoundRegistrations,
        private GetParticipantsSheetVersion $getParticipantsSheetVersion,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private OfficialResultsSubscription $subscription,
        private UrlGeneratorInterface $urlGenerator,
        private ImageThumbnailTwigExtension $imageThumbnail,
        private ClockInterface $clock,
        private RoundPuzzleFormats $roundPuzzleFormats,
        private GetParticipantLinkRequests $getParticipantLinkRequests,
        private PlannedRoundPuzzles $plannedRoundPuzzles,
        private RegistrationAnswersForOrganisers $registrationAnswers,
        private GetTeamWishes $getTeamWishes,
        private GetChangedRegistrationAnswers $getChangedRegistrationAnswers,
        private SheetAnswerReminders $answerReminders,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function forCompetition(string $competitionId, null|string $viewerPlayerId): ParticipantsSheetState
    {
        if (Uuid::isValid($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $competitionId = strtolower($competitionId);
        $now = $this->clock->now();

        // First, before the data: a change committed between the reads below makes the page fetch again at its next
        // version check, instead of the page believing it holds a newer state than it does
        $version = $this->getParticipantsSheetVersion->ofCompetition($competitionId);

        $event = $this->competitionRow($competitionId);
        $rounds = $this->rounds($competitionId, $event['is_online'], $event['location_country_code'], $event['series_country_code'], $now, $event['registration_managed'] && $event['registration_by_round']);
        $soloRounds = [];
        $pickRounds = [];
        $divisionRounds = [];
        foreach ($rounds as $round) {
            // A round using divisions (shared-puzzles-and-divisions.md §3.4): its entries carry `division`
            if ($round->divisions !== []) {
                $divisionRounds[$round->id] = true;
            }

            if ($round->category === 'solo') {
                $soloRounds[$round->id] = true;
            }

            if ($round->puzzleFormat !== null) {
                $pickRounds[$round->id] = true;
            }
        }

        $answers = $event['registration_has_own_questions'] ? $this->registrationAnswers->atEvent($competitionId) : null;
        $people = $this->people($competitionId, null, $event['registration_managed'], $viewerPlayerId, $answers);
        $claimPolicy = GetParticipantClaimPolicy::fromRow($event['participant_claims'], $event['competitor_pages'], $event['time_proposals'], $event['is_online_by_series']);

        return new ParticipantsSheetState(
            serverNow: $now,
            version: $version,
            competition: new ParticipantsSheetCompetition(
                id: $competitionId,
                name: $event['name'],
                isOnline: $event['is_online'],
                registrationManaged: $event['registration_managed'],
                capacity: $event['capacity'],
                eventUrl: $this->eventUrl(new CompetitionReference(
                    name: $event['name'],
                    slug: $event['slug'],
                    seriesName: $event['series_name'],
                    seriesSlug: $event['series_slug'],
                )),
                editUrl: $this->urlGenerator->generate('manage_competition', ['competitionId' => $competitionId]),
                claimPolicy: $claimPolicy['policy']->value,
                claimPolicyChosen: $claimPolicy['stored']?->value,
                registrationByRound: $event['registration_managed'] && $event['registration_by_round'],
                questions: $answers->questions ?? [],
                keepsTheOldTable: $event['is_online_by_series'],
            ),
            rounds: $rounds,
            people: $people,
            places: $this->places($competitionId, $soloRounds, $pickRounds, $divisionRounds),
            teams: $this->teams($competitionId, $pickRounds, $divisionRounds),
            mercure: $this->subscription->forParticipantsSheet(
                $competitionId,
                array_map(static fn (ParticipantsSheetRound $round): string => $round->id, $rounds),
            ),
            requests: $this->getParticipantLinkRequests->pendingOf($competitionId),
            wishes: $event['registration_has_own_questions']
                ? array_values(array_filter($this->getTeamWishes->atEvent($competitionId), static fn (ParticipantsSheetTeamWish $wish): bool => $wish->state !== TeamWishState::Declined))
                : [],
            changedAnswers: $viewerPlayerId !== null && ($event['registration_has_own_questions'] || array_any($rounds, static fn (ParticipantsSheetRound $round): bool => $round->registersWholeTeams))
                ? $this->getChangedRegistrationAnswers->forOrganiser($competitionId, $viewerPlayerId)
                : null,
            answerReminders: $answers !== null ? $this->answerReminders->atEvent($competitionId, $answers) : null,
        );
    }

    /**
     * One participant's row as the state has it - the answer of a registration action. Two statements.
     *
     * @throws CompetitionParticipantNotFound
     */
    public function person(string $competitionId, string $participantId, null|string $viewerPlayerId): ParticipantsSheetPerson
    {
        if (Uuid::isValid($competitionId) === false || Uuid::isValid($participantId) === false) {
            throw new CompetitionParticipantNotFound();
        }

        $people = $this->people(strtolower($competitionId), strtolower($participantId), null, $viewerPlayerId);

        return $people[0] ?? throw new CompetitionParticipantNotFound();
    }

    /**
     * @return array{name: string, slug: null|string, is_online: bool, registration_managed: bool, registration_by_round: bool, registration_has_own_questions: bool, capacity: null|int, location_country_code: null|string, series_name: null|string, series_slug: null|string, series_country_code: null|string, participant_claims: null|string, competitor_pages: bool, time_proposals: bool, is_online_by_series: bool}
     * @throws CompetitionNotFound
     */
    private function competitionRow(string $competitionId): array
    {
        $isOnline = EventIsOnline::sql('c', 'cs');
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    c.name,
    c.slug,
    c.is_online,
    c.registration_managed,
    c.registration_by_round,
    c.registration_has_own_questions,
    c.capacity,
    c.location_country_code,
    cs.name AS series_name,
    cs.slug AS series_slug,
    cs.location_country_code AS series_country_code,
    c.participant_claims,
    c.competitor_pages,
    c.time_proposals,
    {$isOnline} AS is_online_by_series
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id = :competitionId
SQL,
            ['competitionId' => $competitionId],
        );

        if ($row === false) {
            throw new CompetitionNotFound();
        }

        /** @var array{name: string, slug: null|string, is_online: bool, registration_managed: bool, registration_by_round: bool, registration_has_own_questions: bool, capacity: null|int, location_country_code: null|string, series_name: null|string, series_slug: null|string, series_country_code: null|string, participant_claims: null|string, competitor_pages: bool, time_proposals: bool, is_online_by_series: bool} $row */
        return $row;
    }

    private function eventUrl(CompetitionReference $reference): string
    {
        $routeName = $reference->routeName();

        return $routeName === null
            ? $this->urlGenerator->generate('events')
            : $this->urlGenerator->generate($routeName, $reference->routeParameters());
    }

    /**
     * By start, then name - the colours follow the schedule order (start, then id) like every other round list.
     *
     * @return list<ParticipantsSheetRound>
     */
    private function rounds(string $competitionId, bool $isOnline, null|string $countryCode, null|string $seriesCountryCode, DateTimeImmutable $now, bool $registrationByRound): array
    {
        $roundDivisions = RoundDivisionsJson::sql('cr.id');
        $leagueNight = RoundIsLeagueNight::sql('cr');
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cr.id,
    cr.name,
    cr.category,
    cr.team_size,
    cr.starts_at,
    cr.timezone,
    cr.badge_background_color,
    cr.stopwatch_status,
    cr.stopwatch_started_at,
    cr.results_published_at,
    cr.table_numbers_off,
    cr.puzzle_format,
    cr.puzzles_to_solve,
    cr.table_labels,
    cr.registration_capacity,
    cr.registers_whole_teams,
    puzzles.pieces_count,
    {$roundDivisions} AS divisions,
    {$leagueNight} AS is_league_night
FROM competition_round cr
LEFT JOIN LATERAL (
    -- A puzzle of 0 pieces = its count is not known (results-desk.md "A puzzle of 0 pieces")
    SELECT CASE WHEN COUNT(*) = 1 AND MIN(puzzle.pieces_count) > 0 THEN MAX(puzzle.pieces_count) END AS pieces_count
    FROM competition_round_puzzle crp
    INNER JOIN puzzle ON puzzle.id = crp.puzzle_id
    WHERE crp.round_id = cr.id
) puzzles ON true
WHERE cr.competition_id = :competitionId
-- The position decides a round's automatic colour (RoundBadgeColor) - the same order as the event pages
ORDER BY cr.starts_at, cr.id
SQL,
            ['competitionId' => $competitionId],
        );

        // A `pick` round's format (competition toolkit A4): the sheet keeps a result consistent with the record - by
        // label only while a puzzle is hidden (RoundPuzzlesVisibleNow, the public rule for every viewer)
        $toSolve = [];
        foreach ($rows as $row) {
            /** @var array{id: string, puzzle_format: string, puzzles_to_solve: null|int} $row */
            if ($row['puzzle_format'] === RoundPuzzleFormat::Pick->value && $row['puzzles_to_solve'] !== null) {
                $toSolve[strtolower($row['id'])] = $row['puzzles_to_solve'];
            }
        }
        $puzzleFormats = $this->roundPuzzleFormats->viewsFor($toSolve);
        // League nights with a puzzle plan: a result typed without a puzzle takes the planned one
        $plannedPuzzles = $this->plannedRoundPuzzles->ofRounds(array_map(strval(...), array_keys($toSolve, 1, true)));

        $rounds = [];
        foreach ($rows as $schedulePosition => $row) {
            /** @var array{id: string, name: string, category: string, team_size: null|int, starts_at: string, timezone: null|string, badge_background_color: null|string, stopwatch_status: null|string, stopwatch_started_at: null|string, results_published_at: null|string, table_numbers_off: bool, puzzle_format: string, puzzles_to_solve: null|int, table_labels: null|string, registration_capacity: null|int, registers_whole_teams: bool, pieces_count: null|int, divisions: null|string, is_league_night: bool} $row */
            $roundId = strtolower($row['id']);
            $startsAt = new DateTimeImmutable($row['starts_at']);
            $color = RoundBadgeColor::background($row['badge_background_color'], $schedulePosition);

            $rounds[] = new ParticipantsSheetRound(
                id: $roundId,
                name: $row['name'],
                category: $row['category'],
                teamSize: $row['category'] === 'team' ? $row['team_size'] : null,
                startsAt: $startsAt,
                timezone: RoundTimezone::resolve($row['timezone'], $countryCode, $seriesCountryCode),
                // A countdown to a scheduled start has not started the round yet (RoundStopwatchStatus)
                started: RoundStopwatchStatus::hasStarted(
                    $row['stopwatch_status'],
                    $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null,
                    $now,
                ) || $startsAt <= $now,
                color: $color,
                textColor: RoundBadgeColor::text($color),
                tableNumbersOff: $row['table_numbers_off'],
                piecesCount: $row['pieces_count'],
                resultsPublished: $row['results_published_at'] !== null,
                urls: [
                    'liveEntry' => $this->urlGenerator->generate('live_results', ['roundId' => $roundId]),
                    'resultsDesk' => $this->urlGenerator->generate('results_desk', ['roundId' => $roundId]),
                    // Nobody is seated at an online event
                    'seating' => $isOnline ? null : $this->urlGenerator->generate('round_seating', ['roundId' => $roundId]),
                    'edit' => $this->urlGenerator->generate('edit_competition_round', ['roundId' => $roundId]),
                ],
                puzzleFormat: $puzzleFormats[$roundId] ?? null,
                divisions: RoundDivision::listFromJson($row['divisions']),
                tableLabels: TableLabels::fromStored($row['table_labels']),
                isLeagueNight: $row['is_league_night'],
                plannedPuzzles: $plannedPuzzles[$roundId] ?? [],
                registrationCapacity: $registrationByRound ? $row['registration_capacity'] : null,
                registersWholeTeams: $registrationByRound && $row['registers_whole_teams'],
            );
        }

        usort($rounds, static fn (ParticipantsSheetRound $a, ParticipantsSheetRound $b): int => [$a->startsAt, $a->name, $a->id] <=> [$b->startsAt, $b->name, $b->id]);

        return $rounds;
    }

    /**
     * Every participant of the event (removed ones too) by name - or the one asked for. `$registrationManaged` null =
     * read it with the people.
     *
     * A waitlisted person's place in the line is counted over the whole event's waitlist (a window over every row of
     * the event, the one asked for picked afterwards) by GetEventAttendance's rule: first come first served by
     * `registered_at` (none = first), then id - the line the waitlisted player sees on the event page.
     *
     * An event with a round using online timing gives every person their personal link (the read-only "Personal link"
     * column, docs/features/online-competitions/README.md §5.4) - a removed person none; the event's online timing is
     * read once in the same statement, every other event's state stays as it was.
     *
     * Phone numbers are there where the event asks for one, or somebody has one (registration.md "Phone number") - read
     * the same way, once.
     *
     * @return list<ParticipantsSheetPerson>
     */
    private function people(string $competitionId, null|string $participantId, null|bool $registrationManaged, null|string $viewerPlayerId, null|RegistrationAnswersOfEvent $answers = null): array
    {
        $onlyOne = $participantId !== null ? 'WHERE sheet_person.id = :participantId' : '';
        $parameters = ['competitionId' => $competitionId];

        if ($participantId !== null) {
            $parameters['participantId'] = $participantId;
        }

        $waitlisted = RegistrationStatus::Waitlisted->value;
        $asksForPhone = GetRegistrationPhones::sqlAsked('asking');

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT sheet_person.*
FROM (
    SELECT
        cp.id,
        cp.name,
        cp.country,
        cp.external_id,
        cp.organizer_note,
        cp.email,
        cp.claim_invited_at,
        cp.claim_invitations_refused_at,
        cp.source,
        cp.deleted_at,
        cp.connected_at,
        cp.connected_via,
        cp.registration_status,
        cp.registered_at,
        -- Removed where people choose their rounds: what they had paid is still theirs when they come back
        CASE WHEN cp.deleted_at IS NOT NULL AND c.registration_by_round
            THEN GREATEST(cp.paid_at, (SELECT MAX(crr.paid_at) FROM competition_round_registration crr WHERE crr.participant_id = cp.id))
            ELSE cp.paid_at
        END AS paid_at,
        cp.checked_in_at,
        CASE WHEN cp.deleted_at IS NULL AND cp.registration_status = '{$waitlisted}' THEN ROW_NUMBER() OVER (
            PARTITION BY cp.deleted_at IS NULL AND cp.registration_status IS NOT DISTINCT FROM '{$waitlisted}'
            ORDER BY COALESCE(cp.registered_at, '-infinity'), cp.id
        ) END AS waitlist_position,
        c.registration_managed,
        c.registration_by_round,
        c.registration_has_own_questions,
        p.id AS player_id,
        p.name AS player_name,
        p.code AS player_code,
        p.country AS player_country,
        p.avatar AS player_avatar,
        {$this->privateProfileAccess->sqlIsPrivate('p')} AS player_is_private,
        cp.online_token,
        CASE WHEN cp.player_id IS NULL THEN (SELECT gr.email FROM guest_registration gr WHERE gr.participant_id = cp.id) END AS guest_email,
        (
            SELECT EXISTS (
                SELECT 1
                FROM online_round
                INNER JOIN competition_round online_timing_round ON online_timing_round.id = online_round.round_id
                WHERE online_timing_round.competition_id = :competitionId
            )
        ) AS uses_online_timing,
        cp.phone,
        cp.name_hidden_at IS NOT NULL AS name_hidden,
        cp.name_deleted_at IS NOT NULL AS name_deleted,
        (
            SELECT EXISTS (SELECT 1 FROM competition asking WHERE asking.id = :competitionId AND {$asksForPhone})
                OR EXISTS (SELECT 1 FROM competition_participant with_phone WHERE with_phone.competition_id = :competitionId AND with_phone.phone IS NOT NULL)
        ) AS has_phones
    FROM competition_participant cp
    INNER JOIN competition c ON c.id = cp.competition_id
    LEFT JOIN player p ON p.id = cp.player_id
    WHERE cp.competition_id = :competitionId
) AS sheet_person
{$onlyOne}
ORDER BY sheet_person.name, sheet_person.id
SQL,
            $parameters,
        );

        $playerIds = [];
        foreach ($rows as $row) {
            /** @var array{player_id: null|string} $row */
            if ($row['player_id'] !== null) {
                $playerIds[] = strtolower($row['player_id']);
            }
        }

        // One statement more, only where people choose their rounds (registration.md "Per round")
        /** @var array{registration_managed: bool, registration_by_round: bool, registration_has_own_questions: bool}|null $first */
        $first = $rows[0] ?? null;
        $places = match (true) {
            $first === null || $first['registration_managed'] === false || $first['registration_by_round'] === false => null,
            $participantId !== null => [strtolower($participantId) => $this->getRoundRegistrations->ofParticipant($competitionId, $participantId)],
            default => $this->getRoundRegistrations->ofCompetition($competitionId),
        };

        // The answers of the one asked for - of everybody they come along
        $answers ??= $participantId !== null && $first !== null && $first['registration_has_own_questions'] ? $this->registrationAnswers->atEvent($competitionId, $participantId) : null;

        $resultRounds = $this->playerResultRounds($competitionId, $playerIds, $participantId !== null);
        $viewerPlayerId = $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null;

        $people = [];
        foreach ($rows as $row) {
            /** @var array{id: string, name: string, country: null|string, external_id: null|string, organizer_note: null|string, email: null|string, claim_invited_at: null|string, claim_invitations_refused_at: null|string, source: string, deleted_at: null|string, connected_at: null|string, connected_via: null|string, registration_status: null|string, registered_at: null|string, paid_at: null|string, checked_in_at: null|string, waitlist_position: null|int|string, registration_managed: bool, registration_by_round: bool, player_id: null|string, player_name: null|string, player_code: null|string, player_country: null|string, player_avatar: null|string, player_is_private: null|bool, online_token: null|string, guest_email: null|string, uses_online_timing: bool, phone: null|string, name_hidden: bool, name_deleted: bool, has_phones: bool} $row */
            $playerId = $row['player_id'] !== null ? strtolower($row['player_id']) : null;
            $managed = $registrationManaged ?? $row['registration_managed'];
            // A removed participant's link opens nothing any more (OnlineAccess) - not shown
            $onlineToken = $row['deleted_at'] === null ? $row['online_token'] : null;

            $people[] = new ParticipantsSheetPerson(
                id: strtolower($row['id']),
                name: $row['name'],
                country: $row['country'],
                externalId: $row['external_id'],
                note: $row['organizer_note'],
                email: $row['email'],
                invitedAt: self::date($row['claim_invited_at']),
                invitationsRefused: $row['claim_invitations_refused_at'] !== null,
                source: $row['source'],
                removedAt: self::date($row['deleted_at']),
                connectedAt: self::date($row['connected_at']),
                linkedVia: $playerId !== null ? $row['connected_via'] : null,
                player: $playerId !== null ? $this->player(
                    playerId: $playerId,
                    name: $row['player_name'],
                    code: (string) $row['player_code'],
                    country: $row['player_country'],
                    avatar: $row['player_avatar'],
                    privateToViewer: $row['player_is_private'] === true && $playerId !== $viewerPlayerId,
                ) : null,
                registration: $managed && $places !== null ? ParticipantsSheetRegistration::byRound(
                    eventStatus: RegistrationStatus::tryFrom((string) $row['registration_status']) ?? RegistrationStatus::Reserved,
                    registeredAt: self::date($row['registered_at']),
                    waitlistPosition: $row['waitlist_position'] !== null ? (int) $row['waitlist_position'] : null,
                    rounds: $places[strtolower($row['id'])] ?? new PersonsRounds(),
                    eventPaidAt: self::date($row['paid_at']),
                    eventCheckedInAt: self::date($row['checked_in_at']),
                ) : ($managed ? new ParticipantsSheetRegistration(
                    // A row without a status holds a spot - it reads as reserved
                    status: RegistrationStatus::tryFrom((string) $row['registration_status']) ?? RegistrationStatus::Reserved,
                    registeredAt: self::date($row['registered_at']),
                    paidAt: self::date($row['paid_at']),
                    checkedInAt: self::date($row['checked_in_at']),
                    waitlistPosition: $row['waitlist_position'] !== null ? (int) $row['waitlist_position'] : null,
                ) : null),
                playerResultRounds: $playerId !== null ? ($resultRounds[$playerId] ?? []) : [],
                online: $row['uses_online_timing'] ? new ParticipantsSheetOnlineLink(
                    link: $onlineToken !== null ? OnlineLinkUrl::generate($this->urlGenerator, $onlineToken) : null,
                ) : null,
                guestEmail: $row['guest_email'],
                phone: $row['phone'],
                hasPhones: $row['has_phones'],
                isNameHidden: $row['name_hidden'],
                isNameDeleted: $row['name_deleted'],
                answers: $answers?->of(strtolower($row['id']), array_keys($places[strtolower($row['id'])]->rounds ?? [])),
            );
        }

        return $people;
    }

    /**
     * `$privateToViewer`: the profile is private and the viewer is neither on its allow list (PrivateProfileAccess,
     * already in the SQL) nor the player themselves.
     */
    private function player(string $playerId, null|string $name, string $code, null|string $country, null|string $avatar, bool $privateToViewer): ParticipantsSheetPlayer
    {
        if ($privateToViewer || $this->hiddenPlayers->isHidden($playerId)) {
            return ParticipantsSheetPlayer::withheld($playerId);
        }

        return ParticipantsSheetPlayer::visible(
            id: $playerId,
            name: $name,
            code: $code,
            country: $country,
            avatar: $avatar !== null ? $this->imageThumbnail->thumbnailUrl($avatar, 'puzzle_small') : null,
            profileUrl: $this->urlGenerator->generate('player_profile', ['playerId' => $playerId]),
        );
    }

    /**
     * The rounds of the event in which each linked player has a time - their own, or as a member of a pair/team (the
     * import's results guard, D11; suspicious times included - a time is a time there).
     *
     * @param list<string> $playerIds
     * @return array<string, list<string>> player id => round ids
     */
    private function playerResultRounds(string $competitionId, array $playerIds, bool $onlyThesePlayers): array
    {
        if ($playerIds === []) {
            return [];
        }

        $parameters = ['competitionId' => $competitionId];
        $trackers = '';
        $members = '';

        if ($onlyThesePlayers) {
            $parameters['playerId'] = $playerIds[0];
            $trackers = 'AND pst.player_id = :playerId';
            $members = 'AND ptm.player_id = :playerId';
        }

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT pst.player_id, pst.competition_round_id AS round_id
FROM puzzle_solving_time pst
INNER JOIN competition_round cr ON cr.id = pst.competition_round_id
WHERE cr.competition_id = :competitionId
    -- Not an imported event result nobody has claimed yet (docs/features/event-results-import/README.md)
    AND pst.player_id IS NOT NULL
    {$trackers}
UNION
SELECT ptm.player_id, pst.competition_round_id AS round_id
FROM puzzle_solving_time pst
INNER JOIN competition_round cr ON cr.id = pst.competition_round_id
INNER JOIN puzzling_team_member ptm ON ptm.team_id = pst.puzzling_team_id
WHERE cr.competition_id = :competitionId
    AND ptm.player_id IS NOT NULL
    {$members}
ORDER BY round_id
SQL,
            $parameters,
        );

        $rounds = [];
        foreach ($rows as $row) {
            /** @var array{player_id: string, round_id: string} $row */
            $rounds[strtolower($row['player_id'])][] = strtolower($row['round_id']);
        }

        return $rounds;
    }

    /**
     * Every place of a person in a round of the event - removed people's too.
     *
     * @param array<string, true> $soloRounds
     * @param array<string, true> $pickRounds
     * @param array<string, true> $divisionRounds rounds that use divisions
     * @return list<ParticipantsSheetPlace>
     */
    private function places(string $competitionId, array $soloRounds, array $pickRounds, array $divisionRounds): array
    {
        $automaticPlace = OnlineAutomaticResult::sql('cpr.id', 'cpr');
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cpr.id,
    cpr.participant_id,
    cpr.round_id,
    cpr.team_id,
    cpr.table_number,
    cpr.result_seconds,
    cpr.result_pieces_placed,
    cpr.result_did_not_start,
    cpr.result_missing_pieces,
    cpr.result_in_extra_time,
    cpr.qualified_at,
    cpr.result_entered_at,
    cpr.result_puzzles,
    cpr.division_id,
    entered_by.name AS entered_by_name,
    entered_by.code AS entered_by_code,
    {$automaticPlace} AS entered_automatically
FROM competition_participant_round cpr
INNER JOIN competition_round cr ON cr.id = cpr.round_id
-- A result online timing recorded by itself (the puzzler's tap) is nobody's entry - never the organiser's (OnlineAutomaticResult)
LEFT JOIN player entered_by ON entered_by.id = cpr.result_entered_by_id AND NOT {$automaticPlace}
WHERE cr.competition_id = :competitionId
ORDER BY cpr.id
SQL,
            ['competitionId' => $competitionId],
        );

        $places = [];
        foreach ($rows as $row) {
            /** @var array{id: string, participant_id: string, round_id: string, team_id: null|string, table_number: null|int, result_seconds: null|int, result_pieces_placed: null|int, result_did_not_start: bool, result_missing_pieces: null|int, result_in_extra_time: bool, qualified_at: null|string, result_entered_at: null|string, result_puzzles: null|string, division_id: null|string, entered_by_name: null|string, entered_by_code: null|string, entered_automatically: bool} $row */
            $roundId = strtolower($row['round_id']);
            // The official record of a pair/team round lives on the team
            $solo = isset($soloRounds[$roundId]);

            $places[] = new ParticipantsSheetPlace(
                id: strtolower($row['id']),
                participantId: strtolower($row['participant_id']),
                roundId: $roundId,
                teamId: $row['team_id'] !== null ? strtolower($row['team_id']) : null,
                table: $solo ? $row['table_number'] : null,
                result: $solo ? RoundEntryResult::fromColumns($row['result_seconds'], $row['result_pieces_placed'], $row['result_did_not_start'], $row['result_in_extra_time']) : RoundEntryResult::none(),
                qualified: $solo && $row['qualified_at'] !== null,
                enteredAt: $solo ? self::date($row['result_entered_at']) : null,
                enteredBy: $solo ? self::enteredBy($row['entered_by_name'], $row['entered_by_code']) : null,
                puzzlesUsed: $solo && isset($pickRounds[$roundId]),
                puzzles: $solo && isset($pickRounds[$roundId]) ? RoundEntryPuzzles::fromStored($row['result_puzzles']) : null,
                missingPieces: $solo ? $row['result_missing_pieces'] : null,
                // A solo entry carries its own division; a pair's/team's is on the team
                divisionUsed: $solo && isset($divisionRounds[$roundId]),
                division: $solo && $row['division_id'] !== null ? strtolower($row['division_id']) : null,
                enteredAutomatically: $solo && $row['entered_automatically'],
            );
        }

        return $places;
    }

    /**
     * @param array<string, true> $pickRounds
     * @param array<string, true> $divisionRounds rounds that use divisions
     * @return list<ParticipantsSheetTeam>
     */
    private function teams(string $competitionId, array $pickRounds, array $divisionRounds): array
    {
        $automaticTeam = OnlineAutomaticResult::sql('ct.online_captain_round_id', 'ct');
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    ct.id,
    ct.round_id,
    ct.name,
    ct.table_number,
    ct.result_seconds,
    ct.result_pieces_placed,
    ct.result_did_not_start,
    ct.result_missing_pieces,
    ct.result_in_extra_time,
    ct.result_line_up,
    ct.qualified_at,
    ct.result_entered_at,
    ct.result_puzzles,
    ct.division_id,
    entered_by.name AS entered_by_name,
    entered_by.code AS entered_by_code,
    {$automaticTeam} AS entered_automatically
FROM competition_team ct
INNER JOIN competition_round cr ON cr.id = ct.round_id
LEFT JOIN player entered_by ON entered_by.id = ct.result_entered_by_id AND NOT {$automaticTeam}
WHERE cr.competition_id = :competitionId
-- Ids are UUIDv7 for teams created on the site: the order they were made in
ORDER BY ct.id
SQL,
            ['competitionId' => $competitionId],
        );

        $teams = [];
        foreach ($rows as $row) {
            /** @var array{id: string, round_id: string, name: null|string, table_number: null|int, result_seconds: null|int, result_pieces_placed: null|int, result_did_not_start: bool, result_missing_pieces: null|int, result_in_extra_time: bool, result_line_up: null|string, qualified_at: null|string, result_entered_at: null|string, result_puzzles: null|string, division_id: null|string, entered_by_name: null|string, entered_by_code: null|string, entered_automatically: bool} $row */
            $roundId = strtolower($row['round_id']);
            $teams[] = new ParticipantsSheetTeam(
                id: strtolower($row['id']),
                roundId: $roundId,
                name: $row['name'],
                table: $row['table_number'],
                result: RoundEntryResult::fromColumns($row['result_seconds'], $row['result_pieces_placed'], $row['result_did_not_start'], $row['result_in_extra_time']),
                qualified: $row['qualified_at'] !== null,
                enteredAt: self::date($row['result_entered_at']),
                enteredBy: self::enteredBy($row['entered_by_name'], $row['entered_by_code']),
                puzzlesUsed: isset($pickRounds[$roundId]),
                puzzles: isset($pickRounds[$roundId]) ? RoundEntryPuzzles::fromStored($row['result_puzzles']) : null,
                missingPieces: $row['result_missing_pieces'],
                divisionUsed: isset($divisionRounds[$roundId]),
                division: $row['division_id'] !== null ? strtolower($row['division_id']) : null,
                lineUp: $row['result_line_up'] !== null ? RoundEntryLineUp::tryFrom($row['result_line_up']) : null,
                enteredAutomatically: $row['entered_automatically'],
            );
        }

        return $teams;
    }

    private static function enteredBy(null|string $name, null|string $code): null|string
    {
        return PlayerDisplayName::orNull($name, $code);
    }

    private static function date(null|string $value): null|DateTimeImmutable
    {
        return $value !== null ? new DateTimeImmutable($value) : null;
    }
}
