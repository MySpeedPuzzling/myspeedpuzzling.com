<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\MspRating;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\RatingHistory;
use SpeedPuzzling\Web\Services\MspRating\RatingHistoryChartFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RatingHistoryChartFactoryTest extends KernelTestCase
{
    public function testRatingAndReversedPlace(): void
    {
        self::bootKernel();
        /** @var RatingHistoryChartFactory $factory */
        $factory = self::getContainer()->get(RatingHistoryChartFactory::class);

        $history = RatingHistory::fromSnapshots([
            ['pieces_count' => 500, 'date' => new DateTimeImmutable('2026-10-16'), 'rating' => 0.9, 'place' => 12],
            ['pieces_count' => 500, 'date' => new DateTimeImmutable('2026-10-17'), 'rating' => 0.91, 'place' => 10],
            ['pieces_count' => 500, 'date' => new DateTimeImmutable('2026-10-18'), 'rating' => 0.89, 'place' => 9],
            ['pieces_count' => 500, 'date' => new DateTimeImmutable('2026-10-19'), 'rating' => 0.895, 'place' => null],
        ]);

        self::assertSame(9, $history->bestPlace);
        self::assertSame('2026-10-18', $history->bestPlaceOn?->format('Y-m-d'));
        self::assertSame(3, $history->daysOnLadder);
        self::assertSame(910, $history->ratingOn(new DateTimeImmutable('2026-10-17')));

        $charts = $factory->charts($history);
        self::assertNotNull($charts);
        self::assertNotNull($charts['place']);

        /** @var array{scales: array{y: array{reverse: bool}}, plugins: array{leaderboardMarkers: array{markers: list<mixed>}}} $rating */
        $rating = $charts['rating']->getOptions();
        /** @var array{scales: array{y: array{reverse: bool}}} $place */
        $place = $charts['place']->getOptions();
        /** @var array{datasets: list<array{data: list<null|int>}>} $ratingData */
        $ratingData = $charts['rating']->getData();
        /** @var array{datasets: list<array{data: list<null|int>}>} $placeData */
        $placeData = $charts['place']->getData();

        self::assertSame([900, 910, 890, 895], $ratingData['datasets'][0]['data']);
        self::assertFalse($rating['scales']['y']['reverse']);
        self::assertTrue($place['scales']['y']['reverse']);
        self::assertSame([12, 10, 9, null], $placeData['datasets'][0]['data']);
        // The 18 Oct formula change is not marked (RatingHistoryChartFactory::markers())
        self::assertSame([], $rating['plugins']['leaderboardMarkers']['markers']);

        // The rating card's: the same line without axes
        $small = $factory->charts($history, small: true);
        self::assertNotNull($small);
        self::assertNotNull($small['place']);

        foreach ([[$small['rating'], $ratingData], [$small['place'], $placeData]] as [$chart, $data]) {
            /** @var array{scales: array{x: array{display: bool}, y: array{display: bool}}} $options */
            $options = $chart->getOptions();
            /** @var array{datasets: list<array{data: list<null|int>}>} $smallData */
            $smallData = $chart->getData();
            self::assertFalse($options['scales']['x']['display']);
            self::assertFalse($options['scales']['y']['display']);
            self::assertSame($data['datasets'][0]['data'], $smallData['datasets'][0]['data']);
        }
    }

    public function testNoChartForASingleDay(): void
    {
        self::bootKernel();
        /** @var RatingHistoryChartFactory $factory */
        $factory = self::getContainer()->get(RatingHistoryChartFactory::class);

        self::assertNull($factory->charts(RatingHistory::fromSnapshots([
            ['pieces_count' => 500, 'date' => new DateTimeImmutable('2026-06-01'), 'rating' => 0.9, 'place' => 3],
        ])));
    }
}
