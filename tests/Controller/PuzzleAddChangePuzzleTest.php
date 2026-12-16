<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * An add form opened for one puzzle can save another one (docs/features/add-form-change-puzzle.md): the cross on the card,
 * and every check and a refused form's page following the puzzle that was sent. The pickers: AddFormListsScriptTest.
 */
final class PuzzleAddChangePuzzleTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string URL = '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01;
    private const string CROSS = '[data-time-form-autocomplete-target="chosenCard"] .btn-close';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheCardHasACrossAndTheFormWaitsWithItsPuzzle(): void
    {
        $browser = $this->signedIn();

        foreach ([self::URL, '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED] as $url) {
            $crawler = $browser->request('GET', $url);
            $this->assertResponseIsSuccessful();

            self::assertSame('Change puzzle', $crawler->filter(self::CROSS)->attr('aria-label'), $url);
            self::assertStringContainsString('hidden', (string) $crawler->filter('[data-time-form-autocomplete-target="pickerCard"]')->attr('class'), $url);
            self::assertSame('true', $crawler->filter('[data-controller="time-form-autocomplete"]')->attr('data-time-form-autocomplete-options-on-demand-value'), $url);
            // The live checks read the field, which can change - not a fixed puzzle
            self::assertSame('', $crawler->filter('form[name="puzzle_add_form"]')->attr('data-first-try-check-puzzle-value'), $url);
            self::assertTrue(Uuid::isValid((string) $crawler->filter('input[name="puzzle_add_form[puzzle]"]')->attr('value')), $url);
            // The scanner of the blank form is there for the pickers
            self::assertCount(1, $crawler->filter('#barcodeScannerModal'), $url);
        }
    }

    public function testTheBlankFormHasNoCardAndTheKillSwitchTakesTheCrossAway(): void
    {
        $this->overrideFeatureFlagEnv('ADD_FORM_CHANGE_PUZZLE', false);
        $browser = $this->signedIn();

        $crawler = $browser->request('GET', self::URL);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::CROSS));
        self::assertCount(0, $crawler->filter('[data-controller="time-form-autocomplete"]'));
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $crawler->filter('form[name="puzzle_add_form"]')->attr('data-first-try-check-puzzle-value'));

        $crawler = $browser->request('GET', '/en/puzzle-add');
        self::assertCount(0, $crawler->filter('[data-time-form-autocomplete-target="chosenCard"]'));
    }

    public function testTheOtherPuzzleIsSavedAndARefusedFormShowsIt(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL);
        $timeId = (string) $crawler->filter('input[name="time_id"]')->attr('value');

        // No time: refused, and the page shows the puzzle that was sent - never the card of the one in the URL
        $submission = $this->submissionOf($crawler, PuzzleFixture::PUZZLE_500_02);
        $crawler = $browser->request('POST', self::URL, ['puzzle_add_form' => ['timeMinutes' => ''] + $submission, 'time_id' => $timeId]);
        $this->assertResponseStatusCodeSame(422);
        self::assertCount(0, $crawler->filter('[data-time-form-autocomplete-target="chosenCard"]'));
        self::assertSame(PuzzleFixture::PUZZLE_500_02, $crawler->filter('input[name="puzzle_add_form[puzzle]"]')->attr('value'));
        self::assertStringContainsString('Puzzle 2', (string) $crawler->filter('[data-controller="time-form-autocomplete"]')->attr('data-time-form-autocomplete-chosen-puzzle-value'));

        $browser->request('POST', self::URL, ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);
        self::assertSame(PuzzleFixture::PUZZLE_500_02, $this->savedPuzzleOf($timeId));
    }

    public function testARefusedFormWithItsOwnPuzzleKeepsTheCard(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL);

        $crawler = $browser->request('POST', self::URL, ['puzzle_add_form' => ['timeMinutes' => ''] + $this->submissionOf($crawler, PuzzleFixture::PUZZLE_500_01)]);
        $this->assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter(self::CROSS));
    }

    public function testAPuzzleTakenAwayAndNotReplacedIsAskedForInTheOpenPickers(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL);

        $crawler = $browser->request('POST', self::URL, ['puzzle_add_form' => ['brand' => ''] + $this->submissionOf($crawler, '')]);
        $this->assertResponseStatusCodeSame(422);
        self::assertCount(0, $crawler->filter('[data-time-form-autocomplete-target="chosenCard"]'));
    }

    public function testAStopwatchIsSavedWithTheOtherPuzzle(): void
    {
        $browser = $this->signedIn();
        $url = '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED;
        $crawler = $browser->request('GET', $url);
        $opened = $crawler->filter('input[name="puzzle_add_form[puzzle]"]')->attr('value');
        $other = $opened === PuzzleFixture::PUZZLE_500_02 ? PuzzleFixture::PUZZLE_500_01 : PuzzleFixture::PUZZLE_500_02;
        $timeId = (string) $crawler->filter('input[name="time_id"]')->attr('value');

        $browser->request('POST', $url, ['puzzle_add_form' => $this->submissionOf($crawler, $other), 'time_id' => $timeId]);

        $this->assertResponseRedirects('/en/time-added/' . $timeId);
        self::assertSame($other, $this->savedPuzzleOf($timeId));
        self::assertSame($other, self::getContainer()->get(Connection::class)->fetchOne('SELECT puzzle_id FROM stopwatch WHERE id = :id', ['id' => StopwatchFixture::STOPWATCH_PAUSED]));
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    private function savedPuzzleOf(string $timeId): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
    }

    /**
     * @return array<string, string>
     */
    private function submissionOf(Crawler $form, string $puzzleId): array
    {
        return [
            '_token' => (string) $form->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => $puzzleId,
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '',
            'finishedAt' => '12.07.2026',
            'collection' => '__system_collection__',
        ];
    }
}
