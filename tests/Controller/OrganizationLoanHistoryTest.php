<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The tab "History" of an organization's page "Lending", "Lent 5 times" on the cards, and taking a typed name off the history
 * (docs/features/collections/organization-collections.md O28).
 *
 * ORGANIZATION_RIVERBEND: creator PLAYER_WITH_STRIPE (holds COLLECTION), maintainer PLAYER_WITH_FAVORITES. PLAYER_REGULAR is on no team.
 */
final class OrganizationLoanHistoryTest extends WebTestCase
{
    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string PAGE = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG . '/lending/history';
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LIBRARIAN = PlayerFixture::PLAYER_REGULAR;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database()->update('collection', ['organization_id' => self::ORGANIZATION], ['id' => self::COLLECTION]);
    }

    public function testTheTabTheCardAndItsWindowSayTheSame(): void
    {
        self::assertStringContainsString('Nothing was lent yet', $this->pageOf(self::TEAM)->text());
        self::assertCount(0, $this->cardTimes(self::TEAM));

        // The address of a puzzle nobody had: French takes the form for one for 0 as well
        self::assertStringContainsString('Jamais prêté', $this->browser->request('GET', str_replace('/en/', '/fr/', self::PAGE) . '/' . self::PUZZLE)->filter('main')->text());

        // Out for the first time: who has it stands on the card already
        $this->lend('Numbat Borrower');
        self::assertCount(0, $this->cardTimes(self::TEAM));
        $this->returnLoan();
        self::assertSame('Lent once', $this->cardTimes(self::TEAM)->text());
        $this->lend('Quokka Borrower');

        $rows = $this->pageOf(self::TEAM)->filter('[data-testid="loan-history-row"]');
        self::assertCount(2, $rows);
        self::assertStringContainsString('Quokka Borrower since', $rows->eq(0)->text());
        self::assertStringContainsString('Numbat Borrower', $rows->eq(1)->text());

        $times = $this->cardTimes(self::TEAM);
        self::assertSame('Lent 2 times', $times->text());
        $window = $this->browser->request('GET', (string) $times->attr('href'), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertCount(1, $window->filter('turbo-frame#modal-frame'));
        self::assertCount(2, $window->filter('[data-testid="puzzle-history"] li'));

        // The address alone is a page with the same
        self::assertCount(2, $this->browser->request('GET', (string) $times->attr('href'))->filter('main [data-testid="puzzle-history"] li'));

        // Past the end: the first page
        $this->browser->request('GET', self::PAGE . '?page=9');
        self::assertResponseRedirects(self::PAGE);
    }

    public function testNobodyElseFindsIt(): void
    {
        $this->lendAndReturn('Numbat Borrower');

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $stranger) {
            TestingLogin::asPlayer($this->browser, $stranger);

            foreach ([self::PAGE, self::PAGE . '/' . self::PUZZLE] as $address) {
                $this->browser->request('GET', $address);
                self::assertResponseStatusCodeSame(404);
            }

            $this->browser->request('POST', self::PAGE . '/remove-name', ['name' => 'Numbat Borrower']);
            self::assertResponseStatusCodeSame(404);
            self::assertCount(0, $this->cardTimes($stranger));
        }

        self::assertStringContainsString('Numbat Borrower', $this->pageOf(self::TEAM)->text());
    }

    /**
     * On that person's wish: the loans stay, the name goes everywhere - also from what the lend window offers
     */
    public function testATypedNameIsTakenOff(): void
    {
        $this->lendAndReturn('Numbat Borrower');
        $this->lendAndReturn('Quokka Borrower');
        $this->lend('Numbat Borrower');

        // Not while they have one: its return would write the name again. The page says so, on both of their rows
        $page = $this->pageOf(self::TEAM);
        self::assertCount(2, $page->filter('[data-testid="loan-history-return-first"]'));
        self::assertCount(0, $this->formsOf('Numbat Borrower', $page));
        $token = $page->filter('[data-testid="loan-history-row"] [name="_token"]')->attr('value');
        $this->browser->request('POST', self::PAGE . '/remove-name', ['name' => 'Numbat Borrower', '_token' => $token]);
        self::assertStringContainsString('Numbat Borrower still has a puzzle', $this->browser->followRedirect()->text());
        self::assertSame(3, $this->stepsNaming('Numbat Borrower'));

        $this->returnLoan();
        $this->removeName('Numbat Borrower');
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('The name is no longer in the history', $page->text());
        self::assertSame(0, $this->stepsNaming('Numbat Borrower'));
        self::assertSame(2, $this->stepsNaming('Quokka Borrower'));

        $rows = $this->pageOf(self::TEAM)->filter('[data-testid="loan-history-row"]')->each(static fn (Crawler $row): string => $row->text());
        self::assertCount(3, $rows);
        self::assertCount(2, array_filter($rows, static fn (string $row): bool => str_contains($row, 'A former borrower') && str_contains($row, 'not recorded') === false));

        // In the browser the page stays where it was
        $this->browser->submit($this->formsOf('Quokka Borrower', $this->pageOf(self::TEAM))->first()->form(), serverParameters: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertStringContainsString('action="refresh" scroll="preserve"', (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->stepsNaming('Quokka Borrower'));
        $this->lendAndReturn('Quokka Borrower');

        $lendWindow = $this->browser->request('GET', '/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE, server: ['HTTP_TURBO_FRAME' => 'modal-frame'])->html();
        self::assertStringContainsString('Quokka Borrower', $lendWindow);
        self::assertStringNotContainsString('Numbat Borrower', $lendWindow);
    }

    /**
     * An account is a person who deletes it themselves; and a librarian reads names, they do not take them off
     */
    public function testWhoseNameCanNotBeTakenOff(): void
    {
        $this->database()->insert('collection_librarian', ['id' => Uuid::uuid7()->toString(), 'collection_id' => self::COLLECTION, 'player_id' => self::LIBRARIAN, 'added_at' => TestClock::sqlParameter()]);
        $this->lendAndReturn(null, PlayerFixture::PLAYER_PRIVATE);
        self::assertCount(0, $this->pageOf(self::TEAM)->filter('[data-testid="loan-history-remove-name"]'));

        $this->lendAndReturn('Numbat Borrower');
        $token = $this->pageOf(self::TEAM)->filter('[data-testid="loan-history-row"] [name="_token"]')->attr('value');

        $page = $this->pageOf(self::LIBRARIAN);
        self::assertCount(2, $page->filter('[data-testid="loan-history-row"]'));
        self::assertCount(0, $page->filter('[data-testid="loan-history-remove-name"]'));
        self::assertStringNotContainsString('Jane Smith', $page->html());
        self::assertSame('Lent 2 times', $this->cardTimes(self::LIBRARIAN)->text());

        $this->browser->request('POST', self::PAGE . '/remove-name', ['name' => 'Numbat Borrower', '_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(2, $this->stepsNaming('Numbat Borrower'));
    }

    public function testAPuzzleACompetitionKeepsSecretIsNotNamed(): void
    {
        $this->lendAndReturn('Numbat Borrower');
        EventCollectionSeeding::keepSecret($this->database(), self::PUZZLE);
        $this->database()->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::PUZZLE]);

        $page = $this->pageOf(self::TEAM);
        self::assertStringContainsString('Secret puzzle', $page->filter('[data-testid="loan-history-row"]')->text());
        self::assertStringNotContainsString(self::PUZZLE, $page->filter('main')->html());

        $this->browser->request('GET', self::PAGE . '/' . self::PUZZLE);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheCardCountsALoanAtOnce(): void
    {
        $this->lendAndReturn('Numbat Borrower');
        $loan = $this->lend('Quokka Borrower');
        $token = $this->collectionPage(self::TEAM)->filter('#organization-loan-' . self::PUZZLE . ' [name="_token"]')->attr('value');

        $this->browser->request('POST', '/en/collection/' . self::COLLECTION . '/returned/' . $loan, ['_token' => $token, 'puzzleId' => self::PUZZLE], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertStringContainsString('Lent 2 times', (string) $this->browser->getResponse()->getContent());
    }

    private function removeName(string $name): void
    {
        $forms = $this->formsOf($name, $this->pageOf(self::TEAM));
        self::assertGreaterThan(0, $forms->count());
        $this->browser->submit($forms->first()->form());
        self::assertResponseStatusCodeSame(303);
    }

    private function formsOf(string $name, Crawler $page): Crawler
    {
        return $page->filter('form')->reduce(static fn (Crawler $form): bool => $form->filter('[name="name"]')->count() === 1 && $form->filter('[name="name"]')->attr('value') === $name);
    }

    private function stepsNaming(string $name): int
    {
        $count = $this->database()->fetchOne('SELECT COUNT(*) FROM lent_puzzle_transfer WHERE organization_id = :org AND (from_player_name = :name OR to_player_name = :name)', ['org' => self::ORGANIZATION, 'name' => $name]);
        self::assertIsInt($count);

        return $count;
    }

    private function lendAndReturn(null|string $borrower, null|string $borrowerId = null): void
    {
        $this->lend($borrower, $borrowerId);
        $this->returnLoan();
    }

    private function lend(null|string $borrower, null|string $borrowerId = null): string
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new LendOrganizationPuzzles(
            actingPlayerId: self::HOLDER,
            organizationId: self::ORGANIZATION,
            puzzleIds: [self::PUZZLE],
            borrowerPlayerId: $borrowerId,
            borrowerName: $borrower,
            notes: null,
            collectionId: self::COLLECTION,
        ));
        // Before whatever comes next: the test clock stands still
        $this->database()->executeStatement("UPDATE lent_puzzle_transfer SET transferred_at = transferred_at - INTERVAL '1 hour' WHERE organization_id = :org", ['org' => self::ORGANIZATION]);

        return $this->openLoan();
    }

    private function returnLoan(): void
    {
        $loan = $this->openLoan();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReturnLentPuzzle($loan, self::HOLDER));
        // On the site the next step is a request of its own: here the hand-over in memory still points at the deleted loan
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->database()->executeStatement("UPDATE lent_puzzle_transfer SET transferred_at = transferred_at - INTERVAL '1 hour' WHERE organization_id = :org", ['org' => self::ORGANIZATION]);
    }

    private function openLoan(): string
    {
        $id = $this->database()->fetchOne('SELECT id FROM lent_puzzle WHERE organization_id = :org AND puzzle_id = :puzzle', ['org' => self::ORGANIZATION, 'puzzle' => self::PUZZLE]);
        self::assertIsString($id);

        return $id;
    }

    private function cardTimes(string $viewer): Crawler
    {
        return $this->collectionPage($viewer)->filter('#organization-loan-' . self::PUZZLE . ' [data-testid="organization-collection-times"]');
    }

    private function collectionPage(string $viewer): Crawler
    {
        TestingLogin::asPlayer($this->browser, $viewer);

        return $this->browser->request('GET', '/en/collection/' . self::COLLECTION);
    }

    private function pageOf(string $viewer): Crawler
    {
        TestingLogin::asPlayer($this->browser, $viewer);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
