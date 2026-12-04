<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeaguePublicJson;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The guest JSON names teams and people and nothing else (plan §3.4): no id but the league's, no ticket, no puzzle.
 */
final class LeaguePublicJsonTest extends KernelTestCase
{
    public function testNoIdButTheLeaguesNoTicketNoPuzzle(): void
    {
        $view = self::getContainer()->get(LeagueReader::class)->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);
        $json = json_encode(LeaguePublicJson::of($view), JSON_THROW_ON_ERROR);

        preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $json, $uuids);
        self::assertSame([LeagueFixture::LEAGUE_PAIRS], array_values(array_unique(array_map(strtolower(...), $uuids[0]))));
        self::assertStringNotContainsStringIgnoringCase('t-1001', $json);
        self::assertStringNotContainsString('"puzzleId"', $json);
        self::assertStringNotContainsString('"roundId"', $json);

        /** @var array{tables: list<array{division: null|string, rows: list<array{name: string, total: null|int, side: null|string}>}>} $data */
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Quick Corners', $data['tables'][0]['rows'][0]['name']);
        self::assertSame(13650, $data['tables'][0]['rows'][0]['total']);
        self::assertSame('South', $data['tables'][0]['rows'][0]['side']);
        self::assertSame('Competitive', $data['tables'][0]['division']);
    }
}
