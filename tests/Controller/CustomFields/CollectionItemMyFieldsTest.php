<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\CustomFields;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use SpeedPuzzling\Web\Message\ArchiveCustomField;
use SpeedPuzzling\Web\MessageHandler\SetCollectionItemCustomValuesHandler;
use SpeedPuzzling\Web\Query\GetCustomFields;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CustomFieldRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CustomFields\CustomValuesWriteFailure;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StandardCustomField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The owner's own fields in "Your copy" of a collection item opened from its collection page (docs/features/
 * custom-fields.md "The item's edit form", docs/features/collections/home-collection/README.md "Your copy") - the
 * sheet that shows an item's values. Ported from the old "Edit comment" form, which only redirects there now
 * (EditCollectionItemCommentControllerTest): the comment keeps working whatever happens to the fields beside it.
 *
 * ITEM_01: PLAYER_WITH_STRIPE's 500_01 in their public collection, with a comment.
 */
final class CollectionItemMyFieldsTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string SOMEBODY_ELSE = PlayerFixture::PLAYER_REGULAR;
    private const string ITEM = CollectionItemFixture::ITEM_01;
    /** Where the card of the collection page opens it */
    private const string URL = '/en/my-data/puzzle/' . self::ITEM . '?context=collection';
    /** Where its form posts */
    private const string ACTION = '/en/my-data/puzzle/' . self::ITEM;
    private const string FORM = 'form[data-testid="my-data-row-form"]';
    private const string COMMENT = 'Beautiful landscape puzzle, one of my favorites!';

    public function testWithoutFieldsForCollectionPuzzlesTheFormIsTheCommentAndOneQuietLine(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        // A field for results only is no field of this form
        (new CustomFieldsScenario(self::getContainer()))->field(self::OWNER, 'Notes on a solve');

        $crawler = $browser->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('textarea[name="comment"]'));
        self::assertCount(0, $crawler->filter('[data-testid="my-data-row-my-fields"]'));
        self::assertCount(0, $crawler->filter('[name^="my_fields["]'));
        self::assertStringNotContainsString('Notes on a solve', (string) $browser->getResponse()->getContent());
        $line = $crawler->filter('[data-testid="your-copy-no-my-fields"]');
        self::assertCount(1, $line);
        self::assertSame('/en/custom-fields', $line->filter('a')->attr('href'));
        // ... and the comment's hint offers the place for private notes: the manage page, where it can be added
        self::assertSame('/en/custom-fields', $crawler->filter('[data-testid="your-copy-comment-hint"] a')->attr('href'));
    }

    public function testTheOwnersFieldsForCollectionPuzzlesAreInTheFormWithWhatTheItemHolds(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $price = $scenario->readyMade(self::OWNER, StandardCustomField::PricePaid);
        $condition = $scenario->readyMade(self::OWNER, StandardCustomField::Condition);
        $quality = $scenario->readyMade(self::OWNER, StandardCustomField::Quality);
        $liked = $scenario->readyMade(self::OWNER, StandardCustomField::HowILikedIt);
        // None of these is in the form: for results only, archived, somebody else's
        $forResults = $scenario->field(self::OWNER, 'Notes on a solve');
        $archived = $scenario->field(self::OWNER, 'Old field', forResults: false, forCollectionItems: true);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ArchiveCustomField($archived, self::OWNER));
        $scenario->field(self::SOMEBODY_ELSE, 'Field of somebody else', forResults: false, forCollectionItems: true);
        $scenario->setItemValues(self::ITEM, self::OWNER, [$shelf => 'top shelf', $price => '12.5', $condition => 'like_new', $quality => '4']);

        $crawler = $browser->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('noindex', (string) $crawler->filter('meta[name="robots"]')->attr('content'));
        // An explicit action: the form posts to its own route wherever it is rendered
        self::assertSame(self::ACTION, $crawler->filter(self::FORM)->attr('action'));

        $block = $crawler->filter(self::FORM . ' [data-testid="my-data-row-my-fields"]');
        self::assertCount(1, $block);
        self::assertCount(0, $crawler->filter('[data-testid="your-copy-no-my-fields"]'));
        // One quiet line: only the owner sees these fields, never the collection's page
        self::assertStringContainsString('Only you see these fields', $block->text());
        self::assertStringContainsString('not even when everybody can see the collection', $block->text());
        self::assertCount(5, $block->filter('[data-custom-field]'));
        self::assertSame('top shelf', $block->filter('input[name="my_fields[' . $shelf . ']"]')->attr('value'));
        self::assertSame('12.5', $block->filter('input[name="my_fields[' . $price . ']"]')->attr('value'));
        self::assertSame('like_new', $block->filter('select[name="my_fields[' . $condition . ']"] option[selected]')->attr('value'));
        // A ready-made field is named in the page's language
        self::assertStringContainsString('Price paid', $block->text());
        self::assertStringContainsString('How I liked it', $block->text());

        // A rating: five radios and "No rating", the stored one checked - no JavaScript in it
        $stars = $block->filter('input[type="radio"][name="my_fields[' . $quality . ']"]');
        self::assertSame(['1', '2', '3', '4', '5', ''], $stars->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        self::assertSame(['4'], $block->filter('input[type="radio"][name="my_fields[' . $quality . ']"][checked]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        // Not rated yet: "No rating" is the checked one
        self::assertSame([''], $block->filter('input[type="radio"][name="my_fields[' . $liked . ']"][checked]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        // Every radio has its label, and the group its name
        foreach ($stars->each(static fn (Crawler $radio): string => (string) $radio->attr('id')) as $radioId) {
            self::assertCount(1, $block->filter('label[for="' . $radioId . '"]'), $radioId);
        }
        self::assertCount(2, $block->filter('[role="radiogroup"][aria-labelledby]'));

        $content = (string) $browser->getResponse()->getContent();

        foreach ([$forResults, $archived, 'Notes on a solve', 'Old field', 'Field of somebody else'] as $notHere) {
            self::assertStringNotContainsString($notHere, $content);
        }
    }

    public function testAskedForInTheModalFrameItIsTheSamePageWithItsExplicitAction(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $scenario->setItemValues(self::ITEM, self::OWNER, [$shelf => 'top shelf']);

        // The modal of the collection page: the form names where it posts, whatever page is under the modal
        $crawler = $browser->request('GET', self::URL, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#modal-frame [data-modal-scrollable]'));
        self::assertSame(self::ACTION, $crawler->filter(self::FORM)->attr('action'));
        self::assertSame('collection', $crawler->filter(self::FORM . ' input[name="context"]')->attr('value'));
        self::assertSame('top shelf', $crawler->filter('input[name="my_fields[' . $shelf . ']"]')->attr('value'));
    }

    public function testSavingStoresTheFieldsAndTheCommentAndAnswersAsTheFormAlwaysDid(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $price = $scenario->readyMade(self::OWNER, StandardCustomField::PricePaid);
        $quality = $scenario->readyMade(self::OWNER, StandardCustomField::Quality);
        $tags = $scenario->readyMade(self::OWNER, StandardCustomField::MyTags);

        $this->submit($browser, 'A new comment', [$shelf => ' top shelf ', $price => '12,5', $quality => '5', $tags => 'gradient, cats']);

        self::assertResponseRedirects('/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertSame('A new comment', $this->comment());
        self::assertEquals([$shelf => 'top shelf', $price => 12.5, $quality => 5, $tags => ['gradient', 'cats']], $scenario->storedItemValues(self::ITEM));
        self::assertSame(['Your copy is saved.'], $this->flashes($browser, 'success'));

        // Only the comment changed: the fields stay as they are
        $this->submit($browser, 'Another comment', []);
        self::assertResponseRedirects();
        self::assertSame('Another comment', $this->comment());
        self::assertEquals([$shelf => 'top shelf', $price => 12.5, $quality => 5, $tags => ['gradient', 'cats']], $scenario->storedItemValues(self::ITEM));
        self::assertSame(['Your copy is saved.'], $this->flashes($browser, 'success'));

        // Emptied: the values go, "No rating" takes the rating away

        $this->submit($browser, 'A new comment', [$shelf => '', $quality => '']);
        self::assertResponseRedirects();
        self::assertEquals([$price => 12.5, $tags => ['gradient', 'cats']], $scenario->storedItemValues(self::ITEM));
    }

    public function testAValueThatCanNotBeStoredAnswers422AtItsFieldAndSavesNothing(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $price = $scenario->readyMade(self::OWNER, StandardCustomField::PricePaid);
        $bought = $scenario->readyMade(self::OWNER, StandardCustomField::BoughtOn);
        $scenario->setItemValues(self::ITEM, self::OWNER, [$shelf => 'top shelf']);

        $crawler = $this->submit($browser, 'A comment that must not be saved', [$shelf => 'bottom shelf', $price => 'a lot', $bought => '2026-03-01']);

        // Never a 200: Turbo Drive drops a 200 answer to a form submission
        self::assertResponseStatusCodeSame(422);
        $block = $crawler->filter('[data-testid="my-data-row-my-fields"]');
        self::assertCount(1, $block->filter('[role="alert"] .notice.is-problem'));
        // The message is at the field it is about, and only there
        $priceField = $block->filter('[data-custom-field="' . $price . '"]');
        self::assertStringContainsString('Enter a number', $priceField->filter('.invalid-feedback')->text());
        self::assertStringContainsString('is-invalid', (string) $priceField->filter('input')->attr('class'));
        self::assertCount(1, $block->filter('.invalid-feedback'));
        // What was typed is still there - everywhere
        self::assertSame('a lot', $priceField->filter('input')->attr('value'));
        self::assertSame('bottom shelf', $block->filter('input[name="my_fields[' . $shelf . ']"]')->attr('value'));
        self::assertSame('2026-03-01', $block->filter('input[name="my_fields[' . $bought . ']"]')->attr('value'));
        self::assertSame('A comment that must not be saved', $crawler->filter('textarea[name="comment"]')->text());
        // Nothing was saved: not the good fields, not the comment
        self::assertSame([$shelf => 'top shelf'], $scenario->storedItemValues(self::ITEM));
        self::assertSame(self::COMMENT, $this->comment());

        // Corrected, it is saved
        $this->submit($browser, 'A comment that is saved', [$shelf => 'bottom shelf', $price => '9', $bought => '2026-03-01']);
        self::assertResponseRedirects('/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertEquals([$shelf => 'bottom shelf', $price => 9, $bought => '2026-03-01'], $scenario->storedItemValues(self::ITEM));
        self::assertSame('A comment that is saved', $this->comment());
    }

    /**
     * The comment form was here before the fields and keeps working whatever happens to them.
     */
    public function testTheFormIsTheCommentFormWhenTheFieldsCanNotBeLoaded(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $scenario->setItemValues(self::ITEM, self::OWNER, [$shelf => 'top shelf']);

        $broken = $this->createStub(Connection::class);
        $broken->method('executeQuery')->willThrowException(new \RuntimeException('The fields table is gone.'));
        self::getContainer()->set(GetCustomFields::class, new GetCustomFields($broken));
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);

        // The form of a player without fields
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('textarea[name="comment"]'));
        self::assertCount(0, $crawler->filter('[data-testid="my-data-row-my-fields"]'));
        self::assertCount(0, $crawler->filter('[name^="my_fields["]'));
        self::assertCount(1, $crawler->filter('[data-testid="your-copy-no-my-fields"]'));
        self::assertTrue($logs->hasWarningThatContains('Custom fields could not be loaded for a row of My data'));

        // ...and it saves the comment - also with fields in the request (a form opened before the trouble began);
        // what the item holds stays
        $values = $crawler->filter(self::FORM)->form()->getPhpValues();
        $values['comment'] = 'Saved whatever happens';
        $browser->request('POST', self::ACTION, [...$values, 'my_fields' => [$shelf => 'bottom shelf']]);

        self::assertResponseRedirects('/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertSame('Saved whatever happens', $this->comment());
        self::assertSame([$shelf => 'top shelf'], $scenario->storedItemValues(self::ITEM));
        self::assertSame(['Your copy is saved.'], $this->flashes($browser, 'success'));
    }

    public function testTheCommentIsSavedAndThePlayerIsToldWhenSavingTheFieldsFails(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);

        // The writer of the fields breaks: its repository answers every call with an exception
        $broken = $this->createStub(EntityManagerInterface::class);
        $broken->method('getRepository')->willThrowException(new \RuntimeException('The fields table is gone.'));
        self::getContainer()->set(SetCollectionItemCustomValuesHandler::class, new SetCollectionItemCustomValuesHandler(
            self::getContainer()->get(CollectionItemRepository::class),
            self::getContainer()->get(PlayerRepository::class),
            new CustomFieldRepository($broken),
        ));
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);

        $this->submit($browser, 'The comment is saved', [$shelf => 'axolotl-shelf']);

        // The answer the form always gave, and the comment is saved
        self::assertResponseRedirects('/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertSame('The comment is saved', $this->comment());
        self::assertNull($scenario->storedItemValues(self::ITEM));

        // The player is told what was saved and what was not - and not that everything was
        self::assertSame([], $this->flashes($browser, 'success'));
        self::assertSame(['Everything else is saved. Your own fields could not be saved - please try again.'], $this->flashes($browser, 'warning'));

        $warnings = array_values(array_filter(
            $logs->getRecords(),
            static fn (LogRecord $record): bool => $record->level === Level::Warning && $record->message === 'Custom fields of a collection item could not be saved from My data',
        ));
        self::assertCount(1, $warnings);
        self::assertSame(self::ITEM, $warnings[0]->context['collectionItemId']);
        // What is logged names the exceptions and nothing they said, and nothing that was typed
        $logged = $warnings[0]->context['exception'];
        self::assertInstanceOf(CustomValuesWriteFailure::class, $logged);
        self::assertNull($logged->getPrevious());
        self::assertStringContainsString('RuntimeException', $logged->getMessage());
        self::assertStringNotContainsString('The fields table is gone.', $logged->getMessage());
        self::assertStringNotContainsString('axolotl-shelf', $logged->getMessage() . $logged->getTraceAsString());
    }

    public function testAFieldArchivedWhileTheFormWasOpenKeepsTheCommentAndItsValueIsNotForTheFormAnyMore(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);

        $crawler = $browser->request('GET', self::URL);
        $values = $crawler->filter(self::FORM)->form()->getPhpValues();
        $values['comment'] = 'Typed before the field went';
        // In another tab, meanwhile
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ArchiveCustomField($shelf, self::OWNER));

        $browser->request('POST', self::ACTION, [...$values, 'my_fields' => [$shelf => 'top shelf']]);

        // The form no longer has the field: the comment is saved, the value is not for this form any more
        self::assertResponseRedirects('/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertSame('Typed before the field went', $this->comment());
        self::assertNull($scenario->storedItemValues(self::ITEM));
    }

    public function testACommentThatIsTooLongAnswers422AndKeepsWhatWasTypedIntoTheFields(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $quality = $scenario->readyMade(self::OWNER, StandardCustomField::Quality);

        $crawler = $this->submit($browser, str_repeat('a', 501), [$shelf => 'top shelf', $quality => '3']);

        self::assertResponseStatusCodeSame(422);
        // An own field with nothing stored yet is still a textarea (OwnValueSuggestions) - and keeps what was typed
        self::assertSame('top shelf', $crawler->filter('textarea[name="my_fields[' . $shelf . ']"]')->text());
        self::assertSame(['3'], $crawler->filter('input[type="radio"][name="my_fields[' . $quality . ']"][checked]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        self::assertNull($scenario->storedItemValues(self::ITEM));
        self::assertSame(self::COMMENT, $this->comment());
    }

    public function testAnythingSentInPlaceOfTheFieldsIsLeftOutOrRefusedNeverAnError(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $quality = $scenario->readyMade(self::OWNER, StandardCustomField::Quality);
        $ofSomebodyElse = $scenario->field(self::SOMEBODY_ELSE, 'Field of somebody else', forResults: false, forCollectionItems: true);
        $forResults = $scenario->field(self::OWNER, 'Notes on a solve');

        // Fields the form does not show are not for it; a list where a text belongs is no value
        $this->submit($browser, 'A comment', [$shelf => 'top shelf', $ofSomebodyElse => 'x', $forResults => 'y', 'not-an-id' => 'z', $quality => ['4']]);

        self::assertResponseRedirects();
        self::assertSame([$shelf => 'top shelf'], $scenario->storedItemValues(self::ITEM));

        // A rating that is no rating is a refusal at the field, like any other value
        $crawler = $this->submit($browser, 'A comment', [$quality => '6']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('1 to 5', $crawler->filter('[data-custom-field="' . $quality . '"] .invalid-feedback')->text());

        // Fields that are no array at all
        $this->submit($browser, 'A comment', null, ['my_fields' => 'nonsense']);
        self::assertResponseRedirects();
        self::assertSame([$shelf => 'top shelf'], $scenario->storedItemValues(self::ITEM));
    }

    public function testAnItemOfTheSystemCollectionGoesBackToItsPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);

        // ITEM_23: 500_02 in the owner's system collection
        $this->submit($browser, 'In the main collection', [$shelf => 'hall'], url: '/en/my-data/puzzle/' . CollectionItemFixture::ITEM_23 . '?context=collection');

        self::assertResponseRedirects('/en/puzzle-collection/' . self::OWNER);
        self::assertSame([$shelf => 'hall'], $scenario->storedItemValues(CollectionItemFixture::ITEM_23));
    }

    public function testSomebodyElsesItemIsNotThereAndNothingOfItIsWritten(): void
    {
        $browser = self::createClient();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $own = $scenario->field(self::SOMEBODY_ELSE, 'My own shelf', forResults: false, forCollectionItems: true);
        $scenario->setItemValues(self::ITEM, self::OWNER, [$shelf => 'top shelf']);
        TestingLogin::asPlayer($browser, self::SOMEBODY_ELSE);

        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(404);

        $browser->request('POST', self::ACTION, ['_token' => 'csrf-token', 'context' => 'collection', 'comment' => 'Taken over', 'copies' => '7', 'my_fields' => [$own => 'mine', $shelf => 'mine']], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([$shelf => 'top shelf'], $scenario->storedItemValues(self::ITEM));
        self::assertSame(self::COMMENT, $this->comment());
        self::assertSame(1, self::getContainer()->get(Connection::class)->fetchOne('SELECT copies FROM collection_item WHERE id = :id', ['id' => self::ITEM]));
    }

    /**
     * The form as the browser sends it: opened, filled in, submitted.
     *
     * @param null|array<string, mixed> $myFields the fields to fill in (the others go as the form shows them);
     *                                            null = the request has no fields at all
     * @param array<string, mixed> $instead sent in place of what the form would send
     */
    private function submit(KernelBrowser $browser, string $comment, null|array $myFields, array $instead = [], string $url = self::URL): Crawler
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        $form = $crawler->filter(self::FORM)->form();
        $values = $form->getPhpValues();
        // The copies input sits outside the form and belongs to it by its `form` attribute - the browser sends it too
        self::assertArrayHasKey('copies', $values);
        $values['comment'] = $comment;

        if ($myFields === null) {
            unset($values['my_fields']);
        } else {
            $shown = is_array($values['my_fields'] ?? null) ? $values['my_fields'] : [];
            $values['my_fields'] = [...$shown, ...$myFields];
        }

        return $browser->request('POST', (string) $form->getUri(), [...$values, ...$instead]);
    }

    /**
     * What the next page will tell the player, taken out of the session like the page would.
     *
     * @return list<string>
     */
    private function flashes(KernelBrowser $browser, string $type): array
    {
        $session = $browser->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);

        return array_values(array_filter($session->getFlashBag()->get($type), is_string(...)));
    }

    private function comment(): null|string
    {
        $comment = self::getContainer()->get(Connection::class)->fetchOne('SELECT comment FROM collection_item WHERE id = :id', ['id' => self::ITEM]);

        return is_string($comment) ? $comment : null;
    }
}
