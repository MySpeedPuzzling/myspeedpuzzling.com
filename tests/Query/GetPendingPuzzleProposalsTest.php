<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\PendingFieldProposal;
use SpeedPuzzling\Web\Tests\ProposesPuzzleNames;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class GetPendingPuzzleProposalsTest extends KernelTestCase
{
    use ProposesPuzzleNames;

    private GetPendingPuzzleProposals $query;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->query = $container->get(GetPendingPuzzleProposals::class);
    }

    public function testForPuzzleReturnsPendingProposals(): void
    {
        // PUZZLE_500_01 has a pending change request and a pending merge request (as source puzzle)
        $proposals = $this->query->forPuzzle(PuzzleFixture::PUZZLE_500_01, null);

        self::assertNotEmpty($proposals);
    }

    public function testANamesSuggestionIsSummedUpAsOtherNames(): void
    {
        self::proposeOtherName(PuzzleFixture::PUZZLE_1000_02, PlayerFixture::PLAYER_REGULAR, 'Jardín mágico', 'es');

        $proposals = $this->query->forPuzzle(PuzzleFixture::PUZZLE_1000_02, null);

        self::assertCount(1, $proposals);
        self::assertSame('Other names', $proposals[0]->summary);
    }

    public function testForPuzzleWithMergeRequestFetchesPuzzleDetails(): void
    {
        // PUZZLE_500_01 has a pending merge request with reported_duplicate_puzzle_ids
        // containing PUZZLE_500_01 and PUZZLE_500_02 - this triggers fetchPuzzleDetails
        // which previously had a parameter ordering bug (UUID passed as timestamp)
        $proposals = $this->query->forPuzzle(PuzzleFixture::PUZZLE_500_01, null);

        $mergeProposals = array_filter(
            $proposals,
            static fn($p) => $p->type === 'merge_request',
        );

        self::assertNotEmpty($mergeProposals);

        $mergeProposal = reset($mergeProposals);
        self::assertNotEmpty($mergeProposal->mergePuzzles);
    }

    public function testHasPendingForPuzzleReturnsTrueWhenPending(): void
    {
        self::assertTrue($this->query->hasPendingForPuzzle(PuzzleFixture::PUZZLE_500_01));
    }

    public function testHasPendingForPuzzleReturnsFalseWhenNoPending(): void
    {
        // PUZZLE_1000_05 has no pending proposals
        self::assertFalse($this->query->hasPendingForPuzzle(PuzzleFixture::PUZZLE_1000_05));
    }

    public function testAPendingMergeRequestHoldsAutomatedProposalsOnlyAndNamesTheOtherPuzzle(): void
    {
        // A merge request of the two (PuzzleReportFixture)
        foreach ([PuzzleFixture::PUZZLE_500_01 => PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_02 => PuzzleFixture::PUZZLE_500_01] as $puzzleId => $otherId) {
            $locks = $this->query->locks($puzzleId);
            self::assertTrue($locks->mergeRequestPending);
            self::assertSame([$otherId], array_column($locks->reportedSameAs, 'puzzleId'));
            self::assertSame([], $locks->waitingFor(PuzzleProposalField::PiecesCount), 'A person suggests a change meanwhile');
            self::assertSame(PuzzleProposalField::lockable(), $locks->heldForAutomationAmong(PuzzleProposalField::cases()));
        }

        $locks = $this->query->locks(PuzzleFixture::PUZZLE_1000_05);
        self::assertFalse($locks->mergeRequestPending);
        self::assertSame([], $locks->reportedSameAs);
        self::assertSame([], $locks->heldForAutomationAmong(PuzzleProposalField::cases()));
    }

    public function testAPendingChangeRequestWaitsForTheFieldsItChangesOnly(): void
    {
        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_1000_05);

        // Filed like the form: the whole record, only the EAN differs
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: Uuid::uuid7()->toString(),
            puzzleId: PuzzleFixture::PUZZLE_1000_05,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            proposedName: $puzzle->name,
            proposedBrand: $puzzle->manufacturer?->id->toString(),
            proposedPiecesCount: $puzzle->piecesCount,
            proposedEans: EanList::fromStored('4005555011897'),
            proposedBrandCodes: $puzzle->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: $puzzle->alternativeNames(),
            originalNameLanguage: $puzzle->nameLanguage,
        ));

        $locks = $this->query->locks(PuzzleFixture::PUZZLE_1000_05);

        // "No barcode on the box" says the opposite of a proposed EAN - locked together (PuzzleProposalField::lockedTogether())
        self::assertCount(1, $locks->waiting);
        self::assertSame($locks->waiting, $locks->waitingFor(PuzzleProposalField::Ean));
        self::assertSame($locks->waiting, $locks->waitingFor(PuzzleProposalField::EanAbsent));
        // Only what is new - the puzzle's own code is no news
        self::assertSame(['4005555011897'], $locks->waiting[0]->value->added);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $locks->waiting[0]->playerId);
        self::assertSame([PuzzleProposalField::Ean, PuzzleProposalField::EanAbsent], $locks->heldForAutomationAmong(PuzzleProposalField::cases()));
    }

    public function testPendingChangesOfTheNamesAreShownAndHoldNobody(): void
    {
        $messageBus = self::getContainer()->get(MessageBusInterface::class);

        // Two names suggested, and a "Suggest a change" of the main title only - all waiting at once
        foreach ([['Jardín mágico', 'es'], ['Giardino magico', 'it']] as [$name, $language]) {
            self::proposeOtherName(PuzzleFixture::PUZZLE_1000_02, PlayerFixture::PLAYER_REGULAR, $name, $language);
        }

        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_1000_02);
        $messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: Uuid::uuid7()->toString(),
            puzzleId: PuzzleFixture::PUZZLE_1000_02,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            proposedName: 'Magic Garden',
            proposedBrand: $puzzle->manufacturer?->id->toString(),
            proposedPiecesCount: $puzzle->piecesCount,
            proposedEans: $puzzle->eans(),
            proposedBrandCodes: $puzzle->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: $puzzle->alternativeNames(),
            originalNameLanguage: $puzzle->nameLanguage,
        ));

        self::assertCount(3, $this->query->forPuzzle(PuzzleFixture::PUZZLE_1000_02, null));
        self::assertTrue($this->query->hasPendingForPuzzle(PuzzleFixture::PUZZLE_1000_02), 'The puzzle page still says a proposal waits');
        $locks = $this->query->locks(PuzzleFixture::PUZZLE_1000_02);
        self::assertSame(
            [PuzzleProposalField::AlternativeNames, PuzzleProposalField::AlternativeNames, PuzzleProposalField::Name],
            array_map(static fn (PendingFieldProposal $proposal): PuzzleProposalField => $proposal->value->field, $locks->waiting),
        );
        self::assertSame([], $locks->heldForAutomationAmong(PuzzleProposalField::cases()), 'The internal API may send names too');
    }
}
