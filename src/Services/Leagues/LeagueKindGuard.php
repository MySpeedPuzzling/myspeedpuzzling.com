<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueOfAnotherKind;
use SpeedPuzzling\Web\Message\AddLeagueEntrant;
use SpeedPuzzling\Web\Message\AddLeagueEntrantsFromEntries;
use SpeedPuzzling\Web\Message\AddLeagueManager;
use SpeedPuzzling\Web\Message\AddLeaguePlanPuzzlesToNights;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Message\AnswerRankingEventPair;
use SpeedPuzzling\Web\Message\AnswerRankingWho;
use SpeedPuzzling\Web\Message\BringBackRankingPerson;
use SpeedPuzzling\Web\Message\ConfirmRankingPerson;
use SpeedPuzzling\Web\Message\ConnectRankingPerson;
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Message\DeleteLeague;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Message\EditLeagueEntrant;
use SpeedPuzzling\Web\Message\EditRanking;
use SpeedPuzzling\Web\Message\ImportLeagueRoster;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Message\KeepRankingPeopleApart;
use SpeedPuzzling\Web\Message\LinkLeagueEntry;
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
use SpeedPuzzling\Web\Message\LinkLeaguePartners;
use SpeedPuzzling\Web\Message\MergeLeagueEntrants;
use SpeedPuzzling\Web\Message\MergeRankingPeople;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Message\NameRankingPerson;
use SpeedPuzzling\Web\Message\PlanLeaguePuzzles;
use SpeedPuzzling\Web\Message\PublishLeague;
use SpeedPuzzling\Web\Message\PublishLeagueWizard;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Message\RemoveLeagueEntrant;
use SpeedPuzzling\Web\Message\RemoveLeagueManager;
use SpeedPuzzling\Web\Message\RemoveRankingImport;
use SpeedPuzzling\Web\Message\RemoveRankingImportedPoints;
use SpeedPuzzling\Web\Message\RestoreLeagueEntrant;
use SpeedPuzzling\Web\Message\SetLeagueDivisionPuzzles;
use SpeedPuzzling\Web\Message\SetLeagueDivisionSettings;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Message\SetLeagueEventDivisions;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Message\SetLeaguePlanVisibility;
use SpeedPuzzling\Web\Message\SetLeaguePlannedPuzzles;
use SpeedPuzzling\Web\Message\SetLeaguePuzzleSets;
use SpeedPuzzling\Web\Message\SetLeagueWeeks;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPlaces;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPuzzles;
use SpeedPuzzling\Web\Message\ShowRankingImportedNames;
use SpeedPuzzling\Web\Message\SplitRankingPerson;
use SpeedPuzzling\Web\Message\StartLeagueWizard;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Message\UnpublishLeague;
use SpeedPuzzling\Web\Message\UpsertLeagueEntrants;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Value\League\LeagueKind;

/**
 * The one place that decides what a season refuses for a ranking over time and the other way round
 * (docs/features/leagues/ranking.md): every message and every page of a league is of one kind, or - on purpose - of both.
 * Asked by LeagueKindMiddleware inside the handler's transaction and by LeagueKindRouteListener before a controller;
 * LeagueKindGuardTest fails for a message or route that is in no list. A league is read through Doctrine's identity map,
 * where the voter has put it already - no statement more on a season's page.
 */
readonly final class LeagueKindGuard
{
    public const array SEASON_MESSAGES = [
        AddLeagueEntrant::class,
        AddLeagueEntrantsFromEntries::class,
        AddLeagueManager::class,
        AddLeaguePlanPuzzlesToNights::class,
        AddRoundsToLeague::class,
        EditLeague::class,
        EditLeagueEntrant::class,
        ImportLeagueRoster::class,
        LinkLeagueEntry::class,
        LinkLeagueParticipant::class,
        LinkLeaguePartners::class,
        MergeLeagueEntrants::class,
        PlanLeaguePuzzles::class,
        PublishLeagueWizard::class,
        RemoveLeagueEntrant::class,
        RemoveLeagueManager::class,
        RestoreLeagueEntrant::class,
        SetLeagueDivisionPuzzles::class,
        SetLeagueDivisions::class,
        SetLeagueDivisionSettings::class,
        SetLeagueEventDivisions::class,
        SetLeagueGroups::class,
        SetLeaguePlannedPuzzles::class,
        SetLeaguePlanVisibility::class,
        SetLeaguePuzzleSets::class,
        SetLeagueWeeks::class,
        SetUpLeagueWizardPlaces::class,
        SetUpLeagueWizardPuzzles::class,
        UnlinkLeagueParticipant::class,
        UpsertLeagueEntrants::class,
    ];

    public const array RANKING_MESSAGES = [
        AnswerRankingEventPair::class,
        AnswerRankingWho::class,
        BringBackRankingPerson::class,
        ConfirmRankingPerson::class,
        ConnectRankingPerson::class,
        EditRanking::class,
        ImportRankingPoints::class,
        KeepRankingPeopleApart::class,
        MergeRankingPeople::class,
        NameRankingPerson::class,
        RecalculateRanking::class,
        RecalculateRankingRound::class,
        RemoveRankingImport::class,
        RemoveRankingImportedPoints::class,
        ShowRankingImportedNames::class,
        SplitRankingPerson::class,
    ];

    // Creating, publishing, moving to another home, deleting - the same for both (the wizard makes a season)
    public const array SHARED_MESSAGES = [
        CreateLeague::class,
        DeleteLeague::class,
        MoveLeagueHome::class,
        PublishLeague::class,
        StartLeagueWizard::class,
        UnpublishLeague::class,
    ];

    private const string INTERNAL_API_PREFIX = 'speedpuzzling_web_internalapi_';

    /**
     * The internal API's reads that go through LeagueReader alone - it knows no ranking (GetLeagueStructure), so asking
     * again would only cost a statement.
     */
    private const array REFUSED_BY_THE_READER = [
        'speedpuzzling_web_internalapi_getleaguepuzzles__invoke',
        'speedpuzzling_web_internalapi_getleaguestandings__invoke',
    ];

    // Route => where the same thing is for a ranking (null = nowhere: not found)
    public const array SEASON_ROUTES = [
        'league_add_rounds' => null,
        'league_confirm_players' => null,
        'league_divisions_groups' => null,
        'league_entry_link' => null,
        'league_link_participant' => null,
        'league_link_partners' => null,
        'league_manage' => 'ranking_manage',
        'league_manager_remove' => null,
        'league_managers_add' => null,
        'league_night_results' => null,
        'league_puzzle_plan' => null,
        'league_puzzle_plan_make' => null,
        'league_puzzle_plan_nights' => null,
        'league_puzzle_plan_place' => null,
        'league_puzzle_plan_print' => null,
        'league_puzzle_plan_sets' => null,
        'league_puzzle_plan_visibility' => null,
        'league_puzzles' => null,
        'league_roster_choices' => null,
        'league_roster_confirm' => null,
        'league_roster_discard' => null,
        'league_roster_import' => null,
        'league_roster_preview' => null,
        'league_settings' => 'ranking_settings',
        'league_team_edit' => null,
        'league_team_merge' => null,
        'league_team_remove' => null,
        'league_team_restore' => null,
        'league_teams' => null,
        'league_teams_from_entries' => null,
        'league_unlink' => null,
        'league_weeks' => null,
        'league_wizard_continue' => null,
        'league_wizard_done' => null,
        'league_wizard_places' => null,
        'league_wizard_puzzles' => null,
        'league_wizard_review' => null,
        'league_wizard_scoring' => null,
        'league_wizard_teams' => null,
        // The internal API's seasons
        'speedpuzzling_web_internalapi_addleagueentrant__invoke' => null,
        'speedpuzzling_web_internalapi_addleagueentrantsfromentries__invoke' => null,
        'speedpuzzling_web_internalapi_addleagueplanpuzzlestonights__invoke' => null,
        'speedpuzzling_web_internalapi_addleaguerounds__invoke' => null,
        'speedpuzzling_web_internalapi_confirmleagueroster__invoke' => null,
        'speedpuzzling_web_internalapi_getleague__invoke' => null,
        'speedpuzzling_web_internalapi_getleaguepart__invoke' => null,
        'speedpuzzling_web_internalapi_getleaguepuzzleplan__invoke' => null,
        'speedpuzzling_web_internalapi_getleaguepuzzles__invoke' => null,
        'speedpuzzling_web_internalapi_getleaguestandings__invoke' => null,
        'speedpuzzling_web_internalapi_leagueroster__invoke' => null,
        'speedpuzzling_web_internalapi_linkleagueparticipant__invoke' => null,
        'speedpuzzling_web_internalapi_linkleaguepartners__invoke' => null,
        'speedpuzzling_web_internalapi_makeleaguepuzzleplan__invoke' => null,
        'speedpuzzling_web_internalapi_mergeleagueentrants__invoke' => null,
        'speedpuzzling_web_internalapi_putleaguedivisions__invoke' => null,
        'speedpuzzling_web_internalapi_putleagueeventdivisions__invoke' => null,
        'speedpuzzling_web_internalapi_getleagueeventdivisions__invoke' => null,
        'speedpuzzling_web_internalapi_putleagueentrants__invoke' => null,
        'speedpuzzling_web_internalapi_putleagueentrylink__invoke' => null,
        'speedpuzzling_web_internalapi_putleaguegroups__invoke' => null,
        'speedpuzzling_web_internalapi_putleagueplannedpuzzles__invoke' => null,
        'speedpuzzling_web_internalapi_putleaguepuzzles__invoke' => null,
        'speedpuzzling_web_internalapi_putleaguepuzzlesets__invoke' => null,
        'speedpuzzling_web_internalapi_putleagueweeks__invoke' => null,
        'speedpuzzling_web_internalapi_removeleagueentrant__invoke' => null,
        'speedpuzzling_web_internalapi_restoreleagueentrant__invoke' => null,
        'speedpuzzling_web_internalapi_unlinkleagueparticipant__invoke' => null,
        'speedpuzzling_web_internalapi_updateleague__invoke' => null,
        'speedpuzzling_web_internalapi_updateleagueentrant__invoke' => null,
        'speedpuzzling_web_internalapi_uploadleagueroster__invoke' => null,
        'speedpuzzling_web_internalapi_leagueroster__invoke_1' => null,
    ];

    // The pages of a ranking all start with it
    public const string RANKING_ROUTE_PREFIX = 'ranking_';

    // Both kinds, each route deciding by itself: the public ones by the head's kind, the lists, creating and deleting
    public const array SHARED_ROUTES = [
        'league_add_event',
        'league_delete',
        'league_detail',
        'league_embed',
        'league_list',
        'league_new',
        'league_publish',
        'league_table',
        'league_wizard_basics',
        'public_league_state',
        '_api_/v1/leagues_get',
        '_api_/v1/leagues/{id}_get',
        'speedpuzzling_web_internalapi_createleague__invoke',
        'speedpuzzling_web_internalapi_deleteleague__invoke',
        'speedpuzzling_web_internalapi_listleaguerules__invoke',
        'speedpuzzling_web_internalapi_listleagues__invoke',
        'speedpuzzling_web_internalapi_publishleague__invoke',
        'speedpuzzling_web_internalapi_putleaguehome__invoke',
    ];

    public function __construct(
        private LeagueRepository $leagueRepository,
    ) {
    }

    /**
     * @throws LeagueOfAnotherKind
     */
    public function checkMessage(object $message): void
    {
        $kind = match (true) {
            in_array($message::class, self::SEASON_MESSAGES, true) => LeagueKind::Season,
            in_array($message::class, self::RANKING_MESSAGES, true) => LeagueKind::Rolling,
            default => null,
        };

        $message = $message instanceof PublishLeagueWizard ? $message->league : $message;

        if ($kind === null || !property_exists($message, 'leagueId')) {
            return;
        }

        $leagueId = $message->leagueId;
        $actual = $this->kindOf($leagueId instanceof UuidInterface ? $leagueId->toString() : (is_string($leagueId) ? $leagueId : ''));

        // An unknown league is the handler's own answer
        if ($actual !== null && $actual !== $kind) {
            throw new LeagueOfAnotherKind($actual);
        }
    }

    public static function isInternalApi(string $route): bool
    {
        return str_starts_with($route, self::INTERNAL_API_PREFIX);
    }

    public static function isRefusedByTheReader(string $route): bool
    {
        return in_array($route, self::REFUSED_BY_THE_READER, true);
    }

    public static function kindOfRoute(string $route): null|LeagueKind
    {
        $name = explode('.', $route)[0];

        return match (true) {
            array_key_exists($name, self::SEASON_ROUTES) => LeagueKind::Season,
            str_starts_with($name, self::RANKING_ROUTE_PREFIX) => LeagueKind::Rolling,
            default => null,
        };
    }

    public function kindOf(string $leagueId): null|LeagueKind
    {
        try {
            return $this->leagueRepository->get($leagueId)->kind;
        } catch (LeagueNotFound) {
            return null;
        }
    }
}
