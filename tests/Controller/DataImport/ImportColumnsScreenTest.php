<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\DataImport;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ConfirmImportUploaded;
use SpeedPuzzling\Web\Message\BuildImportPuzzles;
use SpeedPuzzling\Web\Message\MatchImportPuzzlesFuzzy;
use SpeedPuzzling\Web\Message\ParseImportSheet;
use SpeedPuzzling\Web\Message\ProposeImportMappings;
use SpeedPuzzling\Web\Message\ReadImportFile;
use SpeedPuzzling\Web\Message\StartImport;
use SpeedPuzzling\Web\MessageHandler\ParseImportSheetHandler;
use SpeedPuzzling\Web\MessageHandler\ProposeImportMappingsHandler;
use SpeedPuzzling\Web\MessageHandler\ReadImportFileHandler;
use SpeedPuzzling\Web\Services\DataImport\ImportFileStorage;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\Services\DataImport\ImportPairingScenario;
use SpeedPuzzling\Web\Tests\Services\SpreadsheetReader\RawXlsx;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\DataImportFileKind;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * docs/features/data-import/columns-screen.md - the "Sheets and columns" screen: every sheet in each of its states,
 * an answer and a changed column saved through the one message and read again, a refused change shown at its field
 * with a 422, another player's import a 404 on every route, and a bounded number of statements. Every file here is
 * made up; the import is built by the real handlers (the worker is played by work(), as in ImportParsingTest).
 */
final class ImportColumnsScreenTest extends WebTestCase
{
    use QueryCountAssertions;
    use ImportPairingScenario;

    private KernelBrowser $browser;
    private Connection $database;
    private MessageBusInterface $bus;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
    }

    public function testTheCheckStepAsksOneQuestionAScreenAndThenSaysEachSheetInOneSentence(): void
    {
        $importId = $this->imported();
        $this->database->executeStatement("UPDATE data_import_sheet SET set_up_failure = 'parse_failed', parsed_version = NULL WHERE import_id = :id AND title = 'Competitions'", ['id' => $importId]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $base = '/en/import/' . $importId;

        // ---- A sheet asks: the step opens on the question - one a screen, the player's own values read each way ----
        $crawler = $this->browser->request('GET', $base . '/columns');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('noindex', (string) $this->browser->getResponse()->getContent());
        $screen = $crawler->filter('[data-testid="import-columns-page"]');
        self::assertSame('question', $screen->attr('data-mode'));
        self::assertSame('Question 1 of 1', self::spaced($screen->filter('[data-testid="import-check-question-of"]')->text()));
        self::assertSame('Sheet “2023”', self::spaced($screen->filter('[data-testid="import-check-question-sheet"]')->text()));
        self::assertSame('How should we read the times in “Time”?', self::spaced($screen->filter('[data-testid="import-check-question-title"]')->text()));
        self::assertSame(
            [
                ['minutes_seconds', 'Minutes and seconds 45:10 → 0:45:10 52:31 → 0:52:31'],
                ['hours_minutes', 'Hours and minutes 45:10 → 45:10:00 52:31 → 52:31:00'],
            ],
            $screen->filter('[data-testid="import-check-answer"]')->each(static fn (Crawler $answer): array => [$answer->attr('data-value'), self::spaced($answer->text())]),
        );
        // An answer is a button of the sheet's own form: nothing is preselected, and the screen has no other primary
        self::assertCount(2, $screen->filter('form[action="' . $base . '/sheets/' . $this->sheetId($importId, '2023') . '"] button[type="submit"][name="answers[duration_shape.two_part_text]"]'));
        self::assertCount(0, $screen->filter('input[type="radio"], .btn-primary'));
        self::assertSame('This decides 2 rows.', self::spaced($screen->filter('[data-testid="import-check-decides"]')->text()));
        self::assertStringContainsString('These rows depend on one question about your file.', $screen->filter('[data-testid="import-explain-wait"]')->text());
        self::assertStringContainsString('Everything is saved as you go', $crawler->filter('[data-testid="import-flow-saved"]')->text());
        self::assertSame($base . '/add', $crawler->filter('[data-testid="import-flow-add-ready"] a')->attr('href'));
        // "Later" leaves the last question for the summary - the address holds a number, nothing of the file
        self::assertSame($base . '/columns?summary=1', $screen->filter('[data-testid="import-check-later"]')->attr('href'));

        // ---- The summary: ONE sentence a sheet - what needs a look first, then the file's order ----
        $crawler = $this->browser->request('GET', $base . '/columns?summary=1');
        self::assertResponseIsSuccessful();
        $screen = $crawler->filter('[data-testid="import-columns-page"]');
        self::assertSame('summary', $screen->attr('data-mode'));
        self::assertSame('This is how we read your file', self::spaced($screen->filter('h1')->text()));
        self::assertSame(
            [
                ['“Competitions”', 'check', 'failed', 'Something went wrong on our side with this sheet. Nothing is lost.'],
                ['“2023”', 'check', 'waiting', '2 solo results'],
                ['“Puzzle List”', 'ok', 'parsed', 'A list the other sheets look puzzles up in - not imported itself'],
                ['“Results”', 'ok', 'parsed', '6 solo results'],
            ],
            $screen->filter('[data-testid="check-sheet"]')->each(static fn (Crawler $sheet): array => [
                self::spaced($sheet->filter('[data-testid="check-sheet-title"]')->text()),
                $sheet->attr('data-mark'),
                $sheet->attr('data-sheet-state'),
                self::spaced($sheet->filter('[data-testid="check-sheet-line"]')->text()),
            ]),
        );
        // What the columns were recognised as, in one muted line - every column itself is behind "Change"
        $results = $screen->filter('[data-testid="check-sheet"]')->eq(3);
        self::assertSame('Puzzle name, Solved on, Solving time, Attempt number', self::spaced($results->filter('[data-testid="check-sheet-fields"]')->text()));
        self::assertSame($base . '/sheets/' . $this->sheetId($importId, 'Results'), $results->filter('[data-testid="check-sheet-change"]')->attr('href'));
        self::assertCount(0, $screen->filter('[data-testid="import-column-picker"], [data-testid="sheet-card-kind"], select'));
        // The sheet that asks says so, and leads to its question
        $asking = $screen->filter('[data-testid="check-sheet"]')->eq(1);
        self::assertSame('1 question waits for you.', self::spaced($asking->filter('[data-testid="check-sheet-questions"]')->text()));
        self::assertSame($base . '/columns', $asking->filter('[data-testid="check-sheet-answer"]')->attr('href'));
        // The sheets that are not puzzles: one folded line
        $notImported = $screen->filter('[data-testid="check-not-imported"]');
        self::assertSame('1', $notImported->attr('data-sheets'));
        self::assertSame('“Stats” Not puzzles - not imported.', self::spaced($notImported->filter('summary')->text()));
        self::assertSame($base . '/sheets/' . $this->sheetId($importId, 'Stats'), $notImported->filter('[data-testid="check-not-imported-open"]')->attr('href'));
        self::assertSame('It does hold puzzles', self::spaced($notImported->filter('[data-testid="check-not-imported-open"]')->text()));
        // The other half of the step, and ONE primary: the question that still waits
        self::assertSame($base . '/to-fix', $screen->filter('[data-testid="import-check-rows"] a')->attr('href'));
        self::assertSame(['Answer 1 question'], $screen->filter('.btn-primary')->each(static fn (Crawler $button): string => self::spaced($button->text())));
        self::assertSame($base . '?after=check', $screen->filter('[data-testid="import-flow-continue"]')->attr('href'));
        self::assertSame(['9', '1', '2', '1'], [
            $screen->filter('[data-testid="import-check-sheets"]')->attr('data-ready'),
            $screen->filter('[data-testid="import-check-sheets"]')->attr('data-look'),
            $screen->filter('[data-testid="import-check-sheets"]')->attr('data-waiting'),
            $screen->filter('[data-testid="import-check-sheets"]')->attr('data-left-out'),
        ]);

        // Nothing happens by itself any more: the live line is there for the script, hidden
        self::assertSame('false', $crawler->filter('[data-testid="import-setup-live"]')->attr('data-data-import-setup-working-value'));
        self::assertNotNull($crawler->filter('[data-testid="import-setup-live"]')->attr('hidden'));

        // ---- A tap on an answer saves it and comes back to the step: no question is left, so the summary ----
        $question = $this->browser->request('GET', $base . '/columns');
        $this->browser->request('POST', $base . '/sheets/' . $this->sheetId($importId, '2023'), [
            '_token' => $this->token($question),
            'version' => '1',
            'back' => 'check',
            'q' => '0',
            'answers' => ['duration_shape.two_part_text' => 'minutes_seconds'],
        ]);
        self::assertResponseRedirects($base . '/columns');
        $this->work();
        $crawler = $this->browser->request('GET', $base . '/columns');
        $screen = $crawler->filter('[data-testid="import-columns-page"]');
        self::assertSame('summary', $screen->attr('data-mode'));
        self::assertSame('2 solo results', self::spaced($screen->filter('[data-testid="check-sheet"][data-mark="ok"]')->last()->filter('[data-testid="check-sheet-line"]')->text()));
        // How its times are read is said for the file - whoever settled it
        self::assertStringContainsString('Minutes and seconds', self::spaced($screen->filter('[data-testid="import-check-readings"]')->text()));
        // One sheet still needs a look (our fault): the primary says it is left for later
        self::assertSame(['Continue - I\'ll look at “Competitions” later'], $screen->filter('.btn-primary')->each(static fn (Crawler $button): string => self::spaced($button->text())));
        self::assertCount(0, $crawler->filter('[data-testid="import-soon"]'));
        self::assertStringNotContainsString('arrives soon', (string) $this->browser->getResponse()->getContent());
    }

    public function testASeveralQuestionsAreAskedAcrossSheetsTheSheetWithTheMostRowsFirstAndLaterSkipsOne(): void
    {
        $text = RawXlsx::inline(...);
        // (headers of their own: two sheets with the same headers would share one answer)
        $ambiguous = static fn (int $rows): array => [1 => [$text($rows > 2 ? 'Puzzle' : 'Title'), $text('Pieces'), $text($rows > 2 ? 'Time' : 'Duration')]] + array_combine(
            range(2, $rows + 1),
            array_map(static fn (int $row): array => [$text('Invented puzzle ' . $row), RawXlsx::n('500'), $text(sprintf('%d:1%d', 40 + $row, $row % 10))], range(2, $rows + 1)),
        );
        // The smaller sheet stands first in the file - the bigger one is asked about first
        $importId = $this->imported(sheets: ['Small' => $ambiguous(2), 'Big' => $ambiguous(4)]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $base = '/en/import/' . $importId;

        $first = $this->browser->request('GET', $base . '/columns')->filter('[data-testid="import-columns-page"]');
        self::assertSame(['Question 1 of 2', 'Sheet “Big”', 'This decides 4 rows.'], [
            self::spaced($first->filter('[data-testid="import-check-question-of"]')->text()),
            self::spaced($first->filter('[data-testid="import-check-question-sheet"]')->text()),
            self::spaced($first->filter('[data-testid="import-check-decides"]')->text()),
        ]);
        self::assertSame($base . '/columns?q=1', $first->filter('[data-testid="import-check-later"]')->attr('href'));

        // "Later": the second question - and after the last one, the summary
        $second = $this->browser->request('GET', $base . '/columns?q=1')->filter('[data-testid="import-columns-page"]');
        self::assertSame(['Question 2 of 2', 'Sheet “Small”'], [
            self::spaced($second->filter('[data-testid="import-check-question-of"]')->text()),
            self::spaced($second->filter('[data-testid="import-check-question-sheet"]')->text()),
        ]);
        self::assertSame($base . '/columns?summary=1', $second->filter('[data-testid="import-check-later"]')->attr('href'));
        self::assertSame('summary', $this->browser->request('GET', $base . '/columns?q=2')->filter('[data-testid="import-columns-page"]')->attr('data-mode'));

        // The second one answered while the first was left: back at the place it was asked at - where nothing stands
        // any more, so the summary, which still names the question that waits
        $this->browser->request('POST', $base . '/sheets/' . $this->sheetId($importId, 'Small'), [
            '_token' => (string) $second->filter('input[name="_token"]')->attr('value'),
            'version' => '1',
            'back' => 'check',
            'q' => '1',
            'answers' => ['duration_shape.two_part_text' => 'minutes_seconds'],
        ]);
        self::assertResponseRedirects($base . '/columns?q=1');
        $this->work();
        $summary = $this->browser->followRedirect()->filter('[data-testid="import-columns-page"]');
        self::assertSame('summary', $summary->attr('data-mode'));
        self::assertSame(['Answer 1 question'], $summary->filter('.btn-primary')->each(static fn (Crawler $button): string => self::spaced($button->text())));
        self::assertSame('Question 1 of 1', self::spaced($this->browser->request('GET', $base . '/columns')->filter('[data-testid="import-check-question-of"]')->text()));

        // What the step reads does not grow with the questions: a question's screen reads the import, its sheets and
        // the one sheet that asks (3); the summary the import, its sheets, the live line's start and the number of
        // column set-ups the player has (4)
        $counts = [];

        foreach (['question' => '/columns', 'summary' => '/columns?summary=1'] as $name => $path) {
            $this->browser->request('GET', $base . $path);
            $this->startCountingQueries($this->browser);
            $this->browser->request('GET', $base . $path);
            self::assertResponseIsSuccessful();
            $counts[$name] = $this->queryCount($this->browser);
        }

        self::assertSame($counts['summary'] - 1, $counts['question']);

        // Somebody else's import is not found - whatever the address asks for
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['/columns', '/columns?q=1', '/columns?summary=1'] as $path) {
            $this->browser->request('GET', $base . $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testTheStepIsPassedByItselfWhenNothingNeedsThePlayerAndASheetWeAreNotSureAboutIsMarked(): void
    {
        $importId = $this->imported();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $base = '/en/import/' . $importId;
        $question = $this->browser->request('GET', $base . '/columns');
        $this->browser->request('POST', $base . '/sheets/' . $this->sheetId($importId, '2023'), ['_token' => $this->token($question), 'version' => '1', 'back' => 'check', 'answers' => ['duration_shape.two_part_text' => 'minutes_seconds']]);
        $this->work();
        // The one row that could not be read is not imported
        $this->database->executeStatement("UPDATE data_import_sheet SET rows_need_look = 0 WHERE import_id = :id", ['id' => $importId]);

        // Everything is certain: step 2 is ticked on "Where you are", and its own screen has ONE primary
        $detail = $this->browser->request('GET', $base);
        $check = $detail->filter('[data-testid="import-flow-line"][data-step="check"]');
        self::assertSame('done', $check->attr('data-state'));
        self::assertStringContainsString('Read as you would expect.', self::spaced($check->text()));
        self::assertCount(0, $detail->filter('[data-testid="import-flow-primary"][href="' . $base . '/columns"]'));
        $summary = $this->browser->request('GET', $base . '/columns')->filter('[data-testid="import-columns-page"]');
        self::assertSame(['Looks right - continue'], $summary->filter('.btn-primary')->each(static fn (Crawler $button): string => self::spaced($button->text())));
        self::assertCount(0, $summary->filter('[data-mark="check"]'));

        // A sheet whose kind we only guessed, and one with a column we are not sure about: "!" and first - the step is
        // not passed by itself any more, though it never becomes the one thing "Where you are" asks for
        $this->database->executeStatement("UPDATE data_import_sheet SET mapping = jsonb_set(mapping, '{kindCertainty}', '\"probable\"') WHERE import_id = :id AND title = 'Stats'", ['id' => $importId]);
        $this->database->executeStatement("UPDATE data_import_sheet SET mapping = jsonb_set(mapping, '{columns,3,certainty}', '\"probable\"') WHERE import_id = :id AND title = 'Results'", ['id' => $importId]);
        $summary = $this->browser->request('GET', $base . '/columns')->filter('[data-testid="import-columns-page"]');
        self::assertSame(
            [
                ['“Results”', 'check', '5 solo results', 'Have a look'],
                ['“Stats”', 'check', '2 rows - we are not sure what this sheet is.', 'Tell us'],
            ],
            $summary->filter('[data-testid="check-sheet"][data-mark="check"]')->each(static fn (Crawler $sheet): array => [
                self::spaced($sheet->filter('[data-testid="check-sheet-title"]')->text()),
                $sheet->attr('data-mark'),
                self::spaced($sheet->filter('[data-testid="check-sheet-line"]')->text()),
                self::spaced($sheet->filter('[data-testid="check-sheet-look"]')->text()),
            ]),
        );
        self::assertSame('Please check 1 column.', self::spaced($summary->filter('[data-testid="check-sheet-columns"]')->text()));
        self::assertCount(0, $summary->filter('[data-testid="check-not-imported"]'), 'the sheet we are not sure about is not folded away');
        self::assertSame(['Continue - I\'ll look at them later'], $summary->filter('.btn-primary')->each(static fn (Crawler $button): string => self::spaced($button->text())));

        $detail = $this->browser->request('GET', $base);
        $check = $detail->filter('[data-testid="import-flow-line"][data-step="check"]');
        self::assertSame('open', $check->attr('data-state'));
        self::assertStringContainsString('We are not sure about 2 sheets - have a look.', self::spaced($check->text()));
        self::assertCount(0, $detail->filter('[data-testid="import-flow-primary"][href="' . $base . '/columns"]'));
    }

    public function testTheImportsOwnPageSaysWhatTheCheckStepWaitsFor(): void
    {
        $importId = $this->imported();
        $this->database->executeStatement("UPDATE data_import_sheet SET set_up_failure = 'parse_failed', parsed_version = NULL WHERE import_id = :id AND title = 'Competitions'", ['id' => $importId]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        // The import's own page says the same and leads here
        $detail = $this->browser->request('GET', '/en/import/' . $importId);
        $check = $detail->filter('[data-testid="import-flow-line"][data-step="check"]');
        self::assertSame('open', $check->attr('data-state'));
        self::assertStringContainsString('1 row we could not read', self::spaced($check->text()));
        self::assertStringContainsString('about your file', self::spaced($check->text()));
        self::assertSame('/en/import/' . $importId . '/columns', $check->filter('a')->attr('href'));
        self::assertSame('/en/import/' . $importId . '/columns', $detail->filter('[data-testid="import-flow-primary"]')->attr('href'));
        self::assertCount(0, $detail->filter('[data-testid="import-soon"]'));
        self::assertStringNotContainsString('arrives soon', (string) $this->browser->getResponse()->getContent());
    }

    public function testTheImportsPageSaysWhereThePairingOfItsPuzzlesStands(): void
    {
        $importId = $this->imported();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        // Nothing is said before the import's puzzles are built
        self::assertSame('working', $this->browser->request('GET', '/en/import/' . $importId)->filter('[data-testid="import-flow-line"][data-step="puzzles"]')->attr('data-state'));

        // The worker's next jobs: the puzzles of the parsed rows, paired with the catalogue (docs/features/data-import/pairing.md)
        $this->pair($importId);

        // Four puzzles on the list, named by five result rows and owned four times - none of them a catalogue puzzle
        self::assertSame(
            [['name' => 'Circle of Kites', 'brand_text' => 'Ravensburger', 'pieces_count' => 500, 'tier' => 'none', 'choice' => 'undecided']],
            $this->database->fetchAllAssociative("SELECT name, brand_text, pieces_count, tier, choice FROM data_import_puzzle WHERE import_id = :id AND name = 'Circle of Kites'", ['id' => $importId]),
        );
        $puzzles = $this->pairingCount('SELECT COUNT(*) FROM data_import_puzzle WHERE import_id = :id', ['id' => $importId]);
        self::assertGreaterThanOrEqual(4, $puzzles);
        // Every row that is a puzzle names its puzzle, no other row does
        self::assertSame(0, $this->pairingCount(
            "SELECT COUNT(*) FROM data_import_row WHERE import_id = :id AND (import_puzzle_id IS NULL) = (puzzle_key IS NOT NULL AND kind <> 'not_a_puzzle' AND state <> 'left_out')",
            ['id' => $importId],
        ));
        self::assertNotNull($this->database->fetchOne('SELECT paired_at FROM data_import WHERE id = :id', ['id' => $importId]));
        self::assertSame('setting_up', $this->database->fetchOne('SELECT status FROM data_import WHERE id = :id', ['id' => $importId]));

        $detail = $this->browser->request('GET', '/en/import/' . $importId);
        self::assertResponseIsSuccessful();
        $line = self::spaced($detail->filter('[data-testid="import-flow-line"][data-step="puzzles"]')->text());
        self::assertStringContainsString('0 of ' . $puzzles . ' matched.', $line);
        self::assertStringNotContainsString('Still looking', $line);

        // Somebody else's import says nothing to anybody else
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/import/' . $importId);
        self::assertResponseStatusCodeSame(404);
    }

    public function testASheetShowsItsQuestionWithTheSheetsOwnExamplesReadEachWay(): void
    {
        $importId = $this->imported();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $this->sheetId($importId, '2023'));
        self::assertResponseIsSuccessful();

        self::assertSame('waiting', $crawler->filter('[data-testid="sheet-state"]')->attr('data-state'));
        $question = $crawler->filter('[data-testid="import-question"]');
        self::assertCount(1, $question);
        self::assertStringContainsString('How should we read the times in “Time”?', $question->text());
        self::assertSame(['45:10', '52:31'], $question->filter('[data-testid="import-question-example"]')->each(static fn (Crawler $example): string => $example->text()));
        self::assertSame(
            [
                ['minutes_seconds', 'Minutes and seconds 45:10 → 0:45:10 52:31 → 0:52:31'],
                ['hours_minutes', 'Hours and minutes 45:10 → 45:10:00 52:31 → 52:31:00'],
            ],
            $question->filter('[data-testid="import-question-choice"]')->each(static fn (Crawler $choice): array => [$choice->attr('data-value'), self::spaced($choice->text())]),
        );
        // Never chosen for the player
        self::assertCount(0, $question->filter('input[type="radio"][checked]'));

        // Its rows are read already: those the question decides say so - they are not rows that "need a look"
        $rows = $crawler->filter('[data-testid="import-sheet-preview"] [data-testid="parsed-row"]');
        self::assertCount(2, $rows);
        self::assertSame('true', $rows->eq(0)->filter('[data-testid="parsed-row-problem"]')->attr('data-waiting'));
        self::assertStringContainsString('This row waits for your answer', $rows->eq(0)->text());
        self::assertCount(0, $crawler->filter('[data-testid="import-sheet-need-look"]'));
        // The titles stand inside their cards - no legend that sits on a border
        self::assertCount(0, $crawler->filter('legend'));
        self::assertSame('How should we read the times in “Time”?', self::spaced($question->filter('h3')->text()));
    }

    public function testASheetShowsItsColumnsWithSamplesAndTheFirstRowsAsUnderstood(): void
    {
        $importId = $this->imported();
        $sheetId = $this->sheetId($importId, 'Results');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);
        self::assertResponseIsSuccessful();
        self::assertSame('Rows read: 5 · Could not read: 1 · Not imported: 2', self::spaced($crawler->filter('[data-testid="sheet-state"]')->text()));

        // Every column of the table is there once, as a line (sure) or a card (to check), each with a picker
        $columns = $crawler->filter('[data-testid="import-column-line"], [data-testid="import-column-card"]');
        self::assertSame(['1', '2', '3', '4', '5'], $columns->each(static fn (Crawler $column): string => (string) $column->attr('data-column')));
        self::assertCount(5, $crawler->filter('[data-testid="import-column-picker"]'));
        self::assertSame('puzzle_name', $crawler->filter('select[name="columns[1]"] option[selected]')->attr('value'));
        self::assertSame('time', $crawler->filter('select[name="columns[3]"] option[selected]')->attr('value'));
        self::assertStringContainsString('Circle of Kites', $crawler->filter('[data-column="1"] [data-testid="import-column-samples"]')->text());
        self::assertStringContainsString('Puzzle → Puzzle name', self::spaced($crawler->filter('[data-column="1"]')->text()));
        // Where the rest comes from
        self::assertStringContainsString('“Puzzle List”', $crawler->filter('[data-testid="import-sheet-lookup"]')->text());

        // The first rows as understood: the puzzle, what was looked up, the time and the day
        $rows = $crawler->filter('[data-testid="import-sheet-preview"] [data-testid="parsed-row"]');
        self::assertCount(5, $rows);
        self::assertSame('Circle of Kites', trim($rows->eq(0)->filter('[data-testid="parsed-row-name"]')->text()));
        $first = self::spaced($rows->eq(0)->text());
        self::assertStringContainsString('Row 2', $first);
        self::assertStringContainsString('Result Ravensburger · Pieces: 500 · Time: 0:48:13 · Solved: 10 Jan 2026', $first);

        // And the way to the rows that need a look
        self::assertSame('/en/import/' . $importId . '/sheets/' . $sheetId . '/need-a-look', $crawler->filter('[data-testid="import-sheet-need-look"]')->attr('href'));

        $look = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId . '/need-a-look');
        self::assertResponseIsSuccessful();
        $rows = $look->filter('[data-testid="parsed-row"]');
        self::assertCount(1, $rows);
        self::assertSame('7', $rows->attr('data-row'));
        self::assertSame('time_unreadable', $rows->filter('[data-testid="parsed-row-problem"]')->attr('data-code'));
        // The value as the sheet has it, and what is the matter in plain words
        self::assertSame('1:13:??', $rows->filter('[data-testid="parsed-row-problem-value"]')->text());
        self::assertStringContainsString('We could not read a time here.', $rows->text());
        self::assertCount(0, $look->filter('.page-numbers'));
    }

    public function testASheetThatIsNotPuzzlesAndOneWhoseSetUpFailedSayWhatTheyAre(): void
    {
        $importId = $this->imported();
        $failed = $this->sheetId($importId, 'Competitions');
        $this->database->executeStatement("UPDATE data_import_sheet SET set_up_failure = 'parse_failed', parsed_version = NULL WHERE id = :id", ['id' => $failed]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $notPuzzles = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $this->sheetId($importId, 'Stats'));
        self::assertResponseIsSuccessful();
        self::assertSame('left_out', $notPuzzles->filter('[data-testid="sheet-state"]')->attr('data-state'));
        self::assertSame('not_puzzles', $notPuzzles->filter('[data-testid="import-sheet-kind"] input[checked]')->attr('value'));
        // Nothing of it is imported, so no columns are asked about - only what it is can be changed
        self::assertCount(0, $notPuzzles->filter('[data-testid="import-column-picker"]'));
        self::assertCount(1, $notPuzzles->filter('[data-testid="import-sheet-save"]'));

        $page = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $failed);
        self::assertResponseIsSuccessful();
        self::assertSame('failed', $page->filter('[data-testid="sheet-state"]')->attr('data-state'));
        self::assertStringContainsString('Save the sheet once more below', $page->filter('[data-testid="import-sheet-failed-hint"]')->text());
        self::assertCount(0, $page->filter('[data-testid="import-sheet-preview"]'));

        // Saving it starts its set-up over
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $failed, ['_token' => $this->token($page), 'version' => '1']);
        self::assertResponseRedirects('/en/import/' . $importId);
        $this->work();
        self::assertSame('parsed', $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $failed)->filter('[data-testid="sheet-state"]')->attr('data-state'));

        // A sheet the import has not recognised yet has nothing to set up: the list shows it, and gets its card by itself
        $this->database->executeStatement('UPDATE data_import_sheet SET mapping_version = 0, mapping = NULL, parsed_version = NULL WHERE id = :id', ['id' => $failed]);
        $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $failed);
        self::assertResponseRedirects('/en/import/' . $importId . '/columns');
        // (a sheet of the file still asks its question: the summary is one tap further)
        $list = $this->browser->request('GET', '/en/import/' . $importId . '/columns?summary=1');
        self::assertSame('true', $list->filter('[data-testid="import-setup-live"]')->attr('data-data-import-setup-working-value'));
        self::assertCount(1, $list->filter('[data-sheet-state="recognising"]'));
    }

    public function testAnAnswerIsSavedTheSheetIsReadAgainAndTheCountsChange(): void
    {
        $importId = $this->imported();
        $sheetId = $this->sheetId($importId, '2023');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $page = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);

        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, [
            '_token' => $this->token($page),
            'version' => '1',
            'answers' => ['duration_shape.two_part_text' => 'minutes_seconds'],
        ]);
        // Saved: on to "Where you are", which says so and follows the reading live
        self::assertResponseRedirects('/en/import/' . $importId);
        // The worker's turn comes later (the queue of a test is emptied with every request)
        $queued = $this->queued();
        self::assertCount(1, $queued);
        $whereYouAre = $this->browser->followRedirect();
        self::assertStringContainsString('Saved - your rows are being read again.', $whereYouAre->filter('body')->text());
        self::assertSame('true', $whereYouAre->filter('[data-testid="import-setup-live"]')->attr('data-data-import-setup-working-value'));

        // Saved, not read yet: the sheet's page says so, and the progress the live line asks for counts the rows
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);
        self::assertSame('parsing', $crawler->filter('[data-testid="sheet-state"]')->attr('data-state'));
        self::assertCount(0, $crawler->filter('[data-testid="import-question"]'));
        $live = $crawler->filter('[data-testid="import-setup-live"]');
        self::assertSame('true', $live->attr('data-data-import-setup-working-value'));
        self::assertNull($live->attr('hidden'));
        self::assertSame('Reading your rows… %done% of %total%', $live->attr('data-data-import-setup-rows-text-value'));

        $this->browser->request('GET', '/en/import/' . $importId . '/progress');
        $before = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($before);
        // The page carries the revision it shows: a sheet that finishes before the script's first question is seen
        self::assertSame($before['revision'], $live->attr('data-data-import-setup-revision-value'));
        self::assertSame([true, 3, 0], [$before['working'], $before['rowsToParse'], $before['rowsParsed']]);

        $this->handle($queued);

        $this->browser->request('GET', '/en/import/' . $importId . '/progress');
        $after = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($after);
        self::assertSame([false, 0, 0], [$after['working'], $after['rowsToParse'], $after['rowsParsed']]);
        // What makes the page load its live parts again
        self::assertNotSame($before['revision'], $after['revision']);

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);
        self::assertSame('Rows read: 2 · Could not read: 0 · Not imported: 1', self::spaced($crawler->filter('[data-testid="sheet-state"]')->text()));
        self::assertStringContainsString('Time: 0:45:10', $crawler->filter('[data-testid="import-sheet-preview"] [data-testid="parsed-row"]')->eq(0)->text());

        $list = $this->browser->request('GET', '/en/import/' . $importId . '/columns');
        $sheets = $list->filter('[data-testid="import-check-sheets"]');
        self::assertSame(['13', '1', '0', '1'], [$sheets->attr('data-ready'), $sheets->attr('data-look'), $sheets->attr('data-waiting'), $sheets->attr('data-left-out')]);
        self::assertSame('1 row we could not read', self::spaced($list->filter('[data-testid="import-check-rows"]')->text()));
    }

    public function testAQuestionThatDecidesAFewRowsDoesNotHoldBackItsSheet(): void
    {
        // Twenty times nobody can read two ways, and two that can be minutes:seconds or hours:minutes
        $text = RawXlsx::inline(...);
        $rows = [1 => [$text('Puzzle'), $text('Pieces'), $text('Time')], 2 => [$text('Plum Orchard'), RawXlsx::n('500'), $text('45:10')], 3 => [$text('Chalk Cliffs'), RawXlsx::n('500'), $text('52:31')]];

        for ($number = 4; $number <= 23; $number++) {
            $rows[$number] = [$text('Invented puzzle ' . $number), RawXlsx::n('500'), $text(sprintf('1:%02d:%02d', $number, $number + 7))];
        }

        $importId = $this->imported(sheets: ['Log' => $rows]);
        $sheetId = $this->sheetId($importId, 'Log');
        self::assertSame(
            ['rows_understood' => 20, 'rows_need_look' => 0, 'rows_waiting' => 2, 'parsed_version' => 1, 'questions' => 1],
            $this->database->fetchAssociative("SELECT rows_understood, rows_need_look, rows_waiting, parsed_version, jsonb_array_length(mapping -> 'questions') AS questions FROM data_import_sheet WHERE id = :id", ['id' => $sheetId]),
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        // The step asks the question, with the rows it decides - and the summary counts every row of the sheet
        $question = $this->browser->request('GET', '/en/import/' . $importId . '/columns');
        self::assertSame('This decides 2 rows.', self::spaced($question->filter('[data-testid="import-check-decides"]')->text()));
        $list = $this->browser->request('GET', '/en/import/' . $importId . '/columns?summary=1');
        $card = $list->filter('[data-testid="check-sheet"]');
        self::assertSame('parsed', $card->attr('data-sheet-state'));
        self::assertSame('22 solo results', self::spaced($card->filter('[data-testid="check-sheet-line"]')->text()));
        self::assertSame('1 question waits for you.', self::spaced($card->filter('[data-testid="check-sheet-questions"]')->text()));
        self::assertSame(['20', '2'], [$list->filter('[data-testid="import-check-sheets"]')->attr('data-ready'), $list->filter('[data-testid="import-check-sheets"]')->attr('data-waiting')]);

        // The rows that wait are not rows that "need a look"
        $look = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId . '/need-a-look');
        self::assertCount(0, $look->filter('[data-testid="parsed-row"]'));

        // Answered: read again, nothing waits any more
        $page = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);
        self::assertCount(1, $page->filter('[data-testid="import-question"]'));
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['_token' => $this->token($page), 'version' => '1', 'answers' => ['duration_shape.two_part_text' => 'minutes_seconds']]);
        self::assertCount(1, $this->work());
        $list = $this->browser->request('GET', '/en/import/' . $importId . '/columns');
        self::assertSame('summary', $list->filter('[data-testid="import-columns-page"]')->attr('data-mode'));
        self::assertSame(['22', '0'], [$list->filter('[data-testid="import-check-sheets"]')->attr('data-ready'), $list->filter('[data-testid="import-check-sheets"]')->attr('data-waiting')]);
        self::assertCount(0, $list->filter('[data-testid="check-sheet-questions"]'));
    }

    public function testAChangedColumnAndAOneTapKindAreSavedAsThePlayersWord(): void
    {
        $importId = $this->imported();
        $sheetId = $this->sheetId($importId, 'Results');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $page = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);

        // "Notes" becomes the public comment; everything else is sent as the page had it
        $form = ['_token' => $this->token($page), 'version' => '1', 'columns' => []];

        foreach ($page->filter('[data-testid="import-column-picker"]') as $select) {
            $column = (new Crawler($select))->closest('[data-column]')?->attr('data-column');
            $form['columns'][(string) $column] = (string) (new Crawler($select))->filter('option[selected]')->attr('value');
        }

        $form['columns']['5'] = 'public_comment';
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, $form);
        self::assertResponseRedirects('/en/import/' . $importId);
        $this->work();

        $mapping = $this->mapping($sheetId);
        self::assertSame(['public_comment', 'certain', 'player'], [$mapping['columns'][4]['field'], $mapping['columns'][4]['certainty'], $mapping['columns'][4]['reason']]);
        // A column the player left alone keeps what we knew of it
        self::assertSame(['time', 'header_and_values'], [$mapping['columns'][2]['field'], $mapping['columns'][2]['reason']]);
        self::assertSame(2, $this->database->fetchOne('SELECT parsed_version FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]));
        self::assertSame('typed twice', $this->database->fetchOne("SELECT parsed ->> 'comment' FROM data_import_row WHERE sheet_id = :id AND row_number = 5", ['id' => $sheetId]));

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);
        self::assertStringContainsString('Notes → Public comment', self::spaced($crawler->filter('[data-testid="import-column-line"][data-column="5"]')->text()));

        // "Competitions" is not puzzles after all: said on its own page ("Change"), and the summary folds it away
        $competitions = $this->sheetId($importId, 'Competitions');
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $competitions, ['_token' => $this->token($page), 'version' => '1', 'back' => 'list', 'kind' => 'not_puzzles']);
        self::assertResponseRedirects('/en/import/' . $importId . '/columns');
        $this->work();

        $list = $this->browser->request('GET', '/en/import/' . $importId . '/columns?summary=1');
        self::assertSame('2', $list->filter('[data-testid="check-not-imported"]')->attr('data-sheets'));
        self::assertSame('“Competitions”, “Stats” Not puzzles - not imported.', self::spaced($list->filter('[data-testid="check-not-imported"] summary')->text()));
        self::assertSame('2', $list->filter('[data-testid="import-check-sheets"]')->attr('data-left-out'));
    }

    public function testARefusedChangeIsShownAtItsFieldWithA422AndChangesNothing(): void
    {
        $importId = $this->imported();
        $sheetId = $this->sheetId($importId, 'Results');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $token = $this->token($this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId));
        $version = fn (): mixed => $this->database->fetchOne('SELECT mapping_version FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]);

        // Two columns can not both be the time: said at the column the player changed, their choice kept
        $crawler = $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['_token' => $token, 'version' => '1', 'columns' => ['5' => 'time']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('nothing was saved yet', $crawler->filter('[data-testid="import-sheet-error"]')->text());
        $column = $crawler->filter('[data-column="5"]');
        // ... naming the other one of the two
        self::assertStringContainsString('“Time” is already this', $column->filter('[data-testid="import-column-error"]')->text());
        self::assertSame('time', $column->filter('select option[selected]')->attr('value'));
        self::assertCount(1, $crawler->filter('[data-testid="import-column-error"]'));
        self::assertSame(1, $version());

        // Something the page never offers: refused by the handler's own check, in plain words
        $crawler = $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['_token' => $token, 'version' => '1', 'answers' => ['year' => '1999']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('We could not save this, so nothing was changed', $crawler->filter('[data-testid="import-sheet-error"]')->text());
        $crawler = $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['_token' => $token, 'version' => '1', 'columns' => ['5' => 'no_such_field']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Please choose one of the listed fields', $crawler->filter('[data-testid="import-column-error"]')->text());
        self::assertSame(1, $version());
        self::assertSame([], $this->queued());

        // "A column says it for each row" on a sheet without such a column - the page never offers it
        $crawler = $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['_token' => $token, 'version' => '1', 'row_meaning' => 'by_column']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('We could not save this, so nothing was changed', $crawler->filter('[data-testid="import-sheet-error"]')->text());
        self::assertSame(1, $version());

        // A save that changes nothing reads nothing again
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['_token' => $token, 'version' => '1', 'kind' => 'results', 'row_meaning' => 'result', 'solving_type' => '', 'columns' => ['3' => 'time']]);
        // The sheet is fine as it is: on to "Where you are" all the same
        self::assertResponseRedirects('/en/import/' . $importId);
        self::assertSame([], $this->queued());
        self::assertStringContainsString('Nothing was changed', (string) $this->browser->followRedirect()->filter('body')->text());
        self::assertSame(1, $version());

        // A page that is out of date (the sheet was changed in another tab): the sheet as it stands, with a notice
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['_token' => $token, 'version' => '7', 'columns' => ['5' => 'public_comment']]);
        self::assertResponseRedirects('/en/import/' . $importId . '/sheets/' . $sheetId);
        self::assertStringContainsString('This sheet was changed in the meantime', (string) $this->browser->followRedirect()->filter('body')->text());
        self::assertSame(1, $version());

        // Without the form's token nothing is taken
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['version' => '1', 'kind' => 'not_puzzles']);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, ['_token' => 'made-up', 'version' => '1', 'kind' => 'not_puzzles']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $version());
    }

    public function testAnEmptyColumnStartsFoldedAndDontImportIsNeverAnError(): void
    {
        $text = RawXlsx::inline(...);
        $time = static fn (int $seconds): string => RawXlsx::n((string) ($seconds / 86400), 1);
        // Column C has no header and nothing in its first rows (a stray value far below); D and E are columns
        // nobody can make anything of
        $rows = [1 => [$text('Puzzle'), $text('Time'), null, $text('Mood'), $text('Weather')]];

        foreach (range(2, 20) as $row) {
            $rows[$row] = [$text('Puzzle ' . $row), $time(2000 + $row), $row === 20 ? $text('x') : null, $text('calm'), $text('rain')];
        }

        $importId = $this->imported(sheets: ['Results' => $rows]);
        $sheetId = $this->sheetId($importId, 'Results');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $page = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);

        // Nothing to check in the empty one: one line, "Import it" unfolds it
        $empty = $page->filter('[data-testid="import-column-card"][data-column="3"]');
        self::assertSame('true', $empty->attr('data-folded'));
        self::assertNull($empty->filter('[data-testid="import-column-folded"]')->attr('hidden'));
        self::assertSame('Will not be imported', self::spaced($empty->filter('[data-testid="import-column-folded"]')->text()));
        self::assertNull($empty->filter('[data-testid="import-column-include"]')->attr('hidden'));
        self::assertNotNull($empty->filter('[data-testid="import-column-skip"]')->attr('hidden'));
        // ... and its picker is still the form's field
        self::assertSame('', $empty->filter('select[name="columns[3]"] option[selected]')->attr('value'));

        // A column with values stays open, with its "Skip" at hand
        $mood = $page->filter('[data-testid="import-column-card"][data-column="4"]');
        self::assertSame('false', $mood->attr('data-folded'));
        self::assertNull($mood->filter('[data-testid="import-column-skip"]')->attr('hidden'));
        self::assertSame('Skip', self::spaced($mood->filter('[data-testid="import-column-skip"]')->text()));

        // Several columns on "Don't import" at once: saved, no error
        $this->browser->request('POST', '/en/import/' . $importId . '/sheets/' . $sheetId, [
            '_token' => $this->token($page),
            'version' => '1',
            'columns' => ['1' => 'puzzle_name', '2' => 'time', '3' => '', '4' => '', '5' => ''],
        ]);
        self::assertResponseRedirects('/en/import/' . $importId);
    }

    public function testAColumnThatIsNewInAKnownExportIsAskedAboutOnceAndWeAreTold(): void
    {
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);
        $text = RawXlsx::inline(...);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        // Skipped once, imported as a field of the player's once
        foreach (['' => [], 'ready:private_notes' => ['calm', 'stormy']] as $said => $notes) {
            $logs->clear();
            // (Another file each time: the very same one is not read twice)
            $importId = $this->imported(sheets: ['Results' => [
                1 => array_map($text, ['ID', 'Name', 'Folder', 'Brand', 'Piece count', 'Mood']),
                2 => array_map($text, ['1', 'Invented Harbour' . $said, 'Waiting list', 'Trefl', '500', 'calm']),
                3 => array_map($text, ['2', 'Made-up Meadow', 'Waiting list', 'Trefl', '500', 'stormy']),
            ]]);
            $sheetId = $this->sheetId($importId, 'Results');
            $base = '/en/import/' . $importId;

            // We hear of it by the number of the column - the header can be the player's own words
            $told = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => $record->message === 'An export we know has a column we do not know'));
            self::assertSame([['import_id' => $importId, 'sheet_id' => $sheetId, 'layout' => 'puzzle_tracker_folders', 'columns' => [6]]], array_map(static fn (LogRecord $record): array => $record->context, $told));

            $sheet = $this->browser->request('GET', $base . '/columns?summary=1')->filter('[data-testid="check-sheet"]');
            self::assertSame('Please check 1 column.', self::spaced($sheet->filter('[data-testid="check-sheet-columns"]')->text()));
            // Never "its columns need no setting up" beside it
            self::assertCount(0, $sheet->filter('[data-testid="check-sheet-known"]'));

            $page = $this->browser->request('GET', $base . '/sheets/' . $sheetId);
            self::assertCount(0, $page->filter('[data-testid="import-sheet-known-export"]'));
            $card = $page->filter('[data-testid="import-column-card"]');
            self::assertSame(['6'], $card->each(static fn (Crawler $column): null|string => $column->attr('data-column')));
            self::assertStringContainsString('calm', $card->filter('[data-testid="import-column-samples"]')->text());

            $this->browser->request('POST', $base . '/sheets/' . $sheetId, ['_token' => $this->token($page), 'version' => '1', 'columns' => ['6' => $said]]);
            self::assertResponseRedirects($base);
            $this->work();

            // Answered: the step is passed, and the file is one we know again
            self::assertSame(['certain', 'player'], [$this->mapping($sheetId)['columns'][5]['certainty'], $this->mapping($sheetId)['columns'][5]['reason']]);
            $sheet = $this->browser->request('GET', $base . '/columns?summary=1')->filter('[data-testid="check-sheet"]');
            self::assertSame('ok', $sheet->attr('data-mark'));
            self::assertCount(1, $sheet->filter('[data-testid="check-sheet-known"]'));
            self::assertSame($notes, $this->database->fetchFirstColumn(
                "SELECT parsed -> 'custom' ->> 'private_notes' FROM data_import_row WHERE import_id = :id AND parsed -> 'custom' ->> 'private_notes' IS NOT NULL ORDER BY row_number",
                ['id' => $importId],
            ));

            $this->database->executeStatement('DELETE FROM import_layout WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        }
    }

    public function testAnotherPlayersImportIsNotFoundOnEveryRoute(): void
    {
        $importId = $this->imported();
        $sheetId = $this->sheetId($importId, 'Results');
        $othersImport = $this->imported(PlayerFixture::PLAYER_WITH_STRIPE);
        $othersSheet = $this->sheetId($othersImport, 'Results');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $token = $this->token($this->browser->request('GET', '/en/import/' . $othersImport . '/columns'));

        foreach (['/columns', '/sheets/' . $sheetId, '/sheets/' . $sheetId . '/need-a-look', '/sheets/' . $othersSheet, '/sheets/' . $othersSheet . '/need-a-look'] as $path) {
            // Somebody else's import - and somebody else's import with a sheet of one's own
            $this->browser->request('GET', '/en/import/' . $importId . $path);
            self::assertResponseStatusCodeSame(404, $path);
        }

        // One's own import with a sheet of somebody else's
        $this->browser->request('GET', '/en/import/' . $othersImport . '/sheets/' . $sheetId);
        self::assertResponseStatusCodeSame(404);

        foreach ([[$importId, $sheetId], [$othersImport, $sheetId], [$importId, $othersSheet]] as [$import, $sheet]) {
            $this->browser->request('POST', '/en/import/' . $import . '/sheets/' . $sheet, ['_token' => $token, 'version' => '1', 'kind' => 'not_puzzles']);
            self::assertResponseStatusCodeSame(404);
        }

        self::assertSame(1, $this->database->fetchOne('SELECT mapping_version FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]));
        self::assertSame([], $this->queued());

        // Signed out: the sign-in page, never the import
        $this->browser->restart();
        $this->browser->request('GET', '/en/import/' . $importId . '/columns');
        self::assertResponseRedirects();
    }

    public function testRowsThatNeedALookComeFiftyAPageAndThePagesCostTheSameWhateverTheSheetHolds(): void
    {
        // A results sheet of 330 rows; every third one has a time nobody can read - 110 rows that need a look
        $rows = [1 => [RawXlsx::inline('Puzzle'), RawXlsx::inline('Pieces'), RawXlsx::inline('Date'), RawXlsx::inline('Time')]];

        for ($number = 2; $number <= 331; $number++) {
            $rows[$number] = [
                RawXlsx::inline('Invented puzzle ' . $number),
                RawXlsx::n('500'),
                RawXlsx::inline('2026-01-' . str_pad((string) ($number % 28 + 1), 2, '0', STR_PAD_LEFT)),
                RawXlsx::inline($number % 3 === 0 ? 'about an hour <b>' . $number . '</b>' : sprintf('1:%02d:%02d', $number % 60, 1 + $number % 59)),
            ];
        }

        $importId = $this->imported(sheets: ['Log' => $rows]);
        $sheetId = $this->sheetId($importId, 'Log');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $first = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId . '/need-a-look');
        self::assertResponseIsSuccessful();
        self::assertCount(50, $first->filter('[data-testid="parsed-row"]'));
        self::assertSame('Page 1 of 3', trim($first->filter('.page-numbers-here')->text()));
        self::assertCount(0, $first->filter('.page-numbers [rel="prev"]'));
        // A cell's value is text on the page - never markup, never part of an address
        self::assertSame('about an hour <b>3</b>', $first->filter('[data-testid="parsed-row-problem-value"]')->eq(0)->text());
        self::assertStringNotContainsString('<b>3</b>', (string) $this->browser->getResponse()->getContent());
        self::assertSame('/en/import/' . $importId . '/sheets/' . $sheetId . '/need-a-look?page=2', $first->filter('.page-numbers [rel="next"]')->attr('href'));

        $last = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId . '/need-a-look?page=3');
        self::assertCount(10, $last->filter('[data-testid="parsed-row"]'));
        self::assertSame('330', $last->filter('[data-testid="parsed-row"]')->last()->attr('data-row'));
        // A page past the end is the last one
        self::assertCount(10, $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId . '/need-a-look?page=99')->filter('[data-testid="parsed-row"]'));

        // The budgets: the same for 330 rows on one sheet as for a handful on five
        $small = $this->imported(PlayerFixture::PLAYER_WITH_STRIPE);
        $budgets = [];

        foreach ([[PlayerFixture::PLAYER_REGULAR, $importId, $sheetId], [PlayerFixture::PLAYER_WITH_STRIPE, $small, $this->sheetId($small, 'Results')]] as [$player, $import, $sheet]) {
            TestingLogin::asPlayer($this->browser, $player);

            foreach (['columns' => '/columns?summary=1', 'sheet' => '/sheets/' . $sheet, 'rows' => '/sheets/' . $sheet . '/need-a-look'] as $name => $path) {
                $this->browser->request('GET', '/en/import/' . $import . $path);
                $this->startCountingQueries($this->browser);
                $this->browser->request('GET', '/en/import/' . $import . $path);
                self::assertResponseIsSuccessful();
                $budgets[$name][] = $this->queryCount($this->browser);
            }
        }

        foreach ($budgets as $name => [$large, $few]) {
            self::assertSame($few, $large, $name . ': the number of statements must not grow with rows or sheets');
        }

        // What the screen itself reads, on top of what every signed-in page loads: the import, its sheets, the
        // revision the live line starts from and how many layouts the player saved (4); the sheet, a dozen first
        // rows, the first rows as understood, the import and the revision (5); the sheet, a page of rows and the
        // import (3)
        $signedIn = $budgets['columns'][0] - 4;
        self::assertLessThanOrEqual(8, $signedIn, 'what every signed-in page loads');
        self::assertSame([$signedIn + 5, $signedIn + 3], [$budgets['sheet'][0], $budgets['rows'][0]]);
    }

    /**
     * An import read, recognised and parsed by the real handlers: the training workbook of ImportParsingTest (a
     * puzzle list, results that name the puzzle only, the same result on a second sheet, statistics, and a sheet
     * whose times nothing settles) - or the sheets given. Every puzzle is invented.
     *
     * @param null|array<string, array<int, list<null|string>>> $sheets title => row number => cells from column A
     */
    private function imported(string $playerId = PlayerFixture::PLAYER_REGULAR, null|array $sheets = null): string
    {
        $text = RawXlsx::inline(...);
        $number = static fn (int $value): string => RawXlsx::n((string) $value);
        $time = static fn (int $seconds): string => RawXlsx::n((string) ($seconds / 86400), 1);
        $date = static fn (string $day): string => RawXlsx::n((string) (intdiv((int) (new \DateTimeImmutable($day . ' UTC'))->format('U'), 86400) + 25569), 2);

        $sheets ??= [
            'Puzzle List' => [
                1 => [$text('Puzzle'), $text('Brand'), $text('Pieces')],
                2 => [$text('Circle of Kites'), $text('Ravensburger'), $number(500)],
                3 => [$text('Glass Marbles'), $text('Jumbo'), $number(500)],
                4 => [$text('Tea House'), $text('Trefl'), $number(500)],
                5 => [$text('Marble Run'), $text('Ravensburger'), $number(500)],
            ],
            'Results' => [
                1 => [$text('Puzzle'), $text('Date'), $text('Time'), $text('Attempt'), $text('Notes')],
                2 => [$text('Circle of Kites'), $date('2026-01-10'), $time(2893), $number(1)],
                3 => [$text('Glass Marbles'), $date('2026-02-08'), $time(2750), $number(3)],
                4 => [$text('Glass Marbles'), $date('2026-02-08'), $time(2750), $number(4)],
                5 => [$text('Tea House'), $date('2026-02-01'), $time(2411), null, $text('typed twice')],
                6 => [$text('Tea House'), $date('2026-02-01'), $time(2411), null, $text('typed twice')],
                7 => [$text('Marble Run'), $date('2026-02-15'), $text('1:13:??'), $number(1)],
                8 => [$text('Marble Run')],
            ],
            'Competitions' => [
                1 => [$text('Puzzle'), $text('Date'), $text('Time')],
                2 => [$text('Circle of Kites'), $date('2026-01-10'), $time(2893)],
                3 => [$text('Tea House'), $date('2026-03-07'), $time(2380)],
            ],
            'Stats' => [
                1 => [$text('Month'), $text('Hours')],
                2 => [$text('January'), $number(4)],
            ],
            '2023' => [
                1 => [$text('Puzzle'), $text('Pieces'), $text('Time')],
                2 => [$text('Plum Orchard'), $number(500), $text('45:10')],
                3 => [$text('Chalk Cliffs'), $number(500), $text('52:31')],
            ],
        ];

        $workbook = (new RawXlsx())->styles(['[h]:mm:ss', 'yyyy-mm-dd']);

        foreach ($sheets as $title => $rows) {
            $cells = [];

            foreach ($rows as $rowNumber => $row) {
                foreach ($row as $index => $cell) {
                    if ($cell !== null) {
                        $cells[$rowNumber][['A', 'B', 'C', 'D', 'E', 'F'][$index]] = $cell;
                    }
                }
            }

            $workbook->sheet((string) $title, RawXlsx::worksheet($cells));
        }

        $path = tempnam(sys_get_temp_dir(), 'msp-import-test');
        assert($path !== false);
        $workbook->save($path);
        $content = (string) file_get_contents($path);
        unlink($path);

        $importId = Uuid::uuid7()->toString();
        $this->bus->dispatch(new StartImport($importId, $playerId, 'Training.xlsx', strlen($content)));
        self::getContainer()->get(Filesystem::class)->write(ImportFileStorage::objectKey($playerId, $importId, DataImportFileKind::Xlsx), $content);
        $this->bus->dispatch(new ConfirmImportUploaded($importId, $playerId));
        $this->work();

        return $importId;
    }

    /**
     * The worker: every queued message goes to its handler, and what those queue too - until nothing is left.
     *
     * @return list<object> the messages handled, in order
     */
    private function work(): array
    {
        $handled = [];

        while (($messages = $this->queued()) !== []) {
            $this->queue()->reset();

            $this->handle($messages);
            $handled = [...$handled, ...$messages];
        }

        return $handled;
    }

    /**
     * @param list<object> $messages
     */
    private function handle(array $messages): void
    {
        foreach ($messages as $message) {
            $handler = match (true) {
                $message instanceof ReadImportFile => ReadImportFileHandler::class,
                $message instanceof ProposeImportMappings => ProposeImportMappingsHandler::class,
                $message instanceof ParseImportSheet => ParseImportSheetHandler::class,
                default => self::fail('Nothing handles ' . $message::class),
            };

            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            $entityManager->clear();
            $service = self::getContainer()->get($handler);
            self::assertIsCallable($service);
            $service($message);
            $entityManager->clear();
        }
    }

    /**
     * What waits on the queue - without the pairing's own messages (BuildImportPuzzles after every parse, and the
     * search it asks for): those are ImportPuzzleMatcherTest's, and the worker of this test lets them go.
     *
     * @return list<object>
     */
    private function queued(): array
    {
        return array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $this->queue()->getSent()),
            static fn (object $message): bool => $message instanceof BuildImportPuzzles === false && $message instanceof MatchImportPuzzlesFuzzy === false,
        ));
    }

    private function queue(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.imports');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function sheetId(string $importId, string $title): string
    {
        $id = $this->database->fetchOne('SELECT id FROM data_import_sheet WHERE import_id = :id AND title = :title', ['id' => $importId, 'title' => $title]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return array{columns: list<array<string, mixed>>}
     */
    private function mapping(string $sheetId): array
    {
        $json = $this->database->fetchOne('SELECT mapping FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]);
        self::assertIsString($json);
        /** @var array{columns: list<array<string, mixed>>} $mapping */
        $mapping = json_decode($json, true);

        return $mapping;
    }

    private function token(Crawler $page): string
    {
        return (string) $page->filter('form[action*="/sheets/"] input[name="_token"]')->first()->attr('value');
    }

    private static function spaced(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
