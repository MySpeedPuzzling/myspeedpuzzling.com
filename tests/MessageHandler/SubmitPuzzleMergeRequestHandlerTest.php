<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Message\RejectPuzzleMergeRequest;
use SpeedPuzzling\Web\Exceptions\PuzzlesReportedAsTheSameAlready;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class SubmitPuzzleMergeRequestHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private PuzzleMergeRequestRepository $mergeRequestRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->mergeRequestRepository = $container->get(PuzzleMergeRequestRepository::class);
    }

    public function testSubmittingMergeRequestCreatesEntity(): void
    {
        $mergeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(
            new SubmitPuzzleMergeRequest(
                mergeRequestId: $mergeRequestId,
                sourcePuzzleId: PuzzleFixture::PUZZLE_1000_01,
                reporterId: PlayerFixture::PLAYER_REGULAR,
                duplicatePuzzleIds: [
                    PuzzleFixture::PUZZLE_1000_02,
                    PuzzleFixture::PUZZLE_1000_03,
                ],
            ),
        );

        $mergeRequest = $this->mergeRequestRepository->get($mergeRequestId);

        // Verify the merge request was created with correct values
        self::assertSame(PuzzleReportStatus::Pending, $mergeRequest->status);
        self::assertNotNull($mergeRequest->sourcePuzzle);
        self::assertSame(PuzzleFixture::PUZZLE_1000_01, $mergeRequest->sourcePuzzle->id->toString());
        self::assertNull($mergeRequest->reviewedAt);
        self::assertNull($mergeRequest->reviewedBy);

        // Verify all puzzle IDs are included (source + duplicates)
        $expectedPuzzleIds = [
            PuzzleFixture::PUZZLE_1000_01,
            PuzzleFixture::PUZZLE_1000_02,
            PuzzleFixture::PUZZLE_1000_03,
        ];
        self::assertCount(3, $mergeRequest->reportedDuplicatePuzzleIds);
        foreach ($expectedPuzzleIds as $expectedId) {
            self::assertContains($expectedId, $mergeRequest->reportedDuplicatePuzzleIds);
        }
    }

    public function testTheReportersLanguagesAreKeptAsBaseLanguagesOfTheReportedPuzzlesOnly(): void
    {
        $mergeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(
            new SubmitPuzzleMergeRequest(
                mergeRequestId: $mergeRequestId,
                sourcePuzzleId: PuzzleFixture::PUZZLE_1000_01,
                reporterId: PlayerFixture::PLAYER_REGULAR,
                duplicatePuzzleIds: [PuzzleFixture::PUZZLE_1000_02],
                reportedNameLanguages: [
                    PuzzleFixture::PUZZLE_1000_01 => 'pt-BR',
                    strtoupper(PuzzleFixture::PUZZLE_1000_02) => 'CS',
                    // Not reported, no language
                    PuzzleFixture::PUZZLE_1000_03 => 'de',
                    PuzzleFixture::PUZZLE_1000_04 => 'not a language',
                ],
            ),
        );

        self::assertSame([
            PuzzleFixture::PUZZLE_1000_01 => 'pt',
            PuzzleFixture::PUZZLE_1000_02 => 'cs',
        ], $this->mergeRequestRepository->get($mergeRequestId)->reportedNameLanguages);
    }

    public function testSubmittingMergeRequestIncludesSourcePuzzleAutomatically(): void
    {
        $mergeRequestId = Uuid::uuid7()->toString();

        // Submit without source puzzle in duplicatePuzzleIds, another one twice
        $this->messageBus->dispatch(
            new SubmitPuzzleMergeRequest(
                mergeRequestId: $mergeRequestId,
                sourcePuzzleId: PuzzleFixture::PUZZLE_1000_04,
                reporterId: PlayerFixture::PLAYER_REGULAR,
                duplicatePuzzleIds: [
                    PuzzleFixture::PUZZLE_1000_05,
                    PuzzleFixture::PUZZLE_1000_05,
                    PuzzleFixture::PUZZLE_1000_03,
                ],
            ),
        );

        $mergeRequest = $this->mergeRequestRepository->get($mergeRequestId);

        // Source puzzle should be included automatically. A list without a gap: else the column holds a JSON object, and no
        // question for a puzzle in it finds it
        self::assertSame([PuzzleFixture::PUZZLE_1000_04, PuzzleFixture::PUZZLE_1000_05, PuzzleFixture::PUZZLE_1000_03], $mergeRequest->reportedDuplicatePuzzleIds);
    }

    public function testExactlyTheseWaitingPuzzlesAreNotFiledAgain(): void
    {
        $file = function (string $source, array $duplicates, bool $evenIfReported = false): string {
            $id = Uuid::uuid7()->toString();
            /** @var list<string> $duplicates */
            $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($id, $source, PlayerFixture::PLAYER_REGULAR, $duplicates, evenIfReported: $evenIfReported));

            return $id;
        };

        $first = $file(PuzzleFixture::PUZZLE_1000_01, [PuzzleFixture::PUZZLE_1000_02]);

        try {
            $file(PuzzleFixture::PUZZLE_1000_02, [strtoupper(PuzzleFixture::PUZZLE_1000_01)]);
            self::fail('The same two puzzles were filed twice');
        } catch (PuzzlesReportedAsTheSameAlready $exception) {
            self::assertSame($first, $exception->waitingMergeRequestId);
        }

        // A third puzzle makes it another question - and an automated caller is always answered with its own request
        $more = $file(PuzzleFixture::PUZZLE_1000_01, [PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_1000_03]);
        $automated = $file(PuzzleFixture::PUZZLE_1000_01, [PuzzleFixture::PUZZLE_1000_02], evenIfReported: true);

        foreach ([$first, $more, $automated] as $id) {
            self::assertSame(PuzzleReportStatus::Pending, $this->mergeRequestRepository->get($id)->status);
        }
    }

    public function testADecidedReportStopsNoNewOne(): void
    {
        $first = Uuid::uuid7()->toString();
        $second = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($first, PuzzleFixture::PUZZLE_1000_01, PlayerFixture::PLAYER_REGULAR, [PuzzleFixture::PUZZLE_1000_02]));
        $this->messageBus->dispatch(new RejectPuzzleMergeRequest($first, PlayerFixture::PLAYER_ADMIN, 'Two different puzzles'));
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($second, PuzzleFixture::PUZZLE_1000_01, PlayerFixture::PLAYER_REGULAR, [PuzzleFixture::PUZZLE_1000_02]));

        self::assertSame(PuzzleReportStatus::Pending, $this->mergeRequestRepository->get($second)->status);
    }
}
