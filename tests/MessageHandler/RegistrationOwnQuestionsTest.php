<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InvalidRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DeleteRegistrationQuestion;
use SpeedPuzzling\Web\Message\DuplicateCompetition;
use SpeedPuzzling\Web\Message\EditRegistrationQuestion;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\MoveRegistrationQuestion;
use SpeedPuzzling\Web\Message\MoveRoundToCompetition;
use SpeedPuzzling\Web\Message\LookAtChangedRegistrationAnswers;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind as Kind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem as Problem;
use SpeedPuzzling\Web\Value\RegistrationQuestionRefusal as Refusal;
use SpeedPuzzling\Web\Value\SheetChange;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

/**
 * The organiser's own questions of a registration (docs/features/competitions-management/registration.md "Own questions"),
 * through the real bus: who is asked, what is kept, and that every answer goes when it has to.
 */
final class RegistrationOwnQuestionsTest extends RoundRegistrationTestCase
{
    private const string ANSWERS = 'SELECT COUNT(*) FROM competition_registration_answer';
    private const string NAMED = 'SELECT COUNT(*) FROM competition_registration_named_puzzler';

    protected function setUp(): void
    {
        parent::setUp();
        $this->eventOn(TestClock::SQL_TODAY . ' + 60');
    }

    public function testTheOrganisersQuestionsAreCountedOrderedPutAsideAndDeleted(): void
    {
        $this->byRound(on: false);
        self::assertFalse($this->hasQuestions());
        $first = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('First'));
        self::assertTrue($this->hasQuestions());
        $second = $this->ask(Kind::YesNo, new RegistrationQuestionDraft('Second'));
        $third = $this->ask(Kind::Number, new RegistrationQuestionDraft('Third'));

        $this->messageBus->dispatch(new MoveRegistrationQuestion(self::EVENT, strtoupper($third), up: true));
        $this->messageBus->dispatch(new MoveRegistrationQuestion(self::EVENT, $first, up: true));
        self::assertSame(['First', 'Third', 'Second'], $this->labels());

        $this->assertProblems([Problem::StillAsked], new DeleteRegistrationQuestion(self::EVENT, $first));
        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $first));
        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $first, aside: false));
        self::assertSame(['Third', 'Second', 'First'], $this->labels(), 'Back at the end');

        for ($i = 4; $i <= RegistrationQuestion::MAX_IN_USE; $i++) {
            $this->ask(Kind::YesNo, new RegistrationQuestionDraft('Q' . $i));
        }

        $oneMore = new AddRegistrationQuestion(self::EVENT, Uuid::uuid7(), Kind::YesNo, new RegistrationQuestionDraft('One more'));
        $this->assertProblems([Problem::TooManyQuestions], $oneMore);
        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $second));
        $this->messageBus->dispatch($oneMore);
        $this->assertProblems([Problem::TooManyQuestions], new PutRegistrationQuestionAside(self::EVENT, $second, aside: false));

        // The answers of those no longer asked are kept too: at some point there are too many of them
        $kept = $this->number("SELECT COUNT(*) FROM competition_registration_question WHERE competition_id = '" . self::EVENT . "'");
        $this->database->executeStatement("INSERT INTO competition_registration_question (id, competition_id, kind, position, label, options, is_required, may_stay_open, asks_team_name, asks_people, only_chosen_rounds, created_at, put_aside_at) SELECT gen_uuid_v7(), competition_id, kind, position, label, options, is_required, may_stay_open, asks_team_name, asks_people, only_chosen_rounds, created_at, created_at FROM competition_registration_question, generate_series(1, ?) WHERE id = ?", [RegistrationQuestion::MAX_KEPT - $kept, $second]);
        $this->database->executeStatement("UPDATE competition_registration_question SET put_aside_at = created_at WHERE label = 'Q5' AND competition_id = ?", [self::EVENT]);
        $this->forget();
        $this->assertProblems([Problem::TooManyKept], new AddRegistrationQuestion(self::EVENT, Uuid::uuid7(), Kind::YesNo, new RegistrationQuestionDraft('One more still')));

        // Another event's question is not theirs
        foreach ([new EditRegistrationQuestion(CompetitionFixture::COMPETITION_WJPC_2024, $first, new RegistrationQuestionDraft('Mine')), new DeleteRegistrationQuestion(CompetitionFixture::COMPETITION_WJPC_2024, $second)] as $message) {
            $this->assertThrows(RegistrationQuestionNotFound::class, $message);
        }

        // The last one gone: nothing looks for questions any more
        $this->database->executeStatement('DELETE FROM competition_registration_question WHERE id <> ?', [$second]);
        $this->messageBus->dispatch(new DeleteRegistrationQuestion(self::EVENT, $second));
        self::assertFalse($this->hasQuestions());
    }

    public function testAPairOrTeamNeverHasToBeAnsweredAndBelongsToPairRounds(): void
    {
        $this->byRound();
        $this->pairs(self::SECOND);
        $draft = static fn (bool $required, string ...$rounds): RegistrationQuestionDraft => new RegistrationQuestionDraft(isRequired: $required, asksTeamName: true, asksPeople: true, roundIds: array_values($rounds));
        $this->assertProblems([Problem::NeverHasToBeAnswered, Problem::WrongRound], new AddRegistrationQuestion(self::EVENT, Uuid::uuid7(), Kind::PairOrTeam, $draft(true, self::FIRST)));
        $pair = $this->ask(Kind::PairOrTeam, $draft(false, self::SECOND));

        // A pair: one other person can be named
        $this->assertMissing([$pair => Refusal::TooManyPeople], $this->choosing(self::ADMIN, [self::SECOND], [$pair => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Kim', 'Sam'))]));
        $this->messageBus->dispatch($this->choosing(self::ADMIN, [self::SECOND], [$pair => new RegistrationOwnAnswer('Edge Pieces', people: RegistrationNamedPerson::typed('Kim'))]));
        self::assertEquals([$pair => new RegistrationOwnAnswer('Edge Pieces', people: RegistrationNamedPerson::typed('Kim'))], $this->answersOf(self::ADMIN));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM competition_participant WHERE competition_id = '" . self::EVENT . "'"), 'Naming somebody registers nobody');

        // Whoever plays alone meets nothing of it
        $this->messageBus->dispatch($this->choosing(self::FAVORITES, [self::FIRST], [$pair => new RegistrationOwnAnswer('Forged')]));
        self::assertSame([], $this->answersOf(self::FAVORITES));

        // A solo round since then: it asks nobody
        $this->database->executeStatement("UPDATE competition_round SET category = 'solo' WHERE id = ?", [self::SECOND]);
        $this->forget();
        $this->messageBus->dispatch($this->choosing(self::REGULAR, [self::SECOND], [$pair => new RegistrationOwnAnswer('Nobody asked')]));
        self::assertSame([], $this->answersOf(self::REGULAR));
    }

    /** The words may stay as they are: only who is meant by them changed */
    public function testANameTypedBeforeAndPickedNowIsAChange(): void
    {
        $this->byRound(on: false);
        $people = $this->ask(Kind::People, new RegistrationQuestionDraft('Who with?', maxPeople: 2));
        $other = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Club'));
        $name = PlayerFixture::PLAYER_REGULAR_NAME;
        $typed = new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed($name, 'Sam'));
        $this->messageBus->dispatch($this->joining(self::ADMIN, [$people => $typed]));
        self::assertSame([$name => null, 'Sam' => null], $this->accountsBehind($people));

        $this->change(self::ADMIN, [$people => new RegistrationOwnAnswer(people: [new RegistrationNamedPerson($name, self::REGULAR), new RegistrationNamedPerson('Sam')])], [$people => $typed]);
        self::assertSame([$name => self::REGULAR, 'Sam' => null], $this->accountsBehind($people));

        // The page does not say which account is kept, so it cannot send it back: a name left as it was keeps its own
        $this->change(self::ADMIN, [$people => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Pat', $name)), $other => new RegistrationOwnAnswer('Riverside')], [$people => $typed]);
        self::assertSame(['Pat' => null, $name => self::REGULAR], $this->accountsBehind($people));

        // Other words are somebody else, whatever is sent with them
        $this->change(self::ADMIN, [$people => new RegistrationOwnAnswer(people: [new RegistrationNamedPerson('Somebody else', self::REGULAR), new RegistrationNamedPerson('Me', self::ADMIN)])], [$people => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Pat', $name))]);
        self::assertSame(['Somebody else' => null, 'Me' => null], $this->accountsBehind($people));
    }

    /** Once the organisers put a pair or team together, its name belongs to everybody in it, and nobody writes over somebody else's */
    public function testAnybodyInAPairOrTeamChangesItsName(): void
    {
        $this->byRound();
        $this->pairs(self::SECOND);
        $pair = $this->ask(Kind::PairOrTeam, new RegistrationQuestionDraft(asksTeamName: true, asksPeople: true, roundIds: [self::SECOND]));
        $mine = new RegistrationOwnAnswer('Edge Pieces', people: RegistrationNamedPerson::typed('Kim'));
        $this->messageBus->dispatch($this->choosing(self::ADMIN, [self::SECOND], [$pair => $mine]));
        $this->messageBus->dispatch($this->choosing(self::FAVORITES, [self::SECOND], []));
        $team = $this->team(self::SECOND, 'Edge Pieces', self::ADMIN, self::FAVORITES);
        $name = fn (): mixed => $this->database->fetchOne('SELECT name FROM competition_team WHERE id = ?', [$team]);
        $told = $this->number('SELECT COUNT(*) FROM notification');

        // Somebody who never answered: the organiser reads the new name with whoever wrote one
        $this->change(self::FAVORITES, [$pair => new RegistrationOwnAnswer(' Corner  Club ')], [$pair => new RegistrationOwnAnswer('Edge Pieces')]);
        self::assertSame('Corner Club', $name());
        self::assertEquals([$pair => $mine->withText('Corner Club')], $this->answersOf(self::ADMIN), 'Whom they named stays');
        self::assertSame([], $this->answersOf(self::FAVORITES));

        // A page from before that: said, not written over - and nothing at all when they left it alone
        $this->assertMissing([$pair => Refusal::TeamNameChanged], new ChangeRegistrationAnswers(self::EVENT, self::ADMIN, new RegistrationOwnAnswers([$pair => new RegistrationOwnAnswer('Mine')]), new RegistrationOwnAnswers([$pair => new RegistrationOwnAnswer('Edge Pieces')])));
        $this->change(self::ADMIN, [$pair => new RegistrationOwnAnswer('Edge Pieces')], [$pair => new RegistrationOwnAnswer('Edge Pieces')]);
        self::assertSame('Corner Club', $name());
        $this->assertMissing([$pair => Refusal::TextTooLong], new ChangeRegistrationAnswers(self::EVENT, self::ADMIN, new RegistrationOwnAnswers([$pair => new RegistrationOwnAnswer(str_repeat('a', 101))]), new RegistrationOwnAnswers([$pair => new RegistrationOwnAnswer('Corner Club')])));

        // It stands on the boards once the round has begun, and next to a result
        $corner = new RegistrationOwnAnswers([$pair => new RegistrationOwnAnswer('Corner Club')]);

        foreach (["competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:00:00'" => "competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL", 'competition_team SET result_seconds = 3600' => 'competition_team SET result_seconds = NULL'] as $begin => $undo) {
            $where = ' WHERE id = ?';
            $id = str_starts_with($begin, 'competition_team') ? $team : self::SECOND;
            $this->database->executeStatement('UPDATE ' . $begin . $where, [$id]);
            $this->forget();
            $this->assertMissing([$pair => Refusal::TeamNameClosed], new ChangeRegistrationAnswers(self::EVENT, self::ADMIN, new RegistrationOwnAnswers([$pair => new RegistrationOwnAnswer('Late')]), $corner));
            $this->database->executeStatement('UPDATE ' . $undo . $where, [$id]);
            $this->forget();
        }

        self::assertSame('Corner Club', $name());

        // Opened before the team was there: whom they name now is not lost
        $this->change(self::FAVORITES, [$pair => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Sam'))], [$pair => new RegistrationOwnAnswer()]);
        self::assertEquals([$pair => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Sam'))], $this->answersOf(self::FAVORITES));

        // Nobody else, and nobody where the organiser does not ask for a name
        $this->messageBus->dispatch($this->choosing(self::REGULAR, [self::SECOND], []));
        $this->change(self::REGULAR, [$pair => new RegistrationOwnAnswer('Theirs')], []);
        self::assertSame('Corner Club', $name());
        $this->messageBus->dispatch(new EditRegistrationQuestion(self::EVENT, $pair, new RegistrationQuestionDraft(asksPeople: true, roundIds: [self::SECOND])));
        $this->change(self::ADMIN, [$pair => new RegistrationOwnAnswer('Forged')], [$pair => new RegistrationOwnAnswer('Corner Club')]);
        self::assertSame('Corner Club', $name());

        // No name is a name taken away
        $this->messageBus->dispatch(new EditRegistrationQuestion(self::EVENT, $pair, new RegistrationQuestionDraft(asksTeamName: true, roundIds: [self::SECOND])));
        $this->change(self::ADMIN, [$pair => new RegistrationOwnAnswer()], [$pair => new RegistrationOwnAnswer('Corner Club')]);
        self::assertNull($name());
        self::assertSame($told, $this->number('SELECT COUNT(*) FROM notification'), 'Nobody is told');
    }

    public function testARegistrationIsAskedAndARefusedOneChangesNothing(): void
    {
        $this->byRound(on: false);
        $size = $this->ask(Kind::OneOfList, new RegistrationQuestionDraft('Size', isRequired: true, options: self::options('S', 'M')));
        $dinner = $this->ask(Kind::YesNo, new RegistrationQuestionDraft('Dinner?'));
        [$small, $medium] = $this->optionIds($size);

        $this->assertMissing([$size => Refusal::MissingOrNotKnown], new JoinCompetition(self::EVENT, self::ADMIN));
        $this->assertMissing([$size => Refusal::ChooseAgain, $dinner => Refusal::ChooseAgain], $this->joining(self::ADMIN, [$size => new RegistrationOwnAnswer(optionIds: ['forged']), $dinner => new RegistrationOwnAnswer('perhaps')]));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE competition_id = '" . self::EVENT . "'"));

        $elsewhere = Uuid::uuid7()->toString();
        $this->messageBus->dispatch($this->joining(self::ADMIN, [$size => new RegistrationOwnAnswer(optionIds: [$medium]), $elsewhere => new RegistrationOwnAnswer('forged')]));
        self::assertEquals([$size => new RegistrationOwnAnswer(optionIds: [$medium])], $this->answersOf(self::ADMIN), 'What was left open is no row');

        // "I don't know yet" is a row without any content: a server of the release before reads it as not answered
        $this->messageBus->dispatch($this->joining(self::FAVORITES, [$size => new RegistrationOwnAnswer(isNotKnownYet: true), $dinner => new RegistrationOwnAnswer(isNotKnownYet: true)]));
        self::assertEquals([$size => new RegistrationOwnAnswer(isNotKnownYet: true)], $this->answersOf(self::FAVORITES), 'Only where it is offered');
        self::assertSame(['text' => null, 'option_ids' => '[]'], $this->database->fetchAssociative('SELECT text, option_ids FROM competition_registration_answer WHERE text IS NULL AND option_ids::text = ?', ['[]']));
        $this->change(self::FAVORITES, [$size => new RegistrationOwnAnswer(optionIds: [$medium])], [$size => new RegistrationOwnAnswer(isNotKnownYet: true)]);
        $this->change(self::FAVORITES, [$size => new RegistrationOwnAnswer(isNotKnownYet: true)], [$size => new RegistrationOwnAnswer(optionIds: [$medium])]);
        self::assertEquals([$size => new RegistrationOwnAnswer(isNotKnownYet: true)], $this->answersOf(self::FAVORITES));
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::FAVORITES));

        // Taken back, changed, and never against what the organiser wrote meanwhile
        $this->change(self::ADMIN, [$dinner => new RegistrationOwnAnswer('yes')], []);
        $this->change(self::ADMIN, [$dinner => new RegistrationOwnAnswer(), $size => new RegistrationOwnAnswer(optionIds: [$small])], [$dinner => new RegistrationOwnAnswer('yes'), $size => new RegistrationOwnAnswer(optionIds: [$medium])]);
        self::assertEquals([$size => new RegistrationOwnAnswer(optionIds: [$small])], $this->answersOf(self::ADMIN));
        $this->change(self::ADMIN, [$size => new RegistrationOwnAnswer(optionIds: [$medium])], [$size => new RegistrationOwnAnswer(optionIds: [$medium])]);
        self::assertEquals([$size => new RegistrationOwnAnswer(optionIds: [$small])], $this->answersOf(self::ADMIN), 'Left as their page showed it: the correction stays');
        $this->assertMissing([$size => Refusal::MissingOrNotKnown], new ChangeRegistrationAnswers(self::EVENT, self::ADMIN, new RegistrationOwnAnswers([$size => new RegistrationOwnAnswer()]), new RegistrationOwnAnswers([$size => new RegistrationOwnAnswer(optionIds: [$small])])));

        // Renamed: the answer follows. Left out: put aside when somebody chose it, else gone. An id nobody made here is a new option
        $this->messageBus->dispatch(new EditRegistrationQuestion(self::EVENT, $size, new RegistrationQuestionDraft('Size', isRequired: true, options: [new RegistrationQuestionOptionDraft('Little', $small, confirmedLabel: 'Little'), new RegistrationQuestionOptionDraft('L', 'forged')])));
        self::assertSame(['Little' => false, 'L' => false], $this->optionsLeft($size));
        self::assertNotContains('forged', $this->optionIds($size));
        $this->messageBus->dispatch(new EditRegistrationQuestion(self::EVENT, $size, new RegistrationQuestionDraft('Size', isRequired: true, options: self::options('XL', '2XL'))));
        self::assertSame(['XL' => false, '2XL' => false, 'Little' => true], $this->optionsLeft($size));
        $this->change(self::ADMIN, [$size => new RegistrationOwnAnswer(optionIds: [$small]), $dinner => new RegistrationOwnAnswer('no')], [$size => new RegistrationOwnAnswer(optionIds: [$small])]);
        $this->assertMissing([$size => Refusal::ChooseAgain], $this->joining(self::FAVORITES, [$size => new RegistrationOwnAnswer(optionIds: [$small])]));

        // Registered before a question had to be answered: nobody is locked out
        $late = $this->ask(Kind::Number, new RegistrationQuestionDraft('Boxes', isRequired: true));
        $this->change(self::ADMIN, [$late => new RegistrationOwnAnswer(), $dinner => new RegistrationOwnAnswer('yes')], [$dinner => new RegistrationOwnAnswer('no')]);
        self::assertEquals([$size => new RegistrationOwnAnswer(optionIds: [$small]), $dinner => new RegistrationOwnAnswer('yes')], $this->answersOf(self::ADMIN));

        // Put aside: not asked, not changed any more, the answers stay; deleted: they go
        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $dinner));
        $this->change(self::ADMIN, [$dinner => new RegistrationOwnAnswer()], [$dinner => new RegistrationOwnAnswer('yes')]);
        self::assertCount(2, $this->answersOf(self::ADMIN));
        $this->messageBus->dispatch(new DeleteRegistrationQuestion(self::EVENT, $dinner));
        self::assertSame([$size], array_keys($this->answersOf(self::ADMIN)));
    }

    public function testAnEventWithoutADateAsksNothingAndOneWithoutQuestionsNeverLooks(): void
    {
        $this->byRound(on: false);
        $club = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Club', isRequired: true));

        $this->eventOn('NULL');
        $this->messageBus->dispatch($this->joining(self::ADMIN, [$club => new RegistrationOwnAnswer('Riverside')]));
        self::assertSame([], $this->answersOf(self::ADMIN), 'No day to count the deleting from');

        // The flag alone decides whether anything reads the questions
        $this->eventOn(TestClock::SQL_TODAY . ' + 60');
        $this->database->executeStatement('UPDATE competition SET registration_has_own_questions = false WHERE id = ?', [self::EVENT]);
        $this->forget();
        /** @var DebugDataHolder $statements */
        $statements = self::getContainer()->get('doctrine.debug_data_holder');
        $statements->reset();
        $this->messageBus->dispatch($this->joining(self::FAVORITES, [$club => new RegistrationOwnAnswer('Riverside')]));
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::FAVORITES));
        $sql = (string) json_encode($statements->getData(), JSON_PARTIAL_OUTPUT_ON_ERROR);
        self::assertStringContainsString('INSERT INTO competition_participant ', $sql);
        self::assertDoesNotMatchRegularExpression('/(?:FROM|INTO|JOIN|UPDATE) competition_registration_/', $sql);
        self::assertSame([], $this->answersOf(self::FAVORITES));
    }

    public function testTheLastDayForChanges(): void
    {
        $this->byRound(on: false);
        $question = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Club'));
        $this->messageBus->dispatch($this->joining(self::ADMIN, [$question => new RegistrationOwnAnswer('One')]));
        $until = fn (null|string $day): int|string => $this->database->executeStatement('UPDATE competition SET registration_answers_until = ' . ($day ?? 'NULL') . ' WHERE id = ?', [self::EVENT]);
        $change = new ChangeRegistrationAnswers(self::EVENT, self::ADMIN, new RegistrationOwnAnswers([$question => new RegistrationOwnAnswer('Two')]), new RegistrationOwnAnswers([$question => new RegistrationOwnAnswer('One')]));

        $until(TestClock::SQL_TODAY . ' - 1');
        $this->forget();
        $this->assertThrows(RegistrationAnswersClosed::class, $change);
        $until(null);
        $this->eventOn(TestClock::SQL_TODAY);
        $this->assertThrows(RegistrationAnswersClosed::class, $change, 'The event has begun');
        self::assertSame('One', $this->answersOf(self::ADMIN)[$question]->text);
        $this->eventOn(TestClock::SQL_TODAY . ' + 60');
        $until(TestClock::SQL_TODAY);
        $this->forget();
        $this->messageBus->dispatch($change);
        self::assertSame('Two', $this->answersOf(self::ADMIN)[$question]->text, 'To the end of the day itself');
    }

    public function testARoundAddedLaterAsksOnlyWhatIsNewWithIt(): void
    {
        $this->byRound();
        $everybody = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Club', isRequired: true));
        $second = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Table', isRequired: true, onlyChosenRounds: true, roundIds: [self::SECOND], mayStayOpen: false));
        $both = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Both', onlyChosenRounds: true, roundIds: [self::FIRST, self::SECOND]));

        $this->assertMissing([$everybody => Refusal::MissingOrNotKnown], $this->choosing(self::ADMIN, [self::FIRST], []));
        $this->messageBus->dispatch($this->choosing(self::ADMIN, [self::FIRST], [$everybody => new RegistrationOwnAnswer('Riverside'), $second => new RegistrationOwnAnswer('forged')]));
        self::assertEquals([$everybody => new RegistrationOwnAnswer('Riverside')], $this->answersOf(self::ADMIN));

        $this->assertMissing([$second => Refusal::Missing], $this->choosing(self::ADMIN, [self::SECOND], [$second => new RegistrationOwnAnswer(isNotKnownYet: true)]));
        self::assertSame([self::FIRST], array_keys($this->roundsOf(self::ADMIN)));
        $this->messageBus->dispatch($this->choosing(self::ADMIN, [self::SECOND], [$second => new RegistrationOwnAnswer('By the window'), $both => new RegistrationOwnAnswer('asked before')]));
        self::assertEquals([$everybody => new RegistrationOwnAnswer('Riverside'), $second => new RegistrationOwnAnswer('By the window')], $this->answersOf(self::ADMIN));

        // Only "what you answered" about their rounds can be changed: the first round's person has no table to change
        $this->messageBus->dispatch($this->choosing(self::FAVORITES, [self::FIRST], [$everybody => new RegistrationOwnAnswer('Other')]));
        $this->change(self::FAVORITES, [$second => new RegistrationOwnAnswer('forged'), $both => new RegistrationOwnAnswer('Mine')], []);
        self::assertSame([$everybody, $both], array_keys($this->answersOf(self::FAVORITES)));

        // The round goes, by deleting it or to another event: the question asks nobody, never everybody
        $this->choose(self::ADMIN, [], [self::SECOND]);
        $this->messageBus->dispatch(new MoveRoundToCompetition(self::SECOND, self::EVENT, CompetitionFixture::COMPETITION_WJPC_2024, self::ADMIN));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_registration_question_round'));
        $this->messageBus->dispatch(new DeleteCompetitionRound(self::FIRST, self::EVENT));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_registration_question_round'));
    }

    /** "M" made "L" would change what people ordered: the organiser says which of the two it is */
    public function testAnOptionPeopleChoseIsRenamedOnlyOnPurpose(): void
    {
        $this->byRound(on: false);
        $size = $this->ask(Kind::OneOfList, new RegistrationQuestionDraft('Size', options: self::options('S', 'M')));
        [$small, $medium] = $this->optionIds($size);
        $chose = new RegistrationOwnAnswer(optionIds: [$medium]);
        $this->messageBus->dispatch($this->joining(self::ADMIN, [$size => $chose]));
        $edit = static fn (RegistrationQuestionOptionDraft ...$options): EditRegistrationQuestion => new EditRegistrationQuestion(self::EVENT, $size, new RegistrationQuestionDraft('Size', options: array_values($options)));
        $kept = new RegistrationQuestionOptionDraft('Small', $small);

        $this->assertProblems([Problem::ChosenOptionRenamed], $edit($kept, new RegistrationQuestionOptionDraft('L', $medium)));
        $this->assertProblems([Problem::ChosenOptionRenamed], $edit($kept, new RegistrationQuestionOptionDraft('L', $medium, confirmedLabel: 'XL')));
        // Said together with everything else that is wrong
        $this->assertProblems([Problem::OptionTwice, Problem::ChosenOptionRenamed], $edit(new RegistrationQuestionOptionDraft('L', $small), new RegistrationQuestionOptionDraft('L', $medium)));
        self::assertSame(['S' => false, 'M' => false], $this->optionsLeft($size));

        // Nobody chose the small one, and capitals are no other name
        $this->messageBus->dispatch($edit($kept, new RegistrationQuestionOptionDraft('m', $medium)));
        self::assertSame(['Small' => false, 'm' => false], $this->optionsLeft($size));
        $this->messageBus->dispatch($edit($kept, new RegistrationQuestionOptionDraft('Medium', $medium, confirmedLabel: 'Medium')));
        self::assertSame([$small, $medium], $this->optionIds($size));

        // Another thing: whoever chose it keeps it, and it comes back under its name with everybody who chose it
        $this->messageBus->dispatch($edit($kept, new RegistrationQuestionOptionDraft('L')));
        self::assertSame(['Small' => false, 'L' => false, 'Medium' => true], $this->optionsLeft($size));
        self::assertEquals([$size => $chose], $this->answersOf(self::ADMIN));
        $this->messageBus->dispatch($edit($kept, new RegistrationQuestionOptionDraft('medium')));
        self::assertSame(['Small' => false, 'medium' => false], $this->optionsLeft($size));
        self::assertSame([$small, $medium], $this->optionIds($size));

        // Only somebody who cancelled chose it: nothing to ask, but it is still what they said
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', [$this->rowOf(self::ADMIN)]);
        $this->forget();
        $this->messageBus->dispatch($edit($kept, new RegistrationQuestionOptionDraft('XL', $medium)));
        self::assertSame(['Small' => false, 'XL' => false], $this->optionsLeft($size));
        $this->messageBus->dispatch($edit($kept, new RegistrationQuestionOptionDraft('XXL')));
        self::assertSame(['Small' => false, 'XXL' => false, 'XL' => true], $this->optionsLeft($size));
    }

    /** A limit lowered below what somebody said already: theirs stays, also while it waits for the confirmation */
    public function testTheHighestNumberIsForAnswersFromNowOn(): void
    {
        $this->byRound(on: false, withoutAccount: true);
        $chairs = $this->ask(Kind::Number, new RegistrationQuestionDraft('Chairs', maxNumber: 5));
        $five = new RegistrationOwnAnswer('5');
        $this->assertMissing([$chairs => Refusal::NumberTooHigh], $this->joining(self::ADMIN, [$chairs => new RegistrationOwnAnswer('6')]));
        $this->messageBus->dispatch($this->joining(self::ADMIN, [$chairs => $five]));
        $this->messageBus->dispatch($this->request([$chairs => $five]));
        $this->assertProblems([Problem::NumberLimitOutOfRange], new EditRegistrationQuestion(self::EVENT, $chairs, new RegistrationQuestionDraft('Chairs', maxNumber: 0)));
        $this->messageBus->dispatch(new EditRegistrationQuestion(self::EVENT, $chairs, new RegistrationQuestionDraft('Chairs', maxNumber: 2)));

        $id = $this->database->fetchOne('SELECT id FROM guest_registration WHERE competition_id = ?', [self::EVENT]);
        self::assertIsString($id);
        $this->messageBus->dispatch(new ConfirmGuestRegistration(self::EVENT, $id));
        self::assertSame(['5', '5'], $this->database->fetchFirstColumn('SELECT text FROM competition_registration_answer WHERE question_id = ?', [$chairs]));

        // Sent again as it is with another answer beside it, or changed
        $other = $this->ask(Kind::YesNo, new RegistrationQuestionDraft('Dinner?'));
        $this->change(self::ADMIN, [$chairs => $five, $other => new RegistrationOwnAnswer('yes')], [$chairs => $five]);
        self::assertEquals([$chairs => $five, $other => new RegistrationOwnAnswer('yes')], $this->answersOf(self::ADMIN));
        $this->assertMissing([$chairs => Refusal::NumberTooHigh], new ChangeRegistrationAnswers(self::EVENT, self::ADMIN, new RegistrationOwnAnswers([$chairs => new RegistrationOwnAnswer('3')]), new RegistrationOwnAnswers([$chairs => $five])));
        $this->change(self::ADMIN, [$chairs => new RegistrationOwnAnswer('2')], [$chairs => $five]);
        self::assertSame('2', $this->answersOf(self::ADMIN)[$chairs]->text);
    }

    public function testWithoutAnAccountTheAnswersWaitAndNothingTheOrganiserChangesStopsTheConfirmation(): void
    {
        $this->byRound(on: false, withoutAccount: true);
        $size = $this->ask(Kind::OneOfList, new RegistrationQuestionDraft('Size', isRequired: true, options: self::options('S', 'M', 'L')));
        $gone = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Gone'));
        $people = $this->ask(Kind::People, new RegistrationQuestionDraft('Who comes along?', maxPeople: 2));
        [$small, $medium, $large] = $this->optionIds($size);

        $this->assertMissing([$size => Refusal::MissingOrNotKnown], $this->request([]));
        $answers = [$size => new RegistrationOwnAnswer(optionIds: [$medium]), $gone => new RegistrationOwnAnswer('x'), $people => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Kim', 'Sam'))];
        $this->messageBus->dispatch($this->request($answers));
        self::assertSame(0, $this->number(self::ANSWERS), 'Nothing of the event reads it before the confirmation');

        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $gone));
        $this->messageBus->dispatch(new DeleteRegistrationQuestion(self::EVENT, $gone));
        $this->messageBus->dispatch(new EditRegistrationQuestion(self::EVENT, $size, new RegistrationQuestionDraft('Size', isRequired: true, options: [new RegistrationQuestionOptionDraft('S', $small), new RegistrationQuestionOptionDraft('L', $large)])));
        $this->ask(Kind::ShortText, new RegistrationQuestionDraft('New', isRequired: true));

        $id = $this->database->fetchOne('SELECT id FROM guest_registration WHERE competition_id = ?', [self::EVENT]);
        self::assertIsString($id);
        $this->messageBus->dispatch(new ConfirmGuestRegistration(self::EVENT, $id));
        self::assertSame(1, $this->number(self::ANSWERS), 'Only what is still there');
        self::assertSame(['Kim', 'Sam'], $this->database->fetchFirstColumn('SELECT name FROM competition_registration_named_puzzler ORDER BY position'));
        self::assertSame(0, $this->number('SELECT COUNT(own_answers) FROM guest_registration'));

        $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $id));
        self::assertSame(0, $this->number(self::ANSWERS));
        self::assertSame(0, $this->number(self::NAMED));
    }

    /** A request written by the code before the questions, or before this column */
    public function testARequestWithoutAnyAnswerIsConfirmed(): void
    {
        $this->byRound(on: false, withoutAccount: true);
        $this->messageBus->dispatch($this->request([]));
        $this->ask(Kind::ShortText, new RegistrationQuestionDraft('New', isRequired: true));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM guest_registration WHERE own_answers IS NULL'));
        $id = $this->database->fetchOne('SELECT id FROM guest_registration WHERE competition_id = ?', [self::EVENT]);
        self::assertIsString($id);
        $this->messageBus->dispatch(new ConfirmGuestRegistration(self::EVENT, $id));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM competition_participant WHERE competition_id = '" . self::EVENT . "'"));
    }

    public function testTheAnswersGoWithTheRegistrationAndAlongWithThePerson(): void
    {
        $this->byRound(on: false);
        $club = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Club', isRequired: true));
        $people = $this->ask(Kind::People, new RegistrationQuestionDraft('Who?', maxPeople: 1));
        $answers = [$club => new RegistrationOwnAnswer('Riverside'), $people => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Kim'))];

        $this->messageBus->dispatch($this->joining(self::ADMIN, $answers));
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::ADMIN));
        self::assertSame(0, $this->number(self::ANSWERS));
        self::assertSame(0, $this->number(self::NAMED));

        // They find their name on the organiser's list: what the organiser wrote there wins, the rest goes along with its account
        $this->messageBus->dispatch($this->joining(self::ADMIN, $answers));
        $this->database->executeStatement('UPDATE competition_registration_named_puzzler SET player_id = ?', [self::REGULAR]);
        $this->listed('Ann Admin');
        $this->answered(self::LISTED, $club, 'By the organiser');
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::ADMIN, self::LISTED));
        self::assertEquals([$club => new RegistrationOwnAnswer('By the organiser'), $people => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Kim'))], $this->answersOf(self::ADMIN));
        self::assertSame(2, $this->number(self::ANSWERS), 'None left on the row they gave up');
        // Registering on their own instead of that name is a new registration: everything is asked, as the phone number is
        $this->assertMissing([$club => Refusal::MissingOrNotKnown], new JoinCompetition(self::EVENT, self::ADMIN));
        self::assertSame([self::REGULAR], $this->database->fetchFirstColumn('SELECT player_id FROM competition_registration_named_puzzler'));

        // Let go of the name: they were this person's
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::ADMIN));
        self::assertSame(0, $this->number(self::ANSWERS));
    }

    public function testAnApprovalInTheSheetTakesTheAnswersAlong(): void
    {
        $this->byRound(on: false);
        $club = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Club'));
        $this->messageBus->dispatch($this->joining(self::FAVORITES, [$club => new RegistrationOwnAnswer('Riverside')]));
        $this->listed('Fay Favorite');
        // Not known yet on the row that stays: what the person said wins over it
        $this->answered(self::LISTED, $club, null);
        $this->asksForTheRow('claim');
        $this->sheet(SheetChange::player(self::LISTED, null, self::FAVORITES));

        self::assertSame([self::LISTED], $this->database->fetchFirstColumn('SELECT participant_id FROM competition_registration_answer'));
        self::assertSame('Riverside', $this->database->fetchOne('SELECT text FROM competition_registration_answer'));
    }

    public function testARowGivenToAnotherPersonHoldsTheirAnswersAndNoneOfTheFormerOne(): void
    {
        $this->byRound(on: false);
        $club = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Club'));
        $people = $this->ask(Kind::People, new RegistrationQuestionDraft('Who?', maxPeople: 2));
        $diet = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Diet'));
        $this->messageBus->dispatch($this->joining(self::FAVORITES, [$club => new RegistrationOwnAnswer('Theirs'), $people => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Kim', 'Sam'))]));
        $this->listed('Fay Favorite', player: self::REGULAR);
        $this->answered(self::LISTED, $club, 'Of the wrong person');
        $this->answered(self::LISTED, $people, null, ['Lee' => self::ADMIN]);
        $this->answered(self::LISTED, $diet, 'Also of the wrong person');

        $this->asksForTheRow('dispute');
        $this->sheet(SheetChange::player(self::LISTED, self::REGULAR, self::FAVORITES));

        self::assertSame(self::FAVORITES, $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = ?', [self::LISTED]));
        self::assertSame([$club => 'Theirs', $people => null], $this->database->fetchAllKeyValue('SELECT question_id, text FROM competition_registration_answer WHERE participant_id = ? ORDER BY question_id', [self::LISTED]));
        self::assertSame(2, $this->number(self::ANSWERS));
        self::assertSame(['Kim' => null, 'Sam' => null], $this->database->fetchAllKeyValue('SELECT name, player_id FROM competition_registration_named_puzzler ORDER BY position'));
    }

    public function testTheAnswersGoSixtyDaysAfterTheEventAndWithTheAccount(): void
    {
        $this->byRound(on: false);
        $club = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Club'));
        $people = $this->ask(Kind::People, new RegistrationQuestionDraft('Who?', maxPeople: 3));
        $answers = [$club => new RegistrationOwnAnswer('Riverside'), $people => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed('Kim'))];
        $this->messageBus->dispatch($this->joining(self::ADMIN, $answers));
        $this->database->executeStatement('UPDATE competition_participant SET email = NULL, phone = NULL WHERE competition_id = ?', [self::EVENT]);

        $this->eventOn(TestClock::SQL_TODAY . ' - 59');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(2, $this->number(self::ANSWERS));
        $this->eventOn(TestClock::SQL_TODAY . ' - 62');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $this->number(self::ANSWERS), 'An event with nothing but answers is cleaned too');
        self::assertSame(0, $this->number(self::NAMED));

        // The event lost its date: a year after the registration, never before its last round is long over
        $participant = $this->rowOf(self::ADMIN);
        $this->answered($participant, $club, 'Riverside');
        $this->eventOn('NULL');
        $registered = fn (string $ago): int|string => $this->database->executeStatement('UPDATE competition_participant SET registered_at = ' . TestClock::SQL_NOW . " - INTERVAL '$ago' WHERE id = ?", [$participant]);
        $registered('13 months');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(1, $this->number(self::ANSWERS), 'A round is still to come');
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '70 days' WHERE competition_id = ?", [self::EVENT]);
        $registered('11 months');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(1, $this->number(self::ANSWERS));
        $registered('13 months');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $this->number(self::ANSWERS));

        // Accounts: their own answers go, and their name where others picked them; a typed name and the rest of an answer stay
        $this->eventOn(TestClock::SQL_TODAY . ' + 60');
        $this->messageBus->dispatch($this->joining(self::FAVORITES, $answers));
        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $club));
        $this->answered($participant, $people, null, ['Fay' => self::FAVORITES]);
        $this->answered($this->newRow('Robin Reed'), $people, null, ['Fay' => self::FAVORITES, 'Typed' => null]);
        self::assertSame(4, $this->number(self::ANSWERS));
        $this->messageBus->dispatch(new DeletePlayer(self::FAVORITES));
        self::assertSame(['Typed'], $this->database->fetchFirstColumn('SELECT name FROM competition_registration_named_puzzler'));
        self::assertSame(1, $this->number(self::ANSWERS), 'Who named nobody else has given no answer');
    }

    public function testACopyTakesTheQuestionsAlongAndNothingAnybodyAnswered(): void
    {
        $this->byRound();
        $this->pairs(self::SECOND);
        $size = $this->ask(Kind::OneOfList, new RegistrationQuestionDraft('Size', options: self::options('S', 'M', 'L')));
        $pair = $this->ask(Kind::PairOrTeam, new RegistrationQuestionDraft(asksPeople: true, roundIds: [self::SECOND]));
        $aside = $this->ask(Kind::ShortText, new RegistrationQuestionDraft('Aside'));
        [$small] = $this->optionIds($size);
        $this->messageBus->dispatch($this->choosing(self::ADMIN, [self::FIRST], [$size => new RegistrationOwnAnswer(optionIds: [$small])]));
        $this->messageBus->dispatch(new EditRegistrationQuestion(self::EVENT, $size, new RegistrationQuestionDraft('Size', options: self::options('M', 'L'))));
        $this->messageBus->dispatch(new PutRegistrationQuestionAside(self::EVENT, $aside));
        $this->database->executeStatement('UPDATE competition SET registration_answers_until = date_from - 10 * INTERVAL \'1 day\' WHERE id = ?', [self::EVENT]);
        $this->forget();

        $this->change(self::ADMIN, [$size => new RegistrationOwnAnswer()], [$size => new RegistrationOwnAnswer(optionIds: [$small])]);
        $this->messageBus->dispatch(new LookAtChangedRegistrationAnswers(self::EVENT, self::ADMIN));
        $this->answered($this->rowOf(self::ADMIN), $size, null);

        $copy = Uuid::uuid7();
        $this->database->executeStatement('UPDATE player SET is_admin = true WHERE id = ?', [self::ADMIN]);
        $this->messageBus->dispatch(new DuplicateCompetition($copy, self::EVENT, self::ADMIN, dateFrom: new DateTimeImmutable('2031-06-15')));

        // Nor that anybody changed an answer, nor who looked at it
        self::assertSame([1, 1], [$this->number('SELECT COUNT(*) FROM competition_registration_change'), $this->number('SELECT COUNT(*) FROM competition_registration_look')]);
        self::assertSame(['Size', null], $this->labels($copy->toString()));
        self::assertSame('2031-06-05', $this->database->fetchOne('SELECT registration_answers_until FROM competition WHERE id = ?', [$copy->toString()]));
        self::assertTrue($this->hasQuestions($copy->toString()));
        $copied = $this->database->fetchOne("SELECT id FROM competition_registration_question WHERE competition_id = ? AND kind = 'one_of_list'", [$copy->toString()]);
        self::assertIsString($copied);
        self::assertSame(['M' => false, 'L' => false], $this->optionsLeft($copied), 'Not the option put aside');
        self::assertSame(
            [$copy->toString()],
            $this->database->fetchFirstColumn('SELECT round.competition_id FROM competition_registration_question_round asked INNER JOIN competition_round round ON round.id = asked.round_id WHERE asked.question_id <> ?', [$pair]),
        );
        self::assertSame(1, $this->number(self::ANSWERS));
    }

    private function eventOn(string $day): void
    {
        $this->database->executeStatement("UPDATE competition SET date_from = $day, date_to = NULL WHERE id = ?", [self::EVENT]);
        $this->forget();
    }

    /** The next message reads the event anew, as the next request does */
    private function forget(): void
    {
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
    }

    private function pairs(string $roundId): void
    {
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo' WHERE id = ?", [$roundId]);
        $this->forget();
    }

    private function ask(Kind $kind, RegistrationQuestionDraft $draft): string
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new AddRegistrationQuestion(self::EVENT, $id, $kind, $draft));
        $this->forget();

        return $id->toString();
    }

    /**
     * @return list<RegistrationQuestionOptionDraft>
     */
    private static function options(string ...$labels): array
    {
        return array_map(static fn (string $label): RegistrationQuestionOptionDraft => new RegistrationQuestionOptionDraft($label), array_values($labels));
    }

    /**
     * @param array<string, RegistrationOwnAnswer> $own
     */
    private function joining(string $playerId, array $own): JoinCompetition
    {
        return new JoinCompetition(self::EVENT, $playerId, answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers($own)));
    }

    /**
     * @param list<string> $rounds
     * @param array<string, RegistrationOwnAnswer> $own
     */
    private function choosing(string $playerId, array $rounds, array $own): ChooseRegistrationRounds
    {
        return new ChooseRegistrationRounds(self::EVENT, $playerId, $rounds, answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers($own)));
    }

    /**
     * @param array<string, RegistrationOwnAnswer> $own
     */
    private function request(array $own): RequestGuestRegistration
    {
        $this->forgetMailsTo('own@example.com');

        return new RequestGuestRegistration(self::EVENT, 'Robin Reed', null, 'own@example.com', 'en', answers: new RegistrationAnswers(ownAnswers: new RegistrationOwnAnswers($own)));
    }

    /**
     * @param array<string, RegistrationOwnAnswer> $own
     * @param array<string, RegistrationOwnAnswer> $shown
     */
    private function change(string $playerId, array $own, array $shown): void
    {
        $this->messageBus->dispatch(new ChangeRegistrationAnswers(self::EVENT, $playerId, new RegistrationOwnAnswers($own), new RegistrationOwnAnswers($shown)));
    }

    /** The person says that the organiser's row is them */
    private function team(string $roundId, string $name, string ...$playerIds): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('competition_team', ['id' => $id, 'round_id' => $roundId, 'name' => $name]);

        foreach ($playerIds as $playerId) {
            $this->database->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE round_id = ? AND participant_id = ?', [$id, $roundId, $this->rowOf($playerId)]);
        }

        $this->forget();

        return $id;
    }

    private function asksForTheRow(string $kind): void
    {
        $this->database->insert('participant_link_request', [
            'id' => Uuid::uuid7()->toString(), 'competition_id' => self::EVENT, 'participant_id' => self::LISTED, 'player_id' => self::FAVORITES,
            'status' => 'pending', 'kind' => $kind, 'player_name' => 'Fay', 'player_code' => 'fay', 'releases_own_registration' => 'false',
            'created_at' => $this->now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function newRow(string $name): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('competition_participant', ['id' => $id, 'competition_id' => self::EVENT, 'name' => $name, 'source' => 'imported']);

        return $id;
    }

    /**
     * @param array<string, null|string> $people name => the account it was picked from
     */
    private function answered(string $participantId, string $questionId, null|string $text, array $people = []): void
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('competition_registration_answer', ['id' => $id, 'question_id' => $questionId, 'participant_id' => $participantId, 'text' => $text, 'answered_at' => $this->now()->format('Y-m-d H:i:s')]);

        foreach (array_keys($people) as $position => $name) {
            $this->database->insert('competition_registration_named_puzzler', ['id' => Uuid::uuid7()->toString(), 'answer_id' => $id, 'position' => $position, 'name' => $name, 'player_id' => $people[$name]]);
        }

        $this->forget();
    }

    /**
     * @return array<string, null|string> name => player id
     */
    private function accountsBehind(string $questionId): array
    {
        /** @var array<string, null|string> $accounts */
        $accounts = $this->database->fetchAllKeyValue('SELECT named.name, named.player_id FROM competition_registration_named_puzzler named INNER JOIN competition_registration_answer answer ON answer.id = named.answer_id WHERE answer.question_id = ? ORDER BY named.position', [$questionId]);

        return $accounts;
    }

    /**
     * @return array<string, RegistrationOwnAnswer> question id => answer, in the order of the questions
     */
    private function answersOf(string $playerId): array
    {
        $answers = [];

        foreach ($this->database->fetchAllAssociative('SELECT answer.id, answer.question_id, answer.text, answer.option_ids FROM competition_registration_answer answer INNER JOIN competition_registration_question question ON question.id = answer.question_id WHERE answer.participant_id = ? ORDER BY question.position', [$this->rowOf($playerId)]) as $row) {
            /** @var array{id: string, question_id: string, text: null|string, option_ids: string} $row */
            /** @var list<string> $options */
            $options = json_decode($row['option_ids'], true);
            /** @var list<string> $people */
            $people = $this->database->fetchFirstColumn('SELECT name FROM competition_registration_named_puzzler WHERE answer_id = ? ORDER BY position', [$row['id']]);
            $answer = new RegistrationOwnAnswer($row['text'] ?? '', $options, RegistrationNamedPerson::typed(...$people));
            $answers[$row['question_id']] = $answer->isOpen() ? new RegistrationOwnAnswer(isNotKnownYet: true) : $answer;
        }

        return $answers;
    }

    /**
     * @return list<mixed> of the questions that are asked
     */
    private function labels(string $competitionId = self::EVENT): array
    {
        return $this->database->fetchFirstColumn('SELECT label FROM competition_registration_question WHERE competition_id = ? AND put_aside_at IS NULL ORDER BY position', [$competitionId]);
    }

    /**
     * @return array<string, bool> label => put aside
     */
    private function optionsLeft(string $questionId): array
    {
        return array_column($this->storedOptions($questionId), 'aside', 'label');
    }

    /**
     * @return list<string>
     */
    private function optionIds(string $questionId): array
    {
        return array_column($this->storedOptions($questionId), 'id');
    }

    /**
     * @return list<array{id: string, label: string, aside: bool}>
     */
    private function storedOptions(string $questionId): array
    {
        $stored = $this->database->fetchOne('SELECT options FROM competition_registration_question WHERE id = ?', [$questionId]);
        self::assertIsString($stored);
        /** @var list<array{id: string, label: string, aside: bool}> $options */
        $options = json_decode($stored, true);

        return $options;
    }

    private function hasQuestions(string $competitionId = self::EVENT): bool
    {
        return $this->database->fetchOne('SELECT registration_has_own_questions FROM competition WHERE id = ?', [$competitionId]) === true;
    }

    private function number(string $sql): int
    {
        $count = $this->database->fetchOne($sql);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @param array<string, Refusal> $refusals
     */
    private function assertMissing(array $refusals, object $message): void
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (RegistrationAnswersMissing $missing) {
            self::assertSame([], $missing->refusals);
            self::assertEquals($refusals, $missing->ownRefusals);

            return;
        }

        self::fail('Must be refused: ' . $message::class);
    }

    /**
     * @param list<Problem> $problems
     */
    private function assertProblems(array $problems, object $message): void
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (InvalidRegistrationQuestion $invalid) {
            self::assertSame($problems, $invalid->problems);

            return;
        }

        self::fail('Must be refused: ' . $message::class);
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    private function assertThrows(string $exception, object $message, string $why = ''): void
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (\Throwable $thrown) {
            self::assertInstanceOf($exception, $thrown, $why);

            return;
        }

        self::fail('Must be refused: ' . $message::class . ' ' . $why);
    }
}
