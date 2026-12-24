<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\MyData;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CustomFieldType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Filtering, counting and sorting "My data" by the player's own fields (docs/features/own-field-filters.md).
 */
final class MyDataOwnFieldFiltersTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string ME = PlayerFixture::PLAYER_REGULAR;
    private const string ME_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string PARTNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string COLLECTOR = PlayerFixture::PLAYER_WITH_STRIPE;

    private KernelBrowser $browser;
    private CustomFieldsScenario $scenario;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->scenario = new CustomFieldsScenario(self::getContainer());
    }

    public function testEveryTypeFiltersTheResultsAndTheAddressCarriesNoValueText(): void
    {
        $acquired = $this->scenario->field(self::ME, 'Acquired', CustomFieldType::Choice, ['Bought - Full Price', 'Trade/Swap', 'Gift']);
        $tags = $this->scenario->field(self::ME, 'Labels', CustomFieldType::Tags);
        $music = $this->scenario->field(self::ME, 'Music', CustomFieldType::YesNo);
        $fun = $this->scenario->field(self::ME, 'Fun', CustomFieldType::Rating);
        $missing = $this->scenario->field(self::ME, 'Missing', CustomFieldType::Number);
        $started = $this->scenario->field(self::ME, 'Started', CustomFieldType::Date);
        $notes = $this->scenario->field(self::ME, 'Notes');

        $bought = $this->scenario->result(self::ME_USER, time: '05:01:00');
        $traded = $this->scenario->result(self::ME_USER, time: '05:02:00');
        $this->scenario->setValues($bought, self::ME, [$acquired => 'Bought - Full Price', $tags => 'Cozy, Winterfox', $music => 'yes', $fun => '5', $missing => '2', $started => '2026-01-10', $notes => 'kept']);
        $this->scenario->setValues($traded, self::ME, [$acquired => 'Trade/Swap', $tags => 'cozy', $music => 'no', $fun => '3', $missing => '0', $started => '2026-03-01']);
        $this->scenario->forgetLoadedEntities();
        TestingLogin::asPlayer($this->browser, self::ME);

        $page = $this->browser->request('GET', '/en/my-data');
        self::assertResponseIsSuccessful();
        $all = $this->total($page);
        self::assertGreaterThan(2, $all);

        // The counts per value: the choice in its order, tags folded to one ("Cozy" + "cozy"), "Not filled" last
        self::assertSame(['Bought - Full Price 1', 'Trade/Swap 1', 'Not filled ' . ($all - 2)], $this->chips($page, $acquired));
        self::assertSame(['cozy 2', 'winterfox 1', 'not filled ' . ($all - 2)], array_map('strtolower', $this->chips($page, $tags)));
        self::assertSame(['Yes 1', 'No 1', 'Not filled ' . ($all - 2)], $this->chips($page, $music));
        // Text, number and date are not counted
        self::assertCount(0, $page->filter('[data-testid="my-data-own-count"][data-field="' . $notes . '"]'));

        // No value's text in any address of the page
        foreach ($page->filter('a[href]')->each(static fn (Crawler $link): string => urldecode((string) $link->attr('href'))) as $href) {
            foreach (['Bought', 'Trade', 'Swap', 'Cozy', 'cozy', 'Winterfox', 'kept'] as $text) {
                self::assertStringNotContainsString($text, $href);
            }
        }

        self::assertSame([$bought], $this->rowsAfterChip($page, $acquired, 'Bought - Full Price'));
        self::assertEqualsCanonicalizing([$bought, $traded], $this->rowsAfterChip($page, $tags, 'cozy'));
        self::assertSame([$traded], $this->rowsAfterChip($page, $music, 'No'));
        self::assertSame([$traded], $this->rowsAfterChip($page, $fun, '3 ★'));

        $notFilled = $this->follow($page, $acquired, 'Not filled');
        self::assertSame($all - 2, $this->total($notFilled));
        self::assertNotContains($bought, $this->rowIds($notFilled));

        // Ranges, filled / empty - the form's inputs
        self::assertSame([$bought], $this->rows('/en/my-data?f[' . $missing . '][from]=1'));
        self::assertSame('Missing: ≥ 1', $this->browser->getCrawler()->filter('.filter-pill--chosen .filter-pill-words')->text());
        self::assertEqualsCanonicalizing([$bought, $traded], $this->rows('/en/my-data?f[' . $missing . ']=0~5'));
        self::assertSame([$traded], $this->rows('/en/my-data?f[' . $started . '][from]=2026-02-01&f[' . $started . '][to]=2026-12-31'));
        self::assertStringStartsWith('Started: 1 Feb', $this->browser->getCrawler()->filter('.filter-pill--chosen .filter-pill-words')->text());
        self::assertSame([$traded], $this->rowIds($this->browser->submit($this->browser->getCrawler()->filter('.filter-sheet-form')->form())), 'both days stay in the sheet');
        self::assertSame([$bought], $this->rows('/en/my-data?f[' . $notes . ']=set'));
        self::assertSame('Notes: Filled in', $this->browser->getCrawler()->filter('.filter-pill--chosen .filter-pill-words')->text());
        self::assertSame($all - 1, $this->total($this->browser->request('GET', '/en/my-data?f[' . $notes . ']=none')));

        // Between fields AND, within a field OR
        $music = $this->browser->request('GET', '/en/my-data?f[' . $music . ']=y,n');
        self::assertSame(2, $this->total($music));
        self::assertSame([], $this->rows('/en/my-data?f[' . $notes . ']=set&f[' . $missing . ']=~1'));
    }

    public function testAFieldsOwnChoiceKeepsItsCountsAndTheOtherFiltersNarrowThem(): void
    {
        $acquired = $this->scenario->field(self::ME, 'Acquired', CustomFieldType::Choice, ['Bought', 'Traded']);
        $fun = $this->scenario->field(self::ME, 'Fun', CustomFieldType::Rating);
        $first = $this->scenario->result(self::ME_USER, time: '05:03:00');
        $second = $this->scenario->result(self::ME_USER, time: '05:04:00');
        $third = $this->scenario->result(self::ME_USER, time: '05:05:00');
        $this->scenario->setValues($first, self::ME, [$acquired => 'Bought', $fun => '5']);
        $this->scenario->setValues($second, self::ME, [$acquired => 'Bought', $fun => '2']);
        $this->scenario->setValues($third, self::ME, [$acquired => 'Traded', $fun => '5']);
        $this->scenario->forgetLoadedEntities();
        TestingLogin::asPlayer($this->browser, self::ME);

        $traded = $this->follow($this->browser->request('GET', '/en/my-data'), $acquired, 'Traded');

        self::assertSame([$third], $this->rowIds($traded));
        // "Traded" chosen: Bought still says how many there are; Fun counts the traded ones only
        self::assertContains('Bought 2', $this->chips($traded, $acquired));
        self::assertCount(1, $traded->filter('[data-testid="my-data-own-count"][data-field="' . $acquired . '"] a[aria-current]'));
        self::assertContains('5 ★ 1', $this->chips($traded, $fun));
        self::assertNotContains('2 ★ 1', $this->chips($traded, $fun));

        // Up in the row it is a pill with the field's name, in the sheet a ticked box with its count
        self::assertSame('Acquired: Traded', $traded->filter('#filter-own-' . $acquired . ' .filter-pill-words')->text());
        $form = $traded->filter('.filter-sheet-form')->form();
        self::assertSame([$third], $this->rowIds($this->browser->submit($form)), 'the sheet sends it again');
        self::assertSame(['Bought 2', 'Traded 1'], array_slice($traded->filter('[data-testid="my-data-own-filter-field"][data-field="' . $acquired . '"] label')->each(static fn (Crawler $label): string => trim($label->text())), 0, 2));

        // Two fields: two pills, either opens "My fields" and its × takes only its own field away
        $both = $this->follow($traded, $fun, '5 ★');
        self::assertSame([$third], $this->rowIds($both));
        self::assertEqualsCanonicalizing(['filter-own-' . $acquired, 'filter-own-' . $fun], $both->filter('.filter-pill--chosen')->each(static fn (Crawler $pill): string => (string) $pill->attr('id')));
        self::assertCount(2, $both->filter('.filter-pill--chosen .filter-pill-open[data-filter-opens="own"]'));
        self::assertCount(1, $both->filter('.filter-sheet [data-filter-part="own"]'));
        self::assertEqualsCanonicalizing([$first, $third], $this->rowIds($this->browser->click($both->filter('#filter-own-' . $acquired . ' .filter-pill-remove')->link())));

        // Tapping the chosen chip again takes the filter away
        $back = $this->follow($traded, $acquired, 'Traded');
        self::assertGreaterThan(3, $this->total($back));
    }

    public function testANumberDateOrRatingFieldSortsTheRowsWithEmptyOnesLast(): void
    {
        $fun = $this->scenario->field(self::ME, 'Fun', CustomFieldType::Rating);
        $notes = $this->scenario->field(self::ME, 'Notes');
        $low = $this->scenario->result(self::ME_USER, time: '05:06:00');
        $high = $this->scenario->result(self::ME_USER, time: '05:07:00');
        $this->scenario->setValues($low, self::ME, [$fun => '2', $notes => 'a']);
        $this->scenario->setValues($high, self::ME, [$fun => '4']);
        $this->scenario->forgetLoadedEntities();
        TestingLogin::asPlayer($this->browser, self::ME);

        $page = $this->browser->request('GET', '/en/my-data');
        $header = $page->filter('[data-testid="my-data-table"] th[data-column="f:' . $fun . '"] a');
        self::assertCount(1, $header, 'a rating field is a sort link');
        self::assertCount(0, $page->filter('[data-testid="my-data-table"] th[data-column="f:' . $notes . '"] a'), 'a text field is not');

        $descending = $this->browser->request('GET', (string) $header->attr('href'));
        self::assertSame([$high, $low], array_slice($this->rowIds($descending), 0, 2));
        self::assertSame('descending', $descending->filter('th[data-column="f:' . $fun . '"]')->attr('aria-sort'));

        $ascending = $this->browser->request('GET', (string) $descending->filter('th[data-column="f:' . $fun . '"] a')->attr('href'));
        self::assertSame([$low, $high], array_slice($this->rowIds($ascending), 0, 2), 'empty values stay last both ways');

        // A field that does not sort is not taken from the address
        $this->browser->request('GET', '/en/my-data?sort=' . $notes);
        self::assertResponseIsSuccessful();
    }

    public function testNobodyElsesFieldOrValueCountsOrFilters(): void
    {
        $mine = $this->scenario->field(self::ME, 'Acquired', CustomFieldType::Choice, ['Bought', 'Traded']);
        $partners = $this->scenario->field(self::PARTNER, 'Acquired', CustomFieldType::Choice, ['Bought', 'Traded']);
        $shared = $this->scenario->result(self::ME_USER, ['#player3']);
        $this->scenario->setValues($shared, self::PARTNER, [$partners => 'Traded']);
        $this->scenario->forgetLoadedEntities();
        TestingLogin::asPlayer($this->browser, self::ME);

        $page = $this->browser->request('GET', '/en/my-data');
        $all = $this->total($page);
        // The partner's "Traded" on our shared result is theirs: my field is filled nowhere, so no line at all
        self::assertCount(0, $page->filter('[data-testid="my-data-own-count"]'));
        self::assertStringNotContainsString($partners, (string) $this->browser->getResponse()->getContent());

        // Their field id in my address is no filter
        $this->browser->request('GET', '/en/my-data?f[' . $partners . ']=set');
        self::assertSame($all, $this->total($this->browser->getCrawler()));
        self::assertCount(0, $this->browser->getCrawler()->filter('.filter-pill-count'));
        // My field: nothing filled - "none" is every row
        self::assertSame($all, $this->total($this->browser->request('GET', '/en/my-data?f[' . $mine . ']=none')));
    }

    public function testThePuzzlesOfTheCollectionsFilterByTheItemsOwnFields(): void
    {
        $how = $this->scenario->field(self::COLLECTOR, 'How I got it', CustomFieldType::Choice, ['Bought', 'Traded'], forResults: false, forCollectionItems: true);
        $price = $this->scenario->field(self::COLLECTOR, 'Paid', CustomFieldType::Number, forResults: false, forCollectionItems: true);
        $database = self::getContainer()->get(Connection::class);
        /** @var list<string> $items */
        $items = $database->fetchFirstColumn('SELECT id FROM collection_item WHERE player_id = :playerId ORDER BY id', ['playerId' => self::COLLECTOR]);
        self::assertGreaterThan(2, count($items));
        $this->scenario->setItemValues($items[0], self::COLLECTOR, [$how => 'Traded', $price => '12']);
        $this->scenario->setItemValues($items[1], self::COLLECTOR, [$how => 'Bought', $price => '30']);
        TestingLogin::asPlayer($this->browser, self::COLLECTOR);

        $page = $this->browser->request('GET', '/en/my-data?tab=puzzles');
        self::assertSame(['Bought 1', 'Traded 1', 'Not filled ' . (count($items) - 2)], $this->chips($page, $how));
        self::assertSame([$items[0]], $this->rowIds($this->follow($page, $how, 'Traded')));
        self::assertSame([$items[1]], $this->rows('/en/my-data?tab=puzzles&f[' . $price . '][from]=20'));

        // Sorted by the price, the highest first, empty ones last
        $sorted = $this->rowIds($this->browser->request('GET', '/en/my-data?tab=puzzles&sort=' . $price));
        self::assertSame([$items[1], $items[0]], array_slice($sorted, 0, 2));

        // The wish list has no own fields
        $wishList = $this->browser->request('GET', '/en/my-data?tab=wishlist&f[' . $how . ']=set');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $wishList->filter('[data-testid="my-data-own-counts"]'));
    }

    public function testFiltersAndCountsCostAFixedNumberOfStatements(): void
    {
        $acquired = $this->scenario->field(self::ME, 'Acquired', CustomFieldType::Choice, ['Bought', 'Traded']);
        $tags = $this->scenario->field(self::ME, 'Labels', CustomFieldType::Tags);
        $source = $this->scenario->result(self::ME_USER, time: '05:08:00');
        $this->scenario->setValues($source, self::ME, [$acquired => 'Bought', $tags => 'one, two']);
        $this->scenario->forgetLoadedEntities();
        TestingLogin::asPlayer($this->browser, self::ME);

        $plain = $this->statementsOf('/en/my-data');
        $page = $this->browser->request('GET', '/en/my-data');
        $filtered = (string) $page->filter('[data-testid="my-data-own-count"][data-field="' . $acquired . '"] a')->first()->attr('href');

        self::assertSame($plain, $this->statementsOf($filtered . '&sort=time&year=' . TestClock::now()->format('Y')), 'a filter by own field costs no statement more');

        for ($i = 0; $i < 5; $i++) {
            $this->scenario->field(self::ME, 'Choice ' . $i, CustomFieldType::Choice, ['A', 'B']);
            $this->scenario->setValues($this->scenario->result(self::ME_USER, time: sprintf('06:%02d:00', $i)), self::ME, [$tags => 'tag-' . $i]);
        }

        self::assertSame($plain, $this->statementsOf('/en/my-data'), 'more fields, values and tags cost no statement more');
    }

    private function statementsOf(string $url): int
    {
        $this->browser->request('GET', $url);
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', $url);

        self::assertResponseIsSuccessful($url);

        return $this->queryCount($this->browser);
    }

    /**
     * @return list<string> "label count" of a field's chips
     */
    private function chips(Crawler $page, string $fieldId): array
    {
        /** @var list<string> $chips */
        $chips = $page->filter('[data-testid="my-data-own-count"][data-field="' . $fieldId . '"] [data-testid="my-data-own-chip"]')
            ->each(static fn (Crawler $chip): string => (string) preg_replace('/\s+/u', ' ', trim($chip->text())));

        return $chips;
    }

    private function follow(Crawler $page, string $fieldId, string $label): Crawler
    {
        $chip = $page->filter('[data-testid="my-data-own-count"][data-field="' . $fieldId . '"] [data-testid="my-data-own-chip"]')
            ->reduce(static fn (Crawler $chip): bool => preg_match('/^' . preg_quote($label, '/') . ' [\d,]+$/u', trim((string) preg_replace('/\s+/u', ' ', $chip->text()))) === 1);
        self::assertCount(1, $chip, $label);

        $crawler = $this->browser->request('GET', (string) $chip->attr('href'));
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @return list<string>
     */
    private function rowsAfterChip(Crawler $page, string $fieldId, string $label): array
    {
        return $this->rowIds($this->follow($page, $fieldId, $label));
    }

    /**
     * @return list<string>
     */
    private function rows(string $url): array
    {
        $crawler = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $this->rowIds($crawler);
    }

    /**
     * @return list<string>
     */
    private function rowIds(Crawler $crawler): array
    {
        /** @var list<string> $ids */
        $ids = $crawler->filter('[data-testid="my-data-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id'));

        return $ids;
    }

    private function total(Crawler $crawler): int
    {
        return (int) $crawler->filter('[data-testid="my-data-summary"]')->attr('data-total');
    }
}
