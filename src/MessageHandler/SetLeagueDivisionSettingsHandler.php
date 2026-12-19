<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\SetLeagueDivisionSettings;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionsFromSwitch;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesValidator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetLeagueDivisionSettingsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueRulesValidator $leagueRulesValidator,
        private LeagueDivisionsFromSwitch $leagueDivisionsFromSwitch,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueLinkRefused TEAMS_IN_SEVERAL_DIVISIONS
     * @throws InvalidLeagueRules
     */
    public function __invoke(SetLeagueDivisionSettings $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $rules = $this->leagueRulesValidator->validate($league->rules()->withDivisionSettings($message->divisionsFrom, $message->divisionTables));
        $this->leagueDivisionsFromSwitch->beforeChange($league, $rules);
        $league->changeRules($rules);
    }
}
