<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\FixedXpLaunchReadiness;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LevelTable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Progression in the player header and the navbar (docs/features/xp-levels/launch-2026-10.md, workstream C): the level
 * ring around the header avatar (no second avatar), the chip row (skill tier, MSP Rating place), the navbar avatar with
 * its ring - all read from profile rows, no query of their own. The rings follow XpFeatureGate (launch ready or admin):
 * the visible cases are seen by an admin, the hidden ones by everybody else.
 */
final class ProfileProgressionTest extends WebTestCase
{
    use QueryCountAssertions;

    public function testTheHeaderAvatarWearsTheLevelRingAndThereIsNoSecondAvatar(): void
    {
        $browser = self::createClient();
        $this->setXp(PlayerFixture::PLAYER_WITH_STRIPE, LevelTable::xpForLevel(12) + 1);

        $crawler = $this->page($browser, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE);

        $ring = $crawler->filter('.player-head-avatar a.xp-avatar-ring.xp-avatar-ring-slim.xp-level-band-2');
        self::assertCount(1, $ring);
        self::assertStringStartsWith('/en/how-xp-works?return=', (string) $ring->attr('href'));
        self::assertStringStartsWith('Level 12, ', (string) $ring->attr('aria-label'));
        self::assertMatchesRegularExpression('/^--xp-progress: 0\.\d+$/', (string) $ring->attr('style'));
        self::assertCount(1, $ring->filter('.lb-avatar-xl'));
        self::assertSame('Lv 12', trim($ring->filter('.xp-level-tab')->text()));

        // One avatar of this size on the page: the old XP block with its own 52 px avatar is gone
        self::assertCount(1, $crawler->filter('.lb-avatar-xl'));
        self::assertCount(0, $crawler->filter('.xp-progressbar'));
    }

    /**
     * On every page with the row: the photo opens large and "Lv 12" leads to the levels, side by side
     */
    public function testAPhotoOpensLargeAndTheLevelIsALinkOfItsOwn(): void
    {
        $browser = self::createClient();
        $player = PlayerFixture::PLAYER_WITH_STRIPE;
        $this->setXp($player, LevelTable::xpForLevel(12) + 1);
        $this->database()->executeStatement("UPDATE player SET avatar = 'avatars/face.jpg' WHERE id = :id", ['id' => $player]);

        foreach ([PlayerFixture::PLAYER_ADMIN => '/en/how-xp-works?', $player => '/en/my/xp-history?'] as $viewer => $levels) {
            TestingLogin::asPlayer($browser, $viewer);

            foreach (['/en/player-profile/', '/en/player-results/'] as $url) {
                $head = $browser->request('GET', $url . $player)->filter('.player-head-avatar');
                self::assertResponseIsSuccessful();
                $photo = $head->filter('.xp-avatar-ring > .player-head-picture[data-controller="photo-viewer"] > a[data-action="photo-viewer#open"]');
                self::assertSame('Open the profile picture of Sarah Williams', $photo->attr('aria-label'));
                self::assertStringContainsString('avatars/face.jpg', rawurldecode((string) $photo->attr('href')));
                self::assertCount(1, $photo->filter('.lb-avatar-xl img'));

                $level = $head->filter('.xp-avatar-ring > a.xp-level-tab');
                self::assertSame('Lv 12', trim($level->text()));
                self::assertStringStartsWith('Level 12, ', (string) $level->attr('aria-label'));
                self::assertStringStartsWith($levels, (string) $level->attr('href'));
                self::assertCount(0, $head->filter('a a, a.xp-avatar-ring'));
            }
        }

        // Without a level the photo opens all the same
        $this->database()->executeStatement('UPDATE player SET experience_system_opted_out = true WHERE id = :id', ['id' => $player]);
        $head = $browser->request('GET', '/en/player-profile/' . $player)->filter('.player-head-avatar');
        self::assertCount(1, $head->filter('a[data-action="photo-viewer#open"] .lb-avatar-xl'));
        self::assertCount(1, $head->filter('a'));
    }

    public function testTheOwnerRingLeadsToTheirXpHistoryAndLevelFiftyIsGold(): void
    {
        $browser = self::createClient();
        $this->setXp(PlayerFixture::PLAYER_ADMIN, LevelTable::xpForLevel(LevelTable::MAX_LEVEL));

        $crawler = $this->page($browser, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN);

        $ring = $crawler->filter('.player-head-avatar a.xp-avatar-ring');
        self::assertStringStartsWith('/en/my/xp-history?return=', (string) $ring->attr('href'));
        self::assertStringContainsString('xp-level-band-6', (string) $ring->attr('class'));
        self::assertSame('--xp-progress: 1', $ring->attr('style'));
    }

    public function testNoRingForAnOptedOutPlayerAndTheAvatarStaysAlone(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement('UPDATE player SET experience_system_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        $crawler = $this->page($browser, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertCount(0, $crawler->filter('.player-header .xp-avatar-ring'));
        self::assertCount(1, $crawler->filter('.player-head-avatar > .lb-avatar-xl'));
        self::assertCount(1, $crawler->filter('.lb-avatar-xl'));
    }

    public function testAHiddenPrivateProfileHasNoRingAndNoStrayAvatar(): void
    {
        $browser = self::createClient();

        // An admin who is not on the allow list: the profile is hidden from them
        $crawler = $this->page($browser, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE);

        self::assertCount(0, $crawler->filter('.player-header .xp-avatar-ring'));
        self::assertCount(1, $crawler->filter('.lb-avatar-xl .lb-avatar-private'));
        self::assertCount(1, $crawler->filter('.lb-avatar-xl'));

        // The owner sees their own ring on their private profile (made an admin to see past the gate)
        $this->database()->executeStatement('UPDATE player SET is_admin = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        $crawler = $this->page($browser, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_PRIVATE);
        self::assertCount(1, $crawler->filter('.player-head-avatar .xp-avatar-ring'));
    }

    public function testThePlaceOnTheLadderIsUnderTheTabsAndLinksIt(): void
    {
        $browser = self::createClient();
        $this->rate(PlayerFixture::PLAYER_WITH_STRIPE, 0.9);
        $this->rate(PlayerFixture::PLAYER_REGULAR, 0.95);

        $crawler = $this->page($browser, null, PlayerFixture::PLAYER_WITH_STRIPE);

        $chip = $crawler->filter('[data-testid="player-standing"] a[data-testid="standing-place"]');
        self::assertCount(1, $chip);
        self::assertStringContainsString('MSP Rating', $chip->text());
        self::assertSame('#2', trim($chip->filter('.lb-rank-podium-2')->text()), 'The medal of the ladder');
        // The card opens over the page; the same address is a page for a new tab and without JavaScript
        self::assertSame('/en/msp-rating/card/' . PlayerFixture::PLAYER_WITH_STRIPE, $chip->attr('href'));
        self::assertSame('/en/msp-rating/card/' . PlayerFixture::PLAYER_WITH_STRIPE . '?standing=1', $chip->attr('data-standing-card'));
        // No lock for a guest, one for a visitor without a membership - beside the place, never alone
        $locks = '.player-header [data-bs-target="#membersExclusiveModal"], [data-testid="player-standing"] [data-bs-target="#membersExclusiveModal"], .profile-body [data-bs-target="#membersExclusiveModal"]';
        self::assertCount(0, $crawler->filter($locks));
        $crawler = $this->page($browser, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(['standing-tier'], $crawler->filter($locks)->extract(['data-testid']));
        $crawler = $this->page($browser, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertCount(0, $crawler->filter('[data-testid="player-standing"]'));

        // Out of the ladder = no place
        $this->database()->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $crawler = $this->page($browser, null, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertCount(0, $crawler->filter('[data-testid="standing-place"]'));
    }

    public function testTheNavbarShowsTheViewersAvatarWithTheirRingAndRunsNoXpQuery(): void
    {
        $browser = self::createClient();
        $this->setXp(PlayerFixture::PLAYER_ADMIN, LevelTable::xpForLevel(3) + 1);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/faq');
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/faq');
        self::assertResponseIsSuccessful();

        $box = $crawler->filter('.navbar-tool.dropdown .navbar-avatar-box');
        self::assertCount(1, $box);
        $ring = $box->filter('.xp-avatar-ring.xp-avatar-ring-nav');
        self::assertCount(1, $ring);
        self::assertNotSame('--xp-progress: 1', $ring->attr('style'), 'The ring shows progress, not an always-full circle');
        // No photo: the country's flag inside the ring, like in the leaderboard rows
        self::assertCount(1, $ring->filter('.lb-avatar > .lb-avatar-flag.fi-cz'));
        self::assertCount(0, $ring->filter('.lb-avatar-initial'));
        self::assertCount(0, $crawler->filter('.navbar-tool .ci-user'));

        // The level rides on the viewer's own profile row: the only statement reading xp_total is that row
        $xpReads = array_filter($this->executedSql($browser), static fn (string $sql): bool => str_contains($sql, 'xp_total'));
        self::assertCount(1, $xpReads);
        self::assertStringContainsString('WHERE player.user_id = ?', (string) array_values($xpReads)[0]);
    }

    public function testWhileXpIsNotVisibleTheAvatarsStayPlainAndAlone(): void
    {
        // Before the XP launch (the switch off): only admins see progression
        FixedXpLaunchReadiness::$ready = false;
        $browser = self::createClient();
        $this->setXp(PlayerFixture::PLAYER_WITH_STRIPE, LevelTable::xpForLevel(12) + 1);
        $this->earnStreak(PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE] as $viewer) {
            $crawler = $this->page($browser, $viewer, PlayerFixture::PLAYER_WITH_STRIPE);
            $who = $viewer ?? 'guest';

            self::assertCount(0, $crawler->filter('.xp-avatar-ring'), $who);
            self::assertCount(1, $crawler->filter('.player-head-avatar > .lb-avatar-xl'), $who);
            self::assertCount(1, $crawler->filter('.lb-avatar-xl'), $who . ': no stray second avatar');
            self::assertCount(0, $crawler->filter('[data-testid="way-to-achievements"]'), $who);
        }

        // The navbar keeps the avatar (or initial), only without the ring
        $crawler = $this->page($browser, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertCount(1, $crawler->filter('.navbar-avatar-box > .lb-avatar'));
    }

    public function testTheProfilePageCost(): void
    {
        $browser = self::createClient();

        // Guest on a member's profile: the profile row (header chips + ring included), the page's own statements and,
        // since the XP launch, the member's achievements showcase (page content, one statement), since 2026-12 the artists
        // of the results' puzzles (one batch - the results' artist filter), since 2026-12-07 the photo row (its first
        // photos and the count in one statement - docs/features/result-photos.md "As built: phase 3")
        // 15 since 2026-12-11: applause + comments are on for everybody - the Recent activity footer and the Solved
        // puzzles controls read their counts (one statement each per list - ProfileSocialTest)
        // 8 since 2026-12-26: the list of solved puzzles is a page of its own
        self::assertSame(8, $this->measure($browser, null, PlayerFixture::PLAYER_WITH_STRIPE));
        // A member viewer: + the signed-in overhead, the achievements showcase and the skill / rating cards; the
        // header's tier and the rings cost nothing; 23 since 2026-12-09: + the Puzzled 2026 menu row asks whether the year has a solve (PuzzledStoryAvailability - every signed-in player since 2026-12-11)
        // 27 since 2026-12-11: + the same four applause/comment statements
        // 26 since 2026-12-19: the Puzzled 2026 menu row asks nothing any more
        // 18 since 2026-12-26: without the list
        // 16 since 2026-12-27: the numbers and what the two have in common instead of the chart and the cards of the standing
        self::assertSame(16, $this->measure($browser, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE));

        // One's own without a tier asks how many puzzles count ("6 of 10 puzzles"), with a tier nothing: the only statement of
        // the line under the tabs
        $withoutTier = $this->measure($browser, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN);
        $this->database()->executeStatement(
            "INSERT INTO player_skill (id, player_id, pieces_count, skill_score, skill_tier, skill_percentile, confidence, qualifying_puzzles_count, computed_at)
             VALUES (gen_random_uuid(), :player, 500, 0.8, 5, 87.6, 'high', 12, " . TestClock::SQL_NOW . ")",
            ['player' => PlayerFixture::PLAYER_ADMIN],
        );
        self::assertSame($withoutTier - 1, $this->measure($browser, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN));
    }

    private function measure(KernelBrowser $browser, null|string $viewer, string $playerId): int
    {
        $this->page($browser, $viewer, $playerId);
        $this->startCountingQueries($browser);
        $this->page($browser, $viewer, $playerId);

        return $this->queryCount($browser);
    }

    private function page(KernelBrowser $browser, null|string $viewer, string $playerId): Crawler
    {
        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        } else {
            $browser->getCookieJar()->clear();
        }

        $crawler = $browser->request('GET', '/en/player-profile/' . $playerId);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function setXp(string $playerId, int $xp): void
    {
        $this->database()->executeStatement(
            'UPDATE player SET xp_total = :xp, level = :level WHERE id = :id',
            ['xp' => $xp, 'level' => LevelTable::levelForXp($xp), 'id' => $playerId],
        );
    }

    private function rate(string $playerId, float $rating): void
    {
        $this->database()->executeStatement(
            'INSERT INTO player_elo (id, player_id, pieces_count, elo_rating, computed_at) VALUES (:id, :player, 500, :rating, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'rating' => $rating],
        );
    }

    private function earnStreak(string $playerId): void
    {
        $this->database()->executeStatement(
            "INSERT INTO badge (id, player_id, type, earned_at, tier, revealed_at) VALUES (:id, :player, 'streak', " . TestClock::SQL_NOW . ", 1, " . TestClock::SQL_NOW . ")",
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId],
        );
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
