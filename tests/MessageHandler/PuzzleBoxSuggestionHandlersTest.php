<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxAlreadyKnown;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionAlreadyDecided;
use SpeedPuzzling\Web\Message\AnswerPuzzleBoxesSeparate;
use SpeedPuzzling\Web\Message\AnswerPuzzlesAreTheSame;
use SpeedPuzzling\Web\Message\ConfirmPuzzleBoxSuggestion;
use SpeedPuzzling\Web\Message\DetectPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Message\EscalateModerationItem;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Results\PuzzleBoxDetectionSummary;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * One card per box, and what a moderator's answer does (docs/features/multi-box/README.md "Suggestions")
 */
final class PuzzleBoxSuggestionHandlersTest extends KernelTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string D = PuzzleFixture::PUZZLE_500_04;
    private const string E = PuzzleFixture::PUZZLE_500_05;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private GetPuzzleBoxSuggestions $cards;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);
        $this->cards = $container->get(GetPuzzleBoxSuggestions::class);
        $this->database->executeStatement("UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true, ean = NULL, name = 'Puzzle ' || left(id::text, 8) || 'x'");
    }

    public function testWhatSharesAPuzzleIsOneCard(): void
    {
        $first = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B);
        self::assertSame($first, $this->suggest(PlayerFixture::PLAYER_REGULAR, self::B, self::A), 'said twice');
        $second = $this->suggest(PlayerFixture::PLAYER_WITH_FAVORITES, self::C, self::D);
        self::assertNotSame($first, $second);
        self::assertSame(2, $this->cards->countPending());

        // … until somebody says that two of them belong together
        self::assertSame($first, $this->suggest(PlayerFixture::PLAYER_ADMIN, self::B, self::C));

        [$card] = $this->cards->pending();
        self::assertSame(1, $this->cards->countPending());
        self::assertEqualsCanonicalizing([self::A, self::B, self::C, self::D], $card->puzzleIds);
        self::assertSame(['Suggested by 3 players'], $card->reasons());
    }

    public function testTheNightlyJobFindsBoxesOnceAndNeverAsksAgain(): void
    {
        $this->sameCode('4005556174904', self::A, self::B, self::C);
        self::assertSame(0, $this->detect()->groups, 'a shared barcode alone says nothing');

        $this->rename(self::A, 'Happy Days 1 of 4');
        $this->sameCode('4005556174904,4005556174911', self::C);
        $this->sameCode('4005556174911', self::D);
        $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::E);

        self::assertSame(0, $this->detect()->newCards, 'it joins what the player said');
        self::assertSame(0, $this->detect()->newCards);
        [$card] = $this->cards->pending();
        self::assertSame(1, $this->cards->countPending());
        self::assertEqualsCanonicalizing([self::A, self::B, self::C, self::E], $card->puzzleIds);
        self::assertSame(['Suggested by a player', 'The names say there are more in the box'], $card->reasons());

        $this->confirm($card->id, [self::A, self::B, self::C]);
        self::assertSame(0, $this->detect()->newCards);
        self::assertSame(0, $this->cards->countPending());

        // A new puzzle with the barcode is a new question
        $this->sameCode('4005556174904', self::D);
        self::assertSame(1, $this->detect()->newCards);
    }

    public function testPuzzlesLeftOutOfTheBoxAreACardOfTheirOwn(): void
    {
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B, self::C, self::D);
        $this->confirm($card, [self::A, self::B]);

        [$rest] = $this->cards->pending();
        self::assertEqualsCanonicalizing([self::C, self::D], $rest->puzzleIds);
        self::assertSame(PuzzleBoxSuggestionStatus::OneBox, $this->cards->byId($card)?->status);
        self::assertSame(1, $this->database->fetchOne('SELECT count(*) FROM puzzle_box'));

        $this->messageBus->dispatch(new AnswerPuzzleBoxesSeparate($rest->id, PlayerFixture::PLAYER_ADMIN, Uuid::uuid7()));
        self::assertSame(0, $this->cards->countPending());

        try {
            $this->suggest(PlayerFixture::PLAYER_WITH_FAVORITES, self::C, self::D);
            self::fail('Answered already');
        } catch (PuzzleBoxAlreadyKnown $known) {
            self::assertNull($known->boxName);
        }

        $this->expectExceptionObject(new PuzzleBoxAlreadyKnown('Set'));
        $this->suggest(PlayerFixture::PLAYER_WITH_FAVORITES, self::A, self::B);
    }

    public function testAPuzzleJoinsABoxThatExists(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], eans: ['4005556174904']);
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::B, self::C);
        $this->confirm($card, [self::A, self::B, self::C], $boxId);

        self::assertSame(
            ['puzzles' => 3, 'puzzles_count' => 3, 'ean' => '4005556174904'],
            $this->database->fetchAssociative('SELECT count(*) AS puzzles, puzzles_count, ean FROM puzzle_box JOIN puzzle_box_item ON puzzle_box_id = puzzle_box.id GROUP BY puzzle_box.id'),
        );
    }

    public function testTheSamePuzzleTwiceGoesToTheMergeReview(): void
    {
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B, self::C);
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new AnswerPuzzlesAreTheSame($card, PlayerFixture::PLAYER_ADMIN, [self::A, self::B], $mergeRequestId));

        self::assertSame('pending', $this->database->fetchOne('SELECT status FROM puzzle_merge_request WHERE id = :id', ['id' => $mergeRequestId]));
        self::assertTrue($this->cards->byId($card)?->isPending(), 'the third one is still a question');
    }

    public function testACardIsDecidedOnceAndByAnAdminOnceItIsWithTheTeam(): void
    {
        $this->database->executeStatement('UPDATE player SET moderator_since = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B);
        $this->messageBus->dispatch(new EscalateModerationItem(Uuid::uuid7()->toString(), EscalationSubject::PuzzleBox, $card, PlayerFixture::PLAYER_REGULAR, null));

        try {
            $this->confirm($card, [self::A, self::B], moderatorId: PlayerFixture::PLAYER_REGULAR);
            self::fail('Only an admin decides it now');
        } catch (ModerationItemWithTheTeam) {
            self::assertTrue($this->cards->byId($card)?->isPending());
        }

        $this->confirm($card, [self::A, self::B]);
        $this->expectException(PuzzleBoxSuggestionAlreadyDecided::class);
        $this->confirm($card, [self::A, self::B]);
    }

    public function testACardWaitsUnseenWhileAPuzzleIsSecret(): void
    {
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B);
        $this->database->executeStatement('UPDATE puzzle SET approved = false, hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => self::B]);

        self::assertSame(0, $this->cards->countPending());
        self::assertNull($this->cards->byId($card));
    }

    private function suggest(string $playerId, string ...$puzzleIds): string
    {
        $id = $this->messageBus->dispatch(new SuggestPuzzleBox($playerId, array_values($puzzleIds)))->last(HandledStamp::class)?->getResult();
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function confirm(string $suggestionId, array $puzzleIds, null|string $boxId = null, string $moderatorId = PlayerFixture::PLAYER_ADMIN): void
    {
        $this->messageBus->dispatch(new ConfirmPuzzleBoxSuggestion(
            suggestionId: $suggestionId,
            moderatorId: $moderatorId,
            name: 'Set',
            places: array_map(static fn (string $puzzleId): PuzzleBoxPlace => new PuzzleBoxPlace($puzzleId), $puzzleIds),
            puzzlesCount: null,
            newBoxId: Uuid::uuid7(),
            existingBoxId: $boxId,
        ));
    }

    private function detect(): PuzzleBoxDetectionSummary
    {
        $summary = $this->messageBus->dispatch(new DetectPuzzleBoxSuggestions())->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(PuzzleBoxDetectionSummary::class, $summary);

        return $summary;
    }

    private function sameCode(string $ean, string ...$puzzleIds): void
    {
        foreach ($puzzleIds as $puzzleId) {
            $this->database->executeStatement('UPDATE puzzle SET ean = :ean, manufacturer_id = (SELECT manufacturer_id FROM puzzle WHERE id = :a) WHERE id = :id', ['ean' => $ean, 'a' => self::A, 'id' => $puzzleId]);
        }
    }

    private function rename(string $puzzleId, string $name): void
    {
        $this->database->executeStatement('UPDATE puzzle SET name = :name WHERE id = :id', ['name' => $name, 'id' => $puzzleId]);
    }
}
