<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\DeletedNames;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Value\ParticipantNames\DeletedName;

final class DeletedNameKeyTest extends TestCase
{
    #[DataProvider('texts')]
    public function testTheNameIsReplacedWhereItStands(string $text, string $expected): void
    {
        $keys = new DeletedNameKey('secret');

        self::assertSame($expected, $keys->finder($keys->of('Zelda Quixotine'))->replacedIn($text, 'X'));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function texts(): iterable
    {
        yield ['Zelda Quixotine', 'X'];
        yield ['ZELDA  quixotine', 'X'];
        yield ['Quixotine, Zelda', 'X'];
        yield ['Quixotine Zelda', 'X'];
        yield ['Team of Zelda Quixotine', 'Team of X'];
        yield ['Team Zelda Quixotine', 'Team X'];
        yield ['Tým Zelda Quixotine', 'Tým X'];
        yield ['Zelda Quixotine & Ben Steady', 'X & Ben Steady'];
        yield ['Ben Steady + Zelda Quixotine', 'Ben Steady + X'];
        yield ['Ben Steady and Zelda Quixotine', 'Ben Steady and X'];
        // Somebody else, or the team's own words
        yield ['Zelda Quixotine-Vale', 'Zelda Quixotine-Vale'];
        yield ['Zelda Quixotine Junior', 'Zelda Quixotine Junior'];
        yield ['Zelda', 'Zelda'];
        yield ['Team Puzzle', 'Team Puzzle'];
        yield ['Team', 'Team'];
        yield ['', ''];
    }

    public function testTheKeySaysNothingAboutTheName(): void
    {
        $key = new DeletedNameKey('secret')->of('Zelda Quixotine');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        self::assertNotSame($key, new DeletedNameKey('another secret')->of('Zelda Quixotine'));
    }

    public function testOnlyOurOwnWordsAreADeletedName(): void
    {
        self::assertTrue(DeletedName::is(DeletedName::withTag(DeletedName::newTag())));
        self::assertTrue(DeletedName::is('Hidden Puzzler 4F2A 2'));
        self::assertFalse(DeletedName::is('Hidden Puzzler'));
        self::assertFalse(DeletedName::is('Hidden Puzzler Anna'));
        self::assertFalse(DeletedName::is(null));
    }
}
