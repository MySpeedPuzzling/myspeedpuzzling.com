<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerBorrowRequest;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Message\BlockUser;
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
 * The page "Lending" of an organization's team (docs/features/collections/organization-collections.md O26).
 *
 * ORGANIZATION_RIVERBEND: creator PLAYER_WITH_STRIPE (holds the collection), maintainer PLAYER_WITH_FAVORITES. Asks:
 * PLAYER_REGULAR and PLAYER_PRIVATE.
 */
final class OrganizationLendingTest extends WebTestCase
{
    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string PAGE = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG . '/lending';
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string ASKER = PlayerFixture::PLAYER_REGULAR;
    private const string SECOND_ASKER = PlayerFixture::PLAYER_PRIVATE;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => self::ORGANIZATION, 'id' => self::COLLECTION]);
    }

    /**
     * The way of one ask over the page: waiting, promised, out, answered - and the number beside the links to it.
     */
    public function testAnAskMovesFromPartToPart(): void
    {
        $page = $this->pageOf(self::TEAM);
        self::assertSame([], $this->parts($page));
        self::assertStringContainsString('No requests right now', $page->text());
        self::assertSame([null, null], $this->numbersBesideTheLinks());

        $first = $this->ask(self::ASKER);
        $this->ask(self::SECOND_ASKER);
        self::assertSame(['2', '2'], $this->numbersBesideTheLinks());

        $page = $this->pageOf(self::TEAM);
        self::assertSame(['lending-to-answer'], $this->parts($page));
        $cards = $page->filter('[data-testid="lending-to-answer"] .card');
        self::assertCount(2, $cards);
        // Who asks is named also when private: asking was their consent. Two want the same box
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $cards->eq(0)->text());
        self::assertStringContainsString('2 people asked for this', $cards->eq(0)->text());
        self::assertSame('/en/borrow-requests/' . $first, $cards->eq(0)->filter('a.btn')->attr('href'));

        $this->answer($first, self::HOLDER, 'yes');
        self::assertSame(['1', '1'], $this->numbersBesideTheLinks());
        $page = $this->pageOf(self::TEAM);
        self::assertSame(['lending-to-answer', 'lending-to-hand-over'], $this->parts($page));
        $promised = $page->filter('[data-testid="lending-to-hand-over"] .card');
        self::assertCount(1, $promised);
        self::assertStringContainsString('Answered by ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME, $promised->text());
        self::assertSame('/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE . '?request=' . $first, $promised->filter('[data-testid="lending-lend"]')->attr('href'));

        self::assertCount(1, $this->browser->request('GET', '/en/borrow-requests/' . $first)->filter('[data-testid="borrow-request-lend"]'));

        // Somebody else has the box: it has to come back first
        $this->database()->executeStatement(
            "INSERT INTO lent_puzzle (id, lent_at, puzzle_id, organization_id, current_holder_name) VALUES (:id, " . TestClock::SQL_NOW . ", :puzzle, :org, 'Wanda Withoutaccount')",
            ['id' => Uuid::uuid7()->toString(), 'puzzle' => self::PUZZLE, 'org' => self::ORGANIZATION],
        );
        $promised = $this->pageOf(self::TEAM)->filter('[data-testid="lending-to-hand-over"] .card');
        self::assertStringContainsString('Lent out right now', $promised->text());
        self::assertCount(0, $promised->filter('[data-testid="lending-lend"]'));
        $ofTheRequest = $this->browser->request('GET', '/en/borrow-requests/' . $first)->filter('[data-testid="borrow-request-answer-form"]');
        self::assertStringContainsString('Lent out right now', $ofTheRequest->text());
        self::assertStringNotContainsString('/lend/', $ofTheRequest->html());

        $this->database()->executeStatement("UPDATE borrow_request_item SET status = 'lent', closed_at = " . TestClock::SQL_NOW . ' WHERE request_id = :id', ['id' => $first]);
        $page = $this->pageOf(self::TEAM);
        self::assertSame(['lending-to-answer', 'lending-answered'], $this->parts($page));
        self::assertSame('Lent', $page->filter('[data-testid="lending-answered"] li .label-pill')->text());

        // A month later it is no news
        $this->database()->executeStatement("UPDATE borrow_request_item SET answered_at = answered_at - INTERVAL '31 days', closed_at = closed_at - INTERVAL '31 days' WHERE request_id = :id", ['id' => $first]);
        self::assertSame(['lending-to-answer'], $this->parts($this->pageOf(self::TEAM)));
    }

    public function testAnAskNobodyAnsweredIsNoAnswer(): void
    {
        $request = $this->ask(self::ASKER);
        $this->database()->executeStatement("UPDATE borrow_request_item SET status = 'withdrawn', closed_at = " . TestClock::SQL_NOW . ' WHERE request_id = :id', ['id' => $request]);
        self::assertSame([], $this->parts($this->pageOf(self::TEAM)));
    }

    /**
     * Who asks an organization, and who is on its team, is for the team alone.
     */
    public function testNobodyButTheTeamOpensItOrIsShownTheWayThere(): void
    {
        $this->ask(self::ASKER);
        $librarian = PlayerFixture::PLAYER_PRIVATE;
        $this->database()->executeStatement(
            'INSERT INTO collection_librarian (id, collection_id, player_id, added_at) VALUES (:id, :collection, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'collection' => self::COLLECTION, 'player' => $librarian],
        );

        foreach ([self::ASKER, PlayerFixture::PLAYER_ADMIN, $librarian] as $viewer) {
            TestingLogin::asPlayer($this->browser, $viewer);
            $this->browser->request('GET', self::PAGE);
            self::assertResponseStatusCodeSame(404, $viewer);
            // A librarian's collection leads to what is lent out, never to the requests (O27)
            self::assertSame([$viewer === $librarian, false], $this->linksShown(), $viewer);
        }

        self::assertSame([self::PAGE . '/lent-out'], $this->browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('main a[href*="/lending"]')->each(static fn (Crawler $link): string => (string) $link->attr('href')));

        foreach ([self::HOLDER, self::TEAM] as $viewer) {
            $this->pageOf($viewer);
            self::assertSame([true, true], $this->linksShown(), $viewer);
        }

        $this->browser->getCookieJar()->clear();
        $this->browser->request('GET', self::PAGE);
        self::assertResponseRedirects();
        self::assertSame([false, false], $this->linksShown(), 'guest');
    }

    /**
     * Blocks and private profiles, for the one who reads: whoever they block does not ask, whoever answered is not named -
     * and the number counts what the page shows.
     */
    public function testWhoeverIsHiddenFromTheReaderIsLeftOutOfTheListAndTheNumber(): void
    {
        $waiting = $this->ask(self::ASKER);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new BlockUser(self::TEAM, self::ASKER));
        self::assertSame([], $this->parts($this->pageOf(self::TEAM)));
        self::assertSame([null, null], $this->numbersBesideTheLinks());
        self::assertSame(['lending-to-answer'], $this->parts($this->pageOf(self::HOLDER)));

        $this->answer($waiting, self::HOLDER, 'yes');
        self::assertStringContainsString('Answered by you', $this->pageOf(self::HOLDER)->filter('[data-testid="lending-to-hand-over"]')->text());

        // A block between two of the team: the answer stays, its name goes
        $second = $this->ask(self::SECOND_ASKER);
        $this->answer($second, self::HOLDER, 'yes');
        $this->database()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::HOLDER]);
        $promised = $this->pageOf(self::TEAM)->filter('[data-testid="lending-to-hand-over"]');
        self::assertStringContainsString('Answered', $promised->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $promised->text());
    }

    public function testAPuzzleACompetitionKeepsSecretIsNotNamed(): void
    {
        $this->answer($this->ask(self::ASKER), self::HOLDER, 'yes');
        $name = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => self::PUZZLE]);
        self::assertIsString($name);
        self::assertStringContainsString($name, $this->pageOf(self::TEAM)->filter('main')->text());

        EventCollectionSeeding::keepSecret($this->database(), self::PUZZLE);
        $this->database()->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::PUZZLE]);
        $page = $this->pageOf(self::TEAM)->filter('[data-testid="lending-to-hand-over"]');
        self::assertStringContainsString('Secret puzzle', $page->text());
        self::assertStringContainsString('Secret until a competition reveals it', $page->text());
        self::assertStringNotContainsString($name, $page->html());
        self::assertStringNotContainsString(self::PUZZLE, $page->html());
    }

    /**
     * The puzzles of a request go by name; the place of a secret one would tell where its name stands
     */
    public function testWhoWaitsLongestForThePuzzleStandsOnTop(): void
    {
        $first = $this->ask(self::ASKER);
        $second = $this->ask(self::SECOND_ASKER);
        $this->answer($first, self::HOLDER, 'yes');
        $this->answer($second, self::HOLDER, 'yes');
        $requests = fn (): array => $this->pageOf(self::TEAM)->filter('[data-testid="lending-to-hand-over"] .card')->each(
            static fn (Crawler $card): bool => str_contains($card->html(), $first),
        );

        // Both ways round, so that no other order of the two can pass
        $this->database()->executeStatement("UPDATE borrow_request_item SET answered_at = answered_at - INTERVAL '1 day' WHERE request_id = :id", ['id' => $first]);
        self::assertSame([true, false], $requests());
        $this->database()->executeStatement("UPDATE borrow_request_item SET answered_at = answered_at - INTERVAL '2 days' WHERE request_id = :id", ['id' => $second]);
        self::assertSame([false, true], $requests());
    }

    public function testASecretPuzzleComesLastInItsRequest(): void
    {
        $request = $this->ask(self::ASKER);
        $this->database()->executeStatement("UPDATE puzzle SET name = 'Aardvark Bay' WHERE id = :id", ['id' => self::PUZZLE]);
        $this->database()->executeStatement("UPDATE puzzle SET name = 'Zebra Coast' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_01]);
        $this->database()->executeStatement(
            "INSERT INTO borrow_request_item (id, request_id, asker_id, organization_id, puzzle_id, status) VALUES (:id, :request, :asker, :org, :puzzle, 'waiting')",
            ['id' => Uuid::uuid7()->toString(), 'request' => $request, 'asker' => self::ASKER, 'org' => self::ORGANIZATION, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
        self::assertMatchesRegularExpression('/Aardvark Bay.*Zebra Coast/s', $this->pageOf(self::TEAM)->filter('[data-testid="lending-to-answer"]')->text());

        EventCollectionSeeding::keepSecret($this->database(), self::PUZZLE);
        $this->database()->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::PUZZLE]);
        self::assertMatchesRegularExpression('/Zebra Coast.*Secret puzzle/s', $this->pageOf(self::TEAM)->filter('[data-testid="lending-to-answer"]')->text());
    }

    private function pageOf(string $viewer): Crawler
    {
        TestingLogin::asPlayer($this->browser, $viewer);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string>
     */
    private function parts(Crawler $page): array
    {
        return array_values(array_filter($page->filter('main section[data-testid]')->each(static fn (Crawler $part): string => (string) $part->attr('data-testid'))));
    }

    /**
     * On the collection's page and on the organization's, for whoever is signed in
     *
     * @return list<null|string>
     */
    private function numbersBesideTheLinks(): array
    {
        return array_map(function (string $address): null|string {
            $link = $this->browser->request('GET', $address)->filter('[data-testid="organization-lending-link"]');
            self::assertCount(1, $link, $address);
            $number = $link->filter('.label-count');

            return count($number) === 0 ? null : trim($number->text());
        }, $this->addressesWithALink());
    }

    /**
     * @return list<bool>
     */
    private function linksShown(): array
    {
        return array_map(function (string $address): bool {
            $this->browser->request('GET', $address);
            self::assertResponseIsSuccessful();

            return str_contains((string) $this->browser->getResponse()->getContent(), '/lending');
        }, $this->addressesWithALink());
    }

    /**
     * @return list<string>
     */
    private function addressesWithALink(): array
    {
        return ['/en/collection/' . self::COLLECTION, '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG];
    }

    private function ask(string $asker): string
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: $asker,
            puzzlesByOwner: [],
            puzzlesByOrganization: [self::ORGANIZATION => [self::PUZZLE]],
            collections: [self::PUZZLE => self::COLLECTION],
        ));
        $id = $this->database()->fetchOne('SELECT id FROM borrow_request WHERE organization_id = :org AND asker_id = :asker ORDER BY id DESC', ['org' => self::ORGANIZATION, 'asker' => $asker]);
        self::assertIsString($id);

        return $id;
    }

    private function answer(string $requestId, string $by, string $answer): void
    {
        $itemId = $this->database()->fetchOne('SELECT id FROM borrow_request_item WHERE request_id = :id', ['id' => $requestId]);
        self::assertIsString($itemId);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AnswerBorrowRequest(requestId: $requestId, playerId: $by, answers: [$itemId => $answer]));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
