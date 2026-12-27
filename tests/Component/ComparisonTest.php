<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SpeedPuzzling\Web\Component\Comparison;
use SpeedPuzzling\Web\Tests\DataFixtures\ComparisonSubjectFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The live actions of the compare page (docs/features/player-comparison.md): the line-up changes, the view switch, the
 * preview's "Add to my line-up" - and that none of them ever throws at the visitor.
 */
final class ComparisonTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use LiveComponentBrowserRequests;

    private const string STRIPE_REF = 'p-' . PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ADMIN_REF = 'p-' . PlayerFixture::PLAYER_ADMIN;
    private const string REGULAR_REF = 'p-' . PlayerFixture::PLAYER_REGULAR;
    private const string PRIVATE_REF = 'p-' . PlayerFixture::PLAYER_PRIVATE;

    public function testTheViewIsRememberedForEveryComparison(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        // Table is the default, first in the switch, both with a visible label
        $crawler = $this->mount($client, ['kind' => 'solo'])->render()->crawler();
        self::assertCount(1, $crawler->filter('[data-testid="comparison-table"]'));
        self::assertCount(0, $crawler->filter('.ls-list [data-testid="comparison-view-switch"]'), 'The rows fade, the switch stays');
        self::assertSame(['Table', 'Cards', 'Charts'], self::views($crawler));
        self::assertSame('true', $crawler->filter('[data-testid="comparison-view-table"]')->attr('aria-pressed'));
        self::assertGapsSayBehindTheFastest($crawler->filter('.cmp-table__delta'));

        $crawler = $this->mount($client, ['kind' => 'solo'])->call('changeView', ['view' => 'cards'])->render()->crawler();

        self::assertCount(1, $crawler->filter('[data-testid="comparison-cards"]'));
        self::assertSame('true', $crawler->filter('[data-testid="comparison-view-cards"]')->attr('aria-pressed'));
        self::assertGapsSayBehindTheFastest($crawler->filter('.cmp-rank__delta:not(:empty)'));
        self::assertSame('cards', $this->storedView(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(['1st try'], array_values(array_unique($crawler->filter('[data-testid="comparison-cards"] .result-pill')->each(
            static fn (Crawler $pill): string => trim($pill->text()),
        ))), 'The pill says what the time is, not the name beside it');

        // A new page opens on it
        $client->request('GET', '/en/compare?kind=solo');
        self::assertSelectorExists('[data-testid="comparison-cards"]');

        // The removed Duel view and nonsense change nothing
        foreach (['duel', 'pie'] as $view) {
            $this->mount($client, ['kind' => 'solo'])->call('changeView', ['view' => $view]);
            self::assertSame('cards', $this->storedView(PlayerFixture::PLAYER_WITH_STRIPE));
        }
    }

    /**
     * One switch: the charts are a view beside the table and the cards, a tap on one of those leaves them
     */
    public function testTheChartsAreAViewOfTheSameSwitch(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->mount($client, ['kind' => 'solo', 'tab' => 'charts']);
        $crawler = $component->render()->crawler();
        self::assertSame(['Charts'], self::views($crawler, '[aria-pressed="true"]'));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-row"]'));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-view-switch"] .seg-switch-word .own-icon'), 'No padlock for members');

        $crawler = $component->call('changeView', ['view' => 'cards'])->render()->crawler();
        self::assertSame(['Cards'], self::views($crawler, '[aria-pressed="true"]'));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-cards"]'));
        self::assertSame('cards', $this->storedView(PlayerFixture::PLAYER_WITH_STRIPE));

        // Charts are not remembered, an address with the old value of the list opens the remembered view
        $component->call('changeTab', ['tab' => 'charts']);
        self::assertSame('cards', $this->storedView(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(['Cards'], self::views($client->request('GET', '/en/compare?kind=solo&tab=puzzles'), '[aria-pressed="true"]'));
        self::assertSame(['Charts'], self::views($client->request('GET', '/en/compare?kind=solo&tab=charts'), '[aria-pressed="true"]'));
    }

    /**
     * Bug (2026-10-03): "150 puzzles in common", 100 listed, "Show more" then did nothing. After every render Live writes
     * each prop into its non-multiple <select data-model> and reads the select back: a null sort/period matches no option,
     * the browser falls back to the first option "", and every following request re-sends `sort: ""` / `period: ""` as
     * updated props. Their onUpdated hook reset the paging before showMore() ran - every click rendered page two again.
     * This drives the component the way the browser does, selects included.
     */
    public function testShowMoreListsEveryPuzzleEvenWithTheSelectsResentByTheBrowser(): void
    {
        $client = self::createClient();
        // Free: Solo = himself + PLAYER_WITH_STRIPE - side-by-side rows of the two
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $this->seedSharedPuzzles(PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, 160);

        $crawler = $client->request('GET', '/en/compare?kind=solo');
        self::assertResponseIsSuccessful();
        $total = self::listedTotal($crawler);
        self::assertGreaterThanOrEqual(160, $total);
        self::assertSame($total, (int) trim($crawler->filter('[data-testid="comparison-head-to-head"] .cmp-h2h__line')->text()), 'The head to head says the same number');

        $rows = [50];

        while ($crawler->filter('[data-testid="comparison-show-more"]')->count() > 0) {
            self::assertLessThan(10, count($rows), '"Show more" never gets to the end');
            $crawler = $this->browserAction($client, $crawler, 'showMore');
            $rows[] = $crawler->filter('[data-testid="comparison-row"]')->count();
        }

        self::assertSame(range(50, intdiv($total, 50) * 50, 50), array_slice($rows, 0, intdiv($total, 50)), 'Every click adds a page');
        self::assertSame($total, $rows[array_key_last($rows)], 'Everything listed in the end');
        self::assertSame($total, self::listedTotal($crawler));
    }

    /**
     * The "Show more" pages belong to one list: another sort or filter starts on the first page again, the same list
     * (the view switch) keeps them
     */
    public function testAnotherListStartsOnItsFirstPage(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->seedSharedPuzzles(PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN, 160);

        $component = $this->mount($client, ['kind' => 'solo']);
        $component->call('showMore')->call('showMore');
        self::assertCount(150, $component->render()->crawler()->filter('[data-testid="comparison-row"]'));

        self::assertCount(150, $component->call('changeView', ['view' => 'cards'])->render()->crawler()->filter('[data-testid="comparison-row"]'));

        $component->call('changeTab', ['tab' => 'charts'])->render();
        self::assertCount(150, $component->call('changeView', ['view' => 'table'])->render()->crawler()->filter('[data-testid="comparison-row"]'), 'Back from the charts');

        self::assertCount(50, $component->call('chooseSort', ['value' => 'pieces'])->render()->crawler()->filter('[data-testid="comparison-row"]'));
    }

    /**
     * The pair (3+ subjects) only where something follows it: the charts and a lead/lag sort - worded plainly
     */
    public function testThePairPickerSitsWhereThePairMatters(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->mount($client, ['kind' => 'solo']);
        $crawler = $component->render()->crawler();
        self::assertCount(0, $crawler->filter('[data-testid^="comparison-pair-"]'), 'Not for a plain list');
        self::assertNotCount(0, $crawler->filter('.ls-list [data-testid="comparison-row"]'));
        self::assertCount(0, $crawler->filter('.ls-list .filter-row, .ls-list .seg-switch, .ls-list .modal, .ls-list .ls-list'), 'The results fade, what chooses them stays');
        self::assertCount(0, $crawler->filter('.cmp-ring-a, .cmp-ring-b'), 'Nobody marked as A or B while the pair plays no part');
        // The sort says whose lead it is
        self::assertSame('Biggest lead: You', trim($crawler->filter('.filter-sort [data-live-value-param="lead"]')->text()));

        $crawler = $component->call('chooseSort', ['value' => 'lead'])->render()->crawler();
        $line = $crawler->filter('[data-testid="comparison-pair-sort"]');
        self::assertCount(1, $line);
        self::assertStringStartsWith('Biggest lead:', trim($line->text()));
        self::assertCount(2, $line->filter('select'));
        self::assertSame('p-' . PlayerFixture::PLAYER_WITH_STRIPE, $line->filter('#comparison-pair-a option[selected]')->attr('value'));
        self::assertGreaterThan(0, $crawler->filter('.cmp-ring-a')->count());
        self::assertGreaterThan(0, $crawler->filter('.cmp-ring-b')->count());

        $crawler = $component->call('changeTab', ['tab' => 'charts'])->render()->crawler();
        self::assertCount(0, $crawler->filter('[data-testid="comparison-pair-sort"]'));
        $charts = $crawler->filter('[data-testid="comparison-pair-charts"]');
        self::assertCount(1, $charts);
        self::assertStringStartsWith('Compare', trim($charts->text()));
        self::assertStringContainsString(' with ', $charts->text());

        // Two subjects: nothing to pick
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->mount($client, ['kind' => 'solo', 'sort' => 'lead'])->render()->crawler();
        self::assertCount(0, $crawler->filter('[data-testid^="comparison-pair-"]'));
    }

    public function testTheLineUpIsClearedAtOnceAndComesBackWithUndo(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $before = $this->lineUpRows(PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->mount($client, ['kind' => 'solo']);
        $clear = $component->render()->crawler()->filter('[data-testid="comparison-clear"]');
        self::assertCount(1, $clear);
        self::assertNull($clear->attr('data-turbo-confirm'));
        self::assertNull($clear->attr('onclick'));
        self::assertSame('comparison-clear', $clear->attr('id'));

        $crawler = $component->call('clear')->render()->crawler();
        self::assertSame(['You'], self::chipNames($crawler));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-empty-line-up"]'));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-clear"]'), 'Nobody left to clear');
        // Her own Solo row stays, the Pairs line-up is another line-up
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_WITH_STRIPE));

        $message = self::messageIn($crawler);
        self::assertSame('Your comparison is empty again', trim($message->filter('.floating-message-text')->text()));

        $back = $this->undo($client, $message);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $back->filter('turbo-stream[action="render_again"][component="Comparison"]'));
        self::assertSame('Everybody is back in your comparison', trim($back->filter('.floating-message-text')->text()));
        self::assertSame($before, $this->lineUpRows(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testOneLeavesTheLineUpAtOnceAndTheMessageNamesThem(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $before = $this->lineUpRows(PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->mount($client, ['kind' => 'solo']);
        $component->render();
        $message = self::messageIn($component->call('remove', ['rowId' => ComparisonSubjectFixture::STRIPE_REGULAR])->render()->crawler());
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME . ' is no longer in your comparison', trim($message->filter('.floating-message-text')->text()));

        $this->undo($client, $message);
        self::assertSame($before, $this->lineUpRows(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    /**
     * "You & Anna is no longer in your comparison" is wrong in every language
     */
    public function testAPairIsNamedOnlyByANameOfItsOwn(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);

        foreach ([[null, 'Removed from your comparison', 'Done, it is as it was'], ['Edge Hunters', 'Edge Hunters is no longer in your comparison', 'Edge Hunters is back in your comparison']] as [$name, $gone, $back]) {
            $database->executeStatement(
                'UPDATE puzzling_team SET name = :name WHERE id = (SELECT subject_team_id FROM comparison_subject WHERE id = :id)',
                ['name' => $name, 'id' => ComparisonSubjectFixture::STRIPE_PAIR],
            );
            $component = $this->mount($client, ['kind' => 'pairs']);
            $component->render();
            $message = self::messageIn($component->call('remove', ['rowId' => ComparisonSubjectFixture::STRIPE_PAIR])->render()->crawler());

            self::assertSame($gone, trim($message->filter('.floating-message-text')->text()));
            self::assertSame($back, trim($this->undo($client, $message)->filter('.floating-message-text')->text()));
        }
    }

    /**
     * Somebody who went private since can not come back: "Clear" asks, and a page drawn before that clears nothing by itself
     */
    public function testClearingAsksWhenSomebodyCouldNotComeBack(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $component = $this->mount($client, ['kind' => 'solo']);
        $component->render();

        self::getContainer()->get(Connection::class)->update('player', ['is_private' => 'true'], ['id' => PlayerFixture::PLAYER_REGULAR]);
        $crawler = $component->call('clear')->render()->crawler();

        self::assertSame(4, $this->lineUpSize(PlayerFixture::PLAYER_WITH_STRIPE), 'Nobody left');
        self::assertStringContainsString('Something changed since.', $crawler->text());
        $clear = $crawler->filter('[data-testid="comparison-clear"]');
        self::assertSame('Remove all 2 from your comparison? This can\'t be undone. Their results stay as they are.', $clear->attr('data-turbo-confirm'));
        self::assertSame('Remove', $clear->attr('data-native-confirm-button'));
        self::assertSame('destructive', $clear->attr('data-native-confirm-style'));
        self::assertStringContainsString('askFirstOnClick(event)', (string) $clear->attr('onclick'), 'The question comes before the live action');
        self::assertSame('true', $clear->attr('data-live-asked-param'));
        self::assertSame('comparison-clear-asks', $clear->attr('id'), 'A new button: an onclick the redraw adds to the old one runs after the action');

        $crawler = $component->call('clear', ['asked' => true])->render()->crawler();
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertCount(0, self::messageIn($crawler)->filter('form'), 'No Undo that would be refused');
    }

    public function testSomebodyHiddenLeavesTheLineUpWithoutAName(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        self::getContainer()->get(Connection::class)->update('player', ['is_private' => 'true'], ['id' => PlayerFixture::PLAYER_REGULAR]);

        $component = $this->mount($client, ['kind' => 'solo']);
        $component->render();
        $message = self::messageIn($component->call('remove', ['rowId' => ComparisonSubjectFixture::STRIPE_REGULAR])->render()->crawler());

        self::assertSame('Removed from your comparison', trim($message->filter('.floating-message-text')->text()));
        self::assertCount(0, $message->filter('form'));
    }

    public function testNothingToClearInASharedComparison(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_ADMIN);

        $component = $this->mount($client, ['with' => self::STRIPE_REF . ',' . self::REGULAR_REF]);
        self::assertCount(0, $component->render()->crawler()->filter('[data-testid="comparison-clear"]'));

        // Even when called directly: a preview writes nothing
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO comparison_subject (id, player_id, subject_player_id, added_at) VALUES (gen_random_uuid(), :owner, :owner, ' . TestClock::SQL_NOW . '), (gen_random_uuid(), :owner, :other, ' . TestClock::SQL_NOW . ')',
            ['owner' => PlayerFixture::PLAYER_ADMIN, 'other' => PlayerFixture::PLAYER_REGULAR],
        );
        $component->call('clear');
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_ADMIN));
    }

    public function testAddingSomebodyBringsYouIntoTheSoloLineUpToo(): void
    {
        $client = self::createClient();
        // A member with an empty line-up: just "you", nothing to compare
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_ADMIN);

        $component = $this->mount($client, ['kind' => 'solo']);
        self::assertSame(['You'], self::chipNames($component->render()->crawler()));

        $crawler = $component->call('add', ['ref' => self::REGULAR_REF])->render()->crawler();

        self::assertSame(['You', 'John Doe'], self::chipNames($crawler));
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_ADMIN));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-head-to-head"]'));
    }

    public function testAFullFreeLineUpOffersTheSwapInsteadOfAnError(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->mount($client, ['kind' => 'solo']);
        $crawler = $component->call('add', ['ref' => self::ADMIN_REF])->render()->crawler();

        $comparison = $component->component();
        self::assertInstanceOf(Comparison::class, $comparison);
        self::assertSame(self::ADMIN_REF, $comparison->swap);
        self::assertSame('true', $crawler->filter('[data-testid="comparison-swap"]')->attr('data-comparison-sheet-open-value'));
        self::assertSame(['You', 'Sarah Williams'], self::chipNames($crawler));

        // "Swap Sarah for Admin"
        $crawler = $component->call('add', ['ref' => self::ADMIN_REF, 'replaceRowId' => ComparisonSubjectFixture::REGULAR_STRIPE])->render()->crawler();

        self::assertSame(['You', 'Admin User'], self::chipNames($crawler));
        self::assertSame('false', $crawler->filter('[data-testid="comparison-swap"]')->attr('data-comparison-sheet-open-value'));
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_REGULAR));
    }

    public function testKeepingTheLineUpClosesTheSwap(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->mount($client, ['swap' => self::ADMIN_REF]);
        self::assertSame('true', $component->render()->crawler()->filter('[data-testid="comparison-swap"]')->attr('data-comparison-sheet-open-value'));

        $crawler = $component->call('dismissSwap')->render()->crawler();

        self::assertSame('false', $crawler->filter('[data-testid="comparison-swap"]')->attr('data-comparison-sheet-open-value'));
        self::assertSame(['You', 'Sarah Williams'], self::chipNames($crawler));
    }

    public function testSomebodyHiddenFromTheViewerIsAQuietNotice(): void
    {
        $client = self::createClient();
        // PLAYER_REGULAR blocks PLAYER_PRIVATE
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->mount($client, ['kind' => 'solo'])->call('add', ['ref' => self::PRIVATE_REF])->render()->crawler();

        self::assertSame("This one can't be compared.", trim($crawler->filter('[data-testid="comparison-notice"]')->text()));
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_REGULAR));

        // Made-up refs are ignored
        $this->mount($client, ['kind' => 'solo'])->call('add', ['ref' => 'x-nonsense']);
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_REGULAR));
    }

    public function testAMemberAtTheCapGetsTheSwapAndMaySwapThemselvesOut(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);

        for ($i = 1; $i <= 7; $i++) {
            $playerId = sprintf('018d00ff-0000-0000-0000-%012d', $i);
            $database->executeStatement(
                "INSERT INTO player (id, code, name, registered_at, is_private) VALUES (:id, :code, :name, " . TestClock::SQL_NOW . ", false)",
                ['id' => $playerId, 'code' => 'capfill' . $i, 'name' => 'Cap filler ' . $i],
            );
            $database->executeStatement(
                'INSERT INTO comparison_subject (id, player_id, subject_player_id, added_at) VALUES (:id, :owner, :subject, ' . TestClock::SQL_NOW . ')',
                ['id' => sprintf('018d00fe-0000-0000-0000-%012d', $i), 'owner' => PlayerFixture::PLAYER_WITH_STRIPE, 'subject' => $playerId],
            );
        }

        $component = $this->mount($client, ['kind' => 'solo']);
        $crawler = $component->call('add', ['ref' => 'p-' . PlayerFixture::PLAYER_WITH_FAVORITES])->render()->crawler();

        // Never a dead end, for members neither: the same swap prompt as the entry points' `?swap=`
        $swap = $crawler->filter('[data-testid="comparison-swap"]');
        self::assertSame('true', $swap->attr('data-comparison-sheet-open-value'));
        self::assertCount(0, $crawler->filter('[data-testid="comparison-notice"]'));
        self::assertStringContainsString('Your comparison holds up to 10 players.', $swap->text());
        self::assertCount(0, $swap->filter('[data-testid="comparison-swap-members"]'), 'No membership line for a member');

        // Any of the ten makes room - yourself included
        $confirm = $crawler->filter('[data-testid="comparison-swap-confirm"]');
        self::assertCount(10, $confirm);
        self::assertSame('Swap yourself out for Michael Johnson', trim($confirm->first()->text()));
        self::assertSame(ComparisonSubjectFixture::STRIPE_SELF, $confirm->first()->attr('data-live-replace-row-id-param'));

        $crawler = $component->call('add', ['ref' => 'p-' . PlayerFixture::PLAYER_WITH_FAVORITES, 'replaceRowId' => ComparisonSubjectFixture::STRIPE_SELF])->render()->crawler();

        self::assertSame('false', $crawler->filter('[data-testid="comparison-swap"]')->attr('data-comparison-sheet-open-value'));
        self::assertSame(10, $this->lineUpSize(PlayerFixture::PLAYER_WITH_STRIPE) - 1, 'Solo is still full, the pair line-up holds one');
        self::assertContains('Michael Johnson', self::chipNames($crawler));
        self::assertNotContains('You', self::chipNames($crawler));
    }

    public function testRemovingSomebody(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->mount($client, ['kind' => 'solo'])->call('remove', ['rowId' => ComparisonSubjectFixture::STRIPE_ADMIN])->render()->crawler();

        self::assertSame(['You', 'John Doe'], self::chipNames($crawler));
        self::assertSame(3, $this->lineUpSize(PlayerFixture::PLAYER_WITH_STRIPE));

        // Somebody else's row is none of hers - nothing happens, nothing breaks
        $crawler = $this->mount($client, ['kind' => 'solo'])->call('remove', ['rowId' => ComparisonSubjectFixture::REGULAR_STRIPE])->render()->crawler();
        self::assertSame(['You', 'John Doe'], self::chipNames($crawler));
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_REGULAR));
    }

    public function testAMemberWhoRemovedThemselvesCanAddThemselvesBack(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->mount($client, ['kind' => 'solo']);
        $crawler = $component->render()->crawler();
        self::assertContains(self::STRIPE_REF, self::excludedRefs($crawler));

        $crawler = $component->call('remove', ['rowId' => ComparisonSubjectFixture::STRIPE_SELF])->render()->crawler();

        self::assertNotContains('You', self::chipNames($crawler));
        self::assertNotContains(self::STRIPE_REF, self::excludedRefs($crawler), 'The add sheet offers yourself again, not "Added"');

        $crawler = $component->call('add', ['ref' => self::STRIPE_REF])->render()->crawler();

        self::assertContains('You', self::chipNames($crawler));
        self::assertContains(self::STRIPE_REF, self::excludedRefs($crawler));
    }

    public function testWithoutAMembershipYouStayInYourOwnLineUp(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->mount($client, ['kind' => 'solo'])->call('remove', ['rowId' => ComparisonSubjectFixture::REGULAR_SELF])->render()->crawler();

        self::assertSame('Without a membership you stay in your own Solo line-up.', trim($crawler->filter('[data-testid="comparison-notice"]')->text()));
        self::assertSame(['You', 'Sarah Williams'], self::chipNames($crawler));
    }

    public function testAddingASharedComparisonToTheLineUp(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_ADMIN);

        $component = $this->mount($client, ['with' => self::STRIPE_REF . ',' . self::REGULAR_REF]);
        self::assertCount(1, $component->render()->crawler()->filter('[data-testid="comparison-preview"]'));

        $crawler = $component->call('addPreview')->render()->crawler();

        self::assertCount(0, $crawler->filter('[data-testid="comparison-preview"]'));
        self::assertSame('Added to your line-up: 2.', trim($crawler->filter('[data-testid="comparison-notice"]')->text()));
        self::assertSame(['You', 'Sarah Williams', 'John Doe'], self::chipNames($crawler));
        self::assertSame(3, $this->lineUpSize(PlayerFixture::PLAYER_ADMIN));

        $comparison = $component->component();
        self::assertInstanceOf(Comparison::class, $comparison);
        self::assertNull($comparison->with);
    }

    public function testAFreeLineUpTakesTheSharedComparisonUpToItsCap(): void
    {
        $client = self::createClient();
        // Free, Solo at the cap already
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->mount($client, ['with' => self::ADMIN_REF]);
        $crawler = $component->call('addPreview')->render()->crawler();

        self::assertSame('Your line-up is full - nothing was added.', trim($crawler->filter('[data-testid="comparison-notice"]')->text()));
        // ... and the swap is offered for whoever did not fit
        self::assertSame('true', $crawler->filter('[data-testid="comparison-swap"]')->attr('data-comparison-sheet-open-value'));
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_REGULAR));
    }

    public function testFiltersAreActions(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->mount($client, ['kind' => 'solo']);
        $component->set('show', 'all');
        $component->set('times', 'second');
        $component->set('difficulty', ['3', '0']);
        $component->set('brands', [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, ManufacturerFixture::MANUFACTURER_TREFL]);
        $component->set('period', '12m');

        $comparison = $component->component();
        self::assertInstanceOf(Comparison::class, $comparison);
        self::assertSame('all', $comparison->show);
        self::assertSame('second', $comparison->times);
        self::assertSame(['0', '3'], $comparison->difficulty);
        self::assertSame('12m', $comparison->period);

        // Each choice is a pill with its own ×
        $pills = static fn (): array => $component->render()->crawler()->filter('.filter-pill--chosen .filter-pill-open')->each(static fn (Crawler $pill): string => trim($pill->text()));
        $chosen = $pills();
        self::assertSame(['All puzzles', '2nd try', 'Difficulty: Unknown', 'Average'], array_slice($chosen, 0, 4));
        // Brands stand by their number of puzzles, a list kept in the app cache - whichever test runs first fills it
        self::assertEqualsCanonicalizing(['Trefl', 'Ravensburger'], array_slice($chosen, 4));

        // A puzzle two of them solved may lack their 2nd tries
        $shown = static fn (): string => $component->render()->crawler()->filter('label[for="comparison-show-any"]')->text();
        self::assertSame('Times from 2+', $shown());

        $component->call('removeFilter', ['filter' => 'times']);
        self::assertSame('Solved by 2+', $shown());
        $component->call('removeFilter', ['filter' => 'difficulty', 'value' => '0']);
        $component->call('removeFilter', ['filter' => 'brand', 'value' => ManufacturerFixture::MANUFACTURER_TREFL]);
        self::assertSame(['All puzzles', 'Average', 'Ravensburger'], $pills());

        // "Clear all" leaves the period
        $component->call('clearFilters');
        self::assertSame([], $pills());
        self::assertCount(0, $component->render()->crawler()->filter('.filter-row [aria-pressed="true"]'));
        self::assertCount(1, $component->render()->crawler()->filter('#comparison-period option[value="12m"][selected]'));
    }

    /**
     * No day picked yet: "Custom dates" stays chosen with its fields open. Without a membership it is a locked line
     */
    public function testCustomRangeIsForMembers(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->mount($client, ['kind' => 'solo']);
        $crawler = $component->set('period', 'custom')->render()->crawler();
        self::assertCount(2, $crawler->filter('.filter-row-dates .date-picker'));
        self::assertCount(1, $crawler->filter('#comparison-period option[value="custom"][selected]'));

        // Another period takes both days away, and the custom range starts empty again
        $days = static fn (Crawler $crawler): array => $crawler->filter('.filter-row-dates .date-picker')->extract(['value']);
        $crawler = $component->set('from', '2026-01-05')->set('to', '2026-02-06')->render()->crawler();
        self::assertSame(['2026-01-05', '2026-02-06'], $days($crawler));
        self::assertStringContainsString('5 Jan 2026', $crawler->filter('.cmp-card__hint')->text());
        $crawler = $component->set('period', '3m')->render()->crawler();
        self::assertSame([], $days($crawler));
        self::assertStringEndsWith('Last 3 months', trim($crawler->filter('.cmp-card__hint')->text()));
        self::assertSame(['', ''], $days($component->set('period', 'custom')->render()->crawler()));

        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->mount($client, ['kind' => 'solo'])->set('period', 'custom')->render()->crawler();
        self::assertCount(0, $crawler->filter('.filter-row-dates, #comparison-period option[value="custom"]'));
        self::assertCount(4, $crawler->filter('#comparison-filters [data-bs-target="#membersExclusiveModal"]'));
    }

    public function testTheChartsTabIsForMembers(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->mount($client, ['kind' => 'solo'])->call('changeTab', ['tab' => 'charts'])->render()->crawler();

        self::assertCount(1, $crawler->filter('[data-testid="comparison-charts-locked"]'));
        self::assertSame(['Charts'], self::views($crawler, '[aria-pressed="true"]'));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-view-charts"] .seg-switch-word .own-icon'), 'The padlock');
        self::assertCount(0, $crawler->filter('[data-testid="comparison-row"]'));

        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->mount($client, ['kind' => 'solo'])->call('changeTab', ['tab' => 'charts'])->render()->crawler();
        self::assertCount(0, $crawler->filter('[data-testid="comparison-charts-locked"]'));

        // No chart follows the order, so it is not offered there; the list has it again as it was
        $component = $this->mount($client, ['kind' => 'solo', 'sort' => 'name', 'show' => 'all'])->call('changeTab', ['tab' => 'charts']);
        $crawler = $component->render()->crawler();
        self::assertCount(0, $crawler->filter('.filter-sort'));
        self::assertCount(1, $crawler->filter('[data-testid="comparison-total"]'));
        self::assertGreaterThan(0, $crawler->filter('.filter-row .filter-clear')->count());
        $crawler = $component->call('changeTab', ['tab' => 'puzzles'])->render()->crawler();
        self::assertSame('Name', $crawler->filter('.filter-sort-words')->text());
    }

    public function testEmptyResultOffersAllPuzzlesInOneTap(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        // Nothing of 2000+ pieces solved by two of them
        $component = $this->mount($client, ['kind' => 'solo', 'pieces' => '5000-6000']);
        $crawler = $component->render()->crawler();
        $way = $crawler->filter('[data-testid="comparison-empty-show-all"]');
        self::assertCount(1, $way);
        self::assertSame('showAll', $way->attr('data-live-action-param'));
        // The pieces may be the reason too
        self::assertCount(1, $crawler->filter('[data-testid="comparison-empty-results"] [data-live-action-param="clearFilters"]'));
        self::assertCount(0, $crawler->filter('.filter-row .filter-clear'), 'one "Clear all" in view');

        $component->call('showAll');
        $comparison = $component->component();
        self::assertInstanceOf(Comparison::class, $comparison);
        self::assertSame('all', $comparison->show);

        // Still nothing: the filters are the reason, and "Clear all" stands there alone
        $crawler = $component->render()->crawler();
        self::assertCount(1, $crawler->filter('[data-testid="comparison-nothing-fits"]'));
        self::assertCount(0, $crawler->filter('.filter-row .filter-clear'));
    }

    public function testTheSimilarSpeedPickAddsToTheLineUp(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->mount($client, ['kind' => 'solo'])->emit('comparisonAddSubject', ['ref' => self::STRIPE_REF])->render()->crawler();

        self::assertSame(['You', 'Sarah Williams'], self::chipNames($crawler));
    }

    public function testWithoutASignedInPlayerNothingHappens(): void
    {
        $client = self::createClient();

        $component = $this->mount($client, []);
        $component->call('add', ['ref' => self::REGULAR_REF]);
        $component->call('remove', ['rowId' => ComparisonSubjectFixture::REGULAR_STRIPE]);
        $component->call('addPreview');
        $component->call('changeView', ['view' => 'table']);
        $crawler = $component->render()->crawler();

        self::assertCount(0, $crawler->filter('[data-testid="comparison-line-up"]'));
        self::assertSame(2, $this->lineUpSize(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * A live action the way the browser sends it, selects re-sent by the browser included (LiveComponentBrowserRequests)
     */
    private function browserAction(KernelBrowser $client, Crawler $crawler, string $action): Crawler
    {
        return $this->browserLiveRequest($client, $crawler->filter('[data-testid="comparison"]'), $action);
    }

    /**
     * Times both solved, one puzzle each - a list long enough to page through
     */
    private function seedSharedPuzzles(string $playerA, string $playerB, int $count): void
    {
        $now = TestClock::SQL_NOW;

        self::getContainer()->get(Connection::class)->executeStatement(
            <<<SQL
WITH puzzles AS (
    INSERT INTO puzzle (id, pieces_count, name, approved, is_available)
    SELECT gen_random_uuid(), 500 + g, 'Shared ' || g, true, true FROM generate_series(1, :count) AS g
    RETURNING id
),
solvers (player_id, seconds) AS (VALUES (CAST(:a AS UUID), 1800), (CAST(:b AS UUID), 1900))
INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, suspicious, puzzling_type, puzzlers_count)
SELECT gen_random_uuid(), solvers.player_id, puzzles.id, solvers.seconds, {$now} - INTERVAL '1 day', {$now} - INTERVAL '1 day', true, true, false, 'solo', 1
FROM puzzles CROSS JOIN solvers
SQL,
            ['count' => $count, 'a' => $playerA, 'b' => $playerB],
            ['count' => ParameterType::INTEGER],
        );
    }

    /**
     * "163 puzzles · Solved by both" → 163
     */
    private static function listedTotal(Crawler $crawler): int
    {
        self::assertSame(1, preg_match('/^(\d+) puzzles/', trim($crawler->filter('[data-testid="comparison-total"]')->text()), $match));

        return (int) $match[1];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function mount(KernelBrowser $client, array $data): TestLiveComponent
    {
        $component = $this->createLiveComponent('Comparison', $data, $client);
        $component->setRouteLocale('en');

        return $component;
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
     * Who the add sheet marks "Added"
     *
     * @return list<string>
     */
    private static function excludedRefs(Crawler $crawler): array
    {
        $refs = json_decode((string) $crawler->filter('#comparison-add-sheet')->attr('data-comparison-add-excluded-value'), true);
        self::assertIsArray($refs);

        return array_values(array_filter($refs, 'is_string'));
    }

    /**
     * The floating message the component hands to the page (`toast:show`, toast_controller.js)
     */
    private static function messageIn(Crawler $crawler): Crawler
    {
        $root = $crawler->filter('[data-testid="comparison"]');
        /** @var list<array{event: string, payload: array{html: string}}> $events */
        $events = json_decode((string) $root->attr('data-live-events-to-dispatch-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['toast:show'], array_column($events, 'event'));

        return new Crawler($events[0]['payload']['html']);
    }

    private function undo(KernelBrowser $client, Crawler $message): Crawler
    {
        $form = $message->filter('form[data-undo]');
        self::assertCount(1, $form);
        $pairs = $form->filter('input[type="hidden"]')->each(static fn (Crawler $input): string => rawurlencode((string) $input->attr('name')) . '=' . rawurlencode((string) $input->attr('value')));
        parse_str(implode('&', $pairs), $fields);

        return $client->request('POST', (string) $form->attr('action'), $fields, server: [
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lineUpRows(string $playerId): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT * FROM comparison_subject WHERE player_id = :id ORDER BY id', ['id' => $playerId]);
    }

    private function lineUpSize(string $playerId): int
    {
        $count = self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT COUNT(*) FROM comparison_subject WHERE player_id = :id', ['id' => $playerId]);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    /**
     * @return list<string>
     */
    private static function views(Crawler $crawler, string $which = ''): array
    {
        return $crawler->filter('[data-testid="comparison-view-switch"] button' . $which)->each(
            static fn (Crawler $button): string => trim($button->text()),
        );
    }

    private function storedView(string $playerId): mixed
    {
        return self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT comparison_view FROM player WHERE id = :id', ['id' => $playerId]);
    }

    /**
     * The crown is only seen: a screen reader gets the words instead of the bare number
     */
    private static function assertGapsSayBehindTheFastest(Crawler $gaps): void
    {
        self::assertNotCount(0, $gaps);

        foreach ($gaps->each(static fn (Crawler $gap): Crawler => $gap) as $gap) {
            self::assertCount(1, $gap->filter('[aria-hidden="true"] > .bi'));
            self::assertMatchesRegularExpression('/^\d[\d:]* behind the fastest$/', trim($gap->filter('.visually-hidden')->text()));
        }
    }
}
