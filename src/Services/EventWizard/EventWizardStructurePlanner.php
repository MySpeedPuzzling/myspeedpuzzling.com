<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard;

use SpeedPuzzling\Web\FormData\EventWizardStructureFormData;
use SpeedPuzzling\Web\Results\EventWizardPlannedRound;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStructureTemplate;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The rounds a Structure template generates (W-creation-wizard-research.md §3.5) - pure, nothing written:
 *
 * - **Names**: a stage of the Qualification template names its rounds after itself - one round keeps the stage's name
 *   ("Final"), several are lettered in the first stage ("Group A", "Group B" - groups) and numbered after it
 *   ("Semifinal 1"); Every round counts names them "Solo 1", "Pairs 1", "Teams 1" (EventWizardDefaults::roundName()).
 * - **Order**: stage by stage; Every round counts interleaved (Solo 1, Pairs 1, Teams 1, Solo 2 …) or category by
 *   category.
 * - **No start times**: every round's day and time are the organiser's (Jan 2026-11-17: "the rounds should always be
 *   scheduled by the organizer") - the Structure step asks for them next to each generated round.
 */
readonly final class EventWizardStructurePlanner
{
    public function __construct(
        private EventWizardDefaults $defaults,
        private RoundNames $roundNames,
    ) {
    }

    /**
     * @return list<EventWizardPlannedRound> in order - empty for "Not sure yet"
     */
    public function plan(EventWizardStructureFormData $data): array
    {
        $rounds = match ($data->template) {
            EventWizardStructureTemplate::Qualification => $this->qualification($data),
            EventWizardStructureTemplate::EveryRoundCounts => $this->everyRoundCounts($data),
            EventWizardStructureTemplate::Challenges => $this->challenges($data),
            EventWizardStructureTemplate::Empty => [],
        };

        return array_map(
            static fn (array $round): EventWizardPlannedRound => new EventWizardPlannedRound(
                name: $round[0],
                category: $round[1],
                teamSize: $round[2],
                minutesLimit: $round[3],
                stage: $round[4],
                challengeNumbers: $round[5],
                generatedName: $round[6],
            ),
            $rounds,
        );
    }

    /**
     * The Challenges template (spws-wizard.md): row by row, each row's rounds; challenges numbered per category in row
     * order, a round of several = "Pairs – Challenges 1 + 2" (solved back to back), of one = "Pairs – Challenge 5".
     *
     * @return list<array{string, RoundCategory, null|int, int, null, list<int>, GeneratedRoundName}>
     */
    private function challenges(EventWizardStructureFormData $data): array
    {
        $rounds = [];
        /** @var array<string, int> $numbered challenges numbered so far, per category */
        $numbered = [];

        foreach ($data->usedBlocks() as $block) {
            $count = $block->challenges ?? 1;

            for ($round = 1; $round <= ($block->roundsCount ?? 1); $round++) {
                $first = ($numbered[$block->category->value] ?? 0) + 1;
                $numbers = range($first, $first + $count - 1);
                $numbered[$block->category->value] = $first + $count - 1;

                $rounds[] = [
                    $this->defaults->challengeRoundName($block->category, $numbers),
                    $block->category,
                    $block->category === RoundCategory::Team ? ($block->teamSize ?? EventWizardDefaults::TEAM_SIZE) : null,
                    $block->minutesLimit ?? EventWizardDefaults::MINUTES_LIMIT,
                    null,
                    $numbers,
                    GeneratedRoundName::challenges($block->category, $numbers),
                ];
            }
        }

        return $rounds;
    }

    /**
     * @return list<array{string, RoundCategory, null|int, int, null|int, list<int>, null|GeneratedRoundName}>
     */
    private function qualification(EventWizardStructureFormData $data): array
    {
        $rounds = [];

        foreach ($data->usedStages() as $stageIndex => $stage) {
            $count = $stage->roundsCount ?? 1;
            $name = trim((string) $stage->name);
            // The name the form suggested, left as it was
            $suggested = GeneratedRoundName::stage($stageIndex);
            $isSuggested = $suggested !== null && $this->roundNames->text($suggested) === $name;

            for ($number = 1; $number <= $count; $number++) {
                $suffix = $stageIndex === 0 ? RoundNames::letter($number) : (string) $number;
                $rounds[] = [
                    $count === 1 ? $name : $name . ' ' . $suffix,
                    $stage->category,
                    $stage->category === RoundCategory::Team ? $stage->teamSize : null,
                    $stage->minutesLimit ?? EventWizardDefaults::MINUTES_LIMIT,
                    $stageIndex,
                    [],
                    $isSuggested ? GeneratedRoundName::stage($stageIndex, $count === 1 ? null : $number) : null,
                ];
            }
        }

        return $rounds;
    }

    /**
     * @return list<array{string, RoundCategory, null|int, int, null|int, list<int>, null|GeneratedRoundName}>
     */
    private function everyRoundCounts(EventWizardStructureFormData $data): array
    {
        $byCategory = [];

        foreach (RoundCategory::cases() as $category) {
            $count = $data->categoryRounds()[$category->value];

            for ($number = 1; $number <= $count; $number++) {
                $byCategory[$category->value][] = [
                    $this->defaults->roundName($category) . ' ' . $number,
                    $category,
                    $category === RoundCategory::Team ? $data->teamSize : null,
                    $data->categoryMinutes($category),
                    null,
                    [],
                    GeneratedRoundName::category($category, $number),
                ];
            }
        }

        if ($data->interleaved === false) {
            return array_merge(...array_values($byCategory));
        }

        $rounds = [];
        $longest = max(array_map(count(...), $byCategory) ?: [0]);

        for ($index = 0; $index < $longest; $index++) {
            foreach ($byCategory as $categoryRounds) {
                if (isset($categoryRounds[$index])) {
                    $rounds[] = $categoryRounds[$index];
                }
            }
        }

        return $rounds;
    }

    /**
     * A, B … Z, then 27, 28 (a stage has at most 26 rounds)
     */
}
