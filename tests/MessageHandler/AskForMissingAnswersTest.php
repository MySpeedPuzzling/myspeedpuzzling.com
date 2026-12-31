<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\AnswerRemindersNotAvailable;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\AskForMissingAnswers;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\RefuseAnswerReminders;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Message\SendAnswerReminder;
use SpeedPuzzling\Web\MessageHandler\SendAnswerReminderHandler;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind as Kind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionPreset;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * "Asking by e-mail" (docs/features/competitions-management/registration.md): the organisers ask whoever still owes them an answer - who
 * that is, how often, and that nothing tells the organisers who takes no e-mail.
 */
final class AskForMissingAnswersTest extends RoundRegistrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->eventOn(TestClock::SQL_TODAY . ' + 60');
        $this->byRound(on: false, withoutAccount: true);
        $this->forget();
    }

    public function testWhatIsStillOpenAndWhatIsAnAnswer(): void
    {
        $needed = $this->ask('Club', isRequired: true);
        $optional = $this->ask('Allergies');
        $this->join(self::FAVORITES, [$needed => new RegistrationOwnAnswer(isNotKnownYet: true)]);
        $this->join(self::REGULAR, [$needed => new RegistrationOwnAnswer('Riverside')]);
        $this->join(self::ADMIN, [$needed => new RegistrationOwnAnswer('Lakeside'), $optional => new RegistrationOwnAnswer('Nuts')]);

        self::assertSame([$this->rowOf(self::FAVORITES) => [$needed]], $this->sheetPart()['ask'], '"I don\'t know yet" is open, an optional one left empty is not');
        self::assertTrue($this->sheetPart()['somebodyLeftSomeEmpty']);
        self::assertStringNotContainsString('I don\'t know yet', (string) $this->sheetPart()['email']['untilHtml'], 'They have chosen it already');

        // Whoever registered before a question never saw it
        $added = $this->ask('Where from?');
        $this->database->executeStatement('UPDATE competition_registration_question SET created_at = ' . TestClock::SQL_NOW . " + INTERVAL '1 hour' WHERE id = ?", [$added]);
        self::assertEqualsCanonicalizing([
            $this->rowOf(self::FAVORITES) => [$needed, $added],
            $this->rowOf(self::REGULAR) => [$added],
            $this->rowOf(self::ADMIN) => [$added],
        ], $this->sheetPart()['ask']);

        // Nobody asks whoever only waits for a place
        $this->database->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = ?", [$this->rowOf(self::FAVORITES)]);
        self::assertArrayNotHasKey($this->rowOf(self::FAVORITES), $this->sheetPart()['ask']);
    }

    public function testWhomTheOrganisersWroteDownThemselves(): void
    {
        $this->ask('Allergies');
        $this->listed('Kim Example', self::FIRST);
        $this->database->insert('competition_participant', ['id' => Uuid::uuid7()->toString(), 'competition_id' => self::EVENT, 'name' => 'Robin Reed', 'source' => 'imported', 'player_id' => self::FAVORITES, 'connected_at' => '2026-10-01 10:00:00']);
        $kim = $this->id('SELECT id FROM competition_participant WHERE name = ? AND competition_id = ?', 'Kim Example', self::EVENT);
        $this->database->executeStatement("UPDATE competition_participant SET email = 'typed@example.com', registered_at = NULL WHERE competition_id = ?", [self::EVENT]);

        // An account of theirs can answer. An address the organisers typed is not known to be Kim's, and an optional question alone is no reason to ask in person
        self::assertArrayHasKey($this->rowOf(self::FAVORITES), $this->sheetPart()['ask']);
        self::assertArrayNotHasKey($kim, $this->sheetPart()['ask']);
        self::assertNotContains($kim, $this->sheetPart()['askYourself']);

        $this->ask('Club', isRequired: true);
        self::assertArrayNotHasKey($kim, $this->sheetPart()['ask']);
        self::assertContains($kim, $this->sheetPart()['askYourself']);
        $this->press($kim);
        self::assertSame([], $this->queued());
    }

    public function testOnceInSevenDaysAndThreeTimesAltogether(): void
    {
        [$person, $question] = $this->somebodyWhoOwesAnAnswer();
        $version = $this->version();
        self::assertSame(1, $this->press($person, Uuid::uuid7()->toString()));
        self::assertSame([[$person, PlayerFixture::PLAYER_WITH_FAVORITES_EMAIL]], $this->queued());
        self::assertNotSame($version, $this->version());
        self::assertSame([[], [$person], []], $this->threeGroups());
        self::assertSame([$person => TestClock::now()->format(\DateTimeInterface::ATOM)], $this->sheetPart()['askedAt']);

        self::assertSame(0, $this->press($person), 'The other organiser pressed it too');
        $this->askedDaysAgo('6 days 23 hours');
        self::assertSame(0, $this->press($person));

        foreach ([2, 3] as $time) {
            $this->askedDaysAgo('8 days');
            self::assertSame(1, $this->press($person), "Time $time");
        }

        $this->askedDaysAgo('8 days');
        self::assertSame(0, $this->press($person));
        self::assertSame([[], [], [$person]], $this->threeGroups());
        self::assertCount(3, $this->queued());

        // Leaving and registering again starts nothing anew
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::FAVORITES));
        $this->forget();
        $this->join(self::FAVORITES, [$question => new RegistrationOwnAnswer(isNotKnownYet: true)]);
        self::assertSame([[], [], [$this->rowOf(self::FAVORITES)]], $this->threeGroups());
    }

    public function testWhoWantsNoneIsNeverToldFromWhoWasAskedOftenEnough(): void
    {
        [$person] = $this->somebodyWhoOwesAnAnswer();
        $version = $this->version();
        $this->messageBus->dispatch(new RefuseAnswerReminders(self::EVENT, $person));
        $this->forget();
        self::assertNotSame($version, $this->version());
        self::assertSame(0, $this->press($person));

        $state = json_encode(self::getContainer()->get(GetParticipantsSheetState::class)->forCompetition(self::EVENT, self::ADMIN), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"askYourself":["' . $person . '"]', $state);
        self::assertStringNotContainsStringIgnoringCase('refus', json_encode($this->sheetPart(), JSON_THROW_ON_ERROR));
        self::assertSame(['ask', 'askedRecently', 'askYourself', 'askedAt', 'labels', 'languages', 'lastDay', 'somebodyLeftSomeEmpty', 'email'], array_keys($this->sheetPart()));
    }

    public function testAnAddressThatTakesNoMailCountsAsAskedLikeEverybodyElse(): void
    {
        [$person] = $this->somebodyWhoOwesAnAnswer();
        $this->suppress(PlayerFixture::PLAYER_WITH_FAVORITES_EMAIL);
        self::assertSame(1, $this->press($person));
        self::assertSame([], $this->queued());
        self::assertSame([[], [$person], []], $this->threeGroups());
        self::assertArrayHasKey($person, $this->sheetPart()['askedAt']);
    }

    public function testAnAccountsAddressCountsOnceItIsConfirmed(): void
    {
        [$person] = $this->somebodyWhoOwesAnAnswer();
        $confirm = fn (null|string $at): int|string => $this->database->executeStatement('UPDATE user_account SET email_verified_at = ? WHERE user_id = ?', [$at, PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID]);

        $confirm(null);
        $this->forget();
        self::assertSame([[], [], [$person]], $this->threeGroups(), 'Never confirmed: it may be a stranger\'s');
        self::assertSame(0, $this->press($person));
        self::assertSame([], $this->queued());

        $confirm('2026-10-01 10:00:00+00');
        $this->forget();
        self::assertSame(1, $this->press($person));
        $this->askedDaysAgo('8 days');

        // They change it while the e-mail waits in the queue, and do not confirm the new one
        self::getContainer()->get(UserAccountRepository::class)->findByUserId(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID)?->changeEmail('changed@example.com');
        self::getContainer()->get('doctrine.orm.entity_manager')->flush();
        $this->forget();
        self::assertSame([[], [], [$person]], $this->threeGroups());

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES_EMAIL, 'changed@example.com'] as $address) {
            $this->send($person, $address);
            self::assertCount(0, $this->reminders(), $address);
        }

        $confirm('2026-10-14 11:00:00+00');
        $this->forget();
        $this->send($person, 'changed@example.com');
        self::assertCount(1, $this->reminders());
    }

    public function testOnlyWhileTheyCanAnswer(): void
    {
        [$person] = $this->somebodyWhoOwesAnAnswer();

        foreach (['is_draft = true', 'registration_managed = false', 'registration_has_own_questions = false', 'registration_answers_until = ' . TestClock::SQL_TODAY . ' - 1', 'date_from = ' . TestClock::SQL_TODAY, 'date_from = NULL'] as $change) {
            $this->database->beginTransaction();
            $this->database->executeStatement("UPDATE competition SET $change WHERE id = ?", [self::EVENT]);
            $this->forget();
            self::assertNull($this->part(), $change);

            try {
                $this->press($person);
                self::fail($change);
            } catch (AnswerRemindersNotAvailable | HandlerFailedException $exception) {
                self::assertInstanceOf(AnswerRemindersNotAvailable::class, $exception instanceof HandlerFailedException ? $exception->getPrevious() : $exception);
            }

            $this->database->rollBack();
            $this->forget();
        }

        self::assertSame([], $this->queued());
        self::assertSame(1, $this->press($person));
    }

    public function testTheEMailSpeaksTheirLanguageAndLeadsToTheirPage(): void
    {
        $size = $this->ask(null, isRequired: true, preset: RegistrationQuestionPreset::ShirtSize);
        $this->join(self::FAVORITES, [$size => new RegistrationOwnAnswer(isNotKnownYet: true)]);
        $this->ask('Club <b>', isRequired: true);
        $this->database->executeStatement("UPDATE player SET locale = 'de' WHERE id = ?", [self::FAVORITES]);
        $this->database->executeStatement("UPDATE competition SET name = 'Puzzle <i>Open', registration_answers_until = " . TestClock::SQL_TODAY . ' + 30 WHERE id = ?', [self::EVENT]);
        $this->forget();
        $person = $this->rowOf(self::FAVORITES);
        self::assertSame(['de' => 1], $this->sheetPart()['languages']);

        $this->send($person);
        $mail = $this->lastMail();
        self::assertSame('Puzzle <i>Open: 2 Fragen an dich', $mail->getSubject());
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES_EMAIL, $mail->getTo()[0]->getAddress());
        self::assertSame([], $mail->getReplyTo());
        $html = (string) $mail->getHtmlBody();
        self::assertStringContainsString('Die Veranstalter haben 2 Fragen an dich', $html);
        self::assertStringContainsString('T-Shirt-Größe', $html);
        self::assertStringContainsString('Club &lt;b&gt;', $html);
        self::assertStringNotContainsString('<i>Open', $html);
        self::assertStringContainsString("13.\u{a0}November 2026", $html, 'Never broken after the day');
        self::assertStringContainsString('Weiß ich noch nicht', $html, 'The other question offers it');
        self::assertStringContainsString('/de/my-registration/' . self::EVENT, $html);
        self::assertStringContainsString('/de/registration-reminders/no-more/' . $person, $html);
        self::assertSame('List-Unsubscribe=One-Click', $mail->getHeaders()->getHeaderBody('List-Unsubscribe-Post'));
        self::assertSame('transactional', $mail->getHeaders()->getHeaderBody('X-Transport'));

        // What the organiser sees before sending is the same e-mail, in their own language
        self::assertSame('Puzzle <i>Open: 2 questions for you', $this->sheetPart()['email']['subject']);
        self::assertStringContainsString('Puzzle &lt;i&gt;Open', $this->sheetPart()['email']['introHtml']);
    }

    public function testNothingIsSentOnceThereIsNoReason(): void
    {
        [$person, $question] = $this->somebodyWhoOwesAnAnswer();
        $this->press($person);

        $this->send($person, 'before@example.com');
        self::assertCount(0, $this->reminders(), 'Another address by now');

        foreach (
            [
            'suppressed' => fn () => $this->suppress(PlayerFixture::PLAYER_WITH_FAVORITES_EMAIL),
            'said no' => fn () => $this->messageBus->dispatch(new RefuseAnswerReminders(self::EVENT, $person)),
            'answered' => fn () => $this->database->executeStatement("UPDATE competition_registration_answer SET text = 'Riverside' WHERE question_id = ?", [$question]),
            'left' => fn () => $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::FAVORITES)),
            ] as $what => $change
        ) {
            $this->database->beginTransaction();
            $change();
            $this->forget();
            $this->send($person);
            self::assertCount(0, $this->reminders(), $what);
            $this->database->rollBack();
            $this->forget();
        }

        $this->send(Uuid::uuid7()->toString());
        $this->send($person);
        self::assertCount(1, $this->reminders(), 'Asked a moment ago by the button itself');
    }

    public function testSomebodyWithoutAnAccountGetsTheirPersonalLinkAndOneNoCountsForTheAddress(): void
    {
        $this->ask('Club', isRequired: true);
        $people = [];

        foreach (['Robin Reed', 'Kim Reed'] as $name) {
            $this->forgetMailsTo('family@example.com');
            $this->messageBus->dispatch(new RequestGuestRegistration(self::EVENT, $name, null, 'family@example.com', 'fr', answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers([$this->id('SELECT id FROM competition_registration_question') => new RegistrationOwnAnswer(isNotKnownYet: true)]))));
            $guest = $this->id('SELECT id FROM guest_registration WHERE name = ?', $name);
            $this->messageBus->dispatch(new ConfirmGuestRegistration(self::EVENT, $guest));
            $people[] = $this->id('SELECT participant_id FROM guest_registration WHERE id = ?', $guest);
        }

        $this->forget();
        $tokens = $this->database->fetchFirstColumn('SELECT token_hash FROM guest_registration ORDER BY id');
        self::assertCount(2, $this->sheetPart()['ask']);
        self::assertSame($tokens, $this->database->fetchFirstColumn('SELECT token_hash FROM guest_registration ORDER BY id'), 'Looking at the window makes no link');
        self::assertStringNotContainsString('family@example.com', json_encode($this->sheetPart(), JSON_THROW_ON_ERROR));

        self::assertSame(2, $this->press(...$people));
        $this->send($people[0], 'family@example.com');
        self::assertStringContainsString('question pour vous', (string) $this->lastMail()->getSubject());
        self::assertStringContainsString('Les organisateurs ont une question pour vous', (string) $this->lastMail()->getHtmlBody());
        self::assertMatchesRegularExpression('~/fr/[^"]*[\w-]{20,}~', (string) $this->lastMail()->getHtmlBody());
        self::assertStringNotContainsString('my-registration', (string) $this->lastMail()->getHtmlBody());

        $this->askedDaysAgo('8 days');
        $this->messageBus->dispatch(new RefuseAnswerReminders(self::EVENT, $people[0]));
        $this->forget();
        self::assertSame(0, $this->press(...$people));
        self::assertEqualsCanonicalizing($people, $this->sheetPart()['askYourself']);
    }

    public function testWhereRoundsAreChosenAQuestionIsAsOldAsItsRound(): void
    {
        $this->byRound();
        $this->choose(self::FAVORITES, [self::FIRST]);
        $this->forget();
        $this->database->executeStatement('UPDATE competition_round_registration SET registered_at = ' . TestClock::SQL_NOW . " - INTERVAL '2 days'");
        $added = $this->ask('Allergies');
        self::assertSame([$this->rowOf(self::FAVORITES) => [$added]], $this->sheetPart()['ask']);

        // Their second round came after the question, and it was not asked then: they still never saw it
        $this->choose(self::FAVORITES, [self::SECOND]);
        $this->forget();
        self::assertCount(1, $this->sheetPart()['ask']);

        $this->choose(self::FAVORITES, [], [self::FIRST, self::SECOND]);
        $this->forget();
        self::assertNull($this->part(), 'No round, no question');
    }

    public function testWhenSomebodyWasAskedGoesWithTheEventAndWithTheAccount(): void
    {
        [$person] = $this->somebodyWhoOwesAnAnswer();
        $asked = fn (): mixed => $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE answers_reminded_at IS NOT NULL OR answer_reminders > 0 OR answer_reminders_refused_at IS NOT NULL');
        $this->press($person);
        $this->messageBus->dispatch(new RefuseAnswerReminders(self::EVENT, $person));
        $this->database->executeStatement('UPDATE competition_participant SET email = NULL, phone = NULL');
        $this->database->executeStatement('DELETE FROM competition_registration_answer');

        foreach ([59 => 1, 62 => 0] as $daysAgo => $left) {
            $this->database->beginTransaction();
            $this->eventOn(TestClock::SQL_TODAY . " - $daysAgo");
            $this->messageBus->dispatch(new EraseParticipantEmails());
            self::assertSame($left, $asked(), "$daysAgo days after");
            $this->database->rollBack();
            $this->forget();
        }

        $this->database->beginTransaction();
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '70 days' WHERE competition_id = ?", [self::EVENT]);
        $this->database->executeStatement('UPDATE competition_participant SET registered_at = ' . TestClock::SQL_NOW . " - INTERVAL '13 months' WHERE competition_id = ?", [self::EVENT]);
        $this->eventOn('NULL');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $asked(), 'An event that lost its date');
        $this->database->rollBack();
        $this->forget();

        $this->messageBus->dispatch(new DeletePlayer(self::FAVORITES));
        self::assertSame(0, $asked());
    }

    /**
     * @return array{string, string} the participant and the question
     */
    private function somebodyWhoOwesAnAnswer(): array
    {
        $question = $this->ask('Club', isRequired: true);
        $this->join(self::FAVORITES, [$question => new RegistrationOwnAnswer(isNotKnownYet: true)]);

        return [$this->rowOf(self::FAVORITES), $question];
    }

    private function ask(null|string $label, bool $isRequired = false, null|RegistrationQuestionPreset $preset = null): string
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch($preset === null
            ? new AddRegistrationQuestion(self::EVENT, $id, Kind::ShortText, new RegistrationQuestionDraft($label, isRequired: $isRequired))
            : new AddRegistrationQuestion(self::EVENT, $id, Kind::OneOfList, new RegistrationQuestionDraft($label, isRequired: $isRequired, options: [new RegistrationQuestionOptionDraft('S'), new RegistrationQuestionOptionDraft('M')]), $preset));
        $this->forget();

        return $id->toString();
    }

    /** @param array<string, RegistrationOwnAnswer> $answers */
    private function join(string $playerId, array $answers): void
    {
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, $playerId, answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers($answers))));
        $this->forget();
    }

    private function press(string ...$participantIds): int
    {
        $sent = $this->messageBus->dispatch(new AskForMissingAnswers(self::EVENT, array_values($participantIds)))->last(HandledStamp::class)?->getResult();
        self::assertIsInt($sent);
        $this->forget();

        return $sent;
    }

    private function send(string $participantId, string $address = PlayerFixture::PLAYER_WITH_FAVORITES_EMAIL): void
    {
        self::getContainer()->get(SendAnswerReminderHandler::class)(new SendAnswerReminder($participantId, $address));
        self::getContainer()->get('doctrine.orm.entity_manager')->flush();
        $this->forget();
    }

    private function suppress(string $address): void
    {
        $this->database->insert('email_suppression', ['id' => Uuid::uuid7()->toString(), 'email' => strtolower($address), 'suppressed_at' => '2026-10-01 10:00:00', 'source' => 'answer_reminder_complaint', 'answer_reminders_complained_at' => '2026-10-01 10:00:00']);
    }

    private function askedDaysAgo(string $ago): void
    {
        $this->database->executeStatement('UPDATE competition_participant SET answers_reminded_at = ' . TestClock::SQL_NOW . " - INTERVAL '$ago' WHERE answers_reminded_at IS NOT NULL");
        $this->forget();
    }

    /** @return null|array<string, mixed> */
    private function part(): null|array
    {
        /** @var array{answerReminders?: array<string, mixed>} $state */
        $state = json_decode(json_encode(self::getContainer()->get(GetParticipantsSheetState::class)->forCompetition(self::EVENT, self::ADMIN), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $this->forget();

        return $state['answerReminders'] ?? null;
    }

    /**
     * @return array{ask: array<string, list<string>>, askedRecently: list<string>, askYourself: list<string>, askedAt: array<string, string>, labels: array<string, string>, languages: array<string, int>, lastDay: null|string, somebodyLeftSomeEmpty: bool, email: array<string, string>}
     */
    private function sheetPart(): array
    {
        $part = $this->part();
        self::assertNotNull($part);

        /** @var array{ask: array<string, list<string>>, askedRecently: list<string>, askYourself: list<string>, askedAt: array<string, string>, labels: array<string, string>, languages: array<string, int>, lastDay: null|string, somebodyLeftSomeEmpty: bool, email: array<string, string>} $part */
        return $part;
    }

    /** @return array{list<string>, list<string>, list<string>} to ask, asked in the last days, to ask in person */
    private function threeGroups(): array
    {
        $part = $this->sheetPart();

        return [array_keys($part['ask']), $part['askedRecently'], $part['askYourself']];
    }

    /** @return list<array{string, string}> */
    private function queued(): array
    {
        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.async');
        $queued = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof SendAnswerReminder) {
                $queued[] = [$message->participantId, $message->email];
            }
        }

        return $queued;
    }

    /** @return list<TemplatedEmail> */
    private function reminders(): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn (object $mail): bool => $mail instanceof TemplatedEmail && str_contains((string) $mail->getSubject(), 'question for you')));
    }

    private function id(string $sql, string ...$parameters): string
    {
        $id = $this->database->fetchOne($sql, array_values($parameters));
        self::assertIsString($id);

        return $id;
    }

    private function version(): string
    {
        return self::getContainer()->get(GetParticipantsSheetVersion::class)->ofCompetition(self::EVENT);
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
}
