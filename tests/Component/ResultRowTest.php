<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * One result in a list (templates/result/_row.html.twig, docs/features/result-row.md): a row of a table with a column for
 * every fact on a computer, the row of the puzzle lists on phones - the date beside the brand, "+2" for the people who do
 * not fit, PPM as the last thing. Both looks are in one markup, so what each shows alone carries its class.
 */
final class ResultRowTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string TIME = PuzzleSolvingTimeFixture::TIME_08;

    public function testTheOwnersRowHasTheMenuThePhotosAndTheDate(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $this->addPhotos();

        $row = $this->rowOf($this->results($browser), self::TIME);

        self::assertContains('result-row-own', explode(' ', (string) $row->attr('class')));
        $button = $row->filter('.ps-actions > button');
        self::assertStringContainsString($row->filter('.ps-puzzle-name')->text(), (string) $button->attr('aria-label'));
        self::assertCount(1, $button->filter('.bi-three-dots'));
        self::assertSame($row->filter('.ps-puzzle-name')->text(), $row->filter('.ps-puzzle-name')->attr('title'), 'A long name is cut on phones, never in its title');

        $camera = $row->filter('.result-row-photos');
        self::assertCount(3, $camera->filter('[data-photo-viewer-target="item"]'));
        self::assertSame('3', $camera->filter('.result-pill [aria-hidden="true"]:not(.bi)')->text());

        self::assertSame($row->filter('.result-row-day.result-row-wide time')->attr('datetime'), $row->filter('.result-row-date.result-row-phone time')->attr('datetime'));
        self::assertMatchesRegularExpression('/^[\d.,]+ PPM$/', $row->filter('.result-row-paced .result-row-pace')->text());
    }

    /**
     * "now" counts up in the page. On phones it has the room of its longest words from the start: "1 second ago" went to the
     * next line, and every row below moved
     */
    public function testAFreshDayOnPhonesHasTheRoomItWillNeed(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        foreach (
            [
            'now' => ['0 seconds', 'en', "59 seconds ago\n59 minutes ago"],
            'in German' => ['0 seconds', 'de', "vor 59 Sekunden\nvor 59 Minuten"],
            'the last minute' => ['59 minutes', 'en', "59 seconds ago\n59 minutes ago"],
            'after an hour' => ['60 minutes', 'en', null],
            ] as $case => [$age, $locale, $room]
        ) {
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET tracked_at = :at WHERE id = :id', ['at' => TestClock::now()->modify('-' . $age)->format('Y-m-d H:i:s'), 'id' => self::TIME]);
            $feed = $this->createLiveComponent('RecentActivity', ['limit' => 20, 'playerId' => PlayerFixture::PLAYER_REGULAR], $browser)->setRouteLocale($locale)->render()->crawler();
            $row = $feed->filter('tr.result-row')->reduce(static fn (Crawler $row): bool => str_ends_with((string) $row->attr('id'), self::TIME));

            self::assertCount(1, $row, $case);
            self::assertSame($room, $row->filter('.result-row-date')->attr('data-longest'), $case);
        }
    }

    public function testEveryCellStandsUnderTheNameOfItsColumn(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $this->addGroupTime(['Grandma']);
        $columns = ['Picture', 'Puzzle', 'Details', 'Applause and comments', 'Place', 'PPM', 'Date', 'Time', 'Actions'];

        // Pairs and teams have no place among everybody
        foreach (['solo' => $columns, 'duo' => array_values(array_diff($columns, ['Place']))] as $category => $expected) {
            $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], $browser);
            $component->setRouteLocale('en');
            $component->call('changeResultsCategory', ['category' => $category]);
            $table = $component->render()->crawler()->filter('table.result-table');

            self::assertSame($expected, $table->filter('thead th[scope="col"]')->each(static fn (Crawler $name): string => $name->text()));
            $rows = $table->filter('tbody tr.result-row');
            self::assertGreaterThan(0, $rows->count());
            self::assertSame([count($expected)], array_values(array_unique($rows->each(static fn (Crawler $row): int => $row->filter('td')->count()))));
        }
    }

    /**
     * The class takes the place of `:has(.ps-tags > *)` in the style: wrong, and applause lies on the day or an empty line stands there
     */
    public function testARowWithoutPillsAndFactsSaysSo(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $component = $this->createLiveComponent('RecentActivity', ['limit' => 100], $browser);
        $component->setRouteLocale('en');
        $seen = [];

        foreach ($component->render()->crawler()->filter('tr.result-row') as $node) {
            $row = new Crawler($node);
            $seen[] = $none = $row->filter('.ps-tags > *')->count() === 0;
            self::assertSame($none, in_array('result-row-no-tags', explode(' ', (string) $row->attr('class')), true), (string) $row->attr('id'));
        }

        self::assertContains(true, $seen);
        self::assertContains(false, $seen);
    }

    public function testAColumnNobodyFillsIsLeftOut(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $columns = static fn (Crawler $results): array => $results->filter('thead th[scope="col"]')->each(static fn (Crawler $name): string => $name->text());
        $cells = static fn (Crawler $results): array => array_values(array_unique($results->filter('tr.result-row')->each(static fn (Crawler $row): int => $row->filter('td')->count())));

        // Somebody else's: nothing for a visitor to change
        $theirs = $this->results($browser);
        self::assertSame(['Picture', 'Puzzle', 'Details', 'Applause and comments', 'Place', 'PPM', 'Date', 'Time'], $columns($theirs));
        self::assertSame([8], $cells($theirs));

        // Only relaxed solves: neither a place nor a pace
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = NULL WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $relaxed = $this->results($browser);
        self::assertSame(['Picture', 'Puzzle', 'Details', 'Applause and comments', 'Date', 'Time'], $columns($relaxed));
        self::assertSame([6], $cells($relaxed));
    }

    public function testAVisitorsRowHasNeitherMenuNorAPhotoNotShownToOthers(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->addPhotos();

        $row = $this->rowOf($this->results($browser), self::TIME);

        self::assertNotContains('result-row-own', explode(' ', (string) $row->attr('class')));
        self::assertCount(0, $row->filter('.ps-actions'));
        self::assertCount(0, $row->filter('[data-photo-viewer-target="item"]'));
    }

    public function testATeamOfFourSaysHowManyMoreThereAre(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $timeId = $this->addGroupTime(['Grandma', 'Grandpa', 'Uncle']);
        $trioId = $this->addGroupTime(['Grandma', 'Grandpa']);

        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], $browser);
        $component->setRouteLocale('en');
        $component->call('changeResultsCategory', ['category' => 'group']);
        $crawler = $component->render()->crawler();

        $people = $this->rowOf($crawler, $timeId)->filter('.ps-members');
        $names = $people->filter('.lb-player')->count();
        self::assertGreaterThanOrEqual(3, $names);
        self::assertSame('+' . ($names - 2), $people->filter('.result-row-more.result-row-phone')->text());
        self::assertStringContainsString('(4×', $this->rowOf($crawler, $timeId)->filter('.result-row-quiet.result-row-phone')->text());

        $trio = $this->rowOf($crawler, $trioId)->filter('.ps-members');
        self::assertCount($trio->filter('.lb-player')->count() > 2 ? 1 : 0, $trio->filter('.result-row-more'), 'Two people fit on one line');
    }

    private function browser(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    private function results(KernelBrowser $browser): Crawler
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], $browser);
        $component->setRouteLocale('en');

        return $component->render()->crawler();
    }

    private function rowOf(Crawler $crawler, string $timeId): Crawler
    {
        $row = $crawler->filter('tr.result-row')->reduce(static fn (Crawler $row): bool => str_ends_with((string) $row->filter('a.ps-time-value')->attr('href'), $timeId));
        self::assertCount(1, $row);

        return $row;
    }

    private function addPhotos(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/owner/cover.jpg' WHERE id = :id", ['id' => self::TIME]);

        foreach ([2, 3] as $position) {
            $connection->executeStatement(
                'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (:photo, :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                ['photo' => Uuid::uuid7()->toString(), 'id' => self::TIME, 'path' => 'players/owner/photo-' . $position . '.jpg', 'position' => $position],
            );
        }
    }

    /**
     * @param list<string> $others
     */
    private function addGroupTime(array $others): string
    {
        $timeId = Uuid::uuid7();
        $userId = self::getContainer()->get(Connection::class)->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($userId);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: PuzzleFixture::PUZZLE_500_04,
            competitionId: null,
            time: new DateTimeImmutable('@' . (1000 + 60 * count($others)))->format('H:i:s'),
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $others,
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));

        return $timeId->toString();
    }
}
