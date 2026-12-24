<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\PuzzlePickerCriteria;
use SpeedPuzzling\Web\Value\PuzzlePickerFilterPills;

final class PuzzlePickerFilterPillsTest extends TestCase
{
    private const string BRAND = '018d0002-0000-0000-0000-000000000001';

    private const string COLLECTION = '018d0002-0000-0000-0000-000000000002';

    public function testEveryFilterThatCanBeChosenHasItsPillWithAnAddressAndItsPlaceInTheSheet(): void
    {
        $criteria = PuzzlePickerCriteria::fromQuery([
            'collections' => [self::COLLECTION],
            'lent' => '1',
            'pieces' => ['500', '1000'],
            'brand' => [self::BRAND],
            'solved_min' => '2',
            'since' => '6',
            'since_unit' => 'm',
            'my_time' => 'fastest',
            'my_time_op' => 'gt',
            'my_time_minutes' => '45',
            'community' => 'few',
            'predicted_max' => '90',
            'difficulty' => ['3'],
            'gap' => 'slower',
            'gap_min' => '5',
            'order' => 'gap_slower',
        ], isAuthenticated: true, insightsAllowed: true, predictionsAllowed: true);

        $chosen = array_values(array_filter($this->pills($criteria), static fn (FilterPill $pill): bool => $pill->isOn));

        self::assertCount(count($criteria->activeFilters()), $chosen);
        self::assertEqualsCanonicalizing(
            ['collections', 'lent', 'pieces', 'brand', 'solved', 'since', 'my_time', 'community', 'budget', 'difficulty', 'gap', 'order'],
            array_values(array_unique(array_map(static fn (FilterPill $pill): string => $pill->key, $chosen))),
        );

        foreach ($chosen as $pill) {
            self::assertNotNull($pill->removeUrl, $pill->key);
        }
    }

    public function testAChosenBrandAndCollectionAreCalledByTheirNames(): void
    {
        $pills = $this->pills(PuzzlePickerCriteria::fromQuery(
            ['brand' => [self::BRAND], 'collections' => [self::COLLECTION]],
            isAuthenticated: true,
            insightsAllowed: true,
        ));

        $names = array_map(
            static fn (FilterPill $pill): string => $pill->label,
            array_values(array_filter($pills, static fn (FilterPill $pill): bool => $pill->isName)),
        );

        self::assertEqualsCanonicalizing(['A brand', 'A collection'], $names);
        self::assertNotContains('source', $this->keys($pills), 'The collections already say where to pick from');
    }

    public function testAGuestAndANonMemberSeeOnlyWhatTheyCanSet(): void
    {
        self::assertSame(
            ['pieces', 'brand', 'budget', 'community'],
            $this->keys($this->pills(PuzzlePickerCriteria::fromQuery([], isAuthenticated: false))),
        );
        self::assertSame(
            ['source', 'pieces', 'brand', 'budget', 'solved', 'since', 'my_time', 'community'],
            $this->keys($this->pills(PuzzlePickerCriteria::fromQuery([], isAuthenticated: true))),
        );
    }

    /**
     * @return list<FilterPill>
     */
    private function pills(PuzzlePickerCriteria $criteria): array
    {
        return PuzzlePickerFilterPills::of(
            $criteria,
            [self::BRAND => 'A brand'],
            [self::COLLECTION => 'A collection'],
            static fn (array $query): string => '/picker?' . http_build_query($query),
        );
    }

    /**
     * @param list<FilterPill> $pills
     *
     * @return list<string>
     */
    private function keys(array $pills): array
    {
        return array_map(static fn (FilterPill $pill): string => $pill->key, $pills);
    }
}
