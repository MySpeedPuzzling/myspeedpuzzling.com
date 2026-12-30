<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxSuggestion;
use SpeedPuzzling\Web\Message\DetectPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Query\GetCurrentPuzzleIds;
use SpeedPuzzling\Web\Query\GetPuzzleBoxAnswers;
use SpeedPuzzling\Web\Query\GetPuzzleBoxCandidates;
use SpeedPuzzling\Web\Repository\PuzzleBoxSuggestionRepository;
use SpeedPuzzling\Web\Results\PuzzleBoxCandidate;
use SpeedPuzzling\Web\Results\PuzzleBoxDetectionSummary;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxSuggestions;
use SpeedPuzzling\Web\Value\MergeRequestPuzzles;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DetectPuzzleBoxSuggestionsHandler
{
    public function __construct(
        private GetPuzzleBoxCandidates $getPuzzleBoxCandidates,
        private GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
        private GetCurrentPuzzleIds $getCurrentPuzzleIds,
        private PuzzleBoxSuggestionRepository $repository,
        private PuzzleBoxSuggestions $suggestions,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DetectPuzzleBoxSuggestions $message): PuzzleBoxDetectionSummary
    {
        $closed = 0;

        foreach ($this->repository->pending() as $card) {
            $puzzleIds = $this->suggestions->currentPuzzleIds($card);

            $answer = $this->answerMeanwhile($puzzleIds);

            if ($answer !== null) {
                $card->close($this->clock->now());
                $this->suggestions->tellWhoSuggested($card, $answer);
                $closed++;
            }
        }

        $pending = array_values(array_filter($this->repository->pending(), static fn (PuzzleBoxSuggestion $card): bool => $card->isPending()));
        $known = array_map(static fn (PuzzleBoxSuggestion $card): string => $card->id->toString(), $pending);
        $groups = self::joined($this->getPuzzleBoxCandidates->all());
        $answered = $this->answeredGroups();
        $new = 0;

        foreach ($groups as $group) {
            $isOnAnsweredCard = array_any($answered, static fn (array $puzzleIds): bool => array_diff($group->puzzleIds, $puzzleIds) === []);

            if (count($group->puzzleIds) > PuzzleBox::MAX_PUZZLES || $isOnAnsweredCard || $this->isAnswered($group->puzzleIds)) {
                continue;
            }

            $card = $this->suggestions->suggest($group->puzzleIds, $group->source, pending: $pending);
            $new += in_array($card->id->toString(), $known, true) ? 0 : 1;
        }

        return new PuzzleBoxDetectionSummary(count($groups), $new, $closed);
    }

    /**
     * What came of a card nobody answered: the same words as from a moderator when its puzzles got their answer another way.
     *
     * @param list<string> $puzzleIds
     */
    private function answerMeanwhile(array $puzzleIds): null|NotificationType
    {
        return match (true) {
            count($puzzleIds) < 2 => NotificationType::PuzzleBoxSuggestionClosed,
            $this->getPuzzleBoxAnswers->boxOfAll($puzzleIds) !== null => NotificationType::PuzzleBoxSuggestionConfirmed,
            $this->getPuzzleBoxAnswers->areSeparate($puzzleIds) => NotificationType::PuzzleBoxSuggestionSeparate,
            default => null,
        };
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function isAnswered(array $puzzleIds): bool
    {
        return $this->getPuzzleBoxAnswers->boxOfAll($puzzleIds) !== null || $this->getPuzzleBoxAnswers->areSeparate($puzzleIds);
    }

    /**
     * @return list<list<string>> With puzzles merged meanwhile as what they are now
     */
    private function answeredGroups(): array
    {
        $groups = $this->getPuzzleBoxAnswers->answeredGroups();
        $current = $this->getCurrentPuzzleIds->of(array_merge([], ...$groups));

        return array_map(static fn (array $group): array => MergeRequestPuzzles::resolve($group, $current)->currentIds(), $groups);
    }

    /**
     * Barcodes that share a puzzle are one question: a box printed again carries a new barcode.
     *
     * @param list<PuzzleBoxCandidate> $candidates
     * @return list<PuzzleBoxCandidate>
     */
    private static function joined(array $candidates): array
    {
        $groups = [];

        foreach ($candidates as $candidate) {
            $puzzleIds = $candidate->puzzleIds;
            $apart = [];

            foreach ($groups as $group) {
                if (array_intersect($group->puzzleIds, $puzzleIds) === []) {
                    $apart[] = $group;
                } else {
                    $puzzleIds = array_values(array_unique([...$group->puzzleIds, ...$puzzleIds]));
                }
            }

            $groups = [...$apart, new PuzzleBoxCandidate($puzzleIds, $candidate->source)];
        }

        return $groups;
    }
}
