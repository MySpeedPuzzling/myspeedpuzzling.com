<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AddPuzzleToRoundControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        $this->assertResponseRedirects();
    }

    public function testAdminCanAccessPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        $this->assertResponseIsSuccessful();
        // The puzzle picker of the organiser also lists the competition's own secret puzzles
        self::assertStringContainsString(
            'competition=' . CompetitionFixture::COMPETITION_WJPC_2024,
            (string) $crawler->filter('input[data-time-form-autocomplete-target="brand"]')->attr('data-fetch-url'),
        );
        // A brand is found whatever punctuation is typed, but only the add form takes it in a new one's place
        $brand = $crawler->filter('input[data-time-form-autocomplete-target="brand"]');
        self::assertStringContainsString('"field":"loose"', (string) $brand->attr('data-symfony--ux-autocomplete--autocomplete-tom-select-options-value'));
        self::assertNull($brand->attr('data-takes-same-brand'));
        self::assertCount(0, $crawler->filter('[data-list-nothing-found]'));
    }

    public function testNonMaintainerDenied(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminCanAccessPageForSeriesEditionRound(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/add-puzzle-to-round/' . CompetitionSeriesFixture::ROUND_EJJ_69);

        $this->assertResponseIsSuccessful();
    }

    public function testAPuzzleOfAnotherRoundOfTheSameCategoryIsSharedWithANotice(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // PUZZLE_500_01 is already in the (solo) qualification round of the same competition - the final may share it
        $this->submitPuzzle($browser, PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseRedirects('/en/manage-round-puzzles/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $crawler = $browser->followRedirect();
        $this->assertSelectorTextContains('[data-flash="info"]', 'Also used in Qualification Round - times are matched to the round by each player\'s entry');
        self::assertStringContainsString('Same puzzle as Qualification Round', $crawler->filter('[data-shared-round-puzzle]')->text());
        // Both rounds keep it public - nothing to explain about secrets
        self::assertCount(0, $crawler->filter('[data-shared-round-puzzle-hide]'));

        // The qualification round's page names the final
        $crawler = $browser->request('GET', '/en/manage-round-puzzles/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertStringContainsString('Same puzzle as Final Round', $crawler->filter('[data-shared-round-puzzle]')->text());
    }

    public function testThePuzzleTwiceInOneRoundIsAFormError(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // PUZZLE_1000_01 is in the final already
        $this->submitPuzzle($browser, PuzzleFixture::PUZZLE_1000_01);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('main', 'This puzzle is already in Final Round');
    }

    public function testANewPuzzlesCodeFollowsTheRuleOfEveryForm(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $form = $crawler->filter('form')->last()->form();
        $prefix = (string) $crawler->filter('input[name$="[puzzle]"]')->attr('name');
        $prefix = substr($prefix, 0, (int) strpos($prefix, '['));

        // A typed name = a new puzzle; a catalogue number in the EAN field is no barcode
        $browser->submit($form, [
            $prefix . '[brand]' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            $prefix . '[puzzle]' => 'A brand new round puzzle',
            $prefix . '[piecesCount]' => '500',
            $prefix . '[puzzleEans][0]' => '6000-5533',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('main', '6000-5533');
        // What was typed stays
        $this->assertSelectorExists(sprintf('input[name="%s[puzzleEans][0]"][value="6000-5533"]', $prefix));
    }

    public function testANewPuzzleNeedsItsPiecesAndAChosenOneDoesNot(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $this->submitPuzzle($browser, 'A brand new round puzzle');

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextSame('.field:has(> [name$="[piecesCount]"]) .invalid-feedback', 'Enter how many pieces it has.');
        $this->assertSelectorExists('input[name$="[puzzle]"][value="A brand new round puzzle"]');

        $this->submitPuzzle($browser, PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseRedirects();
    }

    public function testAddAndChooseAnotherStaysOnTheFormWithItsWayBack(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL . '?return=' . rawurlencode('/en/events'));
        $button = $crawler->filter('button[name="another"]');
        $prefix = strstr((string) $crawler->filter('input[name$="[puzzle]"]')->attr('name'), '[', true);
        $browser->submit($button->form(), [
            $prefix . '[brand]' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            $prefix . '[puzzle]' => PuzzleFixture::PUZZLE_500_01,
        ]);

        self::assertResponseRedirects('/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL . '?return=/en/events');
    }

    private function submitPuzzle(KernelBrowser $browser, string $puzzleId): void
    {
        $crawler = $browser->request('GET', '/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $form = $crawler->filter('form')->last()->form();
        $prefix = (string) $crawler->filter('input[name$="[puzzle]"]')->attr('name');
        $prefix = substr($prefix, 0, (int) strpos($prefix, '['));

        $browser->submit($form, [
            $prefix . '[brand]' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            $prefix . '[puzzle]' => $puzzleId,
        ]);
    }
}
