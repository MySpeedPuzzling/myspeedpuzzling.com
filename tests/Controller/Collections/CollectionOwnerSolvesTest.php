<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Solved by <owner>" on somebody else's collection page (docs/features/collections/home-collection/README.md "Owner
 * tools", "Solved by the owner"): who gets the owner's solves (CollectionOwnerSolves), what the cards carry, the
 * owner's "Share the solved ones" and the statement it costs. The privacy cases are the canaries' (PrivateProfile,
 * Blocklist, SharedCollection); the client side (chips, ?owner_solved) is CollectionFilterScriptTest's.
 *
 * Cast: OWNER = PLAYER_WITH_STRIPE, her public "My Ravensburger Collection" (more than 3 puzzles - the filter bar)
 * and main collection; VISITOR = PLAYER_REGULAR.
 */
final class CollectionOwnerSolvesTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string VISITOR = PlayerFixture::PLAYER_REGULAR;
    private const string PAGE = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;
    private const string MAIN_PAGE = '/en/puzzle-collection/' . self::OWNER;

    public function testAGuestGetsTheOwnersSolvesOnceHerSolvedListIsPublic(): void
    {
        $browser = self::createClient();

        // Her Solved puzzles list is private (the default): nothing of her solves
        $content = $this->page($browser, self::PAGE);
        self::assertStringNotContainsString('data-owner-solved', $content);
        self::assertStringNotContainsString('collection-owner-solved', $content);

        $this->makeSolvedListPublic();
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        $this->assertCardsCarryTheOwnersSolves($crawler);

        // Only her chips - a guest has no solves of their own
        self::assertCount(3, $crawler->filter('[data-collection-filter-target="ownerSolvedChip"]'));
        self::assertCount(0, $crawler->filter('[data-collection-filter-target="solvedChip"]'));
        self::assertSame('Solved by ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME, trim($crawler->filter('label[for="collection-owner-solved-1"]')->text()));
        self::assertSame('Not solved by ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME, trim($crawler->filter('label[for="collection-owner-solved-0"]')->text()));
        self::assertCount(3, $crawler->filter('[data-collection-filter-target="ownerSolvedChip"][data-url-param="owner_solved"]'));
        self::assertCount(0, $crawler->filter('.collection-share-solved'));
    }

    public function testASignedInVisitorGetsTheOwnersSolvesNextToTheirOwn(): void
    {
        $browser = self::createClient();
        $this->makeSolvedListPublic();
        TestingLogin::asPlayer($browser, self::VISITOR);

        foreach ([self::PAGE, self::MAIN_PAGE] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $this->assertCardsCarryTheOwnersSolves($crawler);
        }

        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(3, $crawler->filter('[data-collection-filter-target="solvedChip"]'));
        self::assertCount(3, $crawler->filter('[data-collection-filter-target="ownerSolvedChip"]'));
        // The link's parameter checks her chips, never the visitor's own
        self::assertCount(0, $crawler->filter('[data-collection-filter-target="solvedChip"][data-url-param]'));

        // Every chip's label clicks its own radio
        $ids = $crawler->filter('input[type="radio"]')->each(static fn (Crawler $radio): string => (string) $radio->attr('id'));
        self::assertSame($ids, array_values(array_unique($ids)));
    }

    public function testTheOwnersOwnPageIsUnchangedAndOffersTheLinkOnlyWhereItShowsSomething(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        // Her Solved puzzles list is private: a quiet way to its setting, no share that would filter nothing
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('data-owner-solved', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('.collection-share-solved'));
        $hint = $crawler->filter('[data-testid="collection-share-solved-hint"]');
        self::assertCount(1, $hint);
        self::assertStringStartsWith('/en/edit-solved-puzzles/' . self::OWNER . '?', (string) $hint->attr('href'));
        self::assertSame('modal-frame', $hint->attr('data-turbo-frame'));

        $this->makeSolvedListPublic();
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('data-owner-solved', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('[data-collection-filter-target="ownerSolvedChip"]'));
        // Her own Solved chips are the ones her link checks
        self::assertCount(3, $crawler->filter('[data-collection-filter-target="solvedChip"][data-url-param="owner_solved"]'));
        self::assertCount(0, $crawler->filter('[data-testid="collection-share-solved-hint"]'));

        $share = $crawler->filter('.collection-share-solved');
        self::assertCount(1, $share);
        self::assertSame('http://localhost' . self::PAGE . '?owner_solved=1', $share->attr('data-share-link-url-value'));
        self::assertSame('Share the solved ones', trim($share->text()));

        // A private collection: nobody to send it to
        $this->database()->executeStatement("UPDATE collection SET visibility = 'private' WHERE id = :id", ['id' => CollectionFixture::COLLECTION_PUBLIC]);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.collection-share-solved'));
        self::assertCount(0, $crawler->filter('[data-testid="collection-share-solved-hint"]'));
    }

    public function testTheOwnersMainCollectionSharesItsOwnAddress(): void
    {
        $browser = self::createClient();
        $this->makeSolvedListPublic();
        $this->database()->executeStatement("UPDATE player SET puzzle_collection_visibility = 'public' WHERE id = :id", ['id' => self::OWNER]);
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', self::MAIN_PAGE);
        self::assertResponseIsSuccessful();

        // Her main collection holds 5 puzzles: the filter bar
        self::assertCount(1, $crawler->filter('[data-collection-filter-target="sortSelect"]'));
        self::assertSame('http://localhost' . self::MAIN_PAGE . '?owner_solved=1', $crawler->filter('.collection-share-solved')->attr('data-share-link-url-value'));
    }

    /**
     * The way she actually goes (her Solved puzzles list is private by default): "Show others which ones you solved"
     * opens the list's setting in the modal, saving "Public" brings her back to the collection, where "Share the
     * solved ones" is now offered.
     */
    public function testTheOwnerMakesHerSolvedListPublicFromTheCollectionAndComesBackToShareIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', self::PAGE);
        $hint = (string) $crawler->filter('[data-testid="collection-share-solved-hint"]')->attr('href');

        $modal = $browser->request('GET', $hint, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        $form = $modal->filter('form')->form();
        self::assertStringContainsString('return=' . self::PAGE, (string) $modal->filter('form')->attr('action'));
        $form['edit_solved_puzzles_form[visibility]'] = '0'; // Public
        $browser->submit($form);

        self::assertResponseRedirects(self::PAGE);
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('.collection-share-solved'));
        self::assertCount(0, $crawler->filter('[data-testid="collection-share-solved-hint"]'));

        // A return that is no path of this site is ignored: the library, as before
        $this->database()->executeStatement("UPDATE player SET solved_puzzles_visibility = 'private' WHERE id = :id", ['id' => self::OWNER]);
        $modal = $browser->request('GET', '/en/edit-solved-puzzles/' . self::OWNER . '?return=https://evil.example/x', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $form = $modal->filter('form')->form();
        $form['edit_solved_puzzles_form[visibility]'] = '0'; // Public
        $browser->submit($form);
        self::assertResponseRedirects('/en/puzzle-library/' . self::OWNER);
    }

    /**
     * At most one statement more, and only for somebody who may know the owner's solves: none while her list is
     * private, none on her own page (her own chips read her puzzle statuses, loaded anyway).
     */
    public function testTheOwnersSolvesCostOneStatementOnlyWhereTheyAreShown(): void
    {
        $browser = self::createClient();

        $guestPrivate = $this->measure($browser, self::PAGE);
        TestingLogin::asPlayer($browser, self::VISITOR);
        $visitorPrivate = $this->measure($browser, self::PAGE);
        TestingLogin::asPlayer($browser, self::OWNER);
        $ownerPrivate = $this->measure($browser, self::PAGE);

        $this->makeSolvedListPublic();

        $browser->restart();
        self::assertSame($guestPrivate + 1, $this->measure($browser, self::PAGE), 'guest');
        TestingLogin::asPlayer($browser, self::VISITOR);
        self::assertSame($visitorPrivate + 1, $this->measure($browser, self::PAGE), 'visitor');
        TestingLogin::asPlayer($browser, self::OWNER);
        self::assertSame($ownerPrivate, $this->measure($browser, self::PAGE), 'owner');

        // Her block of the viewer is read by that one statement: it runs, nothing is rendered
        $this->database()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_random_uuid(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => self::OWNER, 'blocked' => self::VISITOR],
        );
        $browser->restart();
        TestingLogin::asPlayer($browser, self::VISITOR);
        self::assertSame($visitorPrivate + 1, $this->measure($browser, self::PAGE), 'visitor she blocked');
        self::assertStringNotContainsString('data-owner-solved', (string) $browser->getResponse()->getContent());
    }

    /**
     * A private owner hidden from the viewer: decided from the profile row the page has anyway - no statement
     */
    public function testAMaskedOwnersSolvesCostNothing(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);

        $listPrivate = $this->measure($browser, self::PAGE);
        $this->makeSolvedListPublic();
        $browser->restart();
        self::assertSame($listPrivate, $this->measure($browser, self::PAGE));
        self::assertStringNotContainsString('data-owner-solved', (string) $browser->getResponse()->getContent());
    }

    private function assertCardsCarryTheOwnersSolves(Crawler $crawler): void
    {
        /** @var GetPlayerSolvedPuzzles $query */
        $query = self::getContainer()->get(GetPlayerSolvedPuzzles::class);
        $solved = array_flip(array_map(static fn (SolvedPuzzleOverview $puzzle): string => $puzzle->puzzleId, $query->allByPlayerId(self::OWNER)));

        $cards = $crawler->filter('[data-collection-filter-target="item"]');
        self::assertGreaterThan(0, $cards->count());

        $values = $cards->each(static function (Crawler $card) use ($solved): string {
            $puzzleId = (string) $card->attr('data-puzzle-id');
            $value = (string) $card->attr('data-owner-solved');
            self::assertSame(isset($solved[$puzzleId]) ? '1' : '0', $value, $puzzleId);
            // The quiet line on exactly the ones she solved
            self::assertCount($value === '1' ? 1 : 0, $card->filter('[data-testid="collection-owner-solved"]'), $puzzleId);

            return $value;
        });

        self::assertContains('1', $values, 'No canary: the owner solved none of these puzzles.');
    }

    private function makeSolvedListPublic(): void
    {
        $this->database()->executeStatement("UPDATE player SET solved_puzzles_visibility = 'public' WHERE id = :id", ['id' => self::OWNER]);
    }

    private function database(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    private function measure(KernelBrowser $browser, string $url): int
    {
        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->queryCount($browser);
    }
}
