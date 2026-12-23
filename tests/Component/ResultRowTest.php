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
 * One result in a list (templates/result/_row.html.twig, docs/features/result-row.md): what the row's phone look adds to
 * the table's row - the date beside the brand, the camera with the number of photos, "+2" for the people who do not fit,
 * PPM as the last thing. Both looks are in one markup, so what each shows alone carries its class.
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

        // The same photos behind the small cover (table) and behind the camera (phones)
        $camera = $row->filter('.result-row-photos.result-row-phone');
        self::assertCount(3, $camera->filter('[data-photo-viewer-target="item"]'));
        self::assertSame('3', $camera->filter('.result-pill [aria-hidden="true"]:not(.bi)')->text());
        self::assertSame(
            $row->filter('.ps-photo [data-photo-viewer-target="item"]')->each(static fn (Crawler $item): string => (string) $item->attr('href')),
            $camera->filter('[data-photo-viewer-target="item"]')->each(static fn (Crawler $item): string => (string) $item->attr('href')),
        );

        self::assertSame($row->filter('time.ps-date.result-row-wide')->attr('datetime'), $row->filter('.result-row-date.result-row-phone time')->attr('datetime'));
        self::assertMatchesRegularExpression('/^[\d.,]+ PPM$/', $row->filter('.result-row-spare.result-row-phone')->text());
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
        self::assertStringContainsString('(4×', $this->rowOf($crawler, $timeId)->filter('.result-row-spare')->text());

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
