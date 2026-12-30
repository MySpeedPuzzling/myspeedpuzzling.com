<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind as Kind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOption;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionPreset;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem as Problem;
use SpeedPuzzling\Web\Value\RegistrationQuestionRefusal as Refusal;
use Symfony\Component\HttpFoundation\Request;

/**
 * Every limit of the organiser's own questions (docs/features/competitions-management/registration.md "Own questions"), also
 * against what no form of ours would send
 */
final class RegistrationQuestionTest extends TestCase
{
    private const string ID = '018d0050-0000-7000-8000-0000000000a1';

    #[DataProvider('provideAnswers')]
    public function testAnAnswerIsReadByTheRulesOfItsKind(Kind $kind, RegistrationOwnAnswer $sent, RegistrationOwnAnswer|Refusal $expected): void
    {
        self::assertEquals($expected, self::question($kind)->read($sent));
    }

    /**
     * @return iterable<string, array{Kind, RegistrationOwnAnswer, RegistrationOwnAnswer|Refusal}>
     */
    public static function provideAnswers(): iterable
    {
        $text = static fn (string $text): RegistrationOwnAnswer => new RegistrationOwnAnswer($text);
        $options = static fn (string ...$ids): RegistrationOwnAnswer => new RegistrationOwnAnswer(optionIds: array_values($ids));
        $people = static fn (string ...$names): RegistrationOwnAnswer => new RegistrationOwnAnswer(people: RegistrationNamedPerson::typed(...$names));

        yield 'one line' => [Kind::ShortText, $text("  Edge \n  Pieces "), $text('Edge Pieces')];
        yield 'only spaces are no answer' => [Kind::ShortText, $text(" \t\u{3000} "), $text('')];
        yield 'the longest line' => [Kind::ShortText, $text(str_repeat('ř', 150)), $text(str_repeat('ř', 150))];
        yield 'one letter more' => [Kind::ShortText, $text(str_repeat('ř', 151)), Refusal::TextTooLong];
        yield 'a null byte' => [Kind::ShortText, $text("a\0b"), Refusal::TextInvalid];
        yield 'broken UTF-8' => [Kind::ShortText, $text("a\xC3"), Refusal::TextInvalid];
        yield 'lines stay' => [Kind::LongText, $text("One\r\n\r\ntwo "), $text("One\n\ntwo")];
        yield 'the longest text' => [Kind::LongText, $text(str_repeat('a', 1000)), $text(str_repeat('a', 1000))];
        yield 'a longer text' => [Kind::LongText, $text(str_repeat('a', 1001)), Refusal::TextTooLong];
        yield 'nought' => [Kind::Number, $text('0'), $text('0')];
        yield 'a number written anyhow' => [Kind::Number, $text(' 0１ 200 '), $text('1200')];
        yield 'the highest number' => [Kind::Number, $text('999999'), $text('999999')];
        yield 'too high' => [Kind::Number, $text('1000000'), Refusal::NumberInvalid];
        yield 'above every limit, however many digits' => [Kind::Number, $text(str_repeat('9', 40)), Refusal::NumberInvalid];
        yield 'below nought' => [Kind::Number, $text('-1'), Refusal::NumberInvalid];
        yield 'a part' => [Kind::Number, $text('1.5'), Refusal::NumberInvalid];
        yield 'no number' => [Kind::Number, $text('two'), Refusal::NumberInvalid];
        yield 'yes' => [Kind::YesNo, $text('yes'), $text('yes')];
        yield 'no is an answer' => [Kind::YesNo, $text('no'), $text('no')];
        yield 'neither' => [Kind::YesNo, $text('maybe'), Refusal::ChooseAgain];
        yield 'one of the list' => [Kind::OneOfList, $options('m'), $options('m')];
        yield 'two where one is asked' => [Kind::OneOfList, $options('s', 'm'), Refusal::ChooseAgain];
        yield 'not on the list' => [Kind::OneOfList, $options('xxl'), Refusal::ChooseAgain];
        yield 'not offered any more' => [Kind::OneOfList, $options('old'), Refusal::ChooseAgain];
        yield 'several, in the order of the list, each once' => [Kind::SeveralOfList, $options('m', 's', 'm'), $options('s', 'm')];
        yield 'one of several is gone' => [Kind::SeveralOfList, $options('s', 'old'), Refusal::ChooseAgain];
        yield 'names' => [Kind::People, $people(' Kim  Reed ', 'Sam'), $people('Kim Reed', 'Sam')];
        yield 'one name too many' => [Kind::People, $people('A', 'B', 'C'), Refusal::TooManyPeople];
        yield 'a name nobody has' => [Kind::People, $people(str_repeat('a', 101)), Refusal::PersonNameTooLong];
        yield 'a team' => [Kind::PairOrTeam, new RegistrationOwnAnswer('Edge Pieces', people: RegistrationNamedPerson::typed('Kim')), new RegistrationOwnAnswer('Edge Pieces', people: RegistrationNamedPerson::typed('Kim'))];
        yield 'a part the kind does not ask' => [Kind::YesNo, new RegistrationOwnAnswer('yes', ['m'], RegistrationNamedPerson::typed('Kim')), $text('yes')];
    }

    public function testAnOptionPutAsideStaysWithWhoChoseItBefore(): void
    {
        $question = self::question(Kind::OneOfList);
        self::assertEquals(new RegistrationOwnAnswer(optionIds: ['old']), $question->read(new RegistrationOwnAnswer(optionIds: ['old']), new RegistrationOwnAnswer(optionIds: ['old'])));
        self::assertSame(['s', 'm'], array_column($question->offeredOptions(), 'id'));
        self::assertEquals(new RegistrationOwnAnswer(optionIds: ['old']), $question->whatIsLeftOf(new RegistrationOwnAnswer(optionIds: ['deleted', 'old'])));
    }

    /** The organiser says how many: a number above it is refused, one that was there before the limit stays with whoever gave it */
    public function testANumberIsNotAboveTheOrganisersLimit(): void
    {
        $question = self::question(Kind::Number, maxNumber: 4);
        $five = new RegistrationOwnAnswer('5');
        self::assertEquals(new RegistrationOwnAnswer('4'), $question->read(new RegistrationOwnAnswer('4')));
        self::assertSame(Refusal::NumberTooHigh, $question->read($five));
        self::assertEquals($five, $question->read(new RegistrationOwnAnswer(' 05 '), $five));
        self::assertSame(Refusal::NumberTooHigh, $question->read(new RegistrationOwnAnswer('6'), $five));
        self::assertEquals($five, $question->whatIsLeftOf($five), 'Given before somebody confirmed their address: never lost');
        self::assertTrue($question->isAboveTheLimit($five));
        self::assertFalse($question->isAboveTheLimit(new RegistrationOwnAnswer('4')));
        self::assertFalse($question->isAboveTheLimit(new RegistrationOwnAnswer()));
        self::assertFalse(self::question(Kind::Number)->isAboveTheLimit(new RegistrationOwnAnswer('999999')));
    }

    public function testOtherCapitalsOrSpacesAreNoOtherName(): void
    {
        $option = new RegistrationQuestionOption('m', 'With meat');
        self::assertSame([false, false, false, true, true], array_map($option->isRenamedBy(...), ['With meat', 'with  MEAT', 'Withmeat', 'Without meat', 'With méat']));
    }

    /** Three states that must never look the same: not answered, not known yet, answered */
    public function testNotKnownYetIsAnAnswerWithoutContent(): void
    {
        $sent = new RegistrationOwnAnswer(isNotKnownYet: true);
        $question = self::question(Kind::ShortText, isRequired: true);
        self::assertTrue($question->offersNotKnownYet(choosesRounds: false));
        self::assertSame(Refusal::MissingOrNotKnown, $question->refusalOfNoAnswer(choosesRounds: false));
        self::assertEquals($sent, $question->read($sent));
        self::assertEquals(new RegistrationOwnAnswer('Kim'), $question->read(new RegistrationOwnAnswer(' Kim', isNotKnownYet: true)), 'Whoever wrote something knows');
        self::assertSame(Refusal::TextTooLong, $question->read(new RegistrationOwnAnswer(str_repeat('a', 151), isNotKnownYet: true)));
        self::assertEquals($sent, $question->whatIsLeftOf($sent));

        // Needed at once, whatever a forged form says. One that may be left empty needs no such answer
        $atOnce = self::question(Kind::ShortText, isRequired: true, mayStayOpen: false);
        self::assertFalse($atOnce->offersNotKnownYet(choosesRounds: false));
        self::assertEquals(new RegistrationOwnAnswer(), $atOnce->read($sent));
        self::assertSame(Refusal::Missing, $atOnce->refusalOfNoAnswer(choosesRounds: false));
        $optional = self::question(Kind::ShortText);
        self::assertFalse($optional->offersNotKnownYet(choosesRounds: false));
        self::assertNull($optional->refusalOfNoAnswer(choosesRounds: false));

        self::assertSame([[true, true], [false, true], [false, false]], array_map(
            static fn (RegistrationOwnAnswer $answer): array => [$answer->isEmpty(), $answer->isOpen()],
            [new RegistrationOwnAnswer(), $sent, new RegistrationOwnAnswer('Kim')],
        ));
        self::assertFalse($sent->equals(new RegistrationOwnAnswer()));

        // As it waits for a confirmation, and in the form that is kept
        $answers = new RegistrationOwnAnswers([self::ID => $sent]);
        self::assertEquals($answers, RegistrationOwnAnswers::fromStored($answers->toStored()));
        self::assertEquals($answers, $answers->cut());
        self::assertEquals($answers, RegistrationOwnAnswers::fromRequest(new Request(request: ['own' => [self::ID => ['asked' => '1', 'unknown' => '1']]])));
    }

    public function testWhomItIsAboutAndWhoHasToAnswer(): void
    {
        $everybody = self::question(Kind::ShortText, isRequired: true);
        self::assertTrue($everybody->isAbout([], choosesRounds: false));
        self::assertTrue($everybody->hasToBeAnswered(choosesRounds: false));

        $some = self::question(Kind::ShortText, isRequired: true, roundIds: ['r1', 'r2']);
        self::assertTrue($some->isAbout(['r2', 'r3'], choosesRounds: true));
        self::assertFalse($some->isAbout(['r3'], choosesRounds: true));
        self::assertTrue($some->hasToBeAnswered(choosesRounds: true));
        self::assertTrue($some->isAbout([], choosesRounds: false), 'Nobody says which rounds they play: everybody meets it');
        self::assertFalse($some->hasToBeAnswered(choosesRounds: false), '... and nobody is locked out by it');

        $noRoundLeft = self::question(Kind::ShortText, roundIds: []);
        self::assertFalse($noRoundLeft->isAbout(['r1'], choosesRounds: true), 'Never everybody');
        self::assertFalse($noRoundLeft->isAbout([], choosesRounds: false));

        self::assertFalse(self::question(Kind::PairOrTeam, isRequired: true, roundIds: ['r1'])->hasToBeAnswered(choosesRounds: true), 'Whoever still looks for a partner could not register');
    }

    #[DataProvider('provideDrafts')]
    public function testTheOrganiserIsToldEverythingAtOnce(Kind $kind, RegistrationQuestionDraft $draft, Problem ...$problems): void
    {
        self::assertSame(array_values($problems), $draft->problems($kind, null, ['solo' => false, 'pairs' => true, 'teams' => true]));
    }

    /**
     * @return iterable<string, array{0: Kind, 1: RegistrationQuestionDraft, 2?: Problem, 3?: Problem, 4?: Problem}>
     */
    public static function provideDrafts(): iterable
    {
        $list = static fn (string ...$labels): array => array_map(static fn (string $label): RegistrationQuestionOptionDraft => new RegistrationQuestionOptionDraft($label), array_values($labels));

        yield 'the longest words' => [Kind::ShortText, new RegistrationQuestionDraft(str_repeat('a', 120), str_repeat('a', 300))];
        yield 'longer' => [Kind::ShortText, new RegistrationQuestionDraft(str_repeat('a', 121), str_repeat('a', 301)), Problem::LabelTooLong, Problem::HelpTooLong];
        yield 'no words' => [Kind::ShortText, new RegistrationQuestionDraft('  '), Problem::LabelMissing];
        yield 'a null byte' => [Kind::ShortText, new RegistrationQuestionDraft("a\0b"), Problem::TextInvalid];
        yield 'broken UTF-8 in an option' => [Kind::OneOfList, new RegistrationQuestionDraft('Q', options: $list('a', "b\xC3")), Problem::TextInvalid];
        yield 'empty options do not count' => [Kind::OneOfList, new RegistrationQuestionDraft('Q', options: $list('Fish', ' ', '')), Problem::TooFewOptions];
        yield 'twenty options' => [Kind::OneOfList, new RegistrationQuestionDraft('Q', options: $list(...array_map(strval(...), range(1, 20))))];
        yield 'one more' => [Kind::OneOfList, new RegistrationQuestionDraft('Q', options: $list(...array_map(strval(...), range(1, 21)))), Problem::TooManyOptions];
        yield 'long and twice' => [Kind::SeveralOfList, new RegistrationQuestionDraft('Q', options: $list(str_repeat('a', 51), 'Fish', 'fish ')), Problem::OptionTooLong, Problem::OptionTwice];
        yield 'the highest limit' => [Kind::Number, new RegistrationQuestionDraft('Q', maxNumber: 999_999)];
        yield 'a limit nobody can reach' => [Kind::Number, new RegistrationQuestionDraft('Q', maxNumber: 1_000_000), Problem::NumberLimitOutOfRange];
        yield 'a limit that takes only nought' => [Kind::Number, new RegistrationQuestionDraft('Q', maxNumber: 0), Problem::NumberLimitOutOfRange];
        yield 'a limit left behind by another kind' => [Kind::ShortText, new RegistrationQuestionDraft('Q', maxNumber: 0)];
        yield 'ten people' => [Kind::People, new RegistrationQuestionDraft('Q', maxPeople: 10)];
        yield 'eleven' => [Kind::People, new RegistrationQuestionDraft('Q', maxPeople: 11), Problem::PeopleOutOfRange];
        yield 'nobody' => [Kind::People, new RegistrationQuestionDraft('Q', maxPeople: 0), Problem::PeopleOutOfRange];
        yield 'some rounds, none chosen' => [Kind::ShortText, new RegistrationQuestionDraft('Q', onlyChosenRounds: true), Problem::NoRound];
        yield 'a round of another event' => [Kind::ShortText, new RegistrationQuestionDraft('Q', onlyChosenRounds: true, roundIds: ['solo', 'elsewhere']), Problem::WrongRound];
        yield 'a pair' => [Kind::PairOrTeam, new RegistrationQuestionDraft(asksPeople: true, roundIds: ['pairs'])];
        yield 'pairs and teams in one question' => [Kind::PairOrTeam, new RegistrationQuestionDraft(asksPeople: true, roundIds: ['pairs', 'teams']), Problem::OneRoundOnly];
        yield 'a pair in a solo round, and it has to be answered' => [Kind::PairOrTeam, new RegistrationQuestionDraft(isRequired: true, asksPeople: true, roundIds: ['solo']), Problem::NeverHasToBeAnswered, Problem::WrongRound];
        yield 'a pair without a round that asks nothing' => [Kind::PairOrTeam, new RegistrationQuestionDraft(), Problem::AsksNothing, Problem::NoRound];
    }

    public function testAReadyMadeQuestionBringsItsWordsAndItsKind(): void
    {
        $sizes = new RegistrationQuestionDraft(options: array_map(static fn (string $size): RegistrationQuestionOptionDraft => new RegistrationQuestionOptionDraft($size), RegistrationQuestionPreset::ShirtSize->options()));
        self::assertSame([], $sizes->problems(Kind::OneOfList, RegistrationQuestionPreset::ShirtSize, []));
        self::assertSame([Problem::WrongPreset], $sizes->problems(Kind::ShortText, RegistrationQuestionPreset::ShirtSize, []));
    }

    public function testAForgedRequestIsReadToTheLimitAndNeverBreaks(): void
    {
        $answers = RegistrationAnswers::fromRequest(new Request(request: ['own' => [
            'no-uuid' => ['text' => 'x'],
            strtoupper(self::ID) => ['text' => ['nested'], 'options' => 'm', 'people' => [...array_fill(0, 500, 'Kim'), ['nested']]],
            '018d0050-0000-7000-8000-0000000000a2' => 'text',
            '018d0050-0000-7000-8000-0000000000a3' => [],
        ]]))->ownAnswers;

        self::assertSame([self::ID, '018d0050-0000-7000-8000-0000000000a3'], array_keys($answers->byQuestion));
        self::assertSame('', $answers->to(self::ID)->text);
        self::assertSame([], $answers->to(self::ID)->optionIds);
        self::assertCount(RegistrationQuestion::MAX_PEOPLE + 1, $answers->to(self::ID)->people, 'One more than allowed: refused, not cut off');
        self::assertSame(Refusal::TooManyPeople, self::question(Kind::People, maxPeople: RegistrationQuestion::MAX_PEOPLE)->read($answers->to(self::ID)));
        self::assertTrue($answers->has('018d0050-0000-7000-8000-0000000000a3'), 'Asked and left open');
        self::assertFalse($answers->has('018d0050-0000-7000-8000-0000000000a4'));

        $many = [];

        for ($i = 100; $i < 300; $i++) {
            $many['018d0050-0000-7000-8000-000000000' . $i] = ['text' => 'x'];
        }

        self::assertCount(RegistrationQuestion::MAX_KEPT, RegistrationOwnAnswers::fromRequest(new Request(request: ['own' => $many]))->byQuestion);
    }

    public function testWhatIsKeptIsReadBackAndRubbishIsNoAnswer(): void
    {
        $answers = new RegistrationOwnAnswers([self::ID => new RegistrationOwnAnswer('Edge Pieces', ['m'], RegistrationNamedPerson::typed('Kim')), 'open' => new RegistrationOwnAnswer()]);
        self::assertEquals(new RegistrationOwnAnswers([self::ID => $answers->to(self::ID)]), RegistrationOwnAnswers::fromStored($answers->toStored()));
        self::assertNull(new RegistrationOwnAnswers(['open' => new RegistrationOwnAnswer()])->toStored(), 'No answer is nothing to keep');
        self::assertEquals(new RegistrationOwnAnswers([self::ID => new RegistrationOwnAnswer()]), RegistrationOwnAnswers::fromStored([self::ID => ['text' => 5, 'options' => [1], 'people' => null], 'x' => 'y', 7 => []]));
        self::assertEquals(new RegistrationOwnAnswers(), RegistrationOwnAnswers::fromStored(null));
    }

    /**
     * @param null|list<string> $roundIds null = everybody
     */
    private static function question(Kind $kind, bool $isRequired = false, null|array $roundIds = null, int $maxPeople = 2, bool $mayStayOpen = true, null|int $maxNumber = null): RegistrationQuestion
    {
        return new RegistrationQuestion(
            id: self::ID,
            kind: $kind,
            label: 'Q',
            isRequired: $isRequired,
            options: [new RegistrationQuestionOption('s', 'S'), new RegistrationQuestionOption('m', 'M'), new RegistrationQuestionOption('old', 'XXS', isAside: true)],
            maxPeople: $maxPeople,
            asksTeamName: true,
            asksPeople: true,
            onlyChosenRounds: $roundIds !== null,
            roundIds: $roundIds ?? [],
            mayStayOpen: $mayStayOpen,
            maxNumber: $maxNumber,
        );
    }
}
