<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\MyData;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleIntelligenceFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StandardCustomField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * "Your copy" (docs/features/collections/home-collection/README.md "Your copy"): the sheet of one puzzle of the
 * owner's collections, opened from the collection page's card in the modal (`?context=collection`) - the copies, the
 * comment and its hint, the answer that changes only that card. My data's side of the same sheet is
 * MyDataEditRowTest, its own fields CollectionItemMyFieldsTest.
 *
 * ITEM_01: PLAYER_WITH_STRIPE's (a member's) 500_01 in their public collection, with a comment.
 * ITEM_04: PLAYER_REGULAR's 1500_01 in their private collection.
 */
final class YourCopyTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ITEM = CollectionItemFixture::ITEM_01;
    private const string SHEET = '/en/my-data/puzzle/' . self::ITEM;
    private const string COLLECTION_PAGE = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;
    private const string IN_COLLECTION = self::SHEET . '?context=collection&return=' . self::COLLECTION_PAGE;
    private const string COMMENT = 'Beautiful landscape puzzle, one of my favorites!';
    private const array SAME_ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];
    private const array MODAL_STREAM = [
        'HTTP_ORIGIN' => 'http://localhost',
        'HTTP_TURBO_FRAME' => 'modal-frame',
        'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
    ];

    public function testAGuestIsSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::IN_COLLECTION);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));

        $browser->request('POST', self::SHEET, ['context' => 'collection', 'copies' => '5'], [], self::SAME_ORIGIN);
        self::assertResponseRedirects();
        self::assertSame(1, $this->stored('copies'));
    }

    public function testSomebodyElsesCopyIsNotThereAndNothingOfItIsWritten(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', self::IN_COLLECTION, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseStatusCodeSame(404);

        $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'context' => 'collection', 'comment' => 'Taken over', 'copies' => '5'], [], self::MODAL_STREAM);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, $this->stored('copies'));
        self::assertSame(self::COMMENT, $this->stored('comment'));
    }

    public function testTheOwnerOpensItAsAPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', self::IN_COLLECTION);

        self::assertResponseIsSuccessful();
        self::assertSame('Your copy', trim($crawler->filter('h1')->text()));
        self::assertStringContainsString('noindex', (string) $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        // Back to the collection page it was opened from, named
        $back = $crawler->filter('[data-testid="my-data-row-back"]');
        self::assertSame(self::COLLECTION_PAGE, $back->attr('href'));
        self::assertStringContainsString('My Ravensburger Collection', $back->text());

        // The copies: outside the form, belonging to it; one copy = "−" can not go lower
        $form = $crawler->filter('form#your-copy-form');
        self::assertSame(self::SHEET, $form->attr('action'));
        self::assertSame('collection', $form->filter('input[name="context"]')->attr('value'));
        self::assertSame(self::COLLECTION_PAGE, $form->filter('input[name="return"]')->attr('value'));
        $copies = $crawler->filter('input[name="copies"]');
        self::assertCount(0, $form->filter('input[name="copies"]'));
        self::assertSame('your-copy-form', $copies->attr('form'));
        self::assertSame('1', $copies->attr('value'));
        self::assertSame(['1', '99'], [$copies->attr('min'), $copies->attr('max')]);
        $steps = $crawler->filter('[data-controller="copies-stepper"] button');
        self::assertSame(['One copy less', 'One copy more'], $steps->each(static fn (Crawler $button): string => (string) $button->attr('aria-label')));
        self::assertNotNull($steps->first()->attr('disabled'));
        self::assertNull($steps->last()->attr('disabled'));
        self::assertSame('your-copy-form', $crawler->filter('[data-testid="my-data-row-save"]')->attr('form'));

        // The comment is public with the collection - and said so plainly
        $hint = $crawler->filter('[data-testid="your-copy-comment-hint"]');
        self::assertStringContainsString('is-public', (string) $hint->attr('class'));
        self::assertStringContainsString('Everybody who can see this collection sees the comment. For your own notes use Private notes.', $hint->text());
        self::assertSame(self::COMMENT, $form->filter('textarea[name="comment"]')->text());
        // A member moves it between collections here
        self::assertCount(1, $form->filter('select[name="collection"]'));
        // Leaving asks about the form alone: the photos beside it save at once
        self::assertCount(1, $crawler->filter('[data-controller~="leave-question"][data-leave-question-form-value="your-copy-form"]:not([data-leave-question-refused-value])'));
        self::assertCount(1, $crawler->filter('[data-controller~="leave-question"] [data-testid="my-data-row-back"]'));
    }

    public function testInTheModalItIsAsHighAsItsContentWithSavePinnedBelow(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', self::IN_COLLECTION, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        self::assertResponseIsSuccessful();
        $sheet = $crawler->filter('turbo-frame#modal-frame > [data-modal-scrollable]:not([data-modal-sheet])');
        self::assertCount(1, $sheet);
        self::assertSame('Your copy', trim($sheet->filter('.modal-title')->text()));
        self::assertCount(1, $sheet->filter('.modal-footer [data-testid="my-data-row-save"][form="your-copy-form"]'));
        self::assertSame('leave-question', $sheet->attr('data-controller'));
        self::assertSame('your-copy-form', $sheet->attr('data-leave-question-form-value'));
        self::assertCount(1, $sheet->filter('template[data-leave-question-target="question"]'));
        self::assertCount(1, $sheet->filter('.modal-body form#your-copy-form[action="' . self::SHEET . '"]'));
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));
    }

    public function testSavedOverTheCollectionPageOnlyThatCardChangesAndTheNoticeIsAToast(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $browser->request('POST', self::SHEET, [
            '_token' => 'csrf-token',
            'context' => 'collection',
            'return' => self::COLLECTION_PAGE,
            'comment' => ' Two boxes - one sealed ',
            'copies' => '2',
            'collection' => CollectionFixture::COLLECTION_PUBLIC,
        ], [], self::MODAL_STREAM);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        self::assertSame('Two boxes - one sealed', $this->stored('comment'));
        self::assertSame(2, $this->stored('copies'));

        $stream = new Crawler((string) $browser->getResponse()->getContent());
        // The modal closes, nothing refreshes the page (its filter, sort and scroll stay)
        self::assertCount(1, $stream->filter('turbo-stream[action="update"][target="modal-frame"]'));
        self::assertCount(0, $stream->filter('turbo-stream[action="refresh"]'));
        self::assertSame(['set_data'], $stream->filter('turbo-stream[target^="library-collection-"]')->each(static fn (Crawler $change): null|string => $change->attr('action')));
        self::assertSame('{"comment":"two boxes - one sealed\n"}', $stream->filter('turbo-stream[action="set_data"]')->attr('values'), 'The search of the page finds it.');

        $comment = new Crawler((string) $stream->filter('turbo-stream[action="replace"][target="collection-item-' . self::ITEM . '-comment"] template')->html());
        self::assertStringContainsString('Two boxes - one sealed', $comment->filter('#collection-item-' . self::ITEM . '-comment')->text());
        $copies = new Crawler((string) $stream->filter('turbo-stream[action="replace"][target="collection-item-' . self::ITEM . '-copies"] template')->html());
        self::assertSame('2 copies', trim($copies->filter('[data-testid="collection-item-copies"]')->text()));

        $toast = $stream->filter('turbo-stream[action="append"][target="toast-container"] template');
        self::assertCount(1, $toast);
        self::assertStringContainsString('Your copy is saved.', (string) $toast->html());
        // Nothing waits in the session for the next page
        self::assertSame([], $this->flashes($browser));

        // Back to one copy and no comment: both parts are emptied in place, the wrappers stay for the next save
        $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'context' => 'collection', 'comment' => '', 'copies' => '1'], [], self::MODAL_STREAM);
        self::assertResponseIsSuccessful();
        $stream = new Crawler((string) $browser->getResponse()->getContent());
        self::assertSame('{"comment":""}', $stream->filter('turbo-stream[action="set_data"]')->attr('values'));
        $copies = new Crawler((string) $stream->filter('turbo-stream[target="collection-item-' . self::ITEM . '-copies"] template')->html());
        self::assertCount(1, $copies->filter('#collection-item-' . self::ITEM . '-copies'));
        self::assertCount(0, $copies->filter('[data-testid="collection-item-copies"]'));
        self::assertNull($this->stored('comment'));
        self::assertSame(1, $this->stored('copies'));

        // Over another page a row may be the same puzzle of another list
        $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'context' => 'collection', 'return' => '/en/collection/' . CollectionFixture::COLLECTION_PRIVATE, 'comment' => 'Elsewhere'], [], self::MODAL_STREAM);
        self::assertSame('Elsewhere', $this->stored('comment'));
        self::assertCount(0, new Crawler((string) $browser->getResponse()->getContent())->filter('turbo-stream[action="set_data"]'));
    }

    public function testWithoutJavaScriptTheSaveGoesBackToTheCollectionPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'context' => 'collection', 'return' => self::COLLECTION_PAGE, 'comment' => self::COMMENT, 'copies' => '4'], [], self::SAME_ORIGIN);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::COLLECTION_PAGE, $browser->getResponse()->headers->get('Location'));
        self::assertSame(4, $this->stored('copies'));
        self::assertSame(['Your copy is saved.'], $this->flashes($browser));
    }

    public function testMyDataKeepsItsAnswerOfClosingAndRefreshing(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'comment' => self::COMMENT, 'copies' => '3'], [], self::MODAL_STREAM);

        self::assertResponseIsSuccessful();
        $stream = new Crawler((string) $browser->getResponse()->getContent());
        self::assertCount(1, $stream->filter('turbo-stream[action="refresh"]'));
        self::assertCount(0, $stream->filter('turbo-stream[target^="collection-item-"]'));
        self::assertSame(3, $this->stored('copies'));
        self::assertSame(['Saved.'], $this->flashes($browser));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCopiesThatAreRefused(): iterable
    {
        yield 'none' => ['0'];
        yield 'a hundred' => ['100'];
        yield 'negative' => ['-2'];
        yield 'a fraction' => ['1.5'];
        yield 'words' => ['abc'];
        yield 'empty' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideCopiesThatAreRefused')]
    public function testCopiesOutsideOneToNinetyNineAre422AndNothingIsSaved(string $copies): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'context' => 'collection', 'comment' => 'Never stored', 'copies' => $copies], [], self::MODAL_STREAM);

        // Never a 200: Turbo drops it; the sheet comes back with everything typed
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Enter a whole number from 1 to 99.', trim($crawler->filter('[data-testid="your-copy-copies-error"]')->text()));
        self::assertSame($copies, $crawler->filter('input[name="copies"]')->attr('value'));
        self::assertStringContainsString('is-invalid', (string) $crawler->filter('input[name="copies"]')->attr('class'));
        self::assertSame('Never stored', $crawler->filter('textarea[name="comment"]')->text());
        self::assertSame(1, $this->stored('copies'));
        self::assertSame(self::COMMENT, $this->stored('comment'));
    }

    public function testAFormWithoutTheNumberLeavesTheCopiesAsTheyAre(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE collection_item SET copies = 6 WHERE id = :id', ['id' => self::ITEM]);

        $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'context' => 'collection', 'comment' => 'Only the comment'], [], self::MODAL_STREAM);

        self::assertResponseIsSuccessful();
        self::assertSame(6, $this->stored('copies'));
        self::assertSame('Only the comment', $this->stored('comment'));
    }

    public function testACommentTooLongIs422AndTheCopiesAreNotSavedEither(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'context' => 'collection', 'comment' => str_repeat('a', 501), 'copies' => '8'], [], self::MODAL_STREAM);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('[data-testid="my-data-row-comment-error"]'));
        self::assertSame('8', $crawler->filter('input[name="copies"]')->attr('value'));
        self::assertSame(1, $this->stored('copies'));
    }

    public function testMovedToAnotherCollectionTheCardLeavesThePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $before = $this->countIn(CollectionFixture::COLLECTION_PUBLIC);

        $browser->request('POST', self::SHEET, [
            '_token' => 'csrf-token',
            'context' => 'collection',
            'return' => self::COLLECTION_PAGE,
            'comment' => self::COMMENT,
            'copies' => '2',
            'collection' => CollectionFixture::COLLECTION_STRIPE_TREFL,
        ], [], self::MODAL_STREAM);

        self::assertResponseIsSuccessful();
        self::assertSame(CollectionFixture::COLLECTION_STRIPE_TREFL, $this->stored('collection_id'));
        self::assertSame(2, $this->stored('copies'));

        $stream = new Crawler((string) $browser->getResponse()->getContent());
        self::assertCount(1, $stream->filter('turbo-stream[action="remove"][target="library-collection-' . PuzzleFixture::PUZZLE_500_01 . '"]'));
        self::assertSame(($before - 1) . ($before - 1 === 1 ? ' puzzle' : ' puzzles'), trim((string) $stream->filter('turbo-stream[target="collection-count"] template')->html()));
        self::assertStringContainsString('Saved. The puzzle is in My Trefl Collection now.', (string) $stream->filter('turbo-stream[target="toast-container"] template')->html());
        self::assertCount(0, $stream->filter('turbo-stream[target^="collection-item-"]'));
    }

    public function testMovedFromAnotherPageNothingOfThatPageIsTouched(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        // "Add details" from the puzzle's page: the page under the modal is not the collection's
        $browser->request('POST', self::SHEET, [
            '_token' => 'csrf-token',
            'context' => 'collection',
            'return' => '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01,
            'comment' => self::COMMENT,
            'copies' => '1',
            'collection' => CollectionFixture::COLLECTION_STRIPE_TREFL,
        ], [], self::MODAL_STREAM);

        self::assertResponseIsSuccessful();
        self::assertSame(CollectionFixture::COLLECTION_STRIPE_TREFL, $this->stored('collection_id'));
        $stream = new Crawler((string) $browser->getResponse()->getContent());
        self::assertCount(1, $stream->filter('turbo-stream[target="modal-frame"]'));
        self::assertCount(0, $stream->filter('turbo-stream[target^="library-collection-"]'));
        self::assertCount(0, $stream->filter('turbo-stream[target="collection-count"]'));
        self::assertCount(0, $stream->filter('turbo-stream[target="collection-list-container"]'));
        self::assertStringContainsString('Saved. The puzzle is in My Trefl Collection now.', (string) $stream->filter('turbo-stream[target="toast-container"] template')->html());
    }

    public function testInACollectionThatIsNotPublicTheHintIsQuieter(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/my-data/puzzle/' . CollectionItemFixture::ITEM_04 . '?context=collection');

        self::assertResponseIsSuccessful();
        $hint = $crawler->filter('[data-testid="your-copy-comment-hint"]');
        self::assertStringNotContainsString('is-public', (string) $hint->attr('class'));
        self::assertStringContainsString('The comment shows with the collection to whoever can see it.', $hint->text());
        // Without a membership's collections the item's collection is a fact, not a choice
        self::assertCount(0, $crawler->filter('select[name="collection"]'));
        // Back to the item's own collection page when no return was given
        self::assertSame('/en/collection/' . CollectionFixture::COLLECTION_PRIVATE, $crawler->filter('[data-testid="my-data-row-back"]')->attr('href'));
    }

    public function testThePlayersPrivateNotesAreNamedAsThePlaceForTheirOwnNotes(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        (new CustomFieldsScenario(self::getContainer()))->readyMade(self::OWNER, StandardCustomField::PrivateNotes);

        $crawler = $browser->request('GET', self::IN_COLLECTION);

        self::assertResponseIsSuccessful();
        $hint = $crawler->filter('[data-testid="your-copy-comment-hint"]');
        self::assertStringContainsString('For your own notes use Private notes.', $hint->text());
        // The field is right below - no link away from the sheet
        self::assertCount(0, $hint->filter('a'));
        self::assertCount(1, $crawler->filter('[data-testid="my-data-row-my-fields"]'));
    }

    public function testThePublicCardShowsTheCopiesFromTwoToEverybody(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE collection_item SET copies = 3 WHERE id = :id', ['id' => self::ITEM]);

        foreach ([null, PlayerFixture::PLAYER_REGULAR, self::OWNER] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $crawler = $browser->request('GET', self::COLLECTION_PAGE);
            self::assertResponseIsSuccessful();

            $badges = $crawler->filter('[data-testid="collection-item-copies"]');
            self::assertCount(1, $badges, (string) $viewer);
            self::assertSame('3 copies', trim($badges->text()));
            self::assertCount(1, $crawler->filter('#library-collection-' . PuzzleFixture::PUZZLE_500_01 . ' [data-testid="collection-item-copies"]'));
            // Every card has the places a save fills, with or without a comment
            self::assertCount($crawler->filter('[id^="library-collection-"]')->count(), $crawler->filter('[id$="-copies"][id^="collection-item-"]'));
        }
    }

    public function testTheSheetCostsNoMoreStatementsThanBefore(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        // The first page a player opens remembers their language (a write of its own) - not the sheet's
        $browser->request('GET', self::IN_COLLECTION);

        $this->startCountingQueries($browser);
        $browser->request('GET', self::IN_COLLECTION);

        self::assertResponseIsSuccessful();
        // 10 before "Your copy" (the puzzle and its brand loaded lazily); now one statement reads what the sheet shows,
        // plus one for the photos of the copy (GetOwnCopyPhotos - COPY_PHOTOS is on in tests)
        $this->assertQueryCountAtMost($browser, 11, 'Your copy of a member without fields');
    }

    public function testASaveDoesNotReadWhatOnlyTheSheetShows(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('GET', self::IN_COLLECTION);

        $this->startCountingQueries($browser);
        $browser->request('POST', self::SHEET, ['_token' => 'csrf-token', 'context' => 'collection', 'comment' => 'Changed', 'copies' => '2'], [], self::MODAL_STREAM);

        self::assertResponseIsSuccessful();
        foreach ($this->executedSql($browser) as $sql) {
            self::assertStringNotContainsString('also_in', $sql);
        }
    }

    public function testTheSheetWithOwnFieldsAndForAPlayerWithoutMembership(): void
    {
        $browser = self::createClient();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $scenario->setItemValues(self::ITEM, self::OWNER, [$shelf => 'top shelf']);
        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('GET', self::IN_COLLECTION);

        $this->startCountingQueries($browser);
        $browser->request('GET', self::IN_COLLECTION);
        self::assertResponseIsSuccessful();
        // One more than without fields: the item's values (GetCollectionItemCustomValues) - 11 before "Your copy"; one
        // for the photos of the copy, one for the owner's earlier texts offered by the one-line text field (Owner tools)
        $this->assertQueryCountAtMost($browser, 13, 'Your copy of a member with a text field and a stored value');

        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $page = '/en/my-data/puzzle/' . CollectionItemFixture::ITEM_04 . '?context=collection';
        $browser->request('GET', $page);

        $this->startCountingQueries($browser);
        $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        // No collections to move to are read for a player without membership - 9 before "Your copy", the photos included
        $this->assertQueryCountAtMost($browser, 10, 'Your copy of a player without membership');
    }

    /**
     * "Where it is" / "Bought from" are one line with the owner's own earlier texts as suggestions (Owner tools) - one
     * statement, only when such a field is in the sheet; a text with a line break keeps the textarea.
     */
    public function testWhereItIsOffersTheOwnersEarlierPlacesForOneStatementMore(): void
    {
        $browser = self::createClient();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $where = $scenario->readyMade(self::OWNER, StandardCustomField::WhereItIs);
        $from = $scenario->readyMade(self::OWNER, StandardCustomField::BoughtFrom);
        $scenario->setItemValues(self::ITEM, self::OWNER, [$where => 'Attic']);
        $other = $scenario->itemId(self::OWNER, PuzzleFixture::PUZZLE_500_02, CollectionFixture::COLLECTION_PUBLIC);
        self::assertIsString($other);
        $scenario->setItemValues($other, self::OWNER, [$where => 'Shelf B', $from => "A fair\nin Brno"]);
        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('GET', self::IN_COLLECTION);

        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', self::IN_COLLECTION);
        self::assertResponseIsSuccessful();
        // The sheet with a field and a stored value (10), the photos of the copy and the suggestions
        $this->assertQueryCountAtMost($browser, 13, 'Your copy with "Where it is"');

        $input = $crawler->filter('input[name="my_fields[' . $where . ']"]');
        self::assertSame('Attic', $input->attr('value'));
        self::assertSame(['Attic', 'Shelf B'], $crawler->filter('datalist#' . $input->attr('list') . ' option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        // No earlier one-line text: an input without a list
        self::assertSame('text', $crawler->filter('input[name="my_fields[' . $from . ']"]')->attr('type'));
        self::assertNull($crawler->filter('input[name="my_fields[' . $from . ']"]')->attr('list'));

        // A stored text of several lines keeps its lines
        $crawler = $browser->request('GET', '/en/my-data/puzzle/' . $other . '?context=collection');
        self::assertCount(1, $crawler->filter('textarea[name="my_fields[' . $from . ']"]'));
        self::assertSame("A fair\nin Brno", $crawler->filter('textarea[name="my_fields[' . $from . ']"]')->text(normalizeWhitespace: false));
    }

    /**
     * A player's own text field is one line with suggestions only once their earlier texts in it are short - at least
     * one, none of several lines (OwnValueSuggestions); a new own field, one used for notes and "Private notes" keep
     * their textarea. Only the owner's own texts are offered, never another player's.
     */
    public function testAnOwnTextFieldIsOneLineOnlyOnceItHoldsShortTexts(): void
    {
        $browser = self::createClient();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $box = $scenario->field(self::OWNER, 'Box', forResults: false, forCollectionItems: true);
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $story = $scenario->field(self::OWNER, 'Story', forResults: false, forCollectionItems: true);
        $notes = $scenario->readyMade(self::OWNER, StandardCustomField::PrivateNotes);
        $where = $scenario->readyMade(self::OWNER, StandardCustomField::WhereItIs);

        $second = $scenario->itemId(self::OWNER, PuzzleFixture::PUZZLE_500_02, CollectionFixture::COLLECTION_PUBLIC);
        $third = $scenario->itemId(self::OWNER, PuzzleFixture::PUZZLE_1000_01, CollectionFixture::COLLECTION_PUBLIC);
        self::assertIsString($second);
        self::assertIsString($third);
        $scenario->setItemValues($second, self::OWNER, [$shelf => 'Shelf B', $story => 'A gift', $notes => 'Short note', $where => 'Attic']);
        $scenario->setItemValues($third, self::OWNER, [$shelf => 'Shelf C', $story => "From grandma\nfor Christmas"]);

        // Another player's texts under the owner's field ids - never offered to the owner
        $neighbour = $scenario->readyMade(PlayerFixture::PLAYER_REGULAR, StandardCustomField::WhereItIs);
        $scenario->setItemValues(CollectionItemFixture::ITEM_04, PlayerFixture::PLAYER_REGULAR, [$neighbour => 'Garage']);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE collection_item SET custom_values = custom_values || jsonb_build_object(CAST(:shelf AS text), CAST(:text AS text), CAST(:box AS text), CAST(:text AS text)) WHERE id = :id',
            ['shelf' => $shelf, 'box' => $box, 'text' => 'Neighbour shelf', 'id' => CollectionItemFixture::ITEM_04],
        );

        TestingLogin::asPlayer($browser, self::OWNER);
        $crawler = $browser->request('GET', self::IN_COLLECTION);
        self::assertResponseIsSuccessful();

        // Own field, no texts yet: the textarea (the neighbour's text under its id changes nothing)
        self::assertCount(1, $crawler->filter('textarea[name="my_fields[' . $box . ']"]'));
        self::assertCount(0, $crawler->filter('input[name="my_fields[' . $box . ']"]'));
        // Own field of short texts: one line with them, the neighbour's not among them
        $input = $crawler->filter('input[name="my_fields[' . $shelf . ']"]');
        self::assertSame('text', $input->attr('type'));
        self::assertSame(['Shelf B', 'Shelf C'], $this->suggestions($crawler, $input));
        // Own field with one text of several lines: the textarea
        self::assertCount(1, $crawler->filter('textarea[name="my_fields[' . $story . ']"]'));
        self::assertCount(0, $crawler->filter('datalist option[value="A gift"]'));
        // "Private notes" stays a textarea whatever it holds
        self::assertCount(1, $crawler->filter('textarea[name="my_fields[' . $notes . ']"]'));
        // The ready-made "Where it is": one line with the owner's places only
        $input = $crawler->filter('input[name="my_fields[' . $where . ']"]');
        self::assertSame(['Attic'], $this->suggestions($crawler, $input));
        self::assertStringNotContainsString('Garage', (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('Neighbour shelf', (string) $browser->getResponse()->getContent());
    }

    public function testTheCollectionPageRunsNoStatementForTheSheet(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('GET', self::COLLECTION_PAGE);

        $this->startCountingQueries($browser);
        $browser->request('GET', self::COLLECTION_PAGE);
        self::assertResponseIsSuccessful();
        // The page's statements as before S1: the copies are a column of the row GetCollectionItems reads anyway;
        // + 1 since the Insights launch (2026-12-10): the member's personal estimates, one statement for the whole list;
        // + 1 since 2026-12-17: "Add to event…" - the events' lists near the owner (a second only when there are any);
        // + 1 since 2026-12-23: the viewer's own best solo times on the rows, one statement for the whole list;
        // + 1 since 2026-12-30: the ids of the owner's list alone, they tell whether it is a big one (Services\CollectionWindow);
        // + 1 since 2027-01-01: the logos of the brand filter, one statement for all brands (GetBrandLogos: kept for an hour, in tests read by every request)
        $this->assertQueryCountAtMost($browser, 16, 'The owner\'s collection page');

        $statusesQueries = 0;

        foreach ($this->executedSql($browser) as $sql) {
            self::assertStringNotContainsString('also_in', $sql);

            // The one statement of GetUserPuzzleStatuses: what goes with an item is needed when the page is drawn, for the question before removing
            if (str_contains($sql, "'solved' as status") && str_contains($sql, "'wishlist' as status")) {
                $statusesQueries++;

                continue;
            }

            self::assertStringNotContainsString('copy_photo', $sql);
        }

        self::assertSame(1, $statusesQueries);
    }

    public function testAddingToACollectionOffersAddDetailsInTheToast(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // The form tells what the comment is for
        $crawler = $browser->request('GET', '/en/collections/' . PuzzleIntelligenceFixture::INTEL_PUZZLE_A . '/add', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Everybody who can see the collection sees the comment.', $crawler->filter('[data-testid="add-to-collection-comment-hint"]')->text());

        $browser->request('POST', '/en/collections/' . PuzzleIntelligenceFixture::INTEL_PUZZLE_A . '/add', [
            'context' => 'detail',
            'collection_puzzle_action_form' => ['collection' => Collection::SYSTEM_ID, 'collectionVisibility' => 'private'],
        ], server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']);

        self::assertResponseIsSuccessful();
        $itemId = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT id FROM collection_item WHERE player_id = :playerId AND puzzle_id = :puzzleId AND collection_id IS NULL',
            ['playerId' => PlayerFixture::PLAYER_REGULAR, 'puzzleId' => PuzzleIntelligenceFixture::INTEL_PUZZLE_A],
        );
        self::assertIsString($itemId);

        $stream = new Crawler((string) $browser->getResponse()->getContent());
        $toast = new Crawler((string) $stream->filter('turbo-stream[target="toast-container"] template')->html());
        $link = $toast->filter('a');
        self::assertSame('Add details', trim($link->text()));
        self::assertSame('modal-frame', $link->attr('data-turbo-frame'));
        self::assertSame('/en/my-data/puzzle/' . $itemId . '?context=collection&return=/en/puzzle/' . PuzzleIntelligenceFixture::INTEL_PUZZLE_A, $link->attr('href'));
    }

    private function stored(string $column): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT ' . $column . ' FROM collection_item WHERE id = :id', ['id' => self::ITEM]);
    }

    private function countIn(string $collectionId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM collection_item WHERE collection_id = :id', ['id' => $collectionId]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @return list<string>
     */
    private function flashes(KernelBrowser $browser): array
    {
        $session = $browser->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);

        $all = [];

        foreach ($session->getFlashBag()->all() as $messages) {
            self::assertIsArray($messages);

            foreach ($messages as $message) {
                if (is_string($message)) {
                    $all[] = $message;
                }
            }
        }

        return $all;
    }

    /**
     * @return list<string>
     */
    private function suggestions(Crawler $crawler, Crawler $input): array
    {
        $list = $input->attr('list');
        self::assertIsString($list);

        return $crawler->filter('datalist#' . $list . ' option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
    }
}
