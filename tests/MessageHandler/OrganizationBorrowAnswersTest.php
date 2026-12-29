<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerBorrowRequest;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Message\AttachCollectionToOrganization;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Query\GetBorrowRequests;
use SpeedPuzzling\Web\Results\ClubsBorrowAnswer;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\BorrowAnswerOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Who on an organization's team answered a borrow request, and what the asker is told
 * (docs/features/collections/organization-collections.md O14, O25).
 *
 * ORGANIZATION_RIVERBEND: creator PLAYER_WITH_STRIPE, maintainer PLAYER_WITH_FAVORITES.
 */
final class OrganizationBorrowAnswersTest extends KernelTestCase
{
    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string MAINTAINER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string OUTSIDER = PlayerFixture::PLAYER_REGULAR;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus->dispatch(new AttachCollectionToOrganization(self::HOLDER, self::COLLECTION, self::ORGANIZATION));
    }

    /**
     * The organization answered: a block between the asker and the one team member who happened to do it is theirs alone.
     * Only the chat, which would be between the two, stays closed.
     */
    #[DataProvider('provideBlocks')]
    public function testTheAskerIsToldOfTheAnswerWhateverStandsBetweenThemAndWhoeverAnswered(string $blocker, string $blocked): void
    {
        [$requestId, $itemId] = $this->ask();
        $this->messageBus->dispatch(new BlockUser($blocker, $blocked));
        $messagesBefore = $this->database->fetchOne('SELECT COUNT(*) FROM chat_message');

        $this->messageBus->dispatch(new AnswerBorrowRequest(requestId: $requestId, playerId: self::MAINTAINER, answers: [$itemId => 'yes'], openChat: true));

        self::assertSame('yes', $this->item($itemId)['status']);
        self::assertSame(
            [['player_id' => self::OUTSIDER, 'actor_player_id' => null]],
            $this->database->fetchAllAssociative(
                "SELECT player_id, actor_player_id FROM notification WHERE target_borrow_request_id = :id AND type = 'BorrowRequestAnswered'",
                ['id' => $requestId],
            ),
        );
        self::assertNull($this->database->fetchOne('SELECT replied_at FROM borrow_request WHERE id = :id', ['id' => $requestId]));
        self::assertSame($messagesBefore, $this->database->fetchOne('SELECT COUNT(*) FROM chat_message'), 'A chat was opened across a block.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideBlocks(): iterable
    {
        yield 'the asker blocks the team member' => [self::OUTSIDER, self::MAINTAINER];
        yield 'the team member blocks the asker' => [self::MAINTAINER, self::OUTSIDER];
    }

    public function testTheFirstAnswerStaysAndWhoeverComesSecondIsToldSo(): void
    {
        [$requestId, $itemId] = $this->ask();

        $first = $this->answer($requestId, $itemId, self::MAINTAINER, 'yes');
        self::assertSame([1, 0], [$first->saved, $first->tooLate]);
        self::assertSame(['yes', self::MAINTAINER], [$this->item($itemId)['status'], $this->item($itemId)['answered_by_id']]);

        // The same form sent twice is no news; another answer, or somebody else's, comes too late
        $resent = $this->answer($requestId, $itemId, self::MAINTAINER, 'yes');
        self::assertSame([0, 0], [$resent->saved, $resent->tooLate]);
        $second = $this->answer($requestId, $itemId, self::HOLDER, 'declined');
        self::assertSame([0, 1], [$second->saved, $second->tooLate]);
        $agreeing = $this->answer($requestId, $itemId, self::HOLDER, 'yes');
        self::assertSame([0, 1], [$agreeing->saved, $agreeing->tooLate]);

        self::assertSame(['yes', self::MAINTAINER], [$this->item($itemId)['status'], $this->item($itemId)['answered_by_id']]);
        self::assertSame(1, $this->database->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE target_borrow_request_id = :id AND type = 'BorrowRequestAnswered'",
            ['id' => $requestId],
        ));
    }

    public function testALoanRecordedWhileTheAskWaitsIsItsAnswer(): void
    {
        [, $itemId] = $this->ask();

        $this->lendToTheAsker(self::HOLDER);

        self::assertSame(['lent', self::HOLDER], [$this->item($itemId)['status'], $this->item($itemId)['answered_by_id']]);
    }

    public function testALoanAfterAYesKeepsWhoSaidYes(): void
    {
        [$requestId, $itemId] = $this->ask();
        $this->answer($requestId, $itemId, self::MAINTAINER, 'yes');

        $this->lendToTheAsker(self::HOLDER);

        self::assertSame(['lent', self::MAINTAINER], [$this->item($itemId)['status'], $this->item($itemId)['answered_by_id']]);
    }

    public function testTheCollectionIsKeptOnlyWhenTheOrganizationHasThePuzzleInIt(): void
    {
        [, $itemId] = $this->ask(collectionId: self::COLLECTION);
        self::assertSame(self::COLLECTION, $this->item($itemId)['collection_id']);

        // Somebody's own collection in its place: the ask is sent, the collection is not kept
        $this->database->executeStatement('DELETE FROM borrow_request');
        [, $itemId] = $this->ask(collectionId: CollectionFixture::COLLECTION_PUBLIC);
        self::assertNull($this->item($itemId)['collection_id']);
    }

    /**
     * Named for the team, as "Added by" is: nobody who is private to the reader, blocked, or gone
     */
    public function testTheTeamReadsWhoAnsweredAndTheAskerNever(): void
    {
        [$requestId, $itemId] = $this->ask();
        self::assertNull($this->clubsAnswer($requestId, self::HOLDER), 'Nobody has answered yet.');
        $this->answer($requestId, $itemId, self::MAINTAINER, 'yes');

        $own = $this->clubsAnswer($requestId, self::MAINTAINER);
        self::assertTrue($own?->isViewer);
        $named = $this->clubsAnswer($requestId, self::HOLDER);
        self::assertFalse($named?->isViewer);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $named->displayName());
        self::assertNull($this->clubsAnswer($requestId, self::OUTSIDER), 'The asker reads who answered.');

        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::MAINTAINER]);
        self::assertNull($this->clubsAnswer($requestId, self::HOLDER)?->displayName(), 'A private person is named.');
        $this->database->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::MAINTAINER]);

        $this->messageBus->dispatch(new BlockUser(self::MAINTAINER, self::HOLDER));
        $blocked = $this->clubsAnswer($requestId, self::HOLDER);
        self::assertNotNull($blocked, 'That it was answered is no secret.');
        self::assertNull($blocked->displayName(), 'Somebody with a block is named.');

        // An account that is gone, and an answer from before this was kept
        $this->database->executeStatement('UPDATE borrow_request_item SET answered_by_id = NULL WHERE id = :id', ['id' => $itemId]);
        $former = $this->clubsAnswer($requestId, self::HOLDER);
        self::assertNotNull($former);
        self::assertNull($former->displayName());
    }

    private function clubsAnswer(string $requestId, string $viewerId): null|ClubsBorrowAnswer
    {
        $request = self::getContainer()->get(GetBorrowRequests::class)->forViewer($requestId, $viewerId);
        self::assertNotNull($request);

        return $request->items[0]->clubsAnswer;
    }

    private function answer(string $requestId, string $itemId, string $playerId, string $answer): BorrowAnswerOutcome
    {
        $outcome = $this->messageBus
            ->dispatch(new AnswerBorrowRequest(requestId: $requestId, playerId: $playerId, answers: [$itemId => $answer]))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(BorrowAnswerOutcome::class, $outcome);

        return $outcome;
    }

    private function lendToTheAsker(string $actingPlayerId): void
    {
        $this->messageBus->dispatch(new LendOrganizationPuzzles(
            actingPlayerId: $actingPlayerId,
            organizationId: self::ORGANIZATION,
            puzzleIds: [self::PUZZLE],
            borrowerPlayerId: self::OUTSIDER,
        ));
    }

    /**
     * @return array{string, string} the request's id and its item's
     */
    private function ask(null|string $collectionId = null): array
    {
        $this->messageBus->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: self::OUTSIDER,
            puzzlesByOwner: [],
            puzzlesByOrganization: [self::ORGANIZATION => [self::PUZZLE]],
            collections: $collectionId !== null ? [self::PUZZLE => $collectionId] : [],
        ));

        $row = $this->database->fetchAssociative(
            'SELECT request_id, id FROM borrow_request_item WHERE organization_id = :org AND asker_id = :asker',
            ['org' => self::ORGANIZATION, 'asker' => self::OUTSIDER],
        );
        self::assertIsArray($row);
        self::assertIsString($row['request_id']);
        self::assertIsString($row['id']);

        return [$row['request_id'], $row['id']];
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $itemId): array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM borrow_request_item WHERE id = :id', ['id' => $itemId]);
        self::assertIsArray($row);

        return $row;
    }
}
