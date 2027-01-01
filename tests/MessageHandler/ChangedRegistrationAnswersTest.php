<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LookAtChangedRegistrationAnswers;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Query\GetChangedRegistrationAnswers;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetChangedAnswers;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind as Kind;

/**
 * "Changed since you last looked" (docs/features/competitions-management/registration.md "Own questions"): that a person changed an
 * answer, for the event's organisers, each with their own last look - and that both go when the answers go.
 */
final class ChangedRegistrationAnswersTest extends RoundRegistrationTestCase
{
    private const string CHANGES = 'SELECT COUNT(*) FROM competition_registration_change';
    private const string LOOKS = 'SELECT COUNT(*) FROM competition_registration_look';
    private const string CHANGE_AT = 'competition_registration_change SET changed_at';
    private const string LOOK_AT = 'competition_registration_look SET shown_since = :at, looked_at';

    private string $club;
    private string $from;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eventOn(TestClock::SQL_TODAY . ' + 60');
        $this->byRound(on: false);
        $this->club = $this->ask('Club');
        $this->from = $this->ask('Where from?');
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::FAVORITES, answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers([$this->club => new RegistrationOwnAnswer('Riverside')]))));
        $this->forget();
    }

    public function testAnOrganiserReadsWhatChangedSinceTheyLooked(): void
    {
        self::assertSame(0, $this->number(self::CHANGES), 'A registration is not a change');
        self::assertFalse($this->read()->hasStart);
        self::assertSame([], $this->changed());

        // Before their first look nothing is a change for them, whoever they became an organiser after
        $this->change($this->club, 'Riverside', 'Lakeside');
        $this->ago(self::CHANGE_AT, '3 hours');
        $version = $this->version();
        $this->look();
        self::assertTrue($this->read()->hasStart);
        self::assertSame([], $this->changed());
        self::assertSame($version, $this->version(), 'Looking is nothing the other open sheets have to fetch');

        // Theirs is a day old: answered for the first time counts too, several changes of one answer are one with the newest time
        $this->ago(self::LOOK_AT, '1 day');
        $this->change($this->from, '', 'Prague');
        $this->ago(self::CHANGE_AT, '2 hours', $this->from);
        self::assertSame([$this->from, $this->club], $this->changed());
        $this->change($this->club, 'Lakeside', 'Hillside');
        self::assertSame([$this->club, $this->from], $this->changed());
        self::assertSame(2, $this->number(self::CHANGES));

        // Sent, and the same as before: no change
        $this->ago(self::CHANGE_AT, '4 hours', $this->club);
        $this->change($this->club, 'Hillside', 'Hillside');
        self::assertSame([$this->from, $this->club], $this->changed());

        // Another organiser has not looked
        self::assertFalse($this->read(self::REGULAR)->hasStart);

        // A question put aside is not in the sheet, nor is somebody who left
        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $this->from));
        self::assertSame([$this->club], $this->changed());
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', [$this->rowOf(self::FAVORITES)]);
        self::assertSame([], $this->changed());
    }

    public function testLookingDoesNotEmptyTheListWhileItIsRead(): void
    {
        $this->look();
        $this->ago(self::LOOK_AT, '1 day');
        $this->change($this->club, 'Riverside', 'Lakeside');
        $this->ago(self::CHANGE_AT, '2 hours');

        // Opened, a reload, a second tab
        foreach (range(1, 3) as $again) {
            $this->look();
            self::assertSame([$this->club], $this->changed(), "Look $again");
        }

        // Reading on for longer than an hour, with a look in between, is one visit
        $this->database->executeStatement('UPDATE competition_registration_look SET looked_at = ' . TestClock::SQL_NOW . " - INTERVAL '59 minutes'");
        $this->look();
        self::assertSame([$this->club], $this->changed());

        // The next visit starts at the last look of this one
        $this->database->executeStatement('UPDATE competition_registration_look SET looked_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 hour'");
        self::assertSame([], $this->changed(), 'Already before they open it');
        $this->look();
        self::assertSame([], $this->changed());
        $this->change($this->club, 'Lakeside', 'Hillside');
        self::assertSame([$this->club], $this->changed());
    }

    public function testBothGoSixtyDaysAfterTheEvent(): void
    {
        $this->changedAndLooked();
        // Nothing else there to erase: an event with only these is cleaned too
        $this->database->executeStatement('UPDATE competition_participant SET email = NULL, phone = NULL WHERE competition_id = ?', [self::EVENT]);
        $this->database->executeStatement('DELETE FROM competition_registration_answer');

        foreach ([[self::CHANGES, self::LOOKS], [self::LOOKS]] as $there) {
            foreach ([59 => 1, 62 => 0] as $daysAgo => $left) {
                $this->eventOn(TestClock::SQL_TODAY . " - $daysAgo");
                $this->messageBus->dispatch(new EraseParticipantEmails());

                foreach ($there as $rows) {
                    self::assertSame($left, $this->number($rows), "$rows, $daysAgo days after");
                }
            }

            // Once more with an organiser's look alone
            $this->eventOn(TestClock::SQL_TODAY . ' + 60');
            $this->look();
        }
    }

    public function testBothGoOfAnEventThatLostItsDate(): void
    {
        $this->changedAndLooked();
        $this->database->executeStatement('UPDATE competition_participant SET email = NULL, phone = NULL WHERE competition_id = ?', [self::EVENT]);
        $this->database->executeStatement('DELETE FROM competition_registration_answer');
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '70 days' WHERE competition_id = ?", [self::EVENT]);
        $this->eventOn('NULL');

        foreach (['11 months' => 1, '13 months' => 0] as $ago => $left) {
            $this->database->executeStatement('UPDATE competition_participant SET registered_at = ' . TestClock::SQL_NOW . " - INTERVAL '$ago' WHERE competition_id = ?", [self::EVENT]);
            $this->ago(self::LOOK_AT, $ago);
            $this->messageBus->dispatch(new EraseParticipantEmails());
            self::assertSame([$left, $left], [$this->number(self::CHANGES), $this->number(self::LOOKS)], $ago);
        }
    }

    public function testEachGoesWithItsAccount(): void
    {
        $this->changedAndLooked();
        $this->messageBus->dispatch(new LookAtChangedRegistrationAnswers(self::EVENT, self::REGULAR));
        $this->forget();
        $this->messageBus->dispatch(new DeletePlayer(self::REGULAR));
        self::assertSame([1, 1], [$this->number(self::CHANGES), $this->number(self::LOOKS)]);

        $this->forget();
        $this->messageBus->dispatch(new DeletePlayer(self::FAVORITES));
        self::assertSame([0, 1], [$this->number(self::CHANGES), $this->number(self::LOOKS)]);
    }

    private function changedAndLooked(): void
    {
        $this->look();
        $this->change($this->club, 'Riverside', 'Lakeside');
        self::assertSame([1, 1], [$this->number(self::CHANGES), $this->number(self::LOOKS)]);
    }

    private function ago(string $what, string $ago, null|string $questionId = null): void
    {
        $this->database->executeStatement(
            "UPDATE $what = :at" . ($questionId !== null ? ' WHERE question_id = :question' : ''),
            ['at' => TestClock::now()->modify("-$ago")->format('Y-m-d H:i:s'), ...($questionId !== null ? ['question' => $questionId] : [])],
        );
        $this->forget();
    }

    private function look(): void
    {
        $this->messageBus->dispatch(new LookAtChangedRegistrationAnswers(self::EVENT, self::ADMIN));
        $this->forget();
    }

    private function read(string $playerId = self::ADMIN): ParticipantsSheetChangedAnswers
    {
        return self::getContainer()->get(GetChangedRegistrationAnswers::class)->forOrganiser(self::EVENT, $playerId);
    }

    /**
     * @return list<string> the questions, the newest change first
     */
    private function changed(): array
    {
        return array_values(array_filter(array_column($this->read()->list, 'questionId'), is_string(...)));
    }

    private function version(): string
    {
        return self::getContainer()->get(GetParticipantsSheetVersion::class)->ofCompetition(self::EVENT);
    }

    private function change(string $questionId, string $from, string $to): void
    {
        $this->messageBus->dispatch(new ChangeRegistrationAnswers(self::EVENT, self::FAVORITES, new RegistrationOwnAnswers([$questionId => new RegistrationOwnAnswer($to)]), new RegistrationOwnAnswers([$questionId => new RegistrationOwnAnswer($from)])));
        $this->forget();
    }

    private function ask(string $label): string
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new AddRegistrationQuestion(self::EVENT, $id, Kind::ShortText, new RegistrationQuestionDraft($label)));
        $this->forget();

        return $id->toString();
    }

    private function eventOn(string $day): void
    {
        $this->database->executeStatement("UPDATE competition SET date_from = $day, date_to = NULL WHERE id = ?", [self::EVENT]);
        $this->forget();
    }

    private function forget(): void
    {
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
    }

    private function number(string $sql): int
    {
        $number = $this->database->fetchOne($sql);
        self::assertIsNumeric($number);

        return (int) $number;
    }
}
