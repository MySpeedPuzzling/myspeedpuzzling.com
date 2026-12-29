<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\RegistrationAnswerRefusal;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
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
}
