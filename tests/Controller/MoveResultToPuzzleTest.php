<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Two puzzles of one box, both results on the same one (docs/features/multi-box/README.md "A result on the wrong puzzle of
 * the box"): from the first-try conflicts to the edit with the list open, to the add form for the missing puzzle and back.
 */
final class MoveResultToPuzzleTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    // TIME_01: PLAYER_REGULAR, solo on PUZZLE_500_01, one of their several first tries of it
    private const string TIME = PuzzleSolvingTimeFixture::TIME_01;
    private const string EDIT = '/en/edit-time/' . self::TIME . '?context=first-try&move=1';
    private const string EAN = '4005556174904';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testFromTheConflictToTheMissingPuzzleAndBack(): void
    {
        $browser = $this->browser();

        $question = $browser->request('GET', '/en/review-results')->filter('[data-testid="first-try-other-puzzle"]')->first();
        self::assertStringContainsString('Were they different puzzles from one box?', $question->filter('summary')->text());
        self::assertNull($question->attr('open'));
        $move = $question->filter('a[href="' . self::EDIT . '"]');
        self::assertSame('Move 00:30:00', trim($move->text()));

        // The list is open, the missing puzzle one link away
        $edit = $browser->request('GET', self::EDIT);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('hidden', (string) $edit->filter('[data-toggle-target="puzzlePicker"]')->attr('class'));
        self::assertStringContainsString('hidden', (string) $edit->filter('[data-toggle-target="chosenPuzzle"]')->attr('class'));
        $addUrl = (string) $edit->filter('[data-testid="add-missing-puzzle"] a')->attr('href');

        $add = $browser->request('GET', $addUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $add->filter('[data-testid="adding-for-result"]'));
        $form = $add->filter('form[name="puzzle_add_form"]');
        self::assertSame($addUrl, $form->attr('action'));
        self::assertSame('replace', $form->attr('data-turbo-action'));
        self::assertSame('collection', $form->filter('[name="puzzle_add_form[mode]"] option[selected]')->attr('value'));
        self::assertSame(ManufacturerFixture::MANUFACTURER_RAVENSBURGER, $form->filter('[name="puzzle_add_form[brand]"]')->attr('value'));
        self::assertSame('500', $form->filter('[name="puzzle_add_form[puzzlePiecesCount]"]')->attr('value'));
        self::assertSame(self::EAN, $form->filter('[name="puzzle_add_form[puzzleEans][0]"]')->attr('value'));
        self::assertNotNull($form->filter('#same_box')->attr('checked'));
        self::assertCount(3, $add->filter('[hidden] input[name="form-mode"]'), 'with a time it would be a second result');
        self::assertCount(0, $form->filter('[name="puzzle_for"]'), 'a result moves to a puzzle of the database only');

        // The very address the edit was opened with: the apps go back to it
        $added = $this->add($browser, $add, $addUrl);
        self::assertResponseRedirects(self::EDIT);

        foreach (['the answer', 'loaded again'] as $load) {
            $edit = $browser->request('GET', self::EDIT);
            self::assertStringContainsString('Harbour at Dawn is chosen.', $edit->filter('[data-testid="added-puzzle-chosen"]')->text(), $load);
            self::assertStringContainsString('Harbour at Dawn', $edit->filter('[data-toggle-target="chosenPuzzle"]')->text(), $load);
            self::assertStringContainsString('hidden', (string) $edit->filter('[data-toggle-target="puzzlePicker"]')->attr('class'), $load);
            self::assertSame($added, $edit->filter('#edit_puzzle_solving_time_form_puzzle')->attr('value'), $load);
            self::assertStringContainsString($added, (string) $edit->filter('[data-controller="time-form-autocomplete"]')->attr('data-time-form-autocomplete-chosen-puzzle-value'), $load);
            self::assertSame('', trim($edit->filter('[data-first-try-check-target="notice"]')->text()), 'the first try of another puzzle');
        }

        self::assertCount(0, $browser->request('GET', '/en/edit-time/' . self::TIME . '?context=profile')->filter('[data-testid="added-puzzle-chosen"]'), 'opened from somewhere else');
        $window = $browser->request('GET', self::EDIT, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertCount(1, $window->filter('turbo-frame#modal-frame [data-testid="added-puzzle-chosen"]'), 'the window says it too');
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $this->puzzleOf(self::TIME), 'nothing moves before it is saved');
        self::assertCount(0, $browser->request('GET', '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_06)->filter('[data-testid="added-puzzle-chosen"]'), 'only for the result it was added for');

        $this->save($browser, $edit, $added);
        self::assertResponseRedirects('/en/review-results#first-try');
        self::assertSame($added, $this->puzzleOf(self::TIME));
        self::assertTrue((bool) self::getContainer()->get(Connection::class)->fetchOne('SELECT first_attempt FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME]));
        self::assertSame(1, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM puzzle_box_suggestion'), 'the moderators hear about the box');
        self::assertCount(0, $browser->request('GET', self::EDIT)->filter('[data-testid="added-puzzle-chosen"]'), 'done');
    }

    public function testAResultWithoutATimeIsNamedByItsDay(): void
    {
        $browser = $this->browser();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE puzzle_solving_time SET seconds_to_solve = NULL, finished_at = '2026-07-12 10:00:00' WHERE id = :id", ['id' => self::TIME]);

        $move = $browser->request('GET', '/en/review-results')->filter('[data-testid="first-try-other-puzzle"] a[href="' . self::EDIT . '"]');
        self::assertResponseIsSuccessful();
        self::assertSame('Move 12 Jul', trim($move->text()));
    }

    public function testThePuzzleTheResultStandsOnIsNoNews(): void
    {
        $browser = $this->browser();
        $add = $browser->request('GET', (string) $browser->request('GET', self::EDIT)->filter('[data-testid="add-missing-puzzle"] a')->attr('href'));

        $this->add($browser, $add, (string) $add->filter('form[name="puzzle_add_form"]')->attr('action'), PuzzleFixture::PUZZLE_500_01);
        self::assertResponseRedirects(self::EDIT);
        self::assertCount(0, $browser->request('GET', self::EDIT)->filter('[data-testid="added-puzzle-chosen"]'));
    }

    public function testOnlyWhoeverSavedTheResultIsLedThere(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_PRIVATE);

        // TIME_12: a pair saved by PLAYER_REGULAR
        $edit = $browser->request('GET', '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_12 . '?move=1');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $edit->filter('[data-testid="add-missing-puzzle"]'));
        self::assertCount(0, $edit->filter('[data-toggle-target="puzzlePicker"]'));
    }

    public function testASecretPuzzleAndTheSwitchLeaveTheAddFormOut(): void
    {
        $browser = $this->browser();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE puzzle SET approved = false, hide_image_until = '2999-01-01', added_by_user_id = :admin WHERE id = :id", ['admin' => PlayerFixture::PLAYER_ADMIN, 'id' => PuzzleFixture::PUZZLE_500_02]);

        // TIME_06: their result on a puzzle whose picture waits
        $edit = $browser->request('GET', '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_06 . '?move=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $edit->filter('[data-toggle-target="puzzlePicker"]'));
        self::assertCount(0, $edit->filter('[data-testid="add-missing-puzzle"]'));

        self::ensureKernelShutdown();
        $this->overrideFeatureFlagEnv('BOXES_IN_ADD_FORM', false);
        self::assertCount(0, $this->browser()->request('GET', self::EDIT)->filter('[data-testid="add-missing-puzzle"]'));
    }

    public function testTheAddFormStaysOnTheSite(): void
    {
        $browser = $this->browser();

        foreach (['https://evil.example.com/', '//evil.example.com', ''] as $return) {
            $add = $browser->request('GET', '/en/puzzle-add?' . http_build_query(['mode' => 'collection', 'move_result' => self::TIME, 'return' => $return]));
            self::assertResponseIsSuccessful();
            self::assertCount(0, $add->filter('[data-testid="adding-for-result"]'), $return);
            self::assertNull($add->filter('form[name="puzzle_add_form"]')->attr('data-turbo-action'), $return);
            self::assertCount(0, $add->filter('[hidden] input[name="form-mode"]'), $return);
        }
    }

    public function testTheOtherDoors(): void
    {
        $browser = $this->browser();

        // The first-try question of a new result; an edit has its own list for it
        $sentence = 'Another puzzle from the same box? Choose that one above, or add it as a new puzzle.';
        $browser->request('GET', '/en/first-try-check?puzzle=' . PuzzleFixture::PUZZLE_500_01);
        self::assertStringContainsString($sentence, (string) $browser->getResponse()->getContent());
        // TIME_07: a second solve of a puzzle that has a first try
        $browser->request('GET', '/en/first-try-check?first_attempt=1&time=' . PuzzleSolvingTimeFixture::TIME_07);
        self::assertStringContainsString('You already have a first try for this puzzle', (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString($sentence, (string) $browser->getResponse()->getContent());

        $tab = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/same-box', server: ['HTTP_TURBO_FRAME' => 'same-box'])->filter('[data-testid="same-box-add-missing"] a');
        self::assertSame('/en/puzzle-add?box_with=' . PuzzleFixture::PUZZLE_500_01, $tab->attr('href'));
        self::assertSame('_top', $tab->attr('data-turbo-frame'));
    }

    private function browser(string $playerId = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true, ean = :ean, search_codes = :codes WHERE id = :id',
            ['ean' => self::EAN, 'codes' => "\ne:" . self::EAN . "\n", 'id' => PuzzleFixture::PUZZLE_500_01],
        );

        return $browser;
    }

    private function add(KernelBrowser $browser, Crawler $page, string $url, string $puzzle = 'Harbour at Dawn'): string
    {
        $photo = tempnam(sys_get_temp_dir(), 'box-photo-');
        self::assertIsString($photo);
        copy(__DIR__ . '/../../public/apple-touch-icon.png', $photo);
        $newPuzzleId = (string) $page->filter('input[name="new_puzzle_id"]')->attr('value');

        $browser->request('POST', $url, [
            'puzzle_add_form' => [
                '_token' => (string) $page->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'collection',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => $puzzle,
                'puzzlePiecesCount' => '500',
                'puzzleEans' => [self::EAN],
                'collection' => '__system_collection__',
            ],
            'time_id' => (string) $page->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => $newPuzzleId,
            'same_box' => '1',
            'box_with' => PuzzleFixture::PUZZLE_500_01,
        ], ['puzzle_add_form' => ['puzzlePhoto' => new UploadedFile($photo, 'box.png', 'image/png', null, true)]]);

        return $newPuzzleId;
    }

    private function save(KernelBrowser $browser, Crawler $page, string $puzzleId): void
    {
        $value = static fn (string $name): string => (string) $page->filter('[name="edit_puzzle_solving_time_form[' . $name . ']"]')->attr('value');

        $browser->request('POST', self::EDIT, [
            'context' => $page->filter('input[name="context"]')->attr('value'),
            'edit_puzzle_solving_time_form' => [
                '_token' => $value('_token'),
                'mode' => 'speed_puzzling',
                'brand' => $value('brand'),
                'puzzle' => $puzzleId,
                'timeHours' => '0', 'timeMinutes' => '30', 'timeSeconds' => '0',
                'finishedAt' => $value('finishedAt'),
                'firstAttempt' => '1',
            ],
        ]);
    }

    private function puzzleOf(string $timeId): string
    {
        $puzzleId = self::getContainer()->get(Connection::class)->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsString($puzzleId);

        return $puzzleId;
    }
}
