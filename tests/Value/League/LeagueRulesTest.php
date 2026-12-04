<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\League;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\StandingOrder;

/**
 * LeagueRules is the stored shape only (J20): families by key, params as given - the strategies check them
 * (LeagueRulesValidatorTest).
 */
final class LeagueRulesTest extends TestCase
{
    public function testTheDefaults(): void
    {
        $rules = new LeagueRules();

        self::assertSame([
            'v' => 1,
            'scoring' => ['key' => 'total_time', 'params' => []],
            'count' => ['key' => 'best_n', 'params' => []],
            'missedWeek' => ['key' => 'not_counted', 'params' => []],
            'tieBreaks' => [],
            'sides' => ['key' => 'sum_top_equal', 'params' => []],
            'awards' => [],
            'penaltySecondsPerPiece' => 0,
            'penaliseFinishedMissing' => false,
            'order' => 'finished_rounds_first',
        ], $rules->toArray());
        self::assertEquals($rules, LeagueRules::fromArray([]));
    }

    public function testARoundTripKeepsUnknownKeysAndParams(): void
    {
        $rules = new LeagueRules(
            scoring: new LeagueRuleChoice('points_table', ['table' => [10, 5, 1]]),
            count: new LeagueRuleChoice('best_n', ['n' => 4, 'dropTiming' => 'every_week', 'minWeeks' => 2]),
            missedWeek: new LeagueRuleChoice('fixed_penalty', ['seconds' => 600]),
            tieBreaks: [new LeagueRuleChoice('best_week'), new LeagueRuleChoice('latest_week')],
            sides: new LeagueRuleChoice('a_rule_from_the_future', ['anything' => true]),
            awards: [new LeagueRuleChoice('most_improved')],
            penaltySecondsPerPiece: 10,
            penaliseFinishedMissing: true,
            order: StandingOrder::TotalOnly,
        );

        $stored = json_decode((string) json_encode($rules->toArray()), true);
        self::assertIsArray($stored);
        self::assertEquals($rules, LeagueRules::fromArray($stored));
    }

    public function testAMissingFamilyTakesItsDefault(): void
    {
        $rules = LeagueRules::fromArray(['scoring' => ['key' => 'average_time']]);

        self::assertSame('average_time', $rules->scoring->key);
        self::assertSame([], $rules->scoring->params);
        self::assertSame('best_n', $rules->count->key);
    }

    public function testWithSwapsOneFamily(): void
    {
        $rules = new LeagueRules()->withChoice(LeagueRules::SIDES, new LeagueRuleChoice('weeks_won', ['k' => 3]))->withList(LeagueRules::AWARDS, [new LeagueRuleChoice('vs_expected')]);

        self::assertSame('weeks_won', $rules->sides->key);
        self::assertSame('vs_expected', $rules->awards[0]->key);
        self::assertSame('total_time', $rules->scoring->key);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function wrongShapes(): iterable
    {
        yield 'a family that is not an object' => [['scoring' => 'total_time'], 'scoring'];
        yield 'a family without a key' => [['count' => ['params' => []]], 'count'];
        yield 'params as a list' => [['count' => ['key' => 'best_n', 'params' => [4]]], 'count'];
        yield 'tie-breaks not a list' => [['tieBreaks' => ['a' => ['key' => 'best_week']]], 'tieBreaks'];
        yield 'the same tie-break twice' => [['tieBreaks' => [['key' => 'best_week'], ['key' => 'best_week']]], 'tieBreaks'];
        yield 'too many awards' => [['awards' => array_map(static fn (int $i): array => ['key' => 'award_' . $i], range(1, 11))], 'awards'];
        yield 'penalty out of range' => [['penaltySecondsPerPiece' => 601], 'penaltySecondsPerPiece'];
        yield 'penalty as a string' => [['penaltySecondsPerPiece' => '10'], 'penaltySecondsPerPiece'];
        yield 'unknown order' => [['order' => 'fastest'], 'order'];
    }

    /**
     * @param array<mixed> $data
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wrongShapes')]
    public function testAWrongShapeIsRefused(array $data, string $field): void
    {
        try {
            LeagueRules::fromArray($data);
            self::fail('Refused expected');
        } catch (InvalidLeagueRules $exception) {
            self::assertSame($field, $exception->field);
        }
    }

    public function testParamsAreCheckedAgainstTheirSchema(): void
    {
        $schema = [
            LeagueRuleParam::int('n', null, 1, 60, nullable: true),
            LeagueRuleParam::choice('dropTiming', 'at_end', ['at_end', 'every_week']),
            LeagueRuleParam::bool('on', false),
            LeagueRuleParam::intList('table', [3, 2, 1], 0, 100, 5, nonIncreasing: true),
            LeagueRuleParam::seconds('seconds', 60, 0, 3600),
        ];

        self::assertSame(['n' => null, 'dropTiming' => 'at_end', 'on' => false, 'table' => [3, 2, 1], 'seconds' => 60], LeagueRuleParam::validateAll($schema, [], 'count'));
        self::assertSame(4, LeagueRuleParam::validateAll($schema, ['n' => 4], 'count')['n']);

        foreach ([['n' => 0], ['n' => '4'], ['dropTiming' => 'never'], ['on' => 1], ['table' => [1, 2]], ['table' => []], ['seconds' => null], ['other' => 1]] as $params) {
            try {
                LeagueRuleParam::validateAll($schema, $params, 'count');
                self::fail('Refused expected: ' . json_encode($params));
            } catch (InvalidLeagueRules $exception) {
                self::assertStringStartsWith('count', $exception->field);
            }
        }
    }
}
