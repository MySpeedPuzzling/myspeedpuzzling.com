<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Services\PuzzleImageNamer;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A puzzle typed as new with "Don't show this result yet" (docs/features/hidden-results.md §18): secret from the insert
 * on - out of search, EAN lookups and its page for everybody but its adder - revealed with its result, hidden again
 * when the release does not show it, and kept secret to its date when the waiting result is deleted. The suite's
 * clock: 2026-10-14 12:00 UTC.
 */
final class HiddenResultNewPuzzleSecretTest extends WebTestCase
{
    private const string ADD = '/en/puzzle-add';
    private const string EAN = '4005556199990';
    private const string SENTINEL = '9999-12-31 00:00:00';

    public function testTheNewPuzzleStaysSecretUntilItsResultIsShown(): void
    {
        [$browser, $ids] = $this->savedHiddenWithANewPuzzle(firstAttempt: false);
        $puzzleId = $ids['new_puzzle_id'];

        // Never "everybody sees it": the words after saving say how long it stays secret
        $browser->followRedirect(); // "My profile" leads on to the profile itself
        $said = $browser->followRedirect()->filter('[data-flash="info"]')->each(static fn (Crawler $message): string => $message->text());
        self::assertCount(1, $said);
        self::assertStringContainsString('Your new puzzle stays secret until your result is shown. A moderator will check it then.', $said[0]);

        $puzzle = $this->puzzleRow($puzzleId);
        self::assertFalse($puzzle['approved']);
        self::assertSame(self::SENTINEL, $puzzle['hide_until']);
        self::assertSame(self::SENTINEL, $puzzle['hide_image_until']);
        self::assertTrue($this->keepsSecret($ids['time_id']));
        // Its picture can not be found by guessing a name from the brand, the name and the id
        self::assertIsString($puzzle['image']);
        self::assertTrue(PuzzleImageNamer::isSecretFilename($puzzle['image']));

        // Nobody else finds it: not by name, not by EAN, not on its page
        self::assertFalse($this->foundInSearch($puzzleId));
        $browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertResponseIsSuccessful(); // its adder sees it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertResponseStatusCodeSame(404);

        // The owner block does not read the row's own secrecy as a competition reveal to wait for
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertStringNotContainsString('until the puzzle is revealed', (string) $browser->getResponse()->getContent());

        // Shown: the puzzle comes out with it
        $this->bus()->dispatch(new ReleaseHiddenResult($ids['time_id'], evenIfNotDue: true));

        self::assertNotFalse($this->database()->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => $ids['time_id']]));
        $puzzle = $this->puzzleRow($puzzleId);
        self::assertNull($puzzle['hide_until']);
        self::assertNull($puzzle['hide_image_until']);
        self::assertTrue($this->foundInSearch($puzzleId));
    }

    public function testARefusedReleaseHidesThePuzzleAgain(): void
    {
        [, $ids] = $this->savedHiddenWithANewPuzzle(firstAttempt: true);

        // A first try saved meanwhile (set up the normal way - the add refuses a secret puzzle, so the hide steps
        // aside for it): the release refuses this one, and the puzzle must not stay public without it
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL WHERE id = :id', ['id' => $ids['new_puzzle_id']]);
        $this->bus()->dispatch(new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: $ids['new_puzzle_id'],
            competitionId: null,
            time: '00:40:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: true,
            unboxed: false,
        ));
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = :s, hide_image_until = :s WHERE id = :id', ['s' => self::SENTINEL, 'id' => $ids['new_puzzle_id']]);

        $this->bus()->dispatch(new ReleaseHiddenResult($ids['time_id'], evenIfNotDue: true));

        self::assertSame('needs_attention', $this->database()->fetchOne('SELECT status FROM hidden_result WHERE id = :id', ['id' => $ids['time_id']]));
        self::assertSame(self::SENTINEL, $this->puzzleRow($ids['new_puzzle_id'])['hide_until']);
        self::assertTrue($this->keepsSecret($ids['time_id']));
        self::assertFalse($this->foundInSearch($ids['new_puzzle_id']));
    }

    public function testDeletingTheWaitingResultKeepsThePuzzleSecretToItsDate(): void
    {
        [, $ids] = $this->savedHiddenWithANewPuzzle(firstAttempt: false);

        $this->bus()->dispatch(new DeleteHiddenResult($ids['time_id'], PlayerFixture::PLAYER_REGULAR));

        // The later of its moment (2026-10-16) and the longest wait it could have had (created + 90 days)
        $puzzle = $this->puzzleRow($ids['new_puzzle_id']);
        self::assertSame('2027-01-12 12:00:00', $puzzle['hide_until']);
        self::assertSame('2027-01-12 12:00:00', $puzzle['hide_image_until']);
        self::assertFalse($this->foundInSearch($ids['new_puzzle_id']));
    }

    /**
     * @return array{KernelBrowser, array{time_id: string, new_puzzle_id: string}}
     */
    private function savedHiddenWithANewPuzzle(bool $firstAttempt): array
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', self::ADD);
        $ids = [
            'time_id' => (string) $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];

        $browser->request('POST', self::ADD, [
            'puzzle_add_form' => [
                '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => 'Spoiler Of The Final',
                'puzzlePiecesCount' => '500',
                'puzzleEans' => [self::EAN],
                'timeHours' => '0',
                'timeMinutes' => '41',
                'timeSeconds' => '13',
                'finishedAt' => '12.10.2026',
                'firstAttempt' => $firstAttempt ? '1' : '',
                'collection' => '__system_collection__',
            ],
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
            ...$ids,
        ], [
            'puzzle_add_form' => ['puzzlePhoto' => new UploadedFile(ExifPhotos::file(ExifPhotos::jpeg(40, 30, null)), 'box.jpg', 'image/jpeg', test: true)],
        ]);

        self::assertResponseRedirects('/en/my-profile#hidden-results');

        return [$browser, $ids];
    }

    private function foundInSearch(string $puzzleId): bool
    {
        $search = self::getContainer()->get(SearchPuzzle::class);

        foreach (
            [
            ...$search->byUserInput(null, 'Spoiler Of The Final', PiecesRange::any(), null),
            ...$search->byUserInput(null, self::EAN, PiecesRange::any(), null),
            ...$search->allByEan(self::EAN),
            ] as $overview
        ) {
            if ($overview->puzzleId === $puzzleId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{approved: bool, hide_until: null|string, hide_image_until: null|string, image: null|string}
     */
    private function puzzleRow(string $puzzleId): array
    {
        /** @var array{approved: bool, hide_until: null|string, hide_image_until: null|string, image: null|string}|false $row */
        $row = $this->database()->fetchAssociative('SELECT approved, hide_until, hide_image_until, image FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertIsArray($row);

        return $row;
    }

    private function keepsSecret(string $hiddenResultId): bool
    {
        return $this->database()->fetchOne('SELECT keeps_puzzle_secret FROM hidden_result WHERE id = :id', ['id' => $hiddenResultId]) === true;
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
