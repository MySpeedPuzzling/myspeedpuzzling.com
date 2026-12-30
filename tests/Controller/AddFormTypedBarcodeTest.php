<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Type it" on the add form's page (docs/features/barcode-scanner/typed-barcode.md): what the script needs is there and
 * the field can never be sent with the form.
 */
final class AddFormTypedBarcodeTest extends WebTestCase
{
    public function testTheFormOffersTypingInEveryLanguage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $seen = [];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $crawler = $browser->request('GET', $browser->getContainer()->get('router')->generate('puzzle_add', ['_locale' => $locale]));
            self::assertResponseIsSuccessful();

            $field = $crawler->filter('[data-typed-barcode-target="input"]');
            self::assertCount(1, $field);
            self::assertNull($field->attr('name'), 'never sent with the form');
            self::assertSame('', $field->attr('form'), 'and Enter in it never saves');
            self::assertCount(1, $crawler->filter('#barcodeScannerModal [data-testid="type-instead"]'));
            self::assertCount(1, $crawler->filter('#barcodeScannerModal.scanner-window .barcode-scanner-hint'), 'The hint under the picture, _barcode-entry.scss');

            $form = $crawler->filter('[data-controller="time-form-autocomplete"]');
            /** @var array<string, string> $missed */
            $missed = json_decode((string) $form->attr('data-time-form-autocomplete-missed-code-texts-value'), true);
            /** @var array<string, string> $texts */
            $texts = json_decode((string) $crawler->filter('[data-controller="typed-barcode"]')->attr('data-typed-barcode-texts-value'), true);
            $notFound = (string) $form->attr('data-time-form-autocomplete-not-found-message-value');

            self::assertStringContainsString('%ean%', $missed['proposed']);
            self::assertStringContainsString('%ean%', $notFound);
            self::assertStringContainsString('%count%', $texts['length']);

            foreach ([...$missed, ...$texts, $notFound, $crawler->filter('[data-testid="type-barcode"]')->text(), $crawler->filter('[data-testid="type-instead"]')->text()] as $text) {
                self::assertNotSame('', $text);
                self::assertStringNotContainsString('scan.typed', $text);
                self::assertNotContains($text, $seen, "{$locale}: falls back to another language");
                $seen[] = $text;
            }
        }
    }

    public function testAFormForOnePuzzleHasItBehindTheCrossAndTheEditFormNot(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-time-form-autocomplete-target="pickerCard"] [data-controller="typed-barcode"]'));

        // The apps' full-screen reader has rules of its own (_native-flows.scss)
        $crawler = $browser->request('GET', '/en/puzzle-add', server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.4.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#barcodeScannerModal[data-native-scanner-sheet]:not(.scanner-window)'));

        $crawler = $browser->request('GET', '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_01);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-controller="typed-barcode"]'));
    }
}
