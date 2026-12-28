<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use SpeedPuzzling\Web\Tests\DataFixtures\EventDetailFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The add form's brand and "Competition / event" lists are fetched by the page after it has drawn
 * (AddFormBrandsController, AddFormCompetitionsController) - the page carries only the option each picker opens with.
 * The whole brand list made ~0.9 MB of the ~1.2 MB add form.
 */
final class AddFormPickerListsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string BRAND_INPUT = 'input[name="puzzle_add_form[brand]"]';
    private const string COMPETITION_INPUT = 'input[name="puzzle_add_form[competition]"]';
    private const string PUZZLE_INPUT = 'input[name="puzzle_add_form[puzzle]"]';
    private const string OPTIONS_ATTRIBUTE = 'data-symfony--ux-autocomplete--autocomplete-tom-select-options-value';

    public function testThePageCarriesNeitherListAndSaysWhereToFetchThem(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $this->assertResponseIsSuccessful();

        self::assertSame([], $this->embeddedOptions($crawler, self::BRAND_INPUT));
        self::assertSame([], $this->embeddedOptions($crawler, self::COMPETITION_INPUT));
        self::assertSame('/en/add-form-brands.json', $crawler->filter(self::BRAND_INPUT)->attr('data-brand-options-url'));
        self::assertSame('Chosen brand', $crawler->filter(self::BRAND_INPUT)->attr('data-chosen-brand-label'));
        self::assertSame('Did you mean %brand%?', $crawler->filter(self::BRAND_INPUT)->attr('data-brand-suggestion-text'));
        self::assertSame('Keep “%typed%”', $crawler->filter(self::BRAND_INPUT)->attr('data-brand-keep-text'));
        self::assertSame('Use brand %brand%', $crawler->filter(self::BRAND_INPUT)->attr('data-brand-use-text'));
        self::assertSame('/en/add-form-competitions.json', $crawler->filter(self::COMPETITION_INPUT)->attr('data-competition-options-url'));
        // A search without a hit: brand and puzzle offer "Add as a new …", an event can only not be found
        self::assertSame('Nothing found for “%query%”', $crawler->filter(self::COMPETITION_INPUT)->attr('data-list-nothing-found'));
        self::assertNull($crawler->filter(self::BRAND_INPUT)->attr('data-list-nothing-found'));
        self::assertNull($crawler->filter(self::PUZZLE_INPUT)->attr('data-list-nothing-found'));
    }

    /**
     * The explanations stand in the open lists (assets/tom_select_list_help.js), under the fields only for screen readers
     */
    public function testTheExplanationsAreInTheListsAndStayForScreenReaders(): void
    {
        $crawler = $this->signedIn()->request('GET', '/en/puzzle-add');

        foreach ([self::BRAND_INPUT => 'add it as a new brand', self::PUZZLE_INPUT => 'add it as a new puzzle'] as $input => $words) {
            $field = $crawler->filter($input);
            self::assertStringContainsString($words, (string) $field->attr('data-list-help'));

            $help = $crawler->filter('#' . $field->attr('aria-describedby'));
            self::assertSame($field->attr('data-list-help'), $help->text());
            self::assertStringContainsString('visually-hidden', (string) $help->attr('class'));
        }
    }

    /**
     * "Did you mean …?" in every locale, with both placeholders the controller fills in
     */
    public function testTheBrandSuggestionTextsAreTranslated(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $english = [$translator->trans('forms.brand_did_you_mean', locale: 'en'), $translator->trans('forms.brand_keep_typed', locale: 'en'), $translator->trans('forms.brand_use_suggested', locale: 'en')];

        foreach (['cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $suggestion = $translator->trans('forms.brand_did_you_mean', locale: $locale);
            $keep = $translator->trans('forms.brand_keep_typed', locale: $locale);
            $use = $translator->trans('forms.brand_use_suggested', locale: $locale);

            self::assertStringContainsString('%brand%', $suggestion, $locale);
            self::assertStringContainsString('%typed%', $keep, $locale);
            self::assertStringContainsString('%brand%', $use, $locale);
            self::assertNotSame($english, [$suggestion, $keep, $use], $locale);
        }
    }

    public function testTheBrandListIsEveryBrandAsTheFormHadIt(): void
    {
        $browser = $this->signedIn();
        $browser->request('GET', '/en/add-form-brands.json');
        $this->assertResponseIsSuccessful();

        $list = $this->json($browser);
        self::assertSame(self::getContainer()->get(BrandChoicesBuilder::class)->build(), $list['options']);
        // Unapproved brands too (docs/features/brand-duplicates.md)
        self::assertContains(ManufacturerFixture::MANUFACTURER_UNAPPROVED, array_column($list['options'], 'value'));
    }

    public function testAPuzzleGivenCarriesItsBrandOnly(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01);
        $this->assertResponseIsSuccessful();

        $brand = $crawler->filter(self::BRAND_INPUT)->attr('value');
        self::assertNotNull($brand);
        self::assertSame([$brand], array_column($this->embeddedOptions($crawler, self::BRAND_INPUT), 'value'));
    }

    public function testARefusedSubmitCarriesTheChosenBrandAndEvent(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');

        $refused = $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => [
                '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => PuzzleFixture::PUZZLE_500_01,
                'competition' => EventDetailFixture::COMPETITION_HILLTOP_WEEKEND,
                'collection' => '__system_collection__',
            ],
        ]);

        // No time - refused, everything typed comes back
        $this->assertResponseStatusCodeSame(422);
        self::assertSame([ManufacturerFixture::MANUFACTURER_RAVENSBURGER], array_column($this->embeddedOptions($refused, self::BRAND_INPUT), 'value'));
        self::assertSame([EventDetailFixture::COMPETITION_HILLTOP_WEEKEND], array_column($this->embeddedOptions($refused, self::COMPETITION_INPUT), 'value'));
    }

    /**
     * A refused save shows the picked puzzle by name before its brand's list has come: the page carries that puzzle's
     * option - the very row the list gives it
     */
    public function testARefusedSubmitCarriesThePickedPuzzlesOption(): void
    {
        $browser = $this->signedIn();
        $refused = $this->refusedSubmit($browser, ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseStatusCodeSame(422);
        $option = $this->chosenPuzzleOption($refused);
        self::assertNotNull($option);
        self::assertSame($this->listRow($browser, ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_01), $option);
        self::assertSame('Puzzle 1', $option['name']);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $refused->filter(self::PUZZLE_INPUT)->attr('value'));
    }

    /**
     * Never an option for a puzzle the brand's list leaves out: a secret one (hide_until in the future), one of another
     * brand than the chosen one - nor for a typed new puzzle
     */
    public function testARefusedSubmitCarriesNoOptionForAPuzzleTheListLeavesOut(): void
    {
        $browser = $this->signedIn();
        $connection = self::getContainer()->get(Connection::class);
        $future = self::getContainer()->get(ClockInterface::class)->now()->modify('+1 year')->format('Y-m-d H:i:s');
        $connection->executeStatement('UPDATE puzzle SET hide_until = :until WHERE id = :id', ['until' => $future, 'id' => PuzzleFixture::PUZZLE_500_03]);

        $secret = $this->refusedSubmit($browser, ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_03);
        $this->assertResponseStatusCodeSame(422);
        self::assertNull($this->chosenPuzzleOption($secret), 'a secret puzzle');

        $otherBrand = $this->refusedSubmit($browser, ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_04);
        $this->assertResponseStatusCodeSame(422);
        self::assertNull($this->chosenPuzzleOption($otherBrand), 'a puzzle of another brand');

        $typed = $this->refusedSubmit($browser, ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'A puzzle nobody has');
        $this->assertResponseStatusCodeSame(422);
        self::assertNull($this->chosenPuzzleOption($typed), 'a typed new puzzle');
        self::assertSame('A puzzle nobody has', $typed->filter(self::PUZZLE_INPUT)->attr('value'));
    }

    /**
     * A puzzle whose picture is still secret (hide_image_until) is listed without its picture and codes - so is its option
     */
    public function testThePickedPuzzlesOptionHidesASecretPicturesPictureAndCodes(): void
    {
        $browser = $this->signedIn();
        $connection = self::getContainer()->get(Connection::class);
        $future = self::getContainer()->get(ClockInterface::class)->now()->modify('+1 year')->format('Y-m-d H:i:s');
        $connection->executeStatement('UPDATE puzzle SET hide_image_until = :until, image = :image WHERE id = :id', [
            'until' => $future,
            'image' => 'puzzles/secret-picture.jpg',
            'id' => PuzzleFixture::PUZZLE_500_02,
        ]);

        $refused = $this->refusedSubmit($browser, ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_02);
        $this->assertResponseStatusCodeSame(422);

        $option = $this->chosenPuzzleOption($refused);
        self::assertNotNull($option);
        self::assertSame($this->listRow($browser, ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_02), $option);
        self::assertSame('', $option['codes']);
        self::assertStringNotContainsString('4005556123456', (string) json_encode($option));
        self::assertStringNotContainsString('secret-picture', (string) json_encode($option));
    }

    /**
     * A puzzle given (URL) is shown as a card - no picker to name it in, so no option and no statement for it
     */
    public function testAPuzzleGivenCarriesNoPickedPuzzleOption(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01);
        $this->assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('[data-time-form-autocomplete-chosen-puzzle-value]'));
    }

    public function testATypedNewBrandCarriesNoOption(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');

        $refused = $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => [
                '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => 'A Brand Nobody Has',
                'puzzle' => 'A puzzle nobody has',
                'collection' => '__system_collection__',
            ],
        ]);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame('A Brand Nobody Has', $refused->filter(self::BRAND_INPUT)->attr('value'));
        self::assertSame([], $this->embeddedOptions($refused, self::BRAND_INPUT));
    }

    /**
     * The Add tab of the apps opens a fresh form on every tap: a list the browser kept is answered 304
     */
    public function testBothListsAreRevalidatedPrivately(): void
    {
        $browser = $this->signedIn();

        foreach (['/en/add-form-brands.json', '/en/add-form-competitions.json'] as $url) {
            $browser->request('GET', $url);
            $this->assertResponseIsSuccessful();
            $response = $browser->getResponse();
            $etag = $response->getEtag();

            self::assertNotNull($etag, $url);
            self::assertTrue($response->headers->hasCacheControlDirective('private'), $url);
            self::assertTrue($response->headers->hasCacheControlDirective('no-cache'), $url);

            $browser->request('GET', $url, server: ['HTTP_IF_NONE_MATCH' => $etag]);
            $this->assertResponseStatusCodeSame(304, $url);
        }
    }

    /**
     * The kill switch ADD_FORM_LISTS_AFTER_PAGE off: both whole lists in the page again, nothing to fetch
     */
    public function testTheKillSwitchPutsBothListsBackIntoThePage(): void
    {
        $this->overrideFeatureFlagEnv('ADD_FORM_LISTS_AFTER_PAGE', false);
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $this->assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('[data-brand-options-url]'));
        self::assertCount(0, $crawler->filter('[data-competition-options-url]'));
        self::assertContains(ManufacturerFixture::MANUFACTURER_UNAPPROVED, array_column($this->embeddedOptions($crawler, self::BRAND_INPUT), 'value'));
        self::assertContains(EventDetailFixture::COMPETITION_HILLTOP_WEEKEND, array_column($this->embeddedOptions($crawler, self::COMPETITION_INPUT), 'value'));
    }

    public function testGuestsGetNoList(): void
    {
        $browser = self::createClient();

        foreach (['/en/add-form-brands.json', '/en/add-form-competitions.json'] as $url) {
            $browser->request('GET', $url);
            self::assertTrue($browser->getResponse()->isRedirect(), $url);
        }
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    /**
     * Refused: no time
     */
    private function refusedSubmit(KernelBrowser $browser, string $brand, string $puzzle): Crawler
    {
        $crawler = $browser->request('GET', '/en/puzzle-add');

        return $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => [
                '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => $brand,
                'puzzle' => $puzzle,
                'collection' => '__system_collection__',
            ],
        ]);
    }

    /**
     * @return null|array<string, mixed>
     */
    private function chosenPuzzleOption(Crawler $crawler): null|array
    {
        $element = $crawler->filter('[data-time-form-autocomplete-chosen-puzzle-value]');

        if ($element->count() === 0) {
            return null;
        }

        /** @var array<string, mixed> $option */
        $option = json_decode((string) $element->attr('data-time-form-autocomplete-chosen-puzzle-value'), true, flags: JSON_THROW_ON_ERROR);

        return $option;
    }

    /**
     * The puzzle's row in its brand's list (PuzzleByBrandAutocompleteController)
     *
     * @return array<string, mixed>
     */
    private function listRow(KernelBrowser $browser, string $brand, string $puzzle): array
    {
        $browser->request('GET', '/en/puzzle-by-brand-autocomplete/?brand=' . $brand);
        $this->assertResponseIsSuccessful();

        /** @var array{results: list<array<string, mixed>>} $list */
        $list = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        foreach ($list['results'] as $row) {
            if ($row['value'] === $puzzle) {
                return $row;
            }
        }

        self::fail('The puzzle is not in its brand\'s list');
    }

    /**
     * @return list<array{value: string}>
     */
    private function embeddedOptions(Crawler $crawler, string $input): array
    {
        /** @var array{options: list<array{value: string}>} $settings */
        $settings = json_decode((string) $crawler->filter($input)->attr(self::OPTIONS_ATTRIBUTE), true, flags: JSON_THROW_ON_ERROR);

        return $settings['options'];
    }

    /**
     * @return array{options: list<array<string, string>>}
     */
    private function json(KernelBrowser $browser): array
    {
        /** @var array{options: list<array<string, string>>} $json */
        $json = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $json;
    }

    /**
     * Without these texts the form's script replaces the typed puzzle with the scanned one
     * (docs/features/barcode-scanner/shared-barcodes.md)
     */
    public function testTheFormCarriesTheSharedBarcodeTexts(): void
    {
        $crawler = $this->signedIn()->request('GET', '/en/puzzle-add');
        $this->assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[data-time-form-autocomplete-shared-code-texts-value]'));
        self::assertCount(1, $crawler->filter('[data-time-form-autocomplete-target="sharedStatus"]'));
    }
}
