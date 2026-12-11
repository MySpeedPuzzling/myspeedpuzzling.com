<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\CustomFieldType;
use SpeedPuzzling\Web\Value\OwnFieldCondition;
use SpeedPuzzling\Web\Value\OwnFieldFilter;

/**
 * The grammar of `f[<field id>]=<spec>` (docs/features/own-field-filters.md "The address carries no value text").
 */
final class OwnFieldFilterTest extends TestCase
{
    private const string FIELD = '0193a8a9-3be8-7386-bf9d-f3d2e79c0a46';
    private const string CODE = 'cAbCdEfGh_1';

    /**
     * @return iterable<string, array{mixed, null|string}>
     */
    public static function specs(): iterable
    {
        yield 'filled' => ['set', 'set'];
        yield 'not filled' => ['none', 'none'];
        yield 'tokens in canonical order' => ['none,' . self::CODE . ',3,y', 'y,3,' . self::CODE . ',none'];
        yield 'a token twice is once' => ['3,3', '3'];
        yield 'unknown tokens are dropped' => ['3,Bought,7,c123', '3'];
        yield 'nothing valid is no filter' => ['Bought', null];
        yield 'a number range' => ['1~12.5', '1~12.5'];
        yield 'an open range' => ['~5', '~5'];
        yield 'the other way round is the same range' => ['10~2', '2~10'];
        yield 'a day range' => ['2026-01-01~2026-12-31', '2026-01-01~2026-12-31'];
        yield 'a day that does not exist is no bound' => ['2026-02-30~', null];
        yield 'a number and a day make no range' => ['5~2026-01-01', null];
        yield 'an empty range is no filter' => ['~', null];
        yield 'the form\'s two inputs' => [['from' => '3,5', 'to' => ''], '3.5~'];
        yield 'check boxes' => [['3', 'y'], 'y,3'];
        yield 'an empty string' => ['', null];
        yield 'not a string' => [['from' => ['x']], null];
    }

    #[DataProvider('specs')]
    public function testTheSpecOfAField(mixed $input, null|string $expected): void
    {
        self::assertSame($expected, OwnFieldCondition::fromInput($input)?->spec());
    }

    public function testOnlyFieldIdsAreKeysAndTheQueryIsFlat(): void
    {
        $filter = OwnFieldFilter::fromUserInput([
            strtoupper(self::FIELD) => '3',
            'not-a-uuid' => '3',
            0 => '3',
        ]);

        self::assertSame(['f[' . self::FIELD . ']' => '3'], $filter->query());
        self::assertTrue(OwnFieldFilter::fromUserInput('3')->isEmpty());
        self::assertTrue(OwnFieldFilter::fromUserInput(null)->isEmpty());
    }

    public function testTappingAChipAddsOrTakesAway(): void
    {
        $condition = OwnFieldCondition::toggled(null, '3');
        self::assertSame('3', $condition?->spec());

        $condition = OwnFieldCondition::toggled($condition, 'none');
        self::assertSame('3,none', $condition?->spec());

        $condition = OwnFieldCondition::toggled($condition, '3');
        self::assertSame('none', $condition?->spec());
        self::assertNull(OwnFieldCondition::toggled($condition, 'none'));
    }

    public function testWhatFitsWhichType(): void
    {
        $tokens = OwnFieldCondition::fromInput('y,3,' . self::CODE . ',none');
        self::assertNotNull($tokens);

        self::assertSame('y,none', $tokens->fits(CustomFieldType::YesNo, [])?->spec());
        self::assertSame('3,none', $tokens->fits(CustomFieldType::Rating, [])?->spec());
        self::assertSame(self::CODE . ',none', $tokens->fits(CustomFieldType::Choice, [self::CODE])?->spec());
        // A code that is none of the player's values is dropped
        self::assertSame('none', $tokens->fits(CustomFieldType::Tags, ['cOther00000'])?->spec());
        self::assertNull($tokens->fits(CustomFieldType::Text, []));

        $numbers = OwnFieldCondition::fromInput('1~5');
        $days = OwnFieldCondition::fromInput('2026-01-01~');
        self::assertNotNull($numbers);
        self::assertNotNull($days);
        self::assertSame('1~5', $numbers->fits(CustomFieldType::Number, [])?->spec());
        self::assertNull($numbers->fits(CustomFieldType::Date, []));
        self::assertSame('2026-01-01~', $days->fits(CustomFieldType::Date, [])?->spec());
        self::assertNull($days->fits(CustomFieldType::Number, []));
        self::assertNull($numbers->fits(CustomFieldType::Choice, [self::CODE]));

        // Filled / not filled fits every type
        foreach (CustomFieldType::cases() as $type) {
            self::assertSame('set', OwnFieldCondition::filled()->fits($type, [])?->spec());
        }
    }
}
