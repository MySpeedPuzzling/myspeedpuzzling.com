<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PartnerFinderFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What stands above the partner finder's rows (templates/partner_finder/_filters.html.twig) and what its script does with the
 * page the server rendered (assets/controllers/partner_finder_controller.js in jsdom, tests/partner-finder-harness.mjs).
 */
final class PartnerFinderFilterScriptTest extends WebTestCase
{
    private const string FINDER = '/en/events/' . PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN_SLUG . '/partners';

    public function testTheSwitchThePillsTheCountAndTheOrder(): void
    {
        $browser = self::createClient();
        $this->threeMoreListings();
        // The fixture's group from Germany is the fourth; the viewer's own listing stands above the list and is never filtered
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', self::FINDER);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Any', 'Sorting 1', 'Sky & gradients 2', 'Splitting the work 1'],
            $crawler->filter('[data-filter-part="strength"] label')->each(static fn (Crawler $label): string => $label->text()),
        );
        self::assertSame('status', $crawler->filter('.filter-count')->attr('role'));

        $steps = $this->steps((string) $browser->getResponse()->getContent());

        self::assertSame(['rows' => ['1', '2', '3', '4'], 'count' => '4 puzzlers', 'kind' => 'All 4', 'pills' => [], 'nothing' => null], $steps['start']);
        self::assertSame(['rows' => ['1', '3'], 'count' => '2 puzzlers', 'kind' => 'Pair 2', 'pills' => [], 'nothing' => null], $steps['pair']);
        self::assertSame(['rows' => ['1'], 'count' => '1 puzzler', 'kind' => 'Pair 2', 'pills' => ['United Kingdom'], 'nothing' => null], $steps['pairFromBritain']);
        // One filter, as "Filters" beside the pills says: the switch is no filter
        self::assertSame(['rows' => [], 'count' => 'No puzzlers', 'kind' => 'Pair 2', 'pills' => ['Germany'], 'nothing' => 'Nobody fits this filter'], $steps['pairFromGermany']);
        // The switch goes back to "All" too
        self::assertSame($steps['start'], $steps['cleared']);
        self::assertSame(['rows' => ['1', '2'], 'count' => '2 puzzlers', 'kind' => 'All 4', 'pills' => ['Good at: Sky & gradients'], 'nothing' => null], $steps['sky']);
        self::assertSame($steps['start'], $steps['skyTakenAway']);
        self::assertSame(['order' => 'Fastest first', 'rows' => ['3', '1', '2', '4']], $steps['fastest']);
    }

    public function testClosestToMySpeedIsForMembersWithATypicalTime(): void
    {
        $browser = self::createClient();
        $this->threeMoreListings();
        $closest = static fn (Crawler $crawler): array => array_values(array_filter(
            $crawler->filter('.filter-sort .dropdown-item')->each(static fn (Crawler $line): string => str_contains($line->text(), 'Closest') ? (string) $line->attr('data-sort') . $line->attr('data-bs-target') : ''),
        ));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['#membersExclusiveModal'], $closest($browser->request('GET', self::FINDER)));

        // A member with no typical time has no speed to be close to
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->typicalTime(PlayerFixture::PLAYER_WITH_STRIPE, null);
        self::assertSame([], $closest($browser->request('GET', self::FINDER)));

        $this->typicalTime(PlayerFixture::PLAYER_WITH_STRIPE, 3000);
        self::assertSame(['closest'], $closest($browser->request('GET', self::FINDER)));
    }

    public function testUpToThreeListingsHaveNothingAboveThem(): void
    {
        $browser = self::createClient();
        $this->listing(PlayerFixture::PLAYER_ADMIN, 1, '["pair"]', '["sorting"]');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', self::FINDER);

        self::assertCount(2, $crawler->filter('.pf-list .pf-listing'));
        self::assertCount(0, $crawler->filter('.filter-place, .seg-switch'));
    }

    /**
     * Newest first: 1 = a pair from the United Kingdom, good at skies, 2 = a team from the United States, good at skies, 3 = a pair
     * or a team from Czechia, good at sorting and the only one with a typical time
     */
    private function threeMoreListings(): void
    {
        // The viewer blocks the second one in the fixtures and would not see that listing
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM user_block');
        $this->listing(PlayerFixture::PLAYER_WITH_STRIPE, 1, '["pair"]', '["sky"]');
        $this->listing(PlayerFixture::PLAYER_PRIVATE, 2, '["team"]', '["sky"]');
        $this->listing(PlayerFixture::PLAYER_ADMIN, 3, '["pair", "team"]', '["sorting"]');
        $this->typicalTime(PlayerFixture::PLAYER_WITH_FAVORITES, null);
        $this->typicalTime(PlayerFixture::PLAYER_WITH_STRIPE, null);
        $this->typicalTime(PlayerFixture::PLAYER_ADMIN, 2400);
    }

    private function listing(string $playerId, int $hoursAgo, string $lookingFor, string $strengths): void
    {
        self::getContainer()->get(Connection::class)->insert('partner_listing', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN,
            'player_id' => $playerId,
            'group_size' => 1,
            'looking_for' => $lookingFor,
            'strengths' => $strengths,
            'created_at' => TestClock::now()->modify('-' . $hoursAgo . ' hours')->format('Y-m-d H:i:s'),
            'updated_at' => TestClock::now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function typicalTime(string $playerId, null|int $seconds): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(<<<SQL
            INSERT INTO community_player_stats (player_id, median500_seconds, solved_total, pieces_total, solves7d, pieces7d, solves30d,
                solves_prev30d, solves_this_month, pieces_this_month, solves_last_month, pieces_last_month, monthly_solves, favorites_count, computed_at)
            VALUES (:playerId, :seconds, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, '[]', 0, :now)
            ON CONFLICT (player_id) DO UPDATE SET median500_seconds = EXCLUDED.median500_seconds, median1000_seconds = NULL
            SQL, ['playerId' => $playerId, 'seconds' => $seconds, 'now' => TestClock::now()->format('Y-m-d H:i:s')]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function steps(string $html): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/partner-finder-harness.mjs']);
        $process->setInput($html);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, array<string, mixed>> $steps */
        $steps = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $steps;
    }
}
