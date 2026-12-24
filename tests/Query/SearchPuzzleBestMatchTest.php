<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Message\RebuildPuzzleSearchKeys;
use SpeedPuzzling\Web\Query\GetImportPuzzleScreen;
use SpeedPuzzling\Web\Query\GetPuzzleSearchKeyDrift;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Tests\ChangesPuzzleRecords;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LinksPuzzleArtists;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The catalogue search on the search keys (PuzzleTextSearch): every name of a puzzle matches, folded like the keys
 * (accents, case, full-width forms), and "best match" orders by the six tiers of docs/features/puzzle-names/README.md.
 */
final class SearchPuzzleBestMatchTest extends KernelTestCase
{
    use ChangesPuzzleRecords;
    use LinksPuzzleArtists;

    private SearchPuzzle $searchPuzzle;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->searchPuzzle = self::getContainer()->get(SearchPuzzle::class);
    }

    public function testBestMatchOrdersByTier(): void
    {
        // None of them is solved, so only the tier tells them apart
        self::changePuzzleBrandCode(PuzzleFixture::PUZZLE_9000, 'TIGER');                    // 6 the exact brand code
        self::renamePuzzle(PuzzleFixture::PUZZLE_6000, 'Puzzle 18', self::names('Tiger'));   // 5 a whole (other) name
        self::renamePuzzle(PuzzleFixture::PUZZLE_5000, 'White Tiger Cub');                    // 4 a whole word of a name
        self::renamePuzzle(PuzzleFixture::PUZZLE_4000, 'Tigers');                             // 3 a name only starts with it
        self::renamePuzzle(PuzzleFixture::PUZZLE_3000, 'Sabertiger');                         // 2 a name contains it
        self::changePuzzleBrandCode(PuzzleFixture::PUZZLE_2000, 'XTIGER9');                   // 1 a part of a code

        $expected = [
            PuzzleFixture::PUZZLE_9000,
            PuzzleFixture::PUZZLE_6000,
            PuzzleFixture::PUZZLE_5000,
            PuzzleFixture::PUZZLE_4000,
            PuzzleFixture::PUZZLE_3000,
            PuzzleFixture::PUZZLE_2000,
        ];

        self::assertSame($expected, $this->search('tiger'));
        // Folded like the keys: case, accents, full-width letters
        self::assertSame($expected, $this->search('TÍGER'));
        self::assertSame($expected, $this->search('ｔｉｇｅｒ'));

        // Every other sort keeps the match as the tiebreak only
        self::assertSame(
            [PuzzleFixture::PUZZLE_2000, PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_3000, PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_5000],
            $this->search('tiger', 'a-z'),
        );
    }

    /**
     * "parrot" (feedback 2026-11-10): the most solved "Puzzle Moment: Parrot" came after barely solved names that only
     * begin with the word ("Parrots", "Parrot Tropics"). A whole word anywhere - also in an other name - is one rank,
     * ordered by the most solved; only an exact name stays above it.
     */
    public function testAWholeWordAnywhereRanksAsOneAndTheMostSolvedLeadsIt(): void
    {
        [$solved, $moreSolved] = $this->twoSolvedPuzzles();

        self::renamePuzzle(PuzzleFixture::PUZZLE_9000, 'Parrot');                                     // 5
        self::renamePuzzle($moreSolved, 'Puzzle Moment: Parrot');                                      // 4, most solved
        self::renamePuzzle($solved, 'Rainforest', self::names('Little parrot'));                       // 4 in an other name
        self::renamePuzzle(PuzzleFixture::PUZZLE_6000, 'Parrot Tropics');                              // 4, nobody solved it
        self::renamePuzzle(PuzzleFixture::PUZZLE_5000, 'Parrots');                                     // 3
        self::renamePuzzle(PuzzleFixture::PUZZLE_4000, 'Two parrots');                                 // 3
        self::renamePuzzle(PuzzleFixture::PUZZLE_3000, 'Sparrot');                                     // 2

        self::assertSame(
            [PuzzleFixture::PUZZLE_9000, $moreSolved, $solved, PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_3000],
            $this->search('parrot'),
        );
    }

    /**
     * "Cat's" (feedback 2026-12-06): the fold makes "Cat's" and "Cats" one name, so the many puzzles named just "Cats"
     * (whole name, tier 5) buried "Cat's Got Mail". A typed apostrophe now puts the names holding it first - any
     * apostrophe typed or stored (’ from a phone) - with the usual tiers among them; without one nothing changes.
     */
    public function testATypedApostropheRanksTheNamesHoldingItFirst(): void
    {
        self::renamePuzzle(PuzzleFixture::PUZZLE_9000, 'Cats');
        self::renamePuzzle(PuzzleFixture::PUZZLE_6000, 'Cat’s Got Mail');
        self::renamePuzzle(PuzzleFixture::PUZZLE_5000, 'Cats Got Mail');
        self::renamePuzzle(PuzzleFixture::PUZZLE_4000, "Cat's");
        self::renamePuzzle(PuzzleFixture::PUZZLE_3000, 'Puzzle 3000', self::names("The cat's whiskers"));
        self::renamePuzzle(PuzzleFixture::PUZZLE_2000, 'Wildcats');

        $withApostrophe = [
            PuzzleFixture::PUZZLE_4000, // the whole name
            PuzzleFixture::PUZZLE_6000, // a whole word, ’ stored
            PuzzleFixture::PUZZLE_3000, // a whole word of an other name
            PuzzleFixture::PUZZLE_9000, // then as before: a whole name "Cats"
            PuzzleFixture::PUZZLE_5000, // a whole word
            PuzzleFixture::PUZZLE_2000, // contains it
        ];
        self::assertSame($withApostrophe, $this->search("Cat's"));
        self::assertSame($withApostrophe, $this->search('cat’s'));
        self::assertSame([PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_5000], $this->search("Cat's g"));

        // Nothing typed for an apostrophe: the order of the fold alone, the whole names "Cats" and "Cat's" first
        $found = $this->search('cats');
        self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_4000], array_slice($found, 0, 2));
        self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_3000], array_slice($found, 2, 3));
        self::assertSame(PuzzleFixture::PUZZLE_2000, $found[5]);
        self::assertCount(6, $found);
        self::assertSame($found, $this->search("'cats'"), 'apostrophes only around the words hold no name');

        // The data import's catalogue search shares score(): the names holding the apostrophe first there too
        $imported = self::getContainer()->get(GetImportPuzzleScreen::class)->search(PlayerFixture::PLAYER_REGULAR, "Cat's", null);
        self::assertNotSame([], $imported);
        self::assertContains($imported[0]->puzzleId, [PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_3000]);

        // The count is the fold's: the apostrophe orders, it never finds or hides
        self::assertSame(
            $this->searchPuzzle->countByUserInput(null, 'cats', PiecesRange::any(), null),
            $this->searchPuzzle->countByUserInput(null, "cat's", PiecesRange::any(), null),
        );
    }

    /**
     * Production after the deploy, before rebuild-puzzle-search-keys: the new key is null - the old order, no error;
     * the dry run reports the puzzle and the rebuild fills its key.
     */
    public function testWithoutTheApostropheKeyTheOrderIsTheOldOneUntilTheRebuild(): void
    {
        self::renamePuzzle(PuzzleFixture::PUZZLE_9000, 'Cats');
        self::renamePuzzle(PuzzleFixture::PUZZLE_6000, "Cat's Got Mail");
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE puzzle SET search_names_apostrophes = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_6000]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame([PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_6000], $this->search("Cat's"));

        $drift = self::getContainer()->get(GetPuzzleSearchKeyDrift::class)->forIds([PuzzleFixture::PUZZLE_6000]);
        self::assertCount(1, $drift);
        self::assertNull($drift[0]->storedApostrophes);
        self::assertSame("\ncat's got mail\n", $drift[0]->expectedApostrophes);

        $changed = self::getContainer()->get(MessageBusInterface::class)
            ->dispatch(new RebuildPuzzleSearchKeys([PuzzleFixture::PUZZLE_6000]))
            ->last(HandledStamp::class)?->getResult();
        self::assertSame([PuzzleFixture::PUZZLE_6000], $changed);
        self::assertSame([PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_9000], $this->search("Cat's"));
    }

    /**
     * Punctuation need not be typed as the name writes it (feedback 2026-12-06): typed without it, with other
     * punctuation, or with punctuation the name lacks. Whatever matched before keeps its rank.
     */
    public function testPunctuationNeedNotBeTypedAsTheNameWritesIt(): void
    {
        self::renamePuzzle(PuzzleFixture::PUZZLE_9000, 'Spider-Man');
        self::renamePuzzle(PuzzleFixture::PUZZLE_6000, 'Mr. Bean: Holiday');
        self::renamePuzzle(PuzzleFixture::PUZZLE_5000, 'Rock & Roll');
        self::renamePuzzle(PuzzleFixture::PUZZLE_4000, 'Time: 10:30');
        self::renamePuzzle(PuzzleFixture::PUZZLE_3000, 'Mr Bean');
        self::renamePuzzle(PuzzleFixture::PUZZLE_2000, 'Puzzle 2000', self::names('Spider–Man and Friends'));

        $cases = [
            // The name has punctuation, the typed text none
            'spiderman' => [PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_2000],
            'spider man' => [PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_2000],
            'rock roll' => [PuzzleFixture::PUZZLE_5000],
            'time 10 30' => [PuzzleFixture::PUZZLE_4000],
            'time 1030' => [PuzzleFixture::PUZZLE_4000],
            // Typed as written, and the other spelling - a whole name of it first, like any whole name
            'spider-man' => [PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_2000],
            'mr. bean' => [PuzzleFixture::PUZZLE_3000, PuzzleFixture::PUZZLE_6000],
            // The typed text has punctuation, the name none
            'mr bean' => [PuzzleFixture::PUZZLE_3000, PuzzleFixture::PUZZLE_6000],
            // Different punctuation on both sides (en dash typed, hyphen stored and the other way round)
            'spider–man' => [PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_2000],
            'rock + roll' => [PuzzleFixture::PUZZLE_5000],
        ];

        foreach ($cases as $typed => $expected) {
            self::assertSame($expected, $this->search($typed), $typed);
            self::assertSame(count($expected), $this->searchPuzzle->countByUserInput(null, $typed, PiecesRange::any(), null), $typed);
        }

        // Punctuation alone is no spelling of anything (an empty variant would be '%%' - every puzzle)
        self::assertSame([], $this->search('!&'));
        self::assertSame([], $this->search('- . -'));
    }

    public function testAWholeWordOfPunctuationOrSeveralWords(): void
    {
        self::renamePuzzle(PuzzleFixture::PUZZLE_9000, 'Rome (Italy)');
        self::renamePuzzle(PuzzleFixture::PUZZLE_6000, 'Rome (Italy) at night');
        self::renamePuzzle(PuzzleFixture::PUZZLE_5000, 'Romeo (Italy)');
        self::renamePuzzle(PuzzleFixture::PUZZLE_4000, 'Old Rome (Italy)s');

        // Regex metacharacters are literal; "(italy)" ends on punctuation, so anything may follow it
        self::assertSame(
            [PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_6000],
            $this->search('rome (italy)'),
        );
    }

    public function testAWholeNameComesBeforeTheNamesStartingWithIt(): void
    {
        // "Puzzle 1" is a whole name, "Puzzle 10".."Puzzle 19" start with it
        $found = $this->search('puzzle 1');

        self::assertSame(PuzzleFixture::PUZZLE_500_01, $found[0]);
        self::assertContains(PuzzleFixture::PUZZLE_1000_05, $found);
        self::assertNotContains(PuzzleFixture::PUZZLE_500_02, $found);
    }

    public function testEveryNameOfAPuzzleIsSearched(): void
    {
        // PUZZLE_1000_02 is also "Kouzelná zahrada" (cs) and "Zauberhafter Garten" (de), PUZZLE_300 "Kouzelna zahrada"
        self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_300], $this->search('kouzelná'));
        self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_300], $this->search('KOUZELNA ZAHRADA'));
        self::assertSame([PuzzleFixture::PUZZLE_1000_02], $this->search('zauberhafter garten'));
    }

    public function testTwoLetterAndJapaneseQueries(): void
    {
        // Two letters: a part of a name, or a whole brand code
        self::changePuzzleBrandCode(PuzzleFixture::PUZZLE_9000, 'NA');
        self::assertSame(
            [PuzzleFixture::PUZZLE_9000],
            array_slice($this->search('na'), 0, 1),
        );
        self::assertEqualsCanonicalizing(
            [PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_300],
            $this->search('ná'),
        );

        // PUZZLE_HIDDEN_IMAGE is also 魔法の庭 (ja)
        self::assertSame([PuzzleFixture::PUZZLE_HIDDEN_IMAGE], $this->search('魔法'));
        self::assertSame([PuzzleFixture::PUZZLE_HIDDEN_IMAGE], $this->search('魔法の庭'));
    }

    public function testTypedWildcardsAreLiteralAlsoInFullWidth(): void
    {
        self::renamePuzzle(PuzzleFixture::PUZZLE_1500_01, '100% Cotton');
        self::renamePuzzle(PuzzleFixture::PUZZLE_1500_02, 'Under_score');
        self::renamePuzzle(PuzzleFixture::PUZZLE_2000, 'Back\\slash');

        self::assertSame([PuzzleFixture::PUZZLE_1500_01], $this->search('%'));
        self::assertSame([PuzzleFixture::PUZZLE_1500_01], $this->search('％'));
        self::assertSame([PuzzleFixture::PUZZLE_1500_02], $this->search('_'));
        self::assertSame([PuzzleFixture::PUZZLE_1500_02], $this->search('＿'));
        self::assertSame([PuzzleFixture::PUZZLE_2000], $this->search('\\'));
        self::assertSame([PuzzleFixture::PUZZLE_2000], $this->search('＼'));
        self::assertSame([], $this->search('abc\\'));
    }

    /**
     * One brand sells several puzzles under one name: such ties straddle page boundaries, and every page must order
     * them the same way - by id last - or a puzzle shows twice and another never
     */
    public function testPagesNeitherRepeatNorSkipPuzzlesThatTie(): void
    {
        // Ravensburger puzzles nobody solved: the same score, solves, name and brand
        $twins = [PuzzleFixture::PUZZLE_300, PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_1000_05];

        foreach ($twins as $puzzleId) {
            self::renamePuzzle($puzzleId, 'Twin Tower');
        }

        foreach (PuzzleSearchCriteria::VALID_SORTS as $sort) {
            $pageByPage = [];

            foreach (array_keys($twins) as $offset) {
                $page = $this->searchPuzzle->byUserInput(null, 'twin tower', PiecesRange::any(), null, $sort, $offset, 1);
                $pageByPage = [...$pageByPage, ...self::ids($page)];
            }

            self::assertSame($this->search('twin tower', $sort), $pageByPage, $sort);
            self::assertEqualsCanonicalizing($twins, $pageByPage, $sort);
        }
    }

    public function testNothingTypedIsNoTextFilter(): void
    {
        $everything = $this->searchPuzzle->countByUserInput(null, null, PiecesRange::any(), null);

        foreach (['', '   ', "\t\u{200B}"] as $search) {
            self::assertSame($everything, $this->searchPuzzle->countByUserInput(null, $search, PiecesRange::any(), null));
        }
    }

    /**
     * Count and page share the condition: the count is the number of rows over all pages, none twice
     */
    public function testCountAgreesWithEveryPage(): void
    {
        foreach (['', 'a', 'puzzle', 'ná', '1', '％', '4005556', '99999', '魔法', 'xyzqw', 'ravensburger 500', 'puzzle 1000 pcs', '500 pieces'] as $search) {
            foreach (['best-match', 'most-solved', 'a-z'] as $sort) {
                $ids = [];

                for ($offset = 0; $offset < 200; $offset += 7) {
                    $page = $this->searchPuzzle->byUserInput(null, $search, PiecesRange::any(), null, $sort, $offset, 7);
                    $ids = [...$ids, ...self::ids($page)];

                    if (count($page) < 7) {
                        break;
                    }
                }

                self::assertSame(array_unique($ids), $ids, "\"$search\" by $sort");
                self::assertCount($this->searchPuzzle->countByUserInput(null, $search, PiecesRange::any(), null), $ids, "\"$search\" by $sort");
            }
        }
    }

    /**
     * "summer time" found the puzzle, "summer time 500", "summer time trefl" and "summer time 37533" did not (Jan,
     * 2026-12-23): with a brand, a piece count or a code among the words, each word may be any of them or in a name.
     */
    public function testABrandAPieceCountOrACodeMayBeTypedWithTheName(): void
    {
        self::renamePuzzle(PuzzleFixture::PUZZLE_500_01, 'Summer Time');       // Ravensburger
        self::renamePuzzle(PuzzleFixture::PUZZLE_500_02, 'Summer Times');      // Ravensburger
        self::renamePuzzle(PuzzleFixture::PUZZLE_500_03, 'Timeless Summer');   // Ravensburger
        self::renamePuzzle(PuzzleFixture::PUZZLE_9000, 'Summer Time');         // Ravensburger
        self::renamePuzzle(PuzzleFixture::PUZZLE_6000, 'Summer Time');         // Trefl
        self::changePuzzleBrandCode(PuzzleFixture::PUZZLE_6000, '37533');

        $of500 = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03];
        $cases = [
            // The puzzle named so first, then a name only starting so, then the words apart
            'summer time 500' => $of500,
            '500 summer time' => $of500,
            'Summer Time, 500 pieces' => $of500,
            'summer time 500pcs' => $of500,
            'summer time 500 dílků' => $of500,
            'summer time ravensburger 500' => $of500,
            // The unit still being typed
            'summer time 500 pie' => $of500,
            // A number is a piece count only as a whole ("wasgij 1" means the first one, not 1000 pieces), one letter
            // no start of a brand ("vitamin c")
            'summer time 5' => [],
            'summer time 50' => [],
            'summer time t' => [],
            'summer time tre' => [PuzzleFixture::PUZZLE_6000],
            'summer time 9,000' => [PuzzleFixture::PUZZLE_9000],
            'summer time trefl' => [PuzzleFixture::PUZZLE_6000],
            'TREFL summer time' => [PuzzleFixture::PUZZLE_6000],
            'summer time (Trefl)' => [PuzzleFixture::PUZZLE_6000],
            'summer time 37533' => [PuzzleFixture::PUZZLE_6000],
            'trefl 6000' => [PuzzleFixture::PUZZLE_6000],
            // Every word counts
            'summer time trefl 500' => [],
            'winter time 500' => [],
            // "500 pieces" is the piece count only, never a code or a part of a name
            'summer time 37533 pieces' => [],
        ];

        foreach ($cases as $typed => $expected) {
            self::assertSame($expected, $this->search($typed), $typed);
            self::assertSame(count($expected), $this->searchPuzzle->countByUserInput(null, $typed, PiecesRange::any(), null), $typed);
        }

        // Words of a name alone find what they found before: the text as typed
        self::assertEqualsCanonicalizing(
            [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_500_02],
            $this->search('summer time'),
        );
        self::assertSame([], $this->search('time summer'));

        // A generic word of a brand's name makes no brand search - with a piece count it goes along
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE manufacturer SET name = 'The Puzzle Co' WHERE id = (SELECT manufacturer_id FROM puzzle WHERE id = :id)",
            ['id' => PuzzleFixture::PUZZLE_6000],
        );
        self::assertSame([], $this->search('the summer'));
        self::assertSame([], $this->search('summer puzzle'));
        self::assertSame([], $this->search('of the'));
        self::assertSame([PuzzleFixture::PUZZLE_6000], $this->search('the puzzle co summer 6000'));
    }

    public function testABrandIsFoundHoweverItsNameIsWritten(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $cases = [
            "D'Toys" => ['dtoys 6000', "d'toys 6000", 'd’toys 6000'],
            'D-Toys' => ['dtoys 6000', 'd-toys 6000'],
            'Søstrene Grene' => ['sostrene 6000', 'søstrene grene 6000', 'grene 6000'],
            'Cobble Hill' => ['cobble hill 6000', 'cobblehill 6000', 'hill 6000'],
            'やのまん' => ['やのまん 6000'],
        ];

        foreach ($cases as $brand => $searches) {
            $database->executeStatement(
                'UPDATE manufacturer SET name = :name WHERE id = (SELECT manufacturer_id FROM puzzle WHERE id = :id)',
                ['name' => $brand, 'id' => PuzzleFixture::PUZZLE_6000],
            );

            foreach ($searches as $typed) {
                self::assertSame([PuzzleFixture::PUZZLE_6000], $this->search($typed), "{$typed} for {$brand}");
            }
        }

        // A part inside a word of the brand is no match ("sand" is not in "Bits and Pieces")
        $database->executeStatement(
            "UPDATE manufacturer SET name = 'Bits and Pieces' WHERE id = (SELECT manufacturer_id FROM puzzle WHERE id = :id)",
            ['id' => PuzzleFixture::PUZZLE_6000],
        );
        self::assertSame([], $this->search('sand 6000'));
        self::assertSame([PuzzleFixture::PUZZLE_6000], $this->search('bits and pieces 6000'));
    }

    /**
     * "ravensburger" found the few puzzles named so or with "RAVENSBURGER" in their brand code field, "ravensburger 500"
     * two thousand - a brand typed alone finds its puzzles too, after the names.
     */
    public function testABrandAloneFindsItsPuzzlesAfterTheNames(): void
    {
        $database = self::getContainer()->get(Connection::class);
        self::renamePuzzle(PuzzleFixture::PUZZLE_9000, 'Trefl Museum');                     // Ravensburger, never solved
        self::linkArtists(PuzzleFixture::PUZZLE_4000, [ArtistFixture::ARTIST_MILO]);           // Ravensburger, never solved
        $database->executeStatement("UPDATE artist SET name_key = 'jan trefl' WHERE id = :id", ['id' => ArtistFixture::ARTIST_MILO]);
        // The brand's name as the brand code: no code - by its brand it is one of the others
        self::changePuzzleBrandCode(PuzzleFixture::PUZZLE_6000, 'TREFL');                   // Trefl
        /** @var list<string> $ofTrefl by the most solved, as the site's best match orders equal ranks */
        $ofTrefl = $database->fetchFirstColumn(
            'SELECT p.id FROM puzzle p LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = p.id
             WHERE p.manufacturer_id = :brand AND p.hide_until IS NULL ORDER BY COALESCE(ps.solved_times_count, 0) DESC, p.name, p.id',
            ['brand' => ManufacturerFixture::MANUFACTURER_TREFL],
        );
        self::assertGreaterThan(1, count($ofTrefl));
        self::assertContains(PuzzleFixture::PUZZLE_6000, $ofTrefl);

        $expected = [PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_4000, ...$ofTrefl];

        foreach (['trefl', 'TREFL', ' Tréfl '] as $typed) {
            self::assertSame($expected, $this->search($typed), $typed);
            self::assertSame(count($expected), $this->searchPuzzle->countByUserInput(null, $typed, PiecesRange::any(), null), $typed);
        }

        // Only the whole name - half of it is still a search for a name
        self::assertSame([PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_4000], $this->search('tref'));
        self::assertSame([PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_4000], $this->search('refl'));
    }

    public function testABrandAloneIsFoundHoweverItsNameIsWritten(): void
    {
        $database = self::getContainer()->get(Connection::class);
        self::renamePuzzle(PuzzleFixture::PUZZLE_6000, 'Meadow');
        $cases = [
            // [found by, not found by]
            'Buffalo Games' => [['buffalo', 'buffalogames', 'buffalo games'], ['buffal', 'games', 'game']],
            'Villager Puzzles' => [['villager', 'Villagér'], ['puzzles', 'puzzle']],
            'The Zorbas' => [['zorbas'], ['the', 'zorba']],
            'Cobble Hill' => [['cobblehill', 'cobble-hill', 'cobble hill'], ['cobble', 'hill']],
            "D'Toys" => [['dtoys', 'd’toys', 'd-toys'], ['toys']],
            'Søstrene' => [['sostrene', 'søstrene'], ['sostren']],
            'M.I.C.' => [['mic', 'm.i.c.'], ['mi']],
            'やのまん' => [['やのまん'], ['やのま']],
            // A number is a piece count or a code, two letters no name
            '1000' => [[], ['1000 ', '1,000']],
            'Zq' => [[], ['zq']],
        ];

        foreach ($cases as $brand => [$finds, $findsNot]) {
            $database->executeStatement(
                'UPDATE manufacturer SET name = :name WHERE id = (SELECT manufacturer_id FROM puzzle WHERE id = :id)',
                ['name' => (string) $brand, 'id' => PuzzleFixture::PUZZLE_6000],
            );

            foreach ($finds as $typed) {
                self::assertContains(PuzzleFixture::PUZZLE_6000, $this->search($typed), "{$typed} for {$brand}");
            }

            foreach ($findsNot as $typed) {
                self::assertNotContains(PuzzleFixture::PUZZLE_6000, $this->search($typed), "{$typed} for {$brand}");
            }
        }
    }

    /**
     * "Arrow Puzzles" and "Arrow Games", or an unapproved double of a brand: the one with the most puzzles
     */
    public function testOfTwoBrandsNamedSoTheBiggerOneIsMeant(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE manufacturer SET name = 'Zorbas Games' WHERE id = :id", ['id' => ManufacturerFixture::MANUFACTURER_UNAPPROVED]);
        $database->executeStatement("UPDATE manufacturer SET name = 'Zorbas Puzzles' WHERE id = :id", ['id' => ManufacturerFixture::MANUFACTURER_TREFL]);
        $database->executeStatement('UPDATE puzzle SET manufacturer_id = :brand WHERE id = :id', ['brand' => ManufacturerFixture::MANUFACTURER_UNAPPROVED, 'id' => PuzzleFixture::PUZZLE_9000]);

        $found = $this->search('zorbas');

        self::assertContains(PuzzleFixture::PUZZLE_6000, $found);
        self::assertNotContains(PuzzleFixture::PUZZLE_9000, $found);
    }

    public function testAnArtistMayBeTypedWithThePieceCount(): void
    {
        self::linkArtists(PuzzleFixture::PUZZLE_6000, [ArtistFixture::ARTIST_MILO]);
        self::linkArtists(PuzzleFixture::PUZZLE_9000, [ArtistFixture::ARTIST_MILO]);

        self::assertSame([PuzzleFixture::PUZZLE_6000], $this->search('milo 6000'));
    }

    /**
     * A code gives a secret picture away - also as one word of several (PuzzleTextSearch::codesPublic())
     */
    public function testASecretPuzzleIsNotFoundByACodeAmongTheWords(): void
    {
        self::renamePuzzle(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, 'Summer Time');
        self::changePuzzleBrandCode(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, '37533');
        self::linkArtists(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_MILO]);

        self::assertSame([], $this->search('summer time 37533'));
        self::assertSame([], $this->search('ravensburger 37533'));
        self::assertNotContains(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, $this->search('milo 1000'));
        self::assertSame([PuzzleFixture::PUZZLE_HIDDEN_IMAGE], $this->search('summer time 1000'));
    }

    /**
     * Two puzzles somebody solved, the second solved more often
     *
     * @return array{string, string}
     */
    private function twoSolvedPuzzles(): array
    {
        /** @var list<string> $ids */
        $ids = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT ps.puzzle_id FROM puzzle_statistics ps JOIN puzzle p ON p.id = ps.puzzle_id
             WHERE ps.solved_times_count > 0 AND p.hide_until IS NULL
             ORDER BY ps.solved_times_count DESC, ps.puzzle_id LIMIT 2',
        );
        self::assertCount(2, $ids);

        return [$ids[1], $ids[0]];
    }

    /**
     * @return list<string>
     */
    private function search(string $search, string $sort = 'best-match'): array
    {
        return self::ids($this->searchPuzzle->byUserInput(null, $search, PiecesRange::any(), null, $sort, 0, 100));
    }

    private static function names(string ...$names): PuzzleNames
    {
        return PuzzleNames::fromArray(array_map(static fn (string $name): array => ['name' => $name, 'language' => null], $names));
    }

    /**
     * @param array<PuzzleOverview> $puzzles
     *
     * @return list<string>
     */
    private static function ids(array $puzzles): array
    {
        return array_values(array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $puzzles));
    }
}
