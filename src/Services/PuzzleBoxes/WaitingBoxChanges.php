<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleBoxChanges;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Results\BoxChangesWaiting;
use SpeedPuzzling\Web\Results\OwnWaitingBoxChange;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNameLanguageChoices;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What waits for a box in the player's words (docs/features/multi-box/README.md "part 8"). What somebody else suggested is
 * told only while nothing about the box is secret. The viewer's own is always there - one that vanished would tell that a
 * puzzle became secret - but a puzzle that is secret by now has no name in it.
 */
readonly final class WaitingBoxChanges
{
    public const string NAMES = 'names';
    public const string COUNT = 'count';
    public const string PUZZLES = 'puzzles';
    public const array PLACES = [self::NAMES, self::COUNT, self::PUZZLES];

    public function __construct(
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PlayerRepository $playerRepository,
        private PuzzleBoxChangeRequestRepository $changeRequestRepository,
        private PuzzleBoxChangeRequests $changeRequests,
        private GetPuzzleBoxChanges $getPuzzleBoxChanges,
        private GetPuzzleOverview $getPuzzleOverview,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleBoxNotFound
     * @throws PlayerNotFound
     */
    public function of(string $boxId, string $playerId): BoxChangesWaiting
    {
        $box = $this->puzzleBoxRepository->get($boxId);
        $player = $this->playerRepository->get($playerId);
        $pending = $this->changeRequestRepository->pendingOf($box->id);

        if ($pending === []) {
            return new BoxChangesWaiting([], [], [], [], true);
        }

        $shown = array_fill_keys(array_map(strtolower(...), $this->getPuzzleBoxChanges->shownPendingOf($boxId)), true);
        $told = array_values(array_filter(
            $pending,
            static fn (PuzzleBoxChangeRequest $request): bool => $request->isFrom($player) || isset($shown[strtolower($request->id->toString())]),
        ));
        $proposals = $this->changeRequests->proposalsOf($told);
        $puzzles = $this->puzzlesOf($proposals);
        $others = [];
        $own = [];
        $toAdd = [];
        $toRemove = [];

        foreach ($proposals as $index => $proposal) {
            $words = $this->words($proposal, $puzzles);

            foreach ($proposal->toAdd as $place) {
                $toAdd[] = $place->puzzleId;
            }

            $toRemove = [...$toRemove, ...$proposal->toRemove];

            if ($told[$index]->isFrom($player)) {
                $own[] = $this->own($told[$index], $proposal, $words, $puzzles);

                continue;
            }

            foreach ($words as $place => $values) {
                $others[$place] = [...$others[$place] ?? [], ...$values];
            }
        }

        return new BoxChangesWaiting(
            // Two people may have suggested the same number next to something else - read once
            array_map(static fn (array $values): string => implode(', ', array_unique($values)), $others),
            $own,
            array_values(array_intersect_key($puzzles, array_flip($toAdd))),
            array_values(array_unique($toRemove)),
            $this->changeRequests->hasRoomFor($player, $box),
        );
    }

    /**
     * All of a suggestion in one line - "5 puzzles inside, Midnight Garden".
     */
    public function line(PuzzleBoxProposal $proposal): string
    {
        return $this->joined($proposal, $this->words($proposal, $this->puzzlesOf([$proposal])));
    }

    /**
     * The secret ones left out.
     *
     * @param list<PuzzleBoxProposal> $proposals
     * @return array<string, PuzzleOverview>
     */
    private function puzzlesOf(array $proposals): array
    {
        $ids = array_values(array_unique(array_merge([], ...array_map(static fn (PuzzleBoxProposal $proposal): array => $proposal->puzzleIds(), $proposals))));
        $now = $this->clock->now();

        return $ids === [] ? [] : array_filter(
            $this->getPuzzleOverview->byIds($ids),
            static fn (PuzzleOverview $puzzle): bool => $puzzle->hideUntil <= $now && $puzzle->hideImageUntil <= $now,
        );
    }

    /**
     * @param array<string, list<string>> $words
     * @param array<string, PuzzleOverview> $puzzles
     */
    private function own(PuzzleBoxChangeRequest $request, PuzzleBoxProposal $proposal, array $words, array $puzzles): OwnWaitingBoxChange
    {
        $added = array_map(
            fn (PuzzleBoxPlace $place): string => $this->translator->trans('puzzle_box.suggest.belongs_in_line', ['%value%' => $this->puzzle($place->puzzleId, $place->label, $puzzles)]),
            $proposal->toAdd,
        );

        return new OwnWaitingBoxChange(
            $request->id->toString(),
            array_map(static fn (array $values): string => implode(', ', $values), $words),
            mb_ucfirst(implode(', ', [...$words[self::NAMES] ?? [], ...$this->count($proposal), ...$added, ...$this->removed($proposal, $puzzles)])),
            array_sum(array_map(count(...), $words)) > 1 ? $this->joined($proposal, $words) : null,
        );
    }

    /**
     * @param array<string, list<string>> $words
     */
    private function joined(PuzzleBoxProposal $proposal, array $words): string
    {
        return implode(', ', [...$words[self::NAMES] ?? [], ...$this->count($proposal), ...$words[self::PUZZLES] ?? []]);
    }

    /**
     * By the part of the window it stands under, only parts with something in them.
     *
     * @param array<string, PuzzleOverview> $puzzles
     * @return array<string, list<string>>
     */
    private function words(PuzzleBoxProposal $proposal, array $puzzles): array
    {
        return array_filter([
            self::NAMES => $this->names($proposal),
            self::COUNT => $proposal->puzzlesCount !== null ? [(string) $proposal->puzzlesCount] : [],
            self::PUZZLES => [
                ...array_map(fn (PuzzleBoxPlace $place): string => $this->puzzle($place->puzzleId, $place->label, $puzzles), $proposal->toAdd),
                ...$this->removed($proposal, $puzzles),
            ],
        ]);
    }

    /**
     * @return list<string>
     */
    private function names(PuzzleBoxProposal $proposal): array
    {
        $words = [];

        if ($proposal->name !== null) {
            $words[] = $this->translator->trans('puzzle_report.waiting.main_title', ['%value%' => $proposal->name]);
        }

        if ($proposal->changesLanguage) {
            $words[] = $this->translator->trans('puzzle_report.waiting.main_title_language', ['%value%' => $proposal->language !== null
                ? $this->language($proposal->language)
                : $this->translator->trans('puzzle_names.main_title_language_not_set')]);
        }

        foreach ($proposal->otherNames->added as $name) {
            $words[] = $this->name($name);
        }

        foreach ($proposal->otherNames->changed as $change) {
            $words[] = $this->translator->trans('puzzle_report.waiting.instead_of', ['%new%' => $this->name($change['to']), '%old%' => $this->name($change['from'])]);
        }

        foreach ($proposal->otherNames->removed as $name) {
            $words[] = $this->translator->trans('puzzle_report.waiting.remove', ['%value%' => $this->name($name)]);
        }

        return $words;
    }

    /**
     * @return list<string>
     */
    private function count(PuzzleBoxProposal $proposal): array
    {
        return $proposal->puzzlesCount !== null ? [$this->translator->trans('puzzle_box.suggest.inside', ['%count%' => $proposal->puzzlesCount])] : [];
    }

    /**
     * @param array<string, PuzzleOverview> $puzzles
     * @return list<string>
     */
    private function removed(PuzzleBoxProposal $proposal, array $puzzles): array
    {
        return array_map(
            fn (string $puzzleId): string => $this->translator->trans('puzzle_report.waiting.remove', ['%value%' => $this->puzzle($puzzleId, null, $puzzles)]),
            $proposal->toRemove,
        );
    }

    /**
     * @param array<string, PuzzleOverview> $puzzles
     */
    private function puzzle(string $puzzleId, null|string $label, array $puzzles): string
    {
        $name = ($puzzles[$puzzleId] ?? null)->puzzleName ?? $this->translator->trans('puzzle_box.suggest.a_puzzle');

        return $label !== null ? $name . ' (' . $label . ')' : $name;
    }

    private function name(PuzzleName $name): string
    {
        return $name->language !== null ? $name->name . ' (' . $this->language($name->language) . ')' : $name->name;
    }

    private function language(string $tag): string
    {
        return PuzzleNameLanguageChoices::label($tag, $this->translator->getLocale());
    }
}
