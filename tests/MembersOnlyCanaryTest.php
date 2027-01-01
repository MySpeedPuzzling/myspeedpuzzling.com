<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\MessageHandler\RecalculateCommunityStatsHandler;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\MembershipFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Value\MembersOnlyFeature;
use SpeedPuzzling\Web\Value\MembersOnlyPreview;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Error\RuntimeError;

/**
 * Behind a members-only lock ("a look through the glass", docs/features/membership-page.md "How a lock looks") is a made-up shape,
 * the same for everybody: never somebody's data and never a word or a number, blurred or not - it would still be in the page's
 * source, for people and for search engines. One template draws every lock and takes no data; this test keeps it that way.
 */
final class MembersOnlyCanaryTest extends WebTestCase
{
    use LeaderboardSeeding;

    private const string TEMPLATES = __DIR__ . '/../templates';
    private const string STYLES = __DIR__ . '/../assets/styles';

    private const string WEB = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const string CHART_VALUE = 'data-symfony--ux-chartjs--chart-view-value';

    /** What an include of the glass may say, all of it literals */
    private const array GLASS_ARGUMENTS = ['feature', 'size', 'bare', 'in_modal', 'testid'];

    /**
     * Files that blur something, and why that is not a home-made lock. A new members-only lock is
     * members_only/_glass.html.twig, never a row here.
     */
    private const array BLURS = [
        'styles/_members-only.scss' => 'the glass itself',
        'styles/_mixins.scss' => 'the light of a picture behind it: a big moment in the feed, the box on the puzzle page',
        'styles/_result-page.scss' => 'the light of the result\'s own picture behind it',
        'styles/_last-piece-reveal.scss' => 'shadows of the last piece',
        'styles/_membership.scss' => 'the sticky bar of the membership page',
        'styles/_settings.scss' => 'the sticky save bar',
        'styles/_events-page.scss' => 'the sticky toolbar',
        'styles/_site-search.scss' => 'the page behind the open search',
        'styles/app.scss' => 'the sticky site header',
        'styles/online_rounds.scss' => 'the glass bar of the iOS app',
        'styles/components/_gallery.scss' => 'the photo viewer\'s buttons in the iOS app',
        'templates/base.html.twig' => 'the site header in the critical CSS',
        'styles/players/_card.scss' => 'the player card\'s months: the made-up shape of members_only/_preview.html.twig',
    ];

    /** Shapes that stand without the glass - in a place too small for its words - and where */
    private const array SMALL_SHAPES = [
        'months' => 'players/_card.html.twig',
    ];

    /**
     * Templates with the old words "Members exclusive", which do not say what a member gets. The list only shrinks.
     */
    private const array OLD_WORDS = [
        // Forms and actions, nothing to show through glass
        'collections/_main_collection_only.html.twig',
        'collections/modal.html.twig',
        'collections/move_modal.html.twig',
        'comparison/_swap_modal.html.twig',
    ];

    public function testTheShapeHoldsNoTextAndNoDataAndIsTheSameForEverybody(): void
    {
        $shapes = [];

        foreach (['guest', 'free player', 'trial used'] as $viewer) {
            $this->seenBy($viewer);

            foreach (MembersOnlyFeature::cases() as $feature) {
                foreach (['tall', 'low'] as $size) {
                    $case = "{$feature->value}, {$size}, {$viewer}";
                    $glass = $this->glass($feature->value, $size);

                    self::assertCount(1, $glass->filter("[data-members-glass=\"{$feature->value}\"]"), $case);
                    self::assertCount(1, $glass->filter('div[data-nosnippet] .members-glass__shape[aria-hidden="true"]'), $case);

                    $shape = $glass->filter('.members-glass__shape');
                    self::assertOnlyDrawn($shape, $case);

                    $shapes[$feature->preview()->value][] = $shape->outerHtml();

                    // The words are real ones, not translation keys
                    $words = $glass->filter('.members-glass__title')->text() . ' ' . $glass->filter('.members-glass__text')->text();
                    self::assertDoesNotMatchRegularExpression('/\w\.\w+\.\w/', $words, $case);
                }
            }

            foreach (self::SMALL_SHAPES as $preview => $template) {
                $shape = new Crawler(self::getContainer()->get(Environment::class)->render('members_only/_preview.html.twig', ['preview' => $preview]))->filter('.members-preview');
                self::assertOnlyDrawn($shape, "{$preview}, {$viewer}");
                self::assertStringContainsString("members_only/_preview.html.twig', {preview: '{$preview}'}", (string) file_get_contents(self::TEMPLATES . '/' . $template));
                $shapes[$preview][] = $shape->outerHtml();
            }
        }

        self::assertEqualsCanonicalizing(array_map(static fn (MembersOnlyPreview $preview): string => $preview->value, MembersOnlyPreview::cases()), array_keys($shapes));

        foreach ($shapes as $preview => $drawn) {
            self::assertCount(1, array_unique($drawn), "{$preview} differs between viewers or places");
        }
    }

    public function testAnUnknownFeatureThrows(): void
    {
        $this->seenBy('guest');

        $this->expectException(RuntimeError::class);
        $this->glass('something_new', 'tall');
    }

    #[DataProvider('waysOn')]
    public function testWhereTheLockLeads(string $viewer, string $userAgent, bool $inModal, null|string $button, null|string $target): void
    {
        $this->seenBy($viewer, $userAgent);

        $tall = $this->glass('puzzle_times', 'tall', $inModal);
        $low = $this->glass('prediction', 'low', $inModal);
        $actions = '[data-bs-target], a, button';

        self::assertCount($button === null ? 0 : 1, $tall->filter($actions));
        self::assertCount($button === null ? 0 : 1, $low->filter($actions));

        if ($button === null) {
            self::assertCount(0, $low->filter('.members-glass__chevron'));

            return;
        }

        self::assertSame($button, trim($tall->filter($actions)->text()));

        foreach ([$tall->filter($actions), $low->filter('[data-testid="glass"]')] as $action) {
            self::assertSame($target === 'page' ? 'a' : 'button', $action->nodeName());
            self::assertSame($target === 'page' ? '/en/membership' : null, $action->attr('href'));
            self::assertSame($target === 'page' ? '_top' : null, $action->attr('data-turbo-frame'));
            self::assertSame($target === 'modal' ? '#membersExclusiveModal' : null, $action->attr('data-bs-target'));
        }
    }

    /**
     * @return iterable<string, array{string, string, bool, null|string, null|string}>
     */
    public static function waysOn(): iterable
    {
        $selling = NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS;
        $notSelling = NativeAppPurchaseCanaryTest::APP_USER_AGENTS;

        yield 'web, trial to have' => ['free player', self::WEB, false, 'Try it free for 10 days', 'modal'];
        yield 'web, trial used' => ['trial used', self::WEB, false, 'See membership', 'modal'];
        yield 'web, guest' => ['guest', self::WEB, false, 'See membership', 'modal'];
        yield 'web, in a modal' => ['free player', self::WEB, true, 'Try it free for 10 days', 'page'];
        yield 'selling iPhone app' => ['free player', $selling['iOS'], false, 'See membership', 'page'];
        yield 'selling Android app' => ['free player', $selling['Android'], false, 'See membership', 'page'];
        yield 'selling app, in a modal' => ['free player', $selling['iOS'], true, 'See membership', 'page'];
        yield 'app that does not sell' => ['free player', $notSelling['iOS'], false, 'What members get', 'modal'];
        yield 'app that does not sell, in a modal' => ['free player', $notSelling['Android'], true, null, null];
    }

    public function testNobodyHandsDataToTheGlass(): void
    {
        $includes = 0;
        $wrong = [];

        foreach (new Finder()->files()->in(self::TEMPLATES)->notPath('members_only')->name('*.twig') as $file) {
            $source = $file->getContents();
            $mentions = preg_match_all('~[\'"]members_only/_(?:glass|preview|action|tag)\b~', $source);

            if ($mentions === 0) {
                continue;
            }

            preg_match_all("~include\\('members_only/_(glass|preview|action|tag)\\.html\\.twig'(?:, \\{([^{}]*)\\})?, with_context = false\\)~", $source, $calls, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

            if (count($calls) !== $mentions) {
                $wrong[] = $file->getRelativePathname() . ': not `include(…, {literals}, with_context = false)`';
            }

            foreach ($calls as [, $template, $arguments]) {
                $includes++;
                $allowed = match ($template) {
                    'glass' => self::GLASS_ARGUMENTS,
                    'preview' => ['preview'],
                    'tag' => ['button', 'testid'],
                    default => ['in_modal'],
                };

                foreach ($arguments === null ? [] : explode(',', $arguments) as $argument) {
                    if (preg_match('~^\s*(\w+): (?:\'([\w-]+)\'|true|false)\s*$~', $argument, $parts) !== 1 || !in_array($parts[1], $allowed, true)) {
                        $wrong[] = $file->getRelativePathname() . ': ' . trim($argument);

                        continue;
                    }

                    $value = $parts[2] ?? '';

                    if (($parts[1] === 'feature' && MembersOnlyFeature::tryFrom($value) === null) || ($parts[1] === 'preview' && MembersOnlyPreview::tryFrom($value) === null)) {
                        $wrong[] = $file->getRelativePathname() . ': unknown ' . $value;
                    }
                }
            }
        }

        self::assertGreaterThan(0, $includes, 'The scan found no lock');
        self::assertSame([], $wrong);

        foreach (['_glass', '_preview', '_tag'] as $template) {
            self::assertDoesNotMatchRegularExpression('/logged_user|\bthis\.|\bcomputed\b|\bapp\./', (string) file_get_contents(self::TEMPLATES . "/members_only/{$template}.html.twig"), $template);
        }
    }

    public function testNoLockIsBlurredByHand(): void
    {
        $blurs = [];
        $pictures = [];

        foreach (new Finder()->files()->in([self::TEMPLATES, self::STYLES])->notPath('emails')->name(['*.twig', '*.scss']) as $file) {
            $name = ($file->getExtension() === 'twig' ? 'templates/' : 'styles/') . $file->getRelativePathname();
            // Comments may talk about it
            $source = (string) preg_replace('~\{#.*?#\}|/\*.*?\*/|(?<!:)//[^\n]*~s', '', $file->getContents());

            if (preg_match('/filter:[^;"]*\bblur\(/', $source) === 1) {
                $blurs[] = $name;
            }

            if ($file->getExtension() === 'scss' && preg_match('~[\w-]*placeholder[\w-]*\.(?:png|jpe?g|webp|avif)~', $source, $picture) === 1) {
                $pictures[] = "{$file->getRelativePathname()}: {$picture[0]}";
            }
        }

        self::assertEqualsCanonicalizing(array_keys(self::BLURS), $blurs, 'A members-only lock is members_only/_glass.html.twig. Any other blur gets a row with its reason in BLURS, one that is gone leaves the list');
        self::assertSame([], $pictures, 'Behind a lock is a drawn shape, never a picture of a page');
    }

    public function testNoNewLockUsesTheOldWords(): void
    {
        $templates = [];

        foreach (new Finder()->files()->in(self::TEMPLATES)->name('*.twig') as $file) {
            if (str_contains($file->getContents(), 'membership.members_exclusive_button')) {
                $templates[] = $file->getRelativePathname();
            }
        }

        self::assertEqualsCanonicalizing(self::OLD_WORDS, $templates, 'A lock says what members get (members_only/_glass.html.twig) or is the small tag (_tag.html.twig)');
    }

    public function testTheStopwatchTellsTheRankToMembersOnly(): void
    {
        $browser = self::createClient();
        $page = '/en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_01 . '?new=1';

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $stopwatch = $browser->request('GET', $page)->filter('[data-controller="stopwatch"]');
        self::assertResponseIsSuccessful();
        self::assertNotSame('[]', $stopwatch->attr('data-stopwatch-milestones-value'), 'control: a member gets the names to catch up with');
        self::assertNotSame('[]', $stopwatch->attr('data-stopwatch-solo-times-value'), 'control: a member gets the times for the rank');
        self::assertCount(0, $stopwatch->filter('[data-members-glass]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $stopwatch = $browser->request('GET', $page)->filter('[data-controller="stopwatch"]');
        self::assertResponseIsSuccessful();
        self::assertSame('[]', $stopwatch->attr('data-stopwatch-milestones-value'));
        self::assertSame('[]', $stopwatch->attr('data-stopwatch-solo-times-value'));
        self::assertCount(1, $stopwatch->filter('[data-members-glass="stopwatch_rank"]'));
    }

    /**
     * One render per viewer: what a member sees on the puzzle page is not in the page of anybody else, blurred or not.
     */
    public function testThePuzzlePageKeepsMembersValuesToMembers(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        $page = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;
        // Everybody's chart comes with the fifth time
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_01, 5);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $member = $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        $prediction = trim($member->filter('[data-testid="estimate-card"] .range-bar__range')->text());
        $difficulty = trim($member->filter('#puzzleInsights .part-title + div')->text());
        self::assertNotSame('', $prediction);
        self::assertNotSame('', $difficulty);
        self::assertGreaterThan(0, $member->filter('[' . self::CHART_VALUE . ']')->count(), 'control: a member gets the chart');
        self::assertCount(0, $member->filter('[data-members-glass]'), 'a member sees no lock');
        // How the prediction compares with the own best travels with the live component: a word about a prediction too
        $outlook = 'ownBestOutlook&quot;:&quot;';
        self::assertStringContainsString($outlook, (string) $browser->getResponse()->getContent(), 'control: a member gets it');

        $locks = [
            'free player' => ['prediction', 'puzzle_insights', 'own_tries', 'puzzle_times'],
            'guest' => ['puzzle_insights', 'puzzle_times'],
        ];

        foreach ($locks as $viewer => $expected) {
            if ($viewer === 'guest') {
                $browser->restart();
            } else {
                TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            }

            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            $html = (string) $browser->getResponse()->getContent();

            self::assertStringNotContainsString($prediction, $html, $viewer);
            self::assertStringNotContainsString($difficulty, $html, $viewer);
            self::assertStringNotContainsString(self::CHART_VALUE, $html, $viewer);
            self::assertStringNotContainsString($outlook, $html, $viewer);
            self::assertCount(0, $crawler->filter('[data-outlook], [data-testid="estimate-card-own-best"], [data-testid="estimate-card-more"]'), $viewer);
            self::assertEqualsCanonicalizing($expected, $crawler->filter('[data-members-glass]')->each(static fn (Crawler $lock): string => (string) $lock->attr('data-members-glass')), $viewer);
            self::assertCount(count($expected), $crawler->filter('.members-glass--low'), "{$viewer}: low cards, the page's one button is \"Add a solve\"");
        }
    }

    /**
     * The other pages with a chart behind a lock: its data are in a member's page and in nobody else's. The average time has no
     * lock on a page any more - "How fast" on Statistics is there for members only (PlayerStatisticsControllerTest).
     */
    public function testChartsOfOtherPagesKeepTheirDataToMembers(): void
    {
        $browser = self::createClient();
        $player = PlayerFixture::PLAYER_REGULAR;
        $pages = [
            'result_tries' => '/en/result/' . PuzzleSolvingTimeFixture::TIME_01,
            'event_times' => '/en/events/wjpc-2024',
            'activity_statistics' => "/en/activity-calendar/{$player}",
            'comparison_charts' => '/en/compare?kind=solo&tab=charts',
        ];

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ($pages as $page) {
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertGreaterThan(0, $crawler->filter('[' . self::CHART_VALUE . ']')->count(), "control: a member gets the chart of {$page}");
            self::assertCount(0, $crawler->filter('[data-members-glass]'), "a member sees no lock on {$page}");
        }

        foreach (['free player', 'guest'] as $viewer) {
            $viewer === 'guest' ? $browser->restart() : TestingLogin::asPlayer($browser, $player);

            foreach ($pages as $feature => $page) {
                $crawler = $browser->request('GET', $page);

                if ($viewer === 'guest' && $feature === 'comparison_charts') {
                    self::assertStringNotContainsString(self::CHART_VALUE, (string) $browser->getResponse()->getContent());
                    continue;
                }

                self::assertResponseIsSuccessful($page);
                self::assertCount(1, $crawler->filter("[data-members-glass=\"{$feature}\"]"), "{$viewer}, {$page}");
                self::assertCount(1, $crawler->filter('[data-members-glass]'), "{$viewer}, {$page}: one lock");
                self::assertStringNotContainsString(self::CHART_VALUE, (string) $browser->getResponse()->getContent(), "{$viewer}, {$page}");
            }
        }
    }

    private static function assertOnlyDrawn(Crawler $shape, string $case): void
    {
        self::assertSame('', trim($shape->text()), "{$case}: text behind the glass");
        self::assertGreaterThan(0, $shape->filter('span, path')->count(), "{$case}: nothing is drawn");
        self::assertDoesNotMatchRegularExpression('/\s(?:title|alt|aria-label|style|src|href|data-[\w-]+)=/', $shape->html(), $case);
    }

    /**
     * What is behind the skill tier on a profile is for members, like the tier
     */
    public function testTheSkillTierCardIsForMembersOnly(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO player_skill (id, player_id, pieces_count, skill_score, skill_tier, skill_percentile, confidence, qualifying_puzzles_count, computed_at)
             VALUES (gen_random_uuid(), :id, 500, 0.8, 5, 87.64, 'high', 12, " . TestClock::SQL_NOW . ')',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        $read = static function (null|string $viewer) use ($browser): string {
            $viewer === null ? $browser->getCookieJar()->clear() : TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', '/en/skill-tier/card/' . PlayerFixture::PLAYER_REGULAR, server: ['HTTP_TURBO_FRAME' => 'player-card']);

            return (string) $browser->getResponse()->getContent();
        };

        foreach ([null, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            self::assertDoesNotMatchRegularExpression('/12\.4|87\.6|Expert/', $read($viewer), $viewer ?? 'a guest');
            self::assertResponseStatusCodeSame(404);
        }

        self::assertStringContainsString('Top 12.4%', $read(PlayerFixture::PLAYER_WITH_STRIPE), 'control: a member gets it');
    }

    /**
     * The player card tells a non-member nothing about the months it locks - the numbers are not even read
     */
    public function testThePlayerCardTellsTheMonthsToMembersOnly(): void
    {
        $browser = self::createClient();
        $card = '/en/puzzler-card/' . PlayerFixture::PLAYER_REGULAR;
        self::getContainer()->get(RecalculateCommunityStatsHandler::class)(new RecalculateCommunityStats());
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE community_player_stats SET monthly_solves = '[7301,7302,7303,7304,7305,7306,7307,7308,7309,7310,7311,7312]' WHERE player_id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );

        foreach ([null, PlayerFixture::PLAYER_WITH_FAVORITES] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            $locked = $browser->request('GET', $card)->filter('.players-card');
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('73', $locked->filter('.players-card-months-locked')->html());
            self::assertDoesNotMatchRegularExpression('/73(?:0[1-9]|1[0-2])/', preg_replace('~href="[^"]*"~', '', $locked->html()) ?? '');
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertStringContainsString('7312', $browser->request('GET', $card)->filter('.players-card-bars')->outerHtml(), 'control: a member gets the months');
    }

    private function glass(string $feature, string $size, bool $inModal = false): Crawler
    {
        return new Crawler(self::getContainer()->get(Environment::class)->render('members_only/_glass.html.twig', [
            'feature' => $feature,
            'size' => $size,
            'in_modal' => $inModal,
            'testid' => 'glass',
        ]));
    }

    private function seenBy(string $viewer, string $userAgent = self::WEB): void
    {
        $container = self::getContainer();
        $request = Request::create('/en/', server: ['HTTP_USER_AGENT' => $userAgent]);
        $request->setLocale('en');
        $container->get(RequestStack::class)->push($request);

        if ($viewer === 'guest') {
            TestingViewer::signOut($container);

            return;
        }

        if ($viewer === 'trial used') {
            $container->get(Connection::class)->executeStatement(
                'UPDATE membership SET ends_at = :ended, billing_period_ends_at = NULL WHERE id = :id',
                ['ended' => '2020-01-01 00:00:00', 'id' => MembershipFixture::MEMBERSHIP_ACTIVE],
            );
        }

        TestingViewer::signIn($container, $viewer === 'trial used' ? PlayerFixture::PLAYER_WITH_STRIPE : PlayerFixture::PLAYER_REGULAR);

        $profile = $container->get(RetrieveLoggedUserProfile::class)->getProfile();
        self::assertNotNull($profile);
        self::assertFalse($profile->activeMembership);
        self::assertSame($viewer === 'free player', $profile->canStartFreeTrial());
    }
}
