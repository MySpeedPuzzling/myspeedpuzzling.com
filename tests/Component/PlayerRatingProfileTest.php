<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\MspRatingCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The owner's MSP Rating card before the first rating: a reached condition has its tick and the number alone (never
 * "51 / 50"), an open one says how much is needed
 */
final class PlayerRatingProfileTest extends WebTestCase
{
    public function testAReachedConditionHasItsNumberAlone(): void
    {
        $browser = self::createClient();
        $me = PlayerFixture::PLAYER_WITH_STRIPE;
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :me', ['me' => $me]);
        $database->executeStatement(
            "WITH copies AS (INSERT INTO puzzle SELECT (json_populate_record(p, json_build_object('id', gen_uuid_v7(), 'ean', null, 'identification_number', null))).* FROM puzzle p, generate_series(1, :count) WHERE p.id = :source RETURNING id)
             INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)
             SELECT gen_uuid_v7(), :me, copies.id, 3600, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ", true, false, false, false, 1, 'solo' FROM copies",
            ['me' => $me, 'source' => PuzzleFixture::PUZZLE_500_01, 'count' => MspRatingCalculator::MINIMUM_TOTAL_SOLVES + 1],
        );

        TestingLogin::asPlayer($browser, $me);
        $card = $browser->request('GET', '/en/player-statistics/' . $me)->filter('[data-live-name-value="PlayerRatingProfile"]');

        self::assertResponseIsSuccessful();
        self::assertSame(['0 / 20', '51'], $card->filter('.progress-line__number')->each(static fn (Crawler $number): string => trim($number->text())));
        self::assertSame([0, 1], $card->filter('.progress-line')->each(static fn (Crawler $line): int => $line->filter('.bi-check-circle-fill')->count()));
    }
}
