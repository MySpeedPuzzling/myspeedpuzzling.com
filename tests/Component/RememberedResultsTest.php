<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\LoadsAsTheBrowser;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CustomFieldType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Remember my filters" on one's own results (docs/design-system/filters.md): the server filters this list, so the browser hands it what
 * it kept - with the page's request, or from a page it loaded itself. The browser's part is RememberedListsScriptTest's.
 *
 * @phpstan-type State array{chosen: string, private: null|array{collection: null|string, own: array<string, string>}, opened: bool}
 */
final class RememberedResultsTest extends WebTestCase
{
    use LiveComponentBrowserRequests;
    use LoadsAsTheBrowser;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string URL = '/en/player-results/' . self::OWNER;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAVisitOpensWithWhatWasKept(): void
    {
        TestingLogin::asPlayer($this->client, self::OWNER);
        $whole = $this->visit();
        $all = $this->rows($whole);
        self::assertSame(['chosen' => '', 'private' => null, 'opened' => false], $this->state($whole));
        self::assertNull($whole->filter('[data-remembers]')->attr('checked'), 'Off until they switch it on');
        self::assertCount(1, $whole->filter('.opens-later-shapes'));
        self::assertStringContainsString('visually-hidden', (string) $whole->filter('#solved-puzzles-count')->attr('class'));
        self::assertSame('Show ' . trim($whole->filter('#solved-puzzles-count')->text()), trim($whole->filter('[data-testid="filters-show"]')->text()));
        self::assertSame(json_encode($this->remembers($whole)['seen'], JSON_THROW_ON_ERROR), $whole->filter('.opens-later-shapes')->attr('data-seen'));

        $this->client->setServerParameter('HTTP_X_LIVE_URL', self::URL);
        $left = $this->browserLiveRequest($this->client, $whole, updated: ['collection' => PlayerSolvedPuzzles::COLLECTION_NONE, 'sortBy' => 'fastest', 'searchQuery' => '']);
        $state = $this->state($left);
        self::assertSame(['chosen' => 'sort=fastest', 'private' => ['collection' => 'none', 'own' => []], 'opened' => false], $state, 'What is private is apart, never for the address');
        self::assertCount(0, $left->filter('[data-testid="remembered-note"]'));
        $rows = $this->rows($left);
        self::assertGreaterThan(0, count($rows));
        self::assertLessThan(count($all), count($rows));

        // A visit inside the site
        $opened = $this->visit($this->entry($whole, $state));
        self::assertSame($rows, $this->rows($opened));
        self::assertSame(['opened' => true] + $state, ['opened' => true] + $this->state($opened));
        self::assertTrue($this->state($opened)['opened']);
        self::assertCount(1, $opened->filter('[data-testid="remembered-note"]'));
        self::assertMatchesRegularExpression('~^\d+ of ' . $this->remembers($whole)['seen']['rows'] . ' results$~', $opened->filter('#solved-puzzles-count')->text());
        self::assertStringNotContainsString('visually-hidden', (string) $opened->filter('#solved-puzzles-count')->attr('class'));

        // A page the browser loaded itself asks once more: the public ones go into the address, the private one does not
        $asked = $this->list($this->browserLiveRequest($this->client, $whole, updated: ['toOpen' => json_encode($this->entry($whole, $state), JSON_THROW_ON_ERROR)]));
        $address = (string) $this->client->getResponse()->headers->get('X-Live-Url');
        self::assertSame($rows, $this->rows($asked));
        self::assertCount(1, $asked->filter('[data-testid="remembered-note"]'));
        self::assertStringContainsString('sort=fastest', $address);
        self::assertStringNotContainsString('none', $address);
        self::assertStringNotContainsString('toOpen', $address);
        self::assertSame('', self::renderedLiveProps($asked)['toOpen'] ?? null, 'Read once');

        // Loaded again: as it was left, so nothing is said of it
        $again = $this->browserLiveRequest($this->client, $whole, updated: ['toOpen' => json_encode(['again' => true] + $this->entry($whole, $state), JSON_THROW_ON_ERROR)]);
        self::assertSame($rows, $this->rows($again));
        self::assertCount(0, $again->filter('[data-testid="remembered-note"]'));

        // By a cookie, when nothing private is on: a new visit, and a reload. With something private there is no cookie
        $public = $this->entry($whole, ['chosen' => 'sort=fastest', 'private' => null]);
        foreach (['' => false, '?sort=fastest' => true] as $query => $isAgain) {
            $loaded = $this->list($this->loadedByTheBrowser($this->client, self::URL . $query, 'results', $public, $isAgain));
            self::assertSame(['chosen' => 'sort=fastest', 'private' => null, 'opened' => $isAgain === false], $this->state($loaded));
        }
        self::assertSame('', $this->state($this->list($this->loadedByTheBrowser($this->client, self::URL, 'results', $this->entry($whole, $state))))['chosen']);

        // Back: as it was left, with the line, or the rows would move up by its height
        $back = $this->back($opened, '?sort=fastest');
        self::assertSame($rows, $this->rows($back));
        self::assertCount(1, $back->filter('[data-testid="remembered-note"]'));
        self::assertCount(0, $this->back($opened, '?sort=slowest')->filter('[data-testid="remembered-note"]'), 'Another list than the one that was left');
        self::assertCount(0, $this->back($left, '?sort=fastest')->filter('[data-testid="remembered-note"]'));

        // Changed, and changed back: the person's own now
        $changed = $this->list($this->browserLiveRequest($this->client, $opened, updated: ['sortBy' => 'slowest']));
        self::assertFalse($this->state($changed)['opened']);
        self::assertFalse($this->state($this->browserLiveRequest($this->client, $changed, updated: ['sortBy' => 'fastest']))['opened']);
    }

    /**
     * Solo, Pairs or Teams is part of how the list was left, and "of N" counts what that tab has
     */
    public function testEveryTabCountsItsOwnResults(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $results = $database->fetchFirstColumn('SELECT id FROM puzzle_solving_time WHERE player_id = :player AND team IS NULL ORDER BY id LIMIT 5', ['player' => self::OWNER]);
        $member = static fn (string $player): array => ['player_id' => $player, 'player_name' => null];

        foreach ($results as $index => $id) {
            $people = array_map($member, $index < 2 ? [self::OWNER, PlayerFixture::PLAYER_REGULAR] : [self::OWNER, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
            $database->update('puzzle_solving_time', [
                'team' => json_encode(['team_id' => null, 'puzzlers' => $people], JSON_THROW_ON_ERROR),
                'puzzling_type' => $index < 2 ? 'duo' : 'team',
                'puzzlers_count' => count($people),
            ], ['id' => $id]);
        }

        TestingLogin::asPlayer($this->client, self::OWNER);
        $whole = $this->visit();
        $everything = $this->remembers($whole)['seen']['rows'];
        $counts = [];

        foreach (['solo' => '', 'duo' => 'category=duo&', 'group' => 'category=group&'] as $kind => $tab) {
            $list = $this->visit($this->entry($whole, ['chosen' => $tab . 'sort=fastest', 'private' => null]));
            $counts[$kind] = (int) $list->filter('#solved-puzzles-count')->text();
            self::assertSame($kind !== 'solo', str_contains($this->state($list)['chosen'], 'category=' . $kind));

            $filtered = $this->visit($this->entry($whole, ['chosen' => $tab . 'from=2001-01-01', 'private' => null]));
            self::assertMatchesRegularExpression('~^\d+ of ' . $counts[$kind] . ' results$~', $filtered->filter('#solved-puzzles-count')->text(), $kind);
        }

        self::assertSame([2, 3], [$counts['duo'], $counts['group']]);
        self::assertSame($everything, array_sum($counts));
    }

    /**
     * A collection and an own field are nobody else's business, and a link or an address gets copied and sent
     */
    public function testNoLinkAndNoAddressHoldsAPrivateFilter(): void
    {
        $scenario = new CustomFieldsScenario(self::getContainer());
        $acquired = $scenario->field(self::OWNER, 'Acquired', CustomFieldType::Choice, ['Bought']);
        $scenario->setValues($scenario->result(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID), self::OWNER, [$acquired => 'Bought']);
        $scenario->forgetLoadedEntities();
        TestingLogin::asPlayer($this->client, self::OWNER);
        $whole = $this->visit();
        $chip = $this->browserLiveRequest($this->client, $whole, 'openOwnFields')->filter('[data-testid="profile-own-field"][data-field="' . $acquired . '"] [data-testid="profile-own-chip"]')->first();
        $this->client->setServerParameter('HTTP_X_LIVE_URL', self::URL);

        foreach (
            [
            CollectionFixture::COLLECTION_STRIPE_TREFL => ['collection' => CollectionFixture::COLLECTION_STRIPE_TREFL, 'own' => []],
            $acquired => ['collection' => null, 'own' => [$acquired => $this->state($this->browserLiveRequest($this->client, $whole, 'toggleOwn', args: ['field' => $acquired, 'token' => (string) $chip->attr('data-live-token-param')]))['private']['own'][$acquired] ?? '']],
            ] as $id => $private
        ) {
            $entry = $this->entry($whole, ['chosen' => 'sort=fastest', 'private' => $private]);

            foreach (['visit' => fn (): Crawler => $this->visit($entry), 'asked' => fn (): Crawler => $this->list($this->browserLiveRequest($this->client, $whole, updated: ['toOpen' => json_encode($entry, JSON_THROW_ON_ERROR)]))] as $way => $open) {
                $list = $open();
                self::assertSame($private, $this->state($list)['private'], $way);
                self::assertStringNotContainsString($id, $this->state($list)['chosen']);
                self::assertStringNotContainsString($id, (string) $this->client->getResponse()->headers->get('X-Live-Url'));
                $links = $this->client->getCrawler()->filter('a[href], form[action], [src], [data-live-url-value], input[name="return"]')->each(
                    static fn (Crawler $link): string => implode(' ', array_map($link->attr(...), ['href', 'action', 'src', 'value'])),
                );
                self::assertGreaterThan(0, count($links));
                self::assertStringNotContainsString($id, urldecode(implode(' ', $links)), $way);
            }
        }
    }

    public function testWhatIsGoneDropsOutAndANewResultOpensTheListWhole(): void
    {
        TestingLogin::asPlayer($this->client, self::OWNER);
        $whole = $this->visit();
        $all = $this->rows($whole);
        $entry = fn (string $chosen, null|string $collection = null): array => $this->entry($whole, ['chosen' => $chosen, 'private' => $collection === null ? null : ['collection' => $collection, 'own' => []]]);

        // A brand nobody has any more, somebody else's collection: the others stay
        $opened = $this->visit($entry('sort=fastest&brand=Quillfish&pieces=nonsense&difficulty%5B%5D=99', '018d0000-0000-0000-0000-00000000dead'));
        self::assertSame(['chosen' => 'sort=fastest', 'private' => null, 'opened' => true], $this->state($opened));

        // None is left: the whole list, and nothing to say
        $opened = $this->visit($entry('brand=Quillfish'));
        self::assertSame($all, $this->rows($opened));
        self::assertCount(0, $opened->filter('[data-testid="remembered-note"]'));

        // They hide everything: the sentence says whose doing it is
        $hidden = $this->visit($entry('from=2001-01-01&to=2001-01-02'));
        self::assertSame([], $this->rows($hidden));
        self::assertSame('All ' . $this->remembers($whole)['seen']['rows'] . ' results are hidden by your filter', $hidden->filter('[data-testid="nothing-found"] .nothing-here-title')->text());
        self::assertCount(1, $hidden->filter('[data-testid="nothing-found"] [data-live-action-param="resetFilters"]'));
        self::assertCount(0, $hidden->filter('[data-testid="remembered-note"]'));

        // A result was added since
        $seen = $this->remembers($whole)['seen'];

        foreach ([['rows' => $seen['rows'] - 1] + $seen, ['newest' => '2001-01-01T00:00:00'] + $seen] as $before) {
            $opened = $this->visit(['seen' => $before] + $entry('from=2001-01-01'));
            self::assertSame($all, $this->rows($opened));
            self::assertFalse($this->state($opened)['opened']);
        }

        foreach ([null, 7, [], ['chosen' => 7], ['chosen' => 'sort=fastest', 'seen' => []], ['chosen' => 'sort[]=fastest', 'private' => 7, 'seen' => $seen]] as $nonsense) {
            self::assertSame($all, $this->rows($this->visit($nonsense)));
        }
    }

    public function testOnlyOnesOwnResultsAreRemembered(): void
    {
        TestingLogin::asPlayer($this->client, self::OWNER);
        $whole = $this->visit();
        $entry = $this->entry($whole, ['chosen' => 'from=2001-01-01&sort=fastest', 'private' => ['collection' => 'none', 'own' => []]]);
        $all = $this->rows($whole);
        self::assertCount(1, $whole->filter('[data-remembers]'));

        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);
        $this->assertNothingRemembered($entry, $all);
        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();
        $this->assertNothingRemembered($entry, $all);

        // Up to three results have no filters, so nothing hides behind a switch nobody sees
        TestingLogin::asPlayer($this->client, self::OWNER);
        self::getContainer()->get(Connection::class)->executeStatement(
            'DELETE FROM puzzle_solving_time WHERE player_id = :player AND id NOT IN (SELECT id FROM puzzle_solving_time WHERE player_id = :player AND team IS NULL LIMIT 1)',
            ['player' => self::OWNER],
        );
        $few = $this->visit($entry);
        self::assertCount(0, $few->filter('[data-remembers], .opens-later-shapes'));
        self::assertGreaterThan(0, count($this->rows($few)));
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string> $all
     */
    private function assertNothingRemembered(array $entry, array $all): void
    {
        $list = $this->visit($entry);
        self::assertSame($all, $this->rows($list));
        self::assertCount(0, $list->filter('[data-remembers], [data-state], .filter-note, .opens-later-shapes'));
        $asked = $this->browserLiveRequest($this->client, $list, updated: ['toOpen' => json_encode($entry, JSON_THROW_ON_ERROR)]);
        self::assertSame($all, $this->rows($asked));
    }

    // As remembered_lists.js sends it
    private function visit(mixed $entry = null): Crawler
    {
        $page = $this->client->request('GET', self::URL, server: $entry === null ? [] : [
            'HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode(json_encode([['of' => 'results', 'opens' => $entry]], JSON_THROW_ON_ERROR)),
        ]);
        self::assertResponseIsSuccessful();

        return $this->list($page);
    }

    /**
     * As assets/kept_rows.js asks: with what the list that was left says of itself
     */
    private function back(Crawler $left, string $address): Crawler
    {
        $list = $left->filter('[data-kept-rows]')->first();
        self::assertCount(1, $list);

        return $this->list($this->client->request('GET', self::URL . $address, server: [
            'HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode('[' . $list->attr('data-kept-rows') . ']'),
        ]));
    }

    private function list(Crawler $page): Crawler
    {
        $list = $page->filter('[data-live-name-value="PlayerSolvedPuzzles"]');
        self::assertCount(1, $list);

        return $list;
    }

    /**
     * @param array{chosen: string, private: mixed, opened?: bool} $state
     *
     * @return array<string, mixed>
     */
    private function entry(Crawler $list, array $state): array
    {
        return ['chosen' => $state['chosen'], 'private' => $state['private'], 'seen' => $this->remembers($list)['seen']];
    }

    /**
     * @return array{player: string, list: string, seen: array{newest: string, rows: int}}
     */
    private function remembers(Crawler $list): array
    {
        /** @var array{player: string, list: string, seen: array{newest: string, rows: int}} $said */
        $said = json_decode((string) $list->filter('[data-remembers]')->attr('data-remembers'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([self::OWNER, 'results'], [$said['player'], $said['list']]);

        return $said;
    }

    /**
     * @return State
     */
    private function state(Crawler $list): array
    {
        /** @var State $state */
        $state = json_decode((string) $list->filter('[data-remembered-list-target="state"]')->attr('data-state'), true, flags: JSON_THROW_ON_ERROR);

        return $state;
    }

    /**
     * @return list<string>
     */
    private function rows(Crawler $list): array
    {
        return $list->filter('#solved-puzzles-rows tr.result-row')->each(static fn (Crawler $row): string => (string) $row->attr('id'));
    }
}
