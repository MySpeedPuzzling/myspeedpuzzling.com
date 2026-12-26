<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\MonthRecap;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\MonthRecap;
use SpeedPuzzling\Web\Results\MonthRecapSolve;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapFacts;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The words of a month's pictures (docs/features/month-recap.md): whole in every language, and never a number that says
 * nothing
 */
final class MonthRecapFactsTest extends KernelTestCase
{
    public function testEveryLanguageSaysItWhole(): void
    {
        $months = [
            'en' => ['December', 'December 2026', 'DECEMBER', '1 puzzle', '8 puzzles'],
            'cs' => ['Prosinec', 'Prosinec 2026', 'PROSINEC', '1 puzzle', '8 puzzlí'],
            'de' => ['Dezember', 'Dezember 2026', 'DEZEMBER', '1 Puzzle', '8 Puzzles'],
            'es' => ['Diciembre', 'Diciembre de 2026', 'DICIEMBRE', '1 puzzle', '8 puzzles'],
            'fr' => ['Décembre', 'Décembre 2026', 'DÉCEMBRE', '1 puzzle', '8 puzzles'],
            'ja' => ['12月', '2026年12月', '12月', 'パズル1個', 'パズル8個'],
        ];

        foreach ($months as $locale => [$month, $title, $word, $one, $eight]) {
            $facts = $this->factsOf(self::recap(8), $locale);

            self::assertSame([$month, $title, $word, $eight], [$facts['month'], $facts['title'], $facts['word'], $facts['stats']['puzzles']['line']], $locale);
            self::assertSame($one, $this->factsOf(self::recap(1), $locale)['stats']['puzzles']['line'], $locale);
            self::assertCount(7, array_filter($facts['calendar']['weekdays']), $locale);
            self::assertSame('/@player1', $facts['address'], $locale);
            // Neither a key nor a placeholder left in a picture
            self::assertDoesNotMatchRegularExpression('/month_recap\.|result_picture\.|statistics\.page|%[a-z_]+%/', json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $locale);
        }
    }

    public function testOnlyWhatThereIsToTell(): void
    {
        $facts = $this->factsOf(self::recap(8), 'en');
        self::assertSame(['puzzles', 'pieces', 'hours', 'days', 'streak', 'firsts', 'bests', 'fastest', 'biggest', 'busiest', 'brands', 'people', 'relax'], array_keys($facts['stats']));
        self::assertSame(['50:00', '2'], [$facts['stats']['fastest']['value'], $facts['stats']['streak']['value']]);
        self::assertCount(4, $facts['moments']);
        self::assertSame(['50:00', true], [$facts['moments'][0]['big'], $facts['moments'][0]['time']], 'the one that goes with "My times"');
        self::assertCount(4, array_unique(array_column($facts['moments'], 'solve')), 'each beside a puzzle of its own');

        // One relaxed puzzle without a day
        $facts = $this->factsOf(new MonthRecap(new DateTimeImmutable('2026-12-01'), [self::solve(0, seconds: null, day: null)], 500, 0, 1), 'en');
        self::assertSame(['puzzles', 'pieces', 'biggest', 'relax'], array_keys($facts['stats']));
        self::assertSame([], $facts['moments']);
    }

    /**
     * 130 times the same puzzle and three others at the end of the month: those three are in
     */
    public function testARepeatedPuzzleNeverTakesTheRoomOfAnother(): void
    {
        $solves = [...array_map(static fn (int $i): MonthRecapSolve => self::solve(0, seconds: 3000, day: 1), range(1, 130)), ...array_map(static fn (int $i): MonthRecapSolve => self::solve($i, seconds: 3000, day: 28), [1, 2, 3])];
        $covers = $this->factsOf(new MonthRecap(new DateTimeImmutable('2026-12-01'), $solves, 66500, 399000, 1), 'en')['covers'];

        self::assertCount(120, $covers);
        self::assertCount(4, array_unique(array_column($covers, 'small')));
        self::assertSame([...range(0, 116), 130, 131, 132], array_column($covers, 'solve'), 'in the order of the month');
    }

    /** Never a comma between the thousands in Your month and its pictures: "18500", from 100000 "128 500" */
    public function testALongNumberIsWrittenAsEverywhereOnTheSite(): void
    {
        foreach ([18_500 => '18500', 128_500 => "128\u{a0}500"] as $pieces => $written) {
            foreach (['en', 'de'] as $locale) {
                $recap = self::recap(8);
                $stat = $this->factsOf(new MonthRecap($recap->month, $recap->solves, $pieces, $recap->seconds, $recap->brands), $locale)['stats']['pieces'];

                self::assertSame($written, $stat['value'], $locale);
                self::assertStringContainsString($written, $stat['line'], $locale);
            }
        }
    }

    /**
     * @return array{address: null|string, covers: list<array{small: string, large: string, ratio: null|float, solve: int}>, month: string, title: string, word: string, stats: array<string, array{name: string, value: string, label: string, line: string}>, calendar: array{offset: int, days: int, weekdays: list<string>}, moments: list<array{big: string, text: string, solve: int, time: bool}>, ...}
     */
    private function factsOf(MonthRecap $recap, string $locale): array
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);

        $translator->setLocale($locale);

        return self::getContainer()->get(MonthRecapFacts::class)->of($recap, self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_REGULAR), $locale);
    }

    private static function recap(int $solves): MonthRecap
    {
        $days = [1, 2, 5, 9, 9, 12, 20, 28];

        return new MonthRecap(
            new DateTimeImmutable('2026-12-01'),
            array_map(static fn (int $i): MonthRecapSolve => self::solve($i, seconds: $i === 7 ? null : 3000 + $i * 100, day: $days[$i]), range(0, $solves - 1)),
            $solves * 500,
            $solves * 3000,
            $solves > 1 ? 2 : 1,
        );
    }

    private static function solve(int $i, null|int $seconds, null|int $day): MonthRecapSolve
    {
        return new MonthRecapSolve(
            puzzle: 'Puzzle ' . $i,
            brand: 'Trefl',
            pieces: $i === 5 ? 1000 : 500,
            seconds: $seconds,
            day: $day,
            solo: $i !== 6,
            firstTry: $i % 2 === 1,
            personalBest: $i === 2,
            withoutClock: $seconds === null,
            image: 'box-' . $i . '.jpg',
            imageRatio: 1.4,
            photos: [],
        );
    }
}
