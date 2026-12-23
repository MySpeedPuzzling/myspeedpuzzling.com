<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueDoor;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\MoveRoundToCompetition;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\SheetChange;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What stays of somebody's rounds when others act: a claim the organiser approves, a round deleted or moved, a substitute
 * at the venue, one save that unlinks a name and pairs it (docs/features/competitions-management/registration.md).
 */
final class RoundRegistrationHandoverTest extends RoundRegistrationTestCase
{
    private const string PAIRS = '018d0005-0000-0000-0000-0000000000a5';
    private const string CLAIMED = '018d0005-0000-0000-0000-0000000000b9';

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideWhoseRow(): iterable
    {
        yield 'their own registration' => [false];
        yield 'a name on the organiser\'s list' => [true];
    }

    #[DataProvider('provideWhoseRow')]
    public function testAnApprovedClaimGivesUpWhatTheySaidYesTo(bool $onTheList): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);

        if ($onTheList) {
            $this->listed('Robin Reed', self::SECOND, player: self::REGULAR);
        }

        $this->choose(self::REGULAR, [self::FIRST]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);
        $old = $this->rowOf(self::REGULAR);
        $this->claim(releases: true);

        $this->sheet(SheetChange::player(self::CLAIMED, null, self::REGULAR));

        self::assertSame(self::CLAIMED, $this->rowOf(self::REGULAR));
        self::assertSame(0, $this->paymentsOf($old));
        self::assertSame($onTheList ? [self::SECOND => 'reserved'] : [], $this->roundsOfRow($old));
        $this->choose(self::ADMIN, [self::FIRST]);
        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(self::ADMIN), 'The place is free again');

        if ($onTheList === false) {
            self::assertNotNull($this->database->fetchOne('SELECT paid_at FROM competition_participant WHERE id = ?', [$old]), 'The organiser\'s record');
        }
    }

    public function testTheOrganiserUnlinkingANameKeepsWhatWasPaid(): void
    {
        $this->byRound();
        $this->listed('Robin Reed', player: self::REGULAR);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);

        $this->sheet(SheetChange::player(self::LISTED, self::REGULAR, null));

        self::assertSame([self::FIRST => 'paid'], $this->roundsOfRow(self::LISTED));
    }

    public function testWithTheirOnlyPlaceDeletedSomebodyWhoWaitsElsewhereIsNotGoing(): void
    {
        $this->waitsForTheSecondAndWasPutInto(self::FIRST);

        $this->messageBus->dispatch(new DeleteCompetitionRound(self::FIRST, self::EVENT));

        self::assertSame([self::SECOND => 'waitlisted #1'], $this->roundsOf(self::ADMIN));
        self::assertSame('waitlisted', $this->eventStatusOf(self::ADMIN));
    }

    public function testWithTheirOnlyPlaceTakenOverSomebodyWhoWaitsElsewhereIsNotGoing(): void
    {
        $venueId = $this->venue();
        $this->waitsForTheSecondAndWasPutInto(self::FIRST);
        $original = $this->rowOf(self::ADMIN);

        $outcome = $this->atTheDoor($venueId, typedName: 'Sam Stand-in', insteadOfName: $this->sheetName($original));
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(self::EVENT, $outcome->checkInId, self::ADMIN, true, $original, roundIds: [self::FIRST]));

        self::assertSame([self::SECOND => 'waitlisted #1'], $this->roundsOf(self::ADMIN));
        self::assertSame('waitlisted', $this->eventStatusOf(self::ADMIN));
    }

    public function testLetInByTheHostTheyAreGoingUntilTheHostTakesItBack(): void
    {
        $venueId = $this->venue();
        $this->byRound([new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::FAVORITES, [self::SECOND]);
        $this->choose(self::ADMIN, [self::SECOND]);
        $row = $this->rowOf(self::ADMIN);
        // Registered before they came: the link is not the check-in's
        $this->database->executeStatement("UPDATE competition_participant SET connected_at = connected_at - INTERVAL '1 day' WHERE id = ?", [$row]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $outcome = $this->atTheDoor($venueId, playerId: self::ADMIN);
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(self::EVENT, $outcome->checkInId, self::ADMIN, true, $row));
        self::assertSame('reserved', $this->eventStatusOf(self::ADMIN));
        self::assertSame([self::SECOND => 'waitlisted #1'], $this->roundsOf(self::ADMIN));

        $this->messageBus->dispatch(new TakeBackVenueCheckIn(self::EVENT, $row, self::ADMIN));

        self::assertSame('waitlisted', $this->eventStatusOf(self::ADMIN));
        self::assertSame([self::SECOND => 'waitlisted #1'], $this->roundsOf(self::ADMIN));
    }

    public function testARoundNobodyWaitsForAnyMoreIsMovedAndForgotten(): void
    {
        $this->byRound([new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::REGULAR, [self::SECOND, self::FIRST]);
        $this->sheet(SheetChange::place($this->rowOf(self::REGULAR), self::SECOND, 'in', 'out'));

        $this->messageBus->dispatch(new MoveRoundToCompetition(self::SECOND, self::EVENT, CompetitionFixture::COMPETITION_WJPC_2024, self::ADMIN));

        self::assertSame(CompetitionFixture::COMPETITION_WJPC_2024, $this->database->fetchOne('SELECT competition_id FROM competition_round WHERE id = ?', [self::SECOND]));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_round_registration WHERE round_id = ?', [self::SECOND]));
    }

    public function testUnlinkedAndPutIntoAPairInOneSaveTheyAreInTheRound(): void
    {
        $this->messageBus->dispatch(new AddCompetitionRound(Uuid::fromString(self::PAIRS), self::EVENT, 'Pairs', 60, $this->now()->modify('+62 days'), 'Europe/Prague', null, null, RoundCategory::Duo));
        $this->byRound();
        $this->listed('Robin Reed', player: self::REGULAR);
        $this->choose(self::REGULAR, [self::PAIRS, self::SECOND]);
        $teamId = Uuid::uuid7()->toString();

        $this->sheet(
            SheetChange::player(self::LISTED, self::REGULAR, null),
            SheetChange::newTeam($teamId, self::PAIRS, 'Pair'),
            SheetChange::place(self::LISTED, self::PAIRS, SheetChange::IN, SheetChange::teamPlace($teamId)),
        );

        self::assertSame([self::PAIRS => 'reserved'], $this->roundsOfRow(self::LISTED), 'Only what the organiser gave is left on the name');
        self::assertSame($teamId, $this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = ?', [self::LISTED]));
        self::assertFalse($this->places(self::LISTED)[self::PAIRS]->isOwnChoice);
    }

    public function testTheOrganiserReadsThePlacesByNameWhoeverPaid(): void
    {
        $this->byRound();
        $rows = [];

        foreach (['Čeněk' => null, 'Zora' => self::REGULAR, 'adam' => null] as $name => $playerId) {
            $rows[$name] = Uuid::uuid7()->toString();
            $this->database->insert('competition_participant', ['id' => $rows[$name], 'competition_id' => self::EVENT, 'name' => $name, 'source' => 'imported', 'player_id' => $playerId, 'connected_at' => $playerId !== null ? '2026-01-01 10:00:00' : null]);
            $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $rows[$name], 'round_id' => self::FIRST]);
        }

        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);

        self::assertSame(['adam', 'Čeněk', 'Zora'], array_map(static fn (RoundRegistrant $registrant): string => $registrant->name, self::getContainer()->get(GetRoundRegistrations::class)->ofRound(self::EVENT, self::FIRST)));
    }

    /**
     * @return string the venue whose door the event's first round has
     */
    private function venue(): string
    {
        $this->database->update('competition', ['organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'is_online' => 'true'], ['id' => self::EVENT]);
        $this->database->update('competition_round', ['starts_at' => $this->now()->modify('+170 minutes')->format('Y-m-d H:i:s')], ['id' => self::FIRST]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new EnableOnlineRound(self::EVENT, self::FIRST, self::ADMIN));
        $venueId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SetUpOnlineVenue($venueId, OrganizationFixture::ORGANIZATION_RIVERBEND));
        $this->messageBus->dispatch(new UpdateOnlineVenue(OrganizationFixture::ORGANIZATION_RIVERBEND, OnlineVenueScene::SLUG, OnlineVenueScene::PASSCODE));
        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OrganizationFixture::ORGANIZATION_RIVERBEND, true));
        $this->messageBus->dispatch(new ChangeOnlineVenueDoor(OrganizationFixture::ORGANIZATION_RIVERBEND, OnlineVenueScene::anyoneWithThePasscode()));

        return $venueId;
    }

    private function atTheDoor(string $venueId, null|string $playerId = null, null|string $typedName = null, null|string $insteadOfName = null): VenueCheckInOutcome
    {
        $outcome = $this->messageBus->dispatch(new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $venueId,
            competitionId: self::EVENT,
            passcode: OnlineVenueScene::PASSCODE,
            playerId: $playerId,
            typedName: $typedName,
            insteadOfName: $insteadOfName,
            waitToken: OnlineToken::generate(),
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);

        return $outcome;
    }

    private function waitsForTheSecondAndWasPutInto(string $roundId): void
    {
        $this->byRound([new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::FAVORITES, [self::SECOND]);
        $this->choose(self::ADMIN, [self::SECOND]);
        self::assertSame('waitlisted', $this->eventStatusOf(self::ADMIN));
        $this->sheet(SheetChange::place($this->rowOf(self::ADMIN), $roundId, 'out', 'in'));
        self::assertSame('reserved', $this->eventStatusOf(self::ADMIN));
    }

    private function claim(bool $releases): void
    {
        $this->database->insert('competition_participant', ['id' => self::CLAIMED, 'competition_id' => self::EVENT, 'name' => 'Robin Reid', 'source' => 'imported']);
        $this->database->executeStatement("UPDATE competition SET participant_claims = 'approval' WHERE id = ?", [self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::REGULAR, self::CLAIMED, $releases));
    }

    private function sheetName(string $participantId): string
    {
        $name = $this->database->fetchOne('SELECT name FROM competition_participant WHERE id = ?', [$participantId]);
        self::assertIsString($name);

        return $name;
    }
}
