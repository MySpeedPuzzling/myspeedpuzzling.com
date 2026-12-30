<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\BorrowRequest;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Several puzzles asked at once, also of organizations (docs/features/collections/organization-collections.md O31): people first,
 * an organization the asker follows only for what no person can lend.
 */
final class OrganizationsOnAskSheetTest extends WebTestCase
{
    use BorrowSeeding;

    private const array SAME_ORIGIN = ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_TURBO_FRAME' => 'modal-frame'];
    private const string RIVERBEND = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string GROUP = '[data-testid="ask-sheet-organization"]';

    private KernelBrowser $browser;
    private string $asker;
    private string $anna;
    /** @var array<string, string> */
    private array $puzzles = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->asker = $this->seedPlayer('Jana', userId: 'test|sheet-asker');
        $this->anna = $this->seedPlayer('Anna');
        $petr = $this->seedPlayer('Petr');
        $brand = $this->seedManufacturer('Pebble Brand');

        // Anna has the first two, Petr one of them; the third is lent out by Anna; nobody has the rest
        foreach (['Anna One', 'Anna and Petr', 'Lent by Anna', 'Harbour by Night', 'Old Mill'] as $name) {
            $this->puzzles[$name] = $this->seedPuzzle(1000, $name, $brand);
            $this->seedWished($this->asker, $this->puzzles[$name]);
        }

        foreach ([$this->anna, $petr] as $owner) {
            $this->seedFavorite($this->asker, $owner);
            $this->seedCollectionVisibility($owner, true);
        }

        $this->seedOwned($this->anna, $this->puzzles['Anna One']);
        $this->seedOwned($this->anna, $this->puzzles['Anna and Petr']);
        $this->seedOwned($petr, $this->puzzles['Anna and Petr']);
        $this->seedOwned($this->anna, $this->puzzles['Lent by Anna']);
        $this->seedLentOut($this->anna, $this->puzzles['Lent by Anna']);
        TestingLogin::asPlayer($this->browser, $this->asker);
    }

    /**
     * The file is the sheet as it was before organizations came to it
     */
    public function testWithoutAnOrganizationTheSheetIsAsItAlwaysWas(): void
    {
        self::assertStringEqualsFile(__DIR__ . '/golden/ask-sheet-without-organizations.html', $this->sheetWithoutIds());

        // Somebody they follow could lend all of it: people first
        $shelf = $this->shelf(self::RIVERBEND, ['Anna One', 'Anna and Petr']);
        self::assertStringEqualsFile(__DIR__ . '/golden/ask-sheet-without-organizations.html', $this->sheetWithoutIds());

        // It has more, and does not show it to its followers
        $this->seedOwned(self::HOLDER, $this->puzzles['Old Mill'], $shelf);
        $this->database()->update('collection', ['shown_to_followers' => 'false'], ['id' => $shelf]);
        self::assertStringEqualsFile(__DIR__ . '/golden/ask-sheet-without-organizations.html', $this->sheetWithoutIds());
    }

    public function testWhatNoPersonCanLendIsAskedOfTheOrganization(): void
    {
        $shelf = $this->shelf(self::RIVERBEND, ['Anna One', 'Lent by Anna', 'Old Mill']);
        $sheet = $this->sheet();
        $group = $sheet->filter(self::GROUP);

        self::assertCount(1, $group);
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $group->text());
        self::assertStringContainsString("The organization's team reads your request.", $group->text());
        self::assertSame(['Lent by Anna · 1000', 'Old Mill · 1000'], $group->filter('[data-borrow-ask-sheet-target="chip"] > span')->each(static fn (Crawler $chip): string => $chip->text()));
        self::assertStringContainsString('Each person and each organization gets one request', $sheet->text());
        self::assertSame('Send 2 requests', $sheet->filter('[data-borrow-ask-sheet-target="submit"]')->text());
        self::assertSame(['Harbour by Night · nobody to ask'], $sheet->filter('li:not(:has(button))')->each(static fn (Crawler $left): string => $left->text()));
        self::assertCount(0, $sheet->filter('input[name="librariansReadFrom[]"]'));

        // A person's puzzle offers people alone
        self::assertStringNotContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, implode($sheet->filter('[data-borrow-ask-sheet-target="group"]:not(' . self::GROUP . ')')->each(static fn (Crawler $person): string => $person->html())));

        $form = $sheet->filter('form')->form();
        $form['organizationNotes[' . self::RIVERBEND . ']'] = 'Friday at the club?';
        $this->browser->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/en/wish-list/' . $this->asker);

        self::assertSame([
            ['name' => 'Anna One', 'owner_id' => $this->anna, 'organization_id' => null, 'collection_id' => null, 'note' => null],
            ['name' => 'Anna and Petr', 'owner_id' => $this->anna, 'organization_id' => null, 'collection_id' => null, 'note' => null],
            ['name' => 'Lent by Anna', 'owner_id' => null, 'organization_id' => self::RIVERBEND, 'collection_id' => $shelf, 'note' => 'Friday at the club?'],
            ['name' => 'Old Mill', 'owner_id' => null, 'organization_id' => self::RIVERBEND, 'collection_id' => $shelf, 'note' => 'Friday at the club?'],
        ], $this->asked());

        // Asked already: neither group has it again
        $again = $this->sheet();
        self::assertCount(0, $again->filter('form'));
        self::assertSame(4, substr_count($again->text(), 'already asked'));
    }

    public function testAnotherOrganizationMayBeAskedInstead(): void
    {
        $other = $this->organization('Willow Puzzle Library');
        $this->shelf(self::RIVERBEND, ['Old Mill', 'Harbour by Night']);
        $this->shelf($other, ['Old Mill']);
        $sheet = $this->sheet();

        // The fewest: one of them has both; the other waits, empty and hidden
        $groups = $sheet->filter(self::GROUP);
        self::assertSame([self::RIVERBEND, $other], $groups->extract(['data-owner-id']));
        self::assertStringNotContainsString('d-none', (string) $groups->eq(0)->attr('class'));
        self::assertStringContainsString('d-none', (string) $groups->eq(1)->attr('class'));
        self::assertSame(['Ask Willow Puzzle Library instead'], $groups->eq(0)->filter('.dropdown-item')->each(static fn (Crawler $item): string => $item->text()));
        // With the drawing of an organization, the one beside its name - not the person's
        self::assertSame($groups->eq(1)->filter('strong')->previousAll()->filter('.own-icon svg')->html(), $groups->eq(0)->filter('.dropdown-item .own-icon svg')->html());

        // The chip that takes its place names the other one, its collection too
        $template = $sheet->filter('template[data-owner-id="' . $other . '"]')->html();
        self::assertStringContainsString('organizationAssignments[' . $other . '][]', $template);
        self::assertStringNotContainsString('organizationAssignments[' . self::RIVERBEND, $template);
    }

    public function testTheSheetSaysThatLibrariansReadAndThatIsKept(): void
    {
        $shelf = $this->shelf(self::RIVERBEND, ['Old Mill']);
        $this->database()->update('collection', ['librarians_answer_requests' => 'true'], ['id' => $shelf]);
        $sheet = $this->sheet();
        self::assertStringContainsString("The organization's team and the librarians of its collection read your request.", $sheet->filter(self::GROUP)->text());

        $this->browser->submit($sheet->filter('form')->form(), serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertTrue($this->database()->fetchOne('SELECT librarians_read FROM borrow_request_item WHERE collection_id = :shelf', ['shelf' => $shelf]));
    }

    public function testTurnedOnWhileTheSheetWasOpenStaysWithTheTeam(): void
    {
        $shelf = $this->shelf(self::RIVERBEND, ['Old Mill']);
        $sheet = $this->sheet();
        $this->database()->update('collection', ['librarians_answer_requests' => 'true'], ['id' => $shelf]);

        $this->browser->submit($sheet->filter('form')->form(), serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertFalse($this->database()->fetchOne('SELECT librarians_read FROM borrow_request_item WHERE collection_id = :shelf', ['shelf' => $shelf]));
    }

    public function testOnlyOrganizationsAreEnoughToAsk(): void
    {
        $this->database()->update('player', ['favorite_players' => '[]'], ['id' => $this->asker]);
        $page = '/en/wish-list/' . $this->asker;
        self::assertCount(0, $this->browser->request('GET', $page)->filter('button[formaction="/en/borrow-requests/ask"]'));

        $this->shelf(self::RIVERBEND, ['Old Mill']);
        self::assertCount(1, $this->browser->request('GET', $page)->filter('button[formaction="/en/borrow-requests/ask"]'));
        $sheet = $this->sheet();
        self::assertSame('Send 1 request', $sheet->filter('[data-borrow-ask-sheet-target="submit"]')->text());
        self::assertCount(1, $sheet->filter('[data-borrow-ask-sheet-target="group"]'));
    }

    private function sheet(): Crawler
    {
        $sheet = $this->browser->request('POST', '/en/borrow-requests/ask', [
            '_token' => 'csrf-token',
            'puzzles' => implode(',', $this->puzzles),
        ], server: self::SAME_ORIGIN);
        self::assertResponseIsSuccessful();

        return $sheet;
    }

    /**
     * Ids are new in every run: each one becomes its number in the order they come
     */
    private function sheetWithoutIds(): string
    {
        $this->sheet();
        $ids = [];

        $numbered = preg_replace_callback('/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}/', static function (array $id) use (&$ids): string {
            return 'id-' . ($ids[$id[0]] ??= count($ids) + 1);
        }, (string) $this->browser->getResponse()->getContent());

        // The colour behind an initial is the last digit of the id
        return (string) preg_replace('/lb-tint-[0-9a-f]/', 'lb-tint', (string) $numbered);
    }

    /**
     * @param list<string> $names
     */
    private function shelf(string $organizationId, array $names): string
    {
        $shelf = $this->seedOrganizationShelf($organizationId, self::HOLDER, 'public', true);

        foreach ($names as $name) {
            $this->seedOwned(self::HOLDER, $this->puzzles[$name], $shelf);
        }

        if ($this->database()->fetchOne('SELECT 1 FROM followed_competition WHERE player_id = :asker AND organization_id = :id', ['asker' => $this->asker, 'id' => $organizationId]) === false) {
            $this->seedFollowed($this->asker, $organizationId);
        }

        return $shelf;
    }

    private function organization(string $name): string
    {
        $row = $this->database()->fetchAssociative('SELECT * FROM organization WHERE id = :id', ['id' => self::RIVERBEND]);
        self::assertIsArray($row);
        $id = Uuid::uuid7()->toString();
        $this->database()->insert('organization', array_map(
            static fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value,
            [...$row, 'id' => $id, 'name' => $name, 'slug' => 'test-' . $id],
        ));

        return $id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function asked(): array
    {
        return $this->database()->fetchAllAssociative(<<<SQL
SELECT puzzle.name, item.owner_id, item.organization_id, item.collection_id, request.note
FROM borrow_request_item item
JOIN borrow_request request ON request.id = item.request_id
JOIN puzzle ON puzzle.id = item.puzzle_id
WHERE request.asker_id = :asker
ORDER BY item.id
SQL, ['asker' => $this->asker]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
