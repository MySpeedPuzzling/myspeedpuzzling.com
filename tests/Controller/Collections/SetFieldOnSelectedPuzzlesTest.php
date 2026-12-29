<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use SpeedPuzzling\Web\Exceptions\CustomFieldNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidCustomValues;
use SpeedPuzzling\Web\Message\SetCollectionItemsCustomValue;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CustomFieldType;
use SpeedPuzzling\Web\Value\SetFieldOnSelectedOutcome;
use SpeedPuzzling\Web\Value\StandardCustomField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * "Set a field…" on the puzzles selected on the owner's collection page (docs/features/collections/home-collection/
 * README.md "Owner tools", bulk-actions.md). COLLECTION_PUBLIC is PLAYER_WITH_STRIPE's (a member's); it holds
 * 500_01, 500_02, 1000_01, 1000_03, 1000_05, 300, 500_04 and 500_05.
 */
final class SetFieldOnSelectedPuzzlesTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string URL = '/en/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/selected/set-field';
    private const array FRAME = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];
    private const array PICKED = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01];

    public function testTheBarOffersItToAMemberOnTheirOwnPage(): void
    {
        $browser = $this->owner();
        $crawler = $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form.collection-selection-bar .dropdown-menu button[formaction="' . self::URL . '"]'));
    }

    public function testWithoutFieldsTheModalExplainsAndLinksToMakingOne(): void
    {
        $crawler = $this->owner()->request('POST', self::URL, $this->selected(self::PICKED), server: self::FRAME);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modal-title', 'Set a field on 3 puzzles');
        self::assertSame('/en/custom-fields', $crawler->filter('[data-testid="set-field-no-fields"] a')->attr('href'));
    }

    public function testStepOnePicksAFieldStepTwoTakesTheValue(): void
    {
        $browser = $this->owner();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $scenario->field(self::OWNER, 'Box', CustomFieldType::Number, forResults: false, forCollectionItems: true);
        // Results only - never offered here
        $scenario->field(self::OWNER, 'Mood', forResults: true, forCollectionItems: false);

        $crawler = $browser->request('POST', self::URL, $this->selected(self::PICKED), server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertSame(['Shelf', 'Box'], $crawler->filter('[data-testid="set-field-pick"]')->each(static fn (Crawler $button): string => trim($button->text())));
        self::assertSame(self::URL, $crawler->filter('turbo-frame#modal-frame form')->attr('action'));

        $crawler = $browser->request('POST', self::URL, $this->selected(self::PICKED) + ['field' => $shelf], server: self::FRAME);
        self::assertResponseIsSuccessful();
        // A text field of the player's own without earlier texts keeps the textarea it always had
        self::assertCount(1, $crawler->filter('textarea[name="my_fields[' . $shelf . ']"]'));
        self::assertCount(0, $crawler->filter('input[name="my_fields[' . $shelf . ']"]'));
        self::assertSame('Set for 3 puzzles', trim($crawler->filter('[data-testid="set-field-submit"]')->text()));
        self::assertNotNull($crawler->filter('#set-field-mode-empty')->attr('checked'));
        self::assertCount(1, $crawler->filter('form[data-collection-selection-form]'));
        self::assertCount(3, explode(',', (string) $crawler->filter('form[data-collection-selection-form] input[name="puzzles"]')->attr('value')));
    }

    public function testAnOwnFieldOfShortTextsIsOneLineWithThem(): void
    {
        $browser = $this->owner();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $scenario->setItemValues($this->itemOf($scenario, PuzzleFixture::PUZZLE_500_01), self::OWNER, [$shelf => 'attic']);

        $crawler = $browser->request('POST', self::URL, $this->selected(self::PICKED) + ['field' => $shelf], server: self::FRAME);

        self::assertResponseIsSuccessful();
        $input = $crawler->filter('input[name="my_fields[' . $shelf . ']"]');
        self::assertSame('text', $input->attr('type'));
        // Nothing of the puzzles' own values is filled in - the bulk form starts empty
        self::assertSame('', (string) $input->attr('value'));
        self::assertSame(['attic'], $crawler->filter('datalist#' . $input->attr('list') . ' option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
    }

    public function testOnlyWhereEmptyLeavesFilledOnesAndSaysSoWithoutRefreshingThePage(): void
    {
        $browser = $this->owner();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $filled = $this->itemOf($scenario, PuzzleFixture::PUZZLE_500_01);
        $scenario->setItemValues($filled, self::OWNER, [$shelf => 'attic']);

        $browser->request('POST', self::URL, $this->confirmed([...self::PICKED, PuzzleFixture::PUZZLE_3000], $shelf, 'Living room'), server: self::FRAME);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Set on 2 puzzles · 1 already had a value · 1 was no longer here', $content);
        self::assertStringContainsString('target="modal-frame"', $content);
        // No card, no list is re-rendered - the values are on no card
        self::assertStringNotContainsString('library-collection-', $content);
        self::assertStringNotContainsString('Living room', $content);

        self::assertSame([$shelf => 'attic'], $scenario->storedItemValues($filled));
        self::assertSame([$shelf => 'Living room'], $scenario->storedItemValues($this->itemOf($scenario, PuzzleFixture::PUZZLE_500_02)));
        self::assertSame([$shelf => 'Living room'], $scenario->storedItemValues($this->itemOf($scenario, PuzzleFixture::PUZZLE_1000_01)));
    }

    public function testOverwriteSetsItEverywhereAndKeepsTheOtherFields(): void
    {
        $browser = $this->owner();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $box = $scenario->field(self::OWNER, 'Box', CustomFieldType::Number, forResults: false, forCollectionItems: true);
        $filled = $this->itemOf($scenario, PuzzleFixture::PUZZLE_500_01);
        $scenario->setItemValues($filled, self::OWNER, [$shelf => 'attic', $box => 4]);

        $browser->request('POST', self::URL, $this->confirmed(self::PICKED, $shelf, 'Living room') + ['mode' => 'overwrite'], server: self::FRAME);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Set on 3 puzzles', (string) $browser->getResponse()->getContent());
        self::assertSame([$shelf => 'Living room', $box => 4], $scenario->storedItemValues($filled));
    }

    public function testAnInvalidOrEmptyValueIs422AndNothingIsWritten(): void
    {
        $browser = $this->owner();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $box = $scenario->field(self::OWNER, 'Box', CustomFieldType::Number, forResults: false, forCollectionItems: true);

        $crawler = $browser->request('POST', self::URL, $this->confirmed(self::PICKED, $box, 'many'), server: self::FRAME);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('turbo-frame#modal-frame .invalid-feedback'));
        self::assertSame('many', $crawler->filter('input[name="my_fields[' . $box . ']"]')->attr('value'));

        $crawler = $browser->request('POST', self::URL, $this->confirmed(self::PICKED, $box, '  ') + ['mode' => 'overwrite'], server: self::FRAME);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('turbo-frame#modal-frame .notice.is-problem'));
        self::assertNull($crawler->filter('#set-field-mode-empty')->attr('checked'), 'The mode chosen stays chosen');

        foreach (self::PICKED as $puzzleId) {
            self::assertNull($scenario->storedItemValues($this->itemOf($scenario, $puzzleId)));
        }
    }

    public function testWithoutJavaScriptItGoesBackToThePageWithAMessage(): void
    {
        $browser = $this->owner();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);

        $browser->request('POST', self::URL, $this->confirmed(self::PICKED, $shelf, 'Hall'), server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
    }

    public function testANonMemberIsRefusedAndAnotherPlayersCollectionIsNotThere(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', '/en/collections/' . CollectionFixture::COLLECTION_PRIVATE . '/selected/set-field', $this->selected([PuzzleFixture::PUZZLE_1500_01]), server: self::FRAME);
        self::assertResponseStatusCodeSame(403);

        // A member posting into somebody else's collection
        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('POST', '/en/collections/' . CollectionFixture::COLLECTION_PRIVATE . '/selected/set-field', $this->selected([PuzzleFixture::PUZZLE_1500_01]), server: self::FRAME);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnotherPlayersItemsAndFieldsAreNeverTouched(): void
    {
        self::bootKernel();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $ownersField = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $regularsField = $scenario->field(PlayerFixture::PLAYER_REGULAR, 'Shelf', forResults: false, forCollectionItems: true);

        // Somebody else acting on the owner's collection finds none of its items
        $outcome = $this->dispatch(new SetCollectionItemsCustomValue(PlayerFixture::PLAYER_REGULAR, CollectionFixture::COLLECTION_PUBLIC, self::PICKED, $regularsField, 'Mine', false));
        self::assertEquals(new SetFieldOnSelectedOutcome(set: 0, alreadyHadValue: 0, skipped: 3), $outcome);

        // ... and the owner's field is "not found" for them
        try {
            $this->dispatch(new SetCollectionItemsCustomValue(PlayerFixture::PLAYER_REGULAR, null, [PuzzleFixture::PUZZLE_1500_01], $ownersField, 'Mine', false));
            self::fail('Another player\'s field was used');
        } catch (CustomFieldNotFound) {
            // As for a field that does not exist
        }

        foreach (self::PICKED as $puzzleId) {
            self::assertNull($scenario->storedItemValues($this->itemOf($scenario, $puzzleId)));
        }
    }

    public function testTheHandlerRefusesBeforeWritingAndReadsTwiceForAnySelection(): void
    {
        self::bootKernel();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $box = $scenario->field(self::OWNER, 'Box', CustomFieldType::Number, forResults: false, forCollectionItems: true);

        try {
            $this->dispatch(new SetCollectionItemsCustomValue(self::OWNER, CollectionFixture::COLLECTION_PUBLIC, self::PICKED, $box, '1,250', false));
            self::fail('An ambiguous number was taken');
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(InvalidCustomValues::class, $failed->getPrevious());
        }

        $all = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_1000_05, PuzzleFixture::PUZZLE_300, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05];
        $outcome = $this->dispatch(new SetCollectionItemsCustomValue(self::OWNER, CollectionFixture::COLLECTION_PUBLIC, $all, $box, '7', true));
        self::assertEquals(new SetFieldOnSelectedOutcome(set: 8), $outcome);
        self::assertSame([$box => 7], $scenario->storedItemValues($this->itemOf($scenario, PuzzleFixture::PUZZLE_500_05)));
    }

    public function testTheSubmitReadsTheFieldAndTheItemsOnce(): void
    {
        $browser = $this->owner();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);

        $all = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_1000_05, PuzzleFixture::PUZZLE_300, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05];
        $this->startCountingQueries($browser);
        $browser->request('POST', self::URL, $this->confirmed($all, $shelf, 'Hall'), server: self::FRAME);
        self::assertResponseIsSuccessful();

        $reads = array_values(array_filter(
            $this->executedSql($browser),
            static fn (string $sql): bool => str_starts_with(ltrim($sql), 'SELECT'),
        ));
        // Every read of the submit, for 8 puzzles as for 1: the signed-in request's own (account, profile), the player's
        // collections (the selection), the fields of the form (one) - and the handler's two: the field, the items. No
        // lazy load of a player, a puzzle or a collection
        self::assertCount(6, $reads, implode("\n", $reads));
        self::assertCount(1, array_filter($reads, static fn (string $sql): bool => str_contains($sql, 'FROM collection_item')));
    }

    public function testWhereItIsOffersTheOwnersEarlierPlaces(): void
    {
        $browser = $this->owner();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $where = $scenario->readyMade(self::OWNER, StandardCustomField::WhereItIs);
        $notes = $scenario->readyMade(self::OWNER, StandardCustomField::PrivateNotes);
        $scenario->setItemValues($this->itemOf($scenario, PuzzleFixture::PUZZLE_1000_03), self::OWNER, [$where => 'Attic', $notes => 'Box is torn']);
        $scenario->setItemValues($this->itemOf($scenario, PuzzleFixture::PUZZLE_1000_05), self::OWNER, [$where => 'Attic']);
        $scenario->setItemValues($this->itemOf($scenario, PuzzleFixture::PUZZLE_300), self::OWNER, [$where => 'Shelf B']);
        // Another player's places are never offered
        $theirs = $scenario->readyMade(PlayerFixture::PLAYER_REGULAR, StandardCustomField::WhereItIs);
        $regularItem = $scenario->itemId(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1500_01, CollectionFixture::COLLECTION_PRIVATE);
        self::assertIsString($regularItem);
        $scenario->setItemValues($regularItem, PlayerFixture::PLAYER_REGULAR, [$theirs => 'Their basement']);

        $crawler = $browser->request('POST', self::URL, $this->selected(self::PICKED) + ['field' => $where], server: self::FRAME);
        self::assertResponseIsSuccessful();

        $input = $crawler->filter('input[name="my_fields[' . $where . ']"]');
        self::assertSame('text', $input->attr('type'));
        self::assertSame(['Attic', 'Shelf B'], $crawler->filter('datalist#' . $input->attr('list') . ' option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));

        // Private notes stay a textarea, without suggestions
        $crawler = $browser->request('POST', self::URL, $this->selected(self::PICKED) + ['field' => $notes], server: self::FRAME);
        self::assertCount(1, $crawler->filter('textarea[name="my_fields[' . $notes . ']"]'));
        self::assertCount(0, $crawler->filter('datalist'));
    }

    private function owner(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        return $browser;
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, mixed>
     */
    private function selected(array $puzzleIds): array
    {
        return ['_token' => 'csrf-token', 'puzzleIds' => $puzzleIds];
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, mixed>
     */
    private function confirmed(array $puzzleIds, string $fieldId, string $value): array
    {
        return $this->selected($puzzleIds) + ['field' => $fieldId, 'confirm' => '1', 'my_fields' => [$fieldId => $value]];
    }

    private function itemOf(CustomFieldsScenario $scenario, string $puzzleId): string
    {
        $itemId = $scenario->itemId(self::OWNER, $puzzleId, CollectionFixture::COLLECTION_PUBLIC);
        self::assertIsString($itemId);

        return $itemId;
    }

    private function dispatch(SetCollectionItemsCustomValue $message): SetFieldOnSelectedOutcome
    {
        $outcome = self::getContainer()->get(MessageBusInterface::class)->dispatch($message)->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(SetFieldOnSelectedOutcome::class, $outcome);

        return $outcome;
    }
}
