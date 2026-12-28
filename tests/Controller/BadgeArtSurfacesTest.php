<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BadgeType;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The badge pictures in the profile's achievements showcase and in the explainer modal (badge_art(),
 * public/img/badges/). The admin fixture is also a member.
 */
final class BadgeArtSurfacesTest extends WebTestCase
{
    public function testTheOwnProfileShowsTheBestMedalsInARowAndTheUnrevealedOnesInOneLine(): void
    {
        $browser = self::createClient();
        $this->earn('streak', 3, revealed: true);
        $this->earn('speed_500_pieces', 1, revealed: false);
        $this->earn('supporter', null, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-testid="way-to-achievements"]');
        // Two tiered achievements + the held Early Adopter, which counts for its holders
        $tiered = count(array_filter(BadgeType::cases(), static fn (BadgeType $type): bool => $type->isTiered()));
        self::assertSame('3 of ' . ($tiered + 1), trim($row->filter('[data-testid="achievements-of-all"]')->text()));
        self::assertCount(0, $row->filter('.ns-row-value'), 'The number stands once, under the word');
        // The row holds what is revealed: the one-off Early Adopter first, then the highest tier (Jan 2026-10-12)
        $medals = $row->filter('img.badge-art');
        self::assertCount(2, $medals);
        self::assertStringContainsString('/supporter-single.webp', (string) $medals->eq(0)->attr('src'));
        self::assertStringContainsString('/streak-t3.webp?v=', (string) $medals->eq(1)->attr('src'));

        // The owner's unrevealed badge: one call-out saying how many, leading to the reveal page - its picture is not in the page
        $reveal = $crawler->filter('[data-testid="achievements-to-reveal"]');
        self::assertCount(1, $reveal);
        self::assertSame('/en/my/achievement-reveals', $reveal->attr('href'));
        self::assertStringContainsString('1 new achievement to reveal', $reveal->text());
        self::assertStringContainsString('Reveal it', $reveal->text());
        self::assertCount(0, $crawler->filter('main img[src*="speed_500_pieces"], .container img[src*="speed_500_pieces"]'));
    }

    public function testNoCallOutWithNothingToReveal(): void
    {
        $browser = self::createClient();
        $this->earn('streak', 3, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="achievements-to-reveal"]'));
    }

    public function testAnotherViewerSeesNoRevealCallOut(): void
    {
        $browser = self::createClient();
        $this->earn('streak', 3, revealed: true);
        $this->earn('speed_500_pieces', 1, revealed: false);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="achievements-to-reveal"]'));
        // Everyone else sees the finished badges, the unrevealed one too
        self::assertCount(2, $crawler->filter('[data-testid="way-to-achievements"] img.badge-art'));
    }

    public function testAFreeOwnerGetsOneQuietLineInsteadOfTheirBadges(): void
    {
        $browser = self::createClient();
        $this->earn('team_player', 1, revealed: false);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE player SET achievement_points = 5 WHERE id = :player', ['player' => PlayerFixture::PLAYER_ADMIN]);
        $connection->executeStatement('DELETE FROM membership WHERE player_id = :player', ['player' => PlayerFixture::PLAYER_ADMIN]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('main img.badge-art, .container img.badge-art'));
        $row = $crawler->filter('[data-testid="way-to-achievements"]');
        self::assertSame('You have earned achievements. Become a member to see them.', trim($row->filter('.ns-row-help')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="achievements-to-reveal"]'));
        // The medal in front of the line and nothing else: no lock
        self::assertCount(1, $row->filter('.own-icon'));
    }

    public function testTheExplainerShowsTheClickedBadgeBigElseTheFirstTierLocked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/achievements/streak/info?tier=4', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        self::assertResponseIsSuccessful();
        $hero = $crawler->filter('img.badge-art-hero');
        self::assertStringContainsString('/streak-t4.webp?v=', (string) $hero->attr('src'));
        // The viewer holds no streak tier: the tapped tier is shown, greyed (design-spec §2, tier list 2A)
        self::assertStringContainsString('badge-art-locked', (string) $hero->attr('class'));
        // One row per tier, the requirement as text
        self::assertCount(5, $crawler->filter('li.medal-tier'));
        self::assertCount(5, $crawler->filter('.medal-tier-requirement'));

        // Opened without a badge by a viewer who has none of it yet
        $crawler = $browser->request('GET', '/en/achievements/streak/info?tier=junk', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        self::assertResponseIsSuccessful();
        $hero = $crawler->filter('img.badge-art-hero');
        self::assertStringContainsString('streak-t1.webp', (string) $hero->attr('src'));
        self::assertStringContainsString('badge-art-locked', (string) $hero->attr('class'));
    }

    /**
     * The tier and every one below it, as the evaluator gap-fills them.
     */
    private function earn(string $type, null|int $tier, bool $revealed): void
    {
        $database = self::getContainer()->get(Connection::class);

        foreach ($tier === null ? [null] : range(1, $tier) as $earnedTier) {
            $database->executeStatement(
                'INSERT INTO badge (id, player_id, type, earned_at, tier, revealed_at) VALUES (:id, :player, :type, ' . TestClock::SQL_NOW . ', :tier, :revealed)',
                [
                    'id' => Uuid::uuid7()->toString(),
                    'player' => PlayerFixture::PLAYER_ADMIN,
                    'type' => $type,
                    'tier' => $earnedTier,
                    'revealed' => $revealed ? TestClock::sqlParameter() : null,
                ],
            );
        }
    }
}
