<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\DataImport;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\DataImportRow;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\AnswerImportRows;
use SpeedPuzzling\Web\Message\ChangeImportAddingPaused;
use SpeedPuzzling\Web\Message\ConfirmImportMapping;
use SpeedPuzzling\Web\Query\GetImportAddScreen;
use SpeedPuzzling\Web\Results\ImportAddSummary;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\MessageHandler\DataImport\ImportAddingScenario;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\DataImport\ImportRowRefusal;
use SpeedPuzzling\Web\Value\DataImport\ImportedResultRefusal;
use SpeedPuzzling\Web\Value\DataImportRowKind;
use SpeedPuzzling\Web\Value\DataImportUndoScope;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/data-import/adding-screens.md - the player's "Add": the ready card, the review before adding, the
 * button, the live progress and what came of it, the lists, and Undo. The screens are driven as a browser drives
 * them; the worker's turns are taken by hand with the real handlers (ImportAddingScenario), so what a page said
 * before "Add" is compared with what the engine then did. Every puzzle and every row here is made up.
 */
final class ImportAddScreensTest extends WebTestCase
{
    use QueryCountAssertions;
    use ImportAddingScenario;
    use ImportedWorkbookScenario;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheReadyCardLeadsToTheReviewAndSaysWhatIsNotReadyAndWhereItIsSettled(): void
    {
        $player = $this->seedPairingPlayer('card');
        $brand = $this->seedBrand('Zqcard');
        $this->seedCataloguePuzzle('Zq Card Harbour', 500, $brand);
        $this->seedCataloguePuzzle('Zq Card Meadow', 1000, $brand);
        // Two puzzles of one name: the pairing can not decide - the player chooses
        $this->seedCataloguePuzzle('Zq Card Twin', 500, $this->seedBrand('Zqcardone'));
        $this->seedCataloguePuzzle('Zq Card Twin', 500, $this->seedBrand('Zqcardtwo'));

        [$import, $sheet] = $this->importOf($player);
        $this->resultRow($import, $sheet, 'Zq Card Harbour', 500, 'Zqcard', '2024-03-01', 3723);
        $this->ownedRow($import, $sheet, 'Zq Card Meadow', 1000, 'Zqcard');
        $this->wishRow($import, $sheet, 'Zq Card Harbour', 500, 'Zqcard');
        // A result without any date, and a row whose puzzle waits for a choice
        $this->seedRow($import, $sheet, 'Zq Card Meadow', 1000, 'Zqcard', ['seconds' => 4000, 'type' => 'solo']);
        $this->resultRow($import, $sheet, 'Zq Card Twin', 500, '', '2024-03-05', 2000);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        // "Where you are": step 5 says what is ready, the ONE primary is the first open step - the puzzle that waits
        // for a choice - and what is ready can be added now
        $crawler = $this->browser->request('GET', '/en/import/' . $importId);
        self::assertResponseIsSuccessful();
        $add = $crawler->filter('[data-testid="import-flow-line"][data-step="add"]');
        // The wish for a puzzle the player is about to log as solved is still a wish today: three things
        self::assertSame(['open', '3'], [$add->attr('data-state'), $add->attr('data-waiting')]);
        self::assertStringContainsString('3 ready to add now.', self::spaced($add->text()));
        $puzzles = $crawler->filter('[data-testid="import-flow-line"][data-step="puzzles"]');
        self::assertSame(['open', '1'], [$puzzles->attr('data-state'), $puzzles->attr('data-waiting')]);
        $primary = $crawler->filter('[data-testid="import-flow-primary"]');
        self::assertSame(['/en/import/' . $importId . '/puzzles', 'Match your puzzles'], [$primary->attr('href'), self::spaced($primary->text())]);
        self::assertSame('3', $crawler->filter('[data-testid="import-flow-add-ready"]')->attr('data-ready'));
        self::assertSame('/en/import/' . $importId . '/add', $crawler->filter('[data-testid="import-flow-add-ready"] a')->attr('href'));
        self::assertStringNotContainsString('arrives soon', (string) $this->browser->getResponse()->getContent());
        // It is inside the part of the page that follows the matching by itself
        self::assertCount(1, $crawler->filter('turbo-frame[data-import-live] [data-testid="import-flow-primary"]'));

        // The Puzzles screen says the same under its one primary
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/puzzles');
        self::assertResponseIsSuccessful();
        self::assertSame('3', $crawler->filter('turbo-frame[data-import-live] [data-testid="import-flow-add-ready"]')->attr('data-ready'));
        self::assertSame('/en/import/' . $importId . '/add', $crawler->filter('[data-testid="import-flow-add-ready"] a')->attr('href'));

        // What is not ready, in plain words, with the place where it is settled: on "Check and add"
        $card = $this->browser->request('GET', '/en/import/' . $importId . '/add')->filter('[data-testid="import-add-not-ready"]');
        self::assertSame('1', $card->filter('[data-testid="not-ready-undecided"]')->attr('data-rows'));
        self::assertSame('/en/import/' . $importId . '/puzzles', $card->filter('[data-testid="not-ready-undecided"] a')->attr('href'));
        self::assertStringContainsString('Results with no date: 1. Give them a day, a month or a year - nothing is lost.', self::spaced($card->filter('[data-testid="not-ready-exact-day"]')->text()));

        // A puzzle kept as unlisted: its rows are ready - for the player's unlisted puzzles, said so, never counted
        // among what goes to the profile
        $twin = $this->importPuzzle($importId, 'Zq Card Twin');
        $this->database->update('data_import_puzzle', ['choice' => 'unlisted'], ['id' => $twin['id']]);
        $crawler = $this->browser->request('GET', '/en/import/' . $importId);
        self::assertCount(0, $crawler->filter('[data-testid="not-ready-unlisted"]'));
        self::assertSame('1', $crawler->filter('[data-testid="import-ready-unlisted"]')->attr('data-rows'));
        self::assertStringContainsString('Rows that will be kept just for you: 1 - only you will see them.', self::spaced($crawler->filter('[data-testid="import-ready-unlisted"]')->text()));
        self::assertSame('done', $crawler->filter('[data-testid="import-flow-line"][data-step="puzzles"]')->attr('data-state'));
    }

    public function testTheReviewSaysWhatWillBeAddedAndTheEngineThenAddsExactlyThat(): void
    {
        $player = $this->seedPairingPlayer('review');
        $brand = $this->seedBrand('Zqreview');
        $lighthouse = $this->seedCataloguePuzzle('Zq Review Lighthouse', 500, $brand);
        $harbour = $this->seedCataloguePuzzle('Zq Review Harbour', 1000, $brand);
        $this->seedCataloguePuzzle('Zq Review Meadow', 300, $brand);
        $this->seedCataloguePuzzle('Zq Review Orchard', 750, $brand);
        $this->seedCataloguePuzzle('Zq Review Wish', 2000, $brand);
        // A result typed by hand before the file came: its row is "already on your profile"
        $this->typedResult($player, $harbour, '2024-01-10', 6000);

        [$import, $sheet] = $this->importOf($player);
        $this->resultRow($import, $sheet, 'Zq Review Lighthouse', 500, 'Zqreview', '2024-03-01', 3723, ['firstTry' => true, 'withoutBox' => true]);
        $this->resultRow($import, $sheet, 'Zq Review Harbour', 1000, 'Zqreview', '2024-03-02', 5400, ['type' => 'duo', 'people' => ['Ben <b>Bold</b>']]);
        $this->resultRow($import, $sheet, 'Zq Review Harbour', 1000, 'Zqreview', '2024-01-10', 6000);
        $this->resultRow($import, $sheet, 'Zq Review Meadow', 300, 'Zqreview', '2024-03-03', 1500, kind: DataImportRowKind::Both);
        $this->ownedRow($import, $sheet, 'Zq Review Orchard', 750, 'Zqreview');
        $this->wishRow($import, $sheet, 'Zq Review Wish', 2000, 'Zqreview');
        // Three rows that say the same result: one result unless the player says three
        $standing = $this->resultRow($import, $sheet, 'Zq Review Lighthouse', 500, 'Zqreview', '2024-04-04', 3000);
        $second = $this->resultRow($import, $sheet, 'Zq Review Lighthouse', 500, 'Zqreview', '2024-04-04', 3000, ['occurrence' => 2]);
        $third = $this->resultRow($import, $sheet, 'Zq Review Lighthouse', 500, 'Zqreview', '2024-04-04', 3000, ['occurrence' => 3]);
        $this->database->update('data_import_row', ['same_as_row_id' => $standing], ['id' => $second]);
        $this->database->update('data_import_row', ['same_as_row_id' => $standing], ['id' => $third]);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('noindex', (string) $this->browser->getResponse()->getContent());

        $counts = $crawler->filter('[data-testid="import-add-counts"]');
        // 9 rows are taken: 4 new results (two solo, the pair, the one of "both"), 2 puzzles for the collection, a wish;
        // 3 rows add nothing - the one typed before and the two that repeat a row
        self::assertSame(
            ['9', '4', '2', '1', '3'],
            [$counts->attr('data-rows'), $counts->attr('data-results'), $counts->attr('data-owned'), $counts->attr('data-wish-list'), $counts->attr('data-already-yours')],
        );
        // One number a line, zeros left out - and the way to the list of all of it
        self::assertSame(
            ['4 results', '2 puzzles for your collection', '1 puzzle for your wish list'],
            $counts->filter('[data-testid="import-add-lines"] li')->each(static fn (Crawler $line): string => self::spaced($line->text())),
        );
        self::assertSame(['/en/import/' . $importId . '/add/list', 'See all 6 and untick any'], [$counts->filter('[data-testid="import-add-see-all"]')->attr('href'), self::spaced($counts->filter('[data-testid="import-add-see-all"]')->text())]);
        self::assertSame('1 row is already on your profile - it is not added twice.', self::spaced($counts->filter('[data-testid="import-add-line-already-yours"]')->text()));
        self::assertStringContainsString('2 rows repeat another row - counted once.', self::spaced($counts->filter('[data-testid="import-add-line-equal-rows"]')->text()));
        self::assertStringContainsString('These results are on MySpeedPuzzling already - the same puzzle, day and time.', $counts->filter('[data-testid="import-explain-on-profile"]')->text());
        self::assertStringContainsString('We count them as one result - say so if they are separate solves.', $counts->filter('[data-testid="import-explain-repeat"]')->text());

        // How the file was read: the sheet, what its rows are added as, and one row of it as the example
        $sheet = $crawler->filter('[data-testid="import-add-sheet"]');
        self::assertSame(['“Results”', '9'], [self::spaced($sheet->filter('[data-testid="import-add-sheet-title"]')->text()), $sheet->attr('data-ready')]);
        self::assertSame(
            ['6 solo results', '1 pair result with Ben <b>Bold</b> (guest)', 'Its puzzle goes to your collection too.', '1 puzzle you own', '1 puzzle for your wish list'],
            $sheet->filter('[data-testid="import-add-sheet-as"] li')->each(static fn (Crawler $line): string => self::spaced($line->text())),
        );
        self::assertSame('Zq Review Lighthouse', self::spaced($sheet->filter('[data-testid="import-add-example"] [data-testid="add-row"] .puzzle-row-name')->text()));
        self::assertSame('Puzzles you own go to your collection.', self::spaced($crawler->filter('[data-testid="import-add-collection"]')->text()));
        self::assertSame('/en/import/' . $importId . '/columns', $crawler->filter('[data-testid="import-add-how-change"]')->attr('href'));

        // The first results as they will appear: the catalogue puzzle, time, day, kind, the people as guests, first try, unboxed
        $sample = $crawler->filter('[data-testid="import-add-sample"] [data-testid="add-row"]');
        self::assertCount(4, $sample);
        self::assertSame('Zq Review Lighthouse', self::spaced($sample->eq(0)->filter('[data-testid="add-row"] .puzzle-row-name')->text()));
        self::assertSame('1:02:03 1 Mar 2024 solo first try unboxed', self::spaced($sample->eq(0)->filter('.puzzle-row-more-facts')->first()->text()));
        self::assertSame('1:30:00 2 Mar 2024 pair with Ben <b>Bold</b>', self::spaced($sample->eq(1)->filter('.puzzle-row-more-facts')->first()->text()));
        // A name's markup is text, never markup - and nothing of the file is in an address
        self::assertStringContainsString('Ben &lt;b&gt;Bold&lt;/b&gt;', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString('<b>Bold</b>', (string) $this->browser->getResponse()->getContent());
        self::assertSame([], self::addressesNaming($crawler, ['Zq', 'Ben', 'Bold', 'Lighthouse']));

        // The same result on three rows: asked, one by default
        $group = $crawler->filter('[data-testid="import-add-equal-group"]');
        self::assertSame(['3', 'false'], [$group->attr('data-rows'), $group->attr('data-separate')]);
        self::assertSame('Rows: 3 - counted as one result.', self::spaced($group->filter('[data-testid="import-add-equal-state"]')->text()));
        self::assertSame('They are 3 results', self::spaced($group->filter('[data-testid="import-add-equal-switch"]')->text()));

        // Already on the profile: a count and a folded list, nothing to do
        $known = $crawler->filter('details[data-testid="import-add-known"]');
        // One number everywhere: the row that is on the profile - the two that repeat a row are not counted here
        self::assertSame('1', $known->attr('data-rows'));
        self::assertNull($known->attr('open'));
        self::assertCount(1, $known->filter('[data-testid="add-row"]'), 'The row typed before; the two that repeat a row are in their own group');

        // What an import does not do, in two short lines
        // What adding does - open before the import's first Add
        $what = $crawler->filter('details[data-testid="import-add-what"]');
        self::assertNotNull($what->attr('open'));
        self::assertStringContainsString("An imported result counts like one you type: on your profile and - when it has a time - on the puzzle's leaderboard.", $what->text());
        self::assertStringContainsString('It keeps the day you solved it, so it does not show up as new activity, and your followers are not notified.', $what->text());
        self::assertStringContainsString('Imported results have no photo.', $what->text());

        // Nothing was added by looking, and nothing starts by itself
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player->id->toString()]));
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM data_import_batch WHERE import_id = :id', ['id' => $importId]));

        // The button: a real POST with its token and one id for this press
        $form = $crawler->filter('[data-testid="import-add-form"]');
        self::assertSame(['/en/import/' . $importId . '/add', 'post'], [$form->attr('action'), strtolower((string) $form->attr('method'))]);
        self::assertSame('Add 7 to my profile', self::spaced($form->filter('[data-testid="import-add-button"]')->text()));
        self::assertStringContainsString('Everything that is ready when you press it is added.', $form->text());
        $requestId = (string) $form->filter('input[name="request_id"]')->attr('value');

        $this->browser->request('POST', '/en/import/' . $importId . '/add', ['_token' => $this->token($crawler), 'request_id' => $requestId]);
        self::assertResponseStatusCodeSame(302);
        $batchId = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_batch WHERE import_id = :id', ['id' => $importId]);
        self::assertIsString($batchId);
        self::assertResponseRedirects('/en/import/' . $importId . '/batches/' . $batchId);
        // Nothing is added in the request
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player->id->toString()]));

        // The batch's page follows the work: the live line with the numbers, safe to leave
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/batches/' . $batchId);
        self::assertResponseIsSuccessful();
        self::assertSame('running', $crawler->filter('[data-testid="import-batch-page"]')->attr('data-state'));
        $live = $crawler->filter('[data-testid="import-adding-live"]');
        self::assertSame('data-import-adding', $live->attr('data-controller'));
        self::assertSame([$batchId, '9', '0'], [$live->attr('data-data-import-adding-batch-id-value'), $live->attr('data-data-import-adding-total-value'), $live->attr('data-data-import-adding-done-value')]);
        self::assertSame('Adding… 0 of 9', self::spaced($live->filter('[data-testid="import-adding-line"]')->text()));
        self::assertStringContainsString('You can leave this page', $live->text());
        $this->browser->request('GET', '/en/import/' . $importId . '/batches/' . $batchId . '/progress');
        self::assertSame(['id' => $batchId, 'running' => true, 'paused' => false, 'total' => 9, 'done' => 0], json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
        // While it runs the import's card leads to it instead of offering another "Add"
        $detail = $this->browser->request('GET', '/en/import/' . $importId);
        self::assertSame('working', $detail->filter('[data-testid="import-flow-line"][data-step="add"]')->attr('data-state'));
        $primary = $detail->filter('[data-testid="import-flow-primary"]');
        self::assertSame(['/en/import/' . $importId . '/batches/' . $batchId, 'See how far it is'], [$primary->attr('href'), self::spaced($primary->text())]);
        self::assertCount(0, $detail->filter('[data-testid="import-flow-add-ready"]'));

        // The worker - the real one - and then: what the review said is what was done
        $this->work($batchId);
        $batch = $this->batchNow($batchId);
        self::assertSame(
            ['finished', 9, 4, 2, 1, 3, 0, 0],
            [$batch['state'], $batch['rows_requested'], $batch['results_added'], $batch['collection_items_added'], $batch['wish_list_items_added'], $batch['rows_already_yours'], $batch['rows_refused'], $batch['rows_failed']],
        );
        self::assertSame(5, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player->id->toString()]));
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id AND puzzle_id = :puzzle AND seconds_to_solve = 3000', ['id' => $player->id->toString(), 'puzzle' => $lighthouse]));

        // Done: counts by outcome, the ways on, Undo
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/batches/' . $batchId);
        self::assertSame('finished', $crawler->filter('[data-testid="import-batch-page"]')->attr('data-state'));
        $outcome = $crawler->filter('[data-testid="import-batch-outcome"]');
        self::assertSame(
            ['6', '3', '0', '4', '2', '1'],
            [$outcome->attr('data-added'), $outcome->attr('data-already-yours'), $outcome->attr('data-not-added'), $outcome->attr('data-results'), $outcome->attr('data-owned'), $outcome->attr('data-wish-list')],
        );
        // What was added, in plain lines - one number a line
        self::assertSame(
            ['4 results', '2 puzzles in your collection', '1 puzzle on your wish list'],
            $outcome->filter('[data-testid="import-batch-made"] li')->each(static fn (Crawler $line): string => self::spaced($line->text())),
        );
        // ... and, folded, what explains the gap between rows and things: how the other rows were the player's already
        $nothing = $crawler->filter('details[data-testid="import-batch-already-yours"]');
        self::assertSame('Why some rows added nothing (3)', self::spaced($nothing->filter('summary')->text()));
        self::assertStringContainsString('These results are on MySpeedPuzzling already', $nothing->filter('[data-testid="import-explain-on-profile"]')->text());
        $how = [];
        $nothing->filter('[data-testid="import-batch-how"]')->each(static function (Crawler $line) use (&$how): void {
            $how[(string) $line->attr('data-how')] = self::spaced($line->text());
        });
        ksort($how);
        self::assertSame(
            ['equal_row' => 'Rows that repeat another row of the file - one result: 2', 'profile' => 'Results that were on your profile already: 1'],
            $how,
        );
        self::assertMatchesRegularExpression('~^/en/player-results/[0-9a-f-]{36}\?sort=newest$~', (string) $crawler->filter('[data-testid="import-batch-profile"]')->attr('href'));
        self::assertSame('/en/import/' . $importId . '/added?batch=' . $batchId, $crawler->filter('[data-testid="import-batch-added-link"]')->attr('href'));
        self::assertSame('/en/import/' . $importId . '/undo?batch=' . $batchId, $crawler->filter('[data-testid="import-undo-batch"]')->attr('href'));
        self::assertSame('/en/import/' . $importId . '/undo', $crawler->filter('[data-testid="import-undo-import"]')->attr('href'));
        // Undo is folded, with what it does said in place - and nothing waits for an answer: ONE primary, the profile
        self::assertStringContainsString('Undo removes from your profile what this import added', $crawler->filter('details[data-testid="import-batch-undo"] [data-testid="import-explain-undo"]')->text());
        self::assertSame(['See my results'], $crawler->filter('[data-testid="import-batch-page"] .btn-primary')->each(static fn (Crawler $button): string => self::spaced($button->text())));
        self::assertCount(0, $crawler->filter('[data-testid="import-batch-reasons"]'));
        self::assertCount(0, $crawler->filter('[data-testid="import-batch-wait"]'));
        $this->browser->request('GET', '/en/import/' . $importId . '/batches/' . $batchId . '/progress');
        self::assertStringContainsString('"running":false', (string) $this->browser->getResponse()->getContent());

        // Everything is added: the review says that - not "nothing is ready yet" - with the way to it, and no button
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertCount(0, $crawler->filter('[data-testid="import-add-nothing"]'));
        self::assertStringContainsString('Everything of this file is added.', $crawler->filter('[data-testid="import-add-all-added"]')->text());
        self::assertSame('/en/import/' . $importId . '/added', $crawler->filter('[data-testid="import-add-see-added"]')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-testid="import-add-form"]'));
        // No "What adding does" over nothing to add, and no talk of the button
        self::assertCount(0, $crawler->filter('[data-testid="import-add-what"]'));
        self::assertStringNotContainsString('until you press the button', $crawler->filter('[data-testid="import-add-page"]')->text());
    }

    public function testAResentAddFormAnswersTheSameBatch(): void
    {
        [$player, $importId] = $this->importWithResults('resent', 3);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        $fields = ['_token' => $this->token($crawler), 'request_id' => (string) $crawler->filter('input[name="request_id"]')->attr('value')];

        $this->browser->request('POST', '/en/import/' . $importId . '/add', $fields);
        self::assertResponseStatusCodeSame(302);
        $first = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/en/import/' . $importId . '/batches/[0-9a-f-]{36}$#', $first);

        // A double tap, a resent form, the same form in a second tab: the same batch answers, nothing is queued twice
        $this->browser->request('POST', '/en/import/' . $importId . '/add', $fields);
        self::assertResponseStatusCodeSame(302);
        self::assertSame($first, $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM data_import_batch WHERE import_id = :id', ['id' => $importId]));
        self::assertSame(3, $this->pairingCount("SELECT COUNT(*) FROM data_import_row WHERE import_id = :id AND state = 'queued'", ['id' => $importId]));

        // Another press while that one runs: one at a time - said calmly, and the player lands on the running one
        $this->browser->request('POST', '/en/import/' . $importId . '/add', [...$fields, 'request_id' => '0193e7a0-0000-7000-8000-000000000001']);
        self::assertResponseRedirects($first);
        self::assertStringContainsString('still running - one at a time', $this->browser->followRedirect()->text());
        // Meanwhile the review has no "Add": the way to the running one is its one coral button
        self::assertSame(['import-add-follow'], $this->browser->request('GET', '/en/import/' . $importId . '/add')->filter('#main-content .btn-primary')->extract(['data-testid']));
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM data_import_batch WHERE import_id = :id', ['id' => $importId]));

        // A form without an id of its own starts nothing
        $this->browser->request('POST', '/en/import/' . $importId . '/add', ['_token' => $fields['_token'], 'request_id' => 'not-an-id']);
        self::assertResponseRedirects('/en/import/' . $importId . '/add');
    }

    public function testWhileAddingIsPausedThereIsNoButtonAndThePostIsRefusedCalmly(): void
    {
        [$player, $importId] = $this->importWithResults('paused', 2);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        $fields = ['_token' => $this->token($crawler), 'request_id' => (string) $crawler->filter('input[name="request_id"]')->attr('value')];

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeImportAddingPaused(true, PlayerFixture::PLAYER_ADMIN, 'Looking at something'));

        // "Where you are" says so calmly on step 5 - and no button leads to an "Add"
        $detail = $this->browser->request('GET', '/en/import/' . $importId);
        $card = $detail->filter('[data-testid="import-flow-line"][data-step="add"]');
        self::assertStringContainsString('Adding is paused for a moment by our team.', self::spaced($card->text()));
        self::assertStringContainsString('nothing is lost', $card->text());
        self::assertCount(0, $detail->filter('[data-testid="import-flow-primary"]'));
        self::assertCount(0, $detail->filter('[data-testid="import-flow-add-ready"]'));
        // The admin's reason is the admins' - never shown to the player
        self::assertStringNotContainsString('Looking at something', (string) $this->browser->getResponse()->getContent());

        // The review can be looked at, without the button
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="import-add-paused"]'));
        self::assertCount(0, $crawler->filter('[data-testid="import-add-form"]'));

        // A form that was open before the pause: refused with the calm line, nothing queued
        $this->browser->request('POST', '/en/import/' . $importId . '/add', $fields);
        self::assertResponseRedirects('/en/import/' . $importId . '/add');
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('Adding is paused for a moment by our team. Nothing was started and nothing is lost', self::spaced($page->text()));
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM data_import_batch WHERE import_id = :id', ['id' => $importId]));
        self::assertSame(0, $this->pairingCount("SELECT COUNT(*) FROM data_import_row WHERE import_id = :id AND state <> 'waiting'", ['id' => $importId]));

        // Switched on again: the button is back
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeImportAddingPaused(false, PlayerFixture::PLAYER_ADMIN, null));
        self::assertCount(1, $this->browser->request('GET', '/en/import/' . $importId . '/add')->filter('[data-testid="import-add-form"]'));
    }

    public function testAnUnusualTimeIsAskedAboutBeforeAddingConfirmedItIsAddedLeftOutItIsNot(): void
    {
        $player = $this->seedPairingPlayer('times');
        $brand = $this->seedBrand('Zqtimes');
        $puzzle = $this->seedCataloguePuzzle('Zq Times Puzzle', 1000, $brand);
        // The player's own times are the evidence: around three hours for this puzzle
        $this->typedResult($player, $puzzle, '2023-01-01', 10800);
        $this->typedResult($player, $puzzle, '2023-02-01', 10500);
        $this->typedResult($player, $puzzle, '2023-03-01', 10200);

        // A file read, mapped and parsed by the real handlers: "Leave out" is the pairing screens' own answer, which
        // reads the row again with its sheet's mapping
        // (the usual times stand first: a row is judged against the results that are there when its turn comes)
        $importId = $this->importedWorkbook($player, [
            ['Zq Times Puzzle', 1000, '2023-03-20', 10000],
            ['Zq Times Puzzle', 1000, '2023-03-21', 10100],
            ['Zq Times Puzzle', 1000, '2023-04-01', 1700],
            ['Zq Times Puzzle', 1000, '2023-04-02', 1600],
        ]);
        $this->pair($importId);
        // The file names no brand, so the rules only say "probably": the player's choice is made here
        $this->database->update('data_import_puzzle', ['choice' => 'catalogue', 'puzzle_id' => $puzzle], ['import_id' => $importId]);
        [$usual, $right, $leftOut] = [$this->rowId($importId, 2), $this->rowId($importId, 4), $this->rowId($importId, 5)];
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        // The review loads the times into a frame of its own - with a plain link for a browser without a script
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        $frame = $crawler->filter('turbo-frame#import-add-times');
        self::assertSame(['/en/import/' . $importId . '/add/times', 'lazy'], [$frame->attr('src'), $frame->attr('loading')]);
        self::assertSame('/en/import/' . $importId . '/add/times', $frame->filter('a')->attr('href'));
        $token = $this->token($crawler);

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add/times');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#import-add-times'));
        $unusual = $crawler->filter('[data-testid="import-add-unusual"]');
        self::assertSame([$right, $leftOut], $unusual->each(static fn (Crawler $row): null|string => $row->attr('data-row-id')));
        self::assertSame('fast', $unusual->eq(0)->attr('data-direction'));
        self::assertStringContainsString('Much faster than your other results suggest - we expected about', self::spaced($unusual->eq(0)->filter('[data-testid="import-add-unusual-why"]')->text()));
        self::assertStringNotContainsString('uspicious', (string) $this->browser->getResponse()->getContent());
        // Its forms leave the frame, name their own address and carry the token
        $form = $unusual->eq(0)->filter('form');
        self::assertSame(['/en/import/' . $importId . '/add/confirm', '_top'], [$form->attr('action'), $form->attr('data-turbo-frame')]);
        self::assertSame('They are all right (2)', self::spaced($crawler->filter('[data-testid="import-add-unusual-all-right"]')->text()));

        // "It is right" for one, "Leave out" for the other
        // (sent with a row whose time is nothing to confirm: each row on its own - that one is passed over and counted)
        $this->browser->request('POST', '/en/import/' . $importId . '/add/confirm', ['_token' => $token, 'action' => 'right', 'rows' => [$right, $usual]]);
        self::assertResponseRedirects('/en/import/' . $importId . '/add#unusual-times');
        self::assertStringContainsString('Confirmed: 1 · changed meanwhile, not confirmed: 1', self::spaced($this->browser->followRedirect()->text()));
        self::assertSame([['unusual_time'], []], [$this->wavedThrough($right), $this->wavedThrough($usual)]);
        $this->browser->request('POST', '/en/import/' . $importId . '/add/confirm', ['_token' => $token, 'action' => 'leave_out', 'rows' => [$leftOut]]);
        self::assertResponseRedirects('/en/import/' . $importId . '/add#unusual-times');
        self::assertStringContainsString('Not imported.', $this->browser->followRedirect()->text());
        self::assertSame('left_out', $this->rowNow($leftOut)['state']);

        // Asked once: neither is listed any more, and the review counts what is left
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add/times');
        self::assertCount(0, $crawler->filter('[data-testid="import-add-unusual"]'));
        self::assertCount(1, $crawler->filter('[data-testid="import-add-times-none"]'));
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertSame('3', $crawler->filter('[data-testid="import-add-counts"]')->attr('data-results'));

        $this->browser->request('POST', '/en/import/' . $importId . '/add', ['_token' => $token, 'request_id' => (string) $crawler->filter('input[name="request_id"]')->attr('value')]);
        $batchId = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_batch WHERE import_id = :id', ['id' => $importId]);
        self::assertIsString($batchId);
        $this->work($batchId);

        self::assertSame(['added', 'added', 'left_out'], [$this->rowNow($right)['state'], $this->rowNow($usual)['state'], $this->rowNow($leftOut)['state']]);
        self::assertSame(3, $this->batchNow($batchId)['results_added']);
        self::assertSame(6, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player->id->toString()]));
        // "It is right" is stored the way the add form's answer is
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM suspicious_time_confirmation WHERE player_id = :id', ['id' => $player->id->toString()]));
    }

    public function testItIsRightIsGivenForTheTimeAsItReadsAndATakenBackRowCanBeCorrectedAndAddedAgain(): void
    {
        $player = $this->seedPairingPlayer('waiver');
        $puzzle = $this->seedCataloguePuzzle('Zq Waiver Puzzle', 1000, $this->seedBrand('Zqwaiver'));
        $this->typedResult($player, $puzzle, '2023-01-01', 10800);
        $this->typedResult($player, $puzzle, '2023-02-01', 10500);
        $this->typedResult($player, $puzzle, '2023-03-01', 10200);
        $importId = $this->importedWorkbook($player, [
            ['Zq Waiver Puzzle', 1000, '2023-03-20', 10000],
            ['Zq Waiver Puzzle', 1000, '2023-03-21', 10100],
            ['Zq Waiver Puzzle', 1000, '2023-04-01', 4200],
        ]);
        $this->pair($importId);
        $this->database->update('data_import_puzzle', ['choice' => 'catalogue', 'puzzle_id' => $puzzle], ['import_id' => $importId]);
        $row = $this->rowId($importId, 4);
        $playerId = $player->id->toString();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        TestingLogin::asPlayer($this->browser, $playerId);
        $token = $this->token($this->browser->request('GET', '/en/import/' . $importId . '/add'));

        // "It is right" - said about 1:10:00
        $this->browser->request('POST', '/en/import/' . $importId . '/add/confirm', ['_token' => $token, 'action' => 'right', 'rows' => [$row]]);
        self::assertSame(['unusual_time'], $this->wavedThrough($row));

        // The time is changed afterwards (the row sheet's own message): the word was about another time
        $bus->dispatch(new AnswerImportRows($importId, $playerId, [$row], ['time' => '0:27:00']));
        self::assertSame(1620, $this->database->fetchOne("SELECT CAST(parsed ->> 'seconds' AS INTEGER) FROM data_import_row WHERE id = :id", ['id' => $row]));
        self::assertSame([], $this->wavedThrough($row));

        // ... so "Add" asks again instead of adding 0:27:00 on the strength of a word about 1:10:00
        $this->addAndWork($importId, $player);
        self::assertSame(['waiting', 'unusual_time'], [$this->rowNow($row)['state'], $this->rowNow($row)['failure']]);
        self::assertSame(5, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $playerId]));

        // Asked where the row waits: "It is right - add it" - about the time as it reads now
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/not-added');
        $waiting = $crawler->filter('[data-testid="import-not-added-row"][data-row-id="' . $row . '"]');
        self::assertSame('It is right - add it', self::spaced($waiting->filter('[data-testid="import-not-added-anyway"]')->text()));
        $this->browser->request('POST', '/en/import/' . $importId . '/add', ['_token' => $token, 'request_id' => (string) $waiting->filter('input[name="request_id"]')->attr('value'), 'rows' => [$row], 'anyway' => 'unusual_time']);
        self::assertResponseStatusCodeSame(302);
        $this->work($this->latestBatchId($importId));
        self::assertSame('added', $this->rowNow($row)['state']);
        $first = $this->rowNow($row)['solving_time_id'];
        self::assertSame(1620, $this->database->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => $first]));

        // --- Taken back: the row is as before its "Add" - it names no result, so it can be corrected ---
        $this->undo($importId, $player, DataImportUndoScope::Rows, rowIds: [$row]);
        self::assertSame(['waiting', null, null], [$this->rowNow($row)['state'], $this->rowNow($row)['failure'], $this->rowNow($row)['solving_time_id']]);

        // The row sheet opens and takes the correction (it used to answer "changed meanwhile" for ever)
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/rows/' . $row);
        self::assertResponseIsSuccessful();
        $this->browser->request('POST', '/en/import/' . $importId . '/rows/' . $row, [
            '_token' => $token,
            'stamp' => (string) $crawler->filter('input[name="stamp"]')->first()->attr('value'),
            'action' => 'save',
            'answers' => ['time' => '2:55:10'],
        ]);
        self::assertResponseStatusCodeSame(302);
        self::assertSame(10510, $this->database->fetchOne("SELECT CAST(parsed ->> 'seconds' AS INTEGER) FROM data_import_row WHERE id = :id", ['id' => $row]));

        // ... and it is added again, as corrected - a new result, the one taken back stays gone
        $this->addAndWork($importId, $player);
        $again = $this->rowNow($row);
        self::assertSame('added', $again['state']);
        self::assertNotSame($first, $again['solving_time_id']);
        self::assertSame(10510, $this->database->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => $again['solving_time_id']]));
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', ['id' => $first]));
        self::assertSame(6, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $playerId]));
    }

    public function testRowsThatSayPairOrTeamAndNameNobodyGetOneAnswerForAllOfThem(): void
    {
        $player = $this->seedPairingPlayer('people');
        $puzzle = $this->seedCataloguePuzzle('Zq People Puzzle', 500, $this->seedBrand('Zqpeople'));
        $playerId = $player->id->toString();
        $imports = [];

        foreach (['guests', 'solo'] as $index => $answer) {
            $importId = $this->importedWorkbook($player, [
                ['Zq People Puzzle', 500, '2023-0' . ($index + 4) . '-01', 3001 + $index],
                ['Zq People Puzzle', 500, '2023-0' . ($index + 4) . '-02', 3101 + $index],
                ['Zq People Puzzle', 500, '2023-0' . ($index + 4) . '-03', 3201 + $index],
                ['Zq People Puzzle', 500, '2023-0' . ($index + 4) . '-04', 3301 + $index],
            ]);
            $this->pair($importId);
            $this->database->update('data_import_puzzle', ['choice' => 'catalogue', 'puzzle_id' => $puzzle], ['import_id' => $importId]);
            // As an export leaves them that marks pair / team by a tag and names nobody: three rows an "Add" refused
            $this->database->executeStatement("UPDATE data_import_row SET parsed = jsonb_set(parsed, '{type}', '\"duo\"'), failure = 'people_do_not_fit_type' WHERE import_id = :id AND row_number > 2", ['id' => $importId]);
            $imports[$answer] = $importId;
        }

        TestingLogin::asPlayer($this->browser, $playerId);

        // One card for all of them - not a tap per row
        $crawler = $this->browser->request('GET', '/en/import/' . $imports['guests'] . '/not-added');
        $card = $crawler->filter('[data-testid="import-not-added-people"]');
        self::assertSame('3', $card->attr('data-rows'));
        self::assertStringContainsString('Who did you solve these with?', $card->text());
        self::assertSame('Use for these rows and add them (3)', self::spaced($card->filter('[data-testid="import-not-added-people-guests"]')->text()));
        self::assertSame('They were solo - add them (3)', self::spaced($card->filter('[data-testid="import-not-added-people-solo"]')->text()));
        $fields = ['_token' => $this->token($crawler), 'request_id' => (string) $card->filter('input[name="request_id"]')->attr('value')];

        // Without a name nothing is guessed
        $this->browser->request('POST', '/en/import/' . $imports['guests'] . '/not-added/people', [...$fields, 'action' => 'guests', 'names' => ' , ']);
        self::assertResponseRedirects('/en/import/' . $imports['guests'] . '/not-added');
        self::assertStringContainsString('Please type at least one name', $this->browser->followRedirect()->text());

        // One name: the rows are pair results with that guest - answered and added in one go
        $this->browser->request('POST', '/en/import/' . $imports['guests'] . '/not-added/people', [...$fields, 'action' => 'guests', 'names' => 'Ben <i>Bold</i>']);
        self::assertResponseStatusCodeSame(302);
        $batchId = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_batch WHERE import_id = :id', ['id' => $imports['guests']]);
        self::assertIsString($batchId);
        self::assertResponseRedirects('/en/import/' . $imports['guests'] . '/batches/' . $batchId);
        self::assertStringNotContainsString('Ben', (string) $this->browser->getResponse()->headers->get('Location'));
        // The same form again: the same batch
        $this->browser->request('POST', '/en/import/' . $imports['guests'] . '/not-added/people', [...$fields, 'action' => 'guests', 'names' => 'Ben <i>Bold</i>']);
        self::assertResponseRedirects('/en/import/' . $imports['guests'] . '/batches/' . $batchId);
        $this->work($batchId);
        self::assertSame([3, 3], [$this->batchNow($batchId)['rows_requested'], $this->batchNow($batchId)['results_added']]);
        $pairs = $this->pairingDatabase()->fetchAllAssociative("SELECT puzzling_type, team FROM puzzle_solving_time WHERE player_id = :id AND seconds_to_solve >= 3101 AND finished_at < '2023-05-01'", ['id' => $playerId]);
        self::assertCount(3, $pairs);

        foreach ($pairs as $pair) {
            self::assertSame('duo', $pair['puzzling_type']);
            self::assertIsString($pair['team']);
            self::assertStringContainsString('Ben <i>Bold<\/i>', $pair['team']);
        }

        // The card is gone with the rows
        self::assertCount(0, $this->browser->request('GET', '/en/import/' . $imports['guests'] . '/not-added')->filter('[data-testid="import-not-added-people"]'));

        // "They were solo"
        $crawler = $this->browser->request('GET', '/en/import/' . $imports['solo'] . '/not-added');
        $this->browser->request('POST', '/en/import/' . $imports['solo'] . '/not-added/people', [
            '_token' => $fields['_token'],
            'request_id' => (string) $crawler->filter('[data-testid="import-not-added-people"] input[name="request_id"]')->attr('value'),
            'action' => 'solo',
        ]);
        self::assertResponseStatusCodeSame(302);
        $soloBatch = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_batch WHERE import_id = :id', ['id' => $imports['solo']]);
        self::assertIsString($soloBatch);
        $this->work($soloBatch);
        self::assertSame(3, $this->batchNow($soloBatch)['results_added']);
        self::assertSame(3, $this->pairingCount("SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id AND puzzling_type = 'solo' AND finished_at >= '2023-05-01'", ['id' => $playerId]));

        // Somebody else's import: a 404, and without the token a 403
        $other = $this->seedPairingPlayer('peopleother');
        TestingLogin::asPlayer($this->browser, $other->id->toString());
        $this->browser->request('POST', '/en/import/' . $imports['solo'] . '/not-added/people', ['action' => 'solo', 'request_id' => '0193e7a0-0000-7000-8000-000000000021']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testPairsAndTeamsWithoutNamesAreAddedNowAndNamedLater(): void
    {
        $player = $this->seedPairingPlayer('later');
        $puzzle = $this->seedCataloguePuzzle('Zq Later Puzzle', 500, $this->seedBrand('Zqlater'));
        $playerId = $player->id->toString();
        $importId = $this->importedWorkbook($player, [
            ['Zq Later Puzzle', 500, '2023-04-01', 3001],
            ['Zq Later Puzzle', 500, '2023-04-02', 3102],
            ['Zq Later Puzzle', 500, '2023-04-03', 3203],
            ['Zq Later Puzzle', 500, '2023-04-04', 3304, 'Zoe'],
        ], peopleHeader: 'With');
        $this->pair($importId);
        $this->database->update('data_import_puzzle', ['choice' => 'catalogue', 'puzzle_id' => $puzzle], ['import_id' => $importId]);
        $rows = array_map(fn (int $number): string => $this->rowId($importId, $number), [2, 3, 4, 5]);
        [$pair, $team, $named, $solo] = [$rows[0], $rows[1], $rows[3], $rows[2]];
        $refused = "UPDATE data_import_row SET parsed = jsonb_set(parsed, '{type}', CAST(:type AS jsonb)), failure = 'people_do_not_fit_type' WHERE id = :id";
        // As a tag leaves them: a pair and a team of nobody named, and a "team" whose names do not fit it
        $this->database->executeStatement($refused, ['type' => '"duo"', 'id' => $pair]);
        $this->database->executeStatement($refused, ['type' => '"team"', 'id' => $team]);
        $this->database->executeStatement($refused, ['type' => '"team"', 'id' => $named]);
        // The answer reads the rows again: who solved the sheet's rows is known for these three as the tag says it
        $this->database->executeStatement("UPDATE data_import_row SET answers = jsonb_build_object('solving_type', jsonb_build_object('text', parsed ->> 'type', 'value', parsed ->> 'type')) WHERE id IN (:ids)", ['ids' => [$pair, $team, $named]], ['ids' => ArrayParameterType::STRING]);
        TestingLogin::asPlayer($this->browser, $playerId);

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/not-added');
        self::assertSame('3', $crawler->filter('[data-testid="import-not-added-people"]')->attr('data-rows'));
        self::assertSame("I'll add the names later - add them (2)", self::spaced($crawler->filter('[data-testid="import-not-added-people-later"]')->text()));

        $this->browser->request('POST', '/en/import/' . $importId . '/not-added/people', [
            '_token' => $this->token($crawler),
            'request_id' => (string) $crawler->filter('[data-testid="import-not-added-people"] input[name="request_id"]')->attr('value'),
            'action' => 'later',
        ]);
        self::assertResponseStatusCodeSame(302);
        $this->work($this->latestBatchId($importId));

        $results = $this->pairingDatabase()->fetchAllKeyValue("SELECT seconds_to_solve, puzzling_type || ': ' || (SELECT string_agg(guest_name, ', ' ORDER BY guest_name) FROM puzzling_team_member WHERE team_id = puzzling_team_id) FROM puzzle_solving_time WHERE player_id = :id ORDER BY seconds_to_solve", ['id' => $playerId]);
        self::assertSame([3001 => 'duo: Puzzle buddy', 3102 => 'team: Puzzle buddy 1, Puzzle buddy 2'], $results);

        // Zoe is never written over, the row nobody asked about is untouched, and there is nothing left to name later
        self::assertSame('people_do_not_fit_type', $this->rowNow($named)['failure']);
        self::assertNull($this->rowNow($solo)['failure']);
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/not-added');
        self::assertSame('1', $crawler->filter('[data-testid="import-not-added-people"]')->attr('data-rows'));
        self::assertCount(0, $crawler->filter('[data-testid="import-not-added-people-later"]'));
    }

    public function testRowsAreAnsweredForAPlayerWhoAskedUsAndNothingIsAddedByIt(): void
    {
        $importId = $this->importedWorkbook($this->seedPairingPlayer('byhand'), [
            ['Zq By Hand Puzzle', 500, '2023-04-01', 3001],
            ['Zq By Hand Puzzle', 500, '2023-04-02', 3102],
            ['Zq By Hand Puzzle', 500, '2023-04-03', 3203],
        ]);
        $rows = [$this->rowId($importId, 2), $this->rowId($importId, 3), $this->rowId($importId, 4)];
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $command = new CommandTester((new Application($kernel))->find('myspeedpuzzling:answer-import-rows'));

        self::assertSame(Command::INVALID, $command->execute(['importId' => $importId, 'rowIds' => [$rows[0]]]));
        self::assertSame(Command::INVALID, $command->execute(['importId' => $importId, 'rowIds' => [$rows[0]], '--with' => ['Ben'], '--leave-out' => true]));
        self::assertSame(Command::FAILURE, $command->execute(['importId' => $importId, 'rowIds' => [$rows[0]], '--status' => 'mine']));
        self::assertSame(Command::FAILURE, $command->execute(['importId' => $importId, 'rowIds' => [$rows[0]], '--type' => 'pair']));
        // All of them or none
        self::assertSame(Command::FAILURE, $command->execute(['importId' => $importId, 'rowIds' => [$rows[0], '0193e7a0-0000-7000-8000-000000000099'], '--with' => ['Ben']]));

        self::assertSame(Command::SUCCESS, $command->execute(['importId' => $importId, 'rowIds' => [$rows[0]], '--with' => ['Ben', 'Eva'], '--status' => 'result', '--type' => 'team']));
        self::assertStringContainsString('answered: 1 rows', $command->getDisplay());
        self::assertSame(Command::SUCCESS, $command->execute(['importId' => $importId, 'rowIds' => [$rows[1]], '--leave-out' => true]));

        self::assertSame(
            [['["Ben", "Eva"]', 'team', 'waiting'], ['[]', null, 'left_out'], ['[]', 'solo', 'waiting']],
            array_map(fn (string $row): array => array_values($this->pairingDatabase()->fetchAssociative("SELECT COALESCE(parsed ->> 'people', '[]') AS people, parsed ->> 'type' AS type, state FROM data_import_row WHERE id = :id", ['id' => $row]) ?: []), $rows),
        );
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM data_import_batch WHERE import_id = :id', ['id' => $importId]));
    }

    public function testTheButtonSaysWhatThisTapAddsWhenTheDailyGuardBites(): void
    {
        [$player, $importId] = $this->importWithResults('guard', 5);
        // The player's imports added 1,997 results today already: three are left of the day's 2,000
        $this->database->executeStatement(<<<SQL
INSERT INTO data_import_row (id, import_id, sheet_id, row_number, first_seen_version, last_seen_version, kind, parsed_version, state, add_as_separate, result_made, added_at, solving_time_id, batch_id)
SELECT gen_random_uuid(), base.import_id, base.sheet_id, 100000 + n, 1, 1, 'result', 1, 'added', false, false, :now, gen_random_uuid(), gen_random_uuid()
FROM (SELECT import_id, sheet_id FROM data_import_row WHERE import_id = :importId LIMIT 1) base
CROSS JOIN generate_series(1, 1997) AS n
SQL, ['importId' => $importId, 'now' => TestClock::FROZEN_NOW]);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        $counts = $crawler->filter('[data-testid="import-add-counts"]');
        self::assertSame(['3', '3', '2'], [$counts->attr('data-rows'), $counts->attr('data-results'), $counts->attr('data-later')]);
        self::assertSame('Add 3 of 5 now - the rest tomorrow', self::spaced($crawler->filter('[data-testid="import-add-button"]')->text()));
        self::assertStringContainsString('We add up to 2000 results a day. Today: 3. The other 2 can be added tomorrow - nothing is lost.', self::spaced($crawler->filter('[data-testid="import-add-daily-limit"]')->text()));

        $this->browser->request('POST', '/en/import/' . $importId . '/add', ['_token' => $this->token($crawler), 'request_id' => (string) $crawler->filter('input[name="request_id"]')->attr('value')]);
        $batchId = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_batch WHERE import_id = :id', ['id' => $importId]);
        self::assertIsString($batchId);
        // ... and that is what the engine queues
        self::assertSame(3, $this->batchNow($batchId)['rows_requested']);
    }

    public function testEqualRowsAreOneResultUntilThePlayerSaysThree(): void
    {
        $player = $this->seedPairingPlayer('equal');
        $this->seedCataloguePuzzle('Zq Equal Screens', 500, $this->seedBrand('Zqequalscreens'));

        [$import, $sheet] = $this->importOf($player);
        $standing = $this->resultRow($import, $sheet, 'Zq Equal Screens', 500, 'Zqequalscreens', '2024-01-01', 1800);
        $second = $this->resultRow($import, $sheet, 'Zq Equal Screens', 500, 'Zqequalscreens', '2024-01-01', 1800, ['occurrence' => 2]);
        $third = $this->resultRow($import, $sheet, 'Zq Equal Screens', 500, 'Zqequalscreens', '2024-01-01', 1800, ['occurrence' => 3]);
        $this->database->update('data_import_row', ['same_as_row_id' => $standing], ['id' => $second]);
        $this->database->update('data_import_row', ['same_as_row_id' => $standing], ['id' => $third]);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertSame(['3', '1', '2'], [$crawler->filter('[data-testid="import-add-counts"]')->attr('data-rows'), $crawler->filter('[data-testid="import-add-counts"]')->attr('data-results'), $crawler->filter('[data-testid="import-add-counts"]')->attr('data-already-yours')]);
        $group = $crawler->filter('[data-testid="import-add-equal-group"]');
        self::assertSame($standing, $group->filter('input[name="group"]')->attr('value'));
        $token = $this->token($crawler);

        // "They are 3 results"
        $this->browser->request('POST', '/en/import/' . $importId . '/add/confirm', ['_token' => $token, 'action' => 'separate', 'group' => $standing]);
        self::assertResponseRedirects('/en/import/' . $importId . '/add#equal-rows');
        self::assertSame(2, $this->pairingCount('SELECT COUNT(*) FROM data_import_row WHERE import_id = :id AND add_as_separate', ['id' => $importId]));
        $crawler = $this->browser->followRedirect();
        self::assertSame(['3', '3', '0'], [$crawler->filter('[data-testid="import-add-counts"]')->attr('data-rows'), $crawler->filter('[data-testid="import-add-counts"]')->attr('data-results'), $crawler->filter('[data-testid="import-add-counts"]')->attr('data-already-yours')]);
        self::assertSame('true', $crawler->filter('[data-testid="import-add-equal-group"]')->attr('data-separate'));
        self::assertSame('It is one result', self::spaced($crawler->filter('[data-testid="import-add-equal-switch"]')->text()));

        // ... back to one, and to three again: the answer is the player's to change until the rows are added
        $this->browser->request('POST', '/en/import/' . $importId . '/add/confirm', ['_token' => $token, 'action' => 'one', 'group' => $standing]);
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM data_import_row WHERE import_id = :id AND add_as_separate', ['id' => $importId]));
        $this->browser->request('POST', '/en/import/' . $importId . '/add/confirm', ['_token' => $token, 'action' => 'separate', 'group' => $standing]);
        // A group named by a row that is not the import's: nothing is written
        $this->browser->request('POST', '/en/import/' . $importId . '/add/confirm', ['_token' => $token, 'action' => 'one', 'group' => '0193e7a0-0000-7000-8000-000000000009']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(2, $this->pairingCount('SELECT COUNT(*) FROM data_import_row WHERE import_id = :id AND add_as_separate', ['id' => $importId]));

        $outcome = $this->addAndWork($importId, $player);
        self::assertSame([3, 3, 0], [$this->batchNow($outcome->id)['rows_added'], $this->batchNow($outcome->id)['results_added'], $this->batchNow($outcome->id)['rows_already_yours']]);
        self::assertSame(3, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player->id->toString()]));
    }

    public function testTheDonePageCountsByReasonAndTheRowsThatCouldNotBeAddedCanBeSettledFromTheirList(): void
    {
        $player = $this->seedPairingPlayer('reasons');
        $brand = $this->seedBrand('Zqreasons');
        $puzzle = $this->seedCataloguePuzzle('Zq Reasons Puzzle', 500, $brand);
        $this->seedCataloguePuzzle('Zq Reasons Other', 500, $brand);
        // The profile has this time on another day: the row may be the same solve written differently
        $this->typedResult($player, $puzzle, '2024-01-05', 1800);

        [$import, $sheet] = $this->importOf($player);
        $fine = $this->resultRow($import, $sheet, 'Zq Reasons Other', 500, 'Zqreasons', '2024-02-01', 2400);
        $similar = $this->resultRow($import, $sheet, 'Zq Reasons Puzzle', 500, 'Zqreasons', '2024-01-06', 1800);
        $said = $this->resultRow($import, $sheet, 'Zq Reasons Other', 500, 'Zqreasons', '2024-02-02', 2500, ['alreadyOnMsp' => true]);
        $pairOfNobody = $this->resultRow($import, $sheet, 'Zq Reasons Other', 500, 'Zqreasons', '2024-02-03', 2600, ['type' => 'duo']);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        $outcome = $this->addAndWork($importId, $player);
        $batchId = (string) $outcome->id;
        self::assertSame(['added', 'similar_result_exists', 'said_already_on_profile', 'people_do_not_fit_type'], [$this->rowNow($fine)['state'], $this->rowNow($similar)['failure'], $this->rowNow($said)['failure'], $this->rowNow($pairOfNobody)['failure']]);

        // Done: the counts by outcome and - per reason - how many rows, with a plain sentence each
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/batches/' . $batchId);
        $outcomeCard = $crawler->filter('[data-testid="import-batch-outcome"]');
        self::assertSame(['1', '0', '3'], [$outcomeCard->attr('data-added'), $outcomeCard->attr('data-already-yours'), $outcomeCard->attr('data-not-added')]);
        $reasons = [];
        $crawler->filter('[data-testid="import-batch-reason"]')->each(static function (Crawler $reason) use (&$reasons): void {
            $reasons[(string) $reason->attr('data-code')] = [$reason->attr('data-rows'), self::spaced($reason->filter('span')->text())];
        });
        ksort($reasons);
        self::assertSame(
            [
                'people_do_not_fit_type' => ['1', 'The row says pair or team and names nobody - or says solo and names people. Open the row and set who you solved with.'],
                'said_already_on_profile' => ['1', 'Your file says this result is already on MySpeedPuzzling, and we did not find it. Add it anyway if it is missing.'],
                'similar_result_exists' => ['1', 'Your profile already has a result of this puzzle that looks like this row - the same time on another day, or the same day with another time. If it is another solve, add it anyway.'],
            ],
            $reasons,
        );
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('rror', $crawler->filter('[data-testid="import-batch-page"]')->text());
        self::assertStringNotContainsString('nvalid', $content);
        self::assertSame('/en/import/' . $importId . '/not-added?batch=' . $batchId, $crawler->filter('[data-testid="import-batch-not-added-link"]')->attr('href'));
        // What waits is asked as question cards, ordered by what the player can do: one answer for the rows that
        // name nobody, one for "the file says they are here", then the possible duplicates one by one
        self::assertSame('3 rows wait for your answer.', self::spaced($crawler->filter('[data-testid="import-batch-wait"]')->text()));
        self::assertStringContainsString('These rows are not on your profile yet', $crawler->filter('[data-testid="import-batch-page"] [data-testid="import-explain-wait"]')->text());
        self::assertSame(
            ['import-group-people', 'import-group-said', 'import-group-one-by-one'],
            $crawler->filter('[data-testid="import-batch-page"] .card[data-testid^="import-group-"]')->each(static fn (Crawler $card): string => (string) $card->attr('data-testid')),
        );
        self::assertSame('1 row says pair or team and names nobody.', self::spaced($crawler->filter('[data-testid="import-group-people"] p')->text()));
        self::assertSame('/en/import/' . $importId . '/not-added?batch=' . $batchId . '#import-not-added-people', $crawler->filter('[data-testid="import-group-people-open"]')->attr('href'));
        self::assertStringContainsString('Your file says 1 result is on MySpeedPuzzling already - we did not find it.', self::spaced($crawler->filter('[data-testid="import-group-said"]')->text()));
        self::assertStringContainsString('A column of your file marks these results as already logged here', $crawler->filter('[data-testid="import-explain-said"]')->text());
        self::assertStringContainsString('Add it only if it is another solve.', $crawler->filter('[data-testid="import-explain-duplicate"]')->text());
        // ONE primary: the first card's button. "See my results" is quiet beside a question
        self::assertSame(['Say who you solved with'], $crawler->filter('[data-testid="import-batch-page"] .btn-primary')->each(static fn (Crawler $button): string => self::spaced($button->text())));
        self::assertStringContainsString('btn-outline-primary', (string) $crawler->filter('[data-testid="import-batch-profile"]')->attr('class'));
        // A question is asked once per file (slice 6): no "one more question may follow" on the page
        self::assertCount(0, $crawler->filter('[data-testid="import-batch-one-more"]'));

        // The list: each row with its reason and, where it helps, the way to settle it
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/not-added?batch=' . $batchId);
        self::assertResponseIsSuccessful();
        self::assertSame('3', $crawler->filter('[data-testid="import-not-added-page"]')->attr('data-rows'));
        $rows = [];
        $crawler->filter('[data-testid="import-not-added-row"]')->each(static function (Crawler $row) use (&$rows): void {
            $rows[(string) $row->attr('data-row-id')] = $row;
        });
        self::assertSame([$pairOfNobody, $said, $similar], array_keys($rows), 'Grouped by the reason');
        self::assertSame('Add it anyway', self::spaced($rows[$similar]->filter('[data-testid="import-not-added-anyway"]')->text()));
        // The result the question is about stands beside the row: the player's own, typed before
        self::assertSame('Already on your profile: 0:30:00 · 5 Jan 2024 · solo', self::spaced($rows[$similar]->filter('[data-testid="import-not-added-beside"]')->text()));
        self::assertCount(0, $rows[$said]->filter('[data-testid="import-not-added-beside"]'));
        self::assertSame('similar_result_exists', $rows[$similar]->filter('[data-testid="import-not-added-anyway"]')->attr('value'));
        self::assertCount(0, $rows[$pairOfNobody]->filter('[data-testid="import-not-added-anyway"]'));
        // The row's editor, which leads back to this list
        self::assertStringStartsWith(
            '/en/import/' . $importId . '/rows/' . $pairOfNobody . '?return=/en/import/' . $importId . '/not-added?batch',
            (string) $rows[$pairOfNobody]->filter('[data-testid="import-not-added-open"]')->attr('href'),
        );
        self::assertSame('Try again', self::spaced($rows[$pairOfNobody]->filter('[data-testid="import-not-added-again"]')->text()));
        // Every row's button has an id of its own
        $requestIds = $crawler->filter('[data-testid="import-not-added-row"] input[name="request_id"]')->each(static fn (Crawler $input): null|string => $input->attr('value'));
        self::assertCount(3, array_unique($requestIds));
        // The review names them too
        self::assertSame('/en/import/' . $importId . '/not-added', $this->browser->request('GET', '/en/import/' . $importId . '/add')->filter('[data-testid="not-ready-not-added"] a')->attr('href'));

        // "Add it anyway": the answer is written and the row is added by its own "Add"
        $fields = [
            '_token' => $this->token($crawler),
            'request_id' => (string) $rows[$similar]->filter('input[name="request_id"]')->attr('value'),
            'rows' => [$similar],
            'batch' => $batchId,
            'anyway' => 'similar_result_exists',
        ];
        $this->browser->request('POST', '/en/import/' . $importId . '/add', $fields);
        self::assertResponseStatusCodeSame(302);
        $second = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_batch WHERE import_id = :id AND id <> :first', ['id' => $importId, 'first' => $batchId]);
        self::assertIsString($second);
        self::assertResponseRedirects('/en/import/' . $importId . '/batches/' . $second);
        self::assertSame(['queued', ['similar_result_exists']], [$this->rowNow($similar)['state'], $this->wavedThrough($similar)]);
        self::assertSame(1, $this->batchNow($second)['rows_requested']);
        // The same press again: the same batch
        $this->browser->request('POST', '/en/import/' . $importId . '/add', $fields);
        self::assertResponseRedirects('/en/import/' . $importId . '/batches/' . $second);
        $this->work($second);
        self::assertSame('added', $this->rowNow($similar)['state']);
        self::assertSame(3, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player->id->toString()]));

        // A question that may not be waved through is never written as an answer: the row is only tried again
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/not-added');
        self::assertSame('2', $crawler->filter('[data-testid="import-not-added-page"]')->attr('data-rows'));
        $this->browser->request('POST', '/en/import/' . $importId . '/add', [
            '_token' => $fields['_token'],
            'request_id' => '0193e7a0-0000-7000-8000-000000000002',
            'rows' => [$pairOfNobody],
            'anyway' => 'people_do_not_fit_type',
        ]);
        self::assertResponseStatusCodeSame(302);
        self::assertSame([], $this->wavedThrough($pairOfNobody));

        // ... and a question the row was never asked is not waved through either, however the form is made up: the
        // row waits with "the file says it is on MySpeedPuzzling" - "a similar result exists" is not its question
        $this->work($this->latestBatchId($importId));
        $this->browser->request('POST', '/en/import/' . $importId . '/add', [
            '_token' => $fields['_token'],
            'request_id' => '0193e7a0-0000-7000-8000-000000000004',
            'rows' => [$said],
            'anyway' => 'similar_result_exists',
        ]);
        self::assertResponseStatusCodeSame(302);
        self::assertSame([], $this->wavedThrough($said));
    }

    public function testEveryRefusalCodeHasItsSentenceInEveryLanguage(): void
    {
        $translator = self::getContainer()->get('translator');

        $codes = [
            ...array_map(static fn (ImportRowRefusal $refusal): string => $refusal->value, ImportRowRefusal::cases()),
            ...array_map(static fn (ImportedResultRefusal $refusal): string => $refusal->value, ImportedResultRefusal::cases()),
            // What "Add" leaves for tomorrow (AddImportRowsHandler::SKIPPED_OVER_DAILY_LIMIT)
            'over_daily_limit',
        ];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $catalogue = $translator->getCatalogue($locale);
            $sentences = [];

            foreach (array_unique($codes) as $code) {
                self::assertTrue($catalogue->defines('data_import.reason.' . $code), sprintf('No sentence for "%s" in %s.', $code, $locale));
                $sentences[] = $catalogue->get('data_import.reason.' . $code);
            }

            self::assertCount(count(array_unique($codes)), array_unique($sentences), 'Every reason has a sentence of its own in ' . $locale);
        }

        // Neutral wording for a player's own data
        foreach (array_unique($codes) as $code) {
            self::assertDoesNotMatchRegularExpression('/\b(error|invalid|suspicious)\b/i', $translator->getCatalogue('en')->get('data_import.reason.' . $code), $code);
        }
    }

    public function testUndoOfARowABatchAndTheWholeImportKeepsWhatWasChangedSinceUnlessThePlayerSaysSo(): void
    {
        $player = $this->seedPairingPlayer('undo');
        $brand = $this->seedBrand('Zqundo');
        $this->seedCataloguePuzzle('Zq Undo One', 500, $brand);
        $this->seedCataloguePuzzle('Zq Undo Two', 500, $brand);
        $this->seedCataloguePuzzle('Zq Undo Three', 500, $brand);

        [$import, $sheet] = $this->importOf($player);
        $one = $this->resultRow($import, $sheet, 'Zq Undo One', 500, 'Zqundo', '2024-01-01', 1800);
        $two = $this->resultRow($import, $sheet, 'Zq Undo Two', 500, 'Zqundo', '2024-01-02', 1900, kind: DataImportRowKind::Both);
        $three = $this->resultRow($import, $sheet, 'Zq Undo Three', 500, 'Zqundo', '2024-01-03', 2000);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        $batchId = (string) $this->addAndWork($importId, $player)->id;
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        // What was added: each row with what it made and "Take back"
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/added?batch=' . $batchId);
        self::assertResponseIsSuccessful();
        self::assertSame('3', $crawler->filter('[data-testid="import-added-page"]')->attr('data-rows'));
        self::assertCount(3, $crawler->filter('[data-testid="import-added-row"]'));
        $rowTwo = $crawler->filter('[data-testid="import-added-row"][data-row-id="' . $two . '"]');
        self::assertStringContainsString('In your collection', $rowTwo->text());
        self::assertSame('/en/result/' . $this->rowNow($two)['solving_time_id'], $rowTwo->filter('[data-testid="import-added-result"]')->attr('href'));
        self::assertSame('/en/import/' . $importId . '/undo?row=' . $two, $rowTwo->filter('[data-testid="import-added-take-back"]')->attr('href'));

        // --- One row ---
        // The step before: what is removed and what is kept - looking removes nothing
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undo?row=' . $one);
        self::assertResponseIsSuccessful();
        self::assertSame(['rows', '1'], [$crawler->filter('[data-testid="import-undo-confirm-page"]')->attr('data-scope'), $crawler->filter('[data-testid="import-undo-confirm-page"]')->attr('data-rows')]);
        self::assertSame('1', $crawler->filter('[data-testid="import-undo-removes"]')->attr('data-results'));
        self::assertStringContainsString('Results you changed since the import stay on your profile.', $crawler->filter('[data-testid="import-undo-keeps"]')->text());
        self::assertSame('added', $this->rowNow($one)['state']);
        // A real form, no confirm() dialog
        $form = $crawler->filter('[data-testid="import-undo-form"]');
        self::assertSame(['/en/import/' . $importId . '/undo', 'post'], [$form->attr('action'), strtolower((string) $form->attr('method'))]);
        self::assertStringNotContainsString('data-turbo-confirm', $crawler->filter('[data-testid="import-undo-confirm-page"]')->html());
        self::assertCount(0, $form->filter('input[name="include_edited"]'));
        $token = $this->token($crawler);
        $fields = ['_token' => $token, 'request_id' => (string) $form->filter('input[name="request_id"]')->attr('value'), 'scope' => 'rows', 'row' => $one];

        $this->browser->request('POST', '/en/import/' . $importId . '/undo', $fields);
        self::assertResponseStatusCodeSame(302);
        $undoId = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_undo WHERE import_id = :id', ['id' => $importId]);
        self::assertIsString($undoId);
        self::assertResponseRedirects('/en/import/' . $importId . '/undos/' . $undoId . '?row=' . $one);
        // The same form again: the same Undo
        $this->browser->request('POST', '/en/import/' . $importId . '/undo', $fields);
        self::assertResponseRedirects('/en/import/' . $importId . '/undos/' . $undoId . '?row=' . $one);
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM data_import_undo WHERE import_id = :id', ['id' => $importId]));

        // It runs on the worker: the page follows it
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undos/' . $undoId);
        self::assertSame('running', $crawler->filter('[data-testid="import-undo-page"]')->attr('data-state'));
        self::assertSame('Undoing… 0 of 1', self::spaced($crawler->filter('[data-testid="import-adding-line"]')->text()));
        $this->browser->request('GET', '/en/import/' . $importId . '/undos/' . $undoId . '/progress');
        self::assertSame(['id' => $undoId, 'running' => true, 'paused' => false, 'total' => 1, 'done' => 0], json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
        $this->workUndo($undoId);

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undos/' . $undoId . '?row=' . $one);
        self::assertSame('finished', $crawler->filter('[data-testid="import-undo-page"]')->attr('data-state'));
        self::assertSame(['1', '1', '0'], [$crawler->filter('[data-testid="import-undo-outcome"]')->attr('data-rows'), $crawler->filter('[data-testid="import-undo-outcome"]')->attr('data-results'), $crawler->filter('[data-testid="import-undo-outcome"]')->attr('data-kept')]);
        self::assertStringContainsString('Rows ready again: 1.', $crawler->filter('[data-testid="import-undo-outcome"]')->text());
        // The row is ready again
        self::assertSame(['waiting', null], [$this->rowNow($one)['state'], $this->rowNow($one)['failure']]);
        self::assertSame('1', $this->browser->request('GET', '/en/import/' . $importId . '/add')->filter('[data-testid="import-add-counts"]')->attr('data-results'));

        // --- The batch, with a result the player changed since ---
        $editedResult = $this->rowNow($two)['solving_time_id'];
        $this->database->update('puzzle_solving_time', ['seconds_to_solve' => 1850], ['id' => $editedResult]);

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undo?batch=' . $batchId);
        self::assertSame(['batch', '2'], [$crawler->filter('[data-testid="import-undo-confirm-page"]')->attr('data-scope'), $crawler->filter('[data-testid="import-undo-confirm-page"]')->attr('data-rows')]);
        self::assertSame(['2', '1'], [$crawler->filter('[data-testid="import-undo-removes"]')->attr('data-results'), $crawler->filter('[data-testid="import-undo-removes"]')->attr('data-owned')]);
        $this->browser->request('POST', '/en/import/' . $importId . '/undo', [
            '_token' => $token,
            'request_id' => (string) $crawler->filter('[data-testid="import-undo-form"] input[name="request_id"]')->attr('value'),
            'scope' => 'batch',
            'batch' => $batchId,
            // Never taken for a batch, whatever a form sends
            'include_edited' => '1',
        ]);
        $batchUndo = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_undo WHERE import_id = :id AND id <> :first', ['id' => $importId, 'first' => $undoId]);
        self::assertIsString($batchUndo);
        self::assertResponseRedirects('/en/import/' . $importId . '/undos/' . $batchUndo);
        $this->workUndo($batchUndo);

        // The changed result stays - listed, with "Remove it too"
        self::assertSame(['added', 'waiting'], [$this->rowNow($two)['state'], $this->rowNow($three)['state']]);
        self::assertSame([$editedResult], array_column($this->resultsOf($player), 'id'));
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undos/' . $batchUndo);
        self::assertSame(['1', '1', '1'], [$crawler->filter('[data-testid="import-undo-outcome"]')->attr('data-rows'), $crawler->filter('[data-testid="import-undo-outcome"]')->attr('data-results'), $crawler->filter('[data-testid="import-undo-outcome"]')->attr('data-kept')]);
        $kept = $crawler->filter('[data-testid="import-undo-kept-row"]');
        self::assertSame([$two], $kept->each(static fn (Crawler $row): null|string => $row->attr('data-row-id')));
        self::assertSame('Remove it too', self::spaced($kept->filter('[data-testid="import-undo-remove-too"]')->text()));
        self::assertSame('1', $kept->filter('input[name="include_edited"]')->attr('value'));
        // The list of what was added says why it is still there
        self::assertCount(1, $this->browser->request('GET', '/en/import/' . $importId . '/added')->filter('[data-testid="import-added-kept"]'));

        // --- Everything the import added: the changed result still stays ---
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undo');
        self::assertSame(['import', '1'], [$crawler->filter('[data-testid="import-undo-confirm-page"]')->attr('data-scope'), $crawler->filter('[data-testid="import-undo-confirm-page"]')->attr('data-rows')]);
        $this->browser->request('POST', '/en/import/' . $importId . '/undo', ['_token' => $token, 'request_id' => (string) $crawler->filter('[data-testid="import-undo-form"] input[name="request_id"]')->attr('value'), 'scope' => 'import']);
        self::assertResponseStatusCodeSame(302);
        $importUndo = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_undo WHERE import_id = :id AND scope = :scope', ['id' => $importId, 'scope' => 'import']);
        self::assertIsString($importUndo);
        $this->workUndo($importUndo);
        self::assertSame([$editedResult], array_column($this->resultsOf($player), 'id'));

        // --- "Remove it too": the player's own word about this one row ---
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undos/' . $importUndo);
        $removeToo = $crawler->filter('[data-testid="import-undo-kept-row"] form');
        $this->browser->request('POST', '/en/import/' . $importId . '/undo', [
            '_token' => $token,
            'request_id' => (string) $removeToo->filter('input[name="request_id"]')->attr('value'),
            'scope' => 'rows',
            'row' => $two,
            'include_edited' => '1',
        ]);
        self::assertResponseStatusCodeSame(302);
        $last = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_undo WHERE import_id = :id AND include_edited', ['id' => $importId]);
        self::assertIsString($last);
        $this->workUndo($last);
        self::assertSame([], $this->resultsOf($player));
        self::assertSame('waiting', $this->rowNow($two)['state']);

        // Everything is taken back: the overview never says "what it holds is on your profile already" - nothing
        // is; the rows are ready again, and being done with the import stays a quiet second way. An import that
        // once added is kept (never discarded): its rows are how nothing is added twice
        $crawler = $this->browser->request('GET', '/en/import/' . $importId);
        $overview = self::spaced($crawler->filter('body')->text());
        self::assertStringNotContainsString('on your profile already', $overview);
        self::assertStringContainsString('Nothing of this file is on your profile now - the rows are ready to add again.', self::spaced($crawler->filter('[data-testid="import-finish-explain"]')->text()));
        self::assertStringContainsString("I'm done with this import", self::spaced($crawler->filter('[data-testid="import-finish-button"]')->text()));
        self::assertSame('data_import_add', $crawler->filter('[data-testid="import-flow-primary"]')->attr('data-route'));
        self::assertCount(0, $crawler->filter('[data-testid="discard-import"]'));
        // Imports home says the same number as the overview
        $card = $this->browser->request('GET', '/en/import')->filter('[data-testid="data-import"]');
        self::assertSame(['3 rows ready to add'], $card->filter('[data-testid="data-import-status-line"]')->each(static fn (Crawler $line): string => self::spaced($line->text())));

        // Nothing is left to take back: said so, without a form - and a POST starts nothing
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undo');
        self::assertCount(1, $crawler->filter('[data-testid="import-undo-nothing"]'));
        self::assertCount(0, $crawler->filter('[data-testid="import-undo-form"]'));
        $this->browser->request('POST', '/en/import/' . $importId . '/undo', ['_token' => $token, 'request_id' => '0193e7a0-0000-7000-8000-000000000003', 'scope' => 'import']);
        self::assertResponseRedirects('/en/import/' . $importId . '/added');
        self::assertStringContainsString('There is nothing to undo here.', $this->browser->followRedirect()->text());
    }

    public function testAfterTakingBackARowItsPuzzlesPairingCanBeForgotten(): void
    {
        $player = $this->seedPairingPlayer('forget');
        $catalogue = $this->seedCataloguePuzzle('Zq Forget Puzzle', 500, $this->seedBrand('Zqforget'));

        [$import, $sheet] = $this->importOf($player);
        $row = $this->resultRow($import, $sheet, 'Zq Forget Puzzle', 500, 'Zqforget', '2024-01-01', 1800);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        $this->addAndWork($importId, $player);
        $undo = $this->undo($importId, $player, DataImportUndoScope::Rows, rowIds: [$row]);
        $importPuzzle = $this->importPuzzle($importId, 'Zq Forget Puzzle');
        self::assertSame(['catalogue', $catalogue], [$importPuzzle['choice'], $importPuzzle['puzzle_id']]);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        // Undo keeps the decision: the page of a single row's take-back offers to forget it
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undos/' . $undo->id . '?row=' . $row);
        $forget = $crawler->filter('[data-testid="import-undo-wrong-puzzle"] form');
        self::assertSame('/en/import/' . $importId . '/rows/' . $row . '/forget-pairing', $forget->attr('action'));
        self::assertSame('Forget the match and pick again', self::spaced($forget->filter('[data-testid="import-forget-pairing"]')->text()));

        $this->browser->request('POST', '/en/import/' . $importId . '/rows/' . $row . '/forget-pairing', ['_token' => $this->token($crawler)]);
        self::assertResponseRedirects('/en/import/' . $importId . '/puzzle/' . $importPuzzle['id']);
        self::assertSame(['undecided', null], [$this->importPuzzle($importId, 'Zq Forget Puzzle')['choice'], $this->importPuzzle($importId, 'Zq Forget Puzzle')['puzzle_id']]);
        // ... also for the next file: remembered as "not this puzzle"
        self::assertSame('not_this_puzzle', $this->database->fetchOne('SELECT choice FROM import_puzzle_decision WHERE player_id = :id', ['id' => $player->id->toString()]));
        // The row waits for its puzzle now - it is not ready any more
        self::assertSame('1', $this->browser->request('GET', '/en/import/' . $importId . '/add')->filter('[data-testid="not-ready-undecided"]')->attr('data-rows'));

        // Without the row named (a batch's or an import's take-back) the page leads to the puzzles instead
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/undos/' . $undo->id);
        self::assertCount(0, $crawler->filter('[data-testid="import-forget-pairing"]'));
        self::assertSame('/en/import/' . $importId . '/puzzles', $crawler->filter('[data-testid="import-undo-wrong-puzzle"] a')->attr('href'));
    }

    public function testEveryRouteIsNotFoundForAnotherPlayerAndEveryPostNeedsItsToken(): void
    {
        [$owner, $importId, $rowIds] = $this->importWithResults('owner', 2);
        $batchId = (string) $this->addAndWork($importId, $owner)->id;
        $undoId = (string) $this->undo($importId, $owner, DataImportUndoScope::Rows, rowIds: [$rowIds[0]])->id;
        [$other, $otherImportId, $otherRowIds] = $this->importWithResults('other', 1);
        $otherBatchId = (string) $this->addAndWork($otherImportId, $other)->id;
        $otherUndoId = (string) $this->undo($otherImportId, $other, DataImportUndoScope::Import)->id;

        $gets = [
            '/add', '/add/times', '/batches/' . $batchId, '/batches/' . $batchId . '/progress', '/added', '/added?batch=' . $batchId,
            '/not-added', '/undo', '/undo?batch=' . $batchId, '/undo?row=' . $rowIds[1], '/undos/' . $undoId, '/undos/' . $undoId . '/progress',
        ];
        $posts = [
            '/add' => ['request_id' => '0193e7a0-0000-7000-8000-00000000000a'],
            '/add/confirm' => ['action' => 'right', 'rows' => [$rowIds[0]]],
            '/undo' => ['request_id' => '0193e7a0-0000-7000-8000-00000000000b', 'scope' => 'import'],
            '/rows/' . $rowIds[1] . '/forget-pairing' => [],
        ];

        // The owner reaches every one of them
        TestingLogin::asPlayer($this->browser, $owner->id->toString());

        foreach ($gets as $path) {
            $this->browser->request('GET', '/en/import/' . $importId . $path);
            self::assertResponseIsSuccessful($path);
        }

        // A POST without its token is refused before anything is read
        foreach ($posts as $path => $fields) {
            $this->browser->request('POST', '/en/import/' . $importId . $path, $fields);
            self::assertResponseStatusCodeSame(403, $path);
        }

        // Somebody else: every page a 404 - also with the ids of their own batch, undo or row mixed in
        TestingLogin::asPlayer($this->browser, $other->id->toString());
        $token = $this->token($this->browser->request('GET', '/en/import/' . $otherImportId . '/add'));

        foreach ($gets as $path) {
            $this->browser->request('GET', '/en/import/' . $importId . $path);
            self::assertResponseStatusCodeSame(404, $path);
        }

        foreach (['/batches/' . $batchId, '/batches/' . $batchId . '/progress', '/added?batch=' . $batchId, '/undo?batch=' . $batchId, '/undo?row=' . $rowIds[1], '/undos/' . $undoId, '/undos/' . $undoId . '/progress'] as $path) {
            $this->browser->request('GET', '/en/import/' . $otherImportId . $path);
            self::assertContains($this->browser->getResponse()->getStatusCode(), $path === '/added?batch=' . $batchId ? [200] : [404], $path);
        }

        // (a foreign batch's id on one's own list shows none of its rows)
        self::assertSame('0', $this->browser->request('GET', '/en/import/' . $otherImportId . '/added?batch=' . $batchId)->filter('[data-testid="import-added-page"]')->attr('data-rows'));

        foreach ($posts as $path => $fields) {
            $this->browser->request('POST', '/en/import/' . $importId . $path, [...$fields, '_token' => $token]);
            self::assertResponseStatusCodeSame(404, $path);
        }

        // ... and their own import with the owner's row or batch: nothing of the owner's is touched
        $this->browser->request('POST', '/en/import/' . $otherImportId . '/undo', ['_token' => $token, 'request_id' => '0193e7a0-0000-7000-8000-00000000000c', 'scope' => 'batch', 'batch' => $batchId]);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('POST', '/en/import/' . $otherImportId . '/undo', ['_token' => $token, 'request_id' => '0193e7a0-0000-7000-8000-00000000000d', 'scope' => 'rows', 'row' => $rowIds[1]]);
        self::assertResponseRedirects('/en/import/' . $otherImportId . '/added');
        $this->browser->request('POST', '/en/import/' . $otherImportId . '/add', ['_token' => $token, 'request_id' => '0193e7a0-0000-7000-8000-00000000000e', 'rows' => [$rowIds[1]]]);
        self::assertResponseRedirects('/en/import/' . $otherImportId . '/not-added');
        self::assertSame('added', $this->rowNow($rowIds[1])['state']);
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $owner->id->toString()]));
        self::assertSame([$otherBatchId, $otherUndoId, 1], [$otherBatchId, $otherUndoId, count($otherRowIds)]);

        // Nobody signed in: the sign-in page
        $this->browser->restart();
        $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertResponseStatusCodeSame(302);
    }

    public function testTheScreensCostTheSameForThreeRowsAndForSixty(): void
    {
        $budgets = [];

        foreach (['few' => 3, 'many' => 60] as $size => $rows) {
            [$player, $importId] = $this->importWithResults('budget' . $size, $rows);
            TestingLogin::asPlayer($this->browser, $player->id->toString());

            $budgets[$size]['review'] = $this->statements('/en/import/' . $importId . '/add');
            $budgets[$size]['card'] = $this->statements('/en/import/' . $importId);
            $batchId = (string) $this->addAndWork($importId, $player)->id;
            self::assertSame($rows, $this->batchNow($batchId)['results_added']);

            $budgets[$size]['done'] = $this->statements('/en/import/' . $importId . '/batches/' . $batchId);
            $budgets[$size]['progress'] = $this->statements('/en/import/' . $importId . '/batches/' . $batchId . '/progress');
            $budgets[$size]['added'] = $this->statements('/en/import/' . $importId . '/added');
            $budgets[$size]['not-added'] = $this->statements('/en/import/' . $importId . '/not-added');
            $budgets[$size]['undo-step'] = $this->statements('/en/import/' . $importId . '/undo?batch=' . $batchId);
            $undoId = (string) $this->undo($importId, $player, DataImportUndoScope::Batch, batchId: $batchId)->id;
            $budgets[$size]['undone'] = $this->statements('/en/import/' . $importId . '/undos/' . $undoId);
            $budgets[$size]['home'] = $this->statements('/en/import');
        }

        self::assertSame($budgets['few'], $budgets['many'], 'the number of statements must not grow with the rows');

        // The larger import's list is a page of fifty of its sixty rows
        [$player, $importId] = $this->importWithResults('budgetpage', 60);
        $this->addAndWork($importId, $player);
        TestingLogin::asPlayer($this->browser, $player->id->toString());
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/added');
        self::assertCount(50, $crawler->filter('[data-testid="import-added-row"]'));
        self::assertSame('/en/import/' . $importId . '/added?page=2', $crawler->filter('.page-numbers [rel="next"]')->attr('href'));
        self::assertCount(10, $this->browser->request('GET', '/en/import/' . $importId . '/added?page=2')->filter('[data-testid="import-added-row"]'));
        // A page past the end is the last one
        self::assertCount(10, $this->browser->request('GET', '/en/import/' . $importId . '/added?page=99')->filter('[data-testid="import-added-row"]'));
        // A filter is paged in SQL too, and its pages keep it; the search narrows the pages as well
        $filtered = $this->browser->request('GET', '/en/import/' . $importId . '/added?makes=results');
        self::assertSame(['60', '50'], [$filtered->filter('[data-testid="import-added-page"]')->attr('data-total'), (string) $filtered->filter('[data-testid="import-added-row"]')->count()]);
        self::assertSame('/en/import/' . $importId . '/added?makes=results&page=2', $filtered->filter('.page-numbers [rel="next"]')->attr('href'));
        self::assertCount(10, $this->browser->request('GET', '/en/import/' . $importId . '/added?makes=results&q=budgetpage&page=2')->filter('[data-testid="import-added-row"]'));
        self::assertCount(0, $this->browser->request('GET', '/en/import/' . $importId . '/added?makes=wish')->filter('[data-testid="import-added-row"]'));

        // What the screens themselves read, on top of what every signed-in page loads: the review - the import, the
        // summary, the sheets, the sample, the equal rows, the rows already yours, the people of the file (stage 6d);
        // the done page (+ the photos the file links to, photos.md) - the import and
        // the batch (2; +1 with rows that could not be added)
        // the batch, and what is left of the import (3; +1 with rows that could not be added); "What this import
        // added" - the import, its counts, what the filters offer, a page of rows (4); the rows that wait - 5;
        // the step before an Undo - the import, the batch, what would be taken back (3); an Undo - the import and
        // the Undo (2; +1 with results it kept); Imports home - the imports and where each stands (2)
        $signedIn = $budgets['few']['home'] - 2;
        self::assertSame(
            ['review' => $signedIn + 5, 'done' => $signedIn + 4, 'added' => $signedIn + 4, 'not-added' => $signedIn + 5, 'undo-step' => $signedIn + 3, 'undone' => $signedIn + 2],
            array_intersect_key($budgets['few'], ['review' => 1, 'done' => 1, 'added' => 1, 'not-added' => 1, 'undo-step' => 1, 'undone' => 1]),
        );
        // The progress the live line asks for: one statement on top of the session's own
        self::assertLessThan($budgets['few']['done'], $budgets['few']['progress']);
    }

    public function testImportsHomeSaysWhatAnImportAddedAndAnImportThatAddedIsKeptNotDiscarded(): void
    {
        [$player, $importId] = $this->importWithResults('home', 2);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        // Before anything was added: the import can be discarded, and home says nothing about adding
        $crawler = $this->browser->request('GET', '/en/import/' . $importId);
        self::assertCount(1, $crawler->filter('button[data-testid="discard-import"]'));
        $token = $this->token($crawler);
        // Imports home: ONE sentence of status and ONE button a card - before anything was added, what is ready
        $card = $this->browser->request('GET', '/en/import')->filter('[data-testid="data-import"]');
        self::assertSame(['2 rows ready to add'], $card->filter('[data-testid="data-import-status-line"]')->each(static fn (Crawler $line): string => self::spaced($line->text())));
        self::assertSame(['Check and add', '/en/import/' . $importId . '/add'], [self::spaced($card->filter('[data-testid="data-import-button"]')->text()), $card->filter('[data-testid="data-import-button"]')->attr('href')]);

        // While it adds: said on home, with the way to how far it is
        $outcome = $this->add($importId, $player);
        $card = $this->browser->request('GET', '/en/import')->filter('[data-testid="data-import"]');
        self::assertSame(['Being added to your profile right now.'], $card->filter('[data-testid="data-import-status-line"]')->each(static fn (Crawler $line): string => self::spaced($line->text())));
        self::assertSame(['See how far it is', '/en/import/' . $importId . '/batches/' . $outcome->id], [self::spaced($card->filter('[data-testid="data-import-button"]')->text()), $card->filter('[data-testid="data-import-button"]')->attr('href')]);
        $this->work($outcome->id);

        // Added, nothing left: the day it was added, and a quiet button
        $card = $this->browser->request('GET', '/en/import')->filter('[data-testid="data-import"]');
        self::assertMatchesRegularExpression('/^Added 2 on .+\.$/', self::spaced($card->filter('[data-testid="data-import-status"]')->text()));
        self::assertSame(['See what was added', '/en/import/' . $importId . '/added'], [self::spaced($card->filter('[data-testid="data-import-button"]')->text()), $card->filter('[data-testid="data-import-button"]')->attr('href')]);
        self::assertStringContainsString('btn-outline-primary', (string) $card->filter('[data-testid="data-import-button"]')->attr('class'));
        self::assertCount(0, $card->filter('.badge, .label-pill'));

        // The import's page: no Discard - it says what is kept, and how to take back what was added
        $crawler = $this->browser->request('GET', '/en/import/' . $importId);
        self::assertCount(0, $crawler->filter('[data-testid="discard-import"]'));
        $keptCard = $crawler->filter('[data-testid="import-kept"]');
        self::assertStringContainsString('It stays in your list so the same rows are never added twice and you can undo them.', self::spaced($keptCard->text()));
        self::assertSame('/en/import/' . $importId . '/undo', $keptCard->filter('[data-testid="import-undo-import"]')->attr('href'));
        self::assertStringContainsString('Added so far - results: 2', self::spaced($crawler->filter('[data-testid="import-ready-added"]')->text()));

        // A page that was open before the "Add" still has the button: said plainly, nothing is discarded or removed
        $this->browser->request('POST', '/en/import/' . $importId . '/discard', ['_token' => $token]);
        self::assertResponseRedirects('/en/import/' . $importId);
        self::assertStringContainsString('This import stays in your list', $this->browser->followRedirect()->text());
        self::assertSame('setting_up', $this->database->fetchOne('SELECT status FROM data_import WHERE id = :id', ['id' => $importId]));
        self::assertSame(2, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player->id->toString()]));
    }

    /**
     * An import of a new player with $rows ready results of one made-up puzzle, each on its own day.
     *
     * @return array{Player, string, list<string>} the player, the import's id, the rows' ids
     */
    private function importWithResults(string $name, int $rows): array
    {
        $player = $this->seedPairingPlayer($name);
        $marker = 'Zq' . ucfirst($name);
        $this->seedCataloguePuzzle($marker . ' Puzzle', 500, $this->seedBrand($marker . 'brand'));

        [$import, $sheet] = $this->importOf($player);
        $rowIds = [];

        for ($row = 0; $row < $rows; $row++) {
            $rowIds[] = $this->resultRow($import, $sheet, $marker . ' Puzzle', 500, $marker . 'brand', (new DateTimeImmutable('2023-01-01'))->modify('+' . $row . ' days')->format('Y-m-d'), 3000 + $row);
        }

        $this->pair($import);
        $this->sheetsAreRead($import->id->toString());

        return [$player, $import->id->toString(), $rowIds];
    }

    public function testASheetCalledPairsAsksIsNeverSoloByDefaultAndIsAddedAsPairResultsWithThePartner(): void
    {
        $player = $this->seedPairingPlayer('pairsheet');
        $partner = $this->seedPairingPlayer('pairpartner');
        $puzzle = $this->seedCataloguePuzzle('Zq Pairs Puzzle', 500, $this->seedBrand('Zqpairs'));
        $playerId = $player->id->toString();

        // "500 piece Pairs": no column for the partner - the sandbox's own case
        $importId = $this->importedWorkbook($player, [
            ['Zq Pairs Puzzle', 500, '2023-04-01', 3001],
            ['Zq Pairs Puzzle', 500, '2023-04-02', 3101],
        ], '500 piece Pairs');
        $sheetId = $this->onlySheetId($importId);
        self::assertSame(['sheet_solving_type' => ['choices' => '["solo", "duo", "team"]', 'suggested' => 'duo']], $this->sheetQuestions($importId));

        // Until it is answered the results wait - they are neither solo nor ready
        self::assertSame(
            [['type_open', 'true'], ['type_open', 'true']],
            $this->database->fetchAllNumeric("SELECT problems -> 0 ->> 'code', problems -> 0 ->> 'waiting' FROM data_import_row WHERE import_id = :id AND row_number > 1 ORDER BY row_number", ['id' => $importId]),
        );
        $this->pair($importId);
        $this->database->update('data_import_puzzle', ['choice' => 'catalogue', 'puzzle_id' => $puzzle], ['import_id' => $importId]);
        TestingLogin::asPlayer($this->browser, $playerId);
        self::assertSame(0, $this->addSummary($importId, $playerId)->rowsReady);

        // The sheet's page asks, by the sheet's name, with nothing chosen - and takes the partner on the same card
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/sheets/' . $sheetId);
        self::assertResponseIsSuccessful();
        $question = $crawler->filter('[data-testid="import-question"][data-question="sheet_solving_type"]');
        self::assertStringContainsString('This sheet is called “500 piece Pairs”. Are these pair or team results?', self::spaced($question->text()));
        self::assertCount(0, $question->filter('input[type="radio"][checked]'));
        self::assertCount(1, $question->filter('input[name="sheet_partner"]'));
        self::assertCount(1, $crawler->filter('input[name="sheet_partner"]'));

        // "Pair results", with the partner's code for the whole sheet
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmImportMapping(
            $importId,
            $playerId,
            $sheetId,
            $this->pairingCount('SELECT mapping_version FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]),
            answers: ['sheet_solving_type' => 'duo'],
            sheetWide: ['partner' => '#' . $partner->code],
        ));
        $this->workImportsQueue();
        self::assertSame(
            [['duo', '#' . $partner->code, null], ['duo', '#' . $partner->code, null]],
            $this->database->fetchAllNumeric("SELECT parsed ->> 'type', parsed -> 'people' ->> 0, problems FROM data_import_row WHERE import_id = :id AND row_number > 1 ORDER BY row_number", ['id' => $importId]),
        );
        $this->pair($importId);
        $this->database->update('data_import_puzzle', ['choice' => 'catalogue', 'puzzle_id' => $puzzle], ['import_id' => $importId]);

        // The review says what the sheet is added as, before the tap - and who the people are
        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertResponseIsSuccessful();
        $as = $crawler->filter('[data-testid="import-add-sheet-as"]');
        self::assertSame(['2', '0', '2', '0'], [$as->attr('data-results'), $as->attr('data-solo'), $as->attr('data-duo'), $as->attr('data-team')]);
        self::assertSame('2 pair results with #' . $partner->code . ' (player)', self::spaced($as->text()));
        self::assertStringContainsString('The result also appears on their profile, as a pair or team result with you.', $crawler->filter('[data-testid="import-explain-player-partner"]')->text());
        $people = $crawler->filter('[data-testid="import-add-people"]');
        self::assertSame(['1', '1', '0'], [$people->attr('data-people'), $people->attr('data-players'), $people->attr('data-unanswered')]);
        self::assertSame('/en/import/' . $importId . '/people', $people->filter('[data-testid="import-add-people-link"]')->attr('href'));

        $this->addAndWork($importId, $playerId);

        $results = $this->resultsOf($playerId);
        self::assertSame(['duo', 'duo'], array_column($results, 'puzzling_type'));
        self::assertSame(2, $this->pairingCount(
            'SELECT COUNT(*) FROM puzzling_team_member member INNER JOIN puzzle_solving_time result ON result.puzzling_team_id = member.team_id WHERE member.player_id = :partner AND result.player_id = :player',
            ['partner' => $partner->id->toString(), 'player' => $playerId],
        ));
    }

    public function testAPeopleColumnWinsOverTheSheetsTitleAndAnAnswerOfSoloIsNotAskedAgain(): void
    {
        $player = $this->seedPairingPlayer('titlecolumn');
        $this->seedCataloguePuzzle('Zq Title Puzzle', 500, $this->seedBrand('Zqtitle'));

        // A column names the people: the rows say it themselves, the title is not asked about
        $withColumn = $this->importedWorkbook($player, [
            ['Zq Title Puzzle', 500, '2023-04-01', 3001, 'Ana'],
            ['Zq Title Puzzle', 500, '2023-04-02', 3101, 'Ana, Ben'],
            ['Zq Title Puzzle', 500, '2023-04-03', 3201],
        ], 'Pairs', 'With');
        self::assertSame([], $this->sheetQuestions($withColumn));
        self::assertSame(['duo', 'team', 'solo'], $this->database->fetchFirstColumn("SELECT parsed ->> 'type' FROM data_import_row WHERE import_id = :id AND row_number > 1 ORDER BY row_number", ['id' => $withColumn]));

        // A title that says nothing asks nothing; "Solo" neither
        foreach (['Results', 'Solo 2023'] as $title) {
            $quiet = $this->importedWorkbook($this->seedPairingPlayer('titlequiet'), [['Zq Title Puzzle', 500, '2023-05-01', 3301]], $title);
            self::assertSame([], $this->sheetQuestions($quiet), $title);
            self::assertSame(['solo'], $this->database->fetchFirstColumn("SELECT parsed ->> 'type' FROM data_import_row WHERE import_id = :id AND row_number > 1", ['id' => $quiet]), $title);
        }

        // Two kinds in the title, a pair word beside other words: asked all the same - with nothing suggested where
        // the title says both
        foreach (['Pairs and Teams' => null, 'Doubles - single sitting' => 'duo', 'Pairs with Sam' => 'duo'] as $title => $suggested) {
            $asking = $this->importedWorkbook($this->seedPairingPlayer('titleasks'), [['Zq Title Puzzle', 500, '2023-05-01', 3301]], $title);
            self::assertSame(['sheet_solving_type' => ['choices' => '["solo", "duo", "team"]', 'suggested' => $suggested]], $this->sheetQuestions($asking), $title);
            self::assertSame(['type_open'], $this->database->fetchFirstColumn("SELECT problems -> 0 ->> 'code' FROM data_import_row WHERE import_id = :id AND row_number > 1", ['id' => $asking]), $title);
        }

        // "Týmy": asked - and "solo" is an answer like any other, kept: the sheet does not ask again
        $player = $this->seedPairingPlayer('titleteams');
        $playerId = $player->id->toString();
        $teams = $this->importedWorkbook($player, [['Zq Title Puzzle', 500, '2023-06-01', 3401]], 'Týmy');
        $sheetId = $this->onlySheetId($teams);
        self::assertSame('team', $this->sheetQuestions($teams)['sheet_solving_type']['suggested'] ?? null);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmImportMapping($teams, $playerId, $sheetId, $this->pairingCount('SELECT mapping_version FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]), answers: ['sheet_solving_type' => 'solo']));
        $this->workImportsQueue();
        self::assertSame([], $this->sheetQuestions($teams));
        self::assertSame([['solo', null]], $this->database->fetchAllNumeric("SELECT parsed ->> 'type', problems FROM data_import_row WHERE import_id = :id AND row_number > 1", ['id' => $teams]));
    }

    private function onlySheetId(string $importId): string
    {
        $sheetId = $this->database->fetchOne('SELECT id FROM data_import_sheet WHERE import_id = :id', ['id' => $importId]);
        self::assertIsString($sheetId);

        return $sheetId;
    }

    /**
     * What the import's one sheet asks: question type => its choices (as stored) and what it suggests.
     *
     * @return array<string, array{choices: string, suggested: null|string}>
     */
    private function sheetQuestions(string $importId): array
    {
        /** @var list<array{type: string, choices: string, suggested: null|string}> $questions */
        $questions = $this->database->fetchAllAssociative(
            "SELECT question ->> 'type' AS type, CAST(question -> 'choices' AS TEXT) AS choices, question ->> 'suggested' AS suggested FROM data_import_sheet sheet CROSS JOIN LATERAL jsonb_array_elements(sheet.mapping -> 'questions') AS question WHERE sheet.import_id = :id",
            ['id' => $importId],
        );
        $asked = [];

        foreach ($questions as $question) {
            $asked[$question['type']] = ['choices' => $question['choices'], 'suggested' => $question['suggested']];
        }

        return $asked;
    }

    private function addSummary(string $importId, string $playerId): ImportAddSummary
    {
        return self::getContainer()->get(GetImportAddScreen::class)->summary($importId, $playerId);
    }

    private function latestBatchId(string $importId): string
    {
        $id = $this->database->fetchOne('SELECT id FROM data_import_batch WHERE import_id = :id ORDER BY started_at DESC, id DESC LIMIT 1', ['id' => $importId]);
        self::assertIsString($id);

        return $id;
    }

    private function rowId(string $importId, int $rowNumber): string
    {
        $id = $this->database->fetchOne('SELECT id FROM data_import_row WHERE import_id = :id AND row_number = :row', ['id' => $importId, 'row' => $rowNumber]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * The scenario's sheet stands for one that is mapped and read.
     */
    private function sheetsAreRead(string $importId): void
    {
        $this->database->executeStatement('UPDATE data_import_sheet SET parsed_version = 1, mapping_version = 1 WHERE import_id = :id', ['id' => $importId]);
    }

    /**
     * The statements of a page's second request.
     */
    private function statements(string $path): int
    {
        $this->browser->request('GET', $path);
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', $path);
        self::assertResponseIsSuccessful($path);

        return $this->queryCount($this->browser);
    }

    /**
     * Every address of the page (links, forms, frames) that holds one of the words - nothing of a file may.
     *
     * @param list<string> $words
     *
     * @return list<string>
     */
    private static function addressesNaming(Crawler $page, array $words): array
    {
        $addresses = array_merge(
            $page->filter('[data-testid="import-add-page"] a')->each(static fn (Crawler $link): string => (string) $link->attr('href')),
            $page->filter('[data-testid="import-add-page"] form')->each(static fn (Crawler $form): string => (string) $form->attr('action')),
            $page->filter('[data-testid="import-add-page"] turbo-frame[src]')->each(static fn (Crawler $frame): string => (string) $frame->attr('src')),
        );

        return array_values(array_filter($addresses, static fn (string $address): bool => array_any($words, static fn (string $word): bool => str_contains($address, $word))));
    }

    /**
     * The questions the player waved through on the row - for the row as it reads now.
     *
     * @return list<string>
     */
    private function wavedThrough(string $rowId): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $row = $entityManager->find(DataImportRow::class, $rowId);
        self::assertNotNull($row);
        $puzzleId = $this->database->fetchOne('SELECT puzzle_id FROM data_import_puzzle WHERE id = :id', ['id' => $row->importPuzzleId?->toString()]);
        $waved = array_values(array_filter(
            ['similar_result_exists', 'somebody_elses_result', 'said_already_on_profile', 'unusual_time'],
            static fn (string $code): bool => $row->isWavedThrough($code, is_string($puzzleId) ? $puzzleId : null),
        ));
        $entityManager->clear();

        return $waved;
    }

    private function token(Crawler $page): string
    {
        return (string) $page->filter('form[action*="/import/"] input[name="_token"]')->first()->attr('value');
    }

    private static function spaced(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
