<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantTicket;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterEvent;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterEventPlan;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterPlan;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterRound;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterTargets;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterTeamPlan;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportPlanner;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\League\LeagueEntrantUpsert;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use SpeedPuzzling\Web\Value\ParticipantImportMode;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use SpeedPuzzling\Web\Value\Roster\RosterTeam;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A league roster's plan (docs/features/leagues/roster-import.md "Into a league"): each team gets a division, a venue
 * event and a side - the organiser's choice for the team, else for its ticket type, else what the league knows (a known
 * team's division and side, the venue its ticket is entered at), else a guess from the ticket's title (a division's name,
 * a weekday only one venue plays on, a place named in it; one division or one venue = that one). A venue is an event, or
 * one place of an event holding several (J16, the nights carry their place): the team gets only that place's nights and,
 * without a side of its own, the place's side. Its rounds = the venue's league rounds of the division (make-ups are
 * added by hand), on the title's weekday when it names one.
 *
 * A late sign-up - a new team of a league that already has teams - joins only the nights that are not over yet: no
 * result recorded in the round and its start not past; a known team keeps the nights it is entered in and is added only
 * to those not over. A first import (no team yet) enters every night, past ones included, because backfilling a season
 * is a main use. A team with no such night left is refused (season over).
 *
 * The league side mirrors UpsertLeagueEntrantsHandler read-only: a ticket of a removed team is skipped (and not entered
 * at any venue either), a known ticket keeps the team's division. Each venue is planned by the event's own participant
 * import planner (update only, the roster table with the captain carrying the ticket) - so a re-import duplicates
 * nothing and a partner column fills a captain-only pair.
 */
readonly final class LeagueRosterPlanner
{
    private const array WEEKDAYS = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];

    public function __construct(
        private ParticipantImportPlanner $planner,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<mixed> $choices as stashed (ParticipantImportStash::saveChoices()): tickets / teams => key => division, event, side
     */
    public function plan(RosterTable $table, LeagueRosterTargets $targets, array $choices): LeagueRosterPlan
    {
        $teams = [];

        foreach ($table->teams as $team) {
            $teams[] = $this->planTeam($team, $targets, self::choiceOf($choices, 'teams', LeagueEntrant::externalIdKey($team->externalId)), self::choiceOf($choices, 'tickets', ColumnMapping::ticketKey($team->title)));
        }

        $teams = self::confirmRenamedOrders($teams, $choices);
        $teams = self::refuseOverTheLimit($teams, $targets);

        $events = [];
        $teamMessages = [];

        foreach ($targets->events as $event) {
            $ofEvent = array_values(array_filter($teams, static fn (LeagueRosterTeamPlan $team): bool => $team->isImported() && $team->rounds !== [] && $team->eventId === $event->id));

            if ($ofEvent !== []) {
                $eventPlan = $this->planEvent($event, $ofEvent, $targets);
                $events[] = $eventPlan;
                $tickets = [];

                $captainOnly = [];

                foreach ($ofEvent as $team) {
                    $tickets[$team->team->row] = $team->team->externalId;
                    $captainOnly[$team->team->row] = trim($team->team->partner) === '';
                }

                $tooFewSaid = [];

                // The venue's row messages on the team they are about - row numbers said as its ticket
                foreach ($eventPlan->plan->rows as $row) {
                    if ($row->teamRow === null || !isset($tickets[$row->teamRow])) {
                        continue;
                    }

                    foreach ($row->messages as $message) {
                        // The venue's planner says "only 1 of 2 people" for every night: a captain-only team's row
                        // already says "partner later", any other team hears it once
                        if (str_ends_with($message->getMessage(), '.too_few_members')) {
                            if ($captainOnly[$row->teamRow] || isset($tooFewSaid[$row->teamRow])) {
                                continue;
                            }

                            $tooFewSaid[$row->teamRow] = true;
                        }

                        $parameters = $message->getParameters();

                        if (isset($parameters['%row%'])) {
                            $parameters['%row%'] = $tickets[$row->teamRow];
                        }

                        $teamMessages[$row->teamRow][] = new TranslatableMessage($message->getMessage(), $parameters, $message->getDomain());
                    }

                    // A ticket that matches a participant renames them from the file - said plainly (a linked player too)
                    foreach ($row->changes as $change) {
                        if ($change['field'] === 'name' && $change['before'] !== null && $change['after'] !== null && $change['before'] !== $change['after']) {
                            $teamMessages[$row->teamRow][] = new TranslatableMessage('league_roster.preview.name_from_file', ['%old%' => $change['before'], '%new%' => $change['after']]);
                        }
                    }
                }
            }
        }

        $upserts = [];

        foreach ($teams as $team) {
            if ($team->isImported()) {
                $upserts[] = new LeagueEntrantUpsert([$team->team->externalId], $team->team->name(), $team->divisionId, $team->sideId);
            }
        }

        $fingerprint = hash('sha256', json_encode([
            $targets->stateHash,
            array_map(static fn (LeagueRosterEventPlan $event): array => [$event->event->id, $event->plan->fingerprint], $events),
            array_map(static fn (LeagueEntrantUpsert $upsert): array => [$upsert->externalIds, $upsert->name, $upsert->divisionId, $upsert->groupId], $upserts),
        ], JSON_THROW_ON_ERROR));

        return new LeagueRosterPlan($teams, $events, $upserts, $targets->stateHash, $fingerprint, $teamMessages);
    }

    /**
     * An order of several tickets is numbered by (title, team answer) - a late or changed answer can swap its numbers,
     * and a known ticket then takes the other team's name. When a known ticket of such an order changes its name, the
     * order's teams wait for the organiser's "These teams are right" (choices `orders`).
     *
     * @param list<LeagueRosterTeamPlan> $teams
     * @param array<mixed> $choices
     * @return list<LeagueRosterTeamPlan>
     */
    private static function confirmRenamedOrders(array $teams, array $choices): array
    {
        $byOrder = [];

        foreach ($teams as $index => $team) {
            $byOrder[LeagueEntrant::externalIdKey($team->team->orderNumber)][] = $index;
        }

        $confirmed = is_array($choices['orders'] ?? null) ? $choices['orders'] : [];

        foreach ($byOrder as $order => $indexes) {
            if (count($indexes) < 2 || ($confirmed[$order] ?? null) === 'confirmed') {
                continue;
            }

            $renamed = false;

            foreach ($indexes as $index) {
                $team = $teams[$index];
                $renamed = $renamed || ($team->status === LeagueRosterTeamPlan::KNOWN && $team->knownName !== null && $team->knownName !== $team->team->name());
            }

            if (!$renamed) {
                continue;
            }

            foreach ($indexes as $index) {
                $team = $teams[$index];

                if ($team->isImported() || $team->status === LeagueRosterTeamPlan::NEEDS_CHOICE) {
                    $teams[$index] = new LeagueRosterTeamPlan($team->team, LeagueRosterTeamPlan::NEEDS_CHOICE, $team->divisionId, $team->eventId, $team->sideId, [], $team->knownName, orderToConfirm: true, place: $team->place);
                }
            }
        }

        return array_values($teams);
    }

    /**
     * More new teams than the league may hold (League::MAX_ENTRANTS, removed ones counted): the ones past it are refused.
     *
     * @param list<LeagueRosterTeamPlan> $teams
     * @return list<LeagueRosterTeamPlan>
     */
    private static function refuseOverTheLimit(array $teams, LeagueRosterTargets $targets): array
    {
        $count = $targets->teamCount;

        foreach ($teams as $index => $team) {
            if ($team->status === LeagueRosterTeamPlan::NEW && ++$count > League::MAX_ENTRANTS) {
                $teams[$index] = self::refused($team->team, LeagueRosterTeamPlan::TOO_MANY_TEAMS, $team->knownName);
            }
        }

        return $teams;
    }

    private static function refused(RosterTeam $team, string $reason, null|string $knownName = null): LeagueRosterTeamPlan
    {
        return new LeagueRosterTeamPlan($team, LeagueRosterTeamPlan::REFUSED, null, null, null, [], $knownName, refusal: $reason);
    }

    /**
     * @param array{division: null|string, event: null|string, side: null|string} $teamChoice
     * @param array{division: null|string, event: null|string, side: null|string} $ticketChoice
     */
    private function planTeam(RosterTeam $team, LeagueRosterTargets $targets, array $teamChoice, array $ticketChoice): LeagueRosterTeamPlan
    {
        $key = LeagueEntrant::externalIdKey($team->externalId);
        $known = $targets->teamsByTicket[$key] ?? null;

        // The division of a known team is the league's: the import only fills an empty one
        $division = $known['divisionId'] ?? null;
        $division ??= self::pick($teamChoice['division'], $ticketChoice['division'], self::guessDivision($team->title, $targets), $targets->hasDivision(...));
        $weekday = self::weekdayOf($team->title);
        // Entered at one place of an event holding several: it stays there (a stale choice or another title never moves
        // it to another place); else the organiser's choice, else where it is entered, else the guess - entered at
        // several places, only a choice settles it
        $placed = self::placedVenue($key, $targets);
        $venueKey = $placed !== null && str_contains($placed, '|') && $targets->venue($placed) !== null ? $placed : self::pick(
            $teamChoice['event'],
            $ticketChoice['event'],
            $placed ?? self::guessVenue($team->title, $weekday, $division, $targets),
            static fn (string $id): bool => $targets->venue($id) !== null,
        );
        $venue = $venueKey !== null ? $targets->venue($venueKey) : null;
        $event = $venue['eventId'] ?? null;
        $place = $venue['place'] ?? null;
        $rounds = $event !== null ? ($targets->event($event)?->roundsOf($division, $weekday, $place) ?? []) : [];
        // Its own side, else the organiser's choice, else the side of the place it plays at
        $side = $known['sideId'] ?? null;
        $side ??= self::pick($teamChoice['side'], $ticketChoice['side'], $venue['sideId'] ?? null, $targets->hasSide(...));

        if ($known !== null && $known['removed']) {
            return new LeagueRosterTeamPlan($team, LeagueRosterTeamPlan::REMOVED, $division, $event, $side, [], $known['name'], place: $place);
        }

        // What UpsertLeagueEntrantsHandler (and the venue's planner) would refuse - said on the team's row, not after Confirm
        $refusal = match (true) {
            $team->captainRepeated => LeagueRosterTeamPlan::CAPTAIN_TWICE,
            trim($team->name()) === '' => LeagueRosterTeamPlan::NO_NAME,
            mb_strlen(trim($team->name())) > LeagueEntrant::NAME_MAX_LENGTH => LeagueRosterTeamPlan::NAME_TOO_LONG,
            mb_strlen($key) > LeagueEntrantTicket::EXTERNAL_ID_MAX_LENGTH => LeagueRosterTeamPlan::TICKET_TOO_LONG,
            default => null,
        };

        if ($refusal !== null) {
            return self::refused($team, $refusal, $known['name'] ?? null);
        }

        $needsChoice = $event === null || $rounds === [] || ($targets->divisions !== [] && $division === null);
        $joinsFromWeek = null;
        $joinsNoNight = false;

        // Once the league has teams, nobody is added to a night that is over - a known team keeps the nights it is in
        if ($targets->teamCount > 0 && !$needsChoice) {
            $now = $this->clock->now();
            $entered = $targets->roundsOfTicket[$key] ?? [];
            $kept = array_values(array_filter(
                $targets->event((string) $event)->rounds ?? [],
                static fn (LeagueRosterRound $round): bool => in_array($round->id, $rounds, true)
                    && (in_array($round->id, $entered, true) || ($round->recorded === false && ($round->latestStartsAt ?? $round->startsAt) >= $now)),
            ));

            // Every night at its venue is over: the team is still added to the league, entered at no night - the
            // organiser adds nights on the weeks page (a later re-import enters it there)
            $joinsNoNight = $kept === [];
            $rounds = array_values(array_unique(array_map(static fn (LeagueRosterRound $round): string => $round->id, $kept)));

            if ($known === null && $kept !== []) {
                $joinsFromWeek = min(array_map(static fn (LeagueRosterRound $round): int => $round->week, $kept));
            }
        }

        return new LeagueRosterTeamPlan(
            team: $team,
            status: $needsChoice ? LeagueRosterTeamPlan::NEEDS_CHOICE : ($known !== null ? LeagueRosterTeamPlan::KNOWN : LeagueRosterTeamPlan::NEW),
            divisionId: $division,
            eventId: $event,
            sideId: $side,
            rounds: $needsChoice ? [] : $rounds,
            knownName: $known['name'] ?? null,
            place: $place,
            joinsFromWeek: $joinsFromWeek,
            joinsNoNight: $joinsNoNight,
        );
    }

    /**
     * @param list<LeagueRosterTeamPlan> $teams
     */
    private function planEvent(LeagueRosterEvent $event, array $teams, LeagueRosterTargets $targets): LeagueRosterEventPlan
    {
        [$rounds, $divisions] = $this->planner->roundsAndDivisions($event->id);
        $tickets = [];
        $ticketDivisions = [];
        $rosterTeams = [];

        foreach ($teams as $team) {
            // The event's division of the same name as the league's, when the event has one - the two never mix otherwise
            $competitionDivision = null;
            $leagueDivision = mb_strtolower(trim((string) $targets->divisionName($team->divisionId)));

            foreach ($divisions as $candidate) {
                if ($leagueDivision !== '' && mb_strtolower(trim($candidate->name)) === $leagueDivision) {
                    $competitionDivision = $candidate->id;
                }
            }

            $label = implode(',', $team->rounds) . '|' . $competitionDivision;
            $key = ColumnMapping::ticketKey($label);
            $tickets[$key] = implode(ColumnMapping::TICKET_ROUNDS_SEPARATOR, $team->rounds);

            if ($competitionDivision !== null) {
                $ticketDivisions[$key] = $competitionDivision;
            }

            $rosterTeams[] = new RosterTeam(
                row: $team->team->row,
                externalId: $team->team->externalId,
                orderNumber: $team->team->orderNumber,
                captain: $team->team->captain,
                team: $team->team->name(),
                partner: $team->team->partner,
                title: $label,
                email: $team->team->email,
            );
        }

        $sheet = (new RosterTable(teams: $rosterTeams, hasTitle: true))->toSheet();
        $hasDivisions = $divisions !== [];
        $detected = ColumnMapping::detect($sheet->headers, $rounds, $hasDivisions, captainCarriesTicket: true);
        $mapping = ColumnMapping::fromQuery($detected->toQuery($sheet->headers), $sheet->headers, $rounds, $hasDivisions, $tickets, $ticketDivisions, true);
        $rows = $mapping->toRows($sheet);

        return new LeagueRosterEventPlan($event, $rows, $this->planner->plan($event->id, $rows, ParticipantImportMode::Update));
    }

    /**
     * @param callable(string): bool $valid
     */
    private static function pick(null|string $team, null|string $ticket, null|string $fallback, callable $valid): null|string
    {
        foreach ([$team, $ticket, $fallback] as $candidate) {
            if ($candidate !== null && $candidate !== '' && $valid($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * What a ticket's title says by itself, for the ticket type's choices ("From the title: Competitive").
     *
     * @return array{division: null|string, event: null|string} ids
     */
    public static function readFromTitle(string $title, null|string $chosenDivision, LeagueRosterTargets $targets): array
    {
        $division = self::guessDivision($title, $targets);

        return ['division' => $division, 'event' => self::guessVenue($title, self::weekdayOf($title), $chosenDivision ?? $division, $targets)];
    }

    private static function guessDivision(string $title, LeagueRosterTargets $targets): null|string
    {
        if (count($targets->divisions) === 1) {
            return $targets->divisions[0]['id'];
        }

        $found = [];

        foreach ($targets->divisions as $division) {
            if ($title !== '' && preg_match('/\b' . preg_quote(mb_strtolower($division['name']), '/') . '\b/u', mb_strtolower($title)) === 1) {
                $found[] = $division['id'];
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Where a ticket is entered already, as a venue (a re-import keeps the team there). At an event holding several places:
     * the place of the nights it is entered in - entered at several (or at nights without one), it is asked, never moved
     * to another place by a guess ('' = asked).
     */
    private static function placedVenue(string $ticket, LeagueRosterTargets $targets): null|string
    {
        $eventId = $targets->eventOfTicket[$ticket] ?? null;

        if ($eventId === null) {
            return null;
        }

        $event = $targets->event($eventId);

        if ($event === null || $event->places() === []) {
            return $eventId;
        }

        $places = array_values(array_unique(array_map(LeagueRosterEvent::placeKey(...), $targets->placesOfTicket[$ticket] ?? [])));

        // '' is never a venue: the team is asked instead of guessed
        return count($places) === 1 ? LeagueRosterTargets::venueKey($eventId, $places[0]) : '';
    }

    /**
     * The one venue, else the one place the ticket's title names (the longest when one name holds another: "Harbour Hall
     * Annex" over "Harbour Hall"), else the one venue playing on the title's weekday
     */
    private static function guessVenue(string $title, null|int $weekday, null|string $division, LeagueRosterTargets $targets): null|string
    {
        $venues = $targets->venues();

        if (count($venues) === 1) {
            return $venues[0]['id'];
        }

        $titleKey = LeaguePlaceName::key($title);
        $named = array_values(array_filter($venues, static fn (array $venue): bool => $venue['place'] !== null && $titleKey !== ''
            && preg_match('/(?<!\w)' . preg_quote(LeaguePlaceName::key($venue['place']), '/') . '(?!\w)/u', $titleKey) === 1));
        // A name inside another matched name ("Harbour Hall" in "Harbour Hall Annex") is not a match of its own
        $named = array_values(array_filter($named, static function (array $venue) use ($named): bool {
            foreach ($named as $other) {
                $key = LeaguePlaceName::key($venue['place']);
                $otherKey = LeaguePlaceName::key($other['place']);

                if ($otherKey !== $key && str_contains($otherKey, $key)) {
                    return false;
                }
            }

            return true;
        }));

        if (count($named) === 1) {
            return $named[0]['id'];
        }

        if ($weekday === null) {
            return null;
        }

        $found = array_values(array_filter($venues, static fn (array $venue): bool => $targets->event($venue['eventId'])?->playsOn($division, $weekday, $venue['place']) === true));

        return count($found) === 1 ? $found[0]['id'] : null;
    }

    private static function weekdayOf(string $title): null|int
    {
        $found = null;

        foreach (self::WEEKDAYS as $name => $day) {
            // "Tuesdays - Team of 2" names the night too
            if (preg_match('/\b' . $name . 's?\b/', mb_strtolower($title)) === 1) {
                if ($found !== null) {
                    return null;
                }

                $found = $day;
            }
        }

        return $found;
    }

    /**
     * @param array<mixed> $choices
     * @return array{division: null|string, event: null|string, side: null|string}
     */
    private static function choiceOf(array $choices, string $kind, string $key): array
    {
        $choice = is_array($choices[$kind] ?? null) && is_array($choices[$kind][$key] ?? null) ? $choices[$kind][$key] : [];
        $value = static fn (string $field): null|string => is_string($choice[$field] ?? null) && $choice[$field] !== '' ? $choice[$field] : null;

        return ['division' => $value('division'), 'event' => $value('event'), 'side' => $value('side')];
    }
}
