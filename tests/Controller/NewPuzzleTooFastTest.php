<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A new puzzle is public the moment it is made, so a time nobody can solve is refused before that
 * (docs/features/duplicate-results.md "A refused save leaves no new puzzle behind")
 */
final class NewPuzzleTooFastTest extends WebTestCase
{
    private const string NAME = 'Zq Lighthouse at Noon';
    private const string WHOLE = PuzzleFixture::PUZZLE_9000;
    private const string TOO_FAST = 'there is no way you can solve the puzzle that fast';

    public function testANewPuzzleCanBeCorrectedAfterItsResultWasRefused(): void
    {
        $browser = $this->browser();
        [$ids, $fields] = $this->form($browser);
        $before = $this->counts();

        // 5000 pieces in 41 minutes, 500 were meant
        $refused = $this->send($browser, $ids, ['puzzlePiecesCount' => '5000', 'brand' => 'Zq Brand'] + $fields, withPhoto: true);
        $this->assertRefused($refused);
        self::assertSame($before, $this->counts());
        self::assertSame(0, $this->number("SELECT count(*) FROM manufacturer WHERE name = 'Zq Brand'"));
        self::assertStringNotContainsString('Everybody sees your new puzzle now', $refused->text());

        // What was typed is there, with the photo
        self::assertSame($ids['new_puzzle_id'], $refused->filter('input[name="new_puzzle_id"]')->attr('value'));
        self::assertStringNotContainsString('d-none', (string) $refused->filter('[data-time-form-autocomplete-target="newPuzzle"]')->attr('class'));
        $kept = (string) $refused->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value');
        self::assertNotSame('', $kept);

        $this->send($browser, [...$ids, 'photo_stash' => ['puzzlePhoto' => $kept]], ['brand' => 'Zq Brand'] + $fields);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame(['puzzles' => $before['puzzles'] + 1, 'results' => $before['results'] + 1], array_diff_key($this->counts(), ['feed' => 0]));
        self::assertSame(
            ['id' => $ids['new_puzzle_id'], 'pieces_count' => 500, 'pictured' => true],
            $this->database()->fetchAssociative('SELECT id, pieces_count, image IS NOT NULL AS pictured FROM puzzle WHERE name = :name', ['name' => self::NAME]),
        );
        self::assertSame($ids['new_puzzle_id'], $this->puzzleOf($ids['time_id']));
    }

    /**
     * What only the handler refuses still comes after the puzzle: the same form corrects that one
     */
    public function testARefusalOfTheHandlerStillLeavesOnePuzzle(): void
    {
        $browser = $this->browser();
        [$ids, $fields] = $this->form($browser);

        $refused = $this->send($browser, [...$ids, 'group_players' => ['#player1']], ['puzzlePiecesCount' => '1000'] + $fields, withPhoto: true);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('You cannot create a group with yourself only', $refused->filter('.result-form')->text());
        self::assertSame([1000], $this->piecesOfNew());
        $kept = (string) $refused->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value');

        $this->send($browser, [...$ids, 'photo_stash' => ['puzzlePhoto' => $kept]], $fields);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame([500], $this->piecesOfNew());
        self::assertSame($ids['new_puzzle_id'], $this->puzzleOf($ids['time_id']));
    }

    /**
     * 500 pieces in 4 minutes are 125 a minute
     *
     * @return iterable<string, array{list<string>, string, bool}>
     */
    public static function peopleAndMinutes(): iterable
    {
        yield 'alone' => [[], '4', true];
        yield 'a pair' => [['Zq Alva'], '4', false];
        yield 'a pair, each of them too fast' => [['Zq Alva'], '2', true];
        yield 'a team typed into one box' => [['Zq Alva, Zq Bo'], '2', false];
        yield 'a team, each of them too fast' => [['Zq Alva', 'Zq Bo'], '1', true];
    }

    /**
     * @param list<string> $people
     */
    #[DataProvider('peopleAndMinutes')]
    public function testThePaceIsThatOfEachPerson(array $people, string $minutes, bool $isTooFast): void
    {
        $browser = $this->browser();
        [$ids, $fields] = $this->form($browser);

        $page = $this->send($browser, [...$ids, 'group_players' => $people], ['timeMinutes' => $minutes, 'timeSeconds' => '0'] + $fields, withPhoto: true);

        if ($isTooFast) {
            $this->assertRefused($page);
            self::assertSame([], $this->piecesOfNew());
        } else {
            self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
            self::assertSame([500], $this->piecesOfNew());
        }
    }

    public function testATimeOfAStopwatchIsAskedToo(): void
    {
        $browser = $this->browser();
        $address = '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED;
        [$ids, $fields] = $this->form($browser, $address);

        $this->assertRefused($this->send($browser, $ids, ['puzzlePiecesCount' => '5000'] + $fields, withPhoto: true, address: $address));
        self::assertSame([], $this->piecesOfNew());
        self::assertSame('paused', $this->stopwatchStatus());

        $this->send($browser, $ids, $fields, withPhoto: true, address: $address);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame([500], $this->piecesOfNew());
        self::assertSame('finished', $this->stopwatchStatus());
    }

    public function testASolveWithoutATimeIsNeverAsked(): void
    {
        $browser = $this->browser();
        [$ids, $fields] = $this->form($browser);

        // What Speed puzzling left in the time fields means nothing in Relax
        $this->send($browser, $ids, ['mode' => 'relax', 'puzzlePiecesCount' => '5000'] + $fields, withPhoto: true);
        self::assertResponseRedirects();
        self::assertSame([5000], $this->piecesOfNew());
    }

    public function testOnlyMeCanStillBeChosenAfterTheRefusal(): void
    {
        $browser = $this->browser();
        [$ids, $fields] = $this->form($browser);

        $refused = $this->send($browser, [...$ids, 'puzzle_for' => 'everybody'], ['puzzlePiecesCount' => '5000'] + $fields, withPhoto: true);
        $this->assertRefused($refused);
        $kept = (string) $refused->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value');

        $this->send($browser, [...$ids, 'puzzle_for' => 'me', 'photo_stash' => ['puzzlePhoto' => $kept]], $fields);
        self::assertResponseRedirects('/en/unlisted-puzzles/' . $ids['new_puzzle_id']);
        self::assertSame([], $this->piecesOfNew(), 'nobody else ever saw it');
        self::assertSame(1, $this->number('SELECT count(*) FROM unlisted_puzzle WHERE id = :id AND name = :name', ['id' => $ids['new_puzzle_id'], 'name' => self::NAME]));
    }

    public function testANewBagIsNotMadeForATimeNobodyCanSolve(): void
    {
        $browser = $this->browser();
        $address = '/en/puzzle-add/' . self::WHOLE;
        [$ids, $fields] = $this->form($browser, $address);
        $bag = ['bag_of' => self::WHOLE, 'bag_answer' => 'bag', 'bag' => 'new', 'bag_label' => 'C', 'bag_pieces' => '3000'];
        $fields = ['puzzle' => self::WHOLE, 'puzzlePiecesCount' => ''] + $fields;

        // 3000 pieces in 20 minutes
        $refused = $this->send($browser, [...$ids, ...$bag], ['timeMinutes' => '20'] + $fields, withPhoto: true, photo: 'finishedPuzzlesPhoto', address: $address);
        $this->assertRefused($refused);
        self::assertSame(0, $this->bags());
        self::assertSame('C', $refused->filter('#bag_label')->attr('value'));
        $kept = (string) $refused->filter('input[name="photo_stash[finishedPuzzlesPhoto]"]')->attr('value');
        self::assertNotSame('', $kept);

        $this->send($browser, [...$ids, ...$bag, 'photo_stash' => ['finishedPuzzlesPhoto' => $kept]], ['timeHours' => '4'] + $fields, address: $address);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame(1, $this->bags());
    }

    public function testAnEditedResultMakesNoBagForATimeNobodyCanSolve(): void
    {
        $browser = $this->browser();
        [$ids, $fields] = $this->form($browser);
        $this->send($browser, $ids, ['puzzle' => self::WHOLE, 'puzzlePiecesCount' => '', 'timeHours' => '9'] + $fields);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);

        $page = $browser->request('GET', '/en/edit-time/' . $ids['time_id']);
        $bag = ['bag_of' => self::WHOLE, 'bag_answer' => 'bag', 'bag' => 'new', 'bag_label' => 'C', 'bag_pieces' => '3000', 'bag_puzzle_id' => Uuid::uuid7()->toString()];
        $refused = $this->edit($browser, $page, $ids['time_id'], $bag, hours: '0');
        $this->assertRefused($refused);
        self::assertSame(0, $this->bags());
        self::assertSame(self::WHOLE, $this->puzzleOf($ids['time_id']));

        // The same time of two people is one they can have
        $this->edit($browser, $page, $ids['time_id'], [...$bag, 'group_players' => ['Zq Alva']], hours: '0');
        self::assertResponseRedirects();
        self::assertSame(1, $this->bags());
        self::assertSame($bag['bag_puzzle_id'], $this->puzzleOf($ids['time_id']));
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        // A kept photo lives in the in-memory storage of this kernel
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    /**
     * @return array{array{time_id: string, new_puzzle_id: string}, array<string, string>}
     */
    private function form(KernelBrowser $browser, string $address = '/en/puzzle-add'): array
    {
        $page = $browser->request('GET', $address);
        self::assertResponseIsSuccessful();

        return [
            [
                'time_id' => (string) $page->filter('input[name="time_id"]')->attr('value'),
                'new_puzzle_id' => (string) $page->filter('input[name="new_puzzle_id"]')->attr('value'),
            ],
            [
                '_token' => (string) $page->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => self::NAME,
                'puzzlePiecesCount' => '500',
                'timeHours' => '0',
                'timeMinutes' => '41',
                'timeSeconds' => '13',
                'finishedAt' => '12.07.2026',
                'collection' => '__system_collection__',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $beside
     * @param array<string, string> $fields
     */
    private function send(KernelBrowser $browser, array $beside, array $fields, bool $withPhoto = false, string $photo = 'puzzlePhoto', string $address = '/en/puzzle-add'): Crawler
    {
        return $browser->request('POST', $address, ['puzzle_add_form' => $fields, ...$beside], $withPhoto ? ['puzzle_add_form' => [$photo => self::photo()]] : []);
    }

    /**
     * @param array<string, mixed> $beside
     */
    private function edit(KernelBrowser $browser, Crawler $page, string $timeId, array $beside, string $hours): Crawler
    {
        return $browser->request('POST', '/en/edit-time/' . $timeId, [
            ...$beside,
            'edit_puzzle_solving_time_form' => [
                '_token' => (string) $page->filter('[name="edit_puzzle_solving_time_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => (string) $page->filter('[name="edit_puzzle_solving_time_form[brand]"]')->attr('value'),
                'puzzle' => self::WHOLE,
                'timeHours' => $hours,
                'timeMinutes' => '20',
                'timeSeconds' => '0',
                'finishedAt' => '12.07.2026',
            ],
        ], ['edit_puzzle_solving_time_form' => ['finishedPuzzlesPhoto' => self::photo()]]);
    }

    private function assertRefused(Crawler $page): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, substr_count($page->filter('body')->text(), self::TOO_FAST));
    }

    private static function photo(): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'too-fast-');
        $image = imagecreatetruecolor(60, 40);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'photo.jpg', 'image/jpeg', test: true);
    }

    /**
     * @return array{puzzles: int, results: int, feed: int}
     */
    private function counts(): array
    {
        return [
            'puzzles' => $this->number('SELECT count(*) FROM puzzle'),
            'results' => $this->number('SELECT count(*) FROM puzzle_solving_time'),
            'feed' => $this->number('SELECT count(*) FROM feed_event'),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function piecesOfNew(): array
    {
        return $this->database()->fetchFirstColumn('SELECT pieces_count FROM puzzle WHERE name = :name', ['name' => self::NAME]);
    }

    private function bags(): int
    {
        return $this->number("SELECT count(*) FROM puzzle WHERE name LIKE '%, Bag C'");
    }

    private function puzzleOf(string $timeId): mixed
    {
        return $this->database()->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
    }

    private function stopwatchStatus(): mixed
    {
        return $this->database()->fetchOne('SELECT status FROM stopwatch WHERE id = :id', ['id' => StopwatchFixture::STOPWATCH_PAUSED]);
    }

    /**
     * @param array<string, string> $values
     */
    private function number(string $sql, array $values = []): int
    {
        $count = $this->database()->fetchOne($sql, $values);
        self::assertIsInt($count);

        return $count;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
