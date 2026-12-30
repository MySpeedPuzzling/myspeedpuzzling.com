<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetRegistration;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\RoundPayment;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * People choose their rounds (docs/features/competitions-management/registration.md "Per round"), through the real bus.
 * Czech Nationals 2024: one fixture round in 60 days, nobody listed; a second round and one that is over are added here.
 */
abstract class RoundRegistrationTestCase extends KernelTestCase
{
    protected const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    protected const string FIRST = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    protected const string SECOND = '018d0005-0000-0000-0000-0000000000a2';
    protected const string OVER = '018d0005-0000-0000-0000-0000000000a3';
    protected const string LISTED = '018d0005-0000-0000-0000-0000000000b1';
    protected const string REGULAR = PlayerFixture::PLAYER_REGULAR;
    protected const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    protected const string FAVORITES = PlayerFixture::PLAYER_WITH_FAVORITES;

    protected MessageBusInterface $messageBus;
    protected Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->addRound(self::SECOND, 'Second round', '+61 days');
        $this->addRound(self::OVER, 'Round of yesterday', '-1 day');
    }

    /**
     * @param list<RoundPlaces> $places
     */
    protected function byRound(
        array $places = [],
        null|int $capacity = null,
        null|DateTimeImmutable $closesAt = null,
        RegistrationDivisionQuestion $question = RegistrationDivisionQuestion::Off,
        bool $on = true,
        bool $withoutAccount = false,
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
            withoutAccount: $withoutAccount,
        ));
    }

    /**
     * @param list<string> $add
     * @param list<string> $cancel
     */
    protected function choose(string $playerId, array $add, array $cancel = []): void
    {
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, $playerId, $add, $cancel));
    }

    protected function manage(string $playerId, RoundRegistrationAction $action, null|string $roundId = null): void
    {
        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, $this->rowOf($playerId), $action, $roundId));
    }

    protected function assertRefused(RoundRegistrationRefusal $refusal, object $message): void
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

    protected function rowOf(string $playerId): string
    {
        $id = $this->database->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ? ORDER BY deleted_at NULLS FIRST', [self::EVENT, $playerId]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return array<string, string> round id => "reserved" | "paid" | "waitlisted #1"
     */
    protected function roundsOf(string $playerId): array
    {
        return $this->roundsOfRow($this->rowOf($playerId));
    }

    /**
     * @return array<string, string> as roundsOf()
     */
    protected function roundsOfRow(string $participantId): array
    {
        return array_map(
            static fn (RoundRegistrant $registrant): string => $registrant->status->value . ($registrant->waitlistPosition !== null ? ' #' . $registrant->waitlistPosition : ''),
            $this->places($participantId),
        );
    }

    /**
     * @return array<string, RoundRegistrant> round id => their place or wait
     */
    protected function places(string $participantId): array
    {
        return self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $participantId)->rounds;
    }

    /**
     * The e-mails of a day to an address nobody proved are counted anew - the counter outlives a test
     */
    protected function forgetMailsTo(string $email): void
    {
        self::getContainer()->get('limiter.guest_registration_email')->create($email)->reset();
    }

    protected function lastMail(): TemplatedEmail
    {
        $emails = self::getMailerMessages();
        $email = end($emails);
        self::assertInstanceOf(TemplatedEmail::class, $email);

        return $email;
    }

    /**
     * @return array<mixed> the players with an entry in the round, as every other read of the site finds them
     */
    protected function entrantsOf(string $roundId): array
    {
        return $this->database->fetchFirstColumn(
            'SELECT cp.player_id FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.round_id = ? AND cp.deleted_at IS NULL ORDER BY cp.player_id',
            [$roundId],
        );
    }

    protected function eventStatusOf(string $playerId): mixed
    {
        return $this->database->fetchOne('SELECT registration_status FROM competition_participant WHERE id = ?', [$this->rowOf($playerId)]);
    }

    /**
     * @return array<string, \SpeedPuzzling\Web\Results\RegistrationRound>
     */
    protected function rounds(): array
    {
        return self::getContainer()->get(GetRegistrationRounds::class)->ofCompetition(self::EVENT);
    }

    protected function addRound(string $id, string $name, string $when): void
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

    protected function startsAt(string $roundId, string $when): void
    {
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ? WHERE id = ?', [$this->now()->modify($when)->format('Y-m-d H:i:s'), $roundId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    protected function now(): DateTimeImmutable
    {
        return self::getContainer()->get(ClockInterface::class)->now();
    }

    protected function listed(string $name, string $roundId = '', string $anotherRoundId = '', null|string $player = null): void
    {
        $this->database->insert('competition_participant', ['id' => self::LISTED, 'competition_id' => self::EVENT, 'name' => $name, 'source' => 'imported', 'player_id' => $player, 'connected_at' => $player !== null ? $this->now()->format('Y-m-d H:i:s') : null]);

        foreach (array_filter([$roundId, $anotherRoundId]) as $id) {
            $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => self::LISTED, 'round_id' => $id]);
        }
    }

    protected function sheetRow(string $participantId): ParticipantsSheetRegistration
    {
        $row = self::getContainer()->get(GetParticipantsSheetState::class)->person(self::EVENT, $participantId, null);
        self::assertNotNull($row->registration);

        return $row->registration;
    }

    /**
     * @return int payments noted for the row, whatever round each was made for
     */
    protected function paymentsOf(string $participantId): int
    {
        $payments = $this->database->fetchOne('SELECT COUNT(*) FROM competition_round_registration WHERE participant_id = ? AND paid_at IS NOT NULL', [$participantId]);
        self::assertIsInt($payments);

        return $payments;
    }

    /**
     * @return list<string> what the pages name before it is given up (RoundPayment::$id)
     */
    protected function paymentIdsOf(string $playerId): array
    {
        return array_map(static fn (RoundPayment $payment): string => $payment->id, self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $this->rowOf($playerId))->payments());
    }

    protected function sheet(SheetChange ...$changes): mixed
    {
        self::assertNotEmpty($changes);

        return $this->messageBus->dispatch(new ApplyParticipantSheetChanges(self::EVENT, self::ADMIN, Uuid::uuid7()->toString(), [
            new SheetChangeGroup('g1', array_values($changes)),
        ]))->last(HandledStamp::class)?->getResult();
    }

    /**
     * The player says yes to a partner who named them as the row
     */
    protected function acceptInvitation(string $participantId, string $playerId): void
    {
        $invite = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO competition_join_invite (id, participant_round_id, invited_player_id, created_at) SELECT ?, id, ?, ? FROM competition_participant_round WHERE participant_id = ? LIMIT 1', [$invite, $playerId, $this->now()->format('Y-m-d H:i:s'), $participantId]);
        $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(self::EVENT, $invite, $playerId, accept: true));
    }
}
