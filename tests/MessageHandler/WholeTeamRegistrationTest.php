<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InvalidRegistrationSettings;
use SpeedPuzzling\Web\Exceptions\RoundNotMovable;
use SpeedPuzzling\Web\Exceptions\TooManyTeammates;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DuplicateCompetition;
use SpeedPuzzling\Web\Message\EditCompetition;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Message\MoveRoundToCompetition;
use SpeedPuzzling\Web\Message\TakeEntryOutOfRound;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\AppliedParticipantSheetChanges;
use SpeedPuzzling\Web\Results\RoundPayment;
use SpeedPuzzling\Web\Results\RoundPlacesToGive;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\TeamToRegister;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * One person registers the whole pair or team (docs/features/competitions-management/registration.md), in a round for teams
 * of four and one for pairs. The first round is chosen one by one as ever.
 */
final class WholeTeamRegistrationTest extends RoundRegistrationTestCase
{
    private const string TEAMS = '018d0005-0000-0000-0000-0000000000a6';
    private const string PAIRS = '018d0005-0000-0000-0000-0000000000a7';

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[self::TEAMS, 'Teams', RoundCategory::Team, 4], [self::PAIRS, 'Pairs', RoundCategory::Duo, null]] as [$id, $name, $category, $size]) {
            $this->messageBus->dispatch(new AddCompetitionRound(Uuid::fromString($id), self::EVENT, $name, 60, $this->now()->modify('+62 days'), 'Europe/Prague', null, null, $category, teamSize: $size));
        }
    }

    public function testATeamTakesAllItsPlacesAtOnceWhetherItsPeopleAreKnownOrNot(): void
    {
        $this->wholeTeams(teams: 2, event: 9);
        $this->chooseTeam(self::REGULAR, new TeamToRegister('Night Owls', ['Kim', 'Lee']));

        $people = self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::EVENT);
        self::assertSame([3, 1, 4], [$people->spotsTaken, $people->freeTeamPlaces, $people->placesTaken()]);
        self::assertSame([1, 4], [$this->rounds()[self::TEAMS]->taken, $this->rounds()[self::TEAMS]->teamPlaces]);
        self::assertSame(['Night Owls', 3], $this->database->fetchNumeric('SELECT ct.name, COUNT(*)::int FROM competition_team ct INNER JOIN competition_participant_round cpr ON cpr.team_id = ct.id WHERE ct.round_id = ? GROUP BY ct.id', [self::TEAMS]));
        self::assertSame(4, self::getContainer()->get(GetEventAttendance::class)->forEvent(self::getContainer()->get(GetCompetitionEvents::class)->byId(self::EVENT), self::ADMIN, true)->registration?->placesTaken());

        // One by one nothing is different
        $this->choose(self::ADMIN, [self::FIRST]);
        self::assertSame([1, null], [$this->rounds()[self::FIRST]->taken, $this->rounds()[self::FIRST]->teamPlaces]);
    }

    public function testMoreNamesThanPlacesAreRefused(): void
    {
        $this->wholeTeams();

        try {
            $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['One', 'Two', 'Three', 'Four']));
            self::fail('Five people in a team of four');
        } catch (TooManyTeammates $refused) {
            self::assertSame(4, $refused->places);
        }
    }

    public function testATeamWaitsAsOneAndGetsAllItsPlaces(): void
    {
        $this->wholeTeams(teams: 1);
        $this->chooseTeam(self::REGULAR);
        $this->chooseTeam(self::ADMIN, new TeamToRegister('Late Ones', ['Kim']));

        self::assertSame([self::TEAMS => 'waitlisted #1'], $this->roundsOf(self::ADMIN));
        self::assertSame(1, $this->rounds()[self::TEAMS]->waiting);
        self::assertSame(['Kim'], $this->places($this->rowOf(self::ADMIN))[self::TEAMS]->team?->teammates);
        self::assertSame(0, $this->peopleNamed('Kim'), 'Nobody on the event\'s lists before the team has its places');

        $this->manage(self::ADMIN, RoundRegistrationAction::GivePlace, self::TEAMS);

        self::assertSame([self::TEAMS => 'reserved'], $this->roundsOf(self::ADMIN));
        self::assertSame(1, $this->peopleNamed('Kim'));
        self::assertSame(2, $this->rounds()[self::TEAMS]->taken);
    }

    public function testATeamTheEventHasNoRoomForWaitsAndNobodyNewPassesIt(): void
    {
        $this->wholeTeams(event: 5);
        $this->choose(self::FAVORITES, [self::FIRST]);
        $this->choose(self::ADMIN, [self::FIRST]);
        $this->chooseTeam(self::REGULAR);

        self::assertSame([self::TEAMS => 'waitlisted #1'], $this->roundsOf(self::REGULAR));
        $event = self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::EVENT);
        self::assertSame([2, 1, 3], [$event->placesTaken(), $event->waitlisted, $event->awaitedTeamPlaces]);
        self::assertFalse(new RoundPlacesToGive($this->rounds()[self::TEAMS], $event, 5)->hasOneFor($this->places($this->rowOf(self::REGULAR))[self::TEAMS]), 'Four people do not fit in three places');

        // One free place would be there for one person, and four wait for it
        $this->choose(PlayerFixture::PLAYER_WITH_STRIPE, [self::FIRST]);
        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testTheTeamIsPaidOnceForEverybody(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim']));
        $kim = $this->idOf('Kim');
        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, $kim, RoundRegistrationAction::MarkPaid, self::TEAMS));

        self::assertSame([self::TEAMS => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertSame([self::TEAMS => 'paid'], $this->roundsOfRow($kim));
        self::assertSame([0, 0, 1], [$this->paymentsOf($kim), $this->paymentsOf($this->rowOf(self::REGULAR)), $this->paidTeams()]);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_EMAIL, $this->lastMail()->getTo()[0]->getAddress(), 'The captain reads of it');

        $this->manage(self::REGULAR, RoundRegistrationAction::UnmarkPaid);
        self::assertSame([self::TEAMS => 'reserved'], $this->roundsOfRow($kim));
    }

    public function testCancellingGivesTheWholeTeamBackAndAsksAboutItsPayment(): void
    {
        $this->wholeTeams();
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim', 'Lee']));
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::TEAMS);

        $this->assertRefused(RoundRegistrationRefusal::Paid, new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [], [self::TEAMS]));

        $payments = $this->places($this->rowOf(self::REGULAR))[self::TEAMS]->team->ownPayments ?? [];
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [], [self::TEAMS], releasedPayments: array_map(static fn (RoundPayment $payment): string => $payment->id, $payments)));

        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(self::REGULAR));
        self::assertSame([0, 0, 0], [$this->peopleNamed('Kim'), $this->peopleNamed('Lee'), $this->rounds()[self::TEAMS]->taken]);
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_team_registration'));
    }

    public function testTheLastRoundGivenBackTakesTheTeamAlongToo(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim']));
        $this->choose(self::REGULAR, [], [self::TEAMS]);

        self::assertSame([0, 0], [$this->peopleNamed('Kim'), self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::EVENT)->placesTaken()]);
    }

    public function testOneNameInTwoTeamsOfOneCaptainIsOnePerson(): void
    {
        $this->wholeTeams();
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [self::TEAMS, self::PAIRS], teams: [
            self::TEAMS => new TeamToRegister(null, ['Kim', 'Lee']),
            self::PAIRS => new TeamToRegister(null, ['kim']),
        ]));

        self::assertSame([1, 1], [$this->peopleNamed('Kim'), $this->peopleNamed('Lee')]);
        self::assertCount(2, $this->roundsOfRow($this->idOf('Kim')));

        // ... and stays for the pair when the team is cancelled
        $this->choose(self::REGULAR, [], [self::TEAMS]);
        self::assertSame([1, 0], [$this->peopleNamed('Kim'), $this->peopleNamed('Lee')]);
    }

    public function testATypedNameIsNeverTakenForSomebodyTheOrganisersHaveOnTheirList(): void
    {
        $this->wholeTeams();
        $this->listed('Robin Listed');
        $this->chooseTeam(self::REGULAR);
        $team = $this->database->fetchOne('SELECT id FROM competition_team WHERE round_id = ?', [self::TEAMS]);
        self::assertIsString($team);
        // The organisers put them into the captain's team; the captain writes the same name down for their pair
        $this->sheet(SheetChange::place(self::LISTED, self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($team)));
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [self::PAIRS], teams: [self::PAIRS => new TeamToRegister(null, ['robin listed'])]));

        self::assertSame([self::TEAMS], array_keys($this->roundsOfRow(self::LISTED)));
        self::assertSame([1, 1], [$this->peopleNamed('Robin Listed'), $this->peopleNamed('robin listed')]);
    }

    public function testATypedNameIsNeverTakenForSomebodyWhoTookTheirPlace(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim', 'Lee']));
        $kim = $this->idOf('Kim');
        $lee = $this->idOf('Lee');
        $this->database->update('competition_participant', ['player_id' => self::FAVORITES, 'connected_at' => $this->now()->format('Y-m-d H:i:s')], ['id' => $kim]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [self::PAIRS], teams: [self::PAIRS => new TeamToRegister(null, ['Kim'])]));

        self::assertSame([self::TEAMS], array_keys($this->roundsOfRow($kim)), 'Kim with an account is not the Kim of the pair before they say so');
        self::assertSame(2, $this->peopleNamed('Kim'));

        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [], [self::PAIRS]));
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [self::PAIRS], teams: [self::PAIRS => new TeamToRegister(null, ['Lee'])]));
        self::assertEqualsCanonicalizing([self::TEAMS, self::PAIRS], array_keys($this->roundsOfRow($lee)), 'Nobody took this place yet: one person');
    }

    public function testATeamGoesOnWithoutItsCaptain(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim', 'Lee']));
        $lee = $this->idOf('Lee');
        $this->database->update('competition_participant', ['player_id' => self::FAVORITES, 'connected_at' => $this->now()->format('Y-m-d H:i:s')], ['id' => $lee]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::TEAMS);
        $captain = $this->rowOf(self::REGULAR);
        $this->sheet(SheetChange::remove($captain));

        self::assertSame($lee, $this->captainOf(self::TEAMS), 'Whoever took their place looks after it');
        self::assertSame([self::TEAMS => 'paid'], $this->roundsOfRow($lee));
        self::assertSame(4, self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::EVENT)->placesTaken(), 'It keeps all its places');

        $this->sheet(SheetChange::remove($lee));
        self::assertSame([self::TEAMS => 'paid'], $this->roundsOfRow($this->idOf('Kim')));
        self::assertNull($this->captainOf(self::TEAMS), 'The organisers do');
    }

    public function testSomebodyWhoWaitsWithATeamOfTheirOwnNeverLooksAfterASecondOne(): void
    {
        $this->waitingTeamOf(self::ADMIN);
        $team = $this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = ?', [$this->rowOf(self::REGULAR)]);
        self::assertIsString($team);
        $this->sheet(SheetChange::place($this->rowOf(self::ADMIN), self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($team)));
        $this->sheet(SheetChange::remove($this->rowOf(self::REGULAR)));

        self::assertSame(
            [null, $this->rowOf(self::ADMIN)],
            [
                $this->database->fetchOne('SELECT captain_id FROM competition_team_registration WHERE team_id = ?', [$team]),
                $this->database->fetchOne('SELECT captain_id FROM competition_team_registration WHERE round_id = ? AND team_id IS NULL', [self::TEAMS]),
            ],
            'The organisers look after the team, their own waits on',
        );
    }

    public function testThePaymentOfATeamThatEndsStaysWithItsLastPerson(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::TEAMS);
        $row = $this->rowOf(self::REGULAR);
        $team = $this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = ?', [$row]);
        self::assertIsString($team);
        $this->sheet(SheetChange::place($row, self::TEAMS, SheetChange::teamPlace($team), SheetChange::OUT));

        self::assertSame([0, 1], [$this->paidTeams(), $this->paymentsOf($row)]);
        self::assertCount(1, self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $row)->paidAhead);
    }

    public function testATeamPaidByItsCaptainAloneIsNotLostUnasked(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::TEAMS);

        $this->assertRefused(RoundRegistrationRefusal::Paid, new LeaveCompetition(self::EVENT, self::REGULAR));
        self::assertSame(1, $this->paidTeams());
    }

    public function testADeletedRoundLeavesNobodyWhoCameOnlyWithATeam(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim']));
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::TEAMS);
        $this->messageBus->dispatch(new DeleteCompetitionRound(self::TEAMS, self::EVENT));

        self::assertSame(0, $this->peopleNamed('Kim'));
        self::assertSame(1, $this->paymentsOf($this->rowOf(self::REGULAR)), 'What was paid is the captain\'s');
    }

    public function testAPaymentGoesToSomebodyOnTheListNotToWhoeverWasRemoved(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim']));
        $kim = $this->idOf('Kim');
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::TEAMS);
        $this->sheet(SheetChange::remove($this->rowOf(self::REGULAR)));
        self::assertNull($this->captainOf(self::TEAMS));

        $team = $this->database->fetchOne('SELECT id FROM competition_team WHERE round_id = ?', [self::TEAMS]);
        self::assertIsString($team);
        $this->messageBus->dispatch(new TakeEntryOutOfRound(self::EVENT, self::TEAMS, 'team:' . $team));

        self::assertSame([0, 1], [$this->paidTeams(), $this->paymentsOf($kim)]);
    }

    public function testSomebodyInTheRoundWithoutATeamTakesOneTeamsPlace(): void
    {
        $this->wholeTeams(teams: 2);
        $this->chooseTeam(self::REGULAR);
        $this->listed('Robin Listed');
        $this->sheet(SheetChange::place(self::LISTED, self::TEAMS, SheetChange::OUT, SheetChange::IN));

        self::assertSame([2, true], [$this->rounds()[self::TEAMS]->taken, $this->rounds()[self::TEAMS]->isFull()]);
        $this->chooseTeam(self::ADMIN, new TeamToRegister(null, ['Kim']));
        self::assertSame([self::TEAMS => 'waitlisted #1'], $this->roundsOf(self::ADMIN));

        // A waiting captain put in by hand gets a place of their own, and the team's turn and names rest under it
        $this->sheet(SheetChange::place($this->rowOf(self::ADMIN), self::TEAMS, SheetChange::OUT, SheetChange::IN));
        self::assertSame(3, $this->rounds()[self::TEAMS]->taken);
        self::assertSame(1, $this->waitingTeams());
    }

    public function testNamesOfAWaitingTeamAreOnNoPublicPage(): void
    {
        $this->waitingTeamOf(self::ADMIN, 'Zelda Waitington');
        $slug = $this->database->fetchOne('SELECT slug FROM competition WHERE id = ?', [self::EVENT]);
        self::assertIsString($slug);
        self::assertNotNull(self::$kernel);
        $browser = new KernelBrowser(self::$kernel);
        $read = static function (null|string $player) use ($browser, $slug): string {
            $browser->getCookieJar()->clear();

            if ($player !== null) {
                TestingLogin::asPlayer($browser, $player);
            }

            $browser->request('GET', '/en/events/' . $slug);
            self::assertSame(200, $browser->getResponse()->getStatusCode());

            return (string) $browser->getResponse()->getContent();
        };

        foreach ([null, self::FAVORITES, self::REGULAR] as $reader) {
            self::assertStringNotContainsString('Zelda Waitington', $read($reader));
        }

        // Once the team has its places its people are on the public list like everybody else
        $this->manage(self::ADMIN, RoundRegistrationAction::GivePlace, self::TEAMS);
        self::assertStringContainsString('Zelda Waitington', $read(null));
    }

    public function testNamesOfAWaitingTeamGoWithItsRegistration(): void
    {
        $this->waitingTeamOf(self::ADMIN);
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::ADMIN));

        self::assertSame(0, $this->waitingTeams());
    }

    public function testNamesOfAWaitingTeamGoWhenItsCaptainLetsGoOfAPlaceGotByHand(): void
    {
        $this->listed('Robin Listed');
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::ADMIN, self::LISTED));
        $this->waitingTeamOf(self::ADMIN);
        $made = '018d0005-0000-0000-0000-0000000000e3';
        $this->sheet(SheetChange::newTeam($made, self::TEAMS, 'Robins'), SheetChange::place(self::LISTED, self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($made)));
        self::assertSame(1, $this->waitingTeams(), 'The turn rests under the place');
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::ADMIN));

        self::assertSame(0, $this->waitingTeams());
    }

    public function testAWaitingTeamIsGivenUpWithItsTurnWhenItsCaptainPicksANameThatIsInTheRound(): void
    {
        $this->waitingTeamOf(self::ADMIN);
        $this->listed('Robin Listed');
        $made = '018d0005-0000-0000-0000-0000000000e3';
        $this->sheet(
            SheetChange::newTeam($made, self::TEAMS, 'Robins'),
            SheetChange::place($this->rowOf(self::ADMIN), self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($made)),
            SheetChange::place(self::LISTED, self::TEAMS, SheetChange::OUT, SheetChange::IN),
        );
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::ADMIN, self::LISTED));

        self::assertSame('Robins', $this->places(self::LISTED)[self::TEAMS]->teamName, 'The place in the team goes on under the name');
        self::assertSame(0, $this->waitingTeams(), 'No team waits for a captain who has no turn');
    }

    public function testAPlaceWithoutATeamBecomesAWholeTeamUnderAnotherNameOnlyWhereItFits(): void
    {
        $this->wholeTeams(event: 5);
        $this->listed('Robin Listed');
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::ADMIN, self::LISTED));
        $this->chooseTeam(self::ADMIN);
        $team = $this->database->fetchOne('SELECT id FROM competition_team WHERE round_id = ?', [self::TEAMS]);
        self::assertIsString($team);
        $this->sheet(SheetChange::deleteTeam($team));
        $this->choose(self::REGULAR, [self::FIRST]);
        $another = new ChooseRegistrationRounds(self::EVENT, self::ADMIN, [self::TEAMS], notOnTheList: true, teams: [self::TEAMS => new TeamToRegister(null, ['Kim'])]);

        $this->assertRefused(RoundRegistrationRefusal::CannotCancel, $another);
        self::assertSame([self::TEAMS => 'reserved'], $this->roundsOf(self::ADMIN), 'Nothing has changed');

        $this->wholeTeams(event: 6);
        $this->messageBus->dispatch($another);
        self::assertSame([1, 6], [$this->rounds()[self::TEAMS]->taken, self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::EVENT)->placesTaken()]);
    }

    /** What the sheet says before "Only Ben": the pair stops waiting, and waits as before once the place is taken back */
    public function testAWaitingTeamWaitsAsBeforeWhenItsCaptainIsTakenOutAgain(): void
    {
        $this->waitingTeamOf(self::ADMIN);
        $admin = $this->rowOf(self::ADMIN);
        $this->sheet(SheetChange::place($admin, self::TEAMS, SheetChange::OUT, SheetChange::IN));
        self::assertSame([[self::TEAMS => 'reserved'], 0], [$this->roundsOf(self::ADMIN), $this->rounds()[self::TEAMS]->waiting]);
        self::assertTrue($this->places($admin)[self::TEAMS]->hasTeamWaiting);
        self::assertSame(0, $this->peopleNamed('Kim'));
        $this->sheet(SheetChange::place($admin, self::TEAMS, SheetChange::IN, SheetChange::OUT));

        self::assertSame([self::TEAMS => 'waitlisted #1'], $this->roundsOf(self::ADMIN));
        self::assertSame(['Kim', 'Lee'], $this->places($admin)[self::TEAMS]->team?->teammates);
    }

    /** "The payment stays noted for …, for another round" */
    public function testThePaymentOfATeamThatEndedPaysForAnotherRound(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim']));
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::TEAMS);
        $team = $this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = ?', [$this->rowOf(self::REGULAR)]);
        self::assertIsString($team);
        $this->sheet(SheetChange::place($this->rowOf(self::REGULAR), self::TEAMS, SheetChange::teamPlace($team), SheetChange::OUT), SheetChange::place($this->idOf('Kim'), self::TEAMS, SheetChange::teamPlace($team), SheetChange::OUT));
        self::assertSame([1, 0], [$this->paymentsOf($this->rowOf(self::REGULAR)), $this->paidTeams()]);
        $this->choose(self::REGULAR, [self::FIRST]);

        self::assertSame([self::FIRST => 'paid'], $this->roundsOf(self::REGULAR));
    }

    /** "Whoever looks after it gets a confirmation e-mail, if somebody does" */
    public function testATeamNobodyLooksAfterIsPaidWithoutAnEmail(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim']));
        $this->sheet(SheetChange::remove($this->rowOf(self::REGULAR)));
        self::assertNull($this->captainOf(self::TEAMS));
        $before = count(self::getMailerMessages());
        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, $this->idOf('Kim'), RoundRegistrationAction::MarkPaid, self::TEAMS));

        self::assertSame([1, $before], [$this->paidTeams(), count(self::getMailerMessages())]);
    }

    public function testNamesOfAWaitingTeamGoWithItsCaptainsAccount(): void
    {
        $this->waitingTeamOf(self::ADMIN);
        $this->messageBus->dispatch(new DeletePlayer(self::ADMIN));

        self::assertSame(0, $this->waitingTeams());
    }

    public function testATeamWithPlacesOutlivesItsCaptainsAccount(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::ADMIN, new TeamToRegister(null, ['Kim']));
        $this->messageBus->dispatch(new DeletePlayer(self::ADMIN));

        self::assertNull($this->captainOf(self::TEAMS));
        self::assertSame(4, self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::EVENT)->placesTaken());
    }

    public function testNamesOfAWaitingTeamAreForgottenSixtyDaysAfterTheEvent(): void
    {
        $this->waitingTeamOf(self::ADMIN);
        $this->database->executeStatement('UPDATE competition SET date_from = ?, date_to = NULL WHERE id = ?', [$this->now()->modify('-59 days')->format('Y-m-d'), self::EVENT]);
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(1, $this->waitingTeams());

        $this->database->executeStatement('UPDATE competition SET date_from = ? WHERE id = ?', [$this->now()->modify('-62 days')->format('Y-m-d'), self::EVENT]);
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $this->waitingTeams());
    }

    public function testNamesOfAWaitingTeamAreForgottenAtAnEventThatLostItsDate(): void
    {
        $this->waitingTeamOf(self::ADMIN);
        $this->database->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = ?', [self::EVENT]);
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ? WHERE competition_id = ?', [$this->now()->modify('-2 years')->format('Y-m-d H:i:s'), self::EVENT]);
        $this->database->executeStatement('UPDATE competition_participant SET registered_at = ? WHERE competition_id = ?', [$this->now()->modify('-3 years')->format('Y-m-d H:i:s'), self::EVENT]);
        $this->messageBus->dispatch(new EraseParticipantEmails());

        self::assertSame(0, $this->waitingTeams());
    }

    public function testACopyOfTheEventTakesTheSettingAndNoTeam(): void
    {
        $this->wholeTeams(teams: 1);
        $this->chooseTeam(self::REGULAR, new TeamToRegister(null, ['Kim']));
        $this->chooseTeam(self::ADMIN, new TeamToRegister(null, ['Lee']));
        $copy = Uuid::uuid7();
        $this->messageBus->dispatch(new DuplicateCompetition($copy, self::EVENT, self::ADMIN));

        self::assertSame(2, $this->database->fetchOne('SELECT COUNT(*) FROM competition_round WHERE competition_id = ? AND registers_whole_teams', [$copy->toString()]));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_team_registration ctr INNER JOIN competition_round cr ON cr.id = ctr.round_id WHERE cr.competition_id = ?', [$copy->toString()]));
    }

    public function testARoundMovesToAnotherEventWithTheSettingAndNeverUnderATeam(): void
    {
        $this->wholeTeams(teams: 3);
        $this->chooseTeam(self::REGULAR);
        $move = new MoveRoundToCompetition(self::TEAMS, self::EVENT, CompetitionFixture::COMPETITION_WJPC_2024, self::ADMIN);

        try {
            $this->messageBus->dispatch($move);
            self::fail('Moved with a registered team');
        } catch (\Throwable $refused) {
            self::assertInstanceOf(RoundNotMovable::class, $refused instanceof HandlerFailedException ? $refused->getPrevious() : $refused);
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->choose(self::REGULAR, [], [self::TEAMS]);
        $this->messageBus->dispatch($move);
        self::assertSame([CompetitionFixture::COMPETITION_WJPC_2024, true, 3], $this->database->fetchNumeric('SELECT competition_id, registers_whole_teams, registration_capacity FROM competition_round WHERE id = ?', [self::TEAMS]));
    }

    /**
     * An empty number means "no limit": a round would be open to everybody without the organiser having said so
     */
    public function testANumberOfTeamsNeverBecomesNoLimitByItself(): void
    {
        $places = fn (string $round): mixed => $this->database->fetchNumeric('SELECT registers_whole_teams, registration_capacity FROM competition_round WHERE id = ?', [$round]);
        $set = function (): void {
            $this->database->executeStatement("UPDATE competition_round SET category = CASE WHEN id = :teams THEN 'team' ELSE 'duo' END, team_size = CASE WHEN id = :teams THEN 4 END WHERE id IN (:teams, :pairs)", ['teams' => self::TEAMS, 'pairs' => self::PAIRS]);
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->byRound([new RoundPlaces(self::TEAMS, 3, false, wholeTeams: true), new RoundPlaces(self::PAIRS, 5, false, wholeTeams: true)]);
        };

        // The sheet: nobody knows any more how many people a team has
        $set();
        $this->sheet(SheetChange::teamSize(self::TEAMS, 4, null));
        self::assertSame([false, 12], $places(self::TEAMS));

        // The round's form: pairs become people one by one
        $set();
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::PAIRS);
        $this->messageBus->dispatch(new EditCompetitionRound(
            roundId: self::PAIRS,
            competitionId: self::EVENT,
            name: $round->name,
            minutesLimit: $round->minutesLimit ?? 60,
            startsAt: $round->startsAt,
            timezone: 'Europe/Prague',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Solo,
            resultsLink: null,
        ));
        self::assertSame([false, 10], $places(self::PAIRS));

        // The event is online now
        $set();
        $this->messageBus->dispatch($this->editedEvent(isOnline: true));
        self::assertSame([[false, 12], [false, 10]], [$places(self::TEAMS), $places(self::PAIRS)]);
        $this->messageBus->dispatch($this->editedEvent(isOnline: false));

        // Its round moves to an online event
        $set();
        $this->database->executeStatement('UPDATE competition SET is_online = true, series_id = NULL WHERE id = ?', [CompetitionFixture::COMPETITION_WJPC_2024]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new MoveRoundToCompetition(self::TEAMS, self::EVENT, CompetitionFixture::COMPETITION_WJPC_2024, self::ADMIN));
        self::assertSame([false, 12], $places(self::TEAMS));

        // It becomes an edition of an online series
        $this->messageBus->dispatch(new MoveEventToSeries(self::EVENT, CompetitionSeriesFixture::SERIES_EJJ, self::ADMIN, numberTakenSlug: true));
        self::assertSame([false, 10], $places(self::PAIRS));
    }

    public function testNothingThatSaysWhatATeamIsChangesUnderARegisteredTeam(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR);

        $refused = $this->sheet(SheetChange::teamSize(self::TEAMS, 4, 3));
        self::assertInstanceOf(AppliedParticipantSheetChanges::class, $refused);
        self::assertSame('whole_teams_registered', $refused->groups[0]->changes[0]->reason);

        foreach ([WholeTeamsRegistered::EVENT_ONLINE => $this->editedEvent(isOnline: true), 'move' => new MoveEventToSeries(self::EVENT, CompetitionSeriesFixture::SERIES_EJJ, self::ADMIN, numberTakenSlug: true)] as $message) {
            try {
                $this->messageBus->dispatch($message);
                self::fail('Online under a registered team');
            } catch (WholeTeamsRegistered $registered) {
                self::assertSame([WholeTeamsRegistered::EVENT_ONLINE, ['Teams']], [$registered->reason, $registered->roundNames]);
            }

            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }
    }

    public function testTheSettingChangesOnlyWhileNobodyIsIn(): void
    {
        $this->wholeTeams();
        $this->chooseTeam(self::REGULAR);

        foreach ([[new RoundPlaces(self::TEAMS, 3, false, wholeTeams: false)], null] as $places) {
            try {
                $this->byRound($places ?? [], on: $places !== null);
                self::fail('Changed under a registered team');
            } catch (\Throwable $refused) {
                self::assertInstanceOf(WholeTeamsRegistered::class, $refused);
                self::assertSame(['Teams'], $refused->roundNames);
            }

            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }

        // The number of teams may change any time
        $this->byRound([new RoundPlaces(self::TEAMS, 3, false)]);
        self::assertSame([3, 4], [$this->rounds()[self::TEAMS]->capacity, $this->rounds()[self::TEAMS]->teamPlaces]);
    }

    public function testOnlyARoundOfPairsOrOfTeamsWithASizeTakesWholeOnes(): void
    {
        $this->expectException(InvalidRegistrationSettings::class);
        $this->byRound([new RoundPlaces(self::FIRST, null, false, wholeTeams: true)]);
    }

    public function testNotAtAnOnlineEvent(): void
    {
        $this->database->executeStatement('UPDATE competition SET is_online = true WHERE id = ?', [self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->expectException(InvalidRegistrationSettings::class);
        $this->wholeTeams();
    }

    private function editedEvent(bool $isOnline): EditCompetition
    {
        $event = self::getContainer()->get(CompetitionRepository::class)->get(self::EVENT);

        return new EditCompetition(
            competitionId: self::EVENT,
            name: $event->name,
            shortcut: $event->shortcut,
            description: $event->description,
            link: $event->link,
            registrationLink: $event->registrationLink,
            resultsLink: $event->resultsLink,
            location: $event->location,
            locationCountryCode: $event->locationCountryCode,
            dateFrom: $event->dateFrom,
            dateTo: $event->dateTo,
            isOnline: $isOnline,
            logo: null,
            maintainerIds: [],
            eligibility: null,
            eventTypes: null,
        );
    }

    private function wholeTeams(null|int $teams = null, null|int $event = null): void
    {
        $this->byRound([new RoundPlaces(self::TEAMS, $teams, false, wholeTeams: true), new RoundPlaces(self::PAIRS, null, false, wholeTeams: true)], capacity: $event);
    }

    private function chooseTeam(string $playerId, TeamToRegister $team = new TeamToRegister()): void
    {
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, $playerId, [self::TEAMS], teams: [self::TEAMS => $team]));
    }

    /** ... behind another one, with two names written down */
    private function waitingTeamOf(string $playerId, string $name = 'Kim'): void
    {
        $this->wholeTeams(teams: 1);
        $this->chooseTeam(self::REGULAR);
        $this->chooseTeam($playerId, new TeamToRegister(null, [$name, 'Lee']));
        self::assertSame(1, $this->waitingTeams());
    }

    private function waitingTeams(): mixed
    {
        return $this->database->fetchOne("SELECT COUNT(*) FROM competition_team_registration WHERE team_id IS NULL AND teammates <> '[]'");
    }

    private function peopleNamed(string $name): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND name = ? AND deleted_at IS NULL', [self::EVENT, $name]);
        self::assertIsInt($count);

        return $count;
    }

    private function idOf(string $name): string
    {
        $id = $this->database->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND name = ? AND deleted_at IS NULL', [self::EVENT, $name]);
        self::assertIsString($id);

        return $id;
    }

    private function captainOf(string $roundId): mixed
    {
        return $this->database->fetchOne('SELECT captain_id FROM competition_team_registration WHERE round_id = ?', [$roundId]);
    }

    private function paidTeams(): mixed
    {
        return $this->database->fetchOne('SELECT COUNT(*) FROM competition_team_registration WHERE paid_at IS NOT NULL');
    }
}
