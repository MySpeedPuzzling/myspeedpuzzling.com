<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormData;

use SpeedPuzzling\Web\FormData\CompetitionRoundFormData;
use SpeedPuzzling\Web\FormData\EventWizardPuzzleFormData;
use SpeedPuzzling\Web\FormData\EventWizardScheduleRowFormData;
use SpeedPuzzling\Web\FormData\EventWizardStageFormData;
use SpeedPuzzling\Web\FormData\EventWizardStructureFormData;
use SpeedPuzzling\Web\FormData\OnlineEveningRoundFormData;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStructureTemplate;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A team's size out of range is refused with the same words on every form of a round: they say what the number is
 */
final class TeamSizeRefusalTest extends KernelTestCase
{
    public function testEveryFormOfARoundSaysWhatTheNumberIs(): void
    {
        $evening = new OnlineEveningRoundFormData();
        $evening->category = RoundCategory::Team;
        $evening->teamSize = 99;

        $structure = new EventWizardStructureFormData();
        $structure->template = EventWizardStructureTemplate::EveryRoundCounts;
        $structure->teamsRounds = 1;
        $structure->teamSize = 99;

        $challenges = new EventWizardStructureFormData();
        $challenges->template = EventWizardStructureTemplate::Challenges;
        $challenges->blocks[0] = new EventWizardStageFormData(roundsCount: 1, category: RoundCategory::Team, teamSize: 99, minutesLimit: 60, challenges: 1);

        $forms = [
            'round' => new CompetitionRoundFormData(name: 'Teams', minutesLimit: 60, category: RoundCategory::Team, teamSize: 99),
            'wizard, one round' => new EventWizardPuzzleFormData(category: RoundCategory::Team, teamSize: 99),
            'wizard, stage' => new EventWizardStageFormData(name: 'Teams', roundsCount: 1, category: RoundCategory::Team, teamSize: 99, minutesLimit: 60),
            'wizard, start times' => new EventWizardScheduleRowFormData(name: 'Teams', start: '2027-03-05T09:00', category: RoundCategory::Team, teamSize: 99, minutesLimit: 60),
            'wizard, every round counts' => $structure,
            'wizard, challenges' => $challenges,
            'online evening' => $evening,
        ];

        self::bootKernel();
        $validator = self::getContainer()->get(ValidatorInterface::class);

        foreach ($forms as $form => $data) {
            $messages = [];

            foreach ($validator->validate($data) as $violation) {
                if (str_ends_with($violation->getPropertyPath(), 'teamSize')) {
                    $messages[] = (string) $violation->getMessage();
                }
            }

            self::assertSame(['Enter how many people are in a team: 2 to 20.'], $messages, $form);
        }
    }
}
