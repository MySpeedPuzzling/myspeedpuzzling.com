<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetPuzzleApprovals;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Results\PendingPuzzleApproval;
use SpeedPuzzling\Web\Results\PuzzleDuplicateCandidate;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Linking puzzles of one box (docs/features/multi-box/README.md): the "Same box" tab, the duplicate question, the
 * moderators' cards and the box editor.
 */
final class PuzzleBoxPagesTest extends WebTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string MODERATOR = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const array ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];
    private const array FRAME = [...self::ORIGIN, 'HTTP_TURBO_FRAME' => 'same-box', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];

    private KernelBrowser $browser;
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus->dispatch(new GrantModeratorRole(self::MODERATOR));
        $this->database->executeStatement("UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true");
        $this->database->executeStatement("UPDATE puzzle SET ean = '4005556174904', search_codes = E'\\ne:4005556174904\\n' WHERE id IN (:a, :b)", ['a' => self::A, 'b' => self::B]);
    }

    public function testANewPuzzleJoinsItsBoxWithTheApproval(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], 'Happy Days');
        $this->database->executeStatement("UPDATE puzzle SET approved = false, name = 'Happy Days 3 of 4' WHERE id = :id", ['id' => self::C]);
        $this->messageBus->dispatch(new SuggestPuzzleBox(PlayerFixture::PLAYER_REGULAR, [self::C, self::A, self::B]));
        $inBox = fn (): mixed => $this->database->fetchOne('SELECT label FROM puzzle_box_item WHERE puzzle_box_id = :box AND puzzle_id = :puzzle', ['box' => $boxId, 'puzzle' => self::C]);

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $page = $this->browser->request('GET', '/admin/puzzle-approvals/' . self::C);
        self::assertResponseIsSuccessful();
        self::assertNotNull($page->filter('#add_to_box')->attr('checked'));
        self::assertStringContainsString('Happy Days', $page->filter('label[for="add_to_box"]')->text());
        self::assertFalse($inBox());

        $this->browser->submit($page->selectButton('Approve puzzle')->form());
        self::assertResponseRedirects('/admin/puzzle-approvals');
        self::assertSame('3 of 4', $inBox());
        self::assertSame('one_box', $this->database->fetchOne('SELECT status FROM puzzle_box_suggestion'));
    }

    public function testAPlayerSuggestsABox(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $modal = $this->browser->request('GET', '/en/puzzle/' . self::A . '/suggest-change', ['tab' => 'same-box'], server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        $frame = (string) $modal->filter('turbo-frame#same-box')->attr('src');

        $tab = $this->browser->request('GET', $frame, server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertSame([self::B], $this->ticks($tab, false), 'the one with the same barcode');
        self::assertCount(1, $tab->filter('form[action="' . $frame . '"][data-turbo-frame="same-box"]'));

        $this->browser->request('POST', $frame, ['_token' => 'csrf-token'], server: self::FRAME);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'at least one other puzzle');

        // Found by the search, one with the same barcode
        $found = $this->browser->request('GET', '/en/same-box-search', ['q' => '4005556174904']);
        self::assertEqualsCanonicalizing([self::A, self::B], $this->ticks($found, false));

        $this->browser->request('POST', $frame, ['_token' => 'csrf-token', 'puzzles' => [self::B, self::C]], server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('target="modal-frame"', (string) $this->browser->getResponse()->getContent());
        [$card] = $this->cards()->pending();
        self::assertEqualsCanonicalizing([self::A, self::B, self::C], $card->puzzleIds);

        // A full page is never answered 200 (Turbo)
        $this->browser->request('POST', $frame, ['_token' => 'csrf-token', 'puzzles' => [self::B]], server: self::ORIGIN);
        self::assertResponseRedirects('/en/puzzle/' . self::A);
    }

    public function testTwoPuzzlesWithOneBarcodeAreComparedBeforeTheyAreReported(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->database->executeStatement("DELETE FROM puzzle_merge_request");
        $this->database->executeStatement("DELETE FROM puzzle_change_request");
        $url = '/en/puzzle/' . self::A . '/report-duplicate';
        $token = $this->browser->request('GET', '/en/puzzle/' . self::A . '/suggest-change')->filter('form[action="' . $url . '"] input[name$="[_token]"]')->attr('value');
        $report = ['report_duplicate_puzzle_form' => ['selectedPuzzleId' => self::B, '_token' => $token]];

        $asked = $this->browser->request('POST', $url, $report, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseStatusCodeSame(422);
        $compared = $asked->filter('[data-role="same-picture"] .two-puzzles-one');
        self::assertSame(['This puzzle', 'The one you picked'], $compared->filter('.two-puzzles-which')->each(static fn (Crawler $which): string => $which->text()));
        self::assertSame(
            $this->database->fetchFirstColumn('SELECT name FROM puzzle WHERE id IN (:a, :b) ORDER BY id = :a DESC', ['a' => self::A, 'b' => self::B]),
            $compared->filter('.two-puzzles-name')->each(static fn (Crawler $name): string => $name->text()),
        );

        $other = $this->browser->request('POST', $url, [...$report, 'same_picture' => 'no'], server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $other->filter('#same-box-pane.active'));
        $tab = $this->browser->request('GET', (string) $other->filter('turbo-frame#same-box')->attr('src'), server: self::FRAME);
        self::assertSame([self::B], $this->ticks($tab, true));
        self::assertSame(0, $this->database->fetchOne('SELECT count(*) FROM puzzle_merge_request'));

        $this->browser->request('POST', $url, [...$report, 'same_picture' => 'yes']);
        self::assertResponseRedirects();
        self::assertSame(1, $this->database->fetchOne('SELECT count(*) FROM puzzle_merge_request'));
    }

    public function testAModeratorAnswersTheCardsOneByOne(): void
    {
        $first = $this->suggest(self::A, self::B);
        $second = $this->suggest(self::C, PuzzleFixture::PUZZLE_500_04);
        TestingLogin::asPlayer($this->browser, self::MODERATOR);

        $list = $this->browser->request('GET', '/admin/puzzle-boxes');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $list->filter('a[href="/admin/puzzle-boxes/' . $first . '"]'));

        $page = $this->browser->request('GET', '/admin/puzzle-boxes/' . $first);
        self::assertStringContainsString('Same barcode 4005556174904', $page->filter('[data-role="reasons"]')->text());
        self::assertEqualsCanonicalizing([self::A, self::B], $this->ticks($page, true));

        // Refused, and what was typed stays
        $form = $page->selectButton('One box, different puzzles')->form();
        $values = $form->getPhpValues();
        $refused = $this->browser->request('POST', $form->getUri(), [...$values, 'names' => ['name' => 'Kept name', 'nameLanguage' => '', 'alternativeNames' => [['name' => 'Behalten', 'language' => 'de']]], 'puzzles' => [self::A], 'answer' => 'one_box']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Kept name', $refused->filter('#names_name')->attr('value'));
        self::assertSame('Behalten', $refused->filter('input[name="names[alternativeNames][0][name]"]')->attr('value'));
        self::assertSame([self::A], $this->ticks($refused, true));

        $this->browser->request('POST', $form->getUri(), [...$values, 'names' => ['name' => 'Happy Days'], 'label' => [self::A => '2', self::B => '1'], 'puzzles_count' => '', 'answer' => 'one_box']);
        self::assertResponseRedirects('/admin/puzzle-boxes/' . $second);
        [$box] = self::getContainer()->get(GetPuzzleBoxes::class)->ofPuzzle(self::A);
        self::assertSame([self::B, self::A], array_map(static fn ($puzzle): string => $puzzle->puzzleId, $box->puzzles), 'in the order of their numbers');

        self::assertSame(2, $this->database->fetchOne('SELECT puzzles_count FROM puzzle_box WHERE id = :id', ['id' => $box->boxId]), 'an emptied count is counted');

        // Answered by another moderator meanwhile
        $this->browser->request('POST', $form->getUri(), [...$values, 'answer' => 'separate']);
        self::assertResponseRedirects('/admin/puzzle-boxes');

        $this->browser->request('GET', '/admin/puzzle-boxes/' . $second);
        $this->browser->submitForm('Separate boxes, same barcode');
        self::assertResponseRedirects('/admin/puzzle-boxes');
        self::assertSame(PuzzleBoxSuggestionStatus::SeparateBoxes, $this->cards()->byId($second)?->status);

        // The box's editor, and the decision in the history of its puzzles
        $edit = $this->browser->request('GET', '/admin/puzzle-boxes/box/' . $box->boxId);
        self::assertSame([self::B, self::A], $this->ticks($edit->filter('form')->first(), true));
        $this->browser->submitForm('Save the box', ['names[name]' => 'Happier Days']);
        self::assertResponseRedirects();
        $history = $this->browser->request('GET', '/admin/puzzles/' . self::B . '/history');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('One box with several puzzles', $history->text());
        self::assertStringContainsString('Box changed', $history->text());

        $this->browser->request('GET', '/admin/puzzle-boxes/box/' . $box->boxId);
        $this->browser->submitForm('Undo the box');
        self::assertResponseRedirects('/admin/puzzle-boxes');
        self::assertSame([], self::getContainer()->get(GetPuzzleBoxes::class)->ofPuzzle(self::A));
    }

    public function testASecretPuzzleIsNamedNowhere(): void
    {
        $secret = 'Kept secret by the event';
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::B, self::C]);
        $this->database->executeStatement('DELETE FROM puzzle_change_request');
        $this->database->executeStatement('DELETE FROM puzzle_merge_request');
        $this->database->executeStatement('UPDATE puzzle SET name = :name, approved = false, hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['name' => $secret, 'id' => self::B]);
        TestingLogin::asPlayer($this->browser, self::MODERATOR);

        $this->browser->request('GET', '/en/puzzle/' . self::A . '/same-box', ['puzzles' => [self::B, self::C]], server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($secret, (string) $this->browser->getResponse()->getContent());

        $url = '/en/puzzle/' . self::A . '/report-duplicate';
        $token = $this->browser->request('GET', '/en/puzzle/' . self::A . '/suggest-change')->filter('form[action="' . $url . '"] input[name$="[_token]"]')->attr('value');
        $this->browser->request('POST', $url, ['report_duplicate_puzzle_form' => ['selectedPuzzleId' => self::B, '_token' => $token]]);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString($secret, (string) $this->browser->getResponse()->getContent());

        $this->browser->request('GET', '/admin/puzzle-boxes/box/' . $boxId);
        self::assertResponseRedirects('/admin/puzzle-boxes');
        $this->browser->request('GET', '/admin/puzzles/' . self::C . '/history');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($secret, (string) $this->browser->getResponse()->getContent());
    }

    public function testMoreThanTwoPicturesOfOnePuzzleAreConfirmed(): void
    {
        $this->database->executeStatement('DELETE FROM puzzle_merge_request');
        $card = $this->suggest(self::A, self::B, self::C);
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $this->browser->request('GET', '/admin/puzzle-boxes/' . $card);
        $this->browser->submitForm('The same puzzle twice');
        self::assertResponseStatusCodeSame(422);
        $this->browser->submitForm('The same puzzle twice');
        self::assertResponseRedirects();
        self::assertSame(1, $this->database->fetchOne('SELECT count(*) FROM puzzle_merge_request'));
    }

    public function testAMergeRequestBecomesABox(): void
    {
        $this->database->executeStatement('DELETE FROM puzzle_change_request');
        // The fixtures report the same two puzzles - a second report of them would not be filed
        $this->database->executeStatement("DELETE FROM puzzle_merge_request WHERE status = 'pending'");
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $id = '018d0002-0000-7000-8000-0000000000b0';
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($id, self::A, PlayerFixture::PLAYER_REGULAR, [self::B]));

        $review = $this->browser->request('GET', '/admin/puzzle-merge-requests/' . $id);
        $this->browser->submit($review->filter('#link-one-box')->form());
        self::assertResponseRedirects();
        $page = $this->browser->followRedirect();
        $form = $page->selectButton('One box, different puzzles')->form(['names[name]' => 'Happy Days']);
        $this->browser->submit($form);

        self::assertResponseRedirects('/admin/puzzle-merge-requests');
        self::assertSame('rejected', $this->database->fetchOne('SELECT status FROM puzzle_merge_request WHERE id = :id', ['id' => $id]));

        // Reported again: the review warns
        $again = '018d0002-0000-7000-8000-0000000000b1';
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($again, self::A, PlayerFixture::PLAYER_REGULAR, [self::B]));
        $this->browser->request('GET', '/admin/puzzle-merge-requests/' . $again);
        self::assertSelectorTextContains('[data-role="shared-box"]', 'Happy Days');
    }

    public function testPuzzlesToldApartAreNoDuplicatesAnyMore(): void
    {
        $this->database->executeStatement('UPDATE puzzle SET approved = false WHERE id = :a', ['a' => self::A]);
        $approvals = self::getContainer()->get(GetPuzzleApprovals::class);
        $candidate = static fn (): PuzzleDuplicateCandidate => array_find($approvals->possibleDuplicates(self::A), static fn (PuzzleDuplicateCandidate $candidate): bool => $candidate->puzzleId === self::B) ?? self::fail('Not found as similar');
        $sameEan = static fn (): null|bool => array_find($approvals->pending(), static fn (PendingPuzzleApproval $puzzle): bool => $puzzle->puzzleId === self::A)?->hasSameEanPuzzle;
        $this->database->executeStatement("UPDATE puzzle SET name = 'Advent' WHERE id IN (:a, :b)", ['a' => self::A, 'b' => self::B]);
        self::assertSame('likely', $candidate()->likelihood());
        self::assertTrue($sameEan());

        // The names say so before anybody answered
        $this->database->executeStatement("UPDATE puzzle SET name = CASE id WHEN :a THEN 'Advent Day 7' ELSE 'Advent Day 8' END WHERE id IN (:a, :b)", ['a' => self::A, 'b' => self::B]);
        self::assertSame('possible', $candidate()->likelihood());
        self::assertTrue($candidate()->numberedApart && $candidate()->mayBeOneBox());

        $this->database->executeStatement("UPDATE puzzle SET name = 'Advent' WHERE id IN (:a, :b)", ['a' => self::A, 'b' => self::B]);
        self::assertSame('likely', $candidate()->likelihood());
        PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        self::assertSame('unlikely', $candidate()->likelihood());
        self::assertFalse($sameEan());
    }

    public function testAModeratorGoesStraightToTheCardAndPlayersNeverGetThere(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $card = $this->suggest(self::A, self::C);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/admin/puzzle-boxes', '/admin/puzzle-boxes/' . $card, '/admin/puzzle-boxes/box/' . $boxId] as $page) {
            $this->browser->request('GET', $page);
            self::assertResponseStatusCodeSame(403);
        }

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $tab = $this->browser->request('GET', '/en/puzzle/' . self::A . '/same-box', server: self::FRAME);
        self::assertCount(1, $tab->filter('form[data-turbo-frame="_top"]'));
        self::assertSame([], $this->ticks($tab, false), 'what is in the box already is not offered');
        $this->browser->request('POST', '/en/puzzle/' . self::A . '/same-box', ['_token' => 'csrf-token', 'puzzles' => [self::C]], server: self::ORIGIN);
        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/puzzle-boxes/' . $card, (string) $this->browser->getResponse()->headers->get('Location'));
        $page = $this->browser->followRedirect();
        self::assertSame($boxId, $page->filter('input[name="box"]')->attr('value'));
        self::assertCount(1, $page->filter('[data-role="joins-box"]'));
    }

    /**
     * Somebody (or the nightly job) said it already: the tab says so, and only what is missing can be ticked
     */
    public function testWhatWaitsForAModeratorIsSaidAndNotAskedAgain(): void
    {
        $url = '/en/puzzle/' . self::A . '/same-box';
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertCount(0, $this->browser->request('GET', $url, server: self::FRAME)->filter('[data-testid="same-box-waiting"], .label-pill'), 'nothing waits');

        $card = $this->suggest(self::A, self::C);
        $tab = $this->browser->request('GET', $url, ['puzzles' => [self::C]], server: self::FRAME);
        self::assertStringContainsString('Already suggested. A moderator will check it.', $tab->filter('[data-testid="same-box-waiting"]')->text());
        self::assertStringNotContainsString('These have the same barcode', $tab->text());
        self::assertSame([self::C, self::B], $tab->filter('[data-puzzle-id]')->extract(['data-puzzle-id']), 'what waits stands first');
        self::assertSame('Suggested', $tab->filter('[data-puzzle-id="' . self::C . '"] .label-pill')->text());
        self::assertSame([self::B], $tab->filter('input[name="puzzles[]"]')->extract(['value']), 'C has nothing to tick, also when the link brings it');
        self::assertSame([], $this->ticks($tab, true));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $tab->text(), 'never who said it');

        // What waits does not count as picked, and what is new joins the same card
        $refused = $this->browser->request('POST', $url, ['_token' => 'csrf-token'], server: self::FRAME);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('at least one other puzzle', $refused->filter('[role="alert"]')->text());
        self::assertCount(1, $refused->filter('[data-testid="same-box-waiting"]'));
        $this->browser->request('POST', $url, ['_token' => 'csrf-token', 'puzzles' => [self::B]], server: self::ORIGIN);
        self::assertResponseRedirects('/en/puzzle/' . self::A);
        [$joined] = $this->cards()->pending();
        self::assertSame($card, $joined->id);
        self::assertEqualsCanonicalizing([self::A, self::B, self::C], $joined->puzzleIds);

        // Said from every puzzle of the card, also one another was merged into meanwhile
        $this->database->executeStatement('UPDATE puzzle_box_suggestion SET puzzle_ids = CAST(:ids AS jsonb)', ['ids' => json_encode([$merged = Uuid::uuid7()->toString(), self::B], JSON_THROW_ON_ERROR)]);
        $this->database->executeStatement('INSERT INTO puzzle_redirect (id, old_puzzle_id, survivor_puzzle_id, created_at) VALUES (:id, :old, :survivor, ' . TestClock::SQL_NOW . ')', ['id' => Uuid::uuid7()->toString(), 'old' => $merged, 'survivor' => self::A]);
        self::assertSame([self::B], $this->browser->request('GET', $url, server: self::FRAME)->filter('[data-puzzle-id]:has(.label-pill)')->extract(['data-puzzle-id']));

        // Answered, everything is as it was
        $this->database->executeStatement('UPDATE puzzle_box_suggestion SET status = :answer', ['answer' => PuzzleBoxSuggestionStatus::SeparateBoxes->value]);
        self::assertCount(0, $this->browser->request('GET', $url, server: self::FRAME)->filter('[data-testid="same-box-waiting"], .label-pill'));
    }

    /**
     * "It's the same in my box": a voice for the card as it stands, counted once per person
     */
    public function testAPlayerAgreesWithWhatWaits(): void
    {
        $url = '/en/puzzle/' . self::A . '/same-box';
        $this->suggest(self::A, self::C);
        $this->database->executeStatement('UPDATE puzzle_box_suggestion_voice SET source = :nightly, player_id = NULL', ['nightly' => PuzzleBoxSuggestionSource::PuzzleNames->value]);
        $open = fn (): Crawler => $this->browser->request('GET', $url, server: self::FRAME);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);

        $tab = $open();
        self::assertSame('Already suggested. A moderator will check it.', $tab->filter('[data-testid="same-box-waiting"] .notice-title')->text());
        $button = $tab->filter('button[data-same-box-target="submit"]');
        self::assertSame(["It's the same in my box", 'Send'], [$button->text(), $button->attr('data-picked')]);
        $form = $button->form();
        self::assertSame([self::C], $form->getPhpValues()['shown'] ?? null);

        foreach ([1, 2] as $time) {
            $this->browser->submit($form);
            self::assertResponseRedirects('/en/puzzle/' . self::A);
            [$card] = $this->cards()->pending();
            self::assertSame(1, $card->players, 'time ' . $time);
            self::assertEqualsCanonicalizing([self::A, self::C], $card->puzzleIds, 'B was not ticked');
        }

        // Said: no button until something missing is ticked
        $tab = $open();
        self::assertSame('Already suggested, also by you. A moderator will check it.', $tab->filter('[data-testid="same-box-waiting"] .notice-title')->text());
        $button = $tab->filter('button[data-same-box-target="submit"]');
        self::assertNotNull($button->attr('hidden'));
        self::assertSame(['Send', ''], [$button->attr('data-picked'), $button->attr('data-nothing-picked')]);

        // Nobody else said it, and whoever made the card reads it at once
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::assertStringNotContainsString('also by you', $open()->text());
        $this->database->executeStatement('DELETE FROM puzzle_box_suggestion');
        $this->suggest(self::A, self::B);
        self::assertStringContainsString('also by you', $open()->text());
    }

    public function testAModeratorComesToTheWaitingCardWithNothingToAdd(): void
    {
        $url = '/en/puzzle/' . self::A . '/same-box';
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $this->browser->request('POST', $url, ['_token' => 'csrf-token'], server: self::ORIGIN);
        self::assertResponseStatusCodeSame(422);

        $card = $this->suggest(self::A, self::B);
        $tab = $this->browser->request('GET', $url, server: self::FRAME);
        self::assertSame([], $this->ticks($tab, false));
        self::assertStringContainsString('Tap it and continue.', $tab->filter('[data-testid="same-box-waiting"]')->text());
        self::assertSame('Continue to the box', $tab->filter('button[data-same-box-target="submit"]:not([hidden]):not([data-picked])')->text());
        $this->browser->request('POST', $url, ['_token' => 'csrf-token'], server: self::ORIGIN);
        self::assertStringContainsString('/admin/puzzle-boxes/' . $card, (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->database->fetchOne('SELECT count(*) FROM puzzle_box_suggestion_voice'), 'looking at the card says nothing about it');
    }

    /**
     * A card with a secret puzzle waits unseen for the reveal; one whose picture is only hidden is left out of the rest
     */
    public function testAWaitingCardNamesNoPuzzleThatIsHidden(): void
    {
        $this->suggest(self::A, self::B, self::C);
        $this->database->executeStatement("UPDATE puzzle SET name = 'Hidden from everybody' WHERE id = :id", ['id' => self::C]);
        $url = '/en/puzzle/' . self::A . '/same-box';
        $hide = function (string $column, bool $approved): void {
            $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = :approved WHERE id = :id', ['approved' => $approved ? 'true' : 'false', 'id' => self::C]);
            $this->database->executeStatement("UPDATE puzzle SET {$column} = " . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => self::C]);
        };

        foreach ([PlayerFixture::PLAYER_PRIVATE, self::MODERATOR] as $reader) {
            TestingLogin::asPlayer($this->browser, $reader);

            foreach (['hide_until', 'hide_image_until'] as $column) {
                foreach ([true, false] as $approved) {
                    $hide($column, $approved);
                    $tab = $this->browser->request('GET', $url, server: self::FRAME);
                    self::assertResponseIsSuccessful();
                    $html = (string) $this->browser->getResponse()->getContent();
                    self::assertStringNotContainsString('Hidden from everybody', $html);
                    self::assertStringNotContainsString(self::C, $html);
                    self::assertSame([self::B], $tab->filter('[data-puzzle-id]')->extract(['data-puzzle-id']));
                    self::assertCount($approved ? 1 : 0, $tab->filter('[data-testid="same-box-waiting"]'), $column);
                    self::assertSame($approved ? [self::B] : [], $tab->filter('input[name="shown[]"]')->extract(['value']));

                    // Unmentioned also in what the button says and does
                    if ($approved === false) {
                        self::assertStringNotContainsString('same in my box', $html);
                        $this->browser->request('POST', $url, ['_token' => 'csrf-token'], server: self::FRAME);
                        self::assertResponseStatusCodeSame(422);
                        self::assertStringNotContainsString('uggested', (string) $this->browser->getResponse()->getContent());
                        self::assertSame(1, $this->database->fetchOne('SELECT count(*) FROM puzzle_box_suggestion_voice'));
                    }
                }
            }
        }

        // The hidden one's own page does not say what it comes with
        $hide('hide_image_until', true);
        $tab = $this->browser->request('GET', '/en/puzzle/' . self::C . '/same-box', server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $tab->filter('[data-testid="same-box-waiting"], [data-puzzle-id]'));

        // Nothing left to name: nothing is said either
        $this->database->executeStatement('UPDATE puzzle_box_suggestion SET puzzle_ids = CAST(:ids AS jsonb)', ['ids' => json_encode([self::A, self::C], JSON_THROW_ON_ERROR)]);
        self::assertCount(0, $this->browser->request('GET', $url, server: self::FRAME)->filter('[data-testid="same-box-waiting"]'));
    }

    public function testAModeratorEditsABoxFromItsPage(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], 'Snow Days');
        $url = '/en/box/' . $boxId;
        $button = fn (): Crawler => $this->browser->request('GET', $url)->filter('[data-testid="edit-box"]');
        self::assertCount(0, $button());
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $button());

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $link = $button();
        self::assertSame('Edit box', $link->text());
        $editor = $this->browser->click($link->link());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $editor->filter('a[href="' . $url . '"]'), 'the way back');

        // Undone, the box has no page to go back to
        $this->browser->submitForm('Undo the box');
        self::assertResponseRedirects('/admin/puzzle-boxes');
    }

    public function testAModeratorGivesABoxItsNamesInOtherLanguages(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], 'Snow Days');
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $url = '/admin/puzzle-boxes/box/' . $boxId;
        $form = $this->browser->request('GET', $url)->selectButton('Save the box')->form();
        $save = fn (array $others): Crawler => $this->browser->request('POST', $url, [
            ...$form->getPhpValues(),
            'names' => ['name' => 'Snow Days', 'nameLanguage' => '', 'alternativeNames' => $others],
            'answer' => 'save',
        ]);

        // The editor's own rules, said beside the row
        $refused = $save([['name' => str_repeat('x', 256), 'language' => 'de']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('check its names', $refused->filter('.alert-danger')->text());
        self::assertSame(str_repeat('x', 256), $refused->filter('input[name="names[alternativeNames][0][name]"]')->attr('value'));
        self::assertNull($this->database->fetchOne('SELECT alternative_names FROM puzzle_box'));

        // A row without a name is no name, one that is the main name again neither
        $save([['name' => 'Schneetage <b>', 'language' => 'de'], ['name' => ' ', 'language' => 'fr'], ['name' => 'snow days', 'language' => ''], ['name' => 'Sneeuwdagen', 'language' => '']]);
        self::assertResponseStatusCodeSame(303);
        $editor = $this->browser->request('GET', $url);
        self::assertSame(['Schneetage <b>', 'Sneeuwdagen'], $editor->filter('[data-names-editor-target="rows"] [data-role="name"]')->extract(['value']));

        // The box's page says them like a puzzle's: the reader's language under the name, all of them below
        $page = $this->browser->request('GET', '/de/schachtel/' . $boxId);
        self::assertSame('Schneetage <b>', $page->filter('h1 .puzzle-name-local')->text());
        self::assertStringContainsString('Snow Days / Schneetage <b>', $page->filter('title')->text());
        self::assertCount(2, $page->filter('[data-testid="box-other-names"] .puzzle-other-name'));
        $page = $this->browser->request('GET', '/en/box/' . $boxId);
        self::assertStringNotContainsString('Schneetage', $page->filter('title')->text());
        self::assertStringContainsString('Schneetage <b> · German', $page->filter('[data-testid="box-other-names"]')->text());

        // Taken away again
        $save([]);
        self::assertNull($this->database->fetchOne('SELECT alternative_names FROM puzzle_box'));
        self::assertCount(0, $this->browser->request('GET', '/de/schachtel/' . $boxId)->filter('.puzzle-name-local, [data-testid="box-other-names"]'));
    }

    /**
     * @return list<string>
     */
    private function ticks(Crawler $page, bool $checked): array
    {
        return $page->filter('input[name="puzzles[]"]' . ($checked ? '[checked]' : ':not([checked])'))->each(static fn (Crawler $input): string => (string) $input->attr('value'));
    }

    private function suggest(string ...$puzzleIds): string
    {
        $id = $this->messageBus->dispatch(new SuggestPuzzleBox(PlayerFixture::PLAYER_REGULAR, array_values($puzzleIds)))->last(HandledStamp::class)?->getResult();
        self::assertIsString($id);

        return $id;
    }

    private function cards(): GetPuzzleBoxSuggestions
    {
        return self::getContainer()->get(GetPuzzleBoxSuggestions::class);
    }
}
