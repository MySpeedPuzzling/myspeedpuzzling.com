<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Exceptions\BorrowRequestNotFound;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Exceptions\OrganizationNotEmpty;
use SpeedPuzzling\Web\Message\AddPuzzleToSharedCollection;
use SpeedPuzzling\Web\Message\AnswerBorrowRequest;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Message\AttachCollectionToOrganization;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\ChangeDefaultCollection;
use SpeedPuzzling\Web\Message\DeleteCollection;
use SpeedPuzzling\Web\Message\DeleteOrganization;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DetachCollectionFromOrganization;
use SpeedPuzzling\Web\Message\HandOverOrganizationCollection;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Message\PassLentPuzzle;
use SpeedPuzzling\Web\Message\RemoveOrganizationMaintainer;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSharedCollection;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An organization's collection (docs/features/collections/organization-collections.md): attach, the team's work, lending
 * and asking the club, hand-over, detach and what happens when the team changes.
 *
 * ORGANIZATION_RIVERBEND: creator PLAYER_WITH_STRIPE, maintainer PLAYER_WITH_FAVORITES. PLAYER_WITH_STRIPE holds
 * COLLECTION_STRIPE_TREFL (PUZZLE_1000_04 - in no other collection of theirs -, PUZZLE_500_02, PUZZLE_1000_05).
 */
final class OrganizationCollectionHandlersTest extends KernelTestCase
{
    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string MAINTAINER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string OUTSIDER = PlayerFixture::PLAYER_REGULAR;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testAttachedPuzzlesStopBeingTheHoldersOwnAndTheCollectionIsNobodysDefault(): void
    {
        $this->messageBus->dispatch(new ChangeDefaultCollection(self::HOLDER, self::COLLECTION));
        self::assertTrue($this->holderOwns(PuzzleFixture::PUZZLE_1000_04));

        $this->attach();

        self::assertSame(self::ORGANIZATION, $this->database->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
        self::assertNull($this->database->fetchOne('SELECT default_collection_id FROM player WHERE id = :id', ['id' => self::HOLDER]));
        self::assertFalse($this->holderOwns(PuzzleFixture::PUZZLE_1000_04));
        // Also in the holder's own main collection - still theirs
        self::assertTrue($this->holderOwns(PuzzleFixture::PUZZLE_500_02));

        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId(self::HOLDER);
        self::assertNotContains(PuzzleFixture::PUZZLE_1000_04, $statuses->collection);
        self::assertContains(PuzzleFixture::PUZZLE_500_02, $statuses->collection);
    }

    public function testOnlyTheHolderOnTheTeamAttachesACollectionOfOwnPuzzles(): void
    {
        try {
            $this->messageBus->dispatch(new AttachCollectionToOrganization(self::OUTSIDER, CollectionFixture::COLLECTION_FAVORITES, self::ORGANIZATION));
            self::fail('A player outside the team attached a collection.');
        } catch (OrganizationCollectionNotPossible $refused) {
            self::assertSame('not_on_team', $refused->reason);
        }

        try {
            $this->messageBus->dispatch(new AttachCollectionToOrganization(self::MAINTAINER, self::COLLECTION, self::ORGANIZATION));
            self::fail('A team member attached somebody else\'s collection.');
        } catch (CollectionNotFound) {
        }

        self::assertNull($this->database->fetchOne('SELECT organization_id FROM collection WHERE id IN (:a, :b) AND organization_id IS NOT NULL', ['a' => self::COLLECTION, 'b' => CollectionFixture::COLLECTION_FAVORITES]) ?: null);
    }

    public function testTheTeamAddsAndRemovesWithoutAMembershipAndOnlyOthersAreAddedBy(): void
    {
        $this->attach();

        // PLAYER_WITH_FAVORITES has no membership: the team is free (O11)
        $this->messageBus->dispatch(new AddPuzzleToSharedCollection(self::MAINTAINER, self::COLLECTION, PuzzleFixture::PUZZLE_3000));
        $this->messageBus->dispatch(new AddPuzzleToSharedCollection(self::HOLDER, self::COLLECTION, PuzzleFixture::PUZZLE_4000));

        $addedBy = $this->database->fetchAllKeyValue(
            'SELECT puzzle_id, added_by_id FROM collection_item WHERE collection_id = :id AND puzzle_id IN (:a, :b) ORDER BY puzzle_id',
            ['id' => self::COLLECTION, 'a' => PuzzleFixture::PUZZLE_3000, 'b' => PuzzleFixture::PUZZLE_4000],
        );
        self::assertSame([PuzzleFixture::PUZZLE_3000 => self::MAINTAINER, PuzzleFixture::PUZZLE_4000 => null], $addedBy);
        // The holder's item, never the team member's own puzzle
        self::assertSame(self::HOLDER, $this->database->fetchOne('SELECT player_id FROM collection_item WHERE collection_id = :id AND puzzle_id = :p', ['id' => self::COLLECTION, 'p' => PuzzleFixture::PUZZLE_3000]));

        $this->messageBus->dispatch(new RemovePuzzleFromSharedCollection(self::MAINTAINER, self::COLLECTION, PuzzleFixture::PUZZLE_1000_04));
        self::assertFalse($this->inCollection(PuzzleFixture::PUZZLE_1000_04));

        try {
            $this->messageBus->dispatch(new AddPuzzleToSharedCollection(self::OUTSIDER, self::COLLECTION, PuzzleFixture::PUZZLE_3000));
            self::fail('Somebody outside the team added to the club\'s collection.');
        } catch (CollectionNotFound) {
        }
    }

    public function testTheTeamLendsAndAnotherTeamMemberRecordsTheReturn(): void
    {
        $this->attach();

        $this->messageBus->dispatch(new LendOrganizationPuzzles(
            actingPlayerId: self::MAINTAINER,
            organizationId: self::ORGANIZATION,
            puzzleIds: [PuzzleFixture::PUZZLE_1000_04],
            borrowerPlayerId: self::OUTSIDER,
        ));

        $loan = $this->database->fetchAssociative(
            'SELECT id, owner_player_id, organization_id, current_holder_player_id FROM lent_puzzle WHERE organization_id = :org AND puzzle_id = :p',
            ['org' => self::ORGANIZATION, 'p' => PuzzleFixture::PUZZLE_1000_04],
        );
        self::assertIsArray($loan);
        self::assertNull($loan['owner_player_id']);
        self::assertSame(self::OUTSIDER, $loan['current_holder_player_id']);

        // Never in the holder's own "Lent out"
        $holderLoans = $this->database->fetchOne('SELECT COUNT(*) FROM lent_puzzle WHERE owner_player_id = :p AND puzzle_id = :puzzle', ['p' => self::HOLDER, 'puzzle' => PuzzleFixture::PUZZLE_1000_04]);
        self::assertSame(0, $holderLoans);

        // A puzzle that is not on the club's shelf is refused
        try {
            $this->messageBus->dispatch(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_9000], self::OUTSIDER));
            self::fail('A puzzle outside the club\'s collections was lent.');
        } catch (OrganizationCollectionNotPossible $refused) {
            self::assertSame('not_on_shelf', $refused->reason);
        }

        $loanId = $loan['id'];
        self::assertIsString($loanId);
        $this->messageBus->dispatch(new ReturnLentPuzzle($loanId, self::HOLDER));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM lent_puzzle WHERE id = :id', ['id' => $loanId]));
        $transfers = $this->database->fetchAllAssociative(
            'SELECT transfer_type, organization_id FROM lent_puzzle_transfer WHERE puzzle_id = :p AND organization_id = :org ORDER BY transferred_at, transfer_type',
            ['p' => PuzzleFixture::PUZZLE_1000_04, 'org' => self::ORGANIZATION],
        );
        self::assertCount(2, $transfers);
    }

    public function testAttachingMovesTheHoldersLoansOfPuzzlesOnlyInThisCollectionAndDetachingMovesThemBack(): void
    {
        // The holder lent PUZZLE_1000_04 (only in this collection) and PUZZLE_500_02 (also in their main collection)
        $this->lendPersonally(PuzzleFixture::PUZZLE_1000_04);
        $this->lendPersonally(PuzzleFixture::PUZZLE_500_02);

        $this->attach();

        self::assertSame([PuzzleFixture::PUZZLE_1000_04], $this->clubLoanPuzzles());
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM lent_puzzle WHERE owner_player_id = :p AND puzzle_id = :puzzle', ['p' => self::HOLDER, 'puzzle' => PuzzleFixture::PUZZLE_500_02]));

        $this->messageBus->dispatch(new DetachCollectionFromOrganization(self::MAINTAINER, self::COLLECTION));

        self::assertNull($this->database->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
        self::assertSame([], $this->clubLoanPuzzles());
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM lent_puzzle WHERE owner_player_id = :p AND puzzle_id = :puzzle AND organization_id IS NULL', ['p' => self::HOLDER, 'puzzle' => PuzzleFixture::PUZZLE_1000_04]));
        self::assertTrue($this->holderOwns(PuzzleFixture::PUZZLE_1000_04));
    }

    public function testHandingOverMovesTheItemsAndDeletesTheFormerHoldersPrivateDataOnThem(): void
    {
        $this->attach();
        $itemId = $this->database->fetchOne('SELECT id FROM collection_item WHERE collection_id = :id AND puzzle_id = :p', ['id' => self::COLLECTION, 'p' => PuzzleFixture::PUZZLE_1000_04]);
        self::assertIsString($itemId);

        // The holder's private data on the item: an own field value and a photo of their copy
        $this->database->executeStatement('UPDATE collection_item SET custom_values = :values WHERE id = :id', ['values' => '{"shelf": "B2"}', 'id' => $itemId]);
        $this->database->executeStatement(
            'INSERT INTO copy_photo (id, path, thumbnail_path, position, created_at, player_id, collection_item_id) VALUES (:id, :path, :thumb, 0, ' . TestClock::SQL_NOW . ', :player, :item)',
            ['id' => Uuid::uuid7()->toString(), 'path' => 'private/copies/x/a.jpg', 'thumb' => 'private/copies/x/a-thumb.jpg', 'player' => self::HOLDER, 'item' => $itemId],
        );

        $this->messageBus->dispatch(new HandOverOrganizationCollection(self::HOLDER, self::COLLECTION, self::MAINTAINER));

        self::assertSame(self::MAINTAINER, $this->database->fetchOne('SELECT player_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
        // Never reaches the new holder (O16)
        self::assertNull($this->database->fetchOne('SELECT custom_values FROM collection_item WHERE id = :id', ['id' => $itemId]));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE collection_item_id = :id', ['id' => $itemId]));
        self::assertSame(
            [self::MAINTAINER],
            $this->database->fetchFirstColumn('SELECT DISTINCT player_id FROM collection_item WHERE collection_id = :id', ['id' => self::COLLECTION]),
        );
        // The former holder's items become "added by" them for the team
        self::assertSame(self::HOLDER, $this->database->fetchOne('SELECT added_by_id FROM collection_item WHERE id = :id', ['id' => $itemId]));

        // Only to somebody on the team
        try {
            $this->messageBus->dispatch(new HandOverOrganizationCollection(self::MAINTAINER, self::COLLECTION, self::OUTSIDER));
            self::fail('The collection was handed over to somebody outside the team.');
        } catch (OrganizationCollectionNotPossible $refused) {
            self::assertSame('not_on_team', $refused->reason);
        }
    }

    public function testAHolderWhoLeavesTheTeamHandsTheCollectionToTheCreator(): void
    {
        $this->attach();
        $this->messageBus->dispatch(new HandOverOrganizationCollection(self::HOLDER, self::COLLECTION, self::MAINTAINER));

        $this->messageBus->dispatch(new RemoveOrganizationMaintainer(self::ORGANIZATION, self::MAINTAINER));

        self::assertSame(self::HOLDER, $this->database->fetchOne('SELECT player_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
        self::assertSame(self::ORGANIZATION, $this->database->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
    }

    public function testDeletingTheHoldersAccountKeepsTheCollectionWithTheTeam(): void
    {
        $this->attach();
        $items = $this->database->fetchOne('SELECT COUNT(*) FROM collection_item WHERE collection_id = :id', ['id' => self::COLLECTION]);
        self::assertGreaterThan(0, $items);

        $this->messageBus->dispatch(new DeletePlayer(self::HOLDER));

        self::assertSame(self::MAINTAINER, $this->database->fetchOne('SELECT player_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
        self::assertSame($items, $this->database->fetchOne('SELECT COUNT(*) FROM collection_item WHERE collection_id = :id AND player_id = :p', ['id' => self::COLLECTION, 'p' => self::MAINTAINER]));
    }

    public function testDeletingTheAccountOfTheLastOneOnTheTeamDeletesTheCollection(): void
    {
        $this->attach();
        $this->messageBus->dispatch(new RemoveOrganizationMaintainer(self::ORGANIZATION, self::MAINTAINER));

        $this->messageBus->dispatch(new DeletePlayer(self::HOLDER));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
    }

    public function testAnAttachedCollectionIsNotDeletedAndKeepsItsOrganizationFromBeingDeleted(): void
    {
        $this->attach();

        try {
            $this->messageBus->dispatch(new DeleteCollection(self::COLLECTION, self::HOLDER));
            self::fail('An attached collection was deleted.');
        } catch (OrganizationCollectionNotPossible $refused) {
            self::assertSame('still_attached', $refused->reason);
        }

        try {
            $this->messageBus->dispatch(new DeleteOrganization(self::ORGANIZATION));
            self::fail('An organization with a collection was deleted.');
        } catch (OrganizationNotEmpty $notEmpty) {
            self::assertSame(1, $notEmpty->collectionCount);
        }
    }

    public function testAnAskGoesToTheWholeTeamAndAnyTeamMemberAnswersForTheOrganization(): void
    {
        $this->attach();

        $this->messageBus->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: self::OUTSIDER,
            puzzlesByOwner: [],
            puzzlesByOrganization: [self::ORGANIZATION => [PuzzleFixture::PUZZLE_1000_04]],
        ));

        $request = $this->database->fetchAssociative('SELECT id, owner_id FROM borrow_request WHERE organization_id = :org AND asker_id = :asker', ['org' => self::ORGANIZATION, 'asker' => self::OUTSIDER]);
        self::assertIsArray($request);
        self::assertNull($request['owner_id']);

        $told = $this->database->fetchFirstColumn(
            "SELECT player_id FROM notification WHERE target_borrow_request_id = :id AND type = 'BorrowRequested'",
            ['id' => $request['id']],
        );
        self::assertEqualsCanonicalizing([self::HOLDER, self::MAINTAINER], $told);

        $itemId = $this->database->fetchOne('SELECT id FROM borrow_request_item WHERE request_id = :id', ['id' => $request['id']]);
        self::assertIsString($itemId);

        // Asked again: nothing twice
        $this->messageBus->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: self::OUTSIDER,
            puzzlesByOwner: [],
            puzzlesByOrganization: [self::ORGANIZATION => [PuzzleFixture::PUZZLE_1000_04]],
        ));
        self::assertSame(1, $this->database->fetchOne("SELECT COUNT(*) FROM borrow_request_item WHERE asker_id = :asker AND organization_id = :org AND status = 'waiting'", ['asker' => self::OUTSIDER, 'org' => self::ORGANIZATION]));

        // Somebody outside the team can not answer
        $requestId = $request['id'];
        self::assertIsString($requestId);

        try {
            $this->messageBus->dispatch(new AnswerBorrowRequest(requestId: $requestId, playerId: PlayerFixture::PLAYER_ADMIN, answers: [$itemId => 'declined']));
            self::fail('Somebody outside the team answered the organization\'s ask.');
        } catch (BorrowRequestNotFound) {
        }

        $this->messageBus->dispatch(new AnswerBorrowRequest(requestId: $requestId, playerId: self::MAINTAINER, answers: [$itemId => 'yes']));

        self::assertSame('yes', $this->database->fetchOne('SELECT status FROM borrow_request_item WHERE id = :id', ['id' => $itemId]));
        // The asker reads the organization's name: no team member is the actor (O13)
        $answered = $this->database->fetchAssociative(
            "SELECT player_id, actor_player_id FROM notification WHERE target_borrow_request_id = :id AND type = 'BorrowRequestAnswered'",
            ['id' => $request['id']],
        );
        self::assertIsArray($answered);
        self::assertSame(self::OUTSIDER, $answered['player_id']);
        self::assertNull($answered['actor_player_id']);

        // The chat a yes opens is with the team member who answered, and says whose puzzles they are (O14)
        $chat = $this->database->fetchOne(
            'SELECT m.content FROM chat_message m JOIN conversation c ON c.id = m.conversation_id WHERE m.sender_id = :team AND :asker IN (c.initiator_id, c.recipient_id) ORDER BY m.sent_at DESC, m.id DESC LIMIT 1',
            ['team' => self::MAINTAINER, 'asker' => self::OUTSIDER],
        );
        self::assertIsString($chat);
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $chat);
    }

    public function testATeamMemberWithABlockEitherWayIsNotToldOfTheAsk(): void
    {
        $this->attach();
        $this->messageBus->dispatch(new BlockUser(self::MAINTAINER, self::OUTSIDER));

        $this->messageBus->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: self::OUTSIDER,
            puzzlesByOwner: [],
            puzzlesByOrganization: [self::ORGANIZATION => [PuzzleFixture::PUZZLE_1000_04]],
        ));

        $told = $this->database->fetchFirstColumn(
            "SELECT n.player_id FROM notification n JOIN borrow_request br ON br.id = n.target_borrow_request_id WHERE br.organization_id = :org AND n.type = 'BorrowRequested'",
            ['org' => self::ORGANIZATION],
        );
        self::assertSame([self::HOLDER], $told);
    }

    public function testNothingOfTheTeamIsAskedForWhenTheAskerIsOnIt(): void
    {
        $this->attach();

        $this->messageBus->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: self::MAINTAINER,
            puzzlesByOwner: [],
            puzzlesByOrganization: [self::ORGANIZATION => [PuzzleFixture::PUZZLE_1000_04]],
        ));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM borrow_request WHERE organization_id = :org', ['org' => self::ORGANIZATION]));
    }

    /**
     * The holder borrowed a puzzle from the club (O20): once the collection is theirs again they would lend it to themselves
     */
    public function testDetachingEndsTheLoanTheHolderHasThemselves(): void
    {
        $this->attach();
        $this->messageBus->dispatch(new LendOrganizationPuzzles(self::HOLDER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], self::HOLDER));

        $this->messageBus->dispatch(new DetachCollectionFromOrganization(self::MAINTAINER, self::COLLECTION));

        self::assertNull($this->database->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM lent_puzzle WHERE puzzle_id = :puzzle AND (organization_id = :org OR owner_player_id = :holder)', ['puzzle' => PuzzleFixture::PUZZLE_1000_04, 'org' => self::ORGANIZATION, 'holder' => self::HOLDER]));
        self::assertSame(
            ['transfer_type' => 'return', 'from_player_id' => self::HOLDER, 'to_player_id' => null, 'organization_id' => self::ORGANIZATION],
            $this->database->fetchAssociative(
                'SELECT transfer_type, from_player_id, to_player_id, organization_id FROM lent_puzzle_transfer WHERE puzzle_id = :puzzle ORDER BY id DESC LIMIT 1',
                ['puzzle' => PuzzleFixture::PUZZLE_1000_04],
            ),
        );
    }

    /**
     * The loan goes with the collection it was lent from - also of a puzzle another collection has too, or taken off since
     */
    public function testALoanFollowsItsCollection(): void
    {
        $loans = fn (): array => $this->database->fetchAllAssociative('SELECT puzzle_id, organization_id, collection_id, owner_player_id FROM lent_puzzle WHERE puzzle_id IN (:a, :b) AND (organization_id = :org OR owner_player_id = :holder) ORDER BY puzzle_id', ['a' => PuzzleFixture::PUZZLE_1000_04, 'b' => PuzzleFixture::PUZZLE_3000, 'org' => self::ORGANIZATION, 'holder' => self::HOLDER]);
        $other = CollectionFixture::COLLECTION_FAVORITES;
        $this->lendPersonally(PuzzleFixture::PUZZLE_1000_04);
        $this->attach();
        self::assertSame([['puzzle_id' => PuzzleFixture::PUZZLE_1000_04, 'organization_id' => self::ORGANIZATION, 'collection_id' => self::COLLECTION, 'owner_player_id' => null]], $loans());

        $this->database->update('collection', ['organization_id' => self::ORGANIZATION], ['id' => $other]);

        foreach ([self::COLLECTION, $other] as $collectionId) {
            $this->messageBus->dispatch(new AddPuzzleToSharedCollection(self::HOLDER, $collectionId, PuzzleFixture::PUZZLE_3000));
        }

        $this->messageBus->dispatch(new AddPuzzleToSharedCollection(self::HOLDER, $other, PuzzleFixture::PUZZLE_1000_04));
        $this->messageBus->dispatch(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_3000], borrowerName: 'Wanda', collectionId: $other));
        $this->messageBus->dispatch(new RemovePuzzleFromSharedCollection(self::HOLDER, self::COLLECTION, PuzzleFixture::PUZZLE_1000_04));

        $this->messageBus->dispatch(new DetachCollectionFromOrganization(self::MAINTAINER, self::COLLECTION));
        self::assertSame([
            ['puzzle_id' => PuzzleFixture::PUZZLE_1000_04, 'organization_id' => null, 'collection_id' => null, 'owner_player_id' => self::HOLDER],
            ['puzzle_id' => PuzzleFixture::PUZZLE_3000, 'organization_id' => self::ORGANIZATION, 'collection_id' => $other, 'owner_player_id' => null],
        ], $loans());

        // The collection is gone (an account deleted with nobody left on the team): the loan stays the organization's
        $this->database->delete('collection', ['id' => $other]);
        self::assertSame(['puzzle_id' => PuzzleFixture::PUZZLE_3000, 'organization_id' => self::ORGANIZATION, 'collection_id' => null, 'owner_player_id' => null], $loans()[1]);
    }

    public function testNothingIsLentFromACollectionOfAnotherOrganization(): void
    {
        $this->attach();
        $this->expectException(CollectionNotFound::class);
        $this->messageBus->dispatch(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], borrowerName: 'Wanda', collectionId: CollectionFixture::COLLECTION_FAVORITES));
    }

    /**
     * Two people at the shelf at once: whoever waited for the lock reads the loan again, also one this request had loaded.
     * What the other one did is written past the entity manager here, like another request's commit.
     */
    public function testWhoeverWaitedForTheLockReadsTheLoanAgain(): void
    {
        $this->attach();
        $this->messageBus->dispatch(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], self::OUTSIDER));
        $loanId = $this->clubLoanId();
        $transfers = fn (): mixed => $this->database->fetchOne("SELECT string_agg(transfer_type, ',' ORDER BY id) FROM lent_puzzle_transfer WHERE organization_id = :org AND puzzle_id = :puzzle", ['org' => self::ORGANIZATION, 'puzzle' => PuzzleFixture::PUZZLE_1000_04]);

        // Passed on by somebody else meanwhile: it goes on from whoever has it now
        $this->database->executeStatement('UPDATE lent_puzzle SET current_holder_player_id = NULL, current_holder_name = :name WHERE id = :id', ['name' => 'Wanda Withoutaccount', 'id' => $loanId]);
        $this->messageBus->dispatch(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], null, 'Late Lender'));
        self::assertSame('Wanda Withoutaccount', $this->database->fetchOne("SELECT from_player_name FROM lent_puzzle_transfer WHERE organization_id = :org AND transfer_type = 'pass'", ['org' => self::ORGANIZATION]));

        // Returned by somebody else meanwhile: no second return, and nobody passes on what is at home
        $this->database->executeStatement('DELETE FROM lent_puzzle WHERE id = :id', ['id' => $loanId]);
        $before = $transfers();

        try {
            $this->messageBus->dispatch(new ReturnLentPuzzle($loanId, self::HOLDER));
            self::fail('A loan that is over was returned again.');
        } catch (LentPuzzleNotFound) {
        }

        try {
            $this->messageBus->dispatch(new PassLentPuzzle($loanId, self::OUTSIDER, null, 'Late Lender'));
            self::fail('A loan that is over was passed on.');
        } catch (LentPuzzleNotFound) {
        }

        self::assertSame($before, $transfers());

        // Lent again it is a loan of its own
        $this->messageBus->dispatch(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], self::OUTSIDER));
        self::assertNotSame($loanId, $this->clubLoanId());
    }

    /**
     * The collection leaves the organization while somebody lends from it: the handler waits for its lock - always before the
     * loan's - and reads it again, so no loan of the organization is left behind on a collection it does not have.
     */
    public function testNothingIsLentFromACollectionTakenOutAtThisMoment(): void
    {
        $this->attach();
        // Loaded as the organization's, then taken out past the entity manager, like another request's commit
        self::assertNotNull(self::getContainer()->get(CollectionRepository::class)->get(self::COLLECTION)->organization);
        $this->database->update('collection', ['organization_id' => null], ['id' => self::COLLECTION]);

        try {
            $this->messageBus->dispatch(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], borrowerName: 'Wanda', collectionId: self::COLLECTION));
            self::fail('Lent from a collection the organization does not have any more.');
        } catch (CollectionNotFound) {
        }

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM lent_puzzle WHERE organization_id = :org', ['org' => self::ORGANIZATION]));

        $this->database->update('collection', ['organization_id' => self::ORGANIZATION], ['id' => self::COLLECTION]);
        /** @var DebugDataHolder $debugDataHolder */
        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        $debugDataHolder->reset();
        $this->messageBus->dispatch(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], borrowerName: 'Wanda', collectionId: self::COLLECTION));
        /** @var list<array{sql: string, params: array<mixed>}> $executed */
        $executed = $debugDataHolder->getData()['default'] ?? [];
        $locks = array_values(array_filter($executed, static fn (array $query): bool => str_contains($query['sql'], 'pg_advisory_xact_lock')));
        self::assertSame(
            [self::COLLECTION, Uuid::uuid5(self::ORGANIZATION, PuzzleFixture::PUZZLE_1000_04)->toString()],
            array_map(static fn (array $query): mixed => array_values($query['params'])[0], $locks),
        );
    }

    /**
     * The lock itself: taken before the loan is read, by everybody the same one.
     */
    public function testLendingAndReturningTakeTheSameLockBeforeTheyReadTheLoan(): void
    {
        $this->attach();
        /** @var DebugDataHolder $debugDataHolder */
        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        $lock = Uuid::uuid5(self::ORGANIZATION, PuzzleFixture::PUZZLE_1000_04)->toString();
        $afterTheLock = function (object $message) use ($debugDataHolder, $lock): string {
            $debugDataHolder->reset();
            $this->messageBus->dispatch($message);
            /** @var list<array{sql: string, params: array<mixed>}> $executed */
            $executed = $debugDataHolder->getData()['default'] ?? [];
            $at = array_find_key($executed, static fn (array $query): bool => str_contains($query['sql'], 'pg_advisory_xact_lock') && in_array($lock, $query['params'], true));
            self::assertNotNull($at, $message::class);

            return implode("\n", array_column(array_slice($executed, $at + 1), 'sql'));
        };

        self::assertMatchesRegularExpression('/SELECT .* FROM lent_puzzle /s', $afterTheLock(new LendOrganizationPuzzles(self::MAINTAINER, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], self::OUTSIDER)));
        self::assertMatchesRegularExpression('/SELECT .* FROM lent_puzzle /s', $afterTheLock(new ReturnLentPuzzle($this->clubLoanId(), self::HOLDER)));
    }

    private function clubLoanId(): string
    {
        $id = $this->database->fetchOne('SELECT id FROM lent_puzzle WHERE organization_id = :org AND puzzle_id = :puzzle', ['org' => self::ORGANIZATION, 'puzzle' => PuzzleFixture::PUZZLE_1000_04]);
        self::assertIsString($id);

        return $id;
    }

    private function attach(): void
    {
        $this->messageBus->dispatch(new AttachCollectionToOrganization(self::HOLDER, self::COLLECTION, self::ORGANIZATION));
    }

    private function lendPersonally(string $puzzleId): void
    {
        $this->database->executeStatement(
            'INSERT INTO lent_puzzle (id, puzzle_id, owner_player_id, current_holder_player_id, lent_at) VALUES (:id, :puzzle, :owner, :holder, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'puzzle' => $puzzleId, 'owner' => self::HOLDER, 'holder' => self::OUTSIDER],
        );
    }

    /**
     * @return list<string>
     */
    private function clubLoanPuzzles(): array
    {
        /** @var list<string> */
        return $this->database->fetchFirstColumn('SELECT puzzle_id FROM lent_puzzle WHERE organization_id = :org ORDER BY puzzle_id', ['org' => self::ORGANIZATION]);
    }

    private function holderOwns(string $puzzleId): bool
    {
        $condition = OwnedCollectionItem::condition('ci');

        return (bool) $this->database->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM collection_item ci WHERE ci.player_id = :player AND ci.puzzle_id = :puzzle AND {$condition})",
            ['player' => self::HOLDER, 'puzzle' => $puzzleId],
        );
    }

    private function inCollection(string $puzzleId): bool
    {
        return (bool) $this->database->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM collection_item WHERE collection_id = :id AND puzzle_id = :puzzle)',
            ['id' => self::COLLECTION, 'puzzle' => $puzzleId],
        );
    }
}
