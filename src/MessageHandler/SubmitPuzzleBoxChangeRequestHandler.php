<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeSaysNothingNew;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeWaitsAlready;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingPuzzleBoxChanges;
use SpeedPuzzling\Web\Message\SubmitPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxContents;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxSuggestions;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleBoxState;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Files only what is news: the rest the box has already, or it waits for a moderator already. A number smaller than the
 * puzzles listed is not refused - the box may hold a secret one the player must not learn about, and a moderator decides.
 */
#[AsMessageHandler]
readonly final class SubmitPuzzleBoxChangeRequestHandler
{
    public function __construct(
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzleBoxChangeRequestRepository $changeRequestRepository,
        private PuzzleBoxChangeRequests $changeRequests,
        private PuzzleBoxSuggestions $suggestions,
        private PuzzleBoxContents $contents,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return PuzzleBoxProposal What waits for a moderator already, so it was left out - the rest is filed
     *
     * @throws PuzzleBoxNotFound
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleIsStillSecret
     * @throws InvalidPuzzleBox
     * @throws PuzzleBoxChangeSaysNothingNew
     * @throws PuzzleBoxChangeWaitsAlready
     * @throws TooManyWaitingPuzzleBoxChanges
     */
    public function __invoke(SubmitPuzzleBoxChangeRequest $message): PuzzleBoxProposal
    {
        $box = $this->puzzleBoxRepository->get($message->boxId);
        $player = $this->playerRepository->get($message->playerId);
        $names = $this->checkedNames($message->names);
        $shownNames = $message->shownNames ?? PuzzleBoxNames::of($box);
        $inBox = array_map(strtolower(...), $this->puzzleBoxRepository->puzzleIdsOf($box));
        $secretInBox = $this->isPuzzleKeptSecret->among($inBox);

        if ($message->puzzlesCount !== null) {
            PuzzleBoxContents::checkNumber($message->puzzlesCount);
        }

        $suggested = PuzzleBoxProposal::of(
            name: $names?->name,
            otherNames: $names?->others,
            language: $names?->language,
            original: $shownNames,
            puzzlesCount: $message->puzzlesCount,
            toAdd: $this->checkedPuzzles($message->puzzlesToAdd, $message->playerId),
            // A secret one gets the answer of any puzzle that is not in the box: none
            toRemove: array_values(array_diff(array_intersect(array_unique(array_map(strtolower(...), $message->puzzlesToRemove)), $inBox), $secretInBox)),
        );

        $state = PuzzleBoxState::of($box, $this->puzzleBoxRepository->itemsOf($box));
        $news = $suggested->leftFor($secretInBox === [] ? $state : $state->withoutNumber());

        if ($news->isEmpty()) {
            throw new PuzzleBoxChangeSaysNothingNew();
        }

        $toFile = $news
            ->notAmong($this->changeRequests->proposalsOf($this->changeRequestRepository->pendingOf($box->id)))
            ->withoutAdding($this->suggestions->waitingTogether(
                array_map(static fn (PuzzleBoxPlace $place): string => strtolower($place->puzzleId), $news->toAdd),
                // "This waits already" would tell that somebody put it together with one that is secret
                array_values(array_diff($inBox, $secretInBox)),
            ));

        // Before the limit: who sends what waits already has nothing to wait for
        if ($toFile->isEmpty()) {
            throw new PuzzleBoxChangeWaitsAlready($news);
        }

        if ($this->changeRequests->hasRoomFor($player, $box) === false) {
            throw new TooManyWaitingPuzzleBoxChanges();
        }

        $this->changeRequestRepository->save(new PuzzleBoxChangeRequest(
            id: $message->changeRequestId,
            submittedAt: $this->clock->now(),
            puzzleBoxId: $box->id,
            boxName: $box->name,
            reporter: $player,
            originalNames: $shownNames,
            originalPuzzlesCount: $box->puzzlesCount,
            // The names are filed as one, also when the box has one of them by now
            proposedName: $toFile->changesNames() ? $suggested->name : null,
            proposedAlternativeNames: $toFile->changesNames() && $suggested->changesOtherNames() ? $names?->others : null,
            proposedNameLanguage: $toFile->changesNames() && $suggested->changesOtherNames() ? $names?->language : null,
            proposedPuzzlesCount: $toFile->puzzlesCount,
            puzzlesToAdd: $toFile->toAdd,
            puzzlesToRemove: $toFile->toRemove,
        ));

        return $news->without($toFile);
    }

    /**
     * @throws InvalidPuzzleBox
     */
    private function checkedNames(null|PuzzleBoxNames $names): null|PuzzleBoxNames
    {
        if ($names === null) {
            return null;
        }

        $name = $this->contents->checkedName($names->name);
        $others = $names->others->cleanedFor($name);
        PuzzleBoxContents::checkOtherNames($others);

        return new PuzzleBoxNames($name, $names->language, $others);
    }

    /**
     * Whoever may not see a secret puzzle does not learn it exists (404), its organisers wait for the reveal (409) - like
     * SuggestPuzzleBoxHandler.
     *
     * @param list<PuzzleBoxPlace> $places
     * @return list<PuzzleBoxPlace> Each puzzle once
     *
     * @throws InvalidPuzzleBox
     * @throws PuzzleNotFound
     * @throws PuzzleIsStillSecret
     */
    private function checkedPuzzles(array $places, string $playerId): array
    {
        if (count($places) > PuzzleBox::MAX_PUZZLES) {
            throw new InvalidPuzzleBox(sprintf('A box holds 2 to %d puzzles.', PuzzleBox::MAX_PUZZLES));
        }

        PuzzleBoxContents::checkLabels($places);
        $checked = [];

        foreach ($places as $place) {
            $puzzleId = strtolower($place->puzzleId);

            if (isset($checked[$puzzleId])) {
                continue;
            }

            $this->puzzleRepository->get($puzzleId);
            $this->secretPuzzleAccess->assertUsableBy($puzzleId, $playerId, alsoWhileImageHidden: true);

            if ($this->isPuzzleKeptSecret->byId($puzzleId)) {
                throw new PuzzleIsStillSecret($puzzleId);
            }

            // "All of them as one picture" is a moderator's to say
            $checked[$puzzleId] = new PuzzleBoxPlace($puzzleId, $place->label);
        }

        return array_values($checked);
    }
}
