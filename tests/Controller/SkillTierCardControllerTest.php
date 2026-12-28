<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What is behind the skill tier under a profile's tabs (docs/features/player-header.md "The line under the tabs")
 */
final class SkillTierCardControllerTest extends WebTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testTheCardSaysTheShareTheWeekAndTheWayOn(): void
    {
        $browser = $this->browser(self::PLAYER);
        $this->skill(self::PLAYER, 5, 87.64);
        $this->snapshot(self::PLAYER, '2026-06-14', 87.0);

        $crawler = $this->card($browser, self::PLAYER);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));

        $card = $crawler->filter('turbo-frame#player-card [data-testid="skill-tier-card"]');
        self::assertCount(1, $card);
        self::assertSame('Skill tier', trim($card->filter('#players-card-name')->text()));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $card->filter('.standing-card-note')->text(), 'Oneself needs no name');
        $words = $card->filter('.standing-card-body')->text();
        self::assertStringContainsString('Faster than 87.6% of players', $words);
        self::assertStringContainsString('Top 12.4%', $words);
        self::assertStringContainsString('from Top 13% on 14 Jun', str_replace('13.0%', '13%', $words));
        self::assertCount(1, $card->filter('.numbers-change.is-up'), 'A smaller share is better');
        self::assertCount(1, $card->filter('.progress-line'));

        $lines = $card->filter('a.players-card-line');
        self::assertSame(['_top', '_top', '_top'], $lines->extract(['data-turbo-frame']));
        self::assertSame('/en/player-statistics/' . self::PLAYER . '#how-fast', $lines->first()->attr('href'));
        self::assertStringEndsWith('#skill-tier', (string) $lines->last()->attr('href'));

        // Somebody else: whose it is
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->card($browser, self::PLAYER);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $crawler->filter('.standing-card-note')->text());
    }

    public function testDownTheSameAndNothingToCompareWith(): void
    {
        $browser = $this->browser(self::PLAYER);
        $this->skill(self::PLAYER, 5, 87.64);

        self::assertCount(0, $this->card($browser, self::PLAYER)->filter('.numbers-change'));

        $this->snapshot(self::PLAYER, '2026-06-13', 87.62);
        $crawler = $this->card($browser, self::PLAYER);
        self::assertStringContainsString('the same as on 13 Jun', $crawler->filter('.standing-card-body')->text());
        self::assertCount(0, $crawler->filter('.numbers-change.is-up, .numbers-change.is-down'));

        $this->snapshot(self::PLAYER, '2026-06-14', 89.0);
        self::assertCount(1, $this->card($browser, self::PLAYER)->filter('.numbers-change.is-down'));
    }

    public function testTheHighestTierHasNoWayOn(): void
    {
        $browser = $this->browser(self::PLAYER);
        $this->skill(self::PLAYER, 7, 99.99);

        $crawler = $this->card($browser, self::PLAYER);
        self::assertCount(0, $crawler->filter('.progress-line'));
        self::assertStringContainsString('Top 0.1%', $crawler->filter('.standing-card-body')->text());
        self::assertCount(1, $crawler->filter('.standing-next'));
    }

    public function testWithoutATierItSaysHowManyPuzzlesCount(): void
    {
        $browser = $this->browser(self::PLAYER);

        $crawler = $this->card($browser, self::PLAYER);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('0 / 10', $crawler->filter('.standing-card-body')->text());

        // Not on the leaderboard either: the way to it stands on Statistics
        $way = '/en/player-statistics/' . self::PLAYER . '#way-to-msp-rating';
        self::assertSame($way, $crawler->filter('[data-testid="tier-card-rating"]')->attr('href'));
        self::assertCount(1, $browser->request('GET', $way)->filter('#how-fast #way-to-msp-rating .progress-line')->first());
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::assertCount(0, $this->card($browser, self::PLAYER)->filter('[data-testid="tier-card-rating"]'), 'Somebody else has no way to go for you');
    }

    /**
     * One 404 for every reason, and never a name
     */
    public function testWhoeverMayNotSeeItGetsTheSameNothing(): void
    {
        $browser = $this->browser();
        $this->skill(self::PLAYER, 5, 87.64);
        $this->skill(PlayerFixture::PLAYER_PRIVATE, 5, 87.64);
        $answers = [];
        $ask = function (string $who, null|string $viewer, string $player) use ($browser, &$answers): void {
            $viewer === null ? $browser->getCookieJar()->clear() : TestingLogin::asPlayer($browser, $viewer);
            $crawler = $this->card($browser, $player);
            self::assertResponseStatusCodeSame(404, $who);
            $answers[$who] = trim($crawler->filter('turbo-frame#player-card')->text());
        };

        $ask('a guest', null, self::PLAYER);
        $ask('without a membership', PlayerFixture::PLAYER_REGULAR, self::PLAYER);
        $ask('a private player', PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE);
        $ask('nobody', PlayerFixture::PLAYER_ADMIN, '00000000-0000-0000-0000-000000000099');

        $this->database()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => self::PLAYER],
        );
        $ask('a blocked player', PlayerFixture::PLAYER_ADMIN, self::PLAYER);

        $this->database()->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => self::PLAYER]);
        $ask('out of the rankings', self::PLAYER, self::PLAYER);

        self::assertCount(1, array_unique($answers));
    }

    public function testAnAddressOpenedByItselfGoesToStatistics(): void
    {
        $browser = $this->browser();
        $browser->request('GET', '/en/skill-tier/card/' . self::PLAYER);

        self::assertResponseRedirects('/en/player-statistics/' . self::PLAYER . '#how-fast');
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));
    }

    private function browser(null|string $viewerId = null): KernelBrowser
    {
        $browser = self::createClient();
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable('2026-06-21 12:00', new DateTimeZone('UTC'))));

        if ($viewerId !== null) {
            TestingLogin::asPlayer($browser, $viewerId);
        }

        return $browser;
    }

    private function card(KernelBrowser $browser, string $playerId): Crawler
    {
        return $browser->request('GET', '/en/skill-tier/card/' . $playerId, server: ['HTTP_TURBO_FRAME' => 'player-card']);
    }

    private function skill(string $player, int $tier, float $percentile): void
    {
        $this->database()->executeStatement(
            "INSERT INTO player_skill (id, player_id, pieces_count, skill_score, skill_tier, skill_percentile, confidence, qualifying_puzzles_count, computed_at)
             VALUES (gen_random_uuid(), :player, 500, 0.8, :tier, :percentile, 'high', 12, " . TestClock::SQL_NOW . ")",
            ['player' => $player, 'tier' => $tier, 'percentile' => $percentile],
        );
    }

    private function snapshot(string $player, string $day, float $percentile): void
    {
        $this->database()->executeStatement(
            'INSERT INTO player_rating_snapshot (id, player_id, pieces_count, snapshot_date, skill_percentile, computed_at) VALUES (gen_random_uuid(), :player, 500, :day, :percentile, ' . TestClock::SQL_NOW . ')',
            ['player' => $player, 'day' => $day, 'percentile' => $percentile],
        );
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
