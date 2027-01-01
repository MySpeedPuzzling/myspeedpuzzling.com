<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddTeamPlaceName;
use SpeedPuzzling\Web\Message\ChangeTeamPlaceName;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\DeclineTeamPlace;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\FreeTeamPlace;
use SpeedPuzzling\Web\Message\HandWholeTeamOver;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\LeaveWholeTeam;
use SpeedPuzzling\Web\Message\NameWholeTeam;
use SpeedPuzzling\Web\Message\PruneGuestRegistrations;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Message\RewriteWaitingTeam;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetOwnWholeTeams;
use SpeedPuzzling\Web\Query\GetTeamPlacesToTake;
use SpeedPuzzling\Web\Results\OwnTeammate;
use SpeedPuzzling\Web\Results\OwnWholeTeam;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeField;
use SpeedPuzzling\Web\Value\TeammateToRegister;
use SpeedPuzzling\Web\Value\TeamToRegister;
use SpeedPuzzling\Web\Value\WholeTeamActor;
use SpeedPuzzling\Web\Value\WholeTeamRefusal;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What the people of a pair or team that one person registered do with it afterwards, who sees whose link, and what each reads in
 * their bell (docs/features/competitions-management/registration.md "One person registers the whole pair or team"). Counting,
 * waiting and paying are WholeTeamRegistrationTest's.
 */
final class WholeTeamPeopleTest extends RoundRegistrationTestCase
{
    private const string TEAMS = '018d0005-0000-0000-0000-0000000000a6';
    private const string PAIRS = '018d0005-0000-0000-0000-0000000000a7';
    private const string STRIPE = PlayerFixture::PLAYER_WITH_STRIPE;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[self::TEAMS, 'Teams', RoundCategory::Team, 4], [self::PAIRS, 'Pairs', RoundCategory::Duo, null]] as [$id, $name, $category, $size]) {
            $this->messageBus->dispatch(new AddCompetitionRound(Uuid::fromString($id), self::EVENT, $name, 60, $this->now()->modify('+62 days'), 'Europe/Prague', null, null, $category, teamSize: $size));
        }

        $this->byRound([new RoundPlaces(self::TEAMS, 1, false, wholeTeams: true), new RoundPlaces(self::PAIRS, null, false, wholeTeams: true)]);
    }

    public function testTheCaptainSeesTheLinkOnlyOfSomebodyThisRegistrationWroteDown(): void
    {
        $this->listed('Robin Listed');
        $this->register(['Kim', 'robin listed']);
        // The organisers had a Robin already, and put them into the same team by hand
        $this->sheet(SheetChange::place(self::LISTED, self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($this->teamId())));
        $this->forget();
        $this->database->executeStatement("UPDATE competition_participant SET claim_token = 'C1aimRobinListed222222' WHERE id = ?", [self::LISTED]);

        $team = $this->teamOf(self::REGULAR);
        self::assertNotNull($this->linkOf($team, 'Kim'));
        self::assertNotNull($this->linkOf($team, 'robin listed'));
        self::assertNull(self::getContainer()->get(GetOwnWholeTeams::class)->linkOf($team, self::LISTED), 'Theirs was there before');
        self::assertFalse($team->find(self::LISTED)?->isWrittenDown);

        // ... nor does the captain rename them, take them off or answer for them
        $this->refused(WholeTeamRefusal::NotYours, new FreeTeamPlace($this->actor(self::REGULAR), self::LISTED));
        $this->refused(WholeTeamRefusal::NotYours, new ChangeTeamPlaceName($this->actor(self::REGULAR), self::LISTED, 'Somebody Else'));
    }

    public function testALinkIsGoneOnceItsPlaceIsTaken(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->takesPlace('Kim', self::FAVORITES);

        $team = $this->teamOf(self::REGULAR);
        self::assertNull($this->linkOf($team, 'Kim'));
        self::assertNotNull($this->linkOf($team, 'Lee'));
        self::assertNull($this->linkOf($this->teamOf(self::FAVORITES), 'Lee'), 'Only whoever looks after the team');
        $this->refused(WholeTeamRefusal::NotYours, new FreeTeamPlace($this->actor(self::REGULAR), $this->idOf('Kim')));
        $this->refused(WholeTeamRefusal::NotCaptain, new FreeTeamPlace($this->actor(self::FAVORITES), $this->idOf('Lee')));
    }

    public function testTheLinksBelongToTheTeamNotToWhoWroteThemDown(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->takesPlace('Kim', self::FAVORITES);
        $this->send(new HandWholeTeamOver($this->actor(self::REGULAR), $this->idOf('Kim')));

        self::assertNotNull($this->linkOf($this->teamOf(self::FAVORITES), 'Lee'));
        self::assertNull($this->linkOf($this->teamOf(self::REGULAR), 'Lee'));
        self::assertSame('You look after your team for Teams at Czech National Championship 2024 now. John Doe handed it over to you.', $this->said($this->linesOf(self::FAVORITES, NotificationType::WholeTeamHandedOver)[0]));
    }

    public function testSomebodyTheOrganisersTookOffIsNotThereAndComesBackWithTheirLink(): void
    {
        $this->register(['Kim']);
        $kim = $this->idOf('Kim');
        $link = $this->linkOf($this->teamOf(self::REGULAR), 'Kim');
        $this->sheet(SheetChange::remove($kim));
        $this->forget();

        self::assertNull($this->teamOf(self::REGULAR)->find($kim));
        self::assertNull(self::getContainer()->get(GetOwnWholeTeams::class)->linkOf($this->teamOf(self::REGULAR), $kim));
        self::assertNotNull($link);
    }

    public function testAnotherNameKeepsTheLinkAndTheLastDayForChangesHolds(): void
    {
        $this->register(['Kim']);
        $kim = $this->idOf('Kim');
        $link = $this->linkOf($this->teamOf(self::REGULAR), 'Kim');
        $this->send(new ChangeTeamPlaceName($this->actor(self::REGULAR), $kim, 'Kim Novak'));
        $this->send(new NameWholeTeam($this->actor(self::REGULAR), '  Night   Owls '));

        $team = $this->teamOf(self::REGULAR);
        self::assertSame(['Night Owls', 'Kim Novak', $link], [$team->name, $team->find($kim)?->name, $this->linkOf($team, 'Kim Novak')]);

        foreach (['' => WholeTeamRefusal::NameMissing, str_repeat('a', 300) => WholeTeamRefusal::NameTooLong] as $name => $refusal) {
            $this->refused($refusal, new ChangeTeamPlaceName($this->actor(self::REGULAR), $kim, (string) $name));
        }

        $this->startsAt(self::TEAMS, '-1 hour');
        $this->refused(WholeTeamRefusal::Closed, new ChangeTeamPlaceName($this->actor(self::REGULAR), $kim, 'Lee'));
        $this->refused(WholeTeamRefusal::Closed, new FreeTeamPlace($this->actor(self::REGULAR), $kim));
        $this->refused(WholeTeamRefusal::Closed, new LeaveWholeTeam($this->actor(self::REGULAR)));
    }

    public function testANameTheOrganisersCorrectedIsTheirs(): void
    {
        $this->register(['Kim', 'Lee']);
        $kim = $this->idOf('Kim');
        $link = $this->linkOf($this->teamOf(self::REGULAR), 'Kim');
        $this->send(new ChangeTeamPlaceName($this->actor(self::REGULAR), $kim, 'Kim Novak'));
        self::assertFalse($this->teamOf(self::REGULAR)->find($kim)?->isNameCorrected);
        $this->sheet(SheetChange::field($kim, SheetChangeField::Name, 'Kim Novak', 'Kim Nowak'));
        $this->forget();

        $team = $this->teamOf(self::REGULAR);
        self::assertSame(['Kim Nowak', true, $link], [$team->find($kim)?->name, $team->find($kim)?->isNameCorrected, $this->linkOf($team, 'Kim Nowak')]);
        $this->refused(WholeTeamRefusal::NotYours, new ChangeTeamPlaceName($this->actor(self::REGULAR), $kim, 'Kim Novak'));
        // Somebody whose place is taken changes their name themselves
        $this->takesPlace('Lee', self::FAVORITES);
        $this->refused(WholeTeamRefusal::NotYours, new ChangeTeamPlaceName($this->actor(self::REGULAR), $this->idOf('Lee'), 'Lia'));
        self::assertSame(1, $this->peopleNamed('Kim Nowak'));
    }

    /** hidden-names.md "Deleting a name": it never comes back, and the link went with it */
    public function testANameDeletedForGoodIsNotWrittenBack(): void
    {
        $this->register(['Kim']);
        $kim = $this->idOf('Kim');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->find(CompetitionParticipant::class, $kim)?->deleteName('Hidden Puzzler 4F2A', 'key', new DateTimeImmutable('2026-10-14 12:00'));
        $entityManager->flush();
        $this->forget();

        $team = $this->teamOf(self::REGULAR);
        self::assertSame(['Hidden Puzzler 4F2A', true], [$team->find($kim)?->name, $team->find($kim)?->isNameCorrected]);
        self::assertNull(self::getContainer()->get(GetOwnWholeTeams::class)->linkOf($team, $kim));
        $this->refused(WholeTeamRefusal::NotYours, new ChangeTeamPlaceName($this->actor(self::REGULAR), $kim, 'Kim'));
        self::assertSame(0, $this->peopleNamed('Kim'));
        // The place is still the team's to give to somebody else
        $this->send(new FreeTeamPlace($this->actor(self::REGULAR), $kim));
        self::assertNull($this->teamOf(self::REGULAR)->find($kim));
    }

    /** Kim took the place as the captain wrote it down and goes on as somebody the organisers had on their list */
    public function testThePlaceNeverMovesOntoSomebodyOfTheOrganisersList(): void
    {
        $this->listed('Robin Listed');
        $this->database->executeStatement("UPDATE competition_participant SET claim_token = 'C1aimRobinListed222222' WHERE id = ?", [self::LISTED]);
        $this->register(['Kim']);
        $kim = $this->idOf('Kim');
        $this->takesPlace('Kim', self::FAVORITES);
        $this->send(new ClaimParticipantByToken(self::EVENT, 'C1aimRobinListed222222', self::FAVORITES, switch: true));
        self::assertSame(self::LISTED, $this->rowOf(self::FAVORITES));

        // Put into the team by hand, and the account let go of: nobody's place, and still not the captain's to look after
        $this->sheet(SheetChange::place(self::LISTED, self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($this->teamId())));
        $this->database->executeStatement("UPDATE competition_participant SET player_id = NULL, claim_token = 'C1aimRobinListed222222' WHERE id = ?", [self::LISTED]);
        $this->forget();

        $team = $this->teamOf(self::REGULAR);
        self::assertSame([false, false], [$team->find(self::LISTED)?->tookTheirPlace, $team->find(self::LISTED)?->isWrittenDown]);
        self::assertNull($this->linkOf($team, 'Robin Listed'));
        $this->refused(WholeTeamRefusal::NotYours, new FreeTeamPlace($this->actor(self::REGULAR), self::LISTED));
        self::assertSame([$kim], $this->database->fetchFirstColumn('SELECT participant_id FROM competition_team_place'), 'It stays with whom it wrote down');
    }

    /** The name came from their profile, whoever wrote it down */
    public function testADeletedAccountTakesItsNameAlong(): void
    {
        $picked = new TeammateToRegister(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, self::FAVORITES, isPicked: true);
        $this->register([$picked, 'Kim']);
        $this->register(['Lee', $picked], self::ADMIN);
        $asked = $this->idOf(PlayerFixture::PLAYER_WITH_FAVORITES_NAME);
        self::assertSame(['Lee', PlayerFixture::PLAYER_WITH_FAVORITES_NAME], $this->teamOf(self::ADMIN)->othersNames(), 'This one waits');
        $this->send(new DeletePlayer(self::FAVORITES));

        self::assertSame(0, $this->peopleNamed(PlayerFixture::PLAYER_WITH_FAVORITES_NAME));
        self::assertSame(['', null], array_values((array) $this->database->fetchAssociative('SELECT name, claim_token FROM competition_participant WHERE id = ?', [$asked])));
        self::assertSame(['Kim'], $this->teamOf(self::REGULAR)->othersNames(), 'The place is free, and stays the team\'s');
        self::assertSame(4, $this->placesTaken());
        self::assertSame(['Lee'], $this->teamOf(self::ADMIN)->othersNames());
        $this->isToldWithoutAName(self::REGULAR, NotificationType::TeammateLeft, "Somebody isn't playing. The place in your team for Teams at Czech National Championship 2024 is free.");
        self::assertSame([], $this->linesOf(self::ADMIN, NotificationType::TeammateLeft), 'A team that waits has no place yet');
    }

    /** A round that began, or is over, has no free place to tell of */
    public function testNothingIsToldOfAnAccountDeletedAfterTheRound(): void
    {
        $this->register(['Kim', new TeammateToRegister(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, self::FAVORITES, isPicked: true)]);
        $this->takesPlace('Kim', self::STRIPE);
        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-10 10:00:00' WHERE id = ?", [self::TEAMS]);
        $this->forget();
        $this->send(new DeletePlayer(self::FAVORITES));
        $this->send(new DeletePlayer(self::STRIPE));

        self::assertSame([], $this->linesOf(self::REGULAR, NotificationType::TeammateLeft));
    }

    /** ... nor anything to look after */
    public function testNobodyIsToldToLookAfterATeamWhoseRoundIsOver(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->takesPlace('Kim', self::FAVORITES);
        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-10 10:00:00' WHERE id = ?", [self::TEAMS]);
        $this->forget();
        $this->send(new DeletePlayer(self::REGULAR));

        self::assertSame([], $this->linesOf(self::FAVORITES, NotificationType::WholeTeamHandedOver));
    }

    public function testWhoeverGoesOnWithTheTeamOfADeletedAccountIsTold(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->takesPlace('Kim', self::FAVORITES);
        $this->send(new DeletePlayer(self::REGULAR));

        self::assertTrue($this->teamOf(self::FAVORITES)->isLedByReader());
        $this->isToldWithoutAName(self::FAVORITES, NotificationType::WholeTeamHandedOver, 'You look after your team for Teams at Czech National Championship 2024 now. Somebody handed it over to you.');
    }

    /** "Ann registered you for their team" goes with Ann's account (the line's actor); a row without a name is somebody, never a gap */
    public function testTheLineOfWhoWasRegisteredNeverBeginsWithoutAName(): void
    {
        $this->register([new TeammateToRegister('Kim', self::FAVORITES, true)]);
        self::assertSame(['John Doe registered you for their team'], array_map($this->said(...), $this->linesOf(self::FAVORITES, NotificationType::NamedAsTeammate)));
        $this->database->executeStatement("UPDATE competition_participant SET name = '' WHERE id = ?", [$this->rowOf(self::REGULAR)]);
        $this->forget();
        self::assertSame(['Somebody registered you for their team'], array_map($this->said(...), $this->linesOf(self::FAVORITES, NotificationType::NamedAsTeammate)));

        $this->send(new DeletePlayer(self::REGULAR));
        self::assertSame([], $this->linesOf(self::FAVORITES, NotificationType::NamedAsTeammate));
    }

    public function testSoDoesAnAccountThatTookItsPlace(): void
    {
        $this->register(['Kim', 'Lee']);
        $kim = $this->idOf('Kim');
        $this->takesPlace('Kim', self::FAVORITES);
        $this->send(new DeletePlayer(self::FAVORITES));

        self::assertSame('', $this->database->fetchOne('SELECT name FROM competition_participant WHERE id = ?', [$kim]));
        self::assertSame(['Lee'], $this->teamOf(self::REGULAR)->othersNames());
        self::assertSame(4, $this->placesTaken());
        $this->isToldWithoutAName(self::REGULAR, NotificationType::TeammateLeft, "Somebody isn't playing. The place in your team for Teams at Czech National Championship 2024 is free.");
    }

    /** Nobody without an account is at the event before their address is confirmed, and neither is whom they wrote down */
    public function testNamesOfARegistrationNobodyConfirmedGoInTheUsualTime(): void
    {
        $this->byRound([new RoundPlaces(self::TEAMS, 1, false, wholeTeams: true)], withoutAccount: true);
        $teams = new RegistrationOwnAnswers([self::TEAMS => new RegistrationOwnAnswer(text: 'Night Owls', people: [new RegistrationNamedPerson('Kim')])]);
        $this->send(new RequestGuestRegistration(self::EVENT, 'Robin Reed', null, 'captain@example.com', 'en', [self::TEAMS], answers: new RegistrationAnswers(teams: $teams)));
        self::assertSame(1, $this->database->fetchOne("SELECT COUNT(*) FROM guest_registration WHERE teams::text LIKE '%Kim%'"));
        self::assertSame(0, $this->peopleNamed('Kim'));
        $this->send(new PruneGuestRegistrations());
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM guest_registration'));

        $this->database->executeStatement('UPDATE guest_registration SET requested_at = ?', [$this->now()->modify(sprintf('-%d hours -16 minutes', GuestRegistration::CONFIRM_WITHIN_HOURS))->format('Y-m-d H:i:s')]);
        $this->forget();
        $this->send(new PruneGuestRegistrations());
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM guest_registration'));
    }

    public function testAFreePlaceIsFilledAndNoMoreThanThereAre(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->send(new AddTeamPlaceName($this->actor(self::REGULAR), 'Sam'));
        self::assertSame([], $this->teamOf(self::REGULAR)->freePlaces());
        $this->refused(WholeTeamRefusal::NoFreePlace, new AddTeamPlaceName($this->actor(self::REGULAR), 'Alex'));

        $this->send(new FreeTeamPlace($this->actor(self::REGULAR), $this->idOf('Sam')));
        self::assertSame(0, $this->peopleNamed('Sam'));
        self::assertCount(1, $this->teamOf(self::REGULAR)->freePlaces());
        $this->refused(WholeTeamRefusal::AlreadyIn, new AddTeamPlaceName($this->actor(self::REGULAR), 'kim'));
        $this->send(new AddTeamPlaceName($this->actor(self::REGULAR), 'Alex'));
        self::assertSame(4, $this->placesTaken(), 'It had all its places before');
    }

    /**
     * Through this link only the place in the captain's team goes, never anything else of the person
     */
    public function testNotPlayingGivesOnlyTheCaptainsPlaceBack(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::TEAMS);
        $kim = $this->idOf('Kim');
        $token = $this->tokenOf($kim);
        $this->sheet(SheetChange::place($kim, self::FIRST, SheetChange::OUT, SheetChange::IN));
        $this->forget();
        $this->send(new DeclineTeamPlace(self::EVENT, $token));

        self::assertSame([self::FIRST], array_keys($this->roundsOfRow($kim)), 'The round the organisers gave them stays');
        self::assertSame([self::TEAMS => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertCount(2, $this->teamOf(self::REGULAR)->freePlaces());
        $line = $this->linesOf(self::REGULAR, NotificationType::TeammateLeft)[0];
        self::assertSame("Kim isn't playing. The place in your team for Teams at Czech National Championship 2024 is free.", $this->said($line));

        // Somebody nobody else had: off the list, and their link is dead - a new name gets a new one
        $lee = $this->tokenOf($this->idOf('Lee'));
        $this->send(new DeclineTeamPlace(self::EVENT, $lee));
        self::assertSame(0, $this->peopleNamed('Lee'));
        $this->refused(WholeTeamRefusal::NotInTeam, new DeclineTeamPlace(self::EVENT, $lee));
        $this->send(new AddTeamPlaceName($this->actor(self::REGULAR), 'Lee'));
        self::assertNotSame($lee, $this->tokenOf($this->idOf('Lee')));
    }

    public function testNotPlayingNeverTakesOffWhoTookTheirPlaceNorWhoWasListedBefore(): void
    {
        $this->register(['Kim']);
        $token = $this->tokenOf($this->idOf('Kim'));
        $this->takesPlace('Kim', self::FAVORITES);
        $this->refused(WholeTeamRefusal::Taken, new DeclineTeamPlace(self::EVENT, $token));
        self::assertSame([self::TEAMS => 'reserved'], $this->roundsOf(self::FAVORITES));

        $this->listed('Robin Listed', self::FIRST);
        $this->database->executeStatement("UPDATE competition_participant SET claim_token = 'C1aimRobinListed222222' WHERE id = ?", [self::LISTED]);
        $this->sheet(SheetChange::place(self::LISTED, self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($this->teamId())));
        $this->forget();
        $this->refused(WholeTeamRefusal::NotInTeam, new DeclineTeamPlace(self::EVENT, 'C1aimRobinListed222222'));
        self::assertCount(2, $this->roundsOfRow(self::LISTED));
    }

    public function testWhoLeavesTellsTheTeamAndTheTeamKeepsItsPlaces(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->takesPlace('Kim', self::FAVORITES);
        $this->send(new LeaveWholeTeam($this->actor(self::FAVORITES)));

        self::assertSame(0, $this->peopleNamed('Kim'));
        self::assertSame(4, $this->placesTaken());
        self::assertCount(1, $this->linesOf(self::REGULAR, NotificationType::TeammateLeft));
    }

    public function testACaptainLeavesOnlyToSomebodyWhoTookTheirPlace(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->takesPlace('Kim', self::FAVORITES);
        $this->refused(WholeTeamRefusal::NobodyToHandTo, new LeaveWholeTeam($this->actor(self::REGULAR), $this->idOf('Lee')));
        $this->refused(WholeTeamRefusal::NobodyToHandTo, new HandWholeTeamOver($this->actor(self::REGULAR), $this->rowOf(self::REGULAR)));
        $this->send(new LeaveWholeTeam($this->actor(self::REGULAR), $this->idOf('Kim')));

        self::assertTrue($this->teamOf(self::FAVORITES)->isLedByReader());
        self::assertCount(2, $this->teamOf(self::FAVORITES)->freePlaces());
        self::assertSame([], self::getContainer()->get(GetOwnWholeTeams::class)->ofPlayer(self::EVENT, self::REGULAR));
    }

    /**
     * "Cancel registration" of everything: whoever has been in the team longest of those who took their place goes on with it
     */
    public function testACaptainWhoCancelsEverythingLeavesTheTeamToWhoTookTheirPlaceFirst(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->takesPlace('Lee', self::ADMIN);
        $this->takesPlace('Kim', self::FAVORITES);
        $this->send(new LeaveCompetition(self::EVENT, self::REGULAR));

        self::assertSame('Kim', $this->teamOf(self::ADMIN)->captain?->name);
        self::assertCount(1, $this->linesOf(self::FAVORITES, NotificationType::WholeTeamHandedOver));
        self::assertSame([], $this->linesOf(self::ADMIN, NotificationType::WholeTeamHandedOver));
    }

    public function testACancelledTeamIsToldToWhoTookTheirPlaceAndWithoutANameAcrossABlock(): void
    {
        $this->register(['Kim', 'Lee', 'Sam']);
        $this->takesPlace('Kim', self::FAVORITES);
        $this->takesPlace('Lee', self::ADMIN);
        $this->block(self::ADMIN, self::REGULAR);
        $this->send(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [], [self::TEAMS]));

        self::assertSame('John Doe cancelled your team for Teams at Czech National Championship 2024. You have no place there any more.', $this->said($this->linesOf(self::FAVORITES, NotificationType::WholeTeamCancelled)[0]));
        self::assertSame('Somebody cancelled your team for Teams at Czech National Championship 2024. You have no place there any more.', $this->said($this->linesOf(self::ADMIN, NotificationType::WholeTeamCancelled)[0]));
        self::assertSame([], $this->linesOf(self::REGULAR, NotificationType::WholeTeamCancelled), 'They did it themselves');
        self::assertSame(2, $this->database->fetchOne("SELECT COUNT(*) FROM notification WHERE type IN ('WholeTeamCancelled', 'WholeTeamHandedOver', 'TeammateLeft') AND target_competition_round_id = ?", [self::TEAMS]), 'Nobody else');
        self::assertSame(0, $this->placesTaken());
    }

    public function testWhoWasPickedIsAskedInTheirBellAndNobodyAcrossABlock(): void
    {
        $this->block(self::STRIPE, self::REGULAR);
        $this->register([
            new TeammateToRegister(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, self::FAVORITES, isPicked: true),
            new TeammateToRegister(PlayerFixture::PLAYER_WITH_STRIPE_NAME, self::STRIPE, isPicked: true),
        ]);

        $lines = $this->linesOf(self::FAVORITES, NotificationType::NamedAsTeammate);
        self::assertCount(1, $lines);
        self::assertTrue($lines[0]->isAboutWholeTeam());
        self::assertSame([], $this->linesOf(self::STRIPE, NotificationType::NamedAsTeammate));

        $places = self::getContainer()->get(GetTeamPlacesToTake::class);
        self::assertSame($this->tokenOf($this->idOf(PlayerFixture::PLAYER_WITH_FAVORITES_NAME)), $places->linkOfAsked(self::EVENT, self::TEAMS, self::FAVORITES));
        self::assertNull($places->linkOfAsked(self::EVENT, self::TEAMS, self::STRIPE));
        self::assertNull($places->linkOfAsked(self::EVENT, self::TEAMS, self::ADMIN));

        // The captain's page tells them apart in nothing
        $asked = array_values(array_filter($this->teamOf(self::REGULAR)->people, static fn (OwnTeammate $person): bool => $person->isReader === false));
        self::assertSame(['asked', 'asked'], array_map(static fn (OwnTeammate $person): null|string => $person->state(), $asked));

        // Taken off before they read it: the line goes too
        $this->send(new FreeTeamPlace($this->actor(self::REGULAR), $this->idOf(PlayerFixture::PLAYER_WITH_FAVORITES_NAME)));
        self::assertSame([], $this->linesOf(self::FAVORITES, NotificationType::NamedAsTeammate));
    }

    public function testAWaitingTeamIsRewrittenAsAWhole(): void
    {
        $this->register(['Kim']);
        $this->register(['Lee', 'Sam'], self::ADMIN);
        $this->send(new RewriteWaitingTeam($this->actor(self::ADMIN), new TeamToRegister('Late Ones', ['Sam', 'Alex'])));

        $team = $this->teamOf(self::ADMIN);
        self::assertSame([true, 'Late Ones', ['Sam', 'Alex']], [$team->isWaiting, $team->name, $team->othersNames()]);
        self::assertSame(0, $this->peopleNamed('Alex'));
        $this->refused(WholeTeamRefusal::NoFreePlace, new RewriteWaitingTeam($this->actor(self::ADMIN), new TeamToRegister(null, ['1', '2', '3', '4'])));
        $this->refused(WholeTeamRefusal::NotInTeam, new RewriteWaitingTeam($this->actor(self::REGULAR), new TeamToRegister()));

        $this->manage(self::ADMIN, RoundRegistrationAction::GivePlace, self::TEAMS);
        $this->forget();
        self::assertNotNull($this->linkOf($this->teamOf(self::ADMIN), 'Alex'));
    }

    public function testWhoWasWrittenDownIsForgottenSixtyDaysAfterTheEvent(): void
    {
        $this->register(['Kim']);
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM competition_team_place'));
        $this->database->executeStatement('UPDATE competition SET date_from = ?, date_to = NULL WHERE id = ?', [$this->now()->modify('-70 days')->format('Y-m-d'), self::EVENT]);
        $this->forget();
        $this->messageBus->dispatch(new EraseParticipantEmails());

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_team_place'));
        self::assertSame(1, $this->peopleNamed('Kim'), 'The name stays with the event');
    }

    public function testSoItIsAtAnEventThatLostItsDate(): void
    {
        $this->register(['Kim']);
        $this->database->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = ?', [self::EVENT]);
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ? WHERE competition_id = ?', [$this->now()->modify('-2 years')->format('Y-m-d H:i:s'), self::EVENT]);
        $this->database->executeStatement('UPDATE competition_participant SET registered_at = ? WHERE competition_id = ?', [$this->now()->modify('-3 years')->format('Y-m-d H:i:s'), self::EVENT]);
        $this->forget();
        $this->messageBus->dispatch(new EraseParticipantEmails());

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_team_place'));
    }

    /**
     * @param list<string|TeammateToRegister> $people
     */
    private function register(array $people, string $playerId = self::REGULAR): void
    {
        $this->send(new ChooseRegistrationRounds(self::EVENT, $playerId, [self::TEAMS], teams: [self::TEAMS => new TeamToRegister(null, $people)]));
    }

    private function takesPlace(string $name, string $playerId): void
    {
        $this->send(new ClaimParticipantByToken(self::EVENT, $this->tokenOf($this->idOf($name)), $playerId));
        self::assertSame($playerId, $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = ?', [$this->idOf($name)]));
    }

    private function send(object $message): void
    {
        $this->messageBus->dispatch($message);
        $this->forget();
    }

    private function forget(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function refused(WholeTeamRefusal $refusal, object $message): void
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (WholeTeamRefused $refused) {
            $this->forget();
            self::assertSame($refusal, $refused->refusal);

            return;
        }

        self::fail('Must be refused: ' . $refusal->value);
    }

    private function actor(string $playerId): WholeTeamActor
    {
        return new WholeTeamActor(self::EVENT, self::TEAMS, $playerId);
    }

    private function teamOf(string $playerId): OwnWholeTeam
    {
        $teams = self::getContainer()->get(GetOwnWholeTeams::class)->ofPlayer(self::EVENT, $playerId);
        self::assertSame([self::TEAMS], array_keys($teams));

        return $teams[self::TEAMS];
    }

    private function linkOf(OwnWholeTeam $team, string $name): null|string
    {
        return self::getContainer()->get(GetOwnWholeTeams::class)->linkOf($team, $this->idOf($name));
    }

    private function teamId(): string
    {
        $id = $this->database->fetchOne('SELECT id FROM competition_team WHERE round_id = ?', [self::TEAMS]);
        self::assertIsString($id);

        return $id;
    }

    private function idOf(string $name): string
    {
        $id = $this->database->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND name = ? AND deleted_at IS NULL', [self::EVENT, $name]);
        self::assertIsString($id);

        return $id;
    }

    private function tokenOf(string $participantId): string
    {
        $token = $this->database->fetchOne('SELECT claim_token FROM competition_participant WHERE id = ?', [$participantId]);
        self::assertIsString($token);

        return $token;
    }

    private function peopleNamed(string $name): mixed
    {
        return $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND name = ? AND deleted_at IS NULL', [self::EVENT, $name]);
    }

    private function placesTaken(): int
    {
        return self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::EVENT)->placesTaken();
    }

    private function block(string $blocker, string $blocked): void
    {
        $this->database->insert('user_block', ['id' => Uuid::uuid7()->toString(), 'blocker_id' => $blocker, 'blocked_id' => $blocked, 'blocked_at' => $this->now()->format('Y-m-d H:i:s'), 'source' => 'self']);
    }

    /** What the worker finds: the places themselves put it there */
    private function work(): void
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        $queued = array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $queue->getSent()), static fn (object $message): bool => $message instanceof RegistrationPlacesChanged);
        $queue->reset();

        foreach ($queued as $message) {
            $this->send(new Envelope($message, [new ReceivedStamp('async')]));
        }
    }

    /**
     * @return list<PlayerNotification>
     */
    private function linesOf(string $playerId, NotificationType $type): array
    {
        $this->work();

        return array_values(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($playerId, 50),
            static fn (PlayerNotification $line): bool => $line->notificationType === $type && $line->participantLinkCompetitionId === self::EVENT,
        ));
    }

    private function isToldWithoutAName(string $playerId, NotificationType $type, string $sentence): void
    {
        $lines = $this->linesOf($playerId, $type);
        self::assertSame([$sentence], array_map($this->said(...), $lines));
        self::assertNull($lines[0]->participantLinkParticipantName);
        self::assertNull($this->database->fetchOne('SELECT actor_player_id FROM notification WHERE player_id = ? AND type = ?', [$playerId, $type->value]));
    }

    /** The sentence of the bell */
    private function said(PlayerNotification $line): string
    {
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/notifications'));
        $row = new Crawler(self::getContainer()->get('twig')->render('notifications/_event.html.twig', ['notification' => $line, 'position' => 1, 'is_new' => false, 'social' => null]));

        return $row->filter('.ntf-sentence')->text();
    }
}
