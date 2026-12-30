<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Value\RegistrationAnswerRefusal;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestions;

final class RegistrationQuestionsTest extends TestCase
{
    #[DataProvider('provideTexts')]
    public function testOnlyATextThatIsNothingButAnAddressIsALink(string $text, null|string $url, null|string $words): void
    {
        $questions = new RegistrationQuestions($text);

        self::assertSame($url, $questions->privacyUrl());
        self::assertSame($words, $questions->privacyUrlWords());
    }

    /**
     * @return iterable<string, array{string, null|string, null|string}>
     */
    public static function provideTexts(): iterable
    {
        yield 'an address' => ['https://club.example/privacy/', 'https://club.example/privacy/', 'club.example/privacy'];
        yield 'without its scheme' => ['www.club.example/privacy', 'https://www.club.example/privacy', 'www.club.example/privacy'];
        yield 'a sentence with one' => ['Read https://club.example/privacy', null, null];
        yield 'two lines' => ["https://club.example\nhttps://other.example", null, null];
        yield 'another scheme' => ['javascript:alert(1)', null, null];
        yield 'a page in the address' => ['data:text/html,<b>x</b>', null, null];
        yield 'markup behind it' => ['https://club.example/"onclick="x', null, null];
        yield 'no host' => ['https:///privacy', null, null];
        yield 'a full stop behind it' => ['https://club.example/privacy.', null, null];
        yield 'words' => ['We keep a list.', null, null];
    }

    public function testATickIsAskedOnlyWhereThereIsSomethingToRead(): void
    {
        self::assertFalse(new RegistrationQuestions(null, true)->asksForPrivacyTick());
        self::assertFalse(new RegistrationQuestions('We keep a list.')->asksForPrivacyTick());

        $asking = new RegistrationQuestions('We keep a list.', true);
        self::assertSame([RegistrationAnswerRefusal::PrivacyNotTicked], $asking->missingIn(new RegistrationAnswers()));
        self::assertSame([], $asking->missingIn(new RegistrationAnswers(privacyTicked: true)));
        self::assertSame([], new RegistrationQuestions(null, true)->missingIn(new RegistrationAnswers()));
    }

    public function testAPhoneNumberIsAskedOnlyWhereTheOrganiserWantsOneAndTheEventHasADay(): void
    {
        $number = new RegistrationAnswers(phone: '012 345 678');
        $nonsense = new RegistrationAnswers(phone: 'call me');

        foreach ([new RegistrationQuestions(), new RegistrationQuestions(phoneQuestion: RegistrationPhoneQuestion::Required, hasEventDate: false)] as $silent) {
            self::assertFalse($silent->asksForPhone());
            self::assertFalse($silent->asksSomething());
            self::assertFalse($silent->saysSomething());
            self::assertSame([], $silent->missingIn($nonsense));
            self::assertSame('', $silent->asked($number)->phone, 'Nobody asked: nothing is kept');
        }

        $optional = new RegistrationQuestions(phoneQuestion: RegistrationPhoneQuestion::Optional);
        self::assertSame([], $optional->missingIn(new RegistrationAnswers()));
        self::assertSame([RegistrationAnswerRefusal::PhoneInvalid], $optional->missingIn($nonsense));
        self::assertSame('012 345 678', $optional->asked($number)->phoneNumber());

        $required = new RegistrationQuestions('We keep a list.', true, RegistrationPhoneQuestion::Required);
        self::assertSame([RegistrationAnswerRefusal::PhoneMissing, RegistrationAnswerRefusal::PrivacyNotTicked], $required->missingIn(new RegistrationAnswers()), 'In the order of the form');
        self::assertSame([RegistrationAnswerRefusal::PrivacyNotTicked], $required->missingIn($number));
    }

    /**
     * @param null|string|RegistrationAnswerRefusal $expected what is kept, or why nothing changes
     */
    #[DataProvider('provideChanges')]
    public function testAChangedNumber(RegistrationPhoneQuestion $question, string $typed, string $shown, null|string $current, null|string|RegistrationAnswerRefusal $expected): void
    {
        $questions = new RegistrationQuestions(phoneQuestion: $question);

        try {
            self::assertSame($expected, $questions->changedPhone($typed, $shown, $current));
        } catch (RegistrationAnswersMissing $missing) {
            self::assertSame([$expected], $missing->refusals);
        }
    }

    /**
     * @return iterable<string, array{RegistrationPhoneQuestion, string, string, null|string, null|string|RegistrationAnswerRefusal}>
     */
    public static function provideChanges(): iterable
    {
        $asked = RegistrationPhoneQuestion::Required;
        yield 'another one' => [$asked, '999 888 777', '012 345 678', '012 345 678', '999 888 777'];
        yield 'left as it was, corrected by the organiser meanwhile' => [$asked, '012 345 678', '012 345 678', '012 345 679', '012 345 679'];
        yield 'emptied though it is needed' => [$asked, '', '012 345 678', '012 345 678', RegistrationAnswerRefusal::PhoneMissing];
        yield 'never given, before the organiser asked' => [$asked, '', '', null, null];
        yield 'not a number' => [$asked, 'call me', '012 345 678', '012 345 678', RegistrationAnswerRefusal::PhoneInvalid];
        yield 'emptied where it may be' => [RegistrationPhoneQuestion::Optional, ' ', '012 345 678', '012 345 678', null];
        yield 'emptied where nobody asks any more' => [RegistrationPhoneQuestion::Off, '', '012 345 678', '012 345 678', null];
        yield 'sent to an event that asks for none' => [RegistrationPhoneQuestion::Off, '012 345 678', '', null, null];
    }
}
