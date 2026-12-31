<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\AchievementCounts;
use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestDouble\FixedXpLaunchReadiness;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A player's achievements page - the "Achievements" tab of the player pages (PlayerAchievementsController,
 * docs/features/player-header.md). Only members have achievements; a non-member owner gets the members' lock.
 */
final class PlayerAchievementsPageTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string MEMBER_PAGE = '/en/player-achievements/' . PlayerFixture::PLAYER_WITH_STRIPE;
    private const string APP_THAT_SELLS_NOTHING = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.3.1; build/1300; Hotwire Native iOS; bridge-components: [button top-bar nav-badges]';

    public function testOwnerSeesTheirAchievementsWithTheRevealForAnUnrevealedTier(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'streak', 1, revealed: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        // A page behind the profile: that is where its way in stands
        self::assertSelectorTextContains('.page-tab.active', 'Profile');
        // Types and tiers, counted from the catalogue the page already loaded
        self::assertSelectorTextContains('.achievements-summary', '2 of ' . AchievementCounts::earnable() . ' achievements · 2 of ' . AchievementCounts::tiers() . ' tiers');
        self::assertSelectorExists('.achievements-summary .ap-chip');
        // Default = All: every type on the shelf, the unrevealed one (an empty puzzle) first (it is an action), then the earned one
        self::assertSelectorTextContains('.achievements-filter a[aria-current="page"]', 'All ' . AchievementCounts::earnable());
        $cells = $crawler->filter('.achievement-shelf > .achievement-cell');
        self::assertCount(AchievementCounts::earnable(), $cells);
        self::assertCount(1, $cells->eq(0)->filter('a[href="/en/my/achievement-reveals"] .achievement-cell-tray'));
        self::assertStringContainsString('New tier · tap to reveal', $cells->eq(0)->text());
        self::assertSame(
            // + where Back goes from the sheet's buttons: this page (docs/features/return-url.md)
            '/en/achievements/puzzles_solved/info?tier=1&player=' . PlayerFixture::PLAYER_WITH_STRIPE . '&from=shelf&return=' . self::MEMBER_PAGE . '&return_title=My%20achievements',
            $cells->eq(1)->filter('a')->attr('href'),
        );
        // Earned today: the owner's "New" dot; the picture of an unrevealed tier is not in the page
        self::assertCount(1, $cells->eq(1)->filter('.achievement-cell-new'));
        self::assertCount(0, $crawler->filter('.achievement-shelf img[src*="streak-t1"]'));
        self::assertSelectorExists('a[href="/en/achievements?show=all"]');

        // One read of the player's badge rows feeds the whole page
        $badgeReads = array_filter($this->executedSql($browser), static fn (string $sql): bool => str_contains($sql, 'FROM badge') && str_contains($sql, 'player_id = '));
        self::assertCount(1, $badgeReads);
        $this->assertQueryCountAtMost($browser, 35, 'player achievements page (owner)');
    }

    public function testVisitorsSeeAMembersAchievementsWithoutTheRevealAndWithTheirMedals(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'streak', 1, revealed: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::MEMBER_PAGE . '?show=earned');

        self::assertResponseIsSuccessful();
        // A visitor gets one list, rarest first: what the player holds leads - no filter chips (?show is ignored)
        self::assertSelectorNotExists('.achievements-filter, .filter-sort');
        $cells = $crawler->filter('.achievement-cell');
        self::assertCount(AchievementCounts::earnable(), $cells);
        self::assertSelectorNotExists('.achievement-cell-tray');
        // Not the visitor's own page: no "New" dot; the sheet opens on this player's medal
        self::assertSelectorNotExists('.achievement-cell-new');
        self::assertStringStartsWith('/en/achievements/streak/info?tier=1&player=' . PlayerFixture::PLAYER_WITH_STRIPE . '&from=shelf&return=' . self::MEMBER_PAGE, (string) $cells->first()->filter('a')->attr('href'));
    }

    public function testGuestsSeeAMembersAchievements(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);

        $browser->request('GET', self::MEMBER_PAGE . '?show=all');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.achievements-filter');
        self::assertGreaterThanOrEqual(AchievementCounts::earnable(), $browser->getCrawler()->filter('.achievement-cell')->count());
    }

    public function testTheFiltersAreAllEarnedAndNextUpWithAllAsTheDefault(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::MEMBER_PAGE . '?show=nonsense');

        self::assertResponseIsSuccessful();
        $filters = $crawler->filter('.achievements-filter a')->each(static fn ($node): string => trim($node->text()));
        self::assertCount(3, $filters);
        self::assertSame('All ' . AchievementCounts::earnable(), $filters[0]);
        self::assertSame('Earned 1', $filters[1]);
        self::assertStringStartsWith('Next up', $filters[2]);
        self::assertSelectorTextContains('.achievements-filter a[aria-current="page"]', 'All');
    }

    public function testTheRarestFirstIsAnOrderBesideTheFilters(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'supporter', null, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $chosen = static fn (Crawler $page): array => [
            $page->filter('.achievements-filter a[aria-current="page"]')->attr('href'),
            $page->filter('.filter-sort-words')->text(),
            $page->filter('.filter-sort a[aria-current="page"]')->text(),
        ];
        $supporterFirst = static fn (Crawler $page): bool => str_contains((string) $page->filter('.achievement-shelf > .achievement-cell')->first()->filter('a')->attr('href'), '/supporter/');

        $usual = $browser->request('GET', self::MEMBER_PAGE);
        self::assertSame([self::MEMBER_PAGE . '?show=all', 'Default order', 'Default order'], $chosen($usual));
        self::assertFalse($supporterFirst($usual));

        // The filter stays when the order changes, and the order when the filter does
        $earned = $browser->request('GET', self::MEMBER_PAGE . '?show=earned');
        $rarest = $browser->click($earned->filter('.filter-sort a')->selectLink('Rarest first')->link());
        self::assertSame([self::MEMBER_PAGE . '?show=earned&order=rarest', 'Rarest first', 'Rarest first'], $chosen($rarest));
        self::assertCount(2, $rarest->filter('.achievement-shelf > .achievement-cell'));
        self::assertTrue($supporterFirst($rarest));

        // It was one of the filters: an old link shows everything, the rarest first
        $old = $browser->request('GET', self::MEMBER_PAGE . '?show=rarest');
        self::assertSame([self::MEMBER_PAGE . '?show=all&order=rarest', 'Rarest first', 'Rarest first'], $chosen($old));
        self::assertCount(AchievementCounts::totalHolding(1), $old->filter('.achievement-shelf > .achievement-cell'));
        self::assertTrue($supporterFirst($old));
    }

    public function testClosestNextStepsAreTheOwnersOnly(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        $steps = $crawler->filter('.achievements-next .achievements-next-row');
        self::assertGreaterThanOrEqual(1, $steps->count());
        self::assertLessThanOrEqual(3, $steps->count());
        self::assertSelectorTextContains('.achievements-next-title', 'Closest next steps');
        self::assertCount(1, $browser->getCrawler()->filter('h1'), 'The page has a name of its own');
        self::assertStringContainsString('&player=' . PlayerFixture::PLAYER_WITH_STRIPE, (string) $steps->first()->attr('href'));
        self::assertCount(1, $steps->first()->filter('img.badge-art-locked[width="40"]'));
        // Only these bars fill when seen; the shelf's are static
        self::assertGreaterThanOrEqual(1, $crawler->filter('.achievements-next [data-progress-fill-target="bar"]')->count());
        self::assertCount(0, $crawler->filter('.achievement-shelf [data-progress-fill-target]'));

        // A visitor came to see what she has, not what she is missing (design-spec §8.6)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::MEMBER_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.achievements-next');
    }

    public function testAVisitorSeesNoStreakNumbersWhenTheOwnerSwitchedStreaksOff(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'streak', 1, revealed: true);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET streak_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        $streak = $crawler->filter('.achievement-cell a[href^="/en/achievements/streak/info"]');
        self::assertCount(1, $streak);
        self::assertStringContainsString('Bronze', $streak->text());
        self::assertCount(0, $streak->filter('.progress-line, .achievement-cell-numbers'));
        self::assertSame('On Fire, Bronze, tier 1 of 5, Solve puzzles 7 days in a row', $streak->attr('aria-label'));
    }

    public function testCellsHaveAnAccessibleNameWithEverythingTheyShow(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 2, revealed: true);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        // A visitor sees the progress too (Jan 2026-10-11): the tier, the next goal and how far along
        $label = (string) $crawler->filter('.achievement-cell a[href^="/en/achievements/puzzles_solved/info"]')->attr('aria-label');
        self::assertStringStartsWith('Puzzle Explorer, Silver, tier 2 of 5, Gold: Solve 500 distinct puzzles', $label);
        self::assertStringContainsString(' toward Gold', $label);
        self::assertGreaterThan(0, $crawler->filter('.achievement-shelf .progress-line')->count());
        self::assertCount(0, $crawler->filter('.progress-line--you'), 'Not about the visitor: grey');
        self::assertSelectorNotExists('.achievements-filter');

        // The owner: the same, with their filter chips
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', self::MEMBER_PAGE);
        $label = (string) $crawler->filter('.achievement-cell a[href^="/en/achievements/puzzles_solved/info"]')->attr('aria-label');
        self::assertStringStartsWith('Puzzle Explorer, Silver, tier 2 of 5, ', $label);
        self::assertGreaterThan(0, $crawler->filter('.achievement-shelf .progress-line--you')->count());
        self::assertStringContainsString(' toward Gold', $label);
    }

    public function testAnOwnerWithoutAchievementsGetsTheirFirstOneAsTheNextStep(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.achievements-next-title', 'Your first one is close');
        self::assertCount(1, $crawler->filter('.achievements-next-row'));
        self::assertStringContainsString('→ Bronze', $crawler->filter('.achievements-next-row')->text());
    }

    public function testFreeOwnerGetsThePageWithTheMemberTease(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/player-achievements/' . PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
        // A page behind the profile: that is where its way in stands
        self::assertSelectorTextContains('.page-tab.active', 'Profile');
        self::assertSelectorExists('[data-members-glass="achievements"] [data-bs-target="#membersExclusiveModal"]');
        self::assertSame('Try it free for 10 days', $crawler->filter('[data-members-glass="achievements"] .members-glass__button')->text());
        self::assertSelectorTextContains('main', 'Your achievements are kept and come back with membership.');
        self::assertCount(0, $crawler->filter('.achievement-cell'));

        // An app that sells nothing says what members get, no more
        $app = $browser->request('GET', '/en/player-achievements/' . PlayerFixture::PLAYER_REGULAR, server: ['HTTP_USER_AGENT' => self::APP_THAT_SELLS_NOTHING]);
        self::assertSame('What members get', $app->filter('[data-members-glass="achievements"] .members-glass__button')->text());
        self::assertCount(0, $app->filter('a[href="/en/membership"]'));

        // Their XP history opens for them, without a membership
        $browser->click($crawler->filter('[data-testid="xp-history"]')->link());
        self::assertResponseIsSuccessful();
    }

    public function testANonMembersAchievementsAreNotThereForOthers(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/player-achievements/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseRedirects('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.page-tab[href^="/en/player-achievements/"]'));
    }

    public function testAPrivateMembersAchievementsAreForTheOwnerOnly(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseRedirects('/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testBeforeLaunchThePageAndTheTabAreNotThere(): void
    {
        FixedXpLaunchReadiness::$ready = false;
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', self::MEMBER_PAGE);
        self::assertResponseStatusCodeSame(404);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.page-tab[href^="/en/player-achievements/"]'));
    }

    public function testTheProfileAndTheUserMenuLinkTheOwnPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="way-to-achievements"][href="' . self::MEMBER_PAGE . '"]'));
        self::assertGreaterThanOrEqual(1, $crawler->filter('.dropdown-menu a[href="' . self::MEMBER_PAGE . '"]')->count());
    }

    public function testAHeldEarlyAdopterCountsAsAnAchievement(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'supporter', null, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        // Early Adopter can no longer be earned: one more achievement for its holders, in the earned count and the total
        self::assertSelectorTextContains('.achievements-summary', '2 of ' . AchievementCounts::totalHolding(1) . ' achievements');
        self::assertSelectorTextContains('.achievements-summary', '1 of ' . AchievementCounts::tiers() . ' tiers');
        self::assertCount(1, $crawler->filter('.achievement-shelf a[href^="/en/achievements/supporter/info"]'));
        // What it means to its holder, not our word for it ("One-off")
        self::assertStringContainsString('believed in MySpeedPuzzling early', $crawler->filter('.achievement-shelf a[href^="/en/achievements/supporter/info"]')->text());
        $filters = $crawler->filter('.achievements-filter a')->each(static fn ($node): string => trim($node->text()));
        self::assertSame('All ' . AchievementCounts::totalHolding(1), $filters[0]);
        self::assertSame('Earned 2', $filters[1]);
    }

    public function testAHeldSantaClausIsShelvedWithItsHintAndCounts(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'supporter', null, revealed: true);
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'santa_claus', null, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.achievements-summary', '3 of ' . AchievementCounts::totalHolding(2) . ' achievements');
        $santa = $crawler->filter('.achievement-shelf a[href^="/en/achievements/santa_claus/info"]');
        self::assertCount(1, $santa);
        self::assertStringContainsString('Someone was a very good puzzler this year.', $santa->text());
        self::assertCount(1, $crawler->filter('.achievement-shelf a[href^="/en/achievements/supporter/info"]'));
        $filters = $crawler->filter('.achievements-filter a')->each(static fn ($node): string => trim($node->text()));
        self::assertSame('All ' . AchievementCounts::totalHolding(2), $filters[0]);
        self::assertSame('Earned 3', $filters[1]);
    }

    public function testTheOwnersUnrevealedSantaClausIsTheRevealCellNeverTheBadge(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'santa_claus', null, revealed: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        $cell = $crawler->filter('.achievement-shelf .achievement-cell.is-unrevealed a[href="/en/my/achievement-reveals"]');
        self::assertCount(1, $cell);
        self::assertStringContainsString('Santa Claus', $cell->text());
        self::assertCount(0, $crawler->filter('.achievement-shelf img[src*="santa_claus-single"]'), 'Not spoiled before the reveal');
        self::assertCount(0, $crawler->filter('.achievement-shelf a[href^="/en/achievements/santa_claus/info"]'));
    }

    public function testAVisitorSeesTheFinishedSantaClausEvenBeforeItsOwnerRevealedIt(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'santa_claus', null, revealed: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.achievement-shelf a[href^="/en/achievements/santa_claus/info"]'));
        self::assertCount(0, $crawler->filter('.achievement-shelf .is-unrevealed'));
    }

    public function testASantaClausSheetSaysSecretNotNoLongerEarnable(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'santa_claus', null, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/achievements/santa_claus/info', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.medal-chip-tier', 'Secret');
        self::assertSelectorTextNotContains('.medal-facts', 'no longer');
        self::assertSelectorTextContains('.achievement-sheet-description', 'Someone was a very good puzzler this year.');
    }

    public function testWithoutEarlyAdopterTheTotalIsTheAchievementsThatCanBeEarned(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.achievements-summary', '1 of ' . AchievementCounts::earnable() . ' achievements');
    }

    public function testEveryCellSaysWhatToDoNext(): void
    {
        $browser = self::createClient();
        $this->insertBadge(PlayerFixture::PLAYER_WITH_STRIPE, 'puzzles_solved', 1, revealed: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        // A tier held: the next tier's requirement, named
        $held = $crawler->filter('.achievement-cell a[href^="/en/achievements/puzzles_solved/info"]');
        self::assertSame('Silver: Solve 100 distinct puzzles', trim($held->filter('.achievement-cell-goal')->text()));
        // Nothing held yet: the Bronze requirement alone - never a bare "Bronze next"
        $none = $crawler->filter('.achievement-cell a[href^="/en/achievements/brand_explorer/info"]');
        self::assertSame('Solve puzzles from 5 different manufacturers', trim($none->filter('.achievement-cell-goal')->text()));
        self::assertCount(0, $none->filter('.achievement-cell-tier'));
        // Every cell that is not complete has its goal
        self::assertCount($crawler->filter('.achievement-shelf .achievement-cell-link')->count(), $crawler->filter('.achievement-shelf .achievement-cell-goal'));
    }

    public function testAVisitorSeesEarlyAdopterFirstThenTheHighestTiersTheRarestFirstWithinATier(): void
    {
        $browser = self::createClient();
        $member = PlayerFixture::PLAYER_WITH_STRIPE;
        $this->insertBadge($member, 'supporter', null, revealed: true);
        $this->insertBadge($member, 'streak', 1, revealed: true);
        $this->insertBadge($member, 'first_try', 1, revealed: true);
        foreach ([1, 2, 3, 4, 5] as $tier) {
            $this->insertBadge($member, 'puzzles_solved', $tier, revealed: true);
        }
        // Somebody else holds the Bronze streak and the Diamond too: first_try's Bronze is the rarer Bronze, and the
        // Diamond - common or not - still comes before every Bronze (Jan 2026-10-12: "Early Adopter, then Diamond")
        $this->insertBadge(PlayerFixture::PLAYER_REGULAR, 'streak', 1, revealed: true);
        foreach ([1, 2, 3, 4, 5] as $tier) {
            $this->insertBadge(PlayerFixture::PLAYER_REGULAR, 'puzzles_solved', $tier, revealed: true);
        }
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::MEMBER_PAGE);

        self::assertResponseIsSuccessful();
        $links = $crawler->filter('.achievement-shelf > .achievement-cell a')->each(static fn ($a): string => (string) $a->attr('href'));
        self::assertStringStartsWith('/en/achievements/supporter/info', $links[0]);
        self::assertStringStartsWith('/en/achievements/puzzles_solved/info', $links[1]);
        self::assertStringStartsWith('/en/achievements/first_try/info', $links[2]);
        self::assertStringStartsWith('/en/achievements/streak/info', $links[3]);
        self::assertCount(AchievementCounts::totalHolding(1), $links);
    }

    public function testTheProfilesRowHasTheSameOrderEarlyAdopterThenTheHighestTier(): void
    {
        $browser = self::createClient();
        $member = PlayerFixture::PLAYER_WITH_STRIPE;
        $this->insertBadge($member, 'streak', 1, revealed: true);
        $this->insertBadge($member, 'supporter', null, revealed: true);
        foreach ([1, 2, 3, 4, 5] as $tier) {
            $this->insertBadge($member, 'puzzles_solved', $tier, revealed: true);
        }
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/player-profile/' . $member);

        self::assertResponseIsSuccessful();
        $medals = $crawler->filter('[data-testid="way-to-achievements"] img.badge-art')->each(static fn ($medal): string => (string) $medal->attr('src'));
        self::assertCount(3, $medals);
        self::assertStringContainsString('supporter', $medals[0]);
        self::assertStringContainsString('puzzles_solved', $medals[1]);
        self::assertStringContainsString('streak', $medals[2]);
    }

    private function insertBadge(string $playerId, string $type, null|int $tier, bool $revealed): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO badge (id, player_id, type, earned_at, tier, revealed_at) VALUES (:id, :playerId, :type, ' . TestClock::SQL_NOW . ', :tier, :revealedAt)',
            ['id' => Uuid::uuid7()->toString(), 'playerId' => $playerId, 'type' => $type, 'tier' => $tier, 'revealedAt' => $revealed ? '2026-10-01 10:00:00' : null],
        );
    }
}
