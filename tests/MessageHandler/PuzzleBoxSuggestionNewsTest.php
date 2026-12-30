<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerPuzzleBoxesSeparate;
use SpeedPuzzling\Web\Message\AnswerPuzzlesAreTheSame;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\ConfirmPuzzleBoxSuggestion;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\DetectPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What whoever said "Same box" hears once it is answered (docs/features/multi-box/README.md)
 */
final class PuzzleBoxSuggestionNewsTest extends WebTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string D = PuzzleFixture::PUZZLE_500_04;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string OTHER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string MODERATOR = PlayerFixture::PLAYER_ADMIN;

    private KernelBrowser $browser;
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true, ean = NULL');
        $this->database->executeStatement('DELETE FROM puzzle_merge_request');
        $this->database->executeStatement('DELETE FROM notification');

        foreach (['Alpha' => self::A, 'Bravo' => self::B, 'Charlie' => self::C, 'Delta' => self::D] as $name => $id) {
            $this->database->executeStatement('UPDATE puzzle SET name = :name WHERE id = :id', ['name' => $name, 'id' => $id]);
        }
    }

    public function testEverybodyWhoSaidItHearsOfTheBoxOnce(): void
    {
        $card = $this->suggest(self::PLAYER, self::A, self::B);
        $this->suggest(self::PLAYER, self::A, self::B, source: PuzzleBoxSuggestionSource::DuplicateReport);
        $this->suggest(self::OTHER, self::A, self::B);
        $this->suggest(self::MODERATOR, self::A, self::B);
        self::assertSame(4, $this->database->fetchOne('SELECT count(*) FROM puzzle_box_suggestion_voice WHERE suggestion_id = :id', ['id' => $card]));

        $boxId = $this->confirm($card, self::A, self::B);

        self::assertSame([self::PLAYER => ['PuzzleBoxSuggestionConfirmed'], self::OTHER => ['PuzzleBoxSuggestionConfirmed']], $this->told());
        $row = $this->row();
        self::assertSame('Your “Same box” suggestion was approved Evening set', $this->sentence($row));
        self::assertSame('/en/box/' . $boxId, $row->filter('.ntf-about a')->attr('href'));
        self::assertSame(['Your “Same box” suggestion was approved - Evening set', '/en/box/' . $boxId], $this->push());

        // Undone since: no page to open, so one of the puzzles leads on
        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, self::MODERATOR));
        self::assertSame('Your “Same box” suggestion was approved Alpha and 1 more', $this->sentence($this->row()));
    }

    public function testAPuzzleLeftOutIsNotCalledIn(): void
    {
        $card = $this->suggest(self::PLAYER, self::A, self::B, self::C, self::D);
        $this->confirm($card, self::A, self::B);

        self::assertSame(
            'Your “Same box” suggestion was approved with changes Evening set Some of the puzzles come in this box, not all of them.',
            $this->sentence($this->row()),
        );
        self::assertSame('Your “Same box” suggestion was approved with changes - Evening set', $this->pushed());

        // The rest is a card of its own, and the moderator who left it out suggested nothing
        $this->separate($this->pendingCard(), self::OTHER);
        self::assertSame([self::PLAYER => ['PuzzleBoxSuggestionConfirmed']], $this->told());
    }

    public function testSeparateBoxesAreAThankYouAndAMergedPuzzleIsWhatItIsNow(): void
    {
        $this->separate($this->suggest(self::PLAYER, self::A, self::B));

        self::assertSame([self::PLAYER => ['PuzzleBoxSuggestionSeparate']], $this->told());
        $row = $this->row();
        self::assertSame('Thank you for your “Same box” suggestion! We checked it: these puzzles come in separate boxes Alpha and 1 more', $this->sentence($row));
        self::assertStringEndsWith('/' . self::A, (string) $row->filter('.ntf-about a')->attr('href'));
        self::assertCount(0, $row->filter('.ntf-icon-bad'));
        self::assertStringContainsString('separate boxes - Alpha and 1 more', $this->pushed());

        $this->merge(self::A, into: self::C);
        self::assertStringEndsWith('/' . self::C, (string) $this->row()->filter('.ntf-about a')->attr('href'));
    }

    public function testWhatIsSecretWhenTheLineIsReadHasNoName(): void
    {
        $this->confirm($this->suggest(self::PLAYER, self::A, self::B), self::A, self::B);
        $hide = fn (string $column, string $id): int|string => $this->database->executeStatement("UPDATE puzzle SET {$column} = " . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => $id]);

        // Its picture alone: the page of the box shows nothing now, and its name could tell what is in it
        $hide('hide_image_until', self::A);
        $row = $this->row();
        self::assertSame('Your “Same box” suggestion was approved Bravo and 1 more', $this->sentence($row));
        self::assertStringEndsWith('/' . self::B, (string) $row->filter('.ntf-about a')->attr('href'));
        self::assertStringNotContainsString('Evening set', $this->pushed());

        $hide('hide_until', self::B);
        $row = $this->row();
        self::assertSame('Your “Same box” suggestion was approved', $this->sentence($row));
        self::assertCount(0, $row->filter('.ntf-about'));
        self::assertSame(['Your “Same box” suggestion was approved', '/en/notifications'], $this->push());
    }

    public function testTheSamePuzzleTwice(): void
    {
        // More puzzles on the card: it is not answered yet
        $card = $this->suggest(self::PLAYER, self::A, self::B, self::C);
        $this->messageBus->dispatch(new AnswerPuzzlesAreTheSame($card, self::MODERATOR, [self::A, self::B], Uuid::uuid7()->toString()));
        self::assertSame([], $this->told());

        // Whoever reported the duplicate as well hears of the merge instead
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(Uuid::uuid7()->toString(), self::C, self::OTHER, [self::A, self::B]));
        $this->suggest(self::OTHER, self::A, self::B, self::C);
        $this->messageBus->dispatch(new AnswerPuzzlesAreTheSame($card, self::MODERATOR, [self::A, self::B, self::C], Uuid::uuid7()->toString()));

        self::assertSame([self::PLAYER => ['PuzzleBoxSuggestionSamePuzzle']], $this->told());
        self::assertStringContainsString('it looks like the same puzzle, listed more than once Alpha and 2 more', $this->sentence($this->row()));
    }

    public function testAReportOfADuplicateClosedByTheSameTapIsOneAnswer(): void
    {
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($mergeRequestId, self::A, self::PLAYER, [self::B]));
        $card = $this->suggest(self::PLAYER, self::A, self::B);
        $this->suggest(self::OTHER, self::A, self::B);
        $this->separate($card, mergeRequestId: $mergeRequestId);

        self::assertSame([self::PLAYER => ['PuzzleMergeRequestRejected'], self::OTHER => ['PuzzleBoxSuggestionSeparate']], $this->told());
    }

    public function testACardThatClosesByItself(): void
    {
        // Two cards become one: nothing is answered
        $this->suggest(self::PLAYER, self::A, self::B);
        $this->suggest(self::PLAYER, self::C, self::D);
        $this->suggest(self::OTHER, self::B, self::C);
        self::assertSame([], $this->told());

        // The box was made another way
        PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C, self::D]);
        $this->messageBus->dispatch(new DetectPuzzleBoxSuggestions());
        $this->messageBus->dispatch(new DetectPuzzleBoxSuggestions());
        self::assertSame([self::PLAYER => ['PuzzleBoxSuggestionConfirmed'], self::OTHER => ['PuzzleBoxSuggestionConfirmed']], $this->told());
        self::assertSame('Your “Same box” suggestion was approved Happy Days', $this->sentence($this->row()));
    }

    public function testACardWithOnePuzzleLeftIsAQuietLine(): void
    {
        $this->suggest(self::PLAYER, self::A, self::B);
        $this->merge(self::A, into: self::B);
        $this->messageBus->dispatch(new DetectPuzzleBoxSuggestions());

        self::assertSame(['PuzzleBoxSuggestionClosed'], $this->told()[self::PLAYER]);
        self::assertStringContainsString('there are no longer two puzzles to put in one box. Thank you! ', $this->sentence($this->row()));
        self::assertNull($this->push());
    }

    private function suggest(string $playerId, string $first, string $second, string $third = '', string $fourth = '', PuzzleBoxSuggestionSource $source = PuzzleBoxSuggestionSource::Player): string
    {
        $puzzleIds = array_values(array_filter([$first, $second, $third, $fourth]));
        $id = $this->messageBus->dispatch(new SuggestPuzzleBox($playerId, $puzzleIds, $source))->last(HandledStamp::class)?->getResult();
        self::assertIsString($id);

        return $id;
    }

    private function confirm(string $suggestionId, string ...$puzzleIds): string
    {
        $boxId = Uuid::uuid7();
        $this->messageBus->dispatch(new ConfirmPuzzleBoxSuggestion(
            suggestionId: $suggestionId,
            moderatorId: self::MODERATOR,
            name: 'Evening set',
            places: array_map(static fn (string $puzzleId): PuzzleBoxPlace => new PuzzleBoxPlace($puzzleId), array_values($puzzleIds)),
            puzzlesCount: null,
            newBoxId: $boxId,
            shownPuzzleIds: [self::A, self::B, self::C, self::D],
            existingBoxId: null,
            mergeRequestId: null,
        ));

        return $boxId->toString();
    }

    private function separate(string $suggestionId, string $moderatorId = self::MODERATOR, null|string $mergeRequestId = null): void
    {
        $this->database->executeStatement('UPDATE player SET moderator_since = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $moderatorId]);
        $this->messageBus->dispatch(new AnswerPuzzleBoxesSeparate($suggestionId, $moderatorId, Uuid::uuid7(), [self::A, self::B, self::C, self::D], $mergeRequestId));
    }

    private function merge(string $puzzleId, string $into): void
    {
        // Offers and chats about them are another story
        $this->database->executeStatement('UPDATE conversation SET sell_swap_list_item_id = NULL');
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($mergeRequestId, $into, self::MODERATOR, [$puzzleId]));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: self::MODERATOR,
            survivorPuzzleId: $into,
            mergedName: 'Merged',
            mergedEans: EanList::fromInputs([]),
            mergedBrandCodes: BrandCodeList::fromInputs([]),
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));
        self::assertFalse($this->database->fetchOne('SELECT 1 FROM puzzle WHERE id = :id', ['id' => $puzzleId]));
    }

    private function pendingCard(): string
    {
        $id = $this->database->fetchOne("SELECT id FROM puzzle_box_suggestion WHERE status = 'pending'");
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return array<string, list<string>> Player => what rang
     */
    private function told(): array
    {
        /** @var list<array{player_id: string, type: string}> $rows */
        $rows = $this->database->fetchAllAssociative('SELECT player_id, type FROM notification ORDER BY player_id, id');
        $told = [];

        foreach ($rows as $row) {
            $told[$row['player_id']][] = $row['type'];
        }

        return $told;
    }

    private function row(): Crawler
    {
        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $rows = $this->browser->request('GET', '/en/notifications-dropdown', server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown'])->filter('.ntf-row');
        self::assertCount(1, $rows);

        return $rows;
    }

    private function sentence(Crawler $row): string
    {
        return preg_replace('/^New: /', '', $row->filter('.ntf-text')->text()) ?? '';
    }

    private function pushed(): string
    {
        return $this->push()[0] ?? '';
    }

    /**
     * @return null|array{string, string} The words and the page it opens
     */
    private function push(): null|array
    {
        $notification = self::getContainer()->get(GetNotifications::class)->forPlayer(self::PLAYER, 10)[0];
        self::assertInstanceOf(NotificationType::class, $notification->notificationType);
        $push = self::getContainer()->get(PushComposer::class)->forNotification($notification, Uuid::uuid7()->toString(), 'en');

        return $push === null ? null : [$push->body, (string) preg_replace('/\?.*$/', '', $push->path)];
    }
}
