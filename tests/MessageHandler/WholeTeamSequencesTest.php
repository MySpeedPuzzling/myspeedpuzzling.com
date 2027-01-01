<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddTeamPlaceName;
use SpeedPuzzling\Web\Message\ApplyParticipantImport;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\DeclineTeamPlace;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\FreeTeamPlace;
use SpeedPuzzling\Web\Message\HandWholeTeamOver;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\LeaveWholeTeam;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\TakeEntryOutOfRound;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportPlanner;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\RoundRegistration\SequencePerson;
use SpeedPuzzling\Web\Tests\RoundRegistration\SequenceStep;
use SpeedPuzzling\Web\Tests\RoundRegistration\SequenceTeam;
use SpeedPuzzling\Web\Value\ParticipantImportMode;
use SpeedPuzzling\Web\Value\ParticipantImportRowData;
use SpeedPuzzling\Web\Value\ParticipantImportRows;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\TeammateToRegister;
use SpeedPuzzling\Web\Value\TeamToRegister;
use SpeedPuzzling\Web\Value\WholeTeamActor;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * RoundRegistrationSequencesTest for rounds where one person registers the whole pair or team (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team"): the real messages in fixed-seed
 * orders at an event in person, with a round chosen one by one next to them. After every step a team has the places it takes
 * and somebody in it, no payment is lost or made up, nobody has two places in a round and nobody new passes a waiting team.
 * More orders than CI plays: ROUND_REGISTRATION_SEEDS=1-300.
 */
final class WholeTeamSequencesTest extends RoundRegistrationTestCase
{
    private const int STEPS = 50;
    private const array PLAYERS = ['Ann' => PlayerFixture::PLAYER_REGULAR, 'Ben' => PlayerFixture::PLAYER_ADMIN, 'Cid' => PlayerFixture::PLAYER_WITH_FAVORITES, 'Dee' => PlayerFixture::PLAYER_WITH_STRIPE];
    private const array NAMES = ['Robin' => '018d0005-0000-0000-0000-0000000000b1', 'Kira' => '018d0005-0000-0000-0000-0000000000b2'];
    private const array TEAMMATES = ['Kim', 'Lee', 'Max'];
    private const string TEAMS = '018d0005-0000-0000-0000-0000000000a6';
    private const string PAIRS = '018d0005-0000-0000-0000-0000000000a7';
    private const array ROUNDS = [self::FIRST => 'First', self::TEAMS => 'Teams', self::PAIRS => 'Pairs'];
    private const array SIZES = [self::TEAMS => 3, self::PAIRS => 2];

    private null|Randomizer $random = null;
    /** @var list<string> */
    private array $story = [];
    /** @var array<string, null|int> of the round: people in the first one, teams in the others */
    private array $limits = [self::FIRST => 2, self::TEAMS => 2, self::PAIRS => 1];
    private null|int $eventLimit = 7;
    private bool $hasTeams = false;
    /** @var array<string, SequencePerson> before the step, for the message of a failure */
    private array $people = [];
    /** @var list<SequenceTeam> */
    private array $teams = [];

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideSeeds(): iterable
    {
        $asked = $_SERVER['ROUND_REGISTRATION_SEEDS'] ?? null;
        $range = is_string($asked) ? array_map(intval(...), explode('-', $asked)) : [];

        foreach ($range !== [] ? range($range[0], $range[1] ?? $range[0]) : [1, 2, 3, 4, 5, 6] as $seed) {
            yield 'seed ' . $seed => [$seed];
        }
    }

    #[DataProvider('provideSeeds')]
    public function testWhateverTheOrderATeamKeepsItsPlacesAndItsPayment(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $this->setTheScene();
        [$before, $teamsBefore] = [$this->people(), $this->teams()];

        for ($i = 0; $i < self::STEPS; $i++) {
            self::getContainer()->get(ClockInterface::class)->sleep(60);
            [$this->people, $this->teams] = [$before, $teamsBefore];
            $step = $this->nextStep($before, $teamsBefore);

            if ($step->message === null) {
                continue;
            }

            $refused = $this->play($step->message);
            $this->story[] = $step->said . ($refused !== null ? ' - refused: ' . $refused : '');
            [$after, $teams] = [$this->people(), $this->teams()];

            if ($refused !== null) {
                self::assertEquals([$before, $teamsBefore], [$after, $teams], $this->tell('A refused step changed something'));

                continue;
            }

            $this->checkTeams($after, $teams);
            $this->checkPlaces($step, $before, $teamsBefore, $after, $teams);
            $this->checkPayments($step, $before, $teamsBefore, $after, $teams);
            $this->checkWaits($step, $before, $after);
            [$before, $teamsBefore] = [$after, $teams];
        }
    }

    /**
     * @param array<string, SequencePerson> $people
     * @param list<SequenceTeam> $teams
     */
    private function checkTeams(array $people, array $teams): void
    {
        $waitingWithATeam = [];

        foreach ($teams as $team) {
            $name = 'A team in ' . self::ROUNDS[$team->roundId];

            if ($team->teamId === null) {
                self::assertNotNull($team->captainId, $this->tell($name . ' waits with nobody'));
                self::assertContains($team->roundId, ($people[$team->captainId] ?? null)->asked ?? [], $this->tell($name . ' waits, and its captain has no turn'));
                $waitingWithATeam[] = $team->captainId . $team->roundId;

                continue;
            }

            self::assertNotSame([], $team->members, $this->tell($name . ' is registered with nobody in it'));
            self::assertTrue($team->captainId === null || in_array($team->captainId, $team->members, true) || isset($people[$team->captainId]) === false, $this->tell($name . ' is led by somebody who is not in it'));
            self::assertTrue($team->places === 0 || $team->places === self::SIZES[$team->roundId], $this->tell($name . ' takes the wrong number of places'));
        }

        foreach ($people as $person) {
            foreach (array_diff($person->waits(), [self::FIRST]) as $roundId) {
                self::assertContains($person->id . $roundId, $waitingWithATeam, $this->tell($person->name . ' waits for ' . self::ROUNDS[$roundId] . ' without a team'));
            }
        }
    }

    /**
     * @param array<string, SequencePerson> $before
     * @param list<SequenceTeam> $teamsBefore
     * @param array<string, SequencePerson> $after
     * @param list<SequenceTeam> $teams
     */
    private function checkPlaces(SequenceStep $step, array $before, array $teamsBefore, array $after, array $teams): void
    {
        $held = [];

        foreach ($after as $person) {
            foreach ([...array_keys($person->places), ...$person->waits()] as $roundId) {
                self::assertArrayNotHasKey($person->key() . $roundId, $held, $this->tell($person->name . ' is twice in ' . self::ROUNDS[$roundId]));
                $held[$person->key() . $roundId] = true;
            }

            self::assertFalse($person->isOnTheEventsWaitlist && $person->places !== [], $this->tell($person->name . ' is on the event\'s waitlist and has a place in a round'));
        }

        // What the pages say is what there is
        $read = self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::EVENT);
        self::assertSame(self::placesTaken($after, $teams), $read->placesTaken(), $this->tell('The event counts other places than its people and teams take'));

        foreach ($this->rounds() as $roundId => $round) {
            if (isset(self::ROUNDS[$roundId])) {
                self::assertSame(count(self::entriesIn($after, $roundId)), $round->taken, $this->tell('The round counts other places than are taken in ' . self::ROUNDS[$roundId]));
            }
        }

        if ($step->isTheirOwn === false) {
            return;
        }

        foreach ($this->limits as $roundId => $limit) {
            // A name somebody let go of keeps the place the organiser gave it
            $new = array_diff_key(array_diff(self::entriesIn($after, $roundId), self::entriesIn($before, $roundId)), self::entriesIn($before, $roundId));
            // Somebody who had a place there in no team, and registers a whole one under another name, is not new
            foreach ($after as $person) {
                if (isset($person->places[$roundId]) && in_array($person->key(), self::entriesIn($before, $roundId), true)) {
                    unset($new[$person->places[$roundId]]);
                }
            }

            if ($new !== [] && $limit !== null) {
                $waiting = array_intersect(self::waitingFor($before, $roundId), self::waitingFor($after, $roundId));
                self::assertLessThanOrEqual($limit, count(self::entriesIn($after, $roundId)) + count($waiting), $this->tell('Somebody new passes whoever waits for ' . self::ROUNDS[$roundId] . ', or it is over its limit'));
            }
        }

        // Whoever leaves a pair or team leaves its place to it. When they were in two teams, or stay on the organiser's list
        // without a round, that is one more than before - and nobody new came in
        if (array_diff_key($after, $before) === [] && array_diff(self::placesOf($after), self::placesOf($before)) === []) {
            return;
        }

        self::assertTrue($this->eventLimit === null || self::placesTaken($after, $teams) <= max($this->eventLimit, self::placesTaken($before, $teamsBefore)), $this->tell('The event has more people and kept places than it has room for'));
    }

    /**
     * @param array<string, SequencePerson> $people
     *
     * @return list<string>
     */
    private static function placesOf(array $people): array
    {
        return array_merge(...array_values(array_map(static fn (SequencePerson $person): array => array_map(static fn (string $roundId): string => $person->id . $roundId, array_keys($person->places)), $people)));
    }

    /**
     * @param array<string, SequencePerson> $before
     * @param list<SequenceTeam> $teamsBefore
     * @param array<string, SequencePerson> $after
     * @param list<SequenceTeam> $teams
     */
    private function checkPayments(SequenceStep $step, array $before, array $teamsBefore, array $after, array $teams): void
    {
        $had = self::payments($before, $teamsBefore);
        $has = self::payments($after, $teams);
        self::assertGreaterThanOrEqual($had - $step->less, $has, $this->tell('A payment is lost'));
        self::assertLessThanOrEqual($had + $step->more, $has, $this->tell('A payment came from nowhere'));

        // Everything paid is seen by whoever reads the list, and once
        $own = $ofTeams = [];
        $read = self::getContainer()->get(GetRoundRegistrations::class)->ofCompetition(self::EVENT);

        foreach ($after as $id => $person) {
            foreach ($read[$id]->rounds ?? [] as $registrant) {
                if ($registrant->payment !== null) {
                    $own[] = $registrant->payment->id;
                }

                foreach ($registrant->team->ownPayments ?? [] as $payment) {
                    $ofTeams[$payment->id] = true;
                    self::assertTrue($registrant->isPaid(), $this->tell($person->name . ' is in a paid team and reads as not paid'));
                }
            }

            foreach ($read[$id]->paidAhead ?? [] as $payment) {
                $own[] = $payment->id;
            }
        }

        self::assertSame(array_unique($own), $own, $this->tell('One payment is read twice'));
        self::assertSame($has, count($own) + count($ofTeams), $this->tell('The list does not show every payment'));
    }

    /**
     * @param array<string, SequencePerson> $before
     * @param array<string, SequencePerson> $after
     */
    private function checkWaits(SequenceStep $step, array $before, array $after): void
    {
        foreach ($before as $id => $person) {
            $mayEnd = $step->endsWaits && array_intersect([$id, $person->playerId], $step->people) !== [];

            foreach ($mayEnd ? [] : $person->asked as $roundId) {
                self::assertTrue(
                    array_any($after, static fn (SequencePerson $now): bool => $now->key() === $person->key() && (in_array($roundId, $now->asked, true) || ($now->id !== $id && array_key_exists($roundId, $now->places)))),
                    $this->tell($person->name . ' waits for ' . self::ROUNDS[$roundId] . ' no more'),
                );
            }
        }
    }

    /**
     * @param array<string, SequencePerson> $people
     * @param list<SequenceTeam> $teams
     */
    private function nextStep(array $people, array $teams): SequenceStep
    {
        $who = $this->oneOf(array_keys(self::PLAYERS));
        $playerId = self::PLAYERS[$who];
        $own = array_filter($people, static fn (SequencePerson $person): bool => $person->playerId === $playerId);
        $person = $people !== [] ? $this->oneOf(array_values($people)) : null;
        $listed = $this->oneOf(array_keys(self::NAMES));
        $listedId = self::NAMES[$listed];
        $releases = $this->number(0, 1) === 1;
        $yes = $releases ? ' (yes to a paid one)' : '';
        $rounds = array_values(array_filter(array_keys(self::ROUNDS), fn (string $id): bool => $id !== self::TEAMS || $this->hasTeams));
        $roundId = $this->oneOf($rounds);
        $some = array_values(array_filter($rounds, fn (): bool => $this->number(0, 1) === 1)) ?: [$roundId];
        $theirs = array_merge(...array_values(array_map(static fn (SequencePerson $person): array => [...array_keys($person->places), ...$person->waits()], $own)));
        $back = array_values(array_filter($theirs, fn (): bool => $this->number(0, 2) > 0));
        $agreed = $releases ? $this->paymentIds($own, $teams) : [];
        $less = count($agreed);
        $written = array_map(fn (int $size): TeamToRegister => new TeamToRegister(null, array_slice($this->random?->shuffleArray(self::TEAMMATES) ?? [], 0, $this->number(0, $size - 1))), self::SIZES);
        $names = implode(' + ', array_map(static fn (string $id): string => self::ROUNDS[$id] . (isset($written[$id]) ? ' with ' . (implode(', ', array_map(static fn (TeammateToRegister $teammate): string => $teammate->name, $written[$id]->teammates)) ?: 'nobody yet') : ''), $some));

        return match ($this->number(1, 44)) {
            1, 2, 3, 4, 5, 6 => new SequenceStep($who . ' chooses ' . $names, new ChooseRegistrationRounds(self::EVENT, $playerId, $some, teams: $written), [$playerId], isTheirOwn: true),
            7, 8, 9 => $back !== []
                ? new SequenceStep($who . ' gives back ' . implode(' + ', array_map(static fn (string $id): string => self::ROUNDS[$id], $back)) . $yes, new ChooseRegistrationRounds(self::EVENT, $playerId, [], $back, releasedPayments: $agreed), [$playerId], less: $less, endsWaits: true, isTheirOwn: true)
                : SequenceStep::nothingToDo(),
            10 => $own !== [] ? new SequenceStep($who . ' does not go' . $yes, new LeaveCompetition(self::EVENT, $playerId, releasedPayments: $agreed), [$playerId], less: $less, endsWaits: true, isTheirOwn: true) : SequenceStep::nothingToDo(),
            11 => new SequenceStep($who . ' is not on the list, chooses ' . $names . $yes, new ChooseRegistrationRounds(self::EVENT, $playerId, $some, releasedPayments: $agreed, notOnTheList: true, teams: $written), [$playerId], less: $less, endsWaits: true, isTheirOwn: true),
            12 => new SequenceStep($who . ' picks ' . $listed . $yes, new JoinCompetition(self::EVENT, $playerId, $listedId, $releases), [$playerId, $listedId], less: $less, endsWaits: true),
            13 => new SequenceStep($who . ' opens the link of ' . $listed . $yes, new ClaimParticipantByToken(self::EVENT, 'Sequence' . $listed . 'Token', $playerId, switch: true, releasesOwnRegistration: $releases), [$playerId, $listedId], less: $less, endsWaits: true),
            14 => ($people[$listedId] ?? null)?->playerId === $playerId ? new SequenceStep($who . ' says "Not me"', new LeaveCompetition(self::EVENT, $playerId, $listedId), [$playerId, $listedId], endsWaits: true) : SequenceStep::nothingToDo(),
            15, 16, 17 => $this->organiser($person, $roundId, $this->oneOf([RoundRegistrationAction::GivePlace, RoundRegistrationAction::GivePlaceAndMarkPaid])),
            18, 19, 20 => $this->organiser($person, $roundId, RoundRegistrationAction::MarkPaid),
            21 => $this->organiser($person, $roundId, $this->oneOf([RoundRegistrationAction::UnmarkPaid, RoundRegistrationAction::CheckIn, RoundRegistrationAction::UndoCheckIn])),
            22, 23, 24 => $this->inTheSheet($person, $roundId),
            25 => $this->dissolved($people),
            26 => $this->number(0, 2) === 0 ? $this->comesBack() : ($person !== null
                ? new SequenceStep($person->name . ' is removed from the list', $this->sheetOf(SheetChange::remove($person->id)), [$person->id, $person->key()], less: count($this->paymentIds([$person], $teams)), endsWaits: true)
                : SequenceStep::nothingToDo()),
            27 => $this->takenOut($person, $roundId),
            28, 29 => $this->linked($person, $who, $people, $teams),
            30 => $this->imported($people, $some),
            31, 32 => $this->otherLimits(),
            33 => $this->hasTeams
                ? new SequenceStep('Teams is deleted', new DeleteCompetitionRound(self::TEAMS, self::EVENT), [...array_keys($people), ...self::PLAYERS], endsWaits: true)
                : new SequenceStep('Teams is added', $this->addTeams(...)),
            35, 36, 37, 38, 39, 40, 41, 42, 43, 44 => $this->byItsPeople($who, $playerId, $people, $teams),
            default => new SequenceStep($who . ' deletes the account', new DeletePlayer($playerId), [$playerId], less: count($this->paymentIds($own, $teams)), endsWaits: true),
        };
    }

    /**
     * What the people of a team do with it themselves: somebody more written down, taken off, handed over, left, or a place taken or
     * turned down by the link. Whoever may not is refused, and nothing changes
     *
     * @param array<string, SequencePerson> $people
     * @param list<SequenceTeam> $teams
     */
    private function byItsPeople(string $who, string $playerId, array $people, array $teams): SequenceStep
    {
        $placed = array_values(array_filter($teams, static fn (SequenceTeam $team): bool => $team->teamId !== null));

        if ($placed === []) {
            return SequenceStep::nothingToDo();
        }

        $theirs = array_values(array_filter($placed, static fn (SequenceTeam $team): bool => array_any($team->members, static fn (string $id): bool => ($people[$id] ?? null)?->playerId === $playerId)));
        $team = $this->oneOf($theirs !== [] && $this->number(0, 4) > 0 ? $theirs : $placed);

        if ($team->members === []) {
            return SequenceStep::nothingToDo();
        }

        $memberId = $this->oneOf($team->members);
        $member = $people[$memberId]->name ?? 'somebody removed';
        $actor = new WholeTeamActor(self::EVENT, $team->roundId, $playerId);
        $name = $this->oneOf(self::TEAMMATES);
        $where = ' in ' . self::ROUNDS[$team->roundId];
        $token = $this->database->fetchOne('SELECT claim_token FROM competition_participant WHERE id = ?', [$memberId]);
        $token = is_string($token) ? $token : 'N0SuchLink222222222222';

        return match ($this->number(1, 8)) {
            1, 2 => new SequenceStep($who . ' writes ' . $name . ' down' . $where, new AddTeamPlaceName($actor, $name), [$playerId], isTheirOwn: true),
            3 => new SequenceStep($who . ' takes ' . $member . ' off' . $where, new FreeTeamPlace($actor, $memberId), [$playerId, $memberId]),
            4 => new SequenceStep($who . ' hands over to ' . $member . $where, new HandWholeTeamOver($actor, $memberId), [$playerId, $memberId]),
            5 => new SequenceStep($who . ' leaves' . $where . ', next ' . $member, new LeaveWholeTeam($actor, $memberId), [$playerId, $memberId], endsWaits: true),
            6 => new SequenceStep($member . ' is not playing', new DeclineTeamPlace(self::EVENT, $token), [$memberId]),
            default => new SequenceStep($who . ' takes the place of ' . $member, new ClaimParticipantByToken(self::EVENT, $token, $playerId, switch: true), [$playerId, $memberId], endsWaits: true),
        };
    }

    private function organiser(null|SequencePerson $person, string $roundId, RoundRegistrationAction $action): SequenceStep
    {
        if ($person === null) {
            return SequenceStep::nothingToDo();
        }

        $isForAll = $this->number(0, 1) === 1;
        $rounds = array_filter([...array_keys($person->places), ...$person->waits()], static fn (string $id): bool => $isForAll || $id === $roundId);

        return new SequenceStep(
            $action->value . ' ' . $person->name . ($isForAll ? '' : ' in ' . self::ROUNDS[$roundId]),
            new ManageRoundRegistration(self::EVENT, $person->id, $action, $isForAll ? null : $roundId),
            [$person->id],
            less: $action === RoundRegistrationAction::UnmarkPaid ? 99 : 0,
            more: in_array($action, [RoundRegistrationAction::MarkPaid, RoundRegistrationAction::GivePlaceAndMarkPaid], true) ? count($rounds) : 0,
            endsWaits: $action->givesPlace(),
        );
    }

    /** In or out of the round - or into a pair or team there, a new one or another one */
    private function inTheSheet(null|SequencePerson $person, string $roundId): SequenceStep
    {
        if ($person === null) {
            return SequenceStep::nothingToDo();
        }

        $isIn = array_key_exists($roundId, $person->places);
        $team = $person->places[$roundId] ?? null;
        $from = $isIn ? ($team !== null ? SheetChange::teamPlace($team) : SheetChange::IN) : SheetChange::OUT;
        $said = 'the sheet: ' . $person->name . ' in ' . self::ROUNDS[$roundId];

        if ($roundId === self::FIRST || $this->number(0, 1) === 0) {
            return new SequenceStep($said . ($isIn ? ': out' : ': in'), $this->sheetOf(SheetChange::place($person->id, $roundId, $from, $isIn ? SheetChange::OUT : SheetChange::IN)), [$person->id]);
        }

        /** @var list<string> $others */
        $others = $this->database->fetchFirstColumn('SELECT ct.id FROM competition_team ct WHERE ct.round_id = ? AND ct.id <> ? ORDER BY ct.id', [$roundId, $team ?? Uuid::NIL]);

        if ($others !== [] && $this->number(0, 2) > 0) {
            $other = $this->oneOf($others);
            // Whoever paid for that team was removed from the list, and it only rested: what it had paid counts again
            $rested = (int) (bool) $this->database->fetchOne('SELECT 1 FROM competition_team_registration ctr WHERE ctr.team_id = ? AND ctr.paid_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.team_id = ctr.team_id AND cp.deleted_at IS NULL)', [$other]);

            return new SequenceStep($said . ': into another team', $this->sheetOf(SheetChange::place($person->id, $roundId, $from, SheetChange::teamPlace($other))), [$person->id], more: $rested);
        }

        $new = Uuid::uuid7()->toString();

        return new SequenceStep($said . ': into a new team', $this->sheetOf(SheetChange::newTeam($new, $roundId, 'Made'), SheetChange::place($person->id, $roundId, $from, SheetChange::teamPlace($new))), [$person->id]);
    }

    /**
     * @param array<string, SequencePerson> $people
     */
    private function dissolved(array $people): SequenceStep
    {
        $teams = array_values(array_unique(array_filter(array_merge(...array_values(array_map(static fn (SequencePerson $person): array => array_values($person->places), $people))))));

        return $teams !== []
            ? new SequenceStep('the sheet: a team is dissolved', $this->sheetOf(SheetChange::deleteTeam($this->oneOf($teams))))
            : SequenceStep::nothingToDo();
    }

    private function comesBack(): SequenceStep
    {
        /** @var list<string> $removed */
        $removed = $this->database->fetchFirstColumn("SELECT id FROM competition_participant WHERE competition_id = ? AND deleted_at IS NOT NULL AND source = 'imported' ORDER BY id", [self::EVENT]);

        return $removed !== []
            ? new SequenceStep('somebody comes back to the list', $this->sheetOf(SheetChange::restore($removed[0])), $removed, more: 9)
            : SequenceStep::nothingToDo();
    }

    private function takenOut(null|SequencePerson $person, string $roundId): SequenceStep
    {
        if ($person === null || array_key_exists($roundId, $person->places) === false) {
            return SequenceStep::nothingToDo();
        }

        $team = $person->places[$roundId];
        $entryId = $this->database->fetchOne('SELECT id FROM competition_participant_round WHERE participant_id = ? AND round_id = ?', [$person->id, $roundId]);
        self::assertIsString($entryId);

        return new SequenceStep('the round\'s page: ' . $person->name . ' out of ' . self::ROUNDS[$roundId] . ($team !== null ? ' with the team' : ''), new TakeEntryOutOfRound(self::EVENT, $roundId, $team !== null ? 'team:' . $team : 'participant_round:' . $entryId));
    }

    /**
     * @param array<string, SequencePerson> $people
     * @param list<SequenceTeam> $teams
     */
    private function linked(null|SequencePerson $person, string $who, array $people, array $teams): SequenceStep
    {
        if ($person === null || $person->isTheirOwnRow) {
            return SequenceStep::nothingToDo();
        }

        $to = $person->playerId !== null && $this->number(0, 2) > 0 ? null : self::PLAYERS[$who];
        // It approves a claim of theirs, in which they said yes to losing what they paid with the row they had
        $saidYes = (bool) $this->database->fetchOne("SELECT 1 FROM participant_link_request WHERE participant_id = ? AND player_id = ? AND status = 'pending' AND releases_own_registration", [$person->id, $to]);
        $less = $saidYes ? count($this->paymentIds(array_filter($people, static fn (SequencePerson $other): bool => $other->playerId === $to), $teams)) : 0;

        return new SequenceStep(
            'the sheet: ' . $person->name . ($to === null ? ' is nobody\'s' : ' is ' . $who),
            $this->sheetOf(SheetChange::player($person->id, $person->playerId, $to)),
            array_values(array_filter([$person->id, $person->playerId, $to])),
            less: $less,
            endsWaits: true,
        );
    }

    /**
     * @param array<string, SequencePerson> $people
     * @param list<string> $rounds
     */
    private function imported(array $people, array $rounds): SequenceStep
    {
        $data = [];

        foreach (array_values(array_intersect_key($people, array_flip(self::NAMES))) as $index => $person) {
            $data[] = new ParticipantImportRowData(rowNumber: $index + 2, name: $person->name, participantId: $person->id, roundNames: implode(', ', array_map(static fn (string $id): string => self::ROUNDS[$id], $rounds)));
        }

        if ($data === []) {
            return SequenceStep::nothingToDo();
        }

        $rows = new ParticipantImportRows($data, roundsMapped: true);
        $plan = self::getContainer()->get(ParticipantImportPlanner::class)->plan(self::EVENT, $rows, ParticipantImportMode::Update);

        return new SequenceStep('the import: the names are in ' . implode(' + ', array_map(static fn (string $id): string => self::ROUNDS[$id], $rounds)), new ApplyParticipantImport(self::EVENT, $rows, ParticipantImportMode::Update->value, $plan->fingerprint, $plan->removals->count()));
    }

    private function otherLimits(): SequenceStep
    {
        $limits = [self::FIRST => $this->oneOf([1, 2, null]), self::TEAMS => $this->oneOf([1, 2, null]), self::PAIRS => $this->oneOf([1, 2, null])];
        $event = $this->oneOf([4, 6, 8, null]);

        return new SequenceStep('the organiser changes the places: ' . json_encode([...array_values($limits), $event]), function () use ($limits, $event): void {
            $this->limits = $limits;
            $this->eventLimit = $event;
            $this->changePlaces();
        });
    }

    private function setTheScene(): void
    {
        foreach (self::NAMES as $name => $id) {
            $this->database->insert('competition_participant', ['id' => $id, 'competition_id' => self::EVENT, 'name' => $name . ' Listed', 'source' => 'imported', 'claim_token' => 'Sequence' . $name . 'Token']);
        }

        $this->database->executeStatement("UPDATE competition_round SET name = 'First' WHERE id = ?", [self::FIRST]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->addTeamRound(self::PAIRS, RoundCategory::Duo);
        $this->addTeams();
        $this->hasTeams = true;
    }

    private function addTeams(): void
    {
        $this->addTeamRound(self::TEAMS, RoundCategory::Team);
        $this->hasTeams = true;
        $this->changePlaces(wholeTeams: true);
    }

    private function addTeamRound(string $id, RoundCategory $category): void
    {
        $this->messageBus->dispatch(new AddCompetitionRound(Uuid::fromString($id), self::EVENT, self::ROUNDS[$id], 60, $this->now()->modify('+62 days'), 'Europe/Prague', null, null, $category, teamSize: $category->expectedTeamSize(self::SIZES[$id])));
    }

    private function changePlaces(null|bool $wholeTeams = null): void
    {
        $places = [];

        foreach ($this->limits as $roundId => $limit) {
            if ($roundId !== self::TEAMS || $this->hasTeams) {
                // Asked for again where it is on already: nothing changes, whoever is in
                $places[] = new RoundPlaces($roundId, $limit, false, wholeTeams: $roundId !== self::FIRST ? $wholeTeams : null);
            }
        }

        $this->byRound($places, capacity: $this->eventLimit);
    }

    /**
     * @return null|string why the site refused it
     */
    private function play(object $message): null|string
    {
        try {
            $message instanceof \Closure ? $message() : $this->messageBus->dispatch($message);
        } catch (\Throwable $refused) {
            while ($refused instanceof HandlerFailedException && $refused->getPrevious() !== null) {
                $refused = $refused->getPrevious();
            }

            if ($refused instanceof HttpExceptionInterface === false && str_starts_with($refused::class, 'SpeedPuzzling\Web\Exceptions\\') === false) {
                throw new \RuntimeException($this->tell('The last step after these failed: ' . $refused::class . ' ' . $refused->getMessage()), previous: $refused);
            }

            return new \ReflectionClass($refused)->getShortName() . (property_exists($refused, 'refusal') && $refused->refusal instanceof \BackedEnum ? ' ' . $refused->refusal->value : '');
        } finally {
            // As in the next request
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }

        if ($message instanceof DeleteCompetitionRound) {
            $this->hasTeams = false;
        }

        return null;
    }

    private function sheetOf(SheetChange ...$changes): ApplyParticipantSheetChanges
    {
        self::assertNotEmpty($changes);

        return new ApplyParticipantSheetChanges(self::EVENT, PlayerFixture::PLAYER_ADMIN, Uuid::uuid7()->toString(), [new SheetChangeGroup('g1', array_values($changes))]);
    }

    /**
     * @param array<SequencePerson> $people
     * @param list<SequenceTeam> $teams
     *
     * @return list<string> what the pages name before they are given up: their own, and the payment of a team they are in
     */
    private function paymentIds(array $people, array $teams): array
    {
        $ids = [];

        foreach ($people as $person) {
            /** @var list<string> $own */
            $own = $this->database->fetchFirstColumn('SELECT id FROM competition_round_registration WHERE paid_at IS NOT NULL AND participant_id = ?', [$person->id]);
            $ids = [...$ids, ...$own];

            foreach ($teams as $team) {
                if ($team->isPaid && ($team->captainId === $person->id || $team->isOnly($person->id))) {
                    $ids[] = $team->id;
                }
            }
        }

        return $ids;
    }

    /**
     * @return array<string, SequencePerson> everybody on the list as the database holds them
     */
    private function people(): array
    {
        /** @var list<array{id: string, player_id: null|string, name: string, source: string, registration_status: null|string, places: string, asked: string, payments: int, is_here: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    cp.id, cp.player_id, cp.name, cp.source, cp.registration_status, cp.checked_in_at IS NOT NULL AS is_here,
    (SELECT COALESCE(json_object_agg(cpr.round_id, cpr.team_id ORDER BY cpr.round_id), '{}') FROM competition_participant_round cpr WHERE cpr.participant_id = cp.id) AS places,
    (SELECT COALESCE(json_agg(crr.round_id ORDER BY crr.round_id), '[]') FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.round_id IS NOT NULL AND crr.waiting_since IS NOT NULL) AS asked,
    (SELECT COUNT(*) FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.paid_at IS NOT NULL) AS payments
FROM competition_participant cp
WHERE cp.competition_id = :eventId AND cp.deleted_at IS NULL
ORDER BY cp.id
SQL, ['eventId' => self::EVENT]);
        $people = [];

        foreach ($rows as $row) {
            /** @var array<string, null|string> $places */
            $places = json_decode($row['places'], true, flags: JSON_THROW_ON_ERROR);
            /** @var list<string> $asked */
            $asked = json_decode($row['asked'], true, flags: JSON_THROW_ON_ERROR);
            $people[$row['id']] = new SequencePerson(
                id: $row['id'],
                playerId: $row['player_id'],
                name: $row['name'],
                isTheirOwnRow: $row['source'] === 'self_joined',
                isOnTheEventsWaitlist: $row['registration_status'] === 'waitlisted',
                places: $places,
                asked: $asked,
                payments: $row['payments'],
                isPaidForTheEvent: $row['registration_status'] === 'paid',
                chosen: [],
                isHere: $row['is_here'],
            );
        }

        return $people;
    }

    /**
     * @return list<SequenceTeam>
     */
    private function teams(): array
    {
        /** @var list<array{id: string, round_id: string, team_id: null|string, captain_id: null|string, places: int, is_paid: bool, members: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT ctr.id, ctr.round_id, ctr.team_id, ctr.captain_id, ctr.places, ctr.paid_at IS NOT NULL AS is_paid,
    (SELECT COALESCE(json_agg(cp.id ORDER BY cp.id), '[]') FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.team_id = ctr.team_id AND cp.deleted_at IS NULL AND cp.registration_status IS DISTINCT FROM 'waitlisted') AS members
FROM competition_team_registration ctr
INNER JOIN competition_round cr ON cr.id = ctr.round_id
LEFT JOIN competition_participant captain ON captain.id = ctr.captain_id
WHERE cr.competition_id = :eventId
    -- One of somebody removed from the list rests until they come back
    AND CASE WHEN ctr.team_id IS NULL
        THEN captain.deleted_at IS NULL
        ELSE NOT EXISTS (SELECT 1 FROM competition_participant_round cpr WHERE cpr.team_id = ctr.team_id)
            OR EXISTS (SELECT 1 FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.team_id = ctr.team_id AND cp.deleted_at IS NULL)
        END
ORDER BY ctr.id
SQL, ['eventId' => self::EVENT]);

        return array_map(static function (array $row): SequenceTeam {
            /** @var list<string> $members */
            $members = json_decode($row['members'], true, flags: JSON_THROW_ON_ERROR);

            return new SequenceTeam($row['id'], $row['round_id'], $row['team_id'], $row['captain_id'], $row['places'], $row['is_paid'], $members);
        }, $rows);
    }

    /**
     * @param array<string, SequencePerson> $people
     * @param list<SequenceTeam> $teams
     */
    private static function placesTaken(array $people, array $teams): int
    {
        return count(array_filter($people, static fn (SequencePerson $person): bool => $person->isOnTheEventsWaitlist === false))
            + array_sum(array_map(static fn (SequenceTeam $team): int => $team->free(), $teams));
    }

    /**
     * @param array<string, SequencePerson> $people
     * @param list<SequenceTeam> $teams
     */
    private static function payments(array $people, array $teams): int
    {
        return array_sum(array_map(static fn (SequencePerson $person): int => $person->payments, $people))
            + count(array_filter($teams, static fn (SequenceTeam $team): bool => $team->isPaid));
    }

    /**
     * @param array<string, SequencePerson> $people
     *
     * @return array<string, string> the teams in the round, and row => who it is for people in none
     */
    private static function entriesIn(array $people, string $roundId): array
    {
        $entries = [];

        foreach ($people as $person) {
            if (array_key_exists($roundId, $person->places)) {
                $team = $person->places[$roundId];
                $entries[$team ?? $person->id] = $team ?? $person->key();
            }
        }

        return $entries;
    }

    /**
     * @param array<string, SequencePerson> $people
     *
     * @return array<string, string> row => who it is
     */
    private static function waitingFor(array $people, string $roundId): array
    {
        return array_map(static fn (SequencePerson $person): string => $person->key(), array_filter($people, static fn (SequencePerson $person): bool => in_array($roundId, $person->waits(), true)));
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $from
     *
     * @return T
     */
    private function oneOf(array $from): mixed
    {
        return $from[$this->number(0, count($from) - 1)];
    }

    private function number(int $from, int $to): int
    {
        return $this->random?->getInt($from, $to) ?? $from;
    }

    private function tell(string $what): string
    {
        return $what . "\nThe steps:\n  " . implode("\n  ", $this->story) . "\nBefore the last one:\n" . $this->describe($this->people, $this->teams) . "\nNow:\n" . $this->describe($this->people(), $this->teams());
    }

    /**
     * @param array<string, SequencePerson> $people
     * @param list<SequenceTeam> $teams
     */
    private function describe(array $people, array $teams): string
    {
        $rounds = static fn (array $ids): string => implode('+', array_map(static fn (int|string $id): string => self::ROUNDS[$id] ?? 'another round', $ids)) ?: '-';
        $now = array_map(
            static fn (SequencePerson $person): string => sprintf('  %s (%s%s)%s: in %s, asked for %s, %d payments', $person->name, array_search($person->playerId, self::PLAYERS, true) ?: 'nobody', $person->isTheirOwnRow ? ', own row' : '', $person->isOnTheEventsWaitlist ? ', on the event\'s waitlist' : '', $rounds(array_keys($person->places)), $rounds($person->asked), $person->payments),
            array_values($people),
        );
        $registered = array_map(
            static fn (SequenceTeam $team): string => sprintf('  %s: %s of %s, %d places, %s%s', self::ROUNDS[$team->roundId] ?? '?', $team->teamId !== null ? 'a team' : 'a waiting team', $people[$team->captainId ?? '']->name ?? 'nobody', $team->places, implode(', ', array_map(static fn (string $id): string => $people[$id]->name ?? '?', $team->members)), $team->isPaid ? ', paid' : ''),
            $teams,
        );

        return implode("\n", [...$now, ...$registered]);
    }
}
