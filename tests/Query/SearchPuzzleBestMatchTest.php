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
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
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
        foreach (['', 'a', 'puzzle', 'ná', '1', '％', '4005556', '99999', '魔法', 'xyzqw'] as $search) {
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
