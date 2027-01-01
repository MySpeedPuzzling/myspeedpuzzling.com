<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\ResultDateFormatter;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\ComparisonSubjectFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\DatePrecision;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The compare page (docs/features/player-comparison.md). Fixture line-ups (ComparisonSubjectFixture):
 * PLAYER_REGULAR (free) - Solo: himself + PLAYER_WITH_STRIPE, at the free cap;
 * PLAYER_WITH_STRIPE (member) - Solo: herself + PLAYER_ADMIN + PLAYER_REGULAR, Pairs: the PLAYER_REGULAR & PLAYER_PRIVATE
 * pair (added last).
 */
final class ComparisonControllerTest extends WebTestCase
{
    use ComparisonSeeding;
    use QueryCountAssertions;

    private const string STRIPE_REF = 'p-' . PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ADMIN_REF = 'p-' . PlayerFixture::PLAYER_ADMIN;
    private const string REGULAR_REF = 'p-' . PlayerFixture::PLAYER_REGULAR;

    public function testAnonymousVisitorIsSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/compare');

        self::assertResponseRedirects();
    }

    public function testMemberComparesTheirSoloLineUpInALeagueTable(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/compare?kind=solo');

        self::assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorExists('meta[name="robots"][content="noindex, nofollow"]');

        self::assertSame(['You', 'Admin User', 'John Doe'], self::chipNames($crawler));
        self::assertSame('3 / 10', trim($crawler->filter('[data-testid="comparison-cap"]')->text()));
        self::assertCount(3, $crawler->filter('[data-testid="comparison-league-row"]'));
        self::assertSame(['#', 'Player', 'Wins', 'Solved', 'Gap'], self::leagueColumns($crawler));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-head-to-head"]'));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-view-switch"]'));
        // Table by default; the pair picker only where the pair matters (lead/lag sort, charts) - not above the list
        self::assertCount(1, $crawler->filter('[data-testid="comparison-table"]'));
        self::assertCount(0, $crawler->filter('[data-testid^="comparison-pair-"]'));
        // "+ Add" first, seen without scrolling the strip
        self::assertSame('comparison-add', $crawler->filter('[data-testid="comparison-line-up"] > *')->first()->attr('data-testid'));
        // Members remove themselves too
        self::assertCount(3, $crawler->filter('[data-testid="comparison-chip-remove"]'));
        self::assertGreaterThan(0, $crawler->filter('[data-testid="comparison-row"]')->count());
        // The time opens the result detail (all attempts) in the modal
        self::assertStringStartsWith('/en/result/', (string) $crawler->filter('[data-testid="comparison-row"] .cmp-time')->first()->attr('href'));
        self::assertSame('modal-frame', $crawler->filter('[data-testid="comparison-row"] .cmp-time')->first()->attr('data-turbo-frame'));
    }

    /**
     * A word that may have no room beside the numbers on a small phone: then they stand under the names (_comparison.scss).
     * The parts of a name with a hyphen count one by one, it may break there.
     */
    public function testALongNameMayPutTheNumbersUnderTheNames(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $connection = self::getContainer()->get(Connection::class);

        foreach (['Annabella-Magdalena Fox' => 0, 'Ada Wolfensberger' => 1] as $name => $expected) {
            $connection->update('player', ['name' => $name], ['id' => PlayerFixture::PLAYER_ADMIN]);

            $league = $browser->request('GET', '/en/compare?kind=solo')->filter('[data-testid="comparison-league"]');

            self::assertStringContainsString($name, $league->text());
            self::assertCount($expected, $league->filter('.cmp-league--long-name'), $name);
        }
    }

    public function testTheLineUpAddedToLastOpensAndTheSwitchCountsEveryKind(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/compare');

        self::assertResponseIsSuccessful();
        self::assertSame('true', $crawler->filter('[data-testid="comparison-kind-pairs"]')->attr('aria-pressed'));
        self::assertSame('false', $crawler->filter('[data-testid="comparison-kind-solo"]')->attr('aria-pressed'));
        self::assertStringContainsString('3', $crawler->filter('[data-testid="comparison-kind-solo"]')->text());
        self::assertStringContainsString('1', $crawler->filter('[data-testid="comparison-kind-pairs"]')->text());
        self::assertStringContainsString('0', $crawler->filter('[data-testid="comparison-kind-teams"]')->text());

        // A private member of a pair is masked for a viewer she did not allow
        self::assertSame(['John Doe & Hidden Puzzler'], self::chipNames($crawler));
        self::assertStringNotContainsString('Jane Smith', (string) $browser->getResponse()->getContent());
        // One pair is nothing to compare yet
        self::assertCount(1, $crawler->filter('[data-testid="comparison-empty-line-up"]'));
        self::assertSame('/en/compare?kind=pairs', $crawler->filter('[data-testid="comparison"]')->attr('data-comparison-page-url-value'));
    }

    public function testFreePlayerGetsTheHeadToHeadAndOneQuietLineAboutMembership(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/compare');

        self::assertResponseIsSuccessful();
        self::assertSame(['You', 'Sarah Williams'], self::chipNames($crawler));
        self::assertSame('2 / 2', trim($crawler->filter('[data-testid="comparison-cap"]')->text()));
        // Without a membership you stay in your own line-up
        self::assertCount(1, $crawler->filter('[data-testid="comparison-chip-remove"]'));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-head-to-head"]'));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-league"]'));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-members-line"]'));
        self::assertStringStartsWith('Which try', trim($crawler->filter('[data-testid="filter-locked-times"]')->text()));
        self::assertCount(0, $crawler->filter('[name="comparison-times"]'));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-similar-locked"]'));
        // Exactly two subjects: always side-by-side rows, so the switch offers them and the charts
        self::assertSame(['Puzzles', 'Charts'], $crawler->filter('[data-testid="comparison-view-switch"] button')->each(
            static fn (Crawler $button): string => trim($button->text()),
        ));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-duel-rows"]'));
        // Pieces first, as everywhere; a gap is written short, with no zero before it
        self::assertMatchesRegularExpression('/^\d+\s+pieces/u', trim($crawler->filter('[data-testid="comparison-row"] .cmp-puzzle__meta')->first()->text()));
        $gap = $crawler->filter('[data-testid="comparison-duel-rows"] .cmp-gap:not(.cmp-gap--tie)')->first();
        self::assertMatchesRegularExpression('/faster by [1-9]?\d(:\d\d){1,2}$/', trim($gap->text()));
        self::assertSame('Each time is their fastest on that puzzle. Tap a time for all attempts', trim($crawler->filter('[data-testid="comparison-explain"]')->text()));
        // No tier for free players - not on the picture, not after the pieces
        self::assertCount(0, $crawler->filter('[data-testid="difficulty-corner"]'));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-row"] .diff-icon'));
    }

    public function testMembersOnlyValuesInTheUrlAreDroppedForFreePlayers(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/compare?kind=solo&times=first&period=custom&from=2020-01-01&to=2026-01-01&difficulty[]=3&sort=difficulty&brands[]=' . Uuid::uuid7()->toString() . '&pieces=500');

        self::assertResponseIsSuccessful();
        // Applied: the free filter (pieces) only - the URL says so
        self::assertSame('/en/compare?kind=solo&pieces=500', $crawler->filter('[data-testid="comparison"]')->attr('data-comparison-page-url-value'));
        self::assertStringContainsString('Fastest times', $crawler->filter('[data-testid="comparison-head-to-head"]')->text());

        // A shared address with a try falls back to the fastest, and the sentence says so
        $crawler = $browser->request('GET', '/en/compare?kind=solo&times=second');
        self::assertSame('/en/compare?kind=solo', $crawler->filter('[data-testid="comparison"]')->attr('data-comparison-page-url-value'));
        self::assertStringStartsWith('Each time is their fastest on that puzzle.', trim($crawler->filter('[data-testid="comparison-explain"]')->text()));
    }

    public function testMembersFilterByFirstTries(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/compare?kind=solo&times=first');

        self::assertResponseIsSuccessful();
        self::assertSame(['1st try'], $crawler->filter('.filter-pill--chosen .filter-pill-open')->each(static fn (Crawler $pill): string => trim($pill->text())));
        self::assertSame('first', $crawler->filter('[name="comparison-times"][checked]')->attr('value'));
        self::assertSame(['', 'first', 'second', 'third', 'repeats'], $crawler->filter('[name="comparison-times"]')->each(static fn (Crawler $choice): string => (string) $choice->attr('value')));
        self::assertStringContainsString('First tries', $crawler->filter('[data-testid="comparison-league"]')->text());
        // It counts the puzzles with a first try, not every solved one
        self::assertSame(['#', 'Player', 'Wins', 'Puzzles', 'Gap'], self::leagueColumns($crawler));
        self::assertStringContainsString('times=first', (string) $crawler->filter('[data-testid="comparison"]')->attr('data-comparison-page-url-value'));
    }

    public function testShareLinkCarriesTheSubjectsAndTheFilters(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/compare?kind=solo&period=12m');

        $shareUrl = (string) $crawler->filter('[data-testid="comparison-share"]')->attr('data-share-link-url-value');
        self::assertStringStartsWith('http', $shareUrl);
        parse_str((string) parse_url($shareUrl, PHP_URL_QUERY), $query);
        self::assertSame('solo', $query['kind'] ?? null);
        self::assertSame('12m', $query['period'] ?? null);
        $with = $query['with'] ?? null;
        self::assertIsString($with);
        self::assertSame([self::STRIPE_REF, self::ADMIN_REF, self::REGULAR_REF], explode(',', $with));
    }

    public function testSharedComparisonIsAPreviewThatWritesNothing(): void
    {
        $browser = self::createClient();
        // A member with an empty line-up
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/compare?with=' . self::STRIPE_REF . ',' . self::REGULAR_REF);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="comparison-preview"]'));
        self::assertSame(['Sarah Williams', 'John Doe'], self::chipNames($crawler));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-chip-remove"]'));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-add-sheet"]'));
        self::assertSame(0, $this->lineUpSize(PlayerFixture::PLAYER_ADMIN));
    }

    public function testFreePreviewIsYouAndTheFirstOther(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/compare?with=' . self::ADMIN_REF . ',' . self::STRIPE_REF);

        self::assertResponseIsSuccessful();
        self::assertSame(['You', 'Admin User'], self::chipNames($crawler));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-chip-locked"]'));
        self::assertSame(0, $this->lineUpSize(PlayerFixture::PLAYER_WITH_FAVORITES));
    }

    public function testOldComparePageRedirectsToThePreviewWithoutWriting(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', '/compare-with-puzzler/' . PlayerFixture::PLAYER_ADMIN . '/');

        self::assertResponseRedirects('/en/compare?kind=solo&with=p-' . PlayerFixture::PLAYER_WITH_FAVORITES . ',p-' . PlayerFixture::PLAYER_ADMIN, 302);
        self::assertSame(0, $this->lineUpSize(PlayerFixture::PLAYER_WITH_FAVORITES));

        $browser->request('GET', '/porovnat-s-puzzlerem/' . PlayerFixture::PLAYER_ADMIN . '/');
        self::assertResponseRedirects();

        $browser->request('GET', '/compare-with-puzzler/' . Uuid::uuid7()->toString() . '/');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/compare-with-puzzler/not-a-player/');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOldComparePageSendsAnonymousVisitorsToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/compare-with-puzzler/' . PlayerFixture::PLAYER_ADMIN . '/');

        self::assertResponseRedirects();
        self::assertStringStartsWith('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testFullFreeLineUpOffersTheSwap(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/compare?swap=' . self::ADMIN_REF);

        self::assertResponseIsSuccessful();
        $swap = $crawler->filter('[data-testid="comparison-swap"]');
        self::assertSame('true', $swap->attr('data-comparison-sheet-open-value'));
        self::assertStringContainsString('Compare with Admin User instead?', $swap->text());
        $confirm = $crawler->filter('[data-testid="comparison-swap-confirm"]');
        self::assertCount(1, $confirm);
        self::assertSame(ComparisonSubjectFixture::REGULAR_STRIPE, $confirm->attr('data-live-replace-row-id-param'));
        self::assertStringContainsString('Keep Sarah Williams', $crawler->filter('[data-testid="comparison-swap-keep"]')->text());
    }

    public function testSwapOfSomebodyAlreadyInTheLineUpIsIgnored(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/compare?swap=' . self::STRIPE_REF);

        self::assertResponseIsSuccessful();
        self::assertSame('false', $crawler->filter('[data-testid="comparison-swap"]')->attr('data-comparison-sheet-open-value'));
        self::assertSame('/en/compare?kind=solo', $crawler->filter('[data-testid="comparison"]')->attr('data-comparison-page-url-value'));
    }

    public function testTeamSearchFindsVisiblePairsOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/compare/teams.json?kind=pairs&query=John');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        /** @var list<array{ref: string, label: string, mine: bool}> $teams */
        $teams = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertCount(1, $teams);
        self::assertSame('John Doe & Hidden Puzzler', $teams[0]['label']);
        self::assertFalse($teams[0]['mine']);
        self::assertStringStartsWith('t-', $teams[0]['ref']);

        // Not in any pair herself
        $browser->request('GET', '/en/compare/teams.json?kind=pairs');
        self::assertSame('[]', $browser->getResponse()->getContent());

        // PLAYER_REGULAR blocks PLAYER_PRIVATE: their pair is hidden from him, although he is in it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/compare/teams.json?kind=pairs');
        self::assertSame('[]', $browser->getResponse()->getContent());
    }

    public function testPlayerSearchMarksPrivatePlayersHiddenFromTheViewer(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertIsString($code);

        $browser->request('GET', '/en/player-search-autocomplete/?format=co-puzzler&query=' . $code);

        /** @var list<array{key: string, hidden: bool}> $people */
        $people = json_decode((string) $browser->getResponse()->getContent(), true);
        $private = array_values(array_filter($people, static fn (array $person): bool => $person['key'] === PlayerFixture::PLAYER_PRIVATE));
        self::assertCount(1, $private);
        self::assertTrue($private[0]['hidden']);
    }

    /**
     * Table view (the default for 3+): the time, how far behind or "fastest", the day; "1st try" is a sign, in words only
     * where nothing follows it; how many tries a time took is behind the tap. The header row is copied into the pinned strip by
     * comparison_table_controller.js, so the strip is server-rendered empty and kept away from re-renders
     */
    public function testTableCellsSayWhatEachTimeIs(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $day = new DateTimeImmutable('2026-09-21 12:00:00');

        $puzzle = $this->seedPuzzle(500, 'Three tries');
        // Her best of three tries, not her first
        $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 2400, $day->modify('-20 days'), firstAttempt: true);
        $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 1800, $day);
        $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 2000, $day->modify('-10 days'));
        // His only time, his first try
        $this->seedTime(PlayerFixture::PLAYER_ADMIN, $puzzle, 1900, $day->modify('-1 day'), firstAttempt: true);

        $crawler = $browser->request('GET', '/en/compare?kind=solo&sort=name');
        self::assertResponseIsSuccessful();

        $block = $crawler->filter('[data-controller="comparison-table"]');
        self::assertCount(1, $block);
        $float = $block->filter('[data-comparison-table-target="float"]');
        self::assertNotNull($block->attr('id'), 'Live keeps an ignored element: without an id around it, the empty place after the table was left out');
        self::assertSame('true', $float->attr('aria-hidden'));
        self::assertNotNull($float->attr('data-live-ignore'));
        self::assertSame('', trim($float->html()));
        self::assertSame('Each time is their fastest on that puzzle. Tap a time for all attempts', trim($crawler->filter('[data-testid="comparison-explain"]')->text()));

        $row = $crawler->filter('[data-testid="comparison-row"]')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Three tries'));
        self::assertCount(1, $row);
        $cells = $row->filter('td');
        // Line-up order: herself, PLAYER_ADMIN, PLAYER_REGULAR
        self::assertSame('00:30:00 fastest ' . self::shownDay('2026-09-21'), self::squash($cells->eq(0)->text()), 'Her best of three: how many is behind the tap');
        self::assertCount(1, $row->filter('td.is-win'));
        self::assertStringContainsString('is-self', (string) $cells->eq(0)->attr('class'));
        self::assertCount(1, $crawler->filter('thead th.is-self'), 'One pink column, its head too');
        self::assertSame('00:31:40 1st try ' . self::shownDay('2026-09-20'), self::cellWithoutItsGap($cells->eq(1), '1:40'));
        self::assertSame('2026-09-20', $cells->eq(1)->filter('time')->attr('datetime'));
        self::assertCount(1, $cells->eq(1)->filter('.cmp-first-sign .visually-hidden'));
        self::assertSame('–Not solved', self::squash($cells->eq(2)->text()));
        self::assertSame('1st try behind the fastest', self::squash($crawler->filter('[data-testid="comparison-table-key"]')->text()));

        // First tries only (members): her first try, no "fastest of"
        $crawler = $browser->request('GET', '/en/compare?kind=solo&sort=name&times=first');
        self::assertSame('Each time is their first try on that puzzle. Tap a time for all attempts', trim($crawler->filter('[data-testid="comparison-explain"]')->text()));
        $row = $crawler->filter('[data-testid="comparison-row"]')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Three tries'));
        self::assertSame('00:40:00 ' . self::shownDay('2026-09-01'), self::cellWithoutItsGap($row->filter('td')->eq(0), '8:20'), 'Every time is a first try: no sign for it');
        self::assertSame('behind the fastest – no such try known', self::squash($crawler->filter('[data-testid="comparison-table-key"]')->text()));

        // Members: the tier on the thumbnail's corner, with its name
        $corner = $crawler->filter('[data-testid="comparison-row"] [data-testid="difficulty-corner"]');
        self::assertGreaterThan(0, $corner->count());
        self::assertStringStartsWith('Difficulty: ', (string) $corner->first()->attr('aria-label'));
        self::assertNotSame('', (string) $corner->first()->attr('title'));
    }

    /**
     * "Which try" (members): the 2nd one of each, "–" without it - never "Not solved", they may have solved it - and no sign
     * or word about first tries and numbers of tries
     */
    public function testTheSecondTriesInTheTableAndTheCards(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $day = new DateTimeImmutable('2025-09-21 12:00:00');

        $puzzle = $this->seedPuzzle(500, 'Twice and more');
        $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 2400, $day->modify('-20 days'), firstAttempt: true);
        $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 2000, $day->modify('-10 days'));
        $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 1800, $day);
        $this->seedTime(PlayerFixture::PLAYER_ADMIN, $puzzle, 1700, $day->modify('-9 days'), firstAttempt: true);
        // An old copy marked as a first try as well: his 2nd try all the same
        $this->seedTime(PlayerFixture::PLAYER_ADMIN, $puzzle, 1900, $day->modify('-1 day'), firstAttempt: true);
        $this->seedTime(PlayerFixture::PLAYER_REGULAR, $puzzle, 1500, $day, firstAttempt: true);

        $rowOf = static fn (Crawler $crawler): Crawler => $crawler->filter('[data-testid="comparison-row"]')
            ->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Twice and more'));

        $crawler = $browser->request('GET', '/en/compare?kind=solo&sort=name&times=second');
        self::assertResponseIsSuccessful();
        self::assertSame('Each time is their 2nd try on that puzzle. Tap a time for all attempts', trim($crawler->filter('[data-testid="comparison-explain"]')->text()));
        self::assertStringContainsString('Second tries', $crawler->filter('[data-testid="comparison-league"]')->text());
        self::assertSame('behind the fastest – no such try known', self::squash($crawler->filter('[data-testid="comparison-table-key"]')->text()));
        $cells = $rowOf($crawler)->filter('td');
        self::assertSame('00:33:20 ' . self::shownDay('2025-09-11'), self::cellWithoutItsGap($cells->eq(0), '1:40'));
        self::assertSame('00:31:40 fastest ' . self::shownDay('2025-09-20'), self::squash($cells->eq(1)->text()));
        self::assertSame('–No such try known', self::squash($cells->eq(2)->text()));

        $this->comparisonDatabase()->executeStatement("UPDATE player SET comparison_view = 'cards' WHERE id = :id", ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        foreach (['second' => '2nd try', 'repeats' => 'fastest'] as $times => $word) {
            $crawler = $browser->request('GET', '/en/compare?kind=solo&sort=name&times=' . $times);
            self::assertStringContainsString($word, $crawler->filter('[data-testid="comparison-explain"]')->text());
            $card = self::squash($rowOf($crawler)->text());
            self::assertStringContainsString('No such try known: ', $card);

            foreach (['1st try', 'tries', 'solved'] as $untrue) {
                self::assertStringNotContainsStringIgnoringCase($untrue, $card, $times);
            }
        }
    }

    /**
     * Equal fastest times are both the fastest; a puzzle only one of them solved has no fastest, there the first try is
     * said in words; a day known only to its month says the month; pairs get the same cells
     */
    public function testTheFastestOfARowInTheTable(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $day = new DateTimeImmutable('2025-09-21 12:00:00');

        $tie = $this->seedPuzzle(500, 'Shared first');
        $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $tie, 1800, $day);
        $this->seedTime(PlayerFixture::PLAYER_ADMIN, $tie, 1800, $day);
        $this->seedTime(PlayerFixture::PLAYER_REGULAR, $tie, 2000, $day);
        $alone = $this->seedPuzzle(500, 'Only hers');
        $hers = $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $alone, 1800, $day->modify('first day of this month'), firstAttempt: true);
        $this->comparisonDatabase()->executeStatement("UPDATE puzzle_solving_time SET finished_at_precision = 'month' WHERE id = :id", ['id' => $hers]);

        $crawler = $browser->request('GET', '/en/compare?kind=solo&show=all&sort=name');
        self::assertResponseIsSuccessful();
        $row = static fn (string $name): Crawler => $crawler->filter('[data-testid="comparison-row"]')
            ->reduce(static fn (Crawler $row): bool => str_contains($row->text(), $name))->filter('td');

        $shared = $row('Shared first');
        self::assertSame('00:30:00 fastest ' . self::shownDay('2025-09-21'), self::squash($shared->eq(0)->text()));
        self::assertSame('00:30:00 fastest ' . self::shownDay('2025-09-21'), self::squash($shared->eq(1)->text()));
        self::assertCount(2, $shared->filter('td.is-win'));

        $only = $row('Only hers');
        self::assertSame('00:30:00 1st try ' . self::shownDay('2025-09-01', DatePrecision::Month), self::squash($only->eq(0)->text()));
        self::assertCount(0, $only->eq(0)->filter('.cmp-first-sign .visually-hidden'), 'Alone it is said in words');
        self::assertCount(0, $only->filter('td.is-win'));
    }

    /**
     * Ties are said, so the head to head adds up: wins + wins + ties = the puzzles both solved
     */
    public function testHeadToHeadStatesTheTies(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $day = TestClock::now()->modify('-1 day');

        foreach (['Tie one', 'Tie two'] as $name) {
            $puzzle = $this->seedPuzzle(500, $name);
            $this->seedTime(PlayerFixture::PLAYER_REGULAR, $puzzle, 1500, $day);
            $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 1500, $day);
        }

        $crawler = $browser->request('GET', '/en/compare?kind=solo');
        self::assertResponseIsSuccessful();

        $card = $crawler->filter('[data-testid="comparison-head-to-head"]');
        $ties = (int) trim($card->filter('[data-testid="comparison-h2h-ties"]')->text());
        self::assertGreaterThanOrEqual(2, $ties);
        self::assertStringEndsWith($ties . ' ties', trim($card->filter('[data-testid="comparison-h2h-ties"]')->text()));
        $winsA = (int) $card->filter('[data-testid="comparison-h2h-wins-a"]')->text();
        $winsB = (int) $card->filter('[data-testid="comparison-h2h-wins-b"]')->text();
        $shared = (int) trim($card->filter('.cmp-h2h__line')->text());

        self::assertSame($shared, $winsA + $winsB + $ties);
        self::assertCount($shared, $crawler->filter('[data-testid="comparison-row"]'));
    }

    /**
     * docs/features/player-comparison.md "Performance budgets": the page costs the same at 2 and at 10 subjects
     */
    public function testQueryCountDoesNotGrowWithTheLineUp(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);

        // Two subjects: herself + PLAYER_ADMIN
        $database->executeStatement('DELETE FROM comparison_subject WHERE id = :id', ['id' => ComparisonSubjectFixture::STRIPE_REGULAR]);

        // The first page view of the day also does one-off work (sign-in bookkeeping, activity) - not what is compared
        $browser->request('GET', '/en/compare?kind=solo');

        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/compare?kind=solo');
        self::assertResponseIsSuccessful();
        self::assertCount(2, self::chipNames($crawler));
        self::assertGreaterThan(0, $crawler->filter('[data-testid="comparison-row"]')->count());
        $twoSubjects = $this->queryCount($browser);

        $others = [PlayerFixture::PLAYER_REGULAR];

        for ($i = 1; $i <= 7; $i++) {
            $others[] = $this->seedPlayer('Compared ' . $i);
        }

        foreach ($others as $playerId) {
            $database->executeStatement(
                'INSERT INTO comparison_subject (id, player_id, subject_player_id, added_at) VALUES (:id, :owner, :subject, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'owner' => PlayerFixture::PLAYER_WITH_STRIPE, 'subject' => $playerId],
            );
        }

        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/compare?kind=solo');
        self::assertResponseIsSuccessful();
        self::assertCount(10, self::chipNames($crawler));
        self::assertGreaterThan(0, $crawler->filter('[data-testid="comparison-row"]')->count());

        self::assertSame($twoSubjects, $this->queryCount($browser), 'The compare page must cost the same at 2 and 10 subjects');

        // The number of a try is counted in the same statement
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/compare?kind=solo&show=all&times=repeats');
        self::assertGreaterThan(0, $crawler->filter('[data-testid="comparison-row"]')->count());
        self::assertSame($twoSubjects, $this->queryCount($browser), '"Which try" costs no query of its own');
    }

    /**
     * The gap to the fastest is seen as a number and read aloud as words; the rest of the cell is returned
     */
    private static function cellWithoutItsGap(Crawler $cell, string $gap): string
    {
        self::assertSame($gap, self::squash($cell->filter('.cmp-table__delta > [aria-hidden="true"]')->text()));
        self::assertSame($gap . ' behind the fastest', self::squash($cell->filter('.cmp-table__delta > .visually-hidden')->text()));

        return self::squash(str_replace($cell->filter('.cmp-table__delta')->text(), ' ', $cell->text()));
    }

    /**
     * A day the way the page writes it, in English
     */
    private static function shownDay(string $day, DatePrecision $precision = DatePrecision::Day): string
    {
        return self::getContainer()->get(ResultDateFormatter::class)
            ->format(new DateTimeImmutable($day . ' 12:00:00'), $precision, ResultDateFormatter::STYLE_COMPACT, 'en');
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * @return list<string>
     */
    private static function chipNames(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="comparison-chip"] .cmp-chip__name')->each(
            static fn (Crawler $name): string => trim($name->text()),
        );
    }

    /**
     * @return list<string>
     */
    private static function leagueColumns(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="comparison-league"] thead th')->each(
            static fn (Crawler $column): string => trim($column->text()),
        );
    }

    private function lineUpSize(string $playerId): int
    {
        $count = self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT COUNT(*) FROM comparison_subject WHERE player_id = :id', ['id' => $playerId]);
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
