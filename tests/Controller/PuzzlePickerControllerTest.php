<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class PuzzlePickerControllerTest extends WebTestCase
{
    private const string INSIGHTS_FIELDS = '#puzzlePickerFilters [name="difficulty[]"], #puzzlePickerFilters [name="gap"], #puzzlePickerFilters [name="order"]';

    public function testGuestGetsTheIndexableLandingPageWithADemoCard(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $crawler = $browser->request('GET', '/en/what-to-solve-next');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('<meta name="robots" content="index, follow">', $content);
        self::assertStringContainsString('<link rel="canonical" href="http://localhost/en/what-to-solve-next">', $content);
        self::assertStringContainsString('hreflang="cs"', $content);
        self::assertCount(1, $crawler->filter('h1:contains("What should I solve next?")'));

        // Live demo: one visible card + hidden ones, spin + show more, "1 of N"
        self::assertGreaterThan(1, $crawler->filter('.puzzle-picker-card')->count());
        self::assertCount(1, $crawler->filter('[data-puzzle-picker-reveal-target="card"]:not(.d-none)'));
        self::assertCount(1, $crawler->filter('[data-action="puzzle-picker-reveal#reveal"]'));
        self::assertStringContainsString('matching puzzles', $content);
        self::assertStringContainsString('Pick another', $content);
        self::assertStringContainsString('Show 5 more', $content);

        // Marketing sections + conversion path
        self::assertStringContainsString('How it works', $content);
        self::assertStringContainsString('What you can filter', $content);
        self::assertStringContainsString('For members', $content);
        self::assertStringContainsString('Sign in to pick from your own shelf', $content);
        self::assertGreaterThan(0, $crawler->filter('a[href="/login?return=/en/what-to-solve-next"]')->count());

        // Guests never see personal CTAs or personal data
        self::assertStringNotContainsString('puzzle-stopwatch/', $content);
        self::assertStringNotContainsString('/en/puzzle-add/', $content);
        self::assertGreaterThan(0, $crawler->filter('.puzzle-picker-card a[href="/login?return=/en/what-to-solve-next"]')->count(), 'Guest cards lead to sign-in');
        self::assertCount(1, $crawler->filter('.puzzle-picker-card .btn-primary'), 'One coral button per screen: the first card has it');
        self::assertCount(1, $crawler->filter('[data-puzzle-picker-reveal-target="card"]:not(.d-none) .btn-primary'));
        self::assertCount(2, $crawler->filter('#puzzlePickerFilters fieldset[data-picker-group="personal"][disabled]'), 'Shelf and history groups are disabled for guests');
    }

    public function testEveryLocalePathIsServed(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        foreach (['/co-skladat-dal', '/en/what-to-solve-next', '/es/que-puzzle-armar', '/fr/quel-puzzle-faire', '/de/welches-puzzle-als-naechstes', '/ja/' . rawurlencode('次のパズル')] as $path) {
            $browser->request('GET', $path);

            self::assertResponseIsSuccessful("{$path} should render");
        }
    }

    #[DataProvider('provideNoindexQueries')]
    public function testAnyQueryParameterMakesThePageNoindexButKeepsTheCanonical(string $query): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $browser->request('GET', '/en/what-to-solve-next?' . $query);

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('<meta name="robots" content="noindex, follow">', $content);
        self::assertStringNotContainsString('<meta name="robots" content="index, follow">', $content);
        self::assertStringContainsString('<link rel="canonical" href="http://localhost/en/what-to-solve-next">', $content);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNoindexQueries(): iterable
    {
        yield 'pieces filter' => ['pieces[]=500'];
        yield 'seed only' => ['seed=abcd1234'];
        yield 'brand filter' => ['brand[]=' . ManufacturerFixture::MANUFACTURER_TREFL];
        yield 'garbage' => ['foo=bar'];
    }

    public function testFilterAndSpinLinksAreNofollowAndTheSeedNeverLeaksIntoTheBareUrl(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $crawler = $browser->request('GET', '/en/what-to-solve-next?pieces[]=500&brand[]=' . ManufacturerFixture::MANUFACTURER_TREFL);

        $this->assertResponseIsSuccessful();

        // Chips: pieces + brand, each removing itself, brand chip labelled by name
        self::assertSame(['500 pieces', 'Trefl'], self::chipLabels($crawler));
        self::assertStringNotContainsString('pieces', self::hrefWithout($crawler, '500 pieces'));
        self::assertStringContainsString('brand', self::hrefWithout($crawler, '500 pieces'));

        $crawler->filter('.puzzle-picker-filter-bar a, a:contains("Pick another")')->each(static function (Crawler $link): void {
            self::assertSame('nofollow', $link->attr('rel'), 'Every filter/spin link is nofollow');
        });

        $spin = $crawler->filter('a:contains("Pick another")');
        self::assertCount(1, $spin);
        self::assertMatchesRegularExpression('/seed=[a-z0-9]{4,16}/', (string) $spin->attr('href'));
        self::assertStringContainsString('pieces', (string) $spin->attr('href'), 'Spinning keeps the filters');

        // Reset goes to the bare canonical URL
        self::assertCount(1, $crawler->filter('.filter-bar a[href="/en/what-to-solve-next"]'));
    }

    public function testSignedInPlayerGetsTheToolWithTheirOwnData(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/what-to-solve-next?seed=abcd1234');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('<meta name="robots" content="noindex, follow">', $content);
        self::assertCount(1, $crawler->filter('h1:contains("What should I solve next?")'));
        self::assertStringNotContainsString('How it works', $content, 'No marketing sections for signed-in players');

        // PLAYER_REGULAR's shelf has 7 pickable puzzles - 6 cards, "1 of 7"
        self::assertCount(6, $crawler->filter('.puzzle-picker-card'));
        self::assertStringContainsString('of 7 matching puzzles', $content);

        // Personal CTAs + personal history on every card of a fully solved shelf
        self::assertCount(6, $crawler->filter('.puzzle-picker-card a[href*="/en/puzzle-stopwatch/"]'));
        self::assertCount(6, $crawler->filter('.puzzle-picker-card a[href*="/en/puzzle-add/"]'));
        self::assertCount(1, $crawler->filter('.puzzle-picker-card .btn-primary[href*="/en/puzzle-stopwatch/"]'), 'Only the first card has the coral button');
        self::assertCount(5, $crawler->filter('.puzzle-picker-card .btn-outline-primary[href*="/en/puzzle-stopwatch/"]'));
        self::assertStringContainsString('solved', $content);
        self::assertStringContainsString('In Collection', $content);

        // Default shelf chip with a widening ×
        self::assertSame(['My collection'], self::chipLabels($crawler));
        self::assertStringContainsString('source=any', self::hrefWithout($crawler, 'My collection'));

        // Personal filter groups are enabled
        self::assertCount(0, $crawler->filter('#puzzlePickerFilters fieldset[data-picker-group="personal"][disabled]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="source"][value="mine"][checked]'));
    }

    public function testEmptyStateWhenNothingMatches(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // Everything on PLAYER_REGULAR's shelf is solved
        $crawler = $browser->request('GET', '/en/what-to-solve-next?solved=never');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertCount(0, $crawler->filter('.puzzle-picker-card'));
        self::assertStringContainsString('Nothing matches these filters', $content);
        // Reset is the bare URL; "all puzzles" keeps the mood and only widens the pool
        self::assertCount(1, $crawler->filter('.nothing-here a[href="/en/what-to-solve-next"]:contains("Reset filters")'));
        self::assertCount(0, $crawler->filter('.filter-bar .filter-clear'), 'Never two of them in view');
        $widen = $crawler->filter('.nothing-here a:contains("Pick from all puzzles")');
        self::assertCount(1, $widen);
        self::assertStringContainsString('solved=never', (string) $widen->attr('href'));
        self::assertStringContainsString('source=any', (string) $widen->attr('href'));
        self::assertStringContainsString('seed=', (string) $widen->attr('href'), 'Widening keeps the seed');
    }

    public function testBorrowedPuzzlesAreTheShelfOfAPlayerWithoutCollectionItems(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/what-to-solve-next?seed=abcd1234');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        // Two borrowed puzzles are the whole shelf: 2 cards, "1 of 2", "Show 1 more"
        self::assertCount(2, $crawler->filter('.puzzle-picker-card'));
        self::assertStringContainsString('of 2 matching puzzles', $content);
        self::assertStringContainsString('Borrowed', $content);
        self::assertCount(1, $crawler->filter('button:contains("Show 1 more")'));
    }

    public function testGuestPersonalFiltersAreIgnored(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $crawler = $browser->request('GET', '/en/what-to-solve-next?source=mine&solved=never&lent=1');

        $this->assertResponseIsSuccessful();
        self::assertGreaterThan(1, $crawler->filter('.puzzle-picker-card')->count(), 'A guest still gets the demo from all puzzles');
        self::assertSame([], self::chipLabels($crawler), 'No personal chips for guests');
        self::assertCount(0, $crawler->filter('.filter-bar [data-filter-opens="source"], .filter-bar [data-filter-opens="solved"]'));
    }

    public function testEntryPointsLinkToThePicker(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $crawler = $browser->request('GET', '/en/puzzle');
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a.puzzle-picker-entry[href="/en/what-to-solve-next"]'), 'Small button next to the H1 of the puzzle overview');
        self::assertCount(1, $crawler->filter('footer a[href="/en/what-to-solve-next"]:contains("What should I solve next?")'), 'Footer link (with the NEW badge)');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-library/' . PlayerFixture::PLAYER_REGULAR);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a.puzzle-picker-entry[href="/en/what-to-solve-next"]'), 'Library header button on the own library');
        self::assertCount(1, $crawler->filter('.dropdown-menu a[href="/en/what-to-solve-next"]:contains("What next?")'), 'Profile dropdown item');
        self::assertCount(1, $crawler->filter('#desk-me a[href="/en/what-to-solve-next"]'), 'The computer\'s menu Me');
        self::assertCount(4, $crawler->filter('a[href="/en/what-to-solve-next"]'), 'Header button + dropdown item + Me + footer link');

        $crawler = $browser->request('GET', '/en/puzzle-library/' . PlayerFixture::PLAYER_WITH_STRIPE);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a.puzzle-picker-entry'), 'No header button on somebody else\'s library');
        self::assertCount(3, $crawler->filter('a[href="/en/what-to-solve-next"]'), 'Only the dropdown item, Me and the footer link');
    }

    public function testStaticSitemapContainsThePickerInEveryLocale(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $browser->request('GET', '/sitemap-static.xml');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('/en/what-to-solve-next</loc>', $content);
        self::assertStringContainsString('/co-skladat-dal</loc>', $content);
        self::assertStringContainsString('/de/welches-puzzle-als-naechstes</loc>', $content);
    }

    // ---------------------------------------------------------------------------------------------
    // Insights layer: member / non-member / guest / opted-out member
    // ---------------------------------------------------------------------------------------------

    public function testMemberSeesDifficultyAndTheirPredictionOnTheCard(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->recalculateIntelligence($browser);

        // PLAYER_WITH_STRIPE's 500-piece shelf: 500_01, 500_02 (scored, solved by her -> personal
        // predictions), 500_04 (a few difficulty indices -> a shrunk statistical prediction, model v3),
        // 500_05 (no index -> no prediction shown)
        $crawler = $browser->request('GET', '/en/what-to-solve-next?pieces[]=500&seed=abcd1234');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertCount(4, $crawler->filter('.puzzle-picker-card'));
        // The difficulty is a sign on the picture - of a puzzle without one too - and its word beside the pieces; the estimate line keeps its chip for the sheet
        $corners = $crawler->filter('.puzzle-picker-card [data-testid="difficulty-corner"]');
        self::assertCount(4, $corners);
        self::assertCount(2, $corners->reduce(static fn (Crawler $corner): bool => $corner->attr('title') === 'Average'), 'Difficulty tier on the two scored puzzles');
        self::assertStringContainsString('Average', (string) $corners->filter('[title="Average"]')->attr('aria-label'));
        $words = $crawler->filter('.puzzle-picker-card [data-testid="picker-difficulty"]')->each(static fn (Crawler $word): string => $word->text());
        self::assertCount(2, array_keys($words, 'Average', true), 'In words too: a title is out of reach on a phone');
        self::assertCount(0, $crawler->filter('.puzzle-picker-card .est-line > [data-testid="difficulty-level"]'));
        // The personal estimate line (docs/features/insights/estimates.md) on the three puzzles with a prediction, "no
        // prediction" on the fourth
        self::assertCount(3, $crawler->filter('.puzzle-picker-card .puzzle-picker-estimate [data-testid="estimate-line"]'), 'An estimate on the three puzzles with a prediction');
        self::assertCount(1, $crawler->filter('.puzzle-picker-card .puzzle-picker-prediction-unavailable'));
        // "vs your best" only for a difference of at least the shown time's rounding step (5 min under an hour): her two
        // solved puzzles are within it, so no card claims a difference the rounded time cannot show
        self::assertCount(0, $crawler->filter('.puzzle-picker-card .puzzle-picker-prediction-vs-best'));
        self::assertCount(0, $crawler->filter('.puzzle-picker-prediction-locked'));
        self::assertCount(0, $crawler->filter('.puzzle-picker-prediction-opted-out'));

        // Every filter there, nothing locked, the personal budget engine
        self::assertCount(0, $crawler->filter('#puzzlePickerFilters [data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(6, $crawler->filter('#puzzlePickerFilters input[name="difficulty[]"]'));
        self::assertCount(3, $crawler->filter('#puzzlePickerFilters input[name="gap"]'));
        self::assertCount(3, $crawler->filter('#puzzlePickerFilters input[name="order"]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="predicted_max"]'));
        self::assertStringContainsString('Based on your own predicted time', $crawler->filter('.puzzle-picker-budget-engine')->text());
        self::assertStringContainsString('only puzzles with enough data', strtolower($content));

        // "Beat my record" preset is a real link (next to the five free presets)
        self::assertCount(6, $crawler->filter('a.puzzle-picker-preset'));
        $preset = $crawler->filter('a.puzzle-picker-preset[data-preset="beat_my_record"]');
        self::assertCount(1, $preset);
        self::assertStringContainsString('solved=before', (string) $preset->attr('href'));
        self::assertStringContainsString('gap=slower', (string) $preset->attr('href'));
        self::assertStringContainsString('order=gap_slower', (string) $preset->attr('href'));
    }

    public function testMemberInsightsFiltersAreAppliedAndShownAsChips(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->recalculateIntelligence($browser);

        // PLAYER_WITH_STRIPE has one attempt on each scored puzzle and beat every prediction -> "faster"
        $crawler = $browser->request('GET', '/en/what-to-solve-next?source=any&solved=before&gap=faster&gap_min=2&order=gap_faster&difficulty[]=3&predicted_max=90&seed=abcd1234');

        $this->assertResponseIsSuccessful();

        $labels = self::chipLabels($crawler);

        self::assertContains('Solved before', $labels);
        self::assertContains('Up to 90 min', $labels);
        self::assertContains('Average', $labels);
        self::assertContains('Faster than predicted by 2+ min', $labels);
        self::assertContains('Order: largest gap (I\'m faster)', $labels);

        // Every card that comes back is a scored puzzle she solved and is faster on than predicted
        $cardCount = $crawler->filter('.puzzle-picker-card')->count();
        self::assertGreaterThan(0, $cardCount);
        self::assertCount($cardCount, $crawler->filter('.puzzle-picker-card [data-testid="difficulty-corner"][title="Average"]'));
        self::assertCount($cardCount, $crawler->filter('.puzzle-picker-card .puzzle-picker-estimate'));
        // Faster than predicted by 2+ min, but within the shown time's rounding step (5 min under an hour) on every card:
        // the estimate line says nothing about her best then (PersonalEstimate::stepSeconds())
        self::assertCount(0, $crawler->filter('.puzzle-picker-card .puzzle-picker-prediction-vs-best'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="gap"][value="faster"][checked]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="order"][value="gap_faster"][checked]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="difficulty[]"][value="3"][checked]'));
        self::assertSame('2', $crawler->filter('#puzzlePickerFilters input[name="gap_min"]')->attr('value'));
        self::assertSame('90', $crawler->filter('#puzzlePickerFilters input[name="predicted_max"]')->attr('value'));

        // The preset chip is highlighted when its filters are active - and only that one
        $crawler = $browser->request('GET', '/en/what-to-solve-next?solved=before&gap=slower&order=gap_slower');
        $this->assertResponseIsSuccessful();
        self::assertSame('true', $crawler->filter('a.puzzle-picker-preset[data-preset="beat_my_record"]')->attr('aria-current'));
        self::assertCount(1, $crawler->filter('a.puzzle-picker-preset[aria-current="true"]'));
    }

    public function testNonMemberGetsOneLockedPredictionRowPerCardAndALockedInsightsGroup(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->recalculateIntelligence($browser);

        // Insights params in the URL are ignored server-side: still the whole 7-puzzle shelf
        $crawler = $browser->request('GET', '/en/what-to-solve-next?gap=slower&order=gap_slower&difficulty[]=3&seed=abcd1234');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertCount(6, $crawler->filter('.puzzle-picker-card'));
        self::assertStringContainsString('of 7 matching puzzles', $content);
        self::assertSame(['My collection'], self::chipLabels($crawler), 'Only the default shelf chip - no insights chips');

        // Exactly one lock per card, no difficulty, no prediction numbers
        self::assertCount(6, $crawler->filter('.puzzle-picker-card .puzzle-picker-prediction-locked [data-bs-target="#membersExclusiveModal"]'));
        self::assertStringContainsString('Your time prediction', $content);
        self::assertCount(0, $crawler->filter('.puzzle-picker-card [data-testid="difficulty-corner"], .puzzle-picker-card [data-testid="picker-difficulty"]'));
        self::assertCount(0, $crawler->filter('.puzzle-picker-prediction'));
        self::assertCount(0, $crawler->filter('.puzzle-picker-prediction-unavailable'));
        self::assertCount(0, $crawler->filter('.puzzle-picker-prediction-opted-out'));
        self::assertStringNotContainsString('Your prediction:', $content);

        // One lock for difficulty and everything compared with a prediction, no field behind it; budget on the community engine
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters [data-testid="filter-locked-insights"][data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(0, $crawler->filter(self::INSIGHTS_FIELDS));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="predicted_max"]:not([disabled])'), 'The time budget stays free');
        self::assertStringContainsString('community average', $crawler->filter('.puzzle-picker-budget-engine')->text());

        // "Beat my record" is the lock -> members modal, not a link; the free presets stay links
        self::assertCount(0, $crawler->filter('a.puzzle-picker-preset[data-preset="beat_my_record"]'));
        self::assertCount(1, $crawler->filter('button.puzzle-picker-preset[data-preset="beat_my_record"][data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(5, $crawler->filter('a.puzzle-picker-preset'));
    }

    public function testGuestSeesNeitherPredictionNorLockOnTheCards(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $crawler = $browser->request('GET', '/en/what-to-solve-next?gap=slower&difficulty[]=3&order=gap_slower&predicted_max=60');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertGreaterThan(0, $crawler->filter('.puzzle-picker-card')->count());
        self::assertCount(0, $crawler->filter('.puzzle-picker-prediction, .puzzle-picker-prediction-locked, .puzzle-picker-prediction-unavailable, .puzzle-picker-prediction-opted-out, .puzzle-picker-card [data-testid="difficulty-corner"]'));
        self::assertStringNotContainsString('members only', $content);

        // The same lock as on the puzzle database, no field behind it; no presets
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters [data-testid="filter-locked-insights"]'));
        self::assertCount(0, $crawler->filter(self::INSIGHTS_FIELDS));
        self::assertCount(0, $crawler->filter('.puzzle-picker-preset'));

        // The community budget is the only insights-adjacent filter a guest keeps
        self::assertSame(['Up to 60 min'], self::chipLabels($crawler));
    }

    public function testMemberWhoOptedOutOfPredictionsKeepsDifficultyButGetsNoPrediction(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->recalculateIntelligence($browser);

        // No fixture player has opted out - flip the flag inside the test transaction
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET time_predictions_opted_out = true WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $crawler = $browser->request('GET', '/en/what-to-solve-next?pieces[]=500&gap=slower&order=gap_slower&difficulty[]=3&seed=abcd1234');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        // Difficulty filter applied (2 scored 500-piece puzzles on her shelf), gap/order stripped
        self::assertCount(2, $crawler->filter('.puzzle-picker-card'));
        self::assertCount(2, $crawler->filter('.puzzle-picker-card [data-testid="difficulty-corner"][title="Average"]'));
        self::assertEqualsCanonicalizing(['My collection', '500 pieces', 'Average'], self::chipLabels($crawler));

        // Opt-out notice instead of the prediction, on every card
        self::assertCount(2, $crawler->filter('.puzzle-picker-card .puzzle-picker-prediction-opted-out'));
        self::assertCount(0, $crawler->filter('.puzzle-picker-prediction'));
        self::assertCount(0, $crawler->filter('.puzzle-picker-prediction-locked'));
        self::assertStringContainsString('You have opted out of time predictions', $content);
        self::assertGreaterThan(0, $crawler->filter('.puzzle-picker-prediction-opted-out a[href$="/settings/features#feature-time-predictions"]')->count(), 'Link to the settings');

        // Difficulty on, nothing compared with a prediction but the notice, community budget engine
        self::assertCount(6, $crawler->filter('#puzzlePickerFilters input[name="difficulty[]"]'));
        self::assertCount(0, $crawler->filter('#puzzlePickerFilters [name="gap"], #puzzlePickerFilters [name="order"]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters .puzzle-picker-insights-opted-out'));
        self::assertStringContainsString('community average', $crawler->filter('.puzzle-picker-budget-engine')->text());

        // "Beat my record" is muted, neither a link nor the members lock; the free presets stay links
        self::assertCount(0, $crawler->filter('a.puzzle-picker-preset[data-preset="beat_my_record"]'));
        self::assertCount(0, $crawler->filter('button.puzzle-picker-preset'));
        self::assertCount(1, $crawler->filter('span.puzzle-picker-preset[data-preset="beat_my_record"]'));
        self::assertCount(5, $crawler->filter('a.puzzle-picker-preset'));
    }

    // ---------------------------------------------------------------------------------------------
    // Precision filters, collections, presets
    // ---------------------------------------------------------------------------------------------

    public function testPrecisionFiltersRenderAsChipsAndFillTheForm(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/what-to-solve-next?source=any&lent=1&solved_min=2&solved_max=5&since=6&since_unit=m&since_require_solved=1&my_time=fastest&my_time_op=gt&my_time_minutes=45&community=few&seed=abcd1234');

        $this->assertResponseIsSuccessful();

        self::assertEqualsCanonicalizing(
            ['Solved 2–5×', 'Solved, but not in the last 6 months', 'Fastest over 45 min', 'Incl. lent out', 'Few results (≤ 5)'],
            self::chipLabels($crawler),
        );

        // Every chip removes exactly itself
        $withoutSince = self::hrefWithout($crawler, 'Solved, but not in the last 6 months');
        self::assertStringNotContainsString('since', $withoutSince);
        self::assertStringContainsString('my_time=fastest', $withoutSince);
        self::assertStringContainsString('solved_min=2', $withoutSince);
        self::assertStringContainsString('community=few', $withoutSince);

        // The form shows the state back
        self::assertSame('2', $crawler->filter('#puzzlePickerFilters input[name="solved_min"]')->attr('value'));
        self::assertSame('5', $crawler->filter('#puzzlePickerFilters input[name="solved_max"]')->attr('value'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="solved"][value="any"][checked]'));
        self::assertSame('6', $crawler->filter('#puzzlePickerFilters input[name="since"]')->attr('value'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters select[name="since_unit"] option[value="m"][selected]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="since_require_solved"][checked]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters select[name="my_time"] option[value="fastest"][selected]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters select[name="my_time_op"] option[value="gt"][selected]'));
        self::assertSame('45', $crawler->filter('#puzzlePickerFilters input[name="my_time_minutes"]')->attr('value'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="community"][value="few"][checked]'));
        self::assertCount(4, $crawler->filter('#puzzlePickerFilters input[name="community"]'));

        // The named shapes keep their radio; the count inputs stay blank
        $crawler = $browser->request('GET', '/en/what-to-solve-next?solved=never&since=10');
        $this->assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing(['My collection', 'Never solved', 'Not solved in the last 10 days'], self::chipLabels($crawler));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="solved"][value="never"][checked]'));
        self::assertSame('', $crawler->filter('#puzzlePickerFilters input[name="solved_min"]')->attr('value'));
        self::assertSame('', $crawler->filter('#puzzlePickerFilters input[name="solved_max"]')->attr('value'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters select[name="since_unit"] option[value="d"][selected]'));
    }

    public function testFreePresetsAreLinksAndTheActiveOneIsHighlighted(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/what-to-solve-next');
        $this->assertResponseIsSuccessful();

        $presets = $crawler->filter('.puzzle-picker-presets .puzzle-picker-preset');
        self::assertCount(6, $presets);
        self::assertSame(
            ['surprise_me', 'something_new', 'quick_one', 'dust_off', 'rating_grind', 'beat_my_record'],
            $presets->each(static fn (Crawler $preset): string => (string) $preset->attr('data-preset')),
        );
        self::assertSame(['Surprise me', 'Something new', 'Quick one', 'Dust off the shelf', 'Rating grind', 'Beat my record'], $presets->each(static fn (Crawler $preset): string => trim($preset->text())));

        $crawler->filter('a.puzzle-picker-preset')->each(static function (Crawler $preset): void {
            self::assertSame('nofollow', $preset->attr('rel'));
        });

        // The bare default *is* "Surprise me"
        self::assertSame('true', $crawler->filter('a.puzzle-picker-preset[data-preset="surprise_me"]')->attr('aria-current'));
        self::assertCount(1, $crawler->filter('.puzzle-picker-preset[aria-current="true"]'));

        self::assertStringContainsString('predicted_max=60', (string) $crawler->filter('a.puzzle-picker-preset[data-preset="quick_one"]')->attr('href'));
        self::assertStringContainsString('since=6', (string) $crawler->filter('a.puzzle-picker-preset[data-preset="dust_off"]')->attr('href'));
        self::assertStringContainsString('since_unit=m', (string) $crawler->filter('a.puzzle-picker-preset[data-preset="dust_off"]')->attr('href'));
        self::assertStringContainsString('community=rated', (string) $crawler->filter('a.puzzle-picker-preset[data-preset="rating_grind"]')->attr('href'));

        // Following a preset highlights it (and only it)
        $crawler = $browser->click($crawler->filter('a.puzzle-picker-preset[data-preset="dust_off"]')->link());
        $this->assertResponseIsSuccessful();
        self::assertSame('true', $crawler->filter('.puzzle-picker-preset[data-preset="dust_off"]')->attr('aria-current'));
        self::assertCount(1, $crawler->filter('.puzzle-picker-preset[aria-current="true"]'));
        self::assertContains('Solved, but not in the last 6 months', self::chipLabels($crawler));

        $crawler = $browser->request('GET', '/en/what-to-solve-next?solved=never&pieces[]=500&community=rated&seed=abcd1234');
        self::assertSame('true', $crawler->filter('.puzzle-picker-preset[data-preset="rating_grind"]')->attr('aria-current'));

        // A tweak on top of a preset switches the highlight off
        $crawler = $browser->request('GET', '/en/what-to-solve-next?solved=never&pieces[]=500&pieces[]=1000&community=rated');
        self::assertCount(0, $crawler->filter('.puzzle-picker-preset[aria-current="true"]'));
    }

    public function testTheSeededUrlReproducesTheSameDraw(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $crawler = $browser->request('GET', '/en/what-to-solve-next?pieces[]=500&seed=abcd1234');
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.puzzle-picker-share'), 'The picker has no share button');

        $first = $crawler->filter('.puzzle-picker-card a.h5')->first()->attr('href');
        $again = $browser->request('GET', '/en/what-to-solve-next?pieces[]=500&seed=abcd1234');
        self::assertSame($first, $again->filter('.puzzle-picker-card a.h5')->first()->attr('href'), 'Same seed, same first card');
    }

    public function testSignedInBareVisitIsTheIntroWithASurpriseMeCta(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/what-to-solve-next');
        $this->assertResponseIsSuccessful();

        // No puzzle yet: presets, the filter button and one primary "Surprise me" CTA; nothing is remembered
        self::assertCount(1, $crawler->filter('.puzzle-picker-intro'));
        self::assertCount(0, $crawler->filter('.puzzle-picker-card'));
        self::assertCount(0, $crawler->filter('.filter-clear'));
        $browser->request('GET', '/en/what-to-solve-next?pieces[]=500&solved=before');
        $crawler = $browser->request('GET', '/en/what-to-solve-next');
        self::assertSame(['My collection'], self::chipLabels($crawler), 'A bare visit never carries previous filters');
        self::assertCount(1, $crawler->filter('.puzzle-picker-intro'));
        self::assertCount(1, $crawler->filter('.puzzle-picker-presets'));
        self::assertCount(1, $crawler->filter('button[data-testid="filters-button"][aria-controls="puzzlePickerFilters"]'));
        $cta = $crawler->filter('a.puzzle-picker-intro-surprise');
        self::assertCount(1, $cta);
        self::assertMatchesRegularExpression('#^/en/what-to-solve-next\\?source=mine&seed=[a-z0-9]{8}$#', (string) $cta->attr('href'));

        // Following it draws from the shelf (the "Surprise me" preset)
        $crawler = $browser->request('GET', (string) $cta->attr('href'));
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.puzzle-picker-intro'));
        self::assertGreaterThan(0, $crawler->filter('.puzzle-picker-card')->count());
        self::assertCount(1, $crawler->filter('.puzzle-picker-presets .puzzle-picker-preset[aria-current="true"][data-preset="surprise_me"]'));
    }

    public function testSignedInDrawWithoutSeedRedirectsToTheSeededUrl(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // A preset / filter-form URL has no seed yet: one redirect puts it into the address bar,
        // so the back button and the cards' return links reproduce this very draw
        $browser->request('GET', '/en/what-to-solve-next?solved=never&pieces[]=500');
        $this->assertResponseRedirects();
        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/en/what-to-solve-next\\?solved=never&pieces%5B0%5D=500&seed=[a-z0-9]{8}$#', $location);

        // The seeded URL renders (no further redirect) and the puzzle-detail link returns to it
        $crawler = $browser->request('GET', $location);
        $this->assertResponseIsSuccessful();
        $detail = $crawler->filter('.puzzle-picker-card a:contains("Puzzle detail")')->first();
        if ($detail->count() > 0) {
            self::assertStringContainsString('return=' . rawurlencode($location), (string) $detail->attr('href'));
        }
    }

    public function testSignedInLinksThatStartADrawCarryAFreshSeedSoTheyNeverRedirect(): void
    {
        // In the apps a redirected visit renders the page twice and the second render cut the drumroll off (tester
        // report 2026-12-09): presets, chips and the filter form carry the page's next seed, so they land directly
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/what-to-solve-next?pieces[]=500&solved=never&seed=abcd1234');
        $this->assertResponseIsSuccessful();

        $links = $crawler->filter('a.puzzle-picker-preset, .puzzle-picker-filter-bar .filter-pill-remove');
        self::assertGreaterThan(5, $links->count());
        $links->each(static function (Crawler $link): void {
            $href = (string) $link->attr('href');
            self::assertMatchesRegularExpression('/[?&]seed=[a-z0-9]{8}(&|$)/', $href);
            self::assertStringNotContainsString('seed=abcd1234', $href, 'A new draw, not the current one again');
        });

        $seedField = $crawler->filter('#puzzlePickerFilters form input[type="hidden"][name="seed"]');
        self::assertCount(1, $seedField);
        self::assertMatchesRegularExpression('/^[a-z0-9]{8}$/', (string) $seedField->attr('value'));
        self::assertNotSame('abcd1234', $seedField->attr('value'));

        $browser->request('GET', (string) $crawler->filter('a.puzzle-picker-preset[data-preset="dust_off"]')->attr('href'));
        $this->assertResponseIsSuccessful();
    }

    public function testGuestsNeverGetASessionFromThePicker(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        foreach (['/en/what-to-solve-next', '/en/what-to-solve-next?since=6&since_unit=m&pieces[]=500'] as $url) {
            $browser->request('GET', $url);

            $this->assertResponseIsSuccessful();
            self::assertSame([], $browser->getResponse()->headers->getCookies(), "{$url} must not set a cookie");
            self::assertFalse($browser->getRequest()->hasSession() && $browser->getRequest()->getSession()->isStarted(), "{$url} must not start a session");
        }

        $crawler = $browser->request('GET', '/en/what-to-solve-next?pieces[]=500');
        self::assertCount(1, $crawler->filter('.filter-bar a.filter-clear[href="/en/what-to-solve-next"]'), 'Reset link is the bare URL');
    }

    public function testMemberPicksFromSpecificCollections(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        // System collection (sentinel) + "My Trefl Collection": 1000_02, 500_02, 1000_04, 1000_05
        $crawler = $browser->request('GET', '/en/what-to-solve-next?collections[]=' . Collection::SYSTEM_ID . '&collections[]=' . CollectionFixture::COLLECTION_STRIPE_TREFL . '&seed=abcd1234');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertCount(4, $crawler->filter('.puzzle-picker-card'));
        self::assertStringContainsString('of 4 matching puzzles', $content);
        self::assertEqualsCanonicalizing(['Puzzle Collection', 'My Trefl Collection'], self::chipLabels($crawler), 'Collection chips replace the shelf chip');

        // Chips remove one collection at a time
        $withoutTrefl = self::hrefWithout($crawler, 'My Trefl Collection');
        self::assertStringContainsString(rawurlencode(Collection::SYSTEM_ID), $withoutTrefl);
        self::assertStringNotContainsString(CollectionFixture::COLLECTION_STRIPE_TREFL, $withoutTrefl);

        // The sheet: checkbox list, system first, the two picked ones checked
        $checkboxes = $crawler->filter('#puzzlePickerFilters input[name="collections[]"]');
        self::assertCount(3, $checkboxes);
        self::assertSame(Collection::SYSTEM_ID, $checkboxes->first()->attr('value'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="collections[]"][value="' . Collection::SYSTEM_ID . '"][checked]'));
        self::assertCount(1, $crawler->filter('#puzzlePickerFilters input[name="collections[]"][value="' . CollectionFixture::COLLECTION_STRIPE_TREFL . '"][checked]'));
        self::assertCount(0, $crawler->filter('#puzzlePickerFilters input[name="collections[]"][value="' . CollectionFixture::COLLECTION_PUBLIC . '"][checked]'));
        self::assertStringContainsString('Puzzle Collection', $crawler->filter('#filter-part-collections')->text());
        self::assertStringContainsString('My Ravensburger Collection', $crawler->filter('#filter-part-collections')->text());
        self::assertCount(0, $crawler->filter('[data-testid="filter-locked-collections"]'));

        // The empty state's "all puzzles" keeps the mood but drops the collections (they imply the shelf)
        $crawler = $browser->request('GET', '/en/what-to-solve-next?collections[]=' . CollectionFixture::COLLECTION_STRIPE_TREFL . '&pieces[]=9000');
        self::assertCount(0, $crawler->filter('.puzzle-picker-card'));
        $widen = $crawler->filter('.nothing-here a:contains("Pick from all puzzles")');
        self::assertCount(1, $widen);
        self::assertStringContainsString('source=any', (string) $widen->attr('href'));
        self::assertStringContainsString('pieces', (string) $widen->attr('href'));
        self::assertStringNotContainsString('collections', (string) $widen->attr('href'));
    }

    public function testNonMembersAndGuestsSeeTheCollectionsFilterLocked(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // A crafted URL is ignored: the whole shelf, no collection chips
        $crawler = $browser->request('GET', '/en/what-to-solve-next?collections[]=' . CollectionFixture::COLLECTION_PRIVATE . '&seed=abcd1234');
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('of 7 matching puzzles', (string) $browser->getResponse()->getContent());
        self::assertEqualsCanonicalizing(['My collection'], self::chipLabels($crawler));
        self::assertCount(0, $crawler->filter('#puzzlePickerFilters input[name="collections[]"]'));
        self::assertCount(1, $crawler->filter('[data-testid="filter-locked-collections"][data-bs-target="#membersExclusiveModal"]'));

        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->followRedirects();
        $crawler = $browser->request('GET', '/en/what-to-solve-next?collections[]=' . Collection::SYSTEM_ID);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#puzzlePickerFilters input[name="collections[]"]'));
        self::assertCount(0, $crawler->filter('[data-testid="filter-locked-collections"]'), 'A guest has no collections to choose from');
    }

    /**
     * @return list<string> the chosen filters' pills
     */
    private static function chipLabels(Crawler $crawler): array
    {
        return $crawler->filter('.puzzle-picker-filter-bar .filter-pill--chosen .filter-pill-words')->each(static fn (Crawler $words): string => $words->text());
    }

    /**
     * Where a chosen filter's × leads
     */
    private static function hrefWithout(Crawler $crawler, string $label): string
    {
        $remove = $crawler->filter('.puzzle-picker-filter-bar .filter-pill--chosen')
            ->reduce(static fn (Crawler $pill): bool => $pill->filter('.filter-pill-words')->text() === $label)
            ->filter('a.filter-pill-remove');
        self::assertCount(1, $remove, $label);
        self::assertSame('nofollow', $remove->attr('rel'));

        return (string) $remove->attr('href');
    }

    /**
     * Baselines / difficulties / ratios are computed by the 15-minute cron in production;
     * tests build them on demand (rolled back with the test transaction).
     */
    private function recalculateIntelligence(KernelBrowser $browser): void
    {
        $browser->getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
    }
}
