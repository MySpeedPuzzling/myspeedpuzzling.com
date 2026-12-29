<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestNotFound;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;

readonly final class PuzzleChangeRequestRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws PuzzleChangeRequestNotFound
     */
    public function get(string $changeRequestId): PuzzleChangeRequest
    {
        if (!Uuid::isValid($changeRequestId)) {
            throw new PuzzleChangeRequestNotFound();
        }

        $request = $this->entityManager->find(PuzzleChangeRequest::class, $changeRequestId);

        return $request ?? throw new PuzzleChangeRequestNotFound();
    }

    public function save(PuzzleChangeRequest $changeRequest): void
    {
        $this->entityManager->persist($changeRequest);
    }

    /**
     * The image pipeline's proposals made from one picture of the puzzle, in any status (ImagePipelineProposalRules).
     *
     * @return list<PuzzleChangeRequest>
     */
    public function findImagePipelineProposals(Puzzle $puzzle, string $sourceImageFingerprint): array
    {
        return $this->entityManager->getRepository(PuzzleChangeRequest::class)->findBy([
            'puzzle' => $puzzle,
            'source' => PuzzleChangeRequestSource::ImagePipeline,
            'sourceImageFingerprint' => $sourceImageFingerprint,
        ]);
    }

    /**
     * @return list<PuzzleChangeRequest>
     */
    public function findByProposedManufacturer(Manufacturer $manufacturer): array
    {
        return $this->entityManager->getRepository(PuzzleChangeRequest::class)
            ->findBy(['proposedManufacturer' => $manufacturer]);
    }

    /**
     * @return array<PuzzleChangeRequest>
     */
    public function findByOriginalManufacturer(Manufacturer $manufacturer): array
    {
        return $this->entityManager->getRepository(PuzzleChangeRequest::class)
            ->findBy(['originalManufacturerId' => $manufacturer->id]);
    }

    public function countByProposedManufacturer(Manufacturer $manufacturer): int
    {
        return $this->entityManager->getRepository(PuzzleChangeRequest::class)
            ->count(['proposedManufacturer' => $manufacturer]);
    }

    /**
     * Every request about the puzzle, decided or not - what a merge moves onto the survivor.
     *
     * @return list<PuzzleChangeRequest>
     */
    public function findByPuzzle(Puzzle $puzzle): array
    {
        return $this->entityManager->getRepository(PuzzleChangeRequest::class)->findBy(['puzzle' => $puzzle]);
    }

    /**
     * Every request that names this stored picture - as the puzzle's when filed, or as the proposed one - in any status
     * and of any puzzle: a merge moves requests, and the picture with them.
     *
     * @return list<PuzzleChangeRequest>
     */
    public function findNamingImage(string $image): array
    {
        /** @var list<PuzzleChangeRequest> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('request')
            ->from(PuzzleChangeRequest::class, 'request')
            ->where('request.originalImage = :image OR request.proposedImage = :image')
            ->setParameter('image', $image)
            ->getQuery()
            ->getResult();

        return $requests;
    }

    /**
     * @param list<Puzzle> $puzzles
     *
     * @return list<PuzzleChangeRequest>
     */
    public function findPendingForPuzzles(array $puzzles): array
    {
        if ($puzzles === []) {
            return [];
        }

        return $this->entityManager->getRepository(PuzzleChangeRequest::class)->findBy([
            'puzzle' => $puzzles,
            'status' => PuzzleReportStatus::Pending,
        ]);
    }

    /**
     * Every request whose proposed artists or artists when filed name the artist, decided or not - what ArtistMerger
     * repoints. The ids come from a jsonb containment lookup (DQL has none), the requests are loaded as objects.
     *
     * @return list<PuzzleChangeRequest>
     */
    public function findNamingArtist(Artist $artist): array
    {
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM puzzle_change_request WHERE proposed_artists @> CAST(:artist AS jsonb) OR original_artists @> CAST(:artist AS jsonb) ORDER BY id',
            ['artist' => json_encode([['id' => strtolower($artist->id->toString())]], JSON_THROW_ON_ERROR)],
        );

        if ($ids === []) {
            return [];
        }

        return $this->entityManager->getRepository(PuzzleChangeRequest::class)->findBy(['id' => $ids], ['id' => 'ASC']);
    }

    /**
     * @return list<PuzzleChangeRequest>
     */
    public function findAllPending(): array
    {
        return $this->entityManager->getRepository(PuzzleChangeRequest::class)->findBy(
            ['status' => PuzzleReportStatus::Pending],
            ['submittedAt' => 'ASC'],
        );
    }
}
