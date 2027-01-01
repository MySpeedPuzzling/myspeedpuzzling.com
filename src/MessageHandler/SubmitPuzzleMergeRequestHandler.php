<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Value\Ean;
use SpeedPuzzling\Web\Value\LanguageTag;
use SpeedPuzzling\Web\Exceptions\InvalidEan;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzlesReportedAsTheSameAlready;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SubmitPuzzleMergeRequestHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private PuzzleMergeRequestRepository $mergeRequestRepository,
    ) {
    }

    /**
     * @throws PuzzleNotFound
     * @throws PuzzleIsStillSecret
     * @throws PuzzlesReportedAsTheSameAlready
     * @throws InvalidEan
     */
    public function __invoke(SubmitPuzzleMergeRequest $message): void
    {
        $sourcePuzzle = $this->puzzleRepository->get($message->sourcePuzzleId);
        $reporter = $this->playerRepository->get($message->reporterId);
        $now = $this->clock->now();

        // Validate all duplicate puzzle IDs exist - and none is a secret competition puzzle: a report would show its
        // name next to the public one on that puzzle's pages, and could not be merged before the reveal anyway. Whoever
        // may not see it does not learn it exists (404), its organisers are refused too (409). A hidden picture counts.
        foreach ([$message->sourcePuzzleId, ...$message->duplicatePuzzleIds] as $puzzleId) {
            $this->puzzleRepository->get($puzzleId);
            $this->secretPuzzleAccess->assertUsableBy($puzzleId, $message->reporterId, alsoWhileImageHidden: true);

            if ($this->isPuzzleKeptSecret->byId($puzzleId)) {
                throw new PuzzleIsStillSecret($puzzleId);
            }
        }

        // Ensure source puzzle is included in the list - a list without gaps, or the column holds a JSON object
        $allPuzzleIds = array_values(array_unique(array_merge(
            [$message->sourcePuzzleId],
            $message->duplicatePuzzleIds,
        )));

        // Validate that there's at least one actual duplicate (not just source itself)
        if (count($allPuzzleIds) < 2) {
            throw new \InvalidArgumentException('At least one duplicate puzzle different from the source is required.');
        }

        // A waiting suggestion of a change stops no report: the merge takes it along (PuzzleChangeRequest::puzzleMergedInto())
        $waiting = $message->evenIfReported ? null : $this->mergeRequestRepository->findPendingOfExactly($allPuzzleIds);

        if ($waiting !== null) {
            throw new PuzzlesReportedAsTheSameAlready($waiting->id->toString());
        }

        $mergeRequest = new PuzzleMergeRequest(
            id: Uuid::fromString($message->mergeRequestId),
            sourcePuzzle: $sourcePuzzle,
            reporter: $reporter,
            submittedAt: $now,
            reportedDuplicatePuzzleIds: $allPuzzleIds,
            reportedNameLanguages: self::reportedNameLanguages($message->reportedNameLanguages, $allPuzzleIds),
            // As the puzzles store theirs
            scannedEan: $message->scannedEan !== null ? Ean::from($message->scannedEan)->normalized() : null,
        );

        $this->entityManager->persist($mergeRequest);
    }

    /**
     * Base languages of the reported puzzles only, keyed by the lower-case id - a language of a puzzle outside the
     * request, or no language at all, says nothing.
     *
     * @param array<string, string> $reportedNameLanguages
     * @param array<string> $puzzleIds
     *
     * @return array<string, string>
     */
    private static function reportedNameLanguages(array $reportedNameLanguages, array $puzzleIds): array
    {
        $puzzleIds = array_map(strtolower(...), $puzzleIds);
        $languages = [];

        foreach ($reportedNameLanguages as $puzzleId => $language) {
            $puzzleId = strtolower($puzzleId);
            $tag = LanguageTag::normalize($language);

            if ($tag !== null && in_array($puzzleId, $puzzleIds, true)) {
                $languages[$puzzleId] = LanguageTag::base($tag);
            }
        }

        return $languages;
    }
}
