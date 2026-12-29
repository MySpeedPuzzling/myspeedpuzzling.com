<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\FormData\PuzzleRecordFormData;
use SpeedPuzzling\Web\Message\ApprovePuzzleChangeRequest;
use SpeedPuzzling\Web\Message\DeleteArtist;
use SpeedPuzzling\Web\Message\EditPuzzle;
use SpeedPuzzling\Web\Message\MergeArtists;
use SpeedPuzzling\Web\Message\RejectPuzzleChangeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\PuzzleChangeRequestOutcome;
use SpeedPuzzling\Web\Results\PuzzleChangeRequestOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\ProposedChangeResult;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;
use SpeedPuzzling\Web\Value\PuzzleReportOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Artists in "Suggest a change" (docs/features/artists/README.md "Suggest a change"): proposed like any other field,
 * locked while pending, a new name stays a name until a moderator approves it - the approval creates the artist, a
 * rejection leaves nothing behind - and artist merges / deletions never break a pending proposal.
 */
final class ArtistProposalsTest extends KernelTestCase
{
    // Ravensburger, 9000 pieces, approved, no artists, no pending proposal
    private const string PUZZLE = PuzzleFixture::PUZZLE_9000;
    // Clara Brushwood + Milo Inkwell
    private const string PUZZLE_WITH_ARTISTS = PuzzleFixture::PUZZLE_4000;
    private const string NEW_NAME = 'Hana Vodovková';

    private MessageBusInterface $messageBus;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAnExistingArtistIsProposedByIdAndLocksTheField(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistFixture::ARTIST_CLARA]);

        $changeRequest = $this->changeRequest($changeRequestId);
        self::assertSame([['id' => ArtistFixture::ARTIST_CLARA, 'name' => ArtistFixture::ARTIST_CLARA_NAME]], $changeRequest->proposedArtists);
        self::assertSame([], $changeRequest->originalArtists);
        self::assertSame([PuzzleProposalField::Artists], $changeRequest->proposedChanges()->changedFields());
        self::assertFalse($changeRequest->nothingLeftToApply());

        $locks = self::getContainer()->get(GetPendingPuzzleProposals::class)->locks(self::PUZZLE);
        self::assertTrue($locks->isLocked(PuzzleProposalField::Artists));
        self::assertSame(ArtistFixture::ARTIST_CLARA_NAME, $locks->waitingFor(PuzzleProposalField::Artists)?->proposedValue);
        self::assertFalse($locks->isLocked(PuzzleProposalField::Ean));

        $pending = self::getContainer()->get(GetPendingPuzzleProposals::class)->forPuzzle(self::PUZZLE, null);
        self::assertCount(1, $pending);
        self::assertSame('Artists', $pending[0]->summary);

        // Not on the puzzle until approved
        self::assertSame([], $this->puzzle(self::PUZZLE)->artistIds());
    }

    public function testANewNameStaysANameUntilApproved(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistChoices::NEW_PREFIX . self::NEW_NAME, ArtistFixture::ARTIST_MILO]);

        self::assertSame(
            [['id' => null, 'name' => self::NEW_NAME], ['id' => ArtistFixture::ARTIST_MILO, 'name' => ArtistFixture::ARTIST_MILO_NAME]],
            $this->changeRequest($changeRequestId)->proposedArtists,
        );
        self::assertNull($this->artistNamed(self::NEW_NAME), 'no artist before the approval');
    }

    public function testATypedNameOfAnExistingArtistIsThatArtist(): void
    {
        // Typed in another case, without the accent - the folded name is Clara's
        $changeRequestId = $this->propose(self::PUZZLE, ['clara brushwood']);

        self::assertSame(
            [['id' => ArtistFixture::ARTIST_CLARA, 'name' => ArtistFixture::ARTIST_CLARA_NAME]],
            $this->changeRequest($changeRequestId)->proposedArtists,
        );
    }

    public function testTheArtistsThePuzzleHasAlreadyAreNoProposal(): void
    {
        // The same two, one of them typed by name
        $changeRequestId = $this->propose(self::PUZZLE_WITH_ARTISTS, [ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO_NAME], name: 'Renamed puzzle');

        $changeRequest = $this->changeRequest($changeRequestId);
        self::assertNull($changeRequest->proposedArtists);
        self::assertSame(
            [['id' => ArtistFixture::ARTIST_CLARA, 'name' => ArtistFixture::ARTIST_CLARA_NAME], ['id' => ArtistFixture::ARTIST_MILO, 'name' => ArtistFixture::ARTIST_MILO_NAME]],
            $changeRequest->originalArtists,
        );
        self::assertSame([PuzzleProposalField::Name], $changeRequest->proposedChanges()->changedFields());
        self::assertFalse(self::getContainer()->get(GetPendingPuzzleProposals::class)->locks(self::PUZZLE_WITH_ARTISTS)->isLocked(PuzzleProposalField::Artists));
    }

    public function testAnotherOrderIsAProposal(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE_WITH_ARTISTS, [ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_CLARA]);

        self::assertSame([PuzzleProposalField::Artists], $this->changeRequest($changeRequestId)->proposedChanges()->changedFields());
    }

    public function testApprovingInTheReviewCreatesTheNewArtistAndAppliesTheList(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistChoices::NEW_PREFIX . self::NEW_NAME, ArtistFixture::ARTIST_CLARA]);

        $review = $this->overview($changeRequestId);
        self::assertTrue($review->hasArtistsChange());
        self::assertSame(['Artists'], $review->otherProposedChanges());
        self::assertSame([ArtistChoices::NEW_PREFIX . self::NEW_NAME, ArtistFixture::ARTIST_CLARA], PuzzleRecordFormData::fromChangeRequest($review)->artists);

        $this->approveThroughReview($changeRequestId);

        $created = $this->artistNamed(self::NEW_NAME);
        self::assertNotNull($created);
        // Credited to the player who proposed the name
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $created->addedByPlayer?->id->toString());
        self::assertSame([$created->id->toString(), ArtistFixture::ARTIST_CLARA], $this->puzzle(self::PUZZLE)->artistIds());
        self::assertSame(PuzzleReportStatus::Approved, $this->changeRequest($changeRequestId)->status);

        // The decided request shows the artists as applied - not as the reviewer's own change
        $decided = $this->overview($changeRequestId);
        $outcome = PuzzleChangeRequestOutcome::of($decided, self::getContainer()->get(GetPuzzleChangeRequests::class)->approvalDecision($decided)['details'] ?? null);
        self::assertSame([ProposedChangeResult::Applied], array_map(static fn ($field) => $field->result, $outcome->fields));
        self::assertSame([], $outcome->reviewerChanges);
    }

    public function testANameTheReviewerTypesIntoAnotherProposalIsCreditedToTheReviewer(): void
    {
        // The request proposes a name only - the moderator adds an artist in the review
        $changeRequestId = $this->propose(self::PUZZLE, [], name: 'Renamed puzzle');
        self::assertNull($this->changeRequest($changeRequestId)->proposedArtists);

        $review = $this->overview($changeRequestId);
        $data = PuzzleRecordFormData::fromChangeRequest($review);
        $data->artists = [ArtistChoices::NEW_PREFIX . self::NEW_NAME];

        $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: self::PUZZLE,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            reviewed: $data->toValues(),
            reviewedFrom: $review->puzzleAlternativeNames,
        ));

        $created = $this->artistNamed(self::NEW_NAME);
        self::assertNotNull($created);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $created->addedByPlayer?->id->toString());
    }

    public function testTheInternalApiAppliesTheArtistsOnlyWhenSelected(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistChoices::NEW_PREFIX . self::NEW_NAME]);

        $this->approveThroughApi($changeRequestId, ['name']);
        self::assertSame([], $this->puzzle(self::PUZZLE)->artistIds(), 'not selected');
        self::assertNull($this->artistNamed(self::NEW_NAME), 'not selected, not created');

        $other = $this->propose(self::PUZZLE, [ArtistChoices::NEW_PREFIX . self::NEW_NAME]);
        $this->approveThroughApi($other, ['artists']);

        $created = $this->artistNamed(self::NEW_NAME);
        self::assertNotNull($created);
        self::assertSame([$created->id->toString()], $this->puzzle(self::PUZZLE)->artistIds());
    }

    public function testRemovingEveryArtistIsAProposalToo(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE_WITH_ARTISTS, []);

        $changeRequest = $this->changeRequest($changeRequestId);
        self::assertSame([], $changeRequest->proposedArtists);
        self::assertSame([PuzzleProposalField::Artists], $changeRequest->proposedChanges()->changedFields());
        self::assertSame('', self::getContainer()->get(GetPendingPuzzleProposals::class)->locks(self::PUZZLE_WITH_ARTISTS)->waitingFor(PuzzleProposalField::Artists)?->proposedValue);

        $this->approveThroughApi($changeRequestId, ['artists'], self::PUZZLE_WITH_ARTISTS);

        self::assertSame([], $this->puzzle(self::PUZZLE_WITH_ARTISTS)->artistIds());
    }

    public function testARejectedProposalLeavesNoArtistBehind(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistChoices::NEW_PREFIX . self::NEW_NAME]);

        $this->messageBus->dispatch(new RejectPuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: self::PUZZLE,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            rejectionReason: 'Not the artist of this picture',
        ));

        self::assertSame(PuzzleReportStatus::Rejected, $this->changeRequest($changeRequestId)->status);
        self::assertNull($this->artistNamed(self::NEW_NAME));
        self::assertSame([], $this->puzzle(self::PUZZLE)->artistIds());
    }

    public function testAProposalThePuzzleGotMeanwhileClosesAsOutdated(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistChoices::NEW_PREFIX . self::NEW_NAME, ArtistFixture::ARTIST_MILO]);

        // A moderator types the same name (another spelling) in the direct edit - the artist exists now
        $this->edit(self::PUZZLE, ArtistChoices::fromSubmitted([ArtistChoices::NEW_PREFIX . 'hana VODOVKOVA', ArtistFixture::ARTIST_MILO]));

        $changeRequest = $this->changeRequest($changeRequestId);
        self::assertSame(PuzzleReportStatus::Outdated, $changeRequest->status);
        self::assertSame(PuzzleReportOutdatedReason::AlreadyApplied, $changeRequest->outdatedReason);
    }

    public function testAProposalInAnotherOrderIsNotOutdated(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_CLARA]);

        $this->edit(self::PUZZLE, ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO]));

        self::assertSame(PuzzleReportStatus::Pending, $this->changeRequest($changeRequestId)->status);
    }

    public function testAMergeOfArtistsRepointsAPendingProposal(): void
    {
        // Ondřej is proposed next to Clara - then Ondřej turns out to be Clara
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_CLARA]);
        // A puzzle that had Ondřej when another proposal (no artist at all) was filed on it
        $this->edit(PuzzleFixture::PUZZLE_500_01, ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_ONDREJ]));
        $filedOnOndrej = $this->propose(PuzzleFixture::PUZZLE_500_01, []);

        $this->merge(ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_CLARA);

        self::assertSame(
            [['id' => ArtistFixture::ARTIST_CLARA, 'name' => ArtistFixture::ARTIST_CLARA_NAME]],
            $this->changeRequest($changeRequestId)->proposedArtists,
            'the survivor once',
        );

        $this->approveThroughApi($changeRequestId, ['artists']);
        self::assertSame([ArtistFixture::ARTIST_CLARA], $this->puzzle(self::PUZZLE)->artistIds());

        // The puzzle as filed names the survivor too; it still proposes something (no artist), so it waits
        $filedOn = $this->changeRequest($filedOnOndrej);
        self::assertSame([['id' => ArtistFixture::ARTIST_CLARA, 'name' => ArtistFixture::ARTIST_CLARA_NAME]], $filedOn->originalArtists);
        self::assertSame([PuzzleProposalField::Artists], $filedOn->proposedChanges()->changedFields());
        self::assertSame(PuzzleReportStatus::Pending, $filedOn->status);
    }

    public function testAMergeMakingAProposalTrueClosesIt(): void
    {
        // PUZZLE_WITH_ARTISTS has Clara + Milo; the proposal wants Clara + Ondřej, and Ondřej is merged into Milo
        $changeRequestId = $this->propose(self::PUZZLE_WITH_ARTISTS, [ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_ONDREJ]);

        $this->merge(ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_MILO);

        self::assertSame(PuzzleReportStatus::Outdated, $this->changeRequest($changeRequestId)->status);
    }

    public function testADeletedArtistIsCreatedAgainByItsNameWhenApproved(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistFixture::ARTIST_ONDREJ]);
        $reviewedId = $this->propose(self::PUZZLE_WITH_ARTISTS, [ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_ONDREJ]);

        // No puzzle has Ondřej - a moderator deletes him while the proposals wait
        $this->messageBus->dispatch(new DeleteArtist(ArtistFixture::ARTIST_ONDREJ, PlayerFixture::PLAYER_ADMIN));
        self::assertNull($this->artistNamed(ArtistFixture::ARTIST_ONDREJ_NAME));

        // The review shows him by his name, as a new one
        $review = $this->overview($reviewedId);
        self::assertSame([ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO, ArtistChoices::NEW_PREFIX . ArtistFixture::ARTIST_ONDREJ_NAME], $review->reviewArtists());

        $this->approveThroughApi($changeRequestId, ['artists']);
        $recreated = $this->artistNamed(ArtistFixture::ARTIST_ONDREJ_NAME);
        self::assertNotNull($recreated);
        self::assertSame([$recreated->id->toString()], $this->puzzle(self::PUZZLE)->artistIds());

        $this->approveThroughReview($reviewedId, self::PUZZLE_WITH_ARTISTS);
        self::assertSame([ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO, $recreated->id->toString()], $this->puzzle(self::PUZZLE_WITH_ARTISTS)->artistIds());
    }

    public function testTheReviewIsRefusedWhenTheArtistsChangedSinceItWasLoaded(): void
    {
        $changeRequestId = $this->propose(self::PUZZLE, [ArtistFixture::ARTIST_CLARA]);
        $review = $this->overview($changeRequestId);

        // Somebody edits the puzzle's artists while the review is open
        $this->edit(self::PUZZLE, ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_MILO]));

        try {
            $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
                changeRequestId: $changeRequestId,
                puzzleId: self::PUZZLE,
                reviewerId: PlayerFixture::PLAYER_ADMIN,
                reviewed: PuzzleRecordFormData::fromChangeRequest($review)->toValues(),
                reviewedFrom: $review->puzzleAlternativeNames,
            ));
            self::fail('A stale review must be refused');
        } catch (PuzzleChangedMeanwhile) {
            // Refused - nothing changed
        }

        self::assertSame([ArtistFixture::ARTIST_MILO], $this->puzzle(self::PUZZLE)->artistIds());
        self::assertSame(PuzzleReportStatus::Pending, $this->changeRequest($changeRequestId)->status);
    }

    /**
     * @param list<string> $artists ids, NEW_PREFIX + a name, or plain names
     */
    private function propose(string $puzzleId, array $artists, null|string $name = null): string
    {
        $puzzle = $this->puzzle($puzzleId);
        $changeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: $puzzleId,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            proposedName: $name ?? $puzzle->name,
            proposedBrand: $puzzle->manufacturer?->id->toString(),
            proposedPiecesCount: $puzzle->piecesCount,
            proposedEans: $puzzle->eans(),
            proposedBrandCodes: $puzzle->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: $puzzle->alternativeNames(),
            originalNameLanguage: $puzzle->nameLanguage,
            proposedArtists: ArtistChoices::fromSubmitted($artists),
        ));

        return $changeRequestId;
    }

    private function approveThroughReview(string $changeRequestId, string $puzzleId = self::PUZZLE): void
    {
        $review = $this->overview($changeRequestId);

        $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: $puzzleId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            reviewed: PuzzleRecordFormData::fromChangeRequest($review)->toValues(),
            reviewedFrom: $review->puzzleAlternativeNames,
        ));
    }

    /**
     * @param list<string> $selectedFields
     */
    private function approveThroughApi(string $changeRequestId, array $selectedFields, string $puzzleId = self::PUZZLE): void
    {
        $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: $puzzleId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            selectedFields: $selectedFields,
            decisionSource: MergeDecisionSource::InternalApi,
        ));
    }

    private function edit(string $puzzleId, ArtistChoices $artists): void
    {
        $puzzle = $this->puzzle($puzzleId);

        $this->messageBus->dispatch(new EditPuzzle(
            puzzleId: $puzzleId,
            editorId: PlayerFixture::PLAYER_ADMIN,
            values: new PuzzleRecordValues(
                name: $puzzle->name,
                nameLanguage: $puzzle->nameLanguage,
                alternativeNames: $puzzle->alternativeNames(),
                manufacturerId: $puzzle->manufacturer?->id->toString(),
                piecesCount: $puzzle->piecesCount,
                eans: $puzzle->eans(),
                brandCodes: $puzzle->brandCodes(),
                recordVersion: PuzzleRecordVersion::ofPuzzle($puzzle),
                artists: $artists,
            ),
        ));
    }

    private function merge(string $artistId, string $intoArtistId): void
    {
        $this->messageBus->dispatch(new MergeArtists(
            $artistId,
            $intoArtistId,
            PlayerFixture::PLAYER_ADMIN,
            puzzleIds: self::getContainer()->get(GetArtists::class)->puzzleIdsOf($artistId),
        ));
    }

    private function puzzle(string $puzzleId): Puzzle
    {
        $this->entityManager->clear();

        return self::getContainer()->get(PuzzleRepository::class)->get($puzzleId);
    }

    private function changeRequest(string $changeRequestId): PuzzleChangeRequest
    {
        $this->entityManager->clear();

        return self::getContainer()->get(PuzzleChangeRequestRepository::class)->get($changeRequestId);
    }

    private function overview(string $changeRequestId): PuzzleChangeRequestOverview
    {
        $this->entityManager->clear();
        $review = self::getContainer()->get(GetPuzzleChangeRequests::class)->byId($changeRequestId, includeSecret: true);
        self::assertNotNull($review);

        return $review;
    }

    private function artistNamed(string $name): null|Artist
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(Artist::class)->findOneBy(['nameKey' => ArtistName::key($name)]);
    }
}
