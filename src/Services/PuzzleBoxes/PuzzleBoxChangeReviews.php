<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use SpeedPuzzling\Web\Entity\PuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Query\GetModerationItemDecision;
use SpeedPuzzling\Web\Query\GetPuzzleBoxChanges;
use SpeedPuzzling\Web\Query\GetPuzzleBoxForEditing;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Repository\PuzzleBoxChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Results\PuzzleBoxChangeReview;
use SpeedPuzzling\Web\Results\PuzzleBoxOtherChange;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleBoxState;
use SpeedPuzzling\Web\Value\PuzzleBoxWentIn;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNameLanguageChoices;

/**
 * Prepares the review of a suggested change of a box. It reads the entities, not SQL of its own: what is still news to the
 * box is PuzzleBoxProposal::leftFor()'s rule here as in the decision.
 */
readonly final class PuzzleBoxChangeReviews
{
    public function __construct(
        private GetPuzzleBoxChanges $getPuzzleBoxChanges,
        private PuzzleBoxChangeRequestRepository $repository,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxChangeRequests $changeRequests,
        private GetPuzzleBoxForEditing $getPuzzleBoxForEditing,
        private GetPuzzleOverview $getPuzzleOverview,
        private GetModerationItemDecision $getModerationItemDecision,
    ) {
    }

    /**
     * @throws PuzzleBoxChangeRequestNotFound Also while a puzzle of the box or of the suggestion is secret
     */
    public function of(string $changeRequestId): PuzzleBoxChangeReview
    {
        if ($this->getPuzzleBoxChanges->isShown($changeRequestId) === false) {
            throw new PuzzleBoxChangeRequestNotFound();
        }

        $request = $this->repository->get($changeRequestId);
        $box = $this->puzzleBoxRepository->find($request->puzzleBoxId->toString());

        if ($box === null || $request->isPending() === false) {
            return $this->decided($request, $box !== null);
        }

        $boxId = $box->id->toString();
        $shown = $this->getPuzzleBoxChanges->shownPendingOf($boxId);
        $waiting = [$request, ...array_values(array_filter(
            $this->repository->pendingOf($box->id),
            static fn (PuzzleBoxChangeRequest $other): bool => $other !== $request && in_array($other->id->toString(), $shown, true),
        ))];
        $state = PuzzleBoxState::of($box, $this->puzzleBoxRepository->itemsOf($box));
        $proposals = array_map(static fn (PuzzleBoxProposal $proposal): PuzzleBoxProposal => $proposal->leftFor($state), $this->changeRequests->proposalsOf($waiting));
        $puzzles = $this->puzzlesOf($proposals);
        $asItIs = $this->getPuzzleBoxForEditing->box($boxId);
        $others = [];

        foreach (array_slice($waiting, 1) as $index => $other) {
            $proposal = $proposals[$index + 1];

            if ($proposal->isEmpty() === false) {
                $others[] = new PuzzleBoxOtherChange(
                    id: $other->id->toString(),
                    submittedAt: $other->submittedAt,
                    who: $request->reporter !== null && $other->isFrom($request->reporter) ? 'The same player also suggests' : 'Another player suggests',
                    names: self::nameLines($proposal, $state->names),
                    puzzlesCount: $proposal->puzzlesCount,
                    lines: self::lines($proposal, $state->names, $puzzles),
                );
            }
        }

        return new PuzzleBoxChangeReview(
            id: $request->id->toString(),
            status: $request->status,
            submittedAt: $request->submittedAt,
            boxId: $boxId,
            boxName: $box->name,
            boxExists: true,
            reporterId: $request->reporter?->id->toString(),
            reporterName: $request->reporter?->name,
            reporterCode: $request->reporter?->code,
            proposal: $proposals[0],
            namesBefore: $state->names,
            nameChanges: self::nameChanges($proposals[0], $state->names),
            lines: self::lines($proposals[0], $state->names, $puzzles),
            box: $asItIs,
            filledIn: $this->getPuzzleBoxForEditing->filledIn($asItIs, $proposals[0]),
            others: $others,
            splitAt: $this->getPuzzleBoxChanges->splitSince($boxId, $request->submittedAt),
        );
    }

    private function decided(PuzzleBoxChangeRequest $request, bool $boxExists): PuzzleBoxChangeReview
    {
        $proposal = $this->changeRequests->proposalsOf([$request])[0];
        $names = $request->originalNames();
        $wentIn = $request->wentIn();

        return new PuzzleBoxChangeReview(
            id: $request->id->toString(),
            status: $request->status,
            submittedAt: $request->submittedAt,
            boxId: $request->puzzleBoxId->toString(),
            boxName: $request->boxName,
            boxExists: $boxExists,
            reporterId: $request->reporter?->id->toString(),
            reporterName: $request->reporter?->name,
            reporterCode: $request->reporter?->code,
            proposal: $proposal,
            namesBefore: $names,
            nameChanges: self::nameChanges($proposal, $names),
            lines: self::lines($proposal, $names, $this->puzzlesOf([$proposal])),
            wentInLines: $wentIn !== null ? $this->wentInLines($wentIn) : [],
            decidedAt: $request->decidedAt,
            // Nobody decided one that waits or closed by itself: not a statement more for them
            decidedBy: $request->decidedAt !== null && $request->outdatedReason === null
                ? $this->getModerationItemDecision->of(EscalationSubject::PuzzleBoxChange, $request->id->toString(), false)?->deciderLabel()
                : null,
            rejectionReason: $request->rejectionReason,
            outdatedReason: $request->outdatedReason,
            approvedWithChanges: $wentIn !== null && $wentIn->withChanges,
        );
    }

    /**
     * @param list<PuzzleBoxProposal> $proposals
     * @return array<string, PuzzleOverview>
     */
    private function puzzlesOf(array $proposals): array
    {
        return $this->getPuzzleOverview->byIds(array_values(array_unique(array_merge([], ...array_map(static fn (PuzzleBoxProposal $proposal): array => $proposal->puzzleIds(), $proposals)))));
    }

    /**
     * @return list<array{kind: 'main_title'|'main_title_language'|'added'|'changed'|'removed', before: null|string, after: null|string}>
     */
    private static function nameChanges(PuzzleBoxProposal $proposal, PuzzleBoxNames $names): array
    {
        $changes = [];

        if ($proposal->name !== null) {
            $changes[] = ['kind' => 'main_title', 'before' => $names->name, 'after' => $proposal->name];
        }

        if ($proposal->changesLanguage) {
            $changes[] = ['kind' => 'main_title_language', 'before' => self::language($names->language), 'after' => self::language($proposal->language)];
        }

        foreach ($proposal->otherNames->added as $added) {
            $changes[] = ['kind' => 'added', 'before' => null, 'after' => self::shown($added)];
        }

        foreach ($proposal->otherNames->changed as $changed) {
            $changes[] = ['kind' => 'changed', 'before' => self::shown($changed['from']), 'after' => self::shown($changed['to'])];
        }

        foreach ($proposal->otherNames->removed as $removed) {
            $changes[] = ['kind' => 'removed', 'before' => self::shown($removed), 'after' => null];
        }

        return $changes;
    }

    /**
     * @return list<string>
     */
    private static function nameLines(PuzzleBoxProposal $proposal, PuzzleBoxNames $names): array
    {
        return array_map(static fn (array $change): string => match ($change['kind']) {
            'main_title' => $change['after'] . ' (main title)',
            'main_title_language' => 'Main title language: ' . ($change['after'] ?? 'English, or not known'),
            'added' => '+ ' . $change['after'],
            'changed' => $change['before'] . ' → ' . $change['after'],
            'removed' => '− ' . $change['before'],
        }, self::nameChanges($proposal, $names));
    }

    /**
     * @param array<string, PuzzleOverview> $puzzles
     * @return list<string>
     */
    private static function lines(PuzzleBoxProposal $proposal, PuzzleBoxNames $names, array $puzzles): array
    {
        return [
            ...self::nameLines($proposal, $names),
            ...self::countLine($proposal->puzzlesCount),
            ...self::puzzleLines($proposal->toAdd, $proposal->toRemove, $puzzles),
        ];
    }

    /**
     * @return list<string>
     */
    private function wentInLines(PuzzleBoxWentIn $wentIn): array
    {
        $puzzleIds = [...array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $wentIn->added), ...$wentIn->removed];

        return [
            ...($wentIn->name !== null ? [$wentIn->name . ' (main title)'] : []),
            ...($wentIn->otherNames !== null ? ['Other names: ' . (implode(', ', array_map(self::shown(...), $wentIn->otherNames->all())) ?: 'none')] : []),
            ...self::countLine($wentIn->puzzlesCount),
            ...self::puzzleLines($wentIn->added, $wentIn->removed, $this->getPuzzleOverview->byIds($puzzleIds)),
        ];
    }

    /**
     * @return list<string>
     */
    private static function countLine(null|int $puzzlesCount): array
    {
        return $puzzlesCount !== null ? [$puzzlesCount . ($puzzlesCount === 1 ? ' puzzle inside' : ' puzzles inside')] : [];
    }

    /**
     * @param list<PuzzleBoxPlace> $added
     * @param list<string> $removed
     * @param array<string, PuzzleOverview> $puzzles
     * @return list<string>
     */
    private static function puzzleLines(array $added, array $removed, array $puzzles): array
    {
        $name = static fn (string $puzzleId): string => ($puzzles[$puzzleId] ?? null)->puzzleName ?? 'a puzzle that is gone';

        return [
            ...array_map(static fn (PuzzleBoxPlace $place): string => '+ ' . $name($place->puzzleId) . ($place->label !== null ? ' (' . $place->label . ')' : ''), $added),
            ...array_map(static fn (string $puzzleId): string => '− ' . $name($puzzleId), $removed),
        ];
    }

    private static function shown(PuzzleName $name): string
    {
        $language = self::language($name->language);

        return $language !== null ? $name->name . ' (' . $language . ')' : $name->name;
    }

    private static function language(null|string $tag): null|string
    {
        return $tag !== null ? PuzzleNameLanguageChoices::label($tag, 'en') : null;
    }
}
