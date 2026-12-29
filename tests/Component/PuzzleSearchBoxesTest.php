<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * A search finds puzzles by the name of their box: the rows say so and the box stands above them
 * (docs/features/multi-box/README.md "As built: a search by the name of a box").
 */
final class PuzzleSearchBoxesTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use QueryCountAssertions;

    private const string ONE = PuzzleFixture::PUZZLE_1000_03;
    private const string TWO = PuzzleFixture::PUZZLE_1000_05;
    private const string THREE = PuzzleFixture::PUZZLE_300;
    private const string FOUR = PuzzleFixture::PUZZLE_6000;

    private KernelBrowser $client;
    private Connection $database;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
    }

    public function testThePuzzlesOfABoxSayWhyTheyWereFoundAndTheBoxStandsAboveThem(): void
    {
        $boxId = $this->box([self::ONE, self::TWO, new PuzzleBoxPlace(self::FOUR, wholeAsOne: true)], 'Ukiyo-E <Quartet>');
        $page = $this->search('ukiyo-e');

        // Puzzles are counted, "all of them as one picture" is one too
        self::assertSame('3 puzzles', $page->filter('#puzzle-search-count')->text());

        foreach ([self::ONE, self::TWO, self::FOUR] as $puzzleId) {
            $line = $page->filter("#puzzle-list-item-{$puzzleId} .puzzle-row-box");
            self::assertSame('In the box Ukiyo-E <Quartet>', $line->text());
            self::assertSame('Ukiyo-E', $line->filter('.search-highlight')->text());
            self::assertSame('/en/box/' . $boxId, $line->attr('href'));
        }

        $card = $page->filter('.puzzle-search-boxes .collection-box');
        self::assertCount(1, $card);
        self::assertSame('Ukiyo-E <Quartet>', $card->filter('.collection-box-title')->text());
        self::assertSame('Ukiyo-E', $card->filter('.collection-box-title .search-highlight')->text());
        self::assertSame('/en/box/' . $boxId, $card->filter('.collection-box-title')->attr('href'));
        self::assertCount(2, $card->filter('.puzzle-box-tile'));
        // Nothing to tick or to open, and a guest has solved nothing
        self::assertCount(0, $card->filter('input, button'));
        self::assertStringNotContainsString('solved', $card->filter('.collection-box-facts')->text());
        self::assertCount(0, $page->filter('.puzzle-search-boxes .show-rest'));

        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);
        self::assertStringContainsString('of 2 solved', $this->search('ukiyo-e')->filter('.puzzle-search-boxes .collection-box-facts')->text());
    }

    public function testTheLineStaysWhenThePuzzlesOwnNameMatchesAndIsNowhereElse(): void
    {
        $this->database->executeStatement("UPDATE puzzle SET name = 'Lantern Street', search_names = E'\\nlantern street\\n' WHERE id = :id", ['id' => self::ONE]);
        $this->database->executeStatement("UPDATE puzzle SET name = 'Lantern Garden', search_names = E'\\nlantern garden\\n' WHERE id = :id", ['id' => self::THREE]);
        $this->box([self::ONE, self::TWO], 'Lantern Nights');

        $page = $this->search('lantern');
        self::assertSame('3 puzzles', $page->filter('#puzzle-search-count')->text());
        self::assertCount(1, $page->filter('#puzzle-list-item-' . self::ONE . ' .puzzle-row-box'));
        self::assertCount(1, $page->filter('#puzzle-list-item-' . self::TWO . ' .puzzle-row-box'));
        self::assertCount(0, $page->filter('#puzzle-list-item-' . self::THREE . ' .puzzle-row-box'));

        // Found by its own name only: the box is not what was looked for
        $page = $this->search('lantern street');
        self::assertCount(1, $page->filter('#puzzle-list-item-' . self::ONE));
        self::assertCount(0, $page->filter('.puzzle-row-box, .puzzle-search-boxes'));

        // Without words nobody asks for a box, and two letters are none
        self::assertCount(0, $this->search(null, ['pieces' => '1000'])->filter('.puzzle-row-box, .puzzle-search-boxes'));
        self::assertCount(0, $this->search('la')->filter('.puzzle-row-box, .puzzle-search-boxes'));
    }

    public function testTheWholeNameIsFirstThenOneThatBeginsLikeItTheNewestFirst(): void
    {
        $names = static fn (Crawler $page): array => $page->filter('.puzzle-search-boxes .collection-box-title')->each(static fn (Crawler $name): string => $name->text());
        $rest = static fn (Crawler $page): Crawler => $page->filter('.puzzle-search-boxes [data-controller="show-rest"] .show-rest');

        $this->box([self::ONE, self::TWO], 'Winter Lights');
        self::assertCount(0, $rest($this->search('winter lights')));

        // Confirmed in this order
        foreach (['The Winter Lights' => [self::TWO, self::THREE], 'Winter Lights One' => [self::ONE, self::THREE], 'Winter Lights Two' => [self::ONE, self::FOUR]] as $name => $puzzles) {
            $this->database->executeStatement("UPDATE puzzle_box SET confirmed_at = confirmed_at - interval '1 day'");
            $this->box($puzzles, $name);
        }

        $page = $this->search('winter lights');
        self::assertSame(['Winter Lights', 'Winter Lights Two', 'Winter Lights One', 'The Winter Lights'], $names($page));
        // On a phone the first one, on a computer a row of three: what waits is the styles' (_puzzle-box.scss)
        self::assertCount(3, $page->filter('.puzzle-search-boxes [data-show-rest-target="row"]'));
        self::assertSame('Show all 4 boxes', $rest($page)->text());
        self::assertCount(0, $page->filter('.puzzle-search-boxes-rest.d-lg-none'));
        // In more than one of them: a row names one box
        self::assertSame('In the box Winter Lights', $page->filter('#puzzle-list-item-' . self::ONE . ' .puzzle-row-box')->text());

        // Three fill the row of a computer, only a phone has something to open
        $page = $this->search('winter lights', ['pieces' => (string) $this->piecesOnlyIn(self::FOUR)]);
        self::assertSame(['Winter Lights Two'], $names($page));
        $this->database->executeStatement("DELETE FROM puzzle_box WHERE name = 'The Winter Lights'");
        self::assertSame('Show all 3 boxes', $this->search('winter lights')->filter('.puzzle-search-boxes-rest.d-lg-none .show-rest')->text());
        $this->database->executeStatement("DELETE FROM puzzle_box WHERE name = 'Winter Lights One'");
        self::assertSame('Show both boxes', $this->search('winter lights')->filter('.puzzle-search-boxes-rest.d-lg-none .show-rest')->text());
    }

    public function testABoxIsFoundByItsOtherNamesAndWithoutItsPunctuation(): void
    {
        $this->box([self::ONE, self::TWO], 'Ukiyo-E Quartet', new PuzzleNames([new PuzzleName('Japanische Holzschnitte', 'de'), new PuzzleName('Estampes japonaises', 'fr')]));
        $line = static fn (Crawler $page): string => $page->filter('#puzzle-list-item-' . self::ONE . ' .puzzle-row-box')->text();

        foreach (['ukiyo e', 'ukiyoe', 'Ukiyo–E quartet'] as $typed) {
            $page = $this->search($typed);
            self::assertSame('2 puzzles', $page->filter('#puzzle-search-count')->text(), $typed);
            self::assertSame('In the box Ukiyo-E Quartet', $line($page), $typed);
            self::assertCount(1, $page->filter('.puzzle-search-boxes .collection-box'), $typed);
        }

        // Which of its names it was, where the main one does not say it
        $page = $this->search('holzschnitte');
        self::assertSame('In the box Ukiyo-E Quartet · Japanische Holzschnitte', $line($page));
        self::assertSame('Holzschnitte', $page->filter('#puzzle-list-item-' . self::ONE . ' .puzzle-row-box .search-highlight')->text());
        self::assertSame('Matched: Japanische Holzschnitte', $page->filter('.puzzle-search-boxes .puzzle-name-matched')->text());

        // The puzzle was found by a name of its own as well: "Matched" is said once in its row, about the puzzle
        $this->database->executeStatement(
            "UPDATE puzzle SET alternative_names = :names, search_names = search_names || E'alte holzschnitte\\n' WHERE id = :id",
            ['names' => '[{"name": "Alte Holzschnitte", "language": "de"}]', 'id' => self::ONE],
        );
        $row = $this->search('holzschnitte')->filter('#puzzle-list-item-' . self::ONE);
        self::assertSame(['Matched: Alte Holzschnitte'], $row->filter('.puzzle-name-matched')->each(static fn (Crawler $name): string => $name->text()));
        self::assertCount(1, $row->filter('.puzzle-row-box'));
        // The main name of the box says the word: no other name beside it, on the card neither
        $this->box([self::THREE, self::FOUR], 'Holzschnitte', new PuzzleNames([new PuzzleName('Neue Holzschnitte', 'de')]));
        $page = $this->search('holzschnitte');
        self::assertSame('In the box Holzschnitte', $page->filter('#puzzle-list-item-' . self::THREE . ' .puzzle-row-box')->text());
        self::assertCount(1, $page->filter('.puzzle-search-boxes .puzzle-name-matched'));
    }

    public function testNothingTellsOfAPuzzleTheBoxPageWouldNotShow(): void
    {
        $this->box([self::ONE, self::TWO, self::THREE], 'Ukiyo-E');

        foreach (["hide_until = '2099-01-01'", "hide_image_until = '2099-01-01'", 'approved = false'] as $hidden) {
            $this->database->executeStatement("UPDATE puzzle SET {$hidden} WHERE id = :id", ['id' => self::THREE]);
            $page = $this->search('ukiyo-e');
            self::assertSame('2 puzzles', $page->filter('#puzzle-search-count')->text(), $hidden);
            self::assertCount(2, $page->filter('.puzzle-row-box'), $hidden);
            self::assertCount(2, $page->filter('.puzzle-search-boxes .puzzle-box-tile'), $hidden);
            self::assertStringContainsString('2 puzzles', $page->filter('.puzzle-search-boxes .collection-box-facts')->text(), $hidden);
            self::assertStringNotContainsString(self::THREE, $page->html(), $hidden);

            // Found by its own name (an unapproved one is) it still says nothing of the box, and one left alone has no box
            $this->database->executeStatement("UPDATE puzzle SET name = 'Ukiyo-E', search_names = E'\\nukiyo-e\\n' WHERE id = :id", ['id' => self::THREE]);
            self::assertCount(0, $this->search('ukiyo-e')->filter('#puzzle-list-item-' . self::THREE . ' .puzzle-row-box'), $hidden);
            $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => self::TWO]);
            self::assertCount(0, $this->search('ukiyo-e')->filter('.puzzle-row-box, .puzzle-search-boxes'), $hidden);
            $this->database->executeStatement("UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true, search_names = E'\\nother\\n' WHERE id IN (:two, :three)", ['two' => self::TWO, 'three' => self::THREE]);
        }
    }

    public function testABoxNeedsAPuzzleTheOtherFiltersLeave(): void
    {
        $this->database->executeStatement('UPDATE puzzle SET manufacturer_id = :brand, pieces_count = 1000 WHERE id = :id', ['brand' => ManufacturerFixture::MANUFACTURER_TREFL, 'id' => self::ONE]);
        $this->database->executeStatement('UPDATE puzzle SET manufacturer_id = :brand, pieces_count = 500 WHERE id IN (:two, :three, :four)', [
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'two' => self::TWO, 'three' => self::THREE, 'four' => self::FOUR,
        ]);
        $mixed = $this->box([self::ONE, self::TWO], 'Lantern Mixed');
        $other = $this->box([self::THREE, self::FOUR], 'Lantern Other');
        $boxes = static fn (Crawler $page): array => $page->filter('.puzzle-search-boxes .collection-box-title')->each(static fn (Crawler $link): string => basename((string) $link->attr('href')));

        self::assertEqualsCanonicalizing([$mixed, $other], $boxes($this->search('lantern')));

        foreach ([['brandId' => ManufacturerFixture::MANUFACTURER_TREFL], ['pieces' => '1000']] as $filters) {
            $page = $this->search('lantern', $filters);
            self::assertSame('1 puzzle', $page->filter('#puzzle-search-count')->text());
            self::assertSame([$mixed], $boxes($page));
            // The box is whole, whatever is chosen
            self::assertCount(2, $page->filter('.puzzle-search-boxes .puzzle-box-tile'));
        }
    }

    public function testTheNextPagesSayItToo(): void
    {
        $boxId = $this->box([self::ONE, self::TWO], 'Ukiyo-E');
        $this->client->request('GET', '/en/puzzle-search-items?search=ukiyo-e&offset=1');
        self::assertResponseIsSuccessful();
        /** @var array{html: string} $answer */
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $rows = new Crawler($answer['html']);
        self::assertCount(1, $rows->filter('.puzzle-list-item'));
        self::assertSame(['/en/box/' . $boxId], $rows->filter('.puzzle-row-box')->each(static fn (Crawler $line): null|string => $line->attr('href')));
        // The box itself is on the page already
        self::assertCount(0, $rows->filter('.collection-box'));
    }

    public function testWordsCostOneStatementAndFiltersOneMoreOnlyWhereABoxWasFound(): void
    {
        $this->box([self::ONE, self::TWO], 'Puzzle Lantern');
        /** @param array<string, mixed> $filters */
        $asked = function (null|string $words, array $filters = []): array {
            $component = $this->createLiveComponent('PuzzleSearch', ['search' => $words, ...$filters], $this->client);
            $component->setRouteLocale('en');
            $component->render();
            $this->startCountingQueries($this->client);
            $component->refresh();
            $statements = $this->executedSql($this->client);

            return [
                count(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'puzzle_box.name_key LIKE'))),
                count(array_filter($statements, static fn (string $sql): bool => str_starts_with($sql, "SELECT puzzle.id\nFROM puzzle\n"))),
            ];
        };

        self::assertSame([1, 0], $asked('lantern'));
        self::assertSame([1, 1], $asked('lantern', ['pieces' => '1000']));
        // Puzzles, but no box of that name
        self::assertSame([1, 0], $asked('trefl', ['pieces' => '1000']));
        self::assertSame([0, 0], $asked('pu'));
        self::assertSame([0, 0], $asked(null, ['pieces' => '1000']));
        self::assertSame([0, 0], $asked('nothing is called like this'));
    }

    private function piecesOnlyIn(string $puzzleId): int
    {
        $this->database->executeStatement('UPDATE puzzle SET pieces_count = 1234 WHERE id = :id', ['id' => $puzzleId]);

        return 1234;
    }

    /**
     * @param list<string|PuzzleBoxPlace> $puzzles
     */
    private function box(array $puzzles, string $name, PuzzleNames $otherNames = new PuzzleNames()): string
    {
        return PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), $puzzles, $name, alternativeNames: $otherNames);
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function search(null|string $words, array $filters = []): Crawler
    {
        $component = $this->createLiveComponent('PuzzleSearch', ['search' => $words, ...$filters], $this->client);
        $component->setRouteLocale('en');

        return new Crawler($component->refresh()->render()->toString());
    }
}
