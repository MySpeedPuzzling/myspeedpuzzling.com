<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet;

use SpeedPuzzling\Web\Results\RoundPeople\AddedRoundPerson;
use SpeedPuzzling\Web\Results\RoundPeople\CopiedRoundPeople;
use SpeedPuzzling\Web\Results\RoundPeople\RoundPeopleOfRound;
use SpeedPuzzling\Web\Results\RoundPeople\SkippedRoundPeople;
use SpeedPuzzling\Web\Value\SheetChange;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * CopiedRoundPeople as JSON - one shape for the participants sheet and the internal API. A skip carries its stable
 * `reason` and the organiser's text of it in `message`.
 */
final readonly class CopiedRoundPeopleJson
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function of(CopiedRoundPeople $copied, null|string $locale = null): array
    {
        return [
            'dryRun' => $copied->dryRun,
            'competitionId' => $copied->competitionId,
            'roundId' => $copied->roundId,
            'addedCount' => $copied->addedCount(),
            'skippedCount' => $copied->skippedCount(),
            'rounds' => array_map(fn (RoundPeopleOfRound $round): array => [
                'roundId' => $round->roundId,
                'name' => $round->name,
                'added' => array_map(static fn (AddedRoundPerson $person): array => [
                    'participantId' => $person->participantId,
                    'name' => $person->name,
                    'teamId' => $person->teamId,
                    'team' => $person->teamLabel,
                    'wasInRound' => $person->from === SheetChange::IN,
                    'teamHasResult' => $person->teamHasResult,
                ], $round->added),
                'skipped' => array_map(fn (SkippedRoundPeople $skip): array => [
                    'reason' => $skip->reason->value,
                    'message' => $this->translator->trans(
                        'participants_sheet_server.copy_people.' . $skip->reason->value,
                        ['%other%' => $skip->other ?? ''],
                        null,
                        $locale,
                    ),
                    'team' => $skip->teamLabel,
                    'sourceTeamId' => $skip->sourceTeamId,
                    'teamId' => $skip->targetTeamId,
                    'people' => $skip->people,
                    'other' => $skip->other,
                ], $round->skipped),
            ], $copied->rounds),
        ];
    }
}
