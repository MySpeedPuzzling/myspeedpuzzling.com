<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestNotFound;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Message\WithdrawPuzzleChangeRequest;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleReportOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class WithdrawPuzzleChangeRequestHandlerTest extends KernelTestCase
{
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_05;
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;

    private MessageBusInterface $messageBus;
    private PuzzleChangeRequestRepository $changeRequests;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->changeRequests = self::getContainer()->get(PuzzleChangeRequestRepository::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testItClosesWithoutAReviewAndTakesItsPictureAndItsNewBrandAlong(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        $changeRequestId = $this->suggest(brand: 'Brand of a typing mistake');
        $picture = 'proposal-' . $changeRequestId . '.jpg';
        $filesystem->write($picture, 'a photo');
        $this->database->executeStatement('UPDATE puzzle_change_request SET proposed_image = :image WHERE id = :id', ['image' => $picture, 'id' => $changeRequestId]);
        self::getContainer()->get('doctrine')->resetManager();

        $this->withdraw($changeRequestId);

        $request = $this->changeRequests->get($changeRequestId);
        self::assertSame(PuzzleReportStatus::Outdated, $request->status);
        self::assertSame(PuzzleReportOutdatedReason::Withdrawn, $request->outdatedReason);
        self::assertNull($request->reviewedBy);
        self::assertFalse($filesystem->fileExists($picture));
        self::assertSame(0, $this->database->fetchOne("SELECT COUNT(*) FROM manufacturer WHERE name = 'Brand of a typing mistake'"));

        // In the log as closed by nobody, and no bell line about something they did themselves
        self::assertSame(['action' => 'change_request_outdated', 'decided_by_id' => null], $this->database->fetchAssociative(
            'SELECT action, decided_by_id FROM puzzle_moderation_decision WHERE change_request_id = :id',
            ['id' => $changeRequestId],
        ));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM notification WHERE target_change_request_id = :id', ['id' => $changeRequestId]));
    }

    public function testNobodyTakesBackASuggestionOfSomebodyElse(): void
    {
        $changeRequestId = $this->suggest();

        $this->expectException(PuzzleChangeRequestNotFound::class);
        $this->withdraw($changeRequestId, PlayerFixture::PLAYER_PRIVATE);
    }

    public function testOneTheInternalApiFiledInTheirNameIsNotTheirs(): void
    {
        $changeRequestId = $this->suggest(source: PuzzleChangeRequestSource::InternalApi);

        $this->expectException(PuzzleChangeRequestNotFound::class);
        $this->withdraw($changeRequestId);
    }

    public function testADecidedOneIsNotTakenBack(): void
    {
        $changeRequestId = $this->suggest();
        $this->withdraw($changeRequestId);

        $this->expectException(PuzzleChangeRequestAlreadyReviewed::class);
        $this->withdraw($changeRequestId);
    }

    private function withdraw(string $changeRequestId, string $playerId = self::PLAYER): void
    {
        $this->messageBus->dispatch(new WithdrawPuzzleChangeRequest($changeRequestId, self::PUZZLE, $playerId));
    }

    private function suggest(null|string $brand = null, PuzzleChangeRequestSource $source = PuzzleChangeRequestSource::Player): string
    {
        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE);
        $changeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: self::PUZZLE,
            reporterId: self::PLAYER,
            proposedName: $puzzle->name,
            proposedBrand: $brand ?? $puzzle->manufacturer?->id->toString(),
            proposedPiecesCount: 1500,
            proposedEans: $puzzle->eans(),
            proposedBrandCodes: $puzzle->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: $puzzle->alternativeNames(),
            originalNameLanguage: $puzzle->nameLanguage,
            source: $source,
        ));

        return $changeRequestId;
    }
}
