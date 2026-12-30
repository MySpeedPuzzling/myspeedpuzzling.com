<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ClaimParticipant;
use SpeedPuzzling\Web\Message\DeclineBeingNamed;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Query\GetNamedTeammates;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * "Kim named you as a teammate" and "This is not me" (docs/features/competitions-management/registration.md "Named as a teammate"),
 * through the real bus and what it queued. ADMIN names REGULAR (John Doe).
 */
final class NamedAsTeammateTest extends RoundRegistrationTestCase
{
    private const string NAME = PlayerFixture::PLAYER_REGULAR_NAME;

    private string $pair = '';

    public function testOneLineForWhoeverIsPickedHoweverOftenTheAnswerChanges(): void
    {
        $this->asksForThePair();
        $this->registers(self::ADMIN, $this->john());
        $this->callThem('Kim Novak');

        $line = $this->lineOf(self::REGULAR);
        self::assertSame('Kim Novak', $line->participantLinkParticipantName);
        self::assertSame('Second round', $line->roundName);
        self::assertNull($line->targetPlayerId);

        // Saved again with a name for the pair, then another round of theirs
        $this->changes($this->john('Edge Pieces'), $this->john());
        $this->choose(self::ADMIN, [self::FIRST]);
        $this->work();
        self::assertSame($line->id, $this->lineOf(self::REGULAR)->id);

        // Whoever was only typed is nobody's account
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM notification WHERE type = \'NamedAsTeammate\''));
    }

    public function testOnlyOnceTheAskerHasAPlace(): void
    {
        $this->asksForThePair([new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::FAVORITES, [self::SECOND]);
        $this->registers(self::ADMIN, $this->john());
        self::assertSame([], $this->linesOf(self::REGULAR), 'Who waits is said nowhere');
        self::assertSame([], $this->namedBy(self::REGULAR));

        $this->manage(self::ADMIN, RoundRegistrationAction::GivePlace, self::SECOND);
        $this->work();
        $this->lineOf(self::REGULAR);
    }

    public function testAtAnEventWithoutAChoiceOfRoundsThePlaceIsTheEvents(): void
    {
        $this->asksForThePair(byRound: false);
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::ADMIN, answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers([$this->pair => $this->john()]))));
        $this->work();

        $this->lineOf(self::REGULAR);
    }

    public function testNothingAcrossABlockOrOutsideAPublicRoundAhead(): void
    {
        $this->asksForThePair();
        $this->registers(self::ADMIN, $this->john(), work: false);

        foreach ([[self::ADMIN, self::REGULAR], [self::REGULAR, self::ADMIN]] as [$blocker, $blocked]) {
            $this->block($blocker, $blocked);
            $this->placesChanged();
            self::assertSame(0, $this->lines(), 'Not across a block');
            self::assertSame([], $this->namedBy(self::REGULAR));
            $this->database->executeStatement('DELETE FROM user_block');
        }

        foreach ([['is_draft = true', 'is_draft = false'], ['rejected_at = ' . TestClock::SQL_NOW, 'rejected_at = NULL']] as [$hidden, $public]) {
            $this->database->executeStatement("UPDATE competition SET $hidden WHERE id = ?", [self::EVENT]);
            $this->placesChanged();
            self::assertSame(0, $this->lines(), $hidden);
            $this->database->executeStatement("UPDATE competition SET $public WHERE id = ?", [self::EVENT]);
        }

        // Somebody who is in the pair already reads it there
        $team = Uuid::uuid7()->toString();
        $this->choose(self::REGULAR, [self::SECOND]);
        $this->database->insert('competition_team', ['id' => $team, 'round_id' => self::SECOND, 'name' => null]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE round_id = ?', [$team, self::SECOND]);
        $this->placesChanged();
        self::assertSame(0, $this->lines());
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = NULL');

        // The pair of whoever named them is complete with somebody else, who changes its name: that writes the old answer again
        $this->choose(self::FAVORITES, [self::SECOND]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE participant_id IN (?, ?) AND round_id = ?', [$team, $this->rowOf(self::ADMIN), $this->rowOf(self::FAVORITES), self::SECOND]);
        $this->placesChanged();
        self::assertSame(0, $this->lines(), 'Complete without them');
        self::assertSame([], $this->namedBy(self::REGULAR));

        // A team with room left may still want them
        $this->database->executeStatement("UPDATE competition_round SET category = 'team', team_size = 3 WHERE id = ?", [self::SECOND]);
        self::assertSame([self::ADMIN], $this->namedBy(self::REGULAR));
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo', team_size = NULL WHERE id = ?", [self::SECOND]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = NULL');

        $this->startsAt(self::SECOND, '-1 hour');
        $this->placesChanged();
        self::assertSame(0, $this->lines(), 'The round has begun');

        $this->startsAt(self::SECOND, '+61 days');
        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $this->pair));
        $this->placesChanged();
        self::assertSame(0, $this->lines(), 'Not asked any more');
    }

    public function testABlockOrAHiddenEventTakesTheLineOffTheListAndOutOfTheCount(): void
    {
        $this->asksForThePair();
        $this->registers(self::ADMIN, $this->john());
        $this->database->executeStatement("UPDATE notification SET read_at = notified_at WHERE player_id = ? AND type <> 'NamedAsTeammate'", [self::REGULAR]);
        self::assertSame(1, $this->bell());

        foreach ([[self::ADMIN, self::REGULAR], [self::REGULAR, self::ADMIN]] as [$blocker, $blocked]) {
            $this->block($blocker, $blocked);
            self::assertSame([], $this->linesOf(self::REGULAR));
            self::assertSame(0, $this->bell());
            $this->database->executeStatement('DELETE FROM user_block');
        }

        // The page it opens is not found while the event is not public
        foreach ([['is_draft = true', 'is_draft = false'], ['rejected_at = ' . TestClock::SQL_NOW, 'rejected_at = NULL']] as [$hidden, $public]) {
            $this->database->executeStatement("UPDATE competition SET $hidden WHERE id = ?", [self::EVENT]);
            self::assertSame([], $this->linesOf(self::REGULAR), $hidden);
            self::assertSame(0, $this->bell(), $hidden);
            $this->database->executeStatement("UPDATE competition SET $public WHERE id = ?", [self::EVENT]);
            self::assertSame(1, $this->bell());
            $this->lineOf(self::REGULAR);
        }
    }

    public function testOtherQuestionsWithNamesTellNobody(): void
    {
        $this->asksForThePair();
        $this->pair = $this->ask(RegistrationQuestionKind::People, new RegistrationQuestionDraft('Who would you rather not sit with?', maxPeople: 2));
        $this->registers(self::ADMIN, $this->john());

        self::assertSame([], $this->linesOf(self::REGULAR));
    }

    public function testAnAnswerFromBeforeStaysSilentUntilItIsChanged(): void
    {
        $this->asksForThePair();
        $this->registers(self::ADMIN, $this->john(), work: false);
        $this->database->executeStatement("UPDATE competition_registration_answer SET answered_at = '2025-12-31 23:00:00'");
        $this->placesChanged();
        self::assertSame([], $this->linesOf(self::REGULAR));

        $this->changes($this->john('Edge Pieces'), $this->john());
        $this->lineOf(self::REGULAR);
    }

    public function testAnUnreadLineIsTakenBackWithTheNameAndAReadOneStays(): void
    {
        $this->asksForThePair();
        $this->registers(self::ADMIN, $this->john());
        $this->lineOf(self::REGULAR);

        $other = new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Sam'));
        $this->changes($other, $this->john());
        self::assertSame([], $this->linesOf(self::REGULAR), 'Another name');

        $this->changes($this->john(), $other);
        $this->lineOf(self::REGULAR);
        $this->changes(new RegistrationOwnAnswer(), $this->john());
        self::assertSame([], $this->linesOf(self::REGULAR), 'No answer at all');

        $this->changes($this->john(), new RegistrationOwnAnswer());
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::ADMIN));
        $this->work();
        self::assertSame([], $this->linesOf(self::REGULAR), 'They left the event');

        $this->registers(self::ADMIN, $this->john());
        $line = $this->lineOf(self::REGULAR);
        $this->database->executeStatement('UPDATE notification SET read_at = notified_at WHERE id = ?', [$line->id]);
        $this->forget();
        $this->changes($other, $this->john());
        $this->changes($this->john(), $other);
        self::assertSame($line->id, $this->lineOf(self::REGULAR)->id, 'Read once, never rung again');
    }

    public function testNotMeTakesTheAccountOffAndItNeverComesBack(): void
    {
        $this->asksForThePair();
        $people = $this->ask(RegistrationQuestionKind::People, new RegistrationQuestionDraft('Who with?', maxPeople: 2));
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::ADMIN, [self::SECOND], answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers([$this->pair => $this->john(), $people => $this->john()]))));
        $this->work();
        $asker = $this->rowOf(self::ADMIN);

        // Somebody who is not named changes nothing
        $this->messageBus->dispatch(new DeclineBeingNamed(self::EVENT, self::FAVORITES, $asker));
        self::assertSame([self::REGULAR, self::REGULAR], $this->accounts());
        self::assertSame(0, $this->declined());

        $this->messageBus->dispatch(new DeclineBeingNamed(self::EVENT, self::REGULAR, $asker));
        $this->messageBus->dispatch(new DeclineBeingNamed(self::EVENT, self::REGULAR, $asker));
        $this->work();
        self::assertSame([null, null], $this->accounts(), 'In every answer');
        self::assertSame([self::NAME, self::NAME], $this->database->fetchFirstColumn('SELECT name FROM competition_registration_named_puzzler'), 'The words stay');
        self::assertSame(1, $this->declined());
        self::assertSame([], $this->namedBy(self::REGULAR));
        self::assertSame([], $this->linesOf(self::REGULAR), 'It was not read yet');

        // Picked again: the same answer to whoever picks, and a plain name
        $sam = new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Sam'));
        $this->changes($sam, new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed(self::NAME)));
        $this->changes($this->john(), $sam);
        self::assertSame([null, null], $this->accounts());

        // ... also on another row of the same person, the organiser's
        $this->listed('Kim Novak');
        $this->messageBus->dispatch(new ClaimParticipant(self::EVENT, self::ADMIN, self::LISTED));
        self::assertSame(self::LISTED, $this->rowOf(self::ADMIN));
        $this->changes($sam, new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed(self::NAME)));
        $this->changes($this->john(), $sam);
        self::assertSame([], array_filter($this->accounts()));
        self::assertSame([], $this->linesOf(self::REGULAR));
    }

    public function testNotMePressedOnAnOlderPageStillTakesTheAccountOff(): void
    {
        $this->asksForThePair();
        $this->choose(self::FAVORITES, [self::SECOND]);
        $this->registers(self::ADMIN, $this->john());
        $this->startsAt(self::SECOND, '-1 hour');
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = ?', [self::EVENT]);
        $this->forget();
        self::assertSame([], $this->namedBy(self::REGULAR), 'No page shows it any more');

        // Not on the row of somebody else
        $this->messageBus->dispatch(new DeclineBeingNamed(self::EVENT, self::REGULAR, $this->rowOf(self::FAVORITES)));
        self::assertSame([self::REGULAR], $this->accounts());

        $this->messageBus->dispatch(new DeclineBeingNamed(self::EVENT, self::REGULAR, $this->rowOf(self::ADMIN)));
        self::assertSame([null], $this->accounts());
        self::assertSame(1, $this->declined());
    }

    public function testTheLineAndNotMeGoWithEitherAccount(): void
    {
        $this->asksForThePair();
        $this->registers(self::ADMIN, $this->john());
        $asker = $this->rowOf(self::ADMIN);
        $this->remembered();

        foreach ([self::ADMIN, self::REGULAR] as $gone) {
            $this->database->beginTransaction();
            $this->forget();
            $this->messageBus->dispatch(new DeletePlayer($gone));
            self::assertSame([0, 0], [$this->lines(), $this->declined()], $gone);
            $this->database->rollBack();
        }

        self::assertSame($asker, $this->rowOf(self::ADMIN), 'Canary: undone in between');
    }

    public function testTheLineAndNotMeGoSixtyDaysAfterTheEvent(): void
    {
        $this->asksForThePair();
        $this->registers(self::ADMIN, $this->john());
        $this->database->executeStatement('UPDATE notification SET read_at = notified_at');
        $this->messageBus->dispatch(new DeclineBeingNamed(self::EVENT, self::REGULAR, $this->rowOf(self::ADMIN)));
        $this->changes(new RegistrationOwnAnswer(), new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed(self::NAME)));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_registration_answer'));
        self::assertSame([1, 1], [$this->lines(), $this->declined()]);

        foreach ([59 => 1, 62 => 0] as $daysAgo => $left) {
            $this->database->executeStatement('UPDATE competition SET date_from = ' . TestClock::SQL_TODAY . " - $daysAgo, date_to = NULL WHERE id = ?", [self::EVENT]);
            $this->forget();
            $this->messageBus->dispatch(new EraseParticipantEmails());
            self::assertSame([$left, $left], [$this->lines(), $this->declined()], 'Nothing but these two is cleaned as well');
        }

        // An event that lost its date
        $this->remembered();
        $this->database->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = ?', [self::EVENT]);
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '70 days' WHERE competition_id = ?", [self::EVENT]);
        $this->database->executeStatement('UPDATE competition_participant SET registered_at = ' . TestClock::SQL_NOW . " - INTERVAL '13 months' WHERE competition_id = ?", [self::EVENT]);
        $this->forget();
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame([0, 0], [$this->lines(), $this->declined()]);
    }

    /**
     * @param list<RoundPlaces> $places
     */
    private function asksForThePair(array $places = [], bool $byRound = true): void
    {
        $this->byRound($places, on: $byRound);
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo' WHERE id = ?", [self::SECOND]);
        $this->forget();
        $this->pair = $this->ask(RegistrationQuestionKind::PairOrTeam, new RegistrationQuestionDraft(asksTeamName: true, asksPeople: true, roundIds: [self::SECOND]));
    }

    private function ask(RegistrationQuestionKind $kind, RegistrationQuestionDraft $draft): string
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new AddRegistrationQuestion(self::EVENT, $id, $kind, $draft));
        $this->forget();

        return $id->toString();
    }

    /** Picked from the suggestions */
    private function john(string $teamName = ''): RegistrationOwnAnswer
    {
        return new RegistrationOwnAnswer($teamName, people: [new RegistrationNamedPerson(self::NAME, self::REGULAR)]);
    }

    private function registers(string $playerId, RegistrationOwnAnswer $answer, bool $work = true): void
    {
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, $playerId, [self::SECOND], answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers([$this->pair => $answer]))));

        if ($work) {
            $this->work();
        } else {
            $this->queue()->reset();
        }
    }

    private function changes(RegistrationOwnAnswer $answer, RegistrationOwnAnswer $shown): void
    {
        $this->messageBus->dispatch(new ChangeRegistrationAnswers(self::EVENT, self::ADMIN, new RegistrationOwnAnswers([$this->pair => $answer]), new RegistrationOwnAnswers([$this->pair => $shown])));
        $this->work();
    }

    private function queue(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /** What the worker finds: the ways to a place and to a name put it there themselves */
    private function work(): void
    {
        $queued = array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->queue()->getSent()), static fn (object $message): bool => $message instanceof RegistrationPlacesChanged);
        $this->queue()->reset();
        $this->forget();

        foreach ($queued as $message) {
            $this->messageBus->dispatch(new Envelope($message, [new ReceivedStamp('async')]));
        }
    }

    private function placesChanged(): void
    {
        $this->forget();
        $this->messageBus->dispatch(new Envelope(new RegistrationPlacesChanged(self::EVENT), [new ReceivedStamp('async')]));
    }

    private function forget(): void
    {
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
    }

    private function callThem(string $name): void
    {
        $this->database->executeStatement('UPDATE competition_participant SET name = ? WHERE id = ?', [$name, $this->rowOf(self::ADMIN)]);
    }

    private function block(string $blocker, string $blocked): void
    {
        $this->database->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (?, ?, ?, ?, 'self')", [Uuid::uuid7()->toString(), $blocker, $blocked, $this->now()->format('Y-m-d H:i:s')]);
    }

    /** A line and a "not me", as they would be after both */
    private function remembered(): void
    {
        $now = $this->now()->format('Y-m-d H:i:s');
        $this->database->insert('notification', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::REGULAR, 'type' => 'NamedAsTeammate', 'notified_at' => $now, 'actor_player_id' => self::ADMIN, 'target_competition_participant_id' => $this->rowOf(self::ADMIN)]);
        $this->database->insert('competition_registration_name_declined', ['id' => Uuid::uuid7()->toString(), 'competition_id' => self::EVENT, 'named_by_id' => self::ADMIN, 'player_id' => self::REGULAR, 'declined_at' => $now]);
    }

    /**
     * @return list<string>
     */
    private function namedBy(string $playerId): array
    {
        return array_map(static fn ($named): string => $named->askerPlayerId, self::getContainer()->get(GetNamedTeammates::class)->whoNamed(self::EVENT, $playerId));
    }

    /**
     * @return list<mixed> player ids behind the names
     */
    private function accounts(): array
    {
        return $this->database->fetchFirstColumn('SELECT player_id FROM competition_registration_named_puzzler');
    }

    /** @phpstan-impure */
    private function bell(): int
    {
        return self::getContainer()->get(GetNotifications::class)->bellForReader(self::REGULAR)->aboutYou;
    }

    private function lines(): int
    {
        return $this->number("SELECT COUNT(*) FROM notification WHERE type = 'NamedAsTeammate'");
    }

    private function declined(): int
    {
        return $this->number('SELECT COUNT(*) FROM competition_registration_name_declined');
    }

    private function number(string $sql): int
    {
        $number = $this->database->fetchOne($sql);
        self::assertIsInt($number);

        return $number;
    }

    private function lineOf(string $playerId): PlayerNotification
    {
        $lines = $this->linesOf($playerId);
        self::assertCount(1, $lines);

        return $lines[0];
    }

    /**
     * @return list<PlayerNotification>
     */
    private function linesOf(string $playerId): array
    {
        return array_values(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($playerId, 50),
            static fn (PlayerNotification $line): bool => $line->notificationType === NotificationType::NamedAsTeammate,
        ));
    }
}
