<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\EventWizard;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\FormData\EventWizardStageFormData;
use SpeedPuzzling\Web\FormData\EventWizardStructureFormData;
use SpeedPuzzling\Web\Results\EventWizardPlannedRound;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardStructurePlanner;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStructureTemplate;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Contracts\Translation\TranslatorTrait;

/**
 * The Structure step's templates (W5): names, order and categories - never a start (the organiser types every round's,
 * Jan 2026-11-17).
 */
final class EventWizardStructurePlannerTest extends TestCase
{
    public function testQualificationLettersTheFirstStageAndNumbersTheNextOnes(): void
    {
        $data = new EventWizardStructureFormData();
        $data->stages[0] = new EventWizardStageFormData('Group', 4, RoundCategory::Solo, null, 90, 10);
        $data->stages[1] = new EventWizardStageFormData('Semifinal', 2, RoundCategory::Solo, null, 90, 15);
        $data->stages[2] = new EventWizardStageFormData('Final', 1, RoundCategory::Solo, null, 120);
        // A spare row without a name is not used
        $data->stages[3] = new EventWizardStageFormData('', 3);

        $rounds = self::planner()->plan($data);

        self::assertSame(['Group A', 'Group B', 'Group C', 'Group D', 'Semifinal 1', 'Semifinal 2', 'Final'], self::names($rounds));
        self::assertSame([0, 0, 0, 0, 1, 1, 2], array_map(static fn (EventWizardPlannedRound $round): null|int => $round->stage, $rounds));
        self::assertSame(120, $rounds[6]->minutesLimit);
    }

    /**
     * RoundNames: a stage keeps the mark of our name only as the form suggested it
     */
    public function testOnlyTheSuggestedNamesAreMarkedAsOurs(): void
    {
        $data = new EventWizardStructureFormData();
        $data->stages[0] = new EventWizardStageFormData('event_wizard.structure.default_group', 2, RoundCategory::Solo, null, 90, 10);
        $data->stages[1] = new EventWizardStageFormData('Knockout', 1, RoundCategory::Solo, null, 90);
        $data->stages[2] = new EventWizardStageFormData('event_wizard.structure.default_final', 1, RoundCategory::Solo, null, 120);

        self::assertEquals(
            [GeneratedRoundName::stage(0, 1), GeneratedRoundName::stage(0, 2), null, GeneratedRoundName::stage(2)],
            array_map(static fn (EventWizardPlannedRound $round): null|GeneratedRoundName => $round->generatedName, self::planner()->plan($data)),
        );
    }

    public function testEveryRoundCountsInterleavesOrGoesCategoryByCategory(): void
    {
        $data = new EventWizardStructureFormData();
        $data->template = EventWizardStructureTemplate::EveryRoundCounts;
        $data->soloRounds = 2;
        $data->pairsRounds = 1;
        $data->teamsRounds = 2;
        $data->teamSize = 4;
        $data->teamsMinutes = 45;

        $interleaved = self::planner()->plan($data);
        self::assertSame(['Solo 1', 'Pairs 1', 'Teams 1', 'Solo 2', 'Teams 2'], self::names($interleaved));
        self::assertSame(RoundCategory::Team, $interleaved[2]->category);
        self::assertSame(4, $interleaved[2]->teamSize);
        self::assertSame(45, $interleaved[2]->minutesLimit);
        self::assertNull($interleaved[0]->teamSize);
        self::assertNull($interleaved[0]->stage);

        $data->interleaved = false;
        self::assertSame(['Solo 1', 'Solo 2', 'Pairs 1', 'Teams 1', 'Teams 2'], self::names(self::planner()->plan($data)));
    }

    public function testManyRoundsAreAlwaysGenerated(): void
    {
        // No day to fit into any more: 40 rounds are 40 rounds, each started when the organiser says
        $data = new EventWizardStructureFormData();
        $data->template = EventWizardStructureTemplate::EveryRoundCounts;
        $data->soloRounds = 26;
        $data->pairsRounds = 14;
        $data->teamsRounds = 0;

        self::assertCount(40, self::planner()->plan($data));
    }

    /**
     * spws-wizard.md: rows of challenges - numbered per category in row order, a round of several solves them back to
     * back; spare rows (no challenges chosen) are not used
     */
    public function testChallengesNumberEachCategoryAndNameTheBlocks(): void
    {
        $data = new EventWizardStructureFormData();
        $data->template = EventWizardStructureTemplate::Challenges;
        $data->blocks[0] = new EventWizardStageFormData(null, 2, RoundCategory::Duo, null, 90, challenges: 2);
        $data->blocks[1] = new EventWizardStageFormData(null, 1, RoundCategory::Solo, null, 75, challenges: 1);
        $data->blocks[2] = new EventWizardStageFormData(null, 1, RoundCategory::Duo, null, 60, challenges: 1);
        $data->blocks[3] = new EventWizardStageFormData(null, 1, RoundCategory::Team, null, 150, challenges: 3);
        $data->blocks[4] = new EventWizardStageFormData(null, 3, RoundCategory::Solo, null, 75);

        $rounds = self::planner()->plan($data);

        self::assertSame(['Pairs - Challenges 1 + 2', 'Pairs - Challenges 3 + 4', 'Solo - Challenge 1', 'Pairs - Challenge 5', 'Teams - Challenges 1 + 2 + 3'], self::names($rounds));
        self::assertSame([[1, 2], [3, 4], [1], [5], [1, 2, 3]], array_map(static fn (EventWizardPlannedRound $round): array => $round->challengeNumbers, $rounds));
        self::assertSame([90, 90, 75, 60, 150], array_map(static fn (EventWizardPlannedRound $round): int => $round->minutesLimit, $rounds));
        self::assertSame(4, $rounds[4]->teamSize);
        self::assertNull($rounds[0]->teamSize);
    }

    public function testNotSureYetGeneratesNoRound(): void
    {
        $data = new EventWizardStructureFormData();
        $data->template = EventWizardStructureTemplate::Empty;

        self::assertSame([], self::planner()->plan($data));
    }

    /**
     * @param list<EventWizardPlannedRound> $rounds
     * @return list<string>
     */
    private static function names(array $rounds): array
    {
        return array_map(static fn (EventWizardPlannedRound $round): string => $round->name, $rounds);
    }

    private static function planner(): EventWizardStructurePlanner
    {
        $translator = new class () implements TranslatorInterface {
            use TranslatorTrait;

            /**
             * @param array<string, mixed> $parameters
             */
            public function trans(null|string $id, array $parameters = [], null|string $domain = null, null|string $locale = null): string
            {
                return match ($id) {
                    'event_wizard.round_name.solo' => 'Solo',
                    'event_wizard.round_name.duo' => 'Pairs',
                    'event_wizard.round_name.team' => 'Teams',
                    'event_wizard.structure.challenges.round_name_one' => strtr('%category% - Challenge %numbers%', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : "", $parameters)),
                    'event_wizard.structure.challenges.round_name_block' => strtr('%category% - Challenges %numbers%', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : "", $parameters)),
                    default => (string) $id,
                };
            }
        };

        return new EventWizardStructurePlanner(new EventWizardDefaults($translator), new RoundNames($translator));
    }
}
