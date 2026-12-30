<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundHasRegistrations;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationsChangedMeanwhile;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\CheckInParticipant;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Message\UnmarkParticipantPaid;
use SpeedPuzzling\Web\Query\GetParticipantClaimPage;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Query\GetRoundRemovalRegistrations;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\ClaimLinkOutcome;
use SpeedPuzzling\Web\Value\NewRoundEntry;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultField;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Registration by rounds where it meets the rest of an event: pairs and teams, the organiser's list, claims, payments from
 * before the choice was switched on, entries made another way, rounds deleted.
 */
final class RoundRegistrationAroundTest extends RoundRegistrationTestCase
{
    public function testSomebodyWhoWasInATeamRegistersAgainAndTheirOldPlaceStaysGone(): void
    {
        $this->byRound([new RoundPlaces(self::SECOND, 2, false)]);
        $this->choose(self::REGULAR, [self::SECOND]);
        $this->choose(self::ADMIN, [self::SECOND]);
        $this->pair(self::SECOND, self::REGULAR, self::ADMIN);
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR));
        $this->choose(self::FAVORITES, [self::SECOND]);

        // Another round only: the place of the pair does not come back above the limit
        $this->choose(self::REGULAR, [self::FIRST]);
        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(self::REGULAR));
        self::assertSame([self::ADMIN, self::FAVORITES], $this->entrantsOf(self::SECOND));

        // The very round again
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::FAVORITES));
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR));
        $this->choose(self::REGULAR, [self::SECOND]);
        self::assertSame([self::SECOND => 'reserved'], $this->roundsOf(self::REGULAR));
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant_round WHERE round_id = ? AND team_id IS NOT NULL', [self::SECOND]), 'The partner keeps the pair the organiser made');
    }

    /**
     * Cancelling after the first round began: it stays theirs and so does the registration, what is ahead is given back - also
     * a place in a pair, whose other half stays in it
     */
    public function testARoundThatBeganIsNotGivenBackWithTheRegistration(): void
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->choose(self::ADMIN, [self::SECOND]);
        $this->pair(self::SECOND, self::REGULAR, self::ADMIN);
        $this->startsAt(self::FIRST, '-1 hour');

        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR));

        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(self::REGULAR));
        self::assertSame([self::REGULAR], $this->entrantsOf(self::FIRST));
        self::assertSame([self::ADMIN], $this->entrantsOf(self::SECOND));
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant_round WHERE round_id = ? AND team_id IS NOT NULL', [self::SECOND]), 'The other one keeps the pair');

        // Nothing is ahead any more: nothing changes, as often as they ask
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR));
        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(self::REGULAR));
    }

    public function testWhatIsPaidIsGivenBackOnlyWithAYesAndOnlyForTheRoundsAhead(): void
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::SECOND);
        $this->startsAt(self::FIRST, '-1 hour');

        $this->assertRefused(RoundRegistrationRefusal::Paid, new LeaveCompetition(self::EVENT, self::REGULAR));
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));

        $payment = $this->places($this->rowOf(self::REGULAR))[self::SECOND]->payment;
        self::assertNotNull($payment);
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR, releasedPayments: [$payment->id]));
        self::assertSame([self::FIRST => 'paid'], $this->roundsOf(self::REGULAR));
    }

    public function testAnEntryWithAnOnlineRecordIsUsedAgain(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->choose(self::REGULAR, [self::FIRST]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entry = $entityManager->getRepository(CompetitionParticipantRound::class)->findOneBy(['round' => self::FIRST]);
        self::assertNotNull($entry);
        $entityManager->persist(new OnlineEntry(Uuid::uuid7(), $entry, $this->now()));
        $entityManager->flush();
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR));

        $this->choose(self::REGULAR, [self::FIRST]);

        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(self::REGULAR));
        self::assertSame([self::REGULAR], $this->entrantsOf(self::FIRST));
    }

    public function testPaymentsAndCheckInsAreCarriedOverBothWaysWithoutAnEmail(): void
    {
        $this->byRound(on: false);
        $this->listed('Robin Reed', self::FIRST, self::SECOND);
        $this->messageBus->dispatch(new MarkParticipantPaid(self::EVENT, self::LISTED));
        $this->messageBus->dispatch(new CheckInParticipant(self::EVENT, self::LISTED));
        // Registered and paid before anybody chose a round
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::REGULAR));
        $this->messageBus->dispatch(new MarkParticipantPaid(self::EVENT, $this->rowOf(self::REGULAR)));
        $paidAt = $this->sheetRow(self::LISTED)->paidAt;
        $sent = count(self::getMailerMessages());

        $this->byRound();
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'paid'], $this->roundsOfRow(self::LISTED));
        self::assertNotNull($this->places(self::LISTED)[self::FIRST]->checkedInAt);
        self::assertSame('paid', $this->sheetRow(self::LISTED)->status->value);
        self::assertSame('paid', $this->sheetRow($this->rowOf(self::REGULAR))->status->value, 'No round yet: what they paid for the event is still said');
        self::assertCount($sent, self::getMailerMessages());

        // Their first choice takes the payment along, and nobody asks them for the money again
        $this->choose(self::REGULAR, [self::FIRST]);
        self::assertSame([self::FIRST => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertStringNotContainsString('Bank 123/0100', (string) $this->lastMail()->getHtmlBody());
        $this->choose(self::REGULAR, [self::SECOND]);
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'reserved'], $this->roundsOf(self::REGULAR));

        // Back: paid for every place = paid - the settings page says for how many it is not
        self::assertSame(1, self::getContainer()->get(GetRoundRegistrations::class)->countPartlyPaid(self::EVENT));
        $sent = count(self::getMailerMessages());
        $this->byRound(on: false);
        self::assertSame('paid', $this->sheetRow(self::LISTED)->status->value);
        self::assertEquals($paidAt, $this->sheetRow(self::LISTED)->paidAt);
        self::assertNotNull($this->sheetRow(self::LISTED)->checkedInAt);
        self::assertSame('reserved', $this->sheetRow($this->rowOf(self::REGULAR))->status->value);

        // On again: as it was - and a payment taken back meanwhile stays taken back
        $this->messageBus->dispatch(new UnmarkParticipantPaid(self::EVENT, self::LISTED));
        $this->byRound();
        self::assertSame([self::FIRST => 'reserved', self::SECOND => 'reserved'], $this->roundsOfRow(self::LISTED));
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'reserved'], $this->roundsOf(self::REGULAR));
        self::assertCount($sent, self::getMailerMessages());
    }

    /**
     * One rule behind the claim link, its page, the approval in the sheet and the pick from the list (ParticipantClaimsTest)
     */
    public function testARegistrationPaidForOneRoundIsNeverLetGoOfWithoutAYes(): void
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);
        $this->listed('Robin Reed');
        $token = str_repeat('a1', 11);
        $this->database->executeStatement('UPDATE competition_participant SET claim_token = ? WHERE id = ?', [$token, self::LISTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertTrue(self::getContainer()->get(GetParticipantClaimPage::class)->byToken($token, self::REGULAR)?->viewerOtherPaid);
        self::assertSame(ClaimLinkOutcome::ReleaseNotConfirmed, $this->messageBus->dispatch(new ClaimParticipantByToken(self::EVENT, $token, self::REGULAR, switch: true))->last(HandledStamp::class)?->getResult());

        $this->database->executeStatement("UPDATE competition SET participant_claims = 'approval' WHERE id = ?", [self::EVENT]);
        $this->manage(self::REGULAR, RoundRegistrationAction::UnmarkPaid, self::FIRST);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::REGULAR, self::LISTED));
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);
        $applied = $this->messageBus->dispatch(new ApplyParticipantSheetChanges(self::EVENT, self::ADMIN, Uuid::uuid7()->toString(), [
            new SheetChangeGroup('g1', [SheetChange::player(self::LISTED, null, self::REGULAR)]),
        ]))->last(HandledStamp::class)?->getResult();
        self::assertStringContainsString('claimant_registration_paid', (string) json_encode($applied));
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'reserved'], $this->roundsOf(self::REGULAR));
    }

    public function testNobodyNewOvertakesThePeopleWaitingForAPlaceAtTheEvent(): void
    {
        $this->byRound(capacity: 1);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->choose(self::ADMIN, [self::FIRST]);
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR));

        $this->choose(self::FAVORITES, [self::SECOND]);
        self::assertSame([self::SECOND => 'waitlisted #1'], $this->roundsOf(self::FAVORITES));

        // Whoever waits is not counted against themselves
        $this->byRound(capacity: 2);
        $this->choose(self::ADMIN, [self::SECOND]);
        self::assertSame([self::FIRST => 'waitlisted #1', self::SECOND => 'reserved'], $this->roundsOf(self::ADMIN));
    }

    public function testTheDivisionTheyAskedForComesWithThePlaceGivenInTheSheet(): void
    {
        $division = Uuid::uuid7()->toString();
        $this->database->insert('competition_division', ['id' => $division, 'competition_id' => self::EVENT, 'name' => 'Juniors', 'position' => 1, 'created_at' => $this->now()->format('Y-m-d H:i:s')]);
        $this->database->insert('competition_round_division', ['id' => Uuid::uuid7()->toString(), 'round_id' => self::FIRST, 'division_id' => $division]);
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)], question: RegistrationDivisionQuestion::Required);

        foreach ([self::REGULAR, self::ADMIN] as $playerId) {
            $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, $playerId, [self::FIRST], divisionId: $division));
        }

        $this->messageBus->dispatch(new ApplyParticipantSheetChanges(self::EVENT, self::ADMIN, Uuid::uuid7()->toString(), [
            new SheetChangeGroup('g1', [SheetChange::place($this->rowOf(self::ADMIN), self::FIRST, 'out', 'in')]),
        ]));

        self::assertSame('Juniors', $this->database->fetchOne('SELECT d.name FROM competition_participant_round cpr INNER JOIN competition_division d ON d.id = cpr.division_id WHERE cpr.participant_id = ?', [$this->rowOf(self::ADMIN)]));
    }

    public function testDeletingARoundLeavesNobodyWaitingForNothingAndKeepsWhatTheyPaid(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);
        $this->choose(self::ADMIN, [self::FIRST]);
        $this->choose(self::FAVORITES, [self::FIRST, self::SECOND]);
        // On the organiser's list without a round: they stay on it, whatever they waited for
        $this->database->insert('competition_participant', ['id' => '018d0005-0000-0000-0000-0000000000e1', 'competition_id' => self::EVENT, 'name' => 'Robin Listed', 'source' => 'imported', 'player_id' => PlayerFixture::PLAYER_WITH_STRIPE, 'connected_at' => '2026-01-01 10:00:00']);
        $this->choose(PlayerFixture::PLAYER_WITH_STRIPE, [self::FIRST]);

        // Where nobody is shown who paid - the event wizard, the internal API - it is refused
        try {
            $this->messageBus->dispatch(new DeleteCompetitionRound(self::FIRST, self::EVENT, refuseWhenItHasResults: true));
            self::fail('People registered for the round');
        } catch (CompetitionRoundHasRegistrations $refused) {
            self::assertSame(4, $refused->registrationsCount);
        }

        // Paid after the organiser was told: refused under the lock, nothing is gone
        $before = self::getContainer()->get(GetRoundRemovalRegistrations::class)->of(self::EVENT, self::FIRST);
        self::assertNotNull($before);

        // What the organiser is told first
        $this->manage(self::FAVORITES, RoundRegistrationAction::GivePlaceAndMarkPaid, self::FIRST);
        $told = self::getContainer()->get(GetRoundRemovalRegistrations::class)->of(self::EVENT, self::FIRST);
        self::assertNotNull($told);
        self::assertSame([2, 2, 1], [$told->places, $told->waiting, $told->waitingOnlyHere]);
        self::assertEqualsCanonicalizing([$this->rowOf(self::REGULAR), $this->rowOf(self::FAVORITES)], array_keys($told->paid));

        try {
            $this->messageBus->dispatch(new DeleteCompetitionRound(self::FIRST, self::EVENT, confirmedRegistrationsHash: $before->hash()));
            self::fail('Somebody paid meanwhile');
        } catch (RoundRegistrationsChangedMeanwhile) {
            self::assertSame([self::FIRST => 'paid', self::SECOND => 'reserved'], $this->roundsOf(self::FAVORITES));
        }

        $this->messageBus->dispatch(new DeleteCompetitionRound(self::FIRST, self::EVENT, confirmedRegistrationsHash: $told->hash()));

        self::assertSame('paid', $this->sheetRow($this->rowOf(self::REGULAR))->status->value);
        self::assertNotNull($this->database->fetchOne('SELECT deleted_at FROM competition_participant WHERE id = ?', [$this->rowOf(self::ADMIN)]), 'They waited for this round only');
        self::assertNull($this->database->fetchOne("SELECT deleted_at FROM competition_participant WHERE id = '018d0005-0000-0000-0000-0000000000e1'"));
        self::assertSame(1, $this->paymentsOf($this->rowOf(self::REGULAR)));
        self::assertSame([self::SECOND => 'paid'], $this->roundsOf(self::FAVORITES), 'The payment of the round that is gone pays for their other one');
    }

    /**
     * Only the organiser put people there: the wizard and the internal API delete it as before
     */
    public function testARoundNobodyChoseIsDeletedAsBefore(): void
    {
        $this->byRound(on: false);
        $this->listed('Robin Reed', self::FIRST);
        $this->byRound();

        self::assertNull(self::getContainer()->get(GetRoundRemovalRegistrations::class)->of(self::EVENT, self::FIRST));
        $this->messageBus->dispatch(new DeleteCompetitionRound(self::FIRST, self::EVENT, refuseWhenItHasResults: true));
        self::assertSame([], $this->roundsOfRow(self::LISTED));
    }

    /**
     * Every other maker of an entry is held to the same by RoundEntryMakersTest
     */
    public function testAWaitRestsUnderAPlaceMadeByARecordedResult(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->choose(self::ADMIN, [self::FIRST, self::SECOND]);

        $this->messageBus->dispatch(new RecordRoundResults(self::EVENT, self::FIRST, self::ADMIN, [
            RoundResultChange::forEntry(Uuid::uuid7()->toString(), new NewRoundEntry(Uuid::uuid7()->toString(), NewRoundEntry::KIND_PERSON, null, participantId: $this->rowOf(self::ADMIN)), RoundResultField::TableNumber, null, 7),
        ]));

        self::assertSame([self::FIRST => 'reserved', self::SECOND => 'reserved'], $this->roundsOf(self::ADMIN));
        self::assertSame(0, $this->rounds()[self::FIRST]->waiting);
    }

    public function testSomebodyOnTheOrganisersListNeverFallsBackToTheWaitlist(): void
    {
        $this->byRound([new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::REGULAR, [self::SECOND]);
        $this->listed('Robin Reed', player: self::ADMIN);

        $this->choose(self::ADMIN, [self::FIRST, self::SECOND]);
        $this->choose(self::ADMIN, [], [self::FIRST]);

        self::assertSame([self::SECOND => 'waitlisted #1'], $this->roundsOf(self::ADMIN));
        self::assertNotSame('waitlisted', $this->eventStatusOf(self::ADMIN));
    }

    public function testNotOnTheListRegistersThePlayerThemselvesNotTheNameTheyWereConnectedTo(): void
    {
        $this->byRound();
        $this->listed('Robin Reed', self::SECOND, player: self::ADMIN);

        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::ADMIN, [self::FIRST], notOnTheList: true));

        self::assertNull($this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = ?', [self::LISTED]));
        self::assertSame([self::SECOND => 'reserved'], $this->roundsOfRow(self::LISTED));
        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(self::ADMIN));

        // Their own registration is changed as ever, whatever the old page says
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::ADMIN, [self::SECOND], notOnTheList: true));
        self::assertSame([self::FIRST => 'reserved', self::SECOND => 'reserved'], $this->roundsOf(self::ADMIN));
    }

    public function testSwitchingRegistrationOffTellsNobodyASpotOpenedUpInARound(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->choose(self::ADMIN, [self::FIRST]);
        $sent = count(self::getMailerMessages());

        $this->messageBus->dispatch(new ChangeCompetitionRegistrationSettings(self::EVENT, false, null, null, null, 'Europe/Prague', null, null));

        self::assertCount($sent, self::getMailerMessages());
        self::assertSame('reserved', $this->eventStatusOf(self::ADMIN));
    }

    /**
     * The person's own read counts their place in the queue as the organiser's list does
     */
    public function testThePlaceInTheQueueIsTheSameForThePersonAndTheOrganiser(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);

        foreach ([self::REGULAR, self::ADMIN, self::FAVORITES] as $playerId) {
            $this->choose($playerId, [self::FIRST, self::SECOND]);
        }

        foreach (self::getContainer()->get(GetRoundRegistrations::class)->ofRound(self::EVENT, self::FIRST) as $registrant) {
            self::assertEquals($registrant, $this->places($registrant->participantId)[self::FIRST]);
        }
    }

    /**
     * Somebody on the organiser's list, in these rounds
     */
    private function pair(string $roundId, string ...$playerIds): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $team = null;

        foreach ($entityManager->getRepository(CompetitionParticipantRound::class)->findBy(['round' => $roundId]) as $entry) {
            $team ??= new CompetitionTeam(Uuid::uuid7(), $entry->round, 'The Corner Pieces');
            $entityManager->persist($team);

            if (in_array($entry->participant->player?->id->toString(), $playerIds, true)) {
                $entry->assignToTeam($team);
            }
        }

        $entityManager->flush();
    }
}
