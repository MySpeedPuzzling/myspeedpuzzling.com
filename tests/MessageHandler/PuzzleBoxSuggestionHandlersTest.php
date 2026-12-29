<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxAlreadyKnown;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionAlreadyDecided;
use SpeedPuzzling\Web\Message\AnswerPuzzleBoxesSeparate;
use SpeedPuzzling\Web\Message\AnswerPuzzlesAreTheSame;
use SpeedPuzzling\Web\Message\ConfirmPuzzleBoxSuggestion;
use SpeedPuzzling\Web\Message\DetectPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\EscalateModerationItem;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Results\PuzzleBoxCard;
use SpeedPuzzling\Web\Results\PuzzleBoxDetectionSummary;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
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
        $this->database->executeStatement('DELETE FROM puzzle_merge_request');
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

    /**
     * "Happy Days No6": no name and no photo says "4 x 500", but each of the four was sold alone too
     */
    public function testPuzzlesThatEachHaveAnotherBarcodeAreAskedAbout(): void
    {
        $this->sameCode('4005556174904', self::A, self::B, self::C);
        $this->database->executeStatement("UPDATE puzzle SET ean = '4005556147366, 4005556174904' WHERE id = :id", ['id' => self::A]);
        $this->database->executeStatement("UPDATE puzzle SET ean = '4005556174904, 4005556148172' WHERE id = :id", ['id' => self::B]);
        $cards = fn (): array => $this->database->fetchFirstColumn("SELECT source FROM puzzle_box_suggestion_voice voice JOIN puzzle_box_suggestion card ON card.id = voice.suggestion_id WHERE card.puzzle_ids @> CAST(:ids AS jsonb)", ['ids' => json_encode([self::A, self::B, self::C], JSON_THROW_ON_ERROR)]);

        $this->detect();
        self::assertSame([], $cards(), 'one has only the shared one');

        $this->database->executeStatement("UPDATE puzzle SET ean = '4005556174904, 4005556147373' WHERE id = :id", ['id' => self::C]);
        $this->detect();
        self::assertSame(['other_barcodes'], $cards());

        // The sentence stands only while it is true: C has now the same two barcodes as B
        $reason = 'Each has a barcode of its own next to the shared one';
        $reasons = fn (): array => $this->cards->pending()[0]->reasons();
        self::assertSame([$reason], $reasons());
        $this->database->executeStatement("UPDATE puzzle SET ean = '4005556174904, 4005556148172' WHERE id = :id", ['id' => self::C]);
        self::assertSame([], $reasons());
    }

    public function testPuzzlesWithTheSameTwoBarcodesHaveNoneOfTheirOwn(): void
    {
        $this->sameCode('4005556174904, 4005556148172', self::A, self::B);

        self::assertSame(0, $this->detect()->newCards);
    }

    public function testWhatTheNamesAndThePhotoSaidIsSaidOnlyWhileTheyStillSayIt(): void
    {
        $this->sameCode('4005556174904', self::A, self::B);
        $this->sameCode('4005556174911', self::C, self::D);
        $this->database->executeStatement("UPDATE puzzle SET name = 'Evening 2 of 4' WHERE id = :id", ['id' => self::A]);
        $this->database->executeStatement("UPDATE puzzle SET image = 'box-front.jpg' WHERE id = :id", ['id' => self::C]);
        $now = TestClock::SQL_NOW;
        $this->database->executeStatement(<<<SQL
INSERT INTO puzzle_image_analysis (id, puzzle_id, analyzer, analyzer_version, image_fingerprint, result, received_at)
VALUES (:id, :puzzle, 'box_text', '1.0.0', :fingerprint, '{"multiPack": {"count": 2, "pieces": 500}}', {$now})
ON CONFLICT (analyzer, puzzle_id) DO UPDATE SET image_fingerprint = EXCLUDED.image_fingerprint, result = EXCLUDED.result
SQL, ['id' => Uuid::uuid7()->toString(), 'puzzle' => self::C, 'fingerprint' => PuzzleImageFingerprint::of('box-front.jpg')]);
        self::assertSame(2, $this->detect()->newCards);
        $reasons = fn (): array => array_merge(...array_map(static fn (PuzzleBoxCard $card): array => $card->reasons(), $this->cards->pending()));
        self::assertEqualsCanonicalizing(['The names say there are more in the box', 'The photo of the box says there are more inside'], $reasons());

        $this->database->executeStatement("UPDATE puzzle SET name = 'Evening' WHERE id = :id", ['id' => self::A]);
        $this->database->executeStatement("UPDATE puzzle SET image = 'another-picture.jpg' WHERE id = :id", ['id' => self::C]);
        self::assertSame([], $reasons());
    }

    public function testPuzzlesLeftOutOfTheBoxAreACardOfTheirOwn(): void
    {
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B, self::C, self::D);
        $this->confirm($card, [self::A, self::B]);

        [$rest] = $this->cards->pending();
        self::assertEqualsCanonicalizing([self::C, self::D], $rest->puzzleIds);
        self::assertSame(PuzzleBoxSuggestionStatus::OneBox, $this->cards->byId($card)?->status);
        self::assertSame(1, $this->database->fetchOne('SELECT count(*) FROM puzzle_box'));

        $this->messageBus->dispatch(new AnswerPuzzleBoxesSeparate($rest->id, PlayerFixture::PLAYER_ADMIN, Uuid::uuid7(), [self::C, self::D]));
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

        // Tapped twice, or reported by a player before: the request that waits is the one to review
        $again = $this->messageBus->dispatch(new AnswerPuzzlesAreTheSame($card, PlayerFixture::PLAYER_ADMIN, [self::B, self::A], Uuid::uuid7()->toString()))->last(HandledStamp::class)?->getResult();
        self::assertSame($mergeRequestId, $again);
    }

    public function testAnAnswerIsOnlyAboutWhatTheModeratorSaw(): void
    {
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B);
        $this->suggest(PlayerFixture::PLAYER_WITH_FAVORITES, self::B, self::C);

        $this->assertChanged(fn () => $this->messageBus->dispatch(new AnswerPuzzleBoxesSeparate($card, PlayerFixture::PLAYER_ADMIN, Uuid::uuid7(), [self::A, self::B])));
        $this->assertChanged(fn () => $this->confirm($card, [self::A, self::B], shown: [self::A, self::B]));
        self::assertTrue($this->cards->byId($card)?->isPending());

        // A box made meanwhile, and a puzzle that came into it meanwhile
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::D]);
        $this->assertChanged(fn () => $this->confirm($card, [self::A, self::B, self::C]));
        $this->assertChanged(fn () => $this->confirm($card, [self::A, self::B, self::C], $boxId, shown: [self::A, self::B, self::C]));
        self::assertSame(2, $this->database->fetchOne('SELECT count(*) FROM puzzle_box_item'));
        $this->confirm($card, [self::A, self::B, self::C, self::D], $boxId);
        self::assertSame(4, $this->database->fetchOne('SELECT count(*) FROM puzzle_box_item'));
    }

    public function testAMergeRequestIsClosedOnlyWhenTheAnswerIsAboutAllOfIt(): void
    {
        $status = fn (string $id): mixed => $this->database->fetchOne('SELECT status FROM puzzle_merge_request WHERE id = :id', ['id' => $id]);
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($mergeRequestId, self::A, PlayerFixture::PLAYER_REGULAR, [self::B, self::C]));
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B, self::C);

        self::assertFalse($this->confirm($card, [self::A, self::D], mergeRequestId: $mergeRequestId));
        self::assertSame('pending', $status($mergeRequestId), 'B and C may be the duplicate');

        [$rest] = $this->cards->pending();
        $other = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($other, self::B, PlayerFixture::PLAYER_REGULAR, [self::C]));
        self::assertTrue($this->confirm($rest->id, [self::B, self::C], mergeRequestId: $other));
        self::assertSame('rejected', $status($other));
    }

    public function testWhatWasAnsweredIsNotAskedAgainExceptByAModerator(): void
    {
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B, self::C);
        $this->confirm($card, [self::A, self::B]);

        try {
            $this->suggest(PlayerFixture::PLAYER_WITH_FAVORITES, self::A, self::B, self::C);
            self::fail('Answered, C was left out');
        } catch (PuzzleBoxAlreadyKnown) {
            self::assertSame(0, $this->cards->countPending());
        }

        $this->messageBus->dispatch(new SuggestPuzzleBox(PlayerFixture::PLAYER_ADMIN, [self::B, self::C], asModerator: true));
        self::assertSame(1, $this->cards->countPending());
    }

    public function testABoxIsNotFilledBehindTheTeamsBack(): void
    {
        $this->database->executeStatement('UPDATE player SET moderator_since = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::D]);
        $card = $this->suggest(PlayerFixture::PLAYER_REGULAR, self::A, self::B);
        $this->messageBus->dispatch(new EscalateModerationItem(Uuid::uuid7()->toString(), EscalationSubject::PuzzleBox, $card, PlayerFixture::PLAYER_REGULAR, null));
        $edit = static fn (string $moderatorId, string ...$puzzleIds): EditPuzzleBox => new EditPuzzleBox($boxId, $moderatorId, 'Box', array_map(static fn (string $id): PuzzleBoxPlace => new PuzzleBoxPlace($id), array_values($puzzleIds)), 4, []);

        $this->messageBus->dispatch($edit(PlayerFixture::PLAYER_REGULAR, self::A, self::D, self::C));

        try {
            $this->messageBus->dispatch($edit(PlayerFixture::PLAYER_REGULAR, self::A, self::D, self::C, self::B));
            self::fail('A and B are with the team');
        } catch (ModerationItemWithTheTeam) {
            self::assertSame(3, $this->database->fetchOne('SELECT count(*) FROM puzzle_box_item'));
        }

        $this->messageBus->dispatch($edit(PlayerFixture::PLAYER_ADMIN, self::A, self::D, self::C, self::B));
        self::assertSame(4, $this->database->fetchOne('SELECT count(*) FROM puzzle_box_item'));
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

    /**
     * @param callable(): mixed $answer
     */
    private function assertChanged(callable $answer): void
    {
        try {
            $answer();
            self::fail('Something the moderator never saw');
        } catch (PuzzleBoxChangedMeanwhile) {
            // Look again
        }
    }

    private function suggest(string $playerId, string ...$puzzleIds): string
    {
        $id = $this->messageBus->dispatch(new SuggestPuzzleBox($playerId, array_values($puzzleIds)))->last(HandledStamp::class)?->getResult();
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param list<string> $puzzleIds
     * @param null|list<string> $shown Null = every puzzle of this test
     */
    private function confirm(string $suggestionId, array $puzzleIds, null|string $boxId = null, string $moderatorId = PlayerFixture::PLAYER_ADMIN, null|array $shown = null, null|string $mergeRequestId = null): bool
    {
        return true === $this->messageBus->dispatch(new ConfirmPuzzleBoxSuggestion(
            suggestionId: $suggestionId,
            moderatorId: $moderatorId,
            name: 'Set',
            places: array_map(static fn (string $puzzleId): PuzzleBoxPlace => new PuzzleBoxPlace($puzzleId), $puzzleIds),
            puzzlesCount: null,
            newBoxId: Uuid::uuid7(),
            shownPuzzleIds: $shown ?? [self::A, self::B, self::C, self::D, self::E],
            existingBoxId: $boxId,
            mergeRequestId: $mergeRequestId,
        ))->last(HandledStamp::class)?->getResult();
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
