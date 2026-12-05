<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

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
}
