<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\SamePuzzle;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNeedsModerator;
use SpeedPuzzling\Web\Exceptions\PuzzlesReportedAsTheSameAlready;
use SpeedPuzzling\Web\Exceptions\SuggestionWaitsAlready;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingSuggestions;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetCurrentPuzzleIds;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Query\JustAddedPuzzle;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Results\PuzzleRecord;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\SamePuzzleOutcome;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * "Yes, the same" after a scanned barcode that another puzzle has (docs/features/puzzles-needing-improvement.md "Is it the
 * same puzzle?"). Always a report first; the player who has just added the puzzle joins the two at once where nobody can lose
 * anything (JustAddedPuzzle), else a moderator decides. A second tap, another window or a moderator who was faster gets
 * the same good answer: they are one puzzle now.
 */
readonly final class SamePuzzleAnswer
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private JustAddedPuzzle $justAddedPuzzle,
        private GetCurrentPuzzleIds $getCurrentPuzzleIds,
        private GetPuzzleRecord $getPuzzleRecord,
        private PuzzleMergeRequestRepository $mergeRequestRepository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The one puzzle both are by now, null while they are two (or one of them is gone).
     *
     * @phpstan-impure Another request may join them at any moment
     */
    public function onePuzzle(string $puzzleId, string $otherPuzzleId): null|string
    {
        [$puzzleId, $otherPuzzleId] = [strtolower($puzzleId), strtolower($otherPuzzleId)];
        $now = $this->getCurrentPuzzleIds->of([$puzzleId, $otherPuzzleId]);

        return $puzzleId !== $otherPuzzleId && $now[$puzzleId] === $now[$otherPuzzleId] ? $now[$puzzleId] : null;
    }

    /**
     * The window's "Send".
     *
     * @throws PuzzleIsStillSecret
     */
    public function report(string $puzzleId, string $otherPuzzleId, string $ean, string $playerId): SamePuzzleOutcome
    {
        if ($this->onePuzzle($puzzleId, $otherPuzzleId) !== null) {
            return SamePuzzleOutcome::Joined;
        }

        try {
            $this->submit(Uuid::uuid7()->toString(), $puzzleId, $otherPuzzleId, $ean, $playerId);
        } catch (PuzzlesReportedAsTheSameAlready) {
            return SamePuzzleOutcome::ReportedAlready;
        } catch (Throwable $e) {
            return $this->onePuzzle($puzzleId, $otherPuzzleId) !== null ? SamePuzzleOutcome::Joined : throw $e;
        }

        return SamePuzzleOutcome::Reported;
    }

    /**
     * The card's "Yes, the same" of the player who has just added the puzzle. A refused merge leaves its report behind, for a
     * moderator.
     */
    public function join(string $puzzleId, string $otherPuzzleId, string $ean, string $playerId): SamePuzzleOutcome
    {
        if ($this->onePuzzle($puzzleId, $otherPuzzleId) !== null) {
            return SamePuzzleOutcome::Joined;
        }

        $added = $this->getPuzzleRecord->byId($puzzleId);
        // The player's own first tap, or a try that broke off after its report - somebody else's is refused by the merge
        $waitingId = $this->mergeRequestRepository->findPendingOfExactly([$puzzleId, $otherPuzzleId])?->id->toString();

        if ($this->justAddedPuzzle->needsModeratorBecause($puzzleId, $otherPuzzleId, $playerId, $ean, $waitingId) !== []) {
            return match (true) {
                // Read before the locks: the other of two taps may have joined them in between
                $this->onePuzzle($puzzleId, $otherPuzzleId) !== null => SamePuzzleOutcome::Joined,
                $waitingId !== null => SamePuzzleOutcome::ReportedAlready,
                default => SamePuzzleOutcome::NeedsModerator,
            };
        }

        $mergeRequestId = $waitingId ?? Uuid::uuid7()->toString();

        if ($waitingId === null) {
            try {
                $this->submit($mergeRequestId, $puzzleId, $otherPuzzleId, $ean, $playerId);
            } catch (PuzzlesReportedAsTheSameAlready $e) {
                $mergeRequestId = $waitingId = $e->waitingMergeRequestId;
            } catch (Throwable $e) {
                return $this->onePuzzle($puzzleId, $otherPuzzleId) !== null ? SamePuzzleOutcome::Joined : throw $e;
            }
        }

        try {
            $this->messageBus->dispatch(ApprovePuzzleMergeRequest::ofJustAddedPuzzle($mergeRequestId, $playerId, $otherPuzzleId));
        } catch (Throwable $e) {
            if ($this->onePuzzle($puzzleId, $otherPuzzleId) !== null) {
                return SamePuzzleOutcome::Joined;
            }

            if (($e instanceof HandlerFailedException && $e->getPrevious() instanceof PuzzleNeedsModerator) === false) {
                $this->logger->warning('Joining a just added puzzle with the older one failed, its report waits for a moderator', [
                    'exception' => $e,
                    'mergeRequestId' => $mergeRequestId,
                ]);
            }

            return $waitingId !== null ? SamePuzzleOutcome::ReportedAlready : SamePuzzleOutcome::Reported;
        }

        if ($added !== null) {
            $this->suggestOtherName($added, $otherPuzzleId, $playerId);
        }

        return SamePuzzleOutcome::Joined;
    }

    private function submit(string $mergeRequestId, string $puzzleId, string $otherPuzzleId, string $ean, string $playerId): void
    {
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: strtolower($puzzleId),
            reporterId: $playerId,
            duplicatePuzzleIds: [strtolower($otherPuzzleId)],
            scannedEan: $ean,
        ));
    }

    /**
     * The older puzzle stays as it is - a name it does not have may still be one of its names in another language, which
     * a moderator can tell. The two are one puzzle by now, so nothing here fails the answer.
     */
    private function suggestOtherName(PuzzleRecord $added, string $olderPuzzleId, string $playerId): void
    {
        $older = $this->getPuzzleRecord->byId($olderPuzzleId);

        if ($older === null) {
            return;
        }

        $names = $older->alternativeNames
            ->union(new PuzzleNames([new PuzzleName($added->name, $added->nameLanguage), ...$added->alternativeNames->all()]))
            ->cleanedFor($older->name);

        if ($names->diff($older->alternativeNames)->isEmpty()) {
            return;
        }

        try {
            $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
                changeRequestId: Uuid::uuid7()->toString(),
                puzzleId: $olderPuzzleId,
                reporterId: $playerId,
                proposedName: $older->name,
                proposedBrand: $older->manufacturerId,
                proposedPiecesCount: $older->piecesCount,
                proposedEans: EanList::fromStored($older->ean),
                proposedBrandCodes: BrandCodeList::fromStored($older->identificationNumber),
                proposedPhoto: null,
                originalAlternativeNames: $older->alternativeNames,
                originalNameLanguage: $older->nameLanguage,
                proposedAlternativeNames: $names,
                proposedNameLanguage: $older->nameLanguage,
            ));
        } catch (SuggestionWaitsAlready | TooManyWaitingSuggestions) {
            // The merge keeps the name in its history
        } catch (Throwable $e) {
            $this->logger->warning('The name of a joined puzzle could not be suggested for the older one', ['exception' => $e, 'puzzleId' => $olderPuzzleId]);
        }
    }
}
