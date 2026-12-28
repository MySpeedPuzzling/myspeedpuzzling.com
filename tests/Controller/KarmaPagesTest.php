<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\Karma\InfiniteKarma;
use SpeedPuzzling\Web\Services\Karma\KarmaRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestDouble\FixedXpLaunchReadiness;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Karma's pages (docs/features/karma.md): the history (owner only), the explainer (public), the karma list (a tab of
 * the leaderboards) and the proposer's track record in the review queues. Karma launches with XP behind the same
 * switch - the tests run with it on for admins only, like production before the launch.
 */
final class KarmaPagesTest extends WebTestCase
{
    use QueryCountAssertions;

    public function testTheExplainerIsPublicWithoutThePersonalPart(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/how-karma-works');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/en/my/karma"]');
        self::assertAnySelectorTextContains('.small-table strong', 'A suggested box with several puzzles');
    }

    public function testTheHistoryNeedsASignedInPlayer(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/my/karma');

        self::assertResponseRedirects();
    }

    public function testBeforeTheLaunchOnlyAdminsReachTheHistory(): void
    {
        // Before the XP launch (the switch off): only admins see progression
        FixedXpLaunchReadiness::$ready = false;
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/my/karma');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnAdminHasTheirKarmaHistoryLikeEverybody(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        PuzzleBoxSeeding::box($browser->getContainer()->get(MessageBusInterface::class), [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02]);
        $this->startCountingQueries($browser);

        $browser->request('GET', '/en/my/karma');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.alert-info', 'No "admins have no karma" note any more (Jan 2026-10-12)');
        self::assertAnySelectorTextContains('#karma-items li', 'You confirmed which puzzles come in one box');
        self::assertLessThanOrEqual(2, $this->derivationRuns($browser), 'The history page derives karma at most twice (breakdown + one page of items)');
    }

    public function testThePlayerSeesWhatTheyGotTheirKarmaFor(): void
    {
        $browser = self::createClient();
        $this->launch($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        // The fixtures' approved change request is PLAYER_REGULAR's
        $browser->getContainer()->get(KarmaRecalculator::class)->recalculateAll();

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/my/karma');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'What did I get my karma for?');
        self::assertSelectorExists('#karma-items li');
        self::assertSelectorTextContains('#karma-items', 'Your suggested change was accepted');
        self::assertSame(2, $this->derivationRuns($browser));

        // The number on their own profile opens the history
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertSelectorExists('a[data-testid="standing-karma"][href^="/en/my/karma?return="]');
    }

    public function testTheKarmaListLeavesOutPrivateProfilesButListsAdmins(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET karma = 7 WHERE id = :id", ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $database->executeStatement("UPDATE player SET karma = 9, is_private = true WHERE id = :id", ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $database->executeStatement("UPDATE player SET karma = 11 WHERE id = :id", ['id' => PlayerFixture::PLAYER_ADMIN]);

        $browser->request('GET', '/en/ladder/karma');

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, $content);
        self::assertStringNotContainsString('/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES, $content);
        self::assertStringContainsString('/en/player-profile/' . PlayerFixture::PLAYER_ADMIN, $content, 'Admins earn karma too (Jan 2026-10-12)');
    }

    public function testAPlayerWithKudosShowsInfiniteGoldenKarmaRankedByTheRealNumber(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        // KARMA_INFINITE_PLAYER_IDS is set on production only (the ids never go into the repository)
        self::getContainer()->set(InfiniteKarma::class, new InfiniteKarma(' ' . strtoupper(PlayerFixture::PLAYER_WITH_STRIPE) . ', '));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET karma = 7 WHERE id = :id", ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $database->executeStatement("UPDATE player SET karma = 9 WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);

        $crawler = $browser->request('GET', '/en/ladder/karma');

        self::assertResponseIsSuccessful();
        $golden = $crawler->filter('#board-row-' . PlayerFixture::PLAYER_WITH_STRIPE . ' .lb-value-karma-infinite');
        self::assertCount(1, $golden);
        self::assertSame('∞ karma', trim($golden->filter('.lb-value-number')->text()));
        self::assertCount(0, $crawler->filter('#board-row-' . PlayerFixture::PLAYER_REGULAR . ' .lb-value-karma-infinite'));
        // Display only: ranked by the real number (9 before 7)
        $rows = $crawler->filter('tr[id^="board-row-"]')->each(static fn ($row): string => (string) $row->attr('id'));
        self::assertLessThan(
            array_search('board-row-' . PlayerFixture::PLAYER_WITH_STRIPE, $rows, true),
            array_search('board-row-' . PlayerFixture::PLAYER_REGULAR, $rows, true),
        );

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
        $chip = $crawler->filter('a[data-testid="standing-karma"]');
        self::assertCount(1, $chip);
        self::assertSame('∞', trim($chip->filter('.karma-infinite')->text()));
    }

    public function testTheKarmaListFiltersByKindAndPeriod(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->startCountingQueries($browser);

        $browser->request('GET', '/en/ladder/karma?kind=fixes&period=12m');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#karma-kind-fixes:checked');
        // What counts is a filter like the others: its × leaves the period
        self::assertSelectorTextContains('#filter-kind-on', 'Fixes & merges');
        self::assertSelectorExists('#filter-kind-on a.filter-pill-remove[href="/en/ladder/karma?period=12m"]');
        self::assertSame(1, $this->derivationRuns($browser), 'One aggregate statement, the viewer\'s own row included');

        // Nobody fits: the empty place offers to clear, not to add a time
        $browser->request('GET', '/en/ladder/karma?kind=moderation&period=12m');

        self::assertSelectorExists('.nothing-here a[href="/en/ladder/karma?period=12m"]');
    }

    public function testTheReviewQueuesShowTheProposersTrackRecordInOneStatement(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['/admin/puzzle-change-requests', '/admin/puzzle-merge-requests', '/admin/puzzle-approvals'] as $url) {
            $this->startCountingQueries($browser);
            $browser->request('GET', $url);

            self::assertResponseIsSuccessful();
            $trackRecordStatements = array_filter(
                $this->executedSql($browser),
                static fn (string $sql): bool => str_contains($sql, 'WITH proposals AS'),
            );
            self::assertCount(1, $trackRecordStatements, $url);
        }

        $browser->request('GET', '/admin/puzzle-change-requests');
        self::assertSelectorExists('.karma-proposer');
    }

    public function testHideMyKarmaRoundTripsThroughTheSettings(): void
    {
        $browser = self::createClient();
        $this->launch($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = $browser->getContainer()->get(Connection::class);

        foreach ([true, false] as $hide) {
            $crawler = $browser->request('GET', '/en/settings/features');
            self::assertResponseIsSuccessful();
            $form = $crawler->filter('form[name="feature_switches_form"]')->form();
            // On = shown
            $checkbox = $form['feature_switches_form[karma]'];
            self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $checkbox);
            $hide ? $checkbox->untick() : $checkbox->tick();
            $browser->submit($form);

            self::assertResponseRedirects();
            self::assertSame($hide, (bool) $database->fetchOne('SELECT karma_opted_out FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]));
        }
    }

    public function testHiddenKarmaIsOnNobodysProfileAndANoteOnTheOwnersHistory(): void
    {
        $browser = self::createClient();
        $this->launch($browser);
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET karma = 5, karma_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="standing-karma"]');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertSelectorNotExists('[data-testid="standing-karma"]');

        $browser->request('GET', '/en/my/karma');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#karma-hidden-note');
    }

    public function testHiddenKarmaIsLeftOutOfTheKarmaListWhateverTheFilter(): void
    {
        $browser = self::createClient();
        $this->launch($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $database = $browser->getContainer()->get(Connection::class);
        // The fixtures' approved change request is PLAYER_REGULAR's - a fixes karma of their own
        $browser->getContainer()->get(KarmaRecalculator::class)->recalculateAll();
        $profileLink = '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR;

        $browser->request('GET', '/en/ladder/karma?kind=fixes');
        self::assertStringContainsString($profileLink, (string) $browser->getResponse()->getContent());

        $database->executeStatement('UPDATE player SET karma_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        foreach (['', '?kind=fixes', '?period=12m'] as $filter) {
            $browser->request('GET', '/en/ladder/karma' . $filter);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString($profileLink, (string) $browser->getResponse()->getContent(), $filter);
        }

        // Still recalculated - nothing is lost
        $karma = $database->fetchOne('SELECT karma FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsNumeric($karma);
        self::assertGreaterThan(0, (int) $karma);
    }

    private function launch(KernelBrowser $browser): void
    {
        // The tests run launched (FixedXpLaunchReadiness) - one kernel for the SQL log across requests
        $browser->disableReboot();
    }

    private function derivationRuns(KernelBrowser $browser): int
    {
        return count(array_filter(
            $this->executedSql($browser),
            static fn (string $sql): bool => str_contains($sql, 'karma_items'),
        ));
    }
}
