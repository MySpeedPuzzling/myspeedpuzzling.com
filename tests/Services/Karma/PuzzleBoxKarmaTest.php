<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Karma;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerPuzzleBoxesSeparate;
use SpeedPuzzling\Web\Message\ApprovePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\ChangePuzzleBoxPicture;
use SpeedPuzzling\Web\Message\ConfirmPuzzleBoxSuggestion;
use SpeedPuzzling\Web\Message\DeclinePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Message\SplitPuzzleBox;
use SpeedPuzzling\Web\Message\SubmitPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetPlayerKarma;
use SpeedPuzzling\Web\Services\Karma\KarmaRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\KarmaKind;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Karma for boxes with several puzzles (docs/features/karma.md "Boxes"), through the handlers that write what it is
 * derived from. Every check also runs what the handlers queued and expects a full recalculation to find nothing left.
 */
final class PuzzleBoxKarmaTest extends KernelTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string D = PuzzleFixture::PUZZLE_500_04;

    private const string SUGGESTER = PlayerFixture::PLAYER_REGULAR;
    private const string ANOTHER_SUGGESTER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string MODERATOR = PlayerFixture::PLAYER_ADMIN;
    private const string ANOTHER_MODERATOR = PlayerFixture::PLAYER_WITH_STRIPE;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private GetPlayerKarma $getPlayerKarma;
    private KarmaRecalculator $recalculator;
    private InMemoryTransport $asyncTransport;

    /**
     * @var array<string, int>
     */
    private array $before = [];

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);
        $this->getPlayerKarma = $container->get(GetPlayerKarma::class);
        $this->recalculator = $container->get(KarmaRecalculator::class);

        $transport = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $this->asyncTransport = $transport;

        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $this->database->executeStatement('DELETE FROM puzzle_merge_request');
        $this->recalculator->recalculateAll();
        $this->asyncTransport->reset();

        foreach ([self::SUGGESTER, self::ANOTHER_SUGGESTER, self::MODERATOR, self::ANOTHER_MODERATOR] as $playerId) {
            $this->before[$playerId] = $this->storedKarma($playerId);
        }
    }

    public function testAConfirmedBoxCountsForItsFirstSuggesterAndTheModerator(): void
    {
        $card = $this->suggest(self::SUGGESTER, self::A, self::B);
        $this->earlier('puzzle_box_suggestion_voice', 'said_at');
        self::assertSame($card, $this->suggest(self::ANOTHER_SUGGESTER, self::B, self::C));
        $this->assertGained([], 'Nobody confirmed it yet');

        $this->confirm($card, [self::A, self::B, self::C], self::MODERATOR);

        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 1]);
        [$suggested] = $this->getPlayerKarma->items(self::SUGGESTER, 1, 0);
        self::assertSame(KarmaKind::BoxSuggestion, $suggested->kind);
        self::assertSame('Happy Days', $suggested->puzzleName);
        self::assertNull($suggested->puzzleId);
        [$decided] = $this->getPlayerKarma->items(self::MODERATOR, 1, 0);
        self::assertSame(KarmaKind::BoxDecision, $decided->kind);
        self::assertSame(PuzzleModerationAction::BoxConfirmed, $decided->action);
    }

    public function testWhatTheNightlyJobFoundCountsForTheModeratorOnly(): void
    {
        $card = $this->suggest(self::SUGGESTER, self::A, self::B, source: PuzzleBoxSuggestionSource::BoxText);
        $this->confirm($card, [self::A, self::B], self::MODERATOR);

        $this->assertGained([self::MODERATOR => 1]);
    }

    public function testSeparateBoxesCountForTheModeratorOnly(): void
    {
        $card = $this->suggest(self::SUGGESTER, self::A, self::B);
        $this->messageBus->dispatch(new AnswerPuzzleBoxesSeparate($card, self::MODERATOR, Uuid::uuid7(), [self::A, self::B]));

        $this->assertGained([self::MODERATOR => 1]);
        self::assertSame(PuzzleModerationAction::BoxesSeparate, $this->getPlayerKarma->items(self::MODERATOR, 1, 0)[0]->action);
    }

    public function testSuggestingAndDecidingTheSameBoxCountsOnce(): void
    {
        $own = $this->suggest(self::MODERATOR, self::A, self::B);
        $boxId = $this->confirm($own, [self::A, self::B], self::MODERATOR);
        $this->assertGained([self::MODERATOR => 1]);

        // Turned down by themselves: the answer is what counts
        $separate = $this->suggest(self::MODERATOR, self::C, self::D);
        $this->messageBus->dispatch(new AnswerPuzzleBoxesSeparate($separate, self::MODERATOR, Uuid::uuid7(), [self::C, self::D]));
        $this->assertGained([self::MODERATOR => 2]);

        // Somebody else undid the box: the suggestion is gone, the decision was still theirs
        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, self::ANOTHER_MODERATOR));
        $this->assertGained([self::MODERATOR => 2]);
        self::assertSame(0, $this->getPlayerKarma->breakdown(self::MODERATOR)->of(KarmaKind::BoxSuggestion));
    }

    public function testEveryEditCountsLikeADirectEditOfAPuzzle(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->edit($boxId, 'Happy Days 1', self::ANOTHER_MODERATOR);
        $this->edit($boxId, 'Happy Days 2', self::ANOTHER_MODERATOR);
        // Saved without a change: nothing done
        $this->edit($boxId, 'Happy Days 2', self::ANOTHER_MODERATOR);

        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 1, self::ANOTHER_MODERATOR => 2]);
    }

    public function testTheBoxAndItsPictureAreOnePress(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->changePicture($boxId, self::MODERATOR);
        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 1]);

        // Alone it is work of its own: from somebody else, or on another day
        $this->changePicture($boxId, self::ANOTHER_MODERATOR);
        $this->earlier('puzzle_moderation_decision', 'decided_at');
        $this->earlier('puzzle_box_suggestion', 'decided_at');
        $this->changePicture($boxId, self::MODERATOR);
        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 2, self::ANOTHER_MODERATOR => 1]);
    }

    /**
     * The picture's row has the second of the answer: the suggestion belongs to the answer, not to the picture
     */
    public function testOnesOwnSuggestionConfirmedWithAPictureCountsOnce(): void
    {
        $boxId = $this->confirm($this->suggest(self::MODERATOR, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->changePicture($boxId, self::MODERATOR);
        self::assertSame(
            1,
            $this->database->fetchOne("SELECT count(DISTINCT decided_at) FROM (SELECT decided_at FROM puzzle_box_suggestion WHERE status = 'one_box' UNION ALL SELECT decided_at FROM puzzle_moderation_decision WHERE details->>'boxId' = :box) answered", ['box' => $boxId]),
        );

        $this->assertGained([self::MODERATOR => 1]);
        self::assertSame(KarmaKind::BoxSuggestion, $this->getPlayerKarma->items(self::MODERATOR, 1, 0)[0]->kind);
    }

    public function testADuplicateReportClosedByTheAnswerIsTheSamePress(): void
    {
        $card = $this->suggest(self::SUGGESTER, self::A, self::B, source: PuzzleBoxSuggestionSource::DuplicateReport);
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($mergeRequestId, self::A, self::ANOTHER_SUGGESTER, [self::B]));
        $this->confirm($card, [self::A, self::B], self::MODERATOR, $mergeRequestId);

        self::assertSame('rejected', $this->database->fetchOne('SELECT status FROM puzzle_merge_request WHERE id = :id', ['id' => $mergeRequestId]));
        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 1]);
    }

    public function testUndoingABoxTakesTheKarmaOfWhoeverSuggestedIt(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->edit($boxId, 'Happy Days 1', self::ANOTHER_MODERATOR);
        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, self::ANOTHER_MODERATOR));

        // The one who undid it gets nothing for the box, the one who confirmed it keeps theirs
        $this->assertGained([self::MODERATOR => 1]);
    }

    public function testUndoingOnesOwnBoxLeavesNothing(): void
    {
        $boxId = $this->confirm($this->suggest(self::MODERATOR, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->edit($boxId, 'Happy Days 1', self::MODERATOR);
        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, self::MODERATOR));

        $this->assertGained([]);
    }

    public function testASplitCountsUntilTheSamePersonUndoesOneOfTheTwo(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B, self::C, self::D), [self::A, self::B, self::C, self::D], self::MODERATOR);
        $newBoxId = Uuid::uuid7();
        $this->messageBus->dispatch(new SplitPuzzleBox($boxId, $newBoxId, self::ANOTHER_MODERATOR, 'Happy Days 2', [self::C, self::D]));
        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 1, self::ANOTHER_MODERATOR => 1]);

        $this->messageBus->dispatch(new DeletePuzzleBox($newBoxId->toString(), self::ANOTHER_MODERATOR));
        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 1]);
    }

    public function testASuggestedChangeCountsOncePerPersonAndBox(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 1]);

        // Whoever suggested the box has their one already, somebody else gets theirs - once
        $this->approveName($boxId, 'Happy Days 1', self::SUGGESTER);
        $this->assertGained([self::SUGGESTER => 1, self::MODERATOR => 2]);
        $this->approveName($boxId, 'Happy Days 2', self::ANOTHER_SUGGESTER);
        $this->approveName($boxId, 'Happy Days 3', self::ANOTHER_SUGGESTER);
        $this->assertGained([self::SUGGESTER => 1, self::ANOTHER_SUGGESTER => 1, self::MODERATOR => 4]);

        [$suggested] = $this->getPlayerKarma->items(self::ANOTHER_SUGGESTER, 1, 0);
        self::assertSame(KarmaKind::BoxSuggestion, $suggested->kind);
        self::assertSame('Happy Days 2', $suggested->puzzleName);
    }

    /**
     * Two cards of one person that ended in one box counted twice before a change of a box could be suggested, and still do
     */
    public function testConfirmedSuggestionsOfOneBoxAllCountAndTheirSuggestersChangeAddsNothing(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->confirm($this->suggest(self::SUGGESTER, self::B, self::C), [self::A, self::B, self::C], self::MODERATOR, existingBoxId: $boxId);
        $this->assertGained([self::SUGGESTER => 2, self::MODERATOR => 2]);

        $this->approveName($boxId, 'Happy Days 1', self::SUGGESTER, [self::A, self::B, self::C]);
        $this->assertGained([self::SUGGESTER => 2, self::MODERATOR => 3]);
        self::assertSame(2, $this->getPlayerKarma->breakdown(self::SUGGESTER)->of(KarmaKind::BoxSuggestion));
    }

    public function testASuggestionConfirmedAfterAChangeTakesItsPlace(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->approveName($boxId, 'Happy Days 1', self::ANOTHER_SUGGESTER);
        $this->assertGained([self::SUGGESTER => 1, self::ANOTHER_SUGGESTER => 1, self::MODERATOR => 2]);

        $this->confirm($this->suggest(self::ANOTHER_SUGGESTER, self::B, self::C), [self::A, self::B, self::C], self::MODERATOR, existingBoxId: $boxId);
        $this->assertGained([self::SUGGESTER => 1, self::ANOTHER_SUGGESTER => 1, self::MODERATOR => 3]);
    }

    public function testOnesOwnSuggestedChangeCountsOnceAndDecliningIsADecision(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B), [self::A, self::B], self::ANOTHER_MODERATOR);
        $this->approveName($boxId, 'Happy Days 1', self::MODERATOR);
        $this->assertGained([self::SUGGESTER => 1, self::ANOTHER_MODERATOR => 1, self::MODERATOR => 1]);

        $this->messageBus->dispatch(new DeclinePuzzleBoxChangeRequest($this->suggestName($boxId, 'Sad Days', self::ANOTHER_SUGGESTER), self::MODERATOR, 'Not on the box'));
        $this->assertGained([self::SUGGESTER => 1, self::ANOTHER_MODERATOR => 1, self::MODERATOR => 2]);
        self::assertSame(PuzzleModerationAction::BoxChangeDeclined, $this->getPlayerKarma->items(self::MODERATOR, 1, 0)[0]->action);
    }

    public function testUndoingABoxTakesTheKarmaOfWhoeverSuggestedAChange(): void
    {
        $boxId = $this->confirm($this->suggest(self::SUGGESTER, self::A, self::B), [self::A, self::B], self::MODERATOR);
        $this->approveName($boxId, 'Happy Days 1', self::ANOTHER_SUGGESTER);
        $this->assertGained([self::SUGGESTER => 1, self::ANOTHER_SUGGESTER => 1, self::MODERATOR => 2]);

        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, self::ANOTHER_MODERATOR));
        $this->assertGained([self::MODERATOR => 2]);
    }

    /**
     * @param array<string, int> $gained Player id => karma since the start of the test; the others nothing
     */
    private function assertGained(array $gained, string $message = ''): void
    {
        foreach ($this->asyncTransport->getSent() as $envelope) {
            $queued = $envelope->getMessage();

            if ($queued instanceof RecalculateKarma) {
                self::assertNotNull($queued->playerIds);
                $this->recalculator->recalculateFor($queued->playerIds);
            }
        }

        $this->asyncTransport->reset();
        $now = [];

        foreach ($this->before as $playerId => $before) {
            $difference = $this->storedKarma($playerId) - $before;

            if ($difference !== 0) {
                $now[$playerId] = $difference;
            }
        }

        self::assertEquals($gained, $now, $message);
        self::assertSame(0, $this->recalculator->recalculateAll(), 'The handlers recalculated everybody the decision concerns');
    }

    private function storedKarma(string $playerId): int
    {
        $karma = $this->database->fetchOne('SELECT karma FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsInt($karma);

        return $karma;
    }

    private function suggest(string $playerId, string $first, string $second, string $third = '', string $fourth = '', PuzzleBoxSuggestionSource $source = PuzzleBoxSuggestionSource::Player): string
    {
        $puzzleIds = array_values(array_filter([$first, $second, $third, $fourth], static fn (string $id): bool => $id !== ''));
        $id = $this->messageBus->dispatch(new SuggestPuzzleBox($playerId, $puzzleIds, $source))->last(HandledStamp::class)?->getResult();
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function confirm(string $suggestionId, array $puzzleIds, string $moderatorId, null|string $mergeRequestId = null, null|string $existingBoxId = null): string
    {
        $boxId = Uuid::uuid7();
        $this->messageBus->dispatch(new ConfirmPuzzleBoxSuggestion(
            suggestionId: $suggestionId,
            moderatorId: $moderatorId,
            name: 'Happy Days',
            places: self::places($puzzleIds),
            puzzlesCount: null,
            newBoxId: $boxId,
            shownPuzzleIds: $puzzleIds,
            mergeRequestId: $mergeRequestId,
            existingBoxId: $existingBoxId,
        ));

        return $existingBoxId ?? $boxId->toString();
    }

    private function edit(string $boxId, string $name, string $moderatorId): void
    {
        $this->messageBus->dispatch(new EditPuzzleBox(
            boxId: $boxId,
            moderatorId: $moderatorId,
            name: $name,
            places: self::places([self::A, self::B]),
            puzzlesCount: 2,
            eans: [],
        ));
    }

    private function suggestName(string $boxId, string $name, string $playerId): string
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new SubmitPuzzleBoxChangeRequest($id, $boxId, $playerId, new PuzzleBoxNames($name)));

        return $id->toString();
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function approveName(string $boxId, string $name, string $playerId, array $puzzleIds = [self::A, self::B]): void
    {
        $this->messageBus->dispatch(new ApprovePuzzleBoxChangeRequest(
            changeRequestId: $this->suggestName($boxId, $name, $playerId),
            moderatorId: self::MODERATOR,
            name: $name,
            places: self::places($puzzleIds),
            puzzlesCount: count($puzzleIds),
            eans: [],
            shownPuzzleIds: $puzzleIds,
        ));
    }

    private function changePicture(string $boxId, string $moderatorId): void
    {
        $this->database->executeStatement("UPDATE puzzle_box SET image = 'box.jpg' WHERE id = :id", ['id' => $boxId]);
        self::getContainer()->get('doctrine')->getManager()->clear();
        $this->messageBus->dispatch(new ChangePuzzleBoxPicture($boxId, $moderatorId));
    }

    private function earlier(string $table, string $column): void
    {
        $this->database->executeStatement("UPDATE {$table} SET {$column} = {$column} - INTERVAL '1 day'");
        self::getContainer()->get('doctrine')->getManager()->clear();
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<PuzzleBoxPlace>
     */
    private static function places(array $puzzleIds): array
    {
        return array_map(static fn (string $puzzleId): PuzzleBoxPlace => new PuzzleBoxPlace($puzzleId), $puzzleIds);
    }
}
