<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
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
 * The tab "Lent out" of an organization's page "Lending" and the Undo of "Returned" on it
 * (docs/features/collections/organization-collections.md O27, docs/features/undo.md).
 *
 * ORGANIZATION_RIVERBEND: creator PLAYER_WITH_STRIPE (holds COLLECTION), maintainer PLAYER_WITH_FAVORITES (holds OTHER_COLLECTION).
 * PLAYER_REGULAR is on no team.
 */
final class OrganizationLentOutTest extends WebTestCase
{
    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string PAGE = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG . '/lending/lent-out';
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string OTHER_COLLECTION = CollectionFixture::COLLECTION_FAVORITES;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LIBRARIAN = PlayerFixture::PLAYER_REGULAR;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;
    private const string OTHER_PUZZLE = PuzzleFixture::PUZZLE_3000;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id IN (:a, :b)', ['org' => self::ORGANIZATION, 'a' => self::COLLECTION, 'b' => self::OTHER_COLLECTION]);
        $this->database()->insert('collection_item', [
            'id' => Uuid::uuid7()->toString(),
            'collection_id' => self::OTHER_COLLECTION,
            'player_id' => self::TEAM,
            'puzzle_id' => self::OTHER_PUZZLE,
            'added_at' => TestClock::sqlParameter(),
            'copies' => 1,
        ]);
    }

    public function testTheTeamReadsWhatIsOutTheLongestFirst(): void
    {
        self::assertStringContainsString('Nothing is lent out right now', $this->pageOf(self::TEAM)->text());

        $young = $this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower', 'Brings it on Friday');
        $old = $this->lend(self::OTHER_PUZZLE, self::OTHER_COLLECTION, 'Wombat Borrower');
        $this->startedDaysAgo($old, 26);

        $page = $this->pageOf(self::TEAM);
        self::assertSame([$old, $young], $this->rows($page));
        self::assertMatchesRegularExpression('/Wombat Borrower\s+since .+ \(26 days\)/', $this->row($page, $old)->text());
        // The first day needs no number
        self::assertStringNotContainsString('days)', $this->row($page, $young)->text());
        self::assertSame('Brings it on Friday', $this->row($page, $young)->filter('[data-testid="lent-out-note"]')->text());
        self::assertSame(['Requests', 'Lent out 2', 'History'], $page->filter('#lending-tabs .page-tab')->each(static fn (Crawler $tab): string => $tab->text()));

        // One collection of the two; the number on the tab stays the organization's
        $one = $this->browser->request('GET', self::PAGE . '?collection=' . self::OTHER_COLLECTION);
        self::assertSame([$old], $this->rows($one));
        self::assertStringContainsString('Lent out 2', $one->filter('#lending-tabs')->text());

        // The same number on the other tab
        self::assertStringContainsString('Lent out 2', $this->browser->request('GET', str_replace('/lent-out', '', self::PAGE))->filter('#lending-tabs')->text());
    }

    public function testNobodyElseFindsThePage(): void
    {
        $loan = $this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower');

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $stranger) {
            TestingLogin::asPlayer($this->browser, $stranger);
            $this->browser->request('GET', self::PAGE);
            self::assertResponseStatusCodeSame(404);

            foreach (['returned', 'put-back'] as $what) {
                $this->browser->request('POST', $this->actionOf($loan, $what));
                self::assertResponseStatusCodeSame(404);
            }
        }

        self::assertSame([$loan], $this->openLoans());
    }

    public function testUndoBringsTheVerySameLoanBack(): void
    {
        $loan = $this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower', 'Brings it on Friday');
        $this->startedDaysAgo($loan, 26);
        // Passed on in between: two hand-overs of one loan
        $this->lend(self::PUZZLE, self::COLLECTION, 'Quokka Borrower', 'Brings it on Friday');
        $before = $this->everythingAbout($loan);
        self::assertCount(2, $before['hand_overs']);

        $undo = $this->returned($loan);
        self::assertStringContainsString('Returned', $undo->text());
        self::assertStringContainsString('Quokka Borrower', (new Crawler((string) $this->browser->getResponse()->getContent()))->filter('#lent-out-' . $loan)->text());
        self::assertSame([], $this->openLoans());

        $answer = $this->submitted($undo);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('target="lent-out-' . $loan . '"', $answer);
        self::assertStringContainsString('Quokka Borrower', $answer);
        self::assertSame($before, $this->everythingAbout($loan));

        // Tapped once more: it is there already
        $this->submitted($undo);
        self::assertSame($before, $this->everythingAbout($loan));
    }

    /**
     * One open loan per organization and puzzle: the new one stays, and whoever taps Undo is told who has it
     */
    public function testUndoAfterThePuzzleWasLentToSomebodyElseChangesNothing(): void
    {
        $loan = $this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower');
        $undo = $this->returned($loan);
        $newOne = $this->lend(self::PUZZLE, self::COLLECTION, 'Echidna Borrower');
        $before = $this->everythingAbout($newOne);

        $answer = $this->submitted($undo);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('is lent to Echidna Borrower now.', $answer);
        // The row shows the loan there is
        self::assertStringContainsString('id="lent-out-' . $newOne . '"', $answer);
        self::assertSame([$newOne], $this->openLoans());
        self::assertSame($before, $this->everythingAbout($newOne));
    }

    public function testUndoIsRefusedWhenTheReturnIsAPartOfTheHistoryByNow(): void
    {
        $loan = $this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower');
        $undo = $this->returned($loan);
        // Lent and back again
        $second = $this->lend(self::PUZZLE, self::COLLECTION, 'Echidna Borrower');
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReturnLentPuzzle($second, self::HOLDER));

        self::assertStringContainsString('That could not be undone.', $this->submitted($undo));
        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->openLoans());
    }

    public function testUndoIsRefusedOnceTheCollectionLeftTheOrganization(): void
    {
        $undo = $this->returned($this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower'));
        $this->database()->executeStatement('UPDATE collection SET organization_id = NULL WHERE id = :id', ['id' => self::COLLECTION]);

        self::assertStringContainsString('That could not be undone.', $this->submitted($undo));
        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->openLoans());
    }

    /**
     * Somebody else of the team on the same browser: the Undo was not made for them
     */
    public function testUndoIsOnlyForWhoeverRecordedTheReturn(): void
    {
        $undo = $this->returned($this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower'));
        TestingLogin::asPlayer($this->browser, self::HOLDER);

        $this->submitted($undo);
        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->openLoans());
    }

    public function testEveryRowKeepsItsOwnUndo(): void
    {
        $first = $this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower');
        $second = $this->lend(self::OTHER_PUZZLE, self::OTHER_COLLECTION, 'Wombat Borrower');
        $undoFirst = $this->returned($first);
        $this->returned($second);
        self::assertSame([], $this->openLoans());

        $this->submitted($undoFirst);
        self::assertSame([$first], $this->openLoans());
    }

    /**
     * O23: the loans of their collection alone, a borrower private to them without a name - and Undo keeps what they were not told
     */
    public function testALibrarianHasTheLoansOfTheirCollection(): void
    {
        $this->database()->insert('collection_librarian', ['id' => Uuid::uuid7()->toString(), 'collection_id' => self::COLLECTION, 'player_id' => self::LIBRARIAN, 'added_at' => TestClock::sqlParameter()]);
        $elsewhere = $this->lend(self::OTHER_PUZZLE, self::OTHER_COLLECTION, 'Wombat Borrower');
        $theirs = $this->lend(self::PUZZLE, self::COLLECTION, null, 'Kept at the office', PlayerFixture::PLAYER_PRIVATE);
        $before = $this->everythingAbout($theirs);

        TestingLogin::asPlayer($this->browser, self::LIBRARIAN);
        $link = $this->browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('[data-testid="organization-lending-link"] a');
        self::assertSame(self::PAGE, $link->attr('href'));

        $page = $this->pageOf(self::LIBRARIAN);
        self::assertSame([$theirs], $this->rows($page));
        // The requests are the team's
        self::assertSame(['Lent out 1', 'History'], $page->filter('#lending-tabs .page-tab')->each(static fn (Crawler $tab): string => $tab->text()));
        self::assertCount(0, $page->filter('[data-testid="lending-collections"]'));
        $html = $page->filter('main')->html();
        self::assertStringNotContainsString('Jane Smith', $html);
        self::assertStringNotContainsString('Kept at the office', $html);
        self::assertStringNotContainsString(mb_strtolower('Kept at the office'), $html);
        self::assertStringNotContainsString('Wombat', $html);

        $undo = $this->returned($theirs, self::LIBRARIAN);
        self::assertStringNotContainsString('Jane Smith', (string) $this->browser->getResponse()->getContent());

        // The token is real, the loan is of a collection they do not look after
        $this->browser->request('POST', $this->actionOf($elsewhere, 'returned'), ['_token' => $undo->filter('[name="_token"]')->attr('value')], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertSame([$elsewhere], $this->openLoans());

        self::assertStringNotContainsString('Kept at the office', $this->submitted($undo));
        self::assertSame($before, $this->everythingAbout($theirs));
    }

    public function testAPuzzleACompetitionKeepsSecretIsNotNamed(): void
    {
        $loan = $this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower');
        EventCollectionSeeding::keepSecret($this->database(), self::PUZZLE);
        $this->database()->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::PUZZLE]);

        $page = $this->pageOf(self::TEAM);
        self::assertStringContainsString('Secret puzzle', $this->row($page, $loan)->text());
        self::assertStringNotContainsString(self::PUZZLE, $page->filter('main')->html());
        self::assertSame('', $this->row($page, $loan)->attr('data-search'));

        // It comes back all the same, and Undo names it no more than the row did
        $undo = $this->returned($loan);
        self::assertStringNotContainsString(self::PUZZLE, (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString(self::PUZZLE, $this->submitted($undo));
        self::assertSame([$loan], $this->openLoans());
    }

    public function testPassOnDrawsTheRowAgain(): void
    {
        $loan = $this->lend(self::PUZZLE, self::COLLECTION, 'Numbat Borrower');
        $window = (string) $this->row($this->pageOf(self::TEAM), $loan)->filter('[data-testid="lent-out-pass-on"]')->attr('href');
        $form = $this->browser->request('GET', $window, server: ['HTTP_TURBO_FRAME' => 'modal-frame'])->filter('form[data-controller~="organization-lend"]')->form();
        // Typed into the picker, none of its options
        $form->disableValidation();
        $this->browser->submit($form, ['lend_puzzle_form[borrowerCode]' => 'Echidna Borrower'], serverParameters: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);

        $answer = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('target="lent-out-' . $loan . '"', $answer);
        self::assertStringContainsString('Echidna Borrower', $answer);
        self::assertSame([$loan], $this->openLoans());
    }

    private function lend(string $puzzleId, string $collectionId, null|string $borrower, null|string $notes = null, null|string $borrowerId = null): string
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new LendOrganizationPuzzles(
            actingPlayerId: self::HOLDER,
            organizationId: self::ORGANIZATION,
            puzzleIds: [$puzzleId],
            borrowerPlayerId: $borrowerId,
            borrowerName: $borrower,
            notes: $notes,
            collectionId: $collectionId,
        ));
        $id = $this->database()->fetchOne('SELECT id FROM lent_puzzle WHERE organization_id = :org AND puzzle_id = :puzzle', ['org' => self::ORGANIZATION, 'puzzle' => $puzzleId]);
        self::assertIsString($id);

        return $id;
    }

    private function startedDaysAgo(string $loanId, int $days): void
    {
        $this->database()->executeStatement("UPDATE lent_puzzle SET lent_at = lent_at - INTERVAL '{$days} days' WHERE id = :id", ['id' => $loanId]);
        $this->database()->executeStatement("UPDATE lent_puzzle_transfer SET transferred_at = transferred_at - INTERVAL '{$days} days' WHERE lent_puzzle_id = :id", ['id' => $loanId]);
    }

    /**
     * "Returned" on the row; answers the form of its Undo
     */
    private function returned(string $loanId, string $by = self::TEAM): Crawler
    {
        $form = $this->row($this->pageOf($by), $loanId)->filter('form');
        self::assertCount(1, $form);
        $answer = $this->submitted($form);
        self::assertResponseIsSuccessful();
        $row = (new Crawler($answer))->filter('#lent-out-' . $loanId . '[data-came-back]');
        self::assertCount(1, $row->filter('[data-testid="lent-out-came-back"]'));

        return $row;
    }

    /**
     * Sent as Turbo sends it
     */
    private function submitted(Crawler $around): string
    {
        $form = $around->nodeName() === 'form' ? $around : $around->filter('form');
        $fields = [];
        $form->filter('input[type="hidden"]')->each(static function (Crawler $input) use (&$fields): void {
            $fields[(string) $input->attr('name')] = (string) $input->attr('value');
        });
        $this->browser->request('POST', (string) $form->attr('action'), $fields, server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);

        return (string) $this->browser->getResponse()->getContent();
    }

    private function actionOf(string $loanId, string $what): string
    {
        return '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG . '/lending/' . $loanId . '/' . $what;
    }

    private function pageOf(string $viewer): Crawler
    {
        TestingLogin::asPlayer($this->browser, $viewer);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string> the loans in the order of the page
     */
    private function rows(Crawler $page): array
    {
        return $page->filter('[data-testid="lent-out-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-puzzle-id'));
    }

    private function row(Crawler $page, string $loanId): Crawler
    {
        $row = $page->filter('#lent-out-' . $loanId);
        self::assertCount(1, $row);

        return $row;
    }

    /**
     * @return list<mixed>
     */
    private function openLoans(): array
    {
        return $this->database()->fetchFirstColumn('SELECT id FROM lent_puzzle WHERE organization_id = :org ORDER BY id', ['org' => self::ORGANIZATION]);
    }

    /**
     * @return array{loan: list<array<string, mixed>>, hand_overs: list<array<string, mixed>>}
     */
    private function everythingAbout(string $loanId): array
    {
        return [
            'loan' => $this->database()->fetchAllAssociative('SELECT * FROM lent_puzzle WHERE id = :id', ['id' => $loanId]),
            // All of this puzzle in the organization: a return that stayed would be one more
            'hand_overs' => $this->database()->fetchAllAssociative('SELECT * FROM lent_puzzle_transfer WHERE organization_id = :org AND puzzle_id = (SELECT puzzle_id FROM lent_puzzle WHERE id = :id) ORDER BY transferred_at, id', ['org' => self::ORGANIZATION, 'id' => $loanId]),
        ];
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
