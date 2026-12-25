<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\DataImport;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\DataImport;
use SpeedPuzzling\Web\Entity\DataImportSheet;
use SpeedPuzzling\Web\Query\GetImportAddScreen;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\MessageHandler\DataImport\ImportAddingScenario;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\DataImportRowKind;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Slice 2 of the import's guided flow (docs/features/data-import/guided-flow.md §5.9, §7): "Check and add" says how
 * every sheet was read before the button, and "What will be added" lists exactly the rows an "Add" then queues -
 * each with "Don't import" (the row's own "leave it out", AnswerImportRows) and "Put back", for a row, for every
 * row of a puzzle and for a whole sheet. The pages are driven as a browser drives them; the worker's turns are taken
 * by hand. Every puzzle, person and row here is made up.
 */
final class ImportAddListTest extends WebTestCase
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

    public function testTheListIsExactlyWhatAnAddThenQueues(): void
    {
        $player = $this->seedPairingPlayer('listqueue');
        $brand = $this->seedBrand('Zqlist');
        $harbour = $this->seedCataloguePuzzle('Zq List Harbour', 500, $brand);
        $this->seedCataloguePuzzle('Zq List Meadow', 1000, $brand);
        $this->seedCataloguePuzzle('Zq List Orchard', 750, $brand);
        $this->seedCataloguePuzzle('Zq List Wish', 2000, $brand);
        $this->seedCataloguePuzzle('Zq List Twin', 500, $this->seedBrand('Zqlistone'));
        $this->seedCataloguePuzzle('Zq List Twin', 500, $this->seedBrand('Zqlisttwo'));
        // A result typed by hand before the file came: its row adds nothing, and is queued all the same
        $this->typedResult($player, $harbour, '2020-01-10', 6000);

        [$import, $results] = $this->importOf($player);
        $collection = $this->sheet($import, 1, 'Collection');
        $expected = [];

        for ($row = 0; $row < 52; $row++) {
            $expected[] = $this->resultRow($import, $results, 'Zq List Harbour', 500, 'Zqlist', (new DateTimeImmutable('2023-01-01'))->modify('+' . $row . ' days')->format('Y-m-d'), 3000 + $row);
        }

        $expected[] = $known = $this->resultRow($import, $results, 'Zq List Harbour', 500, 'Zqlist', '2020-01-10', 6000);
        $expected[] = $both = $this->resultRow($import, $results, 'Zq List Meadow', 1000, 'Zqlist', '2021-03', 5000, kind: DataImportRowKind::Both);
        $standing = $this->resultRow($import, $results, 'Zq List Meadow', 1000, 'Zqlist', '2024-04-04', 4000);
        $repeat = $this->resultRow($import, $results, 'Zq List Meadow', 1000, 'Zqlist', '2024-04-04', 4000, ['occurrence' => 2]);
        $this->database->update('data_import_row', ['same_as_row_id' => $standing], ['id' => $repeat]);
        array_push($expected, $standing, $repeat);
        // Not ready: a result without any date, and a puzzle two catalogue puzzles fit
        $this->seedRow($import, $results, 'Zq List Meadow', 1000, 'Zqlist', ['seconds' => 4100, 'type' => 'solo']);
        $this->resultRow($import, $results, 'Zq List Twin', 500, '', '2024-05-05', 2000);
        // A puzzle nobody knows, kept just for the player: its row is taken, nothing of it is public
        $expected[] = $unlisted = $this->resultRow($import, $results, 'Zq List Nobody Knows Qxv', 500, '', '2024-05-06', 2100);
        $expected[] = $owned = $this->ownedRow($import, $collection, 'Zq List Orchard', 750, 'Zqlist');
        $expected[] = $wish = $this->wishRow($import, $collection, 'Zq List Wish', 2000, 'Zqlist');
        $this->pair($import);
        $importId = $import->id->toString();
        $this->database->update('data_import_puzzle', ['choice' => 'unlisted'], ['id' => $this->importPuzzle($importId, 'Zq List Nobody Knows Qxv')['id']]);
        $this->sheetsAreRead($importId);
        TestingLogin::asPlayer($this->browser, $player->id->toString());
        $path = '/en/import/' . $importId . '/add/list';

        // ---- The list, fifty a page, in the file's order, under each sheet's name ----
        $crawler = $this->browser->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('noindex', (string) $this->browser->getResponse()->getContent());
        $list = $crawler->filter('[data-testid="import-add-list"]');
        // 59 rows are taken by an "Add"; 57 are listed: the one that is on the profile already and the one that
        // repeats another row add nothing
        self::assertSame(['57', '59'], [$list->attr('data-total'), $list->attr('data-rows-taken')]);
        self::assertCount(50, $crawler->filter('[data-testid="import-add-list-row"]'));
        self::assertSame($path . '?page=2', $crawler->filter('.page-numbers [rel="next"]')->attr('href'));
        $second = $this->browser->request('GET', $path . '?page=2');
        self::assertCount(7, $second->filter('[data-testid="import-add-list-row"]'));
        $listed = [...self::rowIds($crawler), ...self::rowIds($second)];
        // The list and the folded "On your profile already" are together exactly what an "Add" takes
        $adds = array_values(array_filter($expected, static fn (string $rowId): bool => $rowId !== $known && $rowId !== $repeat));
        // ... with "Repeated rows", folded too and without tick boxes
        $repeated = $crawler->filter('[data-testid="import-repeats"]');
        self::assertSame('1', $repeated->attr('data-rows'));
        self::assertStringContainsString('Repeated rows (1) - counted once', $repeated->text());
        self::assertSame([$repeat], $repeated->filter('[data-testid="import-on-profile-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id')));
        self::assertCount(0, $repeated->filter('button, input'));
        self::assertSame($adds, $listed, 'every row an "Add" would add something from, in the order it takes them');
        $onProfile = $crawler->filter('[data-testid="import-on-profile"]');
        self::assertSame('1', $onProfile->attr('data-rows'));
        self::assertNull($onProfile->attr('open'));
        self::assertStringContainsString('On your profile already: 1', $onProfile->text());
        self::assertSame([$known], $onProfile->filter('[data-testid="import-on-profile-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id')));
        // ... without a tick box: there is nothing to decide about it
        self::assertCount(0, $onProfile->filter('button, input'));
        // A page that is not there: the first one
        $this->browser->request('GET', $path . '?page=9');
        self::assertResponseRedirects($path);

        // Each sheet under its name with its number of rows
        self::assertSame(['“Results” - 57 rows'], $crawler->filter('[data-testid="import-add-list-sheet-heading"] h2')->each(static fn (Crawler $heading): string => self::spaced($heading->text())));
        self::assertSame(['“Results” - 57 rows', '“Collection” - 2 rows'], $second->filter('[data-testid="import-add-list-sheet-heading"] h2')->each(static fn (Crawler $heading): string => self::spaced($heading->text())));

        // A row: the puzzle with its picture's place, time, date, added as - and what it would not add, said
        $first = $crawler->filter('[data-testid="import-add-list-row"]')->eq(0);
        self::assertSame('ready', $first->attr('data-state'));
        self::assertSame('Zq List Harbour', self::spaced($first->filter('[data-testid="add-row"] .puzzle-row-name')->text()));
        self::assertSame('0:50:00 Jan 1, 2023 solo', self::spaced($first->filter('.puzzle-row-more-facts')->first()->text()));
        self::assertSame("Don't import this row", $first->filter('[data-testid="import-add-list-leave-out"]')->attr('aria-label'));
        self::assertSame('+ collection', self::note($second, $both));
        // A day known to the month only is added as the month - explained on the row
        self::assertMatchesRegularExpression('/^1:23:20 Mar(ch)? 2021 solo/', self::spaced(self::row($second, $both)->filter('.puzzle-row-more-facts')->first()->text()));
        self::assertStringContainsString('The result is added as “March 2021”', self::row($second, $both)->filter('[data-testid="import-explain-month-only"]')->text());
        self::assertSame('Kept just for you', self::note($second, $unlisted));
        // The pieces of the catalogue and those the file says: escaped like everything here, with a real no-break space
        self::assertStringStartsWith("500\u{A0}pieces", trim($first->filter('.puzzle-row-meta')->text()));
        self::assertSame("500\u{A0}pieces", trim(self::row($second, $unlisted)->filter('.puzzle-row-meta')->text()));
        // Nothing of the file is in an address
        self::assertSame([], array_values(array_filter(
            [...$crawler->filter('[data-testid="import-add-list-page"] a')->each(static fn (Crawler $link): string => (string) $link->attr('href')), ...$crawler->filter('form')->each(static fn (Crawler $form): string => (string) $form->attr('action'))],
            static fn (string $address): bool => str_contains($address, 'Zq') || str_contains($address, 'Harbour'),
        )));

        // ---- The bar and the tabs say what the review says ----
        $review = $this->browser->request('GET', '/en/import/' . $importId . '/add')->filter('[data-testid="import-add-counts"]');
        self::assertSame(['59', '54', '2', '1'], [$review->attr('data-rows'), $review->attr('data-results'), $review->attr('data-owned'), $review->attr('data-wish-list')]);
        self::assertSame('58 will be added', self::spaced($crawler->filter('[data-testid="import-add-list-will-add"]')->text()));
        self::assertSame(
            [['all', '57'], ['results', '54'], ['collection', '2'], ['wish', '1']],
            $crawler->filter('[data-testid="import-add-list-tab"]')->each(static fn (Crawler $tab): array => [$tab->attr('data-makes'), $tab->attr('data-count')]),
        );
        self::assertSame([$both, $owned], self::rowIds($this->browser->request('GET', $path . '?makes=collection')));
        self::assertSame([$wish], self::rowIds($this->browser->request('GET', $path . '?makes=wish')));
        self::assertCount(50, $this->browser->request('GET', $path . '?makes=results')->filter('[data-testid="import-add-list-row"]'));
        self::assertSame('54', $this->browser->getCrawler()->filter('[data-testid="import-add-list"]')->attr('data-total'));

        // ---- By sheet, and by a part of the puzzle's name - the player's own text, kept in the address ----
        $collectionId = $collection->id->toString();
        self::assertSame([$owned, $wish], self::rowIds($this->browser->request('GET', $path . '?sheet=' . $collectionId)));
        $found = $this->browser->request('GET', $path . '?q=MEADOW');
        self::assertSame([$both, $standing], self::rowIds($found));
        self::assertSame('MEADOW', $found->filter('[data-testid="import-add-list-q"]')->attr('value'));
        // The catalogue's name is searched like everywhere else: without its accents and marks
        self::assertSame([$owned], self::rowIds($this->browser->request('GET', $path . '?q=' . rawurlencode('örchard'))));
        self::assertStringContainsString('Nothing found for “nothing-like-this”', self::spaced($this->browser->request('GET', $path . '?q=nothing-like-this')->filter('[data-testid="import-add-list-none"]')->text()));
        // Whatever else the address says is not listened to
        self::assertSame($adds, [...self::rowIds($this->browser->request('GET', $path . '?makes=everything&sheet=not-a-sheet')), ...self::rowIds($second)]);

        // ---- "Add": the engine queues exactly the rows the list showed ----
        $batchId = (string) $this->add($importId, $player)->id;
        $queued = $this->database->fetchFirstColumn(
            'SELECT r.id FROM data_import_row r INNER JOIN data_import_sheet sheet ON sheet.id = r.sheet_id WHERE r.batch_id = :batchId ORDER BY sheet.position, r.row_number, r.id',
            ['batchId' => $batchId],
        );
        // ... and the one that is on the profile already, which it settles without adding anything
        self::assertSame($expected, $queued);
        self::assertSame(59, $this->batchNow($batchId)['rows_requested']);
    }

    public function testRowsThatAreOnTheProfileAlreadyAreSaidPlainlyAndThereIsNothingToPress(): void
    {
        $player = $this->seedPairingPlayer('alreadyyours');
        $brand = $this->seedBrand('Zqyours');
        $harbour = $this->seedCataloguePuzzle('Zq Yours Harbour', 500, $brand);
        $meadow = $this->seedCataloguePuzzle('Zq Yours Meadow', 1000, $brand);
        // Three results typed by hand before the file came - the file holds the same three
        $this->typedResult($player, $harbour, '2024-01-10', 3011);
        $this->typedResult($player, $harbour, '2024-02-11', 2957);
        $this->typedResult($player, $meadow, '2024-03-12', 6043);

        [$import, $results] = $this->importOf($player);
        $rows = [
            $this->resultRow($import, $results, 'Zq Yours Harbour', 500, 'Zqyours', '2024-01-10', 3011),
            $this->resultRow($import, $results, 'Zq Yours Harbour', 500, 'Zqyours', '2024-02-11', 2957),
            $this->resultRow($import, $results, 'Zq Yours Meadow', 1000, 'Zqyours', '2024-03-12', 6043),
        ];
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        TestingLogin::asPlayer($this->browser, $player->id->toString());
        $base = '/en/import/' . $importId;

        // ---- "Where you are": step 5 says why nothing is ready - never "step 2 first", and no button to an Add ----
        $crawler = $this->browser->request('GET', $base);
        self::assertResponseIsSuccessful();
        $lines = self::spaced($crawler->filter('[data-testid="import-flow-lines"]')->text());
        self::assertStringContainsString('3 rows are already on your profile - they are not added twice.', $lines);
        self::assertStringNotContainsString('Nothing is ready yet', $lines);
        self::assertCount(0, $crawler->filter('[data-testid="import-flow-primary"][data-route="data_import_add"]'));
        // "I'm done with this import" says why nothing is added - here it is true: the rows are on the profile
        self::assertStringContainsString('what it holds is on your profile already', self::spaced($crawler->filter('[data-testid="import-finish-explain"]')->text()));

        // ---- Imports home: the card says the same - never "3 rows ready to add" - and only opens the import ----
        $card = $this->browser->request('GET', '/en/import')->filter('[data-testid="data-import"]');
        self::assertSame(['3 rows are already on your profile - nothing to add'], $card->filter('[data-testid="data-import-status-line"]')->each(static fn (Crawler $line): string => self::spaced($line->text())));
        self::assertSame(['Open', $base], [self::spaced($card->filter('[data-testid="data-import-button"]')->text()), $card->filter('[data-testid="data-import-button"]')->attr('href')]);
        self::assertStringNotContainsString('ready to add', self::spaced($card->text()));

        // ---- "Check and add": the status, no "Go through these rows", and the way to finish ----
        $crawler = $this->browser->request('GET', $base . '/add');
        self::assertResponseIsSuccessful();
        self::assertSame('3 rows are already on your profile - they are not added twice.', self::spaced($crawler->filter('[data-testid="import-add-line-already-yours"]')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="import-add-button"], [data-testid="import-add-form"]'));
        self::assertStringNotContainsString('Go through these rows', (string) $this->browser->getResponse()->getContent());
        $nothing = $crawler->filter('[data-testid="import-add-nothing-to-add"]');
        self::assertStringContainsString('Nothing to add - everything in this file is already on your profile.', $nothing->text());
        self::assertSame('on_profile', $nothing->filter('[data-testid="import-add-nothing-reason"]')->attr('data-reason'));
        // Nothing is wrong with such a file: "I'm done with this import" is the way on - never only "Discard"
        self::assertSame($base . '/done', $nothing->filter('[data-testid="import-add-finish"]')->attr('action'));
        self::assertStringContainsString("I'm done with this import", $nothing->filter('[data-testid="import-add-finish-button"]')->text());
        self::assertStringContainsString('what it holds is on your profile already', $nothing->text());
        // No talk of a button that is not there, and no "ready to add" over rows that are not
        $page = self::spaced($crawler->filter('[data-testid="import-add-page"]')->text());
        self::assertStringNotContainsString('until you press the button', $page);
        self::assertStringNotContainsString('Ready to add', $page);
        self::assertCount(0, $crawler->filter('[data-testid="import-add-what"]'));
        // Nothing is ready: the page keeps asking for a while whether that changed - with or without the live channel
        $live = $crawler->filter('[data-testid="import-setup-live"]');
        self::assertSame(['true', 'true', 'false'], [$live->attr('data-data-import-setup-reload-page-value'), $live->attr('data-data-import-setup-watch-value'), $live->attr('data-data-import-setup-working-value')]);
        self::assertNotNull($live->attr('hidden'));
        // No list of "all N" to untick: nothing would be added
        self::assertCount(0, $crawler->filter('[data-testid="import-add-see-all"]'));

        // ---- "What will be added": none of them - they stand in their own folded list, without tick boxes ----
        $crawler = $this->browser->request('GET', $base . '/add/list');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="import-add-list-row"]'));
        self::assertSame('Nothing will be added', self::spaced($crawler->filter('[data-testid="import-add-list-will-add"]')->text()));
        $onProfile = $crawler->filter('[data-testid="import-on-profile"]');
        self::assertSame('3', $onProfile->attr('data-rows'));
        self::assertSame($rows, $onProfile->filter('[data-testid="import-on-profile-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id')));
        self::assertCount(0, $onProfile->filter('button, input'));

        // ---- The address "already-on", opened by itself, lists them ----
        $crawler = $this->browser->request('GET', $base . '/add/already-on');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('3 rows are already on your profile - they are not added twice.', $crawler->filter('h1')->text());
        self::assertCount(3, $crawler->filter('[data-testid="import-on-profile"][open] [data-testid="import-on-profile-row"]'));
        // ... while the review's own frame of that address stays what it was: nothing of this list in it
        $frame = $this->browser->request('GET', $base . '/add/already-on', server: ['HTTP_TURBO_FRAME' => 'import-add-said']);
        self::assertCount(0, $frame->filter('[data-testid="import-on-profile"]'));

        // ---- With a row that is new, the "Add" is back - for that one row ----
        $new = $this->resultRow($import, $results, 'Zq Yours Meadow', 1000, 'Zqyours', '2024-04-13', 5890);
        $this->pair($import);
        $this->sheetsAreRead($importId);
        $crawler = $this->browser->request('GET', $base . '/add');
        self::assertSame('Add 1 to my profile', self::spaced($crawler->filter('[data-testid="import-add-button"]')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="import-add-nothing-to-add"]'));
        self::assertStringContainsString('See it', self::spaced($crawler->filter('[data-testid="import-add-see-all"]')->text()));
        $crawler = $this->browser->request('GET', $base . '/add/list');
        self::assertSame([$new], self::rowIds($crawler));
        self::assertSame('3', $crawler->filter('[data-testid="import-on-profile"]')->attr('data-rows'));
        // ... and home counts the one row that adds something, not the four an Add takes
        $card = $this->browser->request('GET', '/en/import')->filter('[data-testid="data-import"]');
        self::assertSame(['1 row ready to add'], $card->filter('[data-testid="data-import-status-line"]')->each(static fn (Crawler $line): string => self::spaced($line->text())));
        self::assertSame(['Check and add', $base . '/add'], [self::spaced($card->filter('[data-testid="data-import-button"]')->text()), $card->filter('[data-testid="data-import-button"]')->attr('href')]);
    }

    public function testTheNumberOfRowsOnTheProfileIsOneNumberAlsoBesideRepeatsAndRowsKeptJustForThePlayer(): void
    {
        $player = $this->seedPairingPlayer('oneyoursnumber');
        $brand = $this->seedBrand('Zqonenum');
        $harbour = $this->seedCataloguePuzzle('Zq Onenum Harbour', 500, $brand);
        $this->typedResult($player, $harbour, '2024-01-10', 3011);
        $this->typedResult($player, $harbour, '2024-02-11', 2957);
        $this->typedResult($player, $harbour, '2024-03-12', 3143);

        [$import, $results] = $this->importOf($player);
        // Three rows that are on the profile already ...
        $onProfile = [
            $this->resultRow($import, $results, 'Zq Onenum Harbour', 500, 'Zqonenum', '2024-01-10', 3011),
            $this->resultRow($import, $results, 'Zq Onenum Harbour', 500, 'Zqonenum', '2024-02-11', 2957),
            $this->resultRow($import, $results, 'Zq Onenum Harbour', 500, 'Zqonenum', '2024-03-12', 3143),
        ];
        // ... and a puzzle nobody knows, kept just for the player: one result and three rows that repeat it
        $standing = $this->resultRow($import, $results, 'Zq Onenum Nobody Knows Qxw', 500, '', '2024-05-06', 2100);
        $repeats = [];

        foreach ([2, 3, 4] as $occurrence) {
            $repeats[] = $repeat = $this->resultRow($import, $results, 'Zq Onenum Nobody Knows Qxw', 500, '', '2024-05-06', 2100, ['occurrence' => $occurrence]);
            $this->database->update('data_import_row', ['same_as_row_id' => $standing], ['id' => $repeat]);
        }

        $this->pair($import);
        $importId = $import->id->toString();
        $this->database->update('data_import_puzzle', ['choice' => 'unlisted'], ['id' => $this->importPuzzle($importId, 'Zq Onenum Nobody Knows Qxw')['id']]);
        $this->sheetsAreRead($importId);
        TestingLogin::asPlayer($this->browser, $player->id->toString());
        $base = '/en/import/' . $importId;

        // "Where you are": the rows WILL be kept - nothing is kept yet, so no link to a page that would be empty
        $crawler = $this->browser->request('GET', $base);
        self::assertStringContainsString('will be kept just for you', $crawler->filter('[data-testid="import-ready-unlisted"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="import-unlisted-link"]'));

        // The review: three rows are on the profile - the repeats of the kept puzzle take nothing off that number
        $crawler = $this->browser->request('GET', $base . '/add');
        self::assertResponseIsSuccessful();
        $counts = $crawler->filter('[data-testid="import-add-counts"]');
        self::assertSame('7', $counts->attr('data-rows'));
        self::assertSame('3 rows are already on your profile - they are not added twice.', self::spaced($crawler->filter('[data-testid="import-add-line-already-yours"]')->text()));
        $fold = $crawler->filter('[data-testid="import-add-known"]');
        self::assertSame('3', $fold->attr('data-rows'));
        self::assertStringContainsString('On your profile already: 3', $fold->text());
        self::assertSame($onProfile, $fold->filter('[data-testid="import-on-profile-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id')));
        // Something is kept: there is a button, and no "nothing to add"
        self::assertCount(1, $crawler->filter('[data-testid="import-add-button"]'));
        self::assertCount(0, $crawler->filter('[data-testid="import-add-nothing-to-add"]'));
        // One row adds something: the kept puzzle's result - its three repeats are counted once
        self::assertSame('See it and untick it if you like', self::spaced($crawler->filter('[data-testid="import-add-see-all"]')->text()));
        // This tap only keeps rows just for the player: the button and "what adding does" say that
        self::assertStringContainsString('just for me', self::spaced($crawler->filter('[data-testid="import-add-button"]')->text()));
        self::assertStringContainsString('Nothing goes to your profile, a leaderboard or your statistics', $crawler->filter('[data-testid="import-add-what-keeping"]')->text());

        // The list: the one row that adds something - the very same three under the same number, and the repeats
        $crawler = $this->browser->request('GET', $base . '/add/list');
        self::assertSame([$standing], self::rowIds($crawler));
        $list = $crawler->filter('[data-testid="import-add-list"]');
        self::assertSame(['1', '7'], [$list->attr('data-total'), $list->attr('data-rows-taken')]);
        // "All" alone is no choice
        self::assertCount(0, $crawler->filter('[data-testid="import-add-list-tab"]'));
        $repeated = $crawler->filter('[data-testid="import-repeats"]');
        self::assertSame('3', $repeated->attr('data-rows'));
        self::assertSame($repeats, $repeated->filter('[data-testid="import-on-profile-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id')));
        $fold = $crawler->filter('[data-testid="import-on-profile"]');
        self::assertSame('3', $fold->attr('data-rows'));
        self::assertSame($onProfile, $fold->filter('[data-testid="import-on-profile-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id')));

        // Imports home: of the seven rows an Add takes, one adds something - the list's own number. And a second
        // import of the same player is judged by itself, in the same statement
        [$other, $otherSheet] = $this->importOf($player);
        $this->resultRow($other, $otherSheet, 'Zq Onenum Harbour', 500, 'Zqonenum', '2024-01-10', 3011);
        $this->resultRow($other, $otherSheet, 'Zq Onenum Harbour', 500, 'Zqonenum', '2024-06-01', 3200);
        $this->resultRow($other, $otherSheet, 'Zq Onenum Harbour', 500, 'Zqonenum', '2024-06-02', 3300);
        $this->pair($other);
        $this->sheetsAreRead($other->id->toString());
        $lines = [];

        foreach ($this->browser->request('GET', '/en/import')->filter('[data-testid="data-import"]') as $node) {
            $card = new Crawler($node, 'http://localhost/en/import');
            $lines[(string) $card->filter('[data-testid="data-import-button"]')->attr('href')] = $card->filter('[data-testid="data-import-status-line"]')->each(static fn (Crawler $line): string => self::spaced($line->text()));
        }

        self::assertEquals(
            [$base . '/add' => ['1 row ready to add'], '/en/import/' . $other->id->toString() . '/add' => ['2 rows ready to add']],
            array_intersect_key($lines, [$base . '/add' => true, '/en/import/' . $other->id->toString() . '/add' => true]),
        );
    }

    public function testNothingToAddIsOnlyCalledEverythingOnYourProfileWhenItIs(): void
    {
        $player = $this->seedPairingPlayer('nothingneutral');
        $harbour = $this->seedCataloguePuzzle('Zq Neutral Harbour', 500, $this->seedBrand('Zqneutral'));
        $this->typedResult($player, $harbour, '2024-01-10', 3011);

        [$import, $results] = $this->importOf($player);
        // One row that is on the profile, and a row the player said "Don't import" about
        $this->resultRow($import, $results, 'Zq Neutral Harbour', 500, 'Zqneutral', '2024-01-10', 3011);
        $leftOut = $this->resultRow($import, $results, 'Zq Neutral Harbour', 500, 'Zqneutral', '2024-02-11', 2957);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        $this->database->executeStatement("UPDATE data_import_row SET state = 'left_out', parsed = jsonb_build_object('leftOut', 'by_player') WHERE id = :id", ['id' => $leftOut]);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertResponseIsSuccessful();
        $nothing = $crawler->filter('[data-testid="import-add-nothing-to-add"]');
        // Not everything is on the profile: said neutrally, with what the rows are
        self::assertSame('mixed', $nothing->filter('[data-testid="import-add-nothing-reason"]')->attr('data-reason'));
        self::assertStringContainsString('Nothing to add right now.', $nothing->text());
        self::assertStringNotContainsString('everything in this file is already on your profile', $nothing->text());
        self::assertSame(
            ['On your profile already: 1', 'Rows you chose not to import: 1'],
            $nothing->filter('[data-testid="import-add-nothing-why"] li')->each(static fn (Crawler $line): string => self::spaced($line->text())),
        );
        self::assertCount(0, $crawler->filter('[data-testid="import-add-button"]'));
    }

    public function testDontImportAndPutBackForARowAPuzzleAndASheetAndTheReviewFollows(): void
    {
        $player = $this->seedPairingPlayer('listuntick');
        $puzzles = [
            'Zq Untick Harbour' => $this->seedCataloguePuzzle('Zq Untick Harbour', 500, $this->seedBrand('Zquntick')),
            'Zq Untick Meadow' => $this->seedCataloguePuzzle('Zq Untick Meadow', 1000, $this->seedBrand('Zquntickmeadow')),
        ];
        $importId = $this->importedSheets($player, [
            'Solo 500' => [
                ['Zq Untick Harbour', 500, '2023-03-01', 3000],
                ['Zq Untick Meadow', 1000, '2023-03-02', 5000],
                ['Zq Untick Harbour', 500, '2023-03-03', 3100],
            ],
            'Older' => [
                ['Zq Untick Harbour', 500, '2022-03-01', 3200],
                ['Zq Untick Meadow', 1000, '2022-03-02', 5100],
            ],
        ]);
        $this->matched($importId, $puzzles);
        $playerId = $player->id->toString();
        TestingLogin::asPlayer($this->browser, $playerId);
        $path = '/en/import/' . $importId . '/add/list';
        $meadow = $this->rowIdOn($importId, 'Solo 500', 3);

        $crawler = $this->browser->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertCount(5, $crawler->filter('[data-testid="import-add-list-row"][data-state="ready"]'));
        self::assertSame('5 will be added', self::spaced($crawler->filter('[data-testid="import-add-list-will-add"]')->text()));
        self::assertStringContainsString('The rows stay in your file here and are not added. You can put them back at any time.', $crawler->filter('[data-testid="import-explain-dont-import"]')->text());
        $token = (string) $crawler->filter('[data-testid="import-add-list-row"] input[name="_token"]')->first()->attr('value');
        // The review's example says what the file says, beside what it is added as
        $review = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertCount(2, $review->filter('[data-testid="import-add-example"]'));
        self::assertStringStartsWith('Your file says “', self::spaced($review->filter('[data-testid="import-add-example-said"]')->first()->text()));

        // ---- One row: "Don't import" - a small POST, answered by the same list ----
        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'leave_out', 'row' => $meadow, 'page' => 1]);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($path . '?page=1#row-' . $meadow);
        // The existing state of a row that is left out - no second one. It is written in the request itself (the row
        // is read again there, no worker): from the answer on, no "Add" can take the row
        self::assertSame(4, self::getContainer()->get(GetImportAddScreen::class)->summary($importId, $playerId)->rowsReady);
        self::assertSame(['left_out', 'by_player', 'true'], $this->database->fetchNumeric("SELECT state, parsed ->> 'leftOut', answers ->> 'leftOut' FROM data_import_row WHERE id = :id", ['id' => $meadow]));
        $this->matched($importId, $puzzles);
        $crawler = $this->browser->request('GET', $path);
        self::assertSame('Not imported. “Put back” brings the row back.', self::spaced($crawler->filter('[data-testid="import-add-list-flash"]')->text()));
        self::assertCount(4, $crawler->filter('[data-testid="import-add-list-row"][data-state="ready"]'));
        // It stays in its place in the file, with what its cells say, and "Put back"
        self::assertSame(['ready', 'not-imported', 'ready', 'ready', 'ready'], $crawler->filter('[data-testid="import-add-list-row"]')->each(static fn (Crawler $row): null|string => $row->attr('data-state')));
        $leftOut = self::row($crawler, $meadow);
        self::assertStringContainsString('Zq Untick Meadow', self::spaced($leftOut->filter('[data-testid="import-add-list-file-says"]')->text()));
        self::assertSame('Not imported', self::spaced($leftOut->filter('[data-testid="import-add-list-not-imported"]')->text()));
        self::assertSame('Put back', self::spaced($leftOut->filter('[data-testid="import-add-list-put-back"]')->text()));
        self::assertSame('4 will be added', self::spaced($crawler->filter('[data-testid="import-add-list-will-add"]')->text()));
        // The review's counts follow, and "Rows we could not read" lists the row among the ones not imported
        self::assertSame(['4', '4'], $this->reviewCounts($importId));
        self::assertCount(1, $this->browser->request('GET', '/en/import/' . $importId . '/to-fix')->filter('[data-testid="import-to-fix-left-out-row"]'));

        // ---- "Put back" ----
        $rowsBefore = self::rowIds($crawler);
        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'put_back', 'row' => $meadow]);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($path . '?page=1&back=' . $meadow . '#row-' . $meadow);
        self::assertSame(['waiting', null], $this->database->fetchNumeric("SELECT state, answers ->> 'leftOut' FROM data_import_row WHERE id = :id", ['id' => $meadow]));
        // Its puzzle is matched again in a moment (the worker): until then the row stands IN ITS PLACE as "coming
        // back" - it never vanishes -, the count is what an Add would take now, and the page asks again by itself
        $crawler = $this->browser->followRedirect();
        self::assertStringStartsWith('Put back.', self::spaced($crawler->filter('[data-testid="import-add-list-flash"]')->text()));
        self::assertSame($rowsBefore, self::rowIds($crawler), 'the same rows, in the same order');
        $coming = self::row($crawler, $meadow);
        self::assertSame('coming-back', $coming->attr('data-state'));
        self::assertNotNull($coming->attr('data-import-coming-back'));
        self::assertStringStartsWith('Put back.', self::spaced($coming->filter('[data-testid="import-add-list-coming-back"]')->text()));
        self::assertCount(0, $coming->filter('button'));
        self::assertCount(4, $crawler->filter('[data-testid="import-add-list-row"][data-state="ready"]'));
        // The same address again once its puzzle is matched: the row as it was, ticked, and the count with it
        $this->matched($importId, $puzzles);
        $again = $this->browser->request('GET', $path . '?page=1&back=' . $meadow);
        self::assertSame($rowsBefore, self::rowIds($again));
        self::assertSame('ready', self::row($again, $meadow)->attr('data-state'));
        self::assertCount(0, $again->filter('[data-import-coming-back]'));
        self::assertCount(5, $again->filter('[data-testid="import-add-list-row"][data-state="ready"]'));
        // A row that is not put back is never shown as coming back by its id in an address
        self::assertCount(0, $this->browser->request('GET', $path . '?back=' . $this->rowIdOn($importId, 'Older', 2))->filter('[data-import-coming-back]'));
        $crawler = $this->browser->request('GET', $path);
        self::assertCount(5, $crawler->filter('[data-testid="import-add-list-row"][data-state="ready"]'));
        self::assertSame(['5', '5'], $this->reviewCounts($importId));

        // ---- Every row of one puzzle: offered where a search narrowed the list to it ----
        self::assertCount(0, $crawler->filter('[data-testid="import-add-list-puzzle"]'), 'not on a list of several puzzles');
        $crawler = $this->browser->request('GET', $path . '?q=harbour');
        $onePuzzle = $crawler->filter('[data-testid="import-add-list-puzzle"]');
        self::assertSame('3', $onePuzzle->attr('data-rows'));
        self::assertSame("Don't import any of this puzzle (3 rows)", self::spaced($onePuzzle->filter('[data-testid="import-add-list-puzzle-leave-out"]')->text()));
        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'leave_out_puzzle', 'puzzle' => (string) $onePuzzle->filter('input[name="puzzle"]')->attr('value'), 'q' => 'harbour']);
        self::assertResponseRedirects($path . '?q=harbour&page=1');
        self::assertSame(3, $this->pairingCount("SELECT COUNT(*) FROM data_import_row WHERE import_id = :id AND state = 'left_out' AND parsed ->> 'leftOut' = 'by_player'", ['id' => $importId]));
        $this->matched($importId, $puzzles);
        // Under the same search the three rows are still there - not imported, each with its "Put back"
        $crawler = $this->browser->request('GET', $path . '?q=harbour');
        self::assertSame('3 rows are not imported. You can put each of them back.', self::spaced($crawler->filter('[data-testid="import-add-list-flash"]')->text()));
        self::assertSame(['not-imported', 'not-imported', 'not-imported'], $crawler->filter('[data-testid="import-add-list-row"]')->each(static fn (Crawler $row): null|string => $row->attr('data-state')));
        self::assertCount(3, $crawler->filter('[data-testid="import-add-list-put-back"]'));
        self::assertSame(['2', '2'], $this->reviewCounts($importId));
        $harbour = $this->rowIdOn($importId, 'Older', 2);
        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'put_back', 'row' => $harbour, 'q' => 'harbour']);
        self::assertResponseRedirects($path . '?q=harbour&page=1&back=' . $harbour . '#row-' . $harbour);
        $this->matched($importId, $puzzles);
        self::assertSame(['3', '3'], $this->reviewCounts($importId));

        // ---- A whole sheet: asked by its name and number first, then "not puzzles" - changed back in step 2 ----
        $crawler = $this->browser->request('GET', $path);
        $older = $crawler->filter('[data-testid="import-add-list-sheet-heading"]')->eq(1);
        self::assertSame('“Older” - 2 rows', self::spaced($older->filter('h2')->text()));
        $sheet = $older->filter('[data-testid="import-add-list-sheet-leave-out"]');
        self::assertStringContainsString("Don't import the 2 rows of “Older”? You can change this in step 2.", self::spaced($sheet->text()));
        $sheetId = (string) $sheet->filter('input[name="sheet"]')->attr('value');
        // Every "Don't import" / "Put back" of the list swaps the list's frame only - the page stays where it is
        self::assertSame('import-add-list', $sheet->filter('form')->attr('data-turbo-frame'));
        self::assertCount(0, $crawler->filter('turbo-frame#import-add-list form[method="post"]:not([data-turbo-frame="import-add-list"])'));
        $version = (int) $sheet->filter('input[name="version"]')->attr('value');

        // Changed meanwhile (another tab changed the sheet): nothing is saved, said plainly
        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'leave_out_sheet', 'sheet' => $sheetId, 'version' => $version - 1]);
        self::assertResponseRedirects($path . '?page=1');
        self::assertSame('This changed in the meantime - here is how it stands now. Nothing was saved.', self::spaced($this->browser->request('GET', $path)->filter('[data-testid="import-add-list-flash"]')->text()));
        self::assertSame('results', $this->database->fetchOne('SELECT kind FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]));

        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'leave_out_sheet', 'sheet' => $sheetId, 'version' => $version]);
        self::assertResponseRedirects($path . '?page=1&left=' . $sheetId . '&was=results');
        self::assertSame('not_puzzles', $this->database->fetchOne('SELECT kind FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]));
        // "Don't import this sheet" holds from the moment it is said: its rows are read again in the background, and
        // until then none of them is ready. What the engine's own summary says, and an "Add" pressed right now -
        // BEFORE the worker ran - takes the other sheet's row only
        $olderRows = array_values(array_filter($this->database->fetchFirstColumn('SELECT id FROM data_import_row WHERE sheet_id = :id', ['id' => $sheetId]), is_string(...)));
        self::assertSame(['waiting', 'waiting'], $this->database->fetchFirstColumn("SELECT state FROM data_import_row WHERE sheet_id = :id AND kind = 'result' ORDER BY row_number", ['id' => $sheetId]), 'not read again yet');
        $summary = self::getContainer()->get(GetImportAddScreen::class)->summary($importId, $playerId);
        self::assertSame([1, 1, 1], [$summary->rowsReady, $summary->results, $summary->sheetsNotSetUp]);
        $early = (string) $this->add($importId, $player)->id;
        $taken = array_values(array_filter($this->database->fetchFirstColumn('SELECT id FROM data_import_row WHERE batch_id = :batchId', ['batchId' => $early]), is_string(...)));
        self::assertCount(1, $taken);
        self::assertSame([], array_values(array_intersect($taken, $olderRows)), 'no row of the sheet that is not imported is queued');
        // (the row goes back to waiting: this test goes on with it)
        $this->database->executeStatement("UPDATE data_import_row SET state = 'waiting', batch_id = NULL WHERE batch_id = :batchId", ['batchId' => $early]);
        $this->database->executeStatement('DELETE FROM data_import_batch WHERE id = :batchId', ['batchId' => $early]);

        // The worker reads the sheet again: its rows are no puzzles - and what is ready is what it was
        $this->workImportsQueue();
        $this->matched($importId, $puzzles);
        $crawler = $this->browser->request('GET', $path);
        self::assertCount(0, $crawler->filter('[data-testid="import-add-list-reading-again"]'));
        self::assertSame(['“Solo 500” - 1 row'], $crawler->filter('[data-testid="import-add-list-sheet-heading"] h2')->each(static fn (Crawler $heading): string => self::spaced($heading->text())));
        self::assertSame(['1', '1'], $this->reviewCounts($importId));

        // ---- And the "Add" takes what is left: the one row the list still ticks ----
        $ticked = $crawler->filter('[data-testid="import-add-list-row"][data-state="ready"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id'));
        $batchId = (string) $this->add($importId, $player)->id;
        self::assertEqualsCanonicalizing($ticked, $this->database->fetchFirstColumn('SELECT id FROM data_import_row WHERE batch_id = :batchId', ['batchId' => $batchId]));
        self::assertCount(1, $ticked);

        // A sheet whose columns were changed waits for its re-read the same way: none of its rows is listed, counted
        // or taken - the list and the review say "being read again"
        $second = $this->importedSheets($player, ['Later' => [['Zq Untick Harbour', 500, '2024-03-01', 3300], ['Zq Untick Meadow', 1000, '2024-03-02', 5200]]]);
        $this->matched($second, $puzzles);
        self::assertSame(2, self::getContainer()->get(GetImportAddScreen::class)->summary($second, $playerId)->rowsReady);
        $this->database->executeStatement('UPDATE data_import_sheet SET mapping_version = mapping_version + 1 WHERE import_id = :id', ['id' => $second]);
        $crawler = $this->browser->request('GET', '/en/import/' . $second . '/add/list');
        self::assertSame('Your rows are being read - a moment. They are not counted here until they are read. Refresh', self::spaced($crawler->filter('[data-testid="import-add-list-reading-again"]')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="import-add-list-row"]'));
        $review = $this->browser->request('GET', '/en/import/' . $second . '/add');
        self::assertCount(1, $review->filter('[data-testid="import-add-reading-again"]'));
        self::assertSame('0', $review->filter('[data-testid="import-add-counts"]')->attr('data-rows'));
        self::assertCount(0, $review->filter('[data-testid="import-add-form"]'), 'no Add button while nothing is ready');
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM data_import_row WHERE import_id = :id AND batch_id IS NOT NULL', ['id' => $second]));
    }

    public function testASheetThatWasJustLeftOutIsPutBackFromTheListsBar(): void
    {
        $player = $this->seedPairingPlayer('listsheetback');
        $puzzles = [
            'Zq Sheetback Harbour' => $this->seedCataloguePuzzle('Zq Sheetback Harbour', 500, $this->seedBrand('Zqsheetback')),
            'Zq Sheetback Meadow' => $this->seedCataloguePuzzle('Zq Sheetback Meadow', 1000, $this->seedBrand('Zqsheetbackmeadow')),
        ];
        $importId = $this->importedSheets($player, [
            'Solo 500' => [
                ['Zq Sheetback Harbour', 500, '2023-03-01', 3000],
                ['Zq Sheetback Meadow', 1000, '2023-03-02', 5000],
            ],
            'Older' => [
                ['Zq Sheetback Harbour', 500, '2022-03-01', 3200],
                ['Zq Sheetback Meadow', 1000, '2022-03-02', 5100],
            ],
        ]);
        $this->matched($importId, $puzzles);
        TestingLogin::asPlayer($this->browser, $player->id->toString());
        $path = '/en/import/' . $importId . '/add/list';

        $crawler = $this->browser->request('GET', $path);
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $sheet = $crawler->filter('[data-testid="import-add-list-sheet-heading"]')->eq(1)->filter('[data-testid="import-add-list-sheet-leave-out"]');
        self::assertSame("Yes, don't import this sheet", self::spaced($sheet->filter('[data-testid="import-add-list-sheet-confirm"]')->text()));
        $sheetId = (string) $sheet->filter('input[name="sheet"]')->attr('value');
        $kind = fn (): mixed => $this->database->fetchOne('SELECT kind FROM data_import_sheet WHERE id = :id', ['id' => $sheetId]);

        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'leave_out_sheet', 'sheet' => $sheetId, 'version' => (string) $sheet->filter('input[name="version"]')->attr('value')]);
        self::assertSame('not_puzzles', $kind());
        // The answer names the sheet in the list's address: what was done, "being read again" and "Put back" are
        // in the bar at the bottom - nothing stands above the list, so the list does not move
        $answered = $path . '?page=1&left=' . $sheetId . '&was=results';
        self::assertResponseRedirects($answered);
        $offer = static function (Crawler $page): array {
            $bar = $page->filter('[data-testid="import-add-list-bar"]');
            $putBack = $bar->filter('form[data-testid="import-add-list-sheet-put-back"][data-turbo-frame="import-add-list"]');

            return [
                self::spaced($bar->filter('[data-testid="import-add-list-sheet-left-out"] [role="status"]')->text()),
                $bar->filter('[data-testid="import-add-list-reading-again"][data-import-reading-again]')->count(),
                [$putBack->filter('input[name="sheet"]')->attr('value'), $putBack->filter('input[name="kind"]')->attr('value'), $putBack->filter('button')->attr('value')],
                $page->filter('turbo-frame#import-add-list [data-import-reading-again]')->count() - $bar->filter('[data-import-reading-again]')->count(),
            ];
        };
        $first = $offer($this->browser->followRedirect());
        self::assertSame(['The rows of “Older” are not imported. You can change this in step 2, “How we read your file”.', 1, [$sheetId, 'results', 'put_back_sheet'], 0], $first);
        // The page asks for the same address again by itself while the file is read again - and again: the offer
        // is there every time, not only in the first answer (it was a one-time notice, gone with the first re-check)
        self::assertSame($first, $offer($this->browser->request('GET', $answered)));
        self::assertSame($first, $offer($this->browser->request('GET', $answered)));
        // A second tap on "Yes, don't import this sheet" that arrives after the first: nothing changes - and the
        // answer still names the sheet and what it was, so the offer stays
        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'leave_out_sheet', 'sheet' => $sheetId, 'version' => (string) $sheet->filter('input[name="version"]')->attr('value')]);
        self::assertResponseRedirects($answered);
        self::assertSame('not_puzzles', $kind());
        self::assertSame($first[2], $offer($this->browser->followRedirect())[2]);
        // "Put back" only as a kind this screen can put a sheet back as, named by the address: without one - or
        // with one that is none of them - the list says what was done and offers no button (the way back is step 2)
        foreach (['', '&was=somebody_else', '&was=not_puzzles', '&was=nonsense'] as $was) {
            $bar = $this->browser->request('GET', $path . '?left=' . $sheetId . $was)->filter('[data-testid="import-add-list-bar"]');
            self::assertStringContainsString('The rows of “Older” are not imported.', $bar->filter('[data-testid="import-add-list-sheet-left-out"]')->text(), $was);
            self::assertCount(0, $bar->filter('[data-testid="import-add-list-sheet-put-back"]'), $was);
        }

        // The list says its own address - with the sheet - for the address bar (the frame was swapped, the page's
        // address was not): a reload then shows the offer
        self::assertSame($path . '?left=' . $sheetId . '&was=results', $this->browser->request('GET', $answered)->filter('[data-testid="import-add-list-bar"]')->attr('data-import-frame-address'));
        // ... and the offer does not hang on the address: the list opened plainly in the same visit still offers
        // the sheet this visit left out, as what it was
        $plain = $this->browser->request('GET', $path);
        self::assertSame($first, $offer($plain));
        self::assertSame($path . '?left=' . $sheetId . '&was=results', $plain->filter('[data-testid="import-add-list-bar"]')->attr('data-import-frame-address'));
        // A sheet that is not left out is not offered
        $otherSheetId = (string) $crawler->filter('[data-testid="import-add-list-sheet-heading"]')->eq(0)->attr('data-sheet-id');
        self::assertCount(0, $this->browser->request('GET', $path . '?left=' . $otherSheetId . '&was=results')->filter('[data-testid="import-add-list-sheet-put-back"]'));
        // Somebody else's sheet in the address: not found
        $this->browser->request('GET', $path . '?left=' . Uuid::uuid7()->toString() . '&was=results');
        self::assertResponseStatusCodeSame(404);

        // A kind that is none, "not puzzles" itself, a sheet that is not left out, and no token: nothing is put back
        foreach (['nonsense', 'not_puzzles'] as $crafted) {
            $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'put_back_sheet', 'sheet' => $sheetId, 'kind' => $crafted]);
            self::assertResponseRedirects($path . '?page=1');
            self::assertSame('not_puzzles', $kind(), $crafted);
            self::assertStringContainsString('Nothing was saved.', $this->browser->request('GET', $path)->filter('[data-testid="import-add-list-flash"]')->text());
        }

        $this->browser->request('POST', $path, ['action' => 'put_back_sheet', 'sheet' => $sheetId, 'kind' => 'results']);
        self::assertResponseStatusCodeSame(403);

        // "Put back": the sheet is what it was - its rows are read again
        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'put_back_sheet', 'sheet' => $sheetId, 'kind' => 'results']);
        self::assertResponseRedirects($path . '?page=1');
        self::assertSame('results', $kind());
        $bar = $this->browser->request('GET', $path)->filter('[data-testid="import-add-list-bar"]');
        self::assertStringContainsString('Put back. Its rows are read again', $bar->filter('[data-testid="import-add-list-flash"]')->text());
        self::assertCount(0, $bar->filter('[data-testid="import-add-list-sheet-put-back"]'));
        // ... and the address of the first answer offers nothing any more: the sheet is not left out - nor does
        // the list opened plainly, and it says its plain address
        self::assertCount(0, $this->browser->request('GET', $answered)->filter('[data-testid="import-add-list-sheet-put-back"]'));
        $plain = $this->browser->request('GET', $path);
        self::assertCount(0, $plain->filter('[data-testid="import-add-list-sheet-left-out"]'));
        self::assertSame($path, $plain->filter('[data-testid="import-add-list-bar"]')->attr('data-import-frame-address'));
        $this->browser->request('POST', $path, ['_token' => $token, 'action' => 'put_back_sheet', 'sheet' => $sheetId, 'kind' => 'results']);
        self::assertSame('results', $kind());
    }

    public function testCheckAndAddSaysWhatEverySheetIsAddedAsAndHowItWasRead(): void
    {
        $player = $this->seedPairingPlayer('listread');
        $partner = $this->seedPairingPlayer('listreadpartner');
        $brand = $this->seedBrand('Zqread');
        $this->seedCataloguePuzzle('Zq Read Harbour', 500, $brand);
        $this->seedCataloguePuzzle('Zq Read Meadow', 1000, $brand);
        $this->seedCataloguePuzzle('Zq Read Orchard', 750, $brand);
        $this->seedCataloguePuzzle('Zq Read Wish', 2000, $brand);

        [$import, $solo] = $this->importOf($player);
        $this->database->update('data_import_sheet', ['title' => 'Solo 500'], ['id' => $solo->id->toString()]);
        $pairs = $this->sheet($import, 1, '500 piece Pairs');
        $collection = $this->sheet($import, 2, 'Collection');
        $wishes = $this->sheet($import, 3, 'Wishes');
        $this->resultRow($import, $solo, 'Zq Read Harbour', 500, 'Zqread', '2023-04-03', 2710);
        $this->resultRow($import, $solo, 'Zq Read Harbour', 500, 'Zqread', '2021-03', 2800);
        $this->resultRow($import, $pairs, 'Zq Read Meadow', 1000, 'Zqread', '2023-05-01', 5400, ['type' => 'duo', 'people' => ['Anna']]);
        $this->resultRow($import, $pairs, 'Zq Read Meadow', 1000, 'Zqread', '2023-05-02', 5500, ['type' => 'duo', 'people' => ['#' . $partner->code]]);
        $this->resultRow($import, $pairs, 'Zq Read Meadow', 1000, 'Zqread', '2023-05-03', 5600, ['type' => 'team', 'people' => ['Anna', 'Tom']]);
        $this->ownedRow($import, $collection, 'Zq Read Orchard', 750, 'Zqread');
        $this->wishRow($import, $wishes, 'Zq Read Wish', 2000, 'Zqread');
        $this->pair($import);
        $importId = $import->id->toString();
        $this->sheetsAreRead($importId);
        // How the first sheet's dates and times were settled - by its rows and by the player's own answer
        $this->database->update('data_import_sheet', ['options' => json_encode([
            'dateOrder' => ['order' => 'dmy', 'by' => 'rows'],
            'durations' => ['two_part_text' => ['rule' => 'minutes_seconds', 'by' => 'player']],
            'year' => ['year' => 2023, 'by' => 'player'],
        ])], ['id' => $solo->id->toString()]);
        TestingLogin::asPlayer($this->browser, $player->id->toString());

        $crawler = $this->browser->request('GET', '/en/import/' . $importId . '/add');
        self::assertResponseIsSuccessful();
        $sheets = $crawler->filter('[data-testid="import-add-sheet"]');
        self::assertSame(['“Solo 500”', '“500 piece Pairs”', '“Collection”', '“Wishes”'], $sheets->filter('[data-testid="import-add-sheet-title"]')->each(static fn (Crawler $title): string => self::spaced($title->text())));
        $as = static fn (int $sheet): array => $sheets->eq($sheet)->filter('[data-testid="import-add-sheet-as"] li')->each(static fn (Crawler $line): string => self::spaced($line->text()));

        // What each sheet's rows are added as - and with whom: a guest, or a player
        self::assertSame(['2 solo results'], $as(0));
        [$pairLine, $teamLine] = $as(1);
        self::assertStringStartsWith('2 pair results with ', $pairLine);
        self::assertStringStartsWith('1 team result with ', $teamLine);

        foreach (['#' . $partner->code . ' (player)', 'Anna (guest)', 'Tom (guest)'] as $person) {
            self::assertStringContainsString($person, $pairLine);
        }
        self::assertSame(['1 puzzle you own'], $as(2));
        self::assertSame(['1 puzzle for your wish list'], $as(3));
        self::assertSame('Puzzles you own go to your collection.', self::spaced($crawler->filter('[data-testid="import-add-collection"]')->text()));

        // Every reading of the sheet is a line: the date order, the times, the year, the results with a month only
        self::assertSame(
            [
                'Dates: day first - 03/04/2023 is 3 April 2023.',
                'Dates written without a year: 2023.',
                'Times are read as: Minutes and seconds',
                '1 result has only a month or a year - it is added that way.',
            ],
            $sheets->eq(0)->filter('[data-testid="import-add-reading"]')->each(static fn (Crawler $line): string => self::spaced($line->text())),
        );
        self::assertCount(0, $sheets->eq(1)->filter('[data-testid="import-add-reading"]'));
        // One row of each sheet, as it will look
        self::assertSame('0:45:10 Apr 3, 2023 solo', self::spaced($sheets->eq(0)->filter('[data-testid="import-add-example"] .puzzle-row-more-facts')->first()->text()));
        self::assertCount(4, $crawler->filter('[data-testid="import-add-example"]'));

        // The words this screen introduces are explained where they are met, in the specification's own sentences
        self::assertSame("A guest is just a name on your result - nobody's profile changes.", self::spaced($crawler->filter('[data-testid="import-add-how"] [data-testid="import-explain-guest"] p')->text()));
        self::assertSame('The result also appears on their profile, as a pair or team result with you. They are told once, and can remove themselves.', self::spaced($crawler->filter('[data-testid="import-explain-player-partner"] p')->text()));
        self::assertSame('Your file gives no exact day. The result is added as “March 2021” - it counts everywhere except in things that need a day, like the calendar and streaks.', self::spaced($crawler->filter('[data-testid="import-explain-month-only"] p')->text()));
        self::assertSame('Much faster or slower than your other results suggest for this puzzle. We ask so a typing slip does not end up on a leaderboard - if it is right, say so and it is added.', self::spaced($crawler->filter('[data-testid="import-explain-unusual-time"] p')->text()));

        // "Where you are": step 3 says who the file names - and nobody when it names nobody
        $people = $this->browser->request('GET', '/en/import/' . $importId)->filter('[data-testid="import-flow-line"][data-step="people"]');
        self::assertSame('open', $people->attr('data-state'));
        self::assertStringContainsString('Tell us who 2 people are', self::spaced($people->text()));
        $this->database->executeStatement("UPDATE data_import_person SET decided_how = 'player' WHERE import_id = :id AND decided_how = 'default'", ['id' => $importId]);
        $people = $this->browser->request('GET', '/en/import/' . $importId)->filter('[data-testid="import-flow-line"][data-step="people"]');
        self::assertSame('done', $people->attr('data-state'));
        self::assertStringContainsString('People in your file: 3 - players: 1, guests: 2', self::spaced($people->text()));

        [$nobody, $nobodyImportId] = $this->importOfRows('listnobody', 2);
        TestingLogin::asPlayer($this->browser, $nobody->id->toString());
        $people = $this->browser->request('GET', '/en/import/' . $nobodyImportId)->filter('[data-testid="import-flow-line"][data-step="people"]');
        self::assertSame(['done', 'Nobody else is named.'], [$people->attr('data-state'), self::spaced($people->filter('[data-testid="import-flow-line-text"]')->text())]);
    }

    public function testAnotherPlayersImportIsNotFoundAndEveryChangeNeedsItsToken(): void
    {
        [$owner, $importId, $rowIds] = $this->importOfRows('listowner', 2);
        [$other, $otherImportId] = $this->importOfRows('listother', 1);
        $path = '/en/import/' . $importId . '/add/list';

        // Nobody signed in: the sign-in page
        $this->browser->request('GET', $path);
        self::assertResponseStatusCodeSame(302);

        TestingLogin::asPlayer($this->browser, $owner->id->toString());
        self::assertCount(2, $this->browser->request('GET', $path)->filter('[data-testid="import-add-list-row"]'));
        // Without its token a change is refused before anything is read
        $this->browser->request('POST', $path, ['action' => 'leave_out', 'row' => $rowIds[0]]);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($this->browser, $other->id->toString());
        $token = (string) $this->browser->request('GET', '/en/import/' . $otherImportId . '/add/list')->filter('[data-testid="import-add-list-row"] input[name="_token"]')->first()->attr('value');
        $this->browser->request('GET', $path);
        self::assertResponseStatusCodeSame(404);

        foreach ([['action' => 'leave_out', 'row' => $rowIds[0]], ['action' => 'put_back', 'row' => $rowIds[0]], ['action' => 'leave_out_puzzle', 'puzzle' => Uuid::uuid7()->toString()], ['action' => 'leave_out_sheet', 'sheet' => Uuid::uuid7()->toString(), 'version' => 1]] as $fields) {
            $this->browser->request('POST', $path, [...$fields, '_token' => $token]);
            self::assertResponseStatusCodeSame(404, $fields['action']);
        }

        // Their own import with the owner's row: nothing of the owner's is touched
        $this->browser->request('POST', '/en/import/' . $otherImportId . '/add/list', ['_token' => $token, 'action' => 'leave_out', 'row' => $rowIds[0]]);
        self::assertContains($this->browser->getResponse()->getStatusCode(), [303, 404]);
        self::assertSame(['waiting', 'waiting'], $this->database->fetchFirstColumn('SELECT state FROM data_import_row WHERE import_id = :id ORDER BY row_number', ['id' => $importId]));

        // Somebody else altogether
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheReviewAndTheListCostTheSameForThreeRowsAndForSixty(): void
    {
        $budgets = [];

        foreach (['few' => 3, 'many' => 60] as $size => $rows) {
            [$player, $importId] = $this->importOfRows('listbudget' . $size, $rows, people: true);
            TestingLogin::asPlayer($this->browser, $player->id->toString());
            $budgets[$size] = [
                'review' => $this->statements('/en/import/' . $importId . '/add'),
                'list' => $this->statements('/en/import/' . $importId . '/add/list'),
                'search' => $this->statements('/en/import/' . $importId . '/add/list?q=puzzle&makes=results'),
                'home' => $this->statements('/en/import'),
            ];
        }

        self::assertSame($budgets['few'], $budgets['many'], 'the number of statements must not grow with the rows');

        // On top of what every signed-in page loads (Imports home reads two of its own): the list - the import, what
        // an "Add" would do with its sheets, a page of rows (3); the review of a file that names people - the import,
        // the summary, the rows it shows, the equal rows, the people's counts and who the named ones are (6)
        $signedIn = $budgets['few']['home'] - 2;
        self::assertSame(['review' => $signedIn + 6, 'list' => $signedIn + 3, 'search' => $signedIn + 3], array_diff_key($budgets['few'], ['home' => 1]));
    }

    /**
     * An import of a new player whose rows are all ready: results of one made-up puzzle - with $people every row a
     * pair result with a guest.
     *
     * @return array{\SpeedPuzzling\Web\Entity\Player, string, list<string>}
     */
    private function importOfRows(string $name, int $rows, bool $people = false): array
    {
        $player = $this->seedPairingPlayer($name);
        $marker = 'Zq' . ucfirst($name);
        $this->seedCataloguePuzzle($marker . ' Puzzle', 500, $this->seedBrand($marker . 'brand'));

        [$import, $sheet] = $this->importOf($player);
        $rowIds = [];

        for ($row = 0; $row < $rows; $row++) {
            $rowIds[] = $this->resultRow(
                $import,
                $sheet,
                $marker . ' Puzzle',
                500,
                $marker . 'brand',
                (new DateTimeImmutable('2023-01-01'))->modify('+' . $row . ' days')->format('Y-m-d'),
                3000 + $row,
                $people ? ['type' => 'duo', 'people' => ['Anna']] : [],
            );
        }

        $this->pair($import);
        $this->sheetsAreRead($import->id->toString());

        return [$player, $import->id->toString(), $rowIds];
    }

    /**
     * One more sheet of the import, as the file's reading leaves it.
     */
    private function sheet(DataImport $import, int $position, string $title): DataImportSheet
    {
        $entityManager = $this->pairingEntityManager();
        $managed = $entityManager->find(DataImport::class, $import->id->toString());
        self::assertNotNull($managed);
        $sheet = new DataImportSheet(Uuid::uuid7(), $managed, $position, $title);
        $entityManager->persist($sheet);
        $entityManager->flush();
        $this->database->executeStatement('UPDATE data_import_sheet SET mapping_version = 1, parsed_version = 1 WHERE id = :id', ['id' => $sheet->id->toString()]);

        return $sheet;
    }

    /**
     * The import's puzzles are built again (as the queue does after every change of its rows) and each is matched
     * with the catalogue puzzle of its name - the file names no brand, so the rules alone would only suggest it.
     *
     * @param array<string, string> $puzzles name => catalogue puzzle id
     */
    private function matched(string $importId, array $puzzles): void
    {
        $queue = self::getContainer()->get('messenger.transport.imports');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        $queue->reset();
        $this->pair($importId);

        foreach ($puzzles as $name => $puzzleId) {
            $this->database->executeStatement(
                "UPDATE data_import_puzzle SET choice = 'catalogue', puzzle_id = :puzzleId WHERE import_id = :importId AND name = :name",
                ['puzzleId' => $puzzleId, 'importId' => $importId, 'name' => $name],
            );
        }
    }

    private function rowIdOn(string $importId, string $sheetTitle, int $rowNumber): string
    {
        $id = $this->database->fetchOne(
            'SELECT r.id FROM data_import_row r INNER JOIN data_import_sheet sheet ON sheet.id = r.sheet_id WHERE r.import_id = :id AND sheet.title = :title AND r.row_number = :row',
            ['id' => $importId, 'title' => $sheetTitle, 'row' => $rowNumber],
        );
        self::assertIsString($id);

        return $id;
    }

    /**
     * What "Check and add" says an "Add" would take and make now: rows, results.
     *
     * @return array{null|string, null|string}
     */
    private function reviewCounts(string $importId): array
    {
        $counts = $this->browser->request('GET', '/en/import/' . $importId . '/add')->filter('[data-testid="import-add-counts"]');
        self::assertResponseIsSuccessful();

        return [$counts->attr('data-rows'), $counts->attr('data-results')];
    }

    /**
     * The scenario's sheets stand for ones that are mapped and read.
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
     * @return list<string>
     */
    private static function rowIds(Crawler $page): array
    {
        return $page->filter('[data-testid="import-add-list-row"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-id'));
    }

    private static function row(Crawler $page, string $rowId): Crawler
    {
        return $page->filter('[data-testid="import-add-list-row"][data-row-id="' . $rowId . '"]');
    }

    private static function note(Crawler $page, string $rowId): string
    {
        return self::spaced(self::row($page, $rowId)->filter('[data-testid="import-add-list-note"]')->text());
    }

    private static function spaced(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
