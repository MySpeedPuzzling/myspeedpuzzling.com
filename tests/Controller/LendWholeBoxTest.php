<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * "Just this puzzle / The whole box" when a puzzle is lent or borrowed, and "Return all 3 from the box"
 * (docs/features/multi-box/README.md "As built: part 9").
 */
final class LendWholeBoxTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use QueryCountAssertions;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame'];
    private const array STREAM = self::WINDOW + ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];
    private const array ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];
    // The player's own, at home
    private const string HOME_1 = PuzzleFixture::PUZZLE_1000_03;
    private const string HOME_2 = PuzzleFixture::PUZZLE_1000_05;
    private const string HOME_3 = PuzzleFixture::PUZZLE_300;
    // LENT_01: the player's, at PLAYER_REGULAR's
    private const string LENT = PuzzleFixture::PUZZLE_2000;
    // LENT_05: PLAYER_REGULAR's, at the player's
    private const string BORROWED = PuzzleFixture::PUZZLE_1500_02;
    // In none of the player's collections
    private const string FOREIGN_1 = PuzzleFixture::PUZZLE_6000;
    private const string FOREIGN_2 = PuzzleFixture::PUZZLE_5000;

    // Whom the player borrows from
    private const string OWNER = PlayerFixture::PLAYER_ADMIN;

    private KernelBrowser $browser;
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = ? AND puzzle_id IN (?, ?)', [self::PLAYER, self::FOREIGN_1, self::FOREIGN_2]);
        $this->database->executeStatement('DELETE FROM lent_puzzle WHERE puzzle_id IN (?, ?, ?, ?, ?)', [self::HOME_1, self::HOME_2, self::HOME_3, self::FOREIGN_1, self::FOREIGN_2]);
        TestingLogin::asPlayer($this->browser, self::PLAYER);
    }

    public function testTheWindowAsksOnlyForAPuzzleFromABoxAndNamesWhatStaysOut(): void
    {
        self::assertCount(0, $this->window('/en/lend/' . self::HOME_1)->filter('[name="box"]'));
        self::assertCount(0, $this->window('/en/borrow/' . self::HOME_1)->filter('[name="box"]'));

        $boxId = $this->box([self::HOME_1, self::HOME_2, self::LENT, self::BORROWED, self::FOREIGN_1]);
        $lend = $this->window('/en/lend/' . self::HOME_1);
        $choices = $lend->filter('input[name="box"]');
        self::assertSame(['', $boxId], $choices->extract(['value']));
        self::assertNotNull($choices->eq(0)->attr('checked'), 'today\'s flow does not change');
        self::assertSame([
            'Left out, already lent: ' . $this->nameOf(self::LENT) . '.',
            'Left out, already borrowed: ' . $this->nameOf(self::BORROWED) . '.',
            'Left out, not in your collection: ' . $this->nameOf(self::FOREIGN_1) . '.',
        ], $lend->filter('[data-testid="left-out"]')->extract(['_text']));
        self::assertCount(1, $lend->filter('.btn-primary'));
        // With the question the form is taller than a small phone: its end stays in view (docs/design-system/forms.md)
        self::assertSame('lend-puzzle', $lend->filter('[data-modal-scrollable] > .modal-footer button[type="submit"]')->attr('form'));
        self::assertCount(1, $lend->filter('form#lend-puzzle'));

        // Somebody else's box may be borrowed whole, whatever the player has at home
        self::assertSame([
            'Left out, already lent: ' . $this->nameOf(self::LENT) . '.',
            'Left out, already borrowed: ' . $this->nameOf(self::BORROWED) . '.',
        ], $this->window('/en/borrow/' . self::FOREIGN_1)->filter('[data-testid="left-out"]')->extract(['_text']));

        // The page of its own asks the same
        self::assertSame(['', $boxId], $this->browser->request('GET', '/en/lend/' . self::HOME_1)->filter('main input[name="box"]')->extract(['value']));
    }

    /**
     * A field without a model of its own is looked for by its name in the window's Live Component, and a `box` is not there: every
     * choice threw in the browser. Drawn again while it is open, the window keeps what was chosen
     */
    public function testTheChoiceIsAFieldOfTheWindowsComponent(): void
    {
        $boxId = $this->box([self::HOME_1, self::HOME_2]);

        foreach (['lend' => 'LendPuzzleForm', 'borrow' => 'BorrowPuzzleForm'] as $path => $component) {
            self::assertSame(['norender|boxId', 'norender|boxId'], $this->window("/en/{$path}/" . self::HOME_1)->filter('input[name="box"]')->extract(['data-model']), $path);

            $window = $this->createLiveComponent($component, ['puzzleId' => self::HOME_1], $this->browser)->set('boxId', $boxId);
            self::assertSame([$boxId], $window->render()->crawler()->filter('input[name="box"][checked]')->extract(['value']), $path);
        }
    }

    /**
     * The boxes of the puzzle are one statement for everybody with a membership; only with a box come the player's statuses
     */
    public function testWhatTheQuestionCosts(): void
    {
        $cost = function (string $url): int {
            $this->window($url);
            $this->startCountingQueries($this->browser);
            $this->window($url);

            return $this->queryCount($this->browser);
        };
        $without = array_map($cost, ['/en/lend/' . self::HOME_1, '/en/borrow/' . self::HOME_1]);
        $this->box([self::HOME_1, self::HOME_2, self::LENT]);
        $with = array_map($cost, ['/en/lend/' . self::HOME_1, '/en/borrow/' . self::HOME_1]);

        self::assertSame([8, 8], $without);
        self::assertSame([9, 9], $with);
    }

    public function testNoQuestionWhenNoOtherPuzzleOfTheBoxCanGo(): void
    {
        $this->box([self::HOME_1, self::LENT, self::FOREIGN_1]);

        self::assertCount(0, $this->window('/en/lend/' . self::HOME_1)->filter('[name="box"]'));
    }

    public function testTheWholeBoxIsLentWithoutThePuzzlesThatAreAway(): void
    {
        $boxId = $this->box([self::HOME_1, self::HOME_2, self::LENT, self::FOREIGN_1]);

        $this->lend(self::HOME_1, $boxId, 'Zoe', self::STREAM);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $this->browser->getResponse()->getContent());

        $loans = $this->holders();
        self::assertSame(['Zoe', 'Zoe'], [$loans[self::HOME_1] ?? null, $loans[self::HOME_2] ?? null]);
        self::assertArrayNotHasKey(self::FOREIGN_1, $loans);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $loans[self::LENT], 'whoever has it keeps it');
        self::assertStringContainsString(
            '2 puzzles lent to Zoe. Left out, already lent: ' . $this->nameOf(self::LENT) . '. Left out, not in your collection: ' . $this->nameOf(self::FOREIGN_1) . '.',
            $this->browser->request('GET', '/en/box/' . $boxId)->filter('body')->text(),
        );
    }

    public function testJustThisPuzzleLendsOne(): void
    {
        $this->box([self::HOME_1, self::HOME_2]);

        $this->lend(self::HOME_1, '', 'Zoe');
        self::assertResponseRedirects('/en/puzzle/' . self::HOME_1);
        self::assertSame('Zoe', $this->holders()[self::HOME_1] ?? null);
        self::assertArrayNotHasKey(self::HOME_2, $this->holders());
    }

    public function testTheWholeBoxIsBorrowed(): void
    {
        $boxId = $this->box([self::FOREIGN_1, self::FOREIGN_2, self::BORROWED]);

        $this->browser->request('POST', '/en/borrow/' . self::FOREIGN_1, ['borrow_puzzle_form' => ['ownerCode' => 'Zoe', '_token' => 'csrf-token'], 'box' => $boxId], server: self::ORIGIN);
        self::assertResponseRedirects('/en/puzzle/' . self::FOREIGN_1);
        self::assertSame(['Zoe', 'Zoe'], $this->database->fetchFirstColumn('SELECT owner_name FROM lent_puzzle WHERE current_holder_player_id = ? AND puzzle_id IN (?, ?)', [self::PLAYER, self::FOREIGN_1, self::FOREIGN_2]));
        self::assertStringContainsString('2 puzzles marked as borrowed. Left out, already borrowed: ' . $this->nameOf(self::BORROWED) . '.', $this->browser->followRedirect()->filter('body')->text());
    }

    /**
     * One puzzle goes on from whoever has it, and the borrower is told nothing. A box takes nothing from anybody: it names
     * the puzzle, but not why it stays
     */
    public function testABorrowedBoxTakesNothingFromSomebodyElseAndDoesNotSayWhy(): void
    {
        $boxId = $this->box([self::FOREIGN_1, self::FOREIGN_2]);
        $this->lendTo(self::FOREIGN_1, self::OWNER, 'Mia');

        // The window is opened before anybody is named: it knows the player's own things only
        self::assertCount(0, $this->window('/en/borrow/' . self::FOREIGN_2)->filter('[data-testid="left-out"]'));
        $said = $this->borrowFromOwner(self::FOREIGN_2, $boxId);
        self::assertStringContainsString('1 puzzle marked as borrowed. Left out, cannot be borrowed right now: ' . $this->nameOf(self::FOREIGN_1) . '.', $said);
        self::assertStringNotContainsString('already lent', $said);
        self::assertStringNotContainsString('Mia', $said);
        self::assertEquals(
            [self::FOREIGN_1 => 'Mia', self::FOREIGN_2 => self::PLAYER],
            array_intersect_key($this->holders(self::OWNER), [self::FOREIGN_1 => true, self::FOREIGN_2 => true]),
        );

        // All of them are with somebody: nothing to borrow, and nothing is taken
        $this->database->executeStatement('UPDATE lent_puzzle SET current_holder_player_id = NULL, current_holder_name = ? WHERE puzzle_id = ?', ['Mia', self::FOREIGN_2]);
        $said = $this->borrowFromOwner(self::FOREIGN_2, $boxId);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('cannot be borrowed right now', $said);
        self::assertStringNotContainsString('already lent', $said);
        self::assertStringNotContainsString('Mia', $said);
        self::assertSame('Mia', $this->holders(self::OWNER)[self::FOREIGN_2]);
    }

    /**
     * What one puzzle does not tell today, the box does not either: it is saved, the same words, no name
     *
     * @param array{collection?: true, private?: true, blocks?: true} $owner
     */
    #[TestWith([['collection' => true]], 'has them')]
    #[TestWith([[]], 'does not have them')]
    #[TestWith([['collection' => true, 'private' => true]], 'has a private profile')]
    #[TestWith([['private' => true]], 'has a private profile and not the puzzles')]
    #[TestWith([['collection' => true, 'blocks' => true]], 'blocks the borrower')]
    #[TestWith([['blocks' => true]], 'blocks the borrower and does not have them')]
    public function testABorrowedBoxTellsNoMoreOfItsOwnerThanOnePuzzleDoes(array $owner): void
    {
        $boxId = $this->box([self::FOREIGN_1, self::FOREIGN_2]);
        $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = ? AND puzzle_id IN (?, ?)', [self::OWNER, self::FOREIGN_1, self::FOREIGN_2]);
        $this->database->executeStatement('DELETE FROM user_block WHERE blocker_id = ? OR blocked_id = ?', [self::OWNER, self::OWNER]);
        $this->database->executeStatement("UPDATE player SET name = 'Canary Lender', is_private = ? WHERE id = ?", [isset($owner['private']) ? 1 : 0, self::OWNER]);

        if (isset($owner['collection'])) {
            $this->own(self::OWNER, self::FOREIGN_1, self::FOREIGN_2);
        }

        if (isset($owner['blocks'])) {
            $this->database->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), ?, ?, " . TestClock::SQL_NOW . ", 'self')",
                [self::OWNER, self::PLAYER],
            );
        }

        // One puzzle, today
        self::assertSame('Puzzle was marked as borrowed.', $this->borrowFromOwner(self::FOREIGN_1, ''));
        $this->database->executeStatement('DELETE FROM lent_puzzle WHERE owner_player_id = ? AND puzzle_id = ?', [self::OWNER, self::FOREIGN_1]);

        self::assertStringNotContainsString('Canary Lender', $this->window('/en/borrow/' . self::FOREIGN_1)->text());
        self::assertSame('2 puzzles marked as borrowed.', $this->borrowFromOwner(self::FOREIGN_1, $boxId));
        self::assertEquals(
            [self::FOREIGN_1 => self::PLAYER, self::FOREIGN_2 => self::PLAYER],
            array_intersect_key($this->holders(self::OWNER), [self::FOREIGN_1 => true, self::FOREIGN_2 => true]),
        );
    }

    public function testTheChoiceSaysHowManyGo(): void
    {
        $line = fn (string $url): string => $this->window($url)->filter('.box-choice-text b')->last()->text();
        $boxId = $this->box([self::HOME_1, self::HOME_2, self::LENT]);
        self::assertSame("The whole box, 2\u{A0}of\u{A0}3\u{A0}puzzles", $line('/en/lend/' . self::HOME_1));

        // From the box's page the name stands there, the number under it
        $window = $this->window('/en/lend/' . self::HOME_1 . '?context=box&box=' . $boxId);
        self::assertSame('Lend the box', $window->filter('.modal-title')->text());
        self::assertStringContainsString("2\u{A0}of\u{A0}3\u{A0}puzzles", $window->filter('.box-choice-option')->text());

        // Of two puzzles one is at home
        $this->lendTo(self::HOME_2, self::PLAYER, 'Zoe');
        self::assertStringContainsString("1\u{A0}of\u{A0}3\u{A0}puzzles", $this->window('/en/lend/' . self::HOME_1 . '?context=box&box=' . $boxId)->filter('.box-choice-option')->text());

        // All of them go: the words of the collection
        $this->box([self::FOREIGN_1, self::FOREIGN_2]);
        self::assertSame('The whole box', $line('/en/borrow/' . self::FOREIGN_1));
    }

    public function testABoxThatIsGoneLendsNothingAndTheWindowSaysSo(): void
    {
        $this->box([self::HOME_1, self::HOME_2]);

        $page = $this->lend(self::HOME_1, '018d0000-0000-7000-8000-000000000000', 'Zoe', self::STREAM);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Nothing was saved.', $page->filter('#modal-frame form')->text());
        self::assertSame('Zoe', $page->filter('input[name="lend_puzzle_form[borrowerCode]"]')->attr('value'));
        self::assertArrayNotHasKey(self::HOME_1, $this->holders(), 'never the one puzzle instead');
    }

    public function testACodeNobodyHasKeepsTheWholeBoxPicked(): void
    {
        $picked = static fn (Crawler $page): array => $page->filter('input[name="box"][checked]')->extract(['value']);
        $lent = $this->box([self::HOME_1, self::HOME_2]);
        $borrowed = $this->box([self::FOREIGN_1, self::FOREIGN_2]);
        $before = $this->holders();

        foreach (['the window' => self::STREAM, 'the page' => []] as $where => $server) {
            self::assertSame([$lent], $picked($this->lend(self::HOME_1, $lent, '#ZZZZZZ', $server)), $where);
            self::assertResponseStatusCodeSame(422);

            self::assertSame([$borrowed], $picked($this->browser->request('POST', '/en/borrow/' . self::FOREIGN_1, ['borrow_puzzle_form' => ['ownerCode' => '#ZZZZZZ', '_token' => 'csrf-token'], 'box' => $borrowed], server: $server + self::ORIGIN)), $where);
            self::assertResponseStatusCodeSame(422);
        }

        self::assertSame($before, $this->holders());
    }

    public function testWithoutAMembershipNothingIsLentOrBorrowed(): void
    {
        $boxId = $this->box([self::HOME_1, self::HOME_2]);
        $this->database->executeStatement('DELETE FROM lent_puzzle');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->own(PlayerFixture::PLAYER_REGULAR, self::HOME_1, self::HOME_2);

        $this->lend(self::HOME_1, $boxId, 'Zoe');
        $this->browser->request('POST', '/en/borrow/' . self::HOME_1, ['borrow_puzzle_form' => ['ownerCode' => 'Zoe', '_token' => 'csrf-token'], 'box' => $boxId], server: self::ORIGIN);
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM lent_puzzle'));
        self::assertCount(0, $this->window('/en/lend/' . self::HOME_1)->filter('[name="box"], form'));

        // The box's page: the button opens the members' window
        $button = $this->browser->request('GET', '/en/box/' . $boxId)->filter('[data-testid="lend-box"]');
        self::assertSame(['button', '#membersExclusiveModal'], [$button->nodeName(), $button->attr('data-bs-target')]);
    }

    public function testASecretPuzzleOfTheBoxIsNeverNamed(): void
    {
        $boxId = $this->box([self::HOME_1, self::HOME_2, self::HOME_3]);
        $this->database->update('puzzle', ['name' => 'Moonlit Regatta'], ['id' => self::HOME_3]);
        self::assertStringContainsString('Moonlit Regatta', $this->window('/en/lend/' . self::HOME_3)->text(), 'control');
        $this->database->update('puzzle', ['hide_until' => '2099-12-31 00:00:00'], ['id' => self::HOME_3]);

        foreach (['/en/lend/' . self::HOME_1, '/en/borrow/' . self::HOME_1, '/en/lend/' . self::HOME_1 . '?context=box&box=' . $boxId] as $url) {
            $window = $this->window($url);
            self::assertGreaterThan(0, $window->filter('[name="box"]')->count(), 'control: the box is there');
            self::assertStringNotContainsString('Moonlit Regatta', $window->html());
            self::assertStringNotContainsString(self::HOME_3, $window->html());
            self::assertStringContainsString('2 puzzles', $window->text());
        }

        $this->lend(self::HOME_1, $boxId, 'Zoe');
        self::assertStringNotContainsString('Moonlit Regatta', $this->browser->followRedirect()->filter('main')->text());
        self::assertArrayNotHasKey(self::HOME_3, $this->holders());
    }

    public function testTheBoxPageLendsTheBox(): void
    {
        // Its first puzzle is away: the others can still go
        $boxId = $this->box([self::LENT, self::HOME_1, self::HOME_2]);
        $button = $this->browser->request('GET', '/en/box/' . $boxId)->filter('[data-testid="lend-box"]');
        self::assertSame('Lend the box', $button->text());

        $window = $this->window((string) $button->attr('href'));
        self::assertSame(['hidden'], $window->filter('[name="box"]')->extract(['type']), 'nothing to choose');
        self::assertCount(0, $window->filter('.puzzle-rows-compact-alone'), 'no puzzle was picked');
        self::assertSame(['Left out, already lent: ' . $this->nameOf(self::LENT) . '.'], $window->filter('[data-testid="left-out"]')->extract(['_text']));

        $this->browser->submit($window->filter('form')->form(), ['lend_puzzle_form[borrowerCode]' => 'Zoe'], self::ORIGIN);
        self::assertResponseRedirects('/en/box/' . $boxId);
        self::assertSame(['Zoe', 'Zoe'], [$this->holders()[self::HOME_1] ?? null, $this->holders()[self::HOME_2] ?? null]);

        // Now nothing of it is at home
        self::assertCount(0, $this->browser->request('GET', '/en/box/' . $boxId)->filter('[data-testid="lend-box"]'));
        $window = $this->window((string) $button->attr('href'));
        self::assertStringContainsString('No puzzle from this box can be lent right now.', $window->text());
        self::assertCount(0, $window->filter('form'));
    }

    public function testTheLoansOfOneBoxComeBackTogether(): void
    {
        $boxId = $this->box([self::HOME_1, self::HOME_2, self::HOME_3, self::LENT]);
        $this->lendTo(self::HOME_1, self::PLAYER, 'Zoe');
        self::assertCount(0, $this->returnForms(self::HOME_1), 'one loan alone has its own Return');

        // The same name typed another way is the same person, Mia is not
        $this->lendTo(self::HOME_2, self::PLAYER, ' zoe', note: 'With the poster');
        $this->lendTo(self::HOME_3, self::PLAYER, 'Mia');
        $form = $this->returnForms(self::HOME_1);
        self::assertSame("2\u{A0}from the box returned by Zoe", $form->text(), 'others have puzzles of the box too');
        self::assertStringContainsString('1 of these loans has a note', (string) $form->attr('data-turbo-confirm'));
        self::assertCount(0, $this->returnForms(self::HOME_3));

        // The list's menus are put together from placeholders
        $lines = RowMenus::opened($this->browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC))->filter('form[action*="/return-box/"]');
        self::assertEqualsCanonicalizing(
            array_map(fn (string $puzzleId): string => '/en/return-box/' . $this->loanOf($puzzleId), [self::HOME_1, self::HOME_2]),
            $lines->extract(['action']),
        );
        self::assertSame(["2\u{A0}from the box returned by Zoe"], array_values(array_unique($lines->each(static fn (Crawler $line): string => trim($line->text())))));

        $this->browser->request('POST', '/en/return-box/' . $this->loanOf(self::HOME_1), ['count' => '2'], server: self::STREAM);
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $this->browser->getResponse()->getContent());
        self::assertSame([self::HOME_3 => 'Mia', self::LENT => PlayerFixture::PLAYER_REGULAR], array_intersect_key($this->holders(), [self::HOME_1 => 1, self::HOME_2 => 1, self::HOME_3 => 1, self::LENT => 1]));
        self::assertSame(2, $this->database->fetchOne("SELECT COUNT(*) FROM lent_puzzle_transfer WHERE puzzle_id IN (?, ?) AND transfer_type = 'return'", [self::HOME_1, self::HOME_2]));
        self::assertStringContainsString('2 puzzles returned by Zoe.', $this->browser->request('GET', '/en/box/' . $boxId)->filter('body')->text());
    }

    public function testTwoPeopleWithPartsOfOneBoxEachBringBackTheirOwn(): void
    {
        $this->box([self::HOME_1, self::HOME_2, self::HOME_3, self::LENT]);
        $this->lendTo(self::HOME_1, self::PLAYER, 'Zoe');
        $this->lendTo(self::HOME_2, self::PLAYER, 'Zoe');
        // Who has the fourth already
        $this->lendTo(self::HOME_3, self::PLAYER, PlayerFixture::PLAYER_REGULAR);

        $regular = PlayerFixture::PLAYER_REGULAR_NAME;

        foreach ([self::HOME_1 => 'Zoe', self::HOME_2 => 'Zoe', self::HOME_3 => $regular, self::LENT => $regular] as $puzzleId => $name) {
            $form = $this->returnForms($puzzleId);
            self::assertSame("2\u{A0}from the box returned by {$name}", $form->text(), 'one line, for the person who has this puzzle');
            self::assertSame('2', $form->filter('[name="count"]')->attr('value'));
        }

        $this->browser->request('POST', '/en/return-box/' . $this->loanOf(self::HOME_1), ['count' => '2'], server: self::STREAM);
        $left = array_intersect_key($this->holders(), [self::HOME_1 => 1, self::HOME_2 => 1, self::HOME_3 => 1, self::LENT => 1]);
        self::assertEqualsCanonicalizing([self::HOME_3, self::LENT], array_keys($left));
    }

    public function testWithOnePersonTheLineSaysNoName(): void
    {
        $boxId = $this->box([self::HOME_1, self::HOME_2, self::HOME_3]);
        $this->lendTo(self::HOME_1, self::PLAYER, 'Zoe');
        $this->lendTo(self::HOME_2, self::PLAYER, 'Zoe');
        self::assertSame('Both from the box returned to me', $this->returnForms(self::HOME_1)->text(), 'the third is at home');

        $this->browser->request('POST', '/en/return-box/' . $this->loanOf(self::HOME_1), ['count' => '2'], server: self::STREAM);
        self::assertStringContainsString('2 puzzles returned.', $this->browser->request('GET', '/en/box/' . $boxId)->filter('body')->text());
    }

    public function testBorrowedFromTwoPeopleTheLineSaysWhoGetsThemBack(): void
    {
        $this->box([self::BORROWED, self::FOREIGN_1, self::FOREIGN_2]);
        $this->lendTo(self::FOREIGN_1, PlayerFixture::PLAYER_REGULAR, self::PLAYER);
        $this->lendTo(self::FOREIGN_2, PlayerFixture::PLAYER_WITH_FAVORITES, self::PLAYER);
        // Without a name a player is their code
        $this->database->update('player', ['name' => null, 'code' => 'zoe01'], ['id' => PlayerFixture::PLAYER_REGULAR]);

        $form = $this->returnForms(self::BORROWED);
        self::assertSame("Return 2\u{A0}from the box to #ZOE01", $form->text());
        self::assertCount(0, $this->returnForms(self::FOREIGN_2));
        $this->browser->submit($form->form());
        self::assertStringContainsString('2 puzzles returned to #ZOE01.', $this->browser->followRedirect()->filter('body')->text());
    }

    public function testAChoiceWithoutAPictureShowsTheOutlinePiece(): void
    {
        $this->box([self::HOME_1, self::HOME_2]);
        $this->database->executeStatement('UPDATE puzzle SET image = NULL WHERE id IN (?, ?)', [self::HOME_1, self::HOME_2]);
        $pieces = fn (): array => $this->window('/en/lend/' . self::HOME_1)->filter('.box-choice-picture')->each(static fn (Crawler $picture): int => $picture->filter('i')->count());
        self::assertSame([1, 2], $pieces());

        $this->database->executeStatement("UPDATE puzzle SET image = 'one.jpg' WHERE id = ?", [self::HOME_1]);
        self::assertSame([0, 1], $pieces());

        // The box's own photo stands for all of them
        $this->database->executeStatement("UPDATE puzzle_box SET image = 'thewholebox.jpg'");
        self::assertSame([0, 0], $pieces());
    }

    public function testABorrowedBoxGoesBackTogether(): void
    {
        $this->box([self::BORROWED, self::FOREIGN_1, self::FOREIGN_2]);

        foreach ([self::FOREIGN_1, self::FOREIGN_2] as $puzzleId) {
            $this->lendTo($puzzleId, PlayerFixture::PLAYER_REGULAR, self::PLAYER);
        }

        $form = $this->returnForms(self::BORROWED);
        self::assertSame("Return all\u{A0}3 from the box", $form->text());
        $this->browser->submit($form->form());
        self::assertResponseRedirects('/en/puzzle/' . self::BORROWED);
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM lent_puzzle WHERE puzzle_id IN (?, ?, ?) AND current_holder_player_id = ?', [self::BORROWED, self::FOREIGN_1, self::FOREIGN_2, self::PLAYER]));
    }

    public function testNothingComesBackWhenOneOfTheLoansChanged(): void
    {
        $this->box([self::HOME_1, self::HOME_2, self::HOME_3]);

        foreach ([self::HOME_1, self::HOME_2, self::HOME_3] as $puzzleId) {
            $this->lendTo($puzzleId, self::PLAYER, 'Zoe');
        }

        $loanId = $this->loanOf(self::HOME_1);
        $return = fn (): Crawler => $this->browser->request('POST', '/en/return-box/' . $loanId, ['count' => '3']);

        // Not theirs at all
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $return();
        self::assertCount(3, array_keys($this->holders(), 'Zoe', true));

        // One was passed on after the page was drawn
        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $this->database->update('lent_puzzle', ['current_holder_name' => 'Mia'], ['puzzle_id' => self::HOME_3]);
        $return();
        self::assertCount(2, array_keys($this->holders(), 'Zoe', true));
        self::assertStringContainsString('Nothing was returned.', $this->browser->followRedirect()->filter('body')->text());

        // Gone altogether, a second tap
        $this->database->executeStatement('DELETE FROM lent_puzzle WHERE id = ?', [$loanId]);
        $return();
        self::assertResponseRedirects('/en/lend-borrow-list/' . self::PLAYER);
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function box(array $puzzleIds): string
    {
        return PuzzleBoxSeeding::box($this->messageBus, $puzzleIds);
    }

    private function window(string $url): Crawler
    {
        $window = $this->browser->request('GET', $url, server: self::WINDOW)->filter('#modal-frame');
        self::assertResponseIsSuccessful();

        return $window;
    }

    /**
     * @return string the message on the page, or the reason in the refused form
     */
    private function borrowFromOwner(string $puzzleId, string $boxId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = ?', [self::OWNER]);
        assert(is_string($code));
        $page = $this->browser->request('POST', '/en/borrow/' . $puzzleId, ['borrow_puzzle_form' => ['ownerCode' => '#' . $code, '_token' => 'csrf-token'], 'box' => $boxId], server: self::ORIGIN);

        return $this->browser->getResponse()->isRedirection()
            ? $this->browser->followRedirect()->filter('[data-flash="success"]')->text()
            : $page->filter('main form')->text();
    }

    /**
     * @param array<string, string> $server
     */
    private function lend(string $puzzleId, string $boxId, string $to, array $server = []): Crawler
    {
        return $this->browser->request('POST', '/en/lend/' . $puzzleId, ['lend_puzzle_form' => ['borrowerCode' => $to, '_token' => 'csrf-token'], 'box' => $boxId], server: $server + self::ORIGIN);
    }

    private function lendTo(string $puzzleId, string $ownerId, string $holder, null|string $note = null): void
    {
        $isPlayer = str_contains($holder, '-');
        $this->database->executeStatement(
            'INSERT INTO lent_puzzle (id, puzzle_id, owner_player_id, current_holder_player_id, current_holder_name, notes, lent_at) SELECT gen_uuid_v7(), ?, ?, ?, ?, ?, lent_at FROM lent_puzzle LIMIT 1',
            [$puzzleId, $ownerId, $isPlayer ? $holder : null, $isPlayer ? null : $holder, $note],
        );
    }

    private function own(string $playerId, string ...$puzzleIds): void
    {
        foreach ($puzzleIds as $puzzleId) {
            $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = ? AND puzzle_id = ?', [$playerId, $puzzleId]);
            $this->database->executeStatement('INSERT INTO collection_item (id, player_id, puzzle_id, added_at) SELECT gen_uuid_v7(), ?, ?, added_at FROM collection_item LIMIT 1', [$playerId, $puzzleId]);
        }
    }

    /**
     * @return array<string, string> puzzle => who has it, a player's id or the name typed in
     */
    private function holders(string $ownerId = self::PLAYER): array
    {
        /** @var array<string, string> $holders */
        $holders = $this->database->fetchAllKeyValue('SELECT puzzle_id, COALESCE(current_holder_player_id::text, current_holder_name) FROM lent_puzzle WHERE owner_player_id = ? ORDER BY puzzle_id', [$ownerId]);

        return $holders;
    }

    private function loanOf(string $puzzleId): string
    {
        $loanId = $this->database->fetchOne('SELECT id FROM lent_puzzle WHERE puzzle_id = ? AND ? IN (owner_player_id, current_holder_player_id)', [$puzzleId, self::PLAYER]);
        assert(is_string($loanId));

        return $loanId;
    }

    private function returnForms(string $puzzleId): Crawler
    {
        return $this->browser->request('GET', '/en/puzzle/' . $puzzleId)->filter('form[action="/en/return-box/' . $this->loanOf($puzzleId) . '"]');
    }

    private function nameOf(string $puzzleId): string
    {
        $name = $this->database->fetchOne('SELECT name FROM puzzle WHERE id = ?', [$puzzleId]);
        assert(is_string($name));

        return $name;
    }
}
