<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\CheckInParticipant;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * People choose their rounds (docs/features/competitions-management/registration.md "Per round"), through the real bus.
 * Czech Nationals 2024: one fixture round in 60 days, nobody listed; a second round and one that is over are added here.
 */
final class RoundRegistrationTest extends KernelTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string FIRST = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string SECOND = '018d0005-0000-0000-0000-0000000000a2';
    private const string OVER = '018d0005-0000-0000-0000-0000000000a3';

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->addRound(self::SECOND, 'Second round', '+61 days');
        $this->addRound(self::OVER, 'Round of yesterday', '-1 day');
    }

    public function testTheLastPlaceOfARoundIsGivenOnceAndTheNextPersonOnlyWaits(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);

        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST]);
        $this->choose(PlayerFixture::PLAYER_ADMIN, [self::FIRST, self::SECOND]);
        $this->choose(PlayerFixture::PLAYER_WITH_FAVORITES, [self::FIRST]);

        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));
        self::assertSame([self::FIRST => 'waitlisted #1', self::SECOND => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_ADMIN));
        self::assertSame([self::FIRST => 'waitlisted #2'], $this->roundsOf(PlayerFixture::PLAYER_WITH_FAVORITES));

        // Nobody waiting is an entrant of the round, and whoever only waits is not going
        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->entrantsOf(self::FIRST));
        self::assertSame('reserved', $this->eventStatusOf(PlayerFixture::PLAYER_ADMIN));
        self::assertSame('waitlisted', $this->eventStatusOf(PlayerFixture::PLAYER_WITH_FAVORITES));

        $emails = self::getMailerMessages();
        self::assertCount(3, $emails, 'One e-mail per registration, whatever number of rounds');
        self::assertInstanceOf(TemplatedEmail::class, $emails[1]);
        $html = (string) $emails[1]->getHtmlBody();
        self::assertStringContainsString('Second round', $html);
        self::assertStringContainsString('#1', $html);
        self::assertStringContainsString('Bank 123/0100', $html);
        self::assertInstanceOf(TemplatedEmail::class, $emails[2]);
        self::assertStringNotContainsString('Bank 123/0100', (string) $emails[2]->getHtmlBody(), 'Nothing to pay for a wait');
    }

    public function testChangingOneRoundKeepsTheOthersAndAFreedPlaceBelongsToWhoWaits(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST]);
        $this->choose(PlayerFixture::PLAYER_ADMIN, [self::FIRST]);

        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::SECOND], [self::FIRST]);
        self::assertSame([self::SECOND => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));
        self::assertSame([], $this->entrantsOf(self::FIRST), 'Never given to the next person by itself');

        // The place is free, but a third person does not overtake the one who waits
        $this->choose(PlayerFixture::PLAYER_WITH_FAVORITES, [self::FIRST]);
        self::assertSame([self::FIRST => 'waitlisted #2'], $this->roundsOf(PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertTrue($this->rounds()[self::FIRST]->hasPlaceToGive());

        $this->manage(PlayerFixture::PLAYER_ADMIN, RoundRegistrationAction::GivePlace, self::FIRST);
        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_ADMIN));
        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame('reserved', $this->eventStatusOf(PlayerFixture::PLAYER_ADMIN));

        // The same click again changes nothing and sends nothing
        $sent = count(self::getMailerMessages());
        $this->manage(PlayerFixture::PLAYER_ADMIN, RoundRegistrationAction::GivePlace, self::FIRST);
        self::assertCount($sent, self::getMailerMessages());
    }

    public function testAFullEventMakesSomebodyNewWaitInEveryRound(): void
    {
        $this->byRound(capacity: 1);
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST]);
        $this->choose(PlayerFixture::PLAYER_ADMIN, [self::FIRST, self::SECOND]);

        self::assertSame([self::FIRST => 'waitlisted #1', self::SECOND => 'waitlisted #1'], $this->roundsOf(PlayerFixture::PLAYER_ADMIN));

        // Somebody going already holds the event's spot - but not a place other people wait for
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::SECOND]);
        self::assertSame([self::FIRST => 'reserved', self::SECOND => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));
    }

    public function testPaymentAndCheckInAreOfOneRound(): void
    {
        $this->byRound();
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST, self::SECOND]);

        $this->manage(PlayerFixture::PLAYER_REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);
        $this->manage(PlayerFixture::PLAYER_REGULAR, RoundRegistrationAction::CheckIn, self::SECOND);
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));

        $places = self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $this->rowOf(PlayerFixture::PLAYER_REGULAR));
        self::assertNull($places[self::FIRST]->checkedInAt);
        self::assertNotNull($places[self::SECOND]->checkedInAt);

        // Paid as a whole: every place of theirs; the second time nothing is left to say
        $this->manage(PlayerFixture::PLAYER_REGULAR, RoundRegistrationAction::MarkPaid);
        $this->manage(PlayerFixture::PLAYER_REGULAR, RoundRegistrationAction::MarkPaid);
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'paid'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));
        self::assertCount(3, self::getMailerMessages());

        // The actions of the whole event have no meaning here
        $this->assertRefused(RoundRegistrationRefusal::ByRound, new CheckInParticipant(self::EVENT, $this->rowOf(PlayerFixture::PLAYER_REGULAR)));
        $this->assertRefused(RoundRegistrationRefusal::NoRound, new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));

        // A paid round goes only on an explicit yes
        $this->assertRefused(RoundRegistrationRefusal::Paid, new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_REGULAR, [], [self::FIRST]));
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_REGULAR, [], [self::FIRST], releasePaid: true));
        self::assertSame([self::SECOND => 'paid'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));
    }

    public function testARoundThatIsOverLeftOutOrOfAnotherEventIsRefusedBeforeAnythingChanges(): void
    {
        $this->byRound([new RoundPlaces(self::SECOND, null, true)]);

        foreach ([self::OVER, self::SECOND, CompetitionRoundFixture::ROUND_WJPC_FINAL] as $roundId) {
            $this->assertRefused(RoundRegistrationRefusal::RoundNotOffered, new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_REGULAR, [self::FIRST, $roundId]));
        }

        $this->assertRefused(RoundRegistrationRefusal::NoRound, new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_REGULAR, []));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ?', [self::EVENT]));
        self::assertQueuedEmailCount(0);
    }

    public function testAfterRegistrationClosedARoundCanStillBeGivenBackButNoneAdded(): void
    {
        $this->byRound();
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST, self::SECOND]);
        $this->byRound(closesAt: $this->now()->modify('-1 hour'));

        $this->choose(PlayerFixture::PLAYER_REGULAR, [], [self::FIRST]);
        self::assertSame([self::SECOND => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));

        try {
            $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST]);
            self::fail('Registration is closed');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(RegistrationNotOpen::class, $e->getPrevious());
        }
    }

    public function testGivingBackTheLastRoundCancelsAndRegisteringAgainStartsFresh(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST, self::SECOND]);
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, PlayerFixture::PLAYER_REGULAR));
        self::assertSame([], $this->entrantsOf(self::FIRST), 'Cancelled: no place in any round');

        $this->choose(PlayerFixture::PLAYER_ADMIN, [self::FIRST]);
        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_ADMIN));

        // Coming back brings no old place back: the first round is full now, the second was not asked for
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST]);
        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->entrantsOf(self::FIRST));

        $this->choose(PlayerFixture::PLAYER_ADMIN, [], [self::FIRST]);
        self::assertNotNull($this->database->fetchOne('SELECT deleted_at FROM competition_participant WHERE id = ?', [$this->rowOf(PlayerFixture::PLAYER_ADMIN)]));
    }

    public function testTheOrganiserPuttingAWaitingPersonIntoTheRoundEndsTheWait(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST]);
        $this->choose(PlayerFixture::PLAYER_ADMIN, [self::FIRST]);

        $this->messageBus->dispatch(new ApplyParticipantSheetChanges(self::EVENT, PlayerFixture::PLAYER_ADMIN, Uuid::uuid7()->toString(), [
            new SheetChangeGroup('g1', [SheetChange::place($this->rowOf(PlayerFixture::PLAYER_ADMIN), self::FIRST, 'out', 'in')]),
        ]));

        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_ADMIN));
        self::assertSame('reserved', $this->eventStatusOf(PlayerFixture::PLAYER_ADMIN));
    }

    public function testSwitchingTheChoiceOffEndsTheWaitsAndKeepsThePlaces(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::FIRST]);
        $this->choose(PlayerFixture::PLAYER_ADMIN, [self::FIRST, self::SECOND]);

        $this->byRound(on: false);

        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_REGULAR));
        self::assertSame([self::SECOND => 'reserved'], $this->roundsOf(PlayerFixture::PLAYER_ADMIN));
    }

    public function testARequiredDivisionIsAskedOnlyWhereARoundUsesOne(): void
    {
        $this->byRound(question: RegistrationDivisionQuestion::Required);
        $this->choose(PlayerFixture::PLAYER_REGULAR, [self::SECOND]);

        $division = Uuid::uuid7()->toString();
        $this->database->insert('competition_division', ['id' => $division, 'competition_id' => self::EVENT, 'name' => 'Juniors', 'position' => 1, 'created_at' => $this->now()->format('Y-m-d H:i:s')]);
        $this->database->insert('competition_round_division', ['id' => Uuid::uuid7()->toString(), 'round_id' => self::FIRST, 'division_id' => $division]);

        $this->assertRefused(RoundRegistrationRefusal::DivisionMissing, new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_REGULAR, [self::FIRST]));
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_REGULAR, [self::FIRST], divisionId: $division));

        $places = self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $this->rowOf(PlayerFixture::PLAYER_REGULAR));
        self::assertSame('Juniors', $places[self::FIRST]->division);
        self::assertNull($places[self::SECOND]->division);
    }

    /**
     * @param list<RoundPlaces> $places
     */
    private function byRound(
        array $places = [],
        null|int $capacity = null,
        null|DateTimeImmutable $closesAt = null,
        RegistrationDivisionQuestion $question = RegistrationDivisionQuestion::Off,
        bool $on = true,
    ): void {
        $this->messageBus->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: $capacity,
            registrationOpensAt: null,
            registrationClosesAt: $closesAt,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: 'Bank 123/0100',
            roundChoice: new RoundChoiceSettings($on, $question, $places),
        ));
    }

    /**
     * @param list<string> $add
     * @param list<string> $cancel
     */
    private function choose(string $playerId, array $add, array $cancel = []): void
    {
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, $playerId, $add, $cancel));
    }

    private function manage(string $playerId, RoundRegistrationAction $action, null|string $roundId = null): void
    {
        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, $this->rowOf($playerId), $action, $roundId));
    }

    private function assertRefused(RoundRegistrationRefusal $refusal, object $message): void
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (\Throwable $refused) {
            self::assertInstanceOf(RoundRegistrationRefused::class, $refused);
            self::assertSame($refusal, $refused->refusal);

            return;
        }

        self::fail('Must be refused: ' . $refusal->value);
    }

    private function rowOf(string $playerId): string
    {
        $id = $this->database->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ?', [self::EVENT, $playerId]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return array<string, string> round id => "reserved" | "paid" | "waitlisted #1"
     */
    private function roundsOf(string $playerId): array
    {
        $rounds = [];

        foreach (self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $this->rowOf($playerId)) as $roundId => $registrant) {
            $rounds[$roundId] = $registrant->status->value . ($registrant->waitlistPosition !== null ? ' #' . $registrant->waitlistPosition : '');
        }

        return $rounds;
    }

    /**
     * @return array<mixed> the players with an entry in the round, as every other read of the site finds them
     */
    private function entrantsOf(string $roundId): array
    {
        return $this->database->fetchFirstColumn(
            'SELECT cp.player_id FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.round_id = ? AND cp.deleted_at IS NULL ORDER BY cp.player_id',
            [$roundId],
        );
    }

    private function eventStatusOf(string $playerId): mixed
    {
        return $this->database->fetchOne('SELECT registration_status FROM competition_participant WHERE id = ?', [$this->rowOf($playerId)]);
    }

    /**
     * @return array<string, \SpeedPuzzling\Web\Results\RegistrationRound>
     */
    private function rounds(): array
    {
        return self::getContainer()->get(GetRegistrationRounds::class)->ofCompetition(self::EVENT);
    }

    private function addRound(string $id, string $name, string $when): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new CompetitionRound(
            id: Uuid::fromString($id),
            competition: self::getContainer()->get(CompetitionRepository::class)->get(self::EVENT),
            name: $name,
            minutesLimit: 60,
            startsAt: $this->now()->modify($when),
            badgeBackgroundColor: null,
            badgeTextColor: null,
        ));
        $entityManager->flush();
    }

    private function now(): DateTimeImmutable
    {
        return self::getContainer()->get(ClockInterface::class)->now();
    }
}
