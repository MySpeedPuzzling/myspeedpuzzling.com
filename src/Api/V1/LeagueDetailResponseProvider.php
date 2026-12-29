<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use SpeedPuzzling\Web\Results\League\LeagueAwardEntry;
use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueGroupRow;
use SpeedPuzzling\Web\Results\League\LeagueGroupTable;
use SpeedPuzzling\Web\Results\League\LeaguePart;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueWeekRankingRow;
use SpeedPuzzling\Web\Value\League\LeagueSideTables;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewPerson;
use SpeedPuzzling\Web\Results\League\LeagueViewWeek;
use SpeedPuzzling\Web\Services\Api\LeagueValueText;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;

/**
 * GET /api/v1/leagues/{id} (docs/features/api/README.md "Leagues") - the league's public view as the token's player
 * sees it, like the rest of v1 (LeagueReader::publicView(id, owner) - HiddenPlayers and PrivateProfileAccess read the
 * same player through ApiViewerRelations): a team with a member the owner blocked is ranked, then its row dropped;
 * private profiles masked unless the owner is allowed; a `client_credentials` token = no viewer. Published results of
 * public events only, unpublished league or hidden home = 404. A whitelist like
 * LeaguePublicJson: no id but the league's and its home's, never a participant, ticket, link, round or the puzzle of a
 * cell. Values raw in their table's format + as text (LeagueValueText - generic, never by a strategy key).
 *
 * @implements ProviderInterface<LeagueDetailResponse>
 */
final readonly class LeagueDetailResponseProvider implements ProviderInterface
{
    public function __construct(
        private LeagueReader $leagueReader,
        private Security $security,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): LeagueDetailResponse
    {
        /** @var string $leagueId */
        $leagueId = $uriVariables['id'];
        $user = $this->security->getUser();
        $request = $context['request'] ?? null;
        $query = $request instanceof Request ? $request->query->all() : [];
        $part = $query['table'] ?? null;
        $round = $query['round'] ?? null;
        $view = $this->leagueReader->publicView(
            strtolower($leagueId),
            $user instanceof ApiUser ? $user->getPlayer()->id->toString() : null,
            part: is_string($part) ? $part : null,
            week: is_string($round) && preg_match('/^[1-9]\d{0,2}$/D', $round) === 1 ? (int) $round : null,
        );

        $divisionNames = [];

        foreach ($view->divisions as $division) {
            $divisionNames[$division->id] = $division->name;
        }

        $sideNames = [];

        foreach ($view->groups as $group) {
            $sideNames[$group->id] = $group->name;
        }

        $weekPositions = [];

        foreach ($view->weeks as $week) {
            $weekPositions[$week->id] = $week->position;
        }

        $teamName = static fn (string $entrantId): string => $view->teams[$entrantId]->name ?? '';
        $division = static fn (null|string $divisionId): null|string => $divisionId !== null ? $divisionNames[$divisionId] ?? null : null;
        $rules = $view->rules;
        $overall = null;

        if ($view->result->overall !== null) {
            $overallTable = $view->result->overall->table;
            $overall = new LeagueOverallResponse(
                name: $view->result->overall->name,
                position: $view->result->overall->first ? 'first' : 'last',
                marks: $view->result->overall->marks,
                provisional: $overallTable->provisional,
                weeksCounted: $overallTable->weeksCounted,
                weeksCounting: $overallTable->weeksCounting,
                format: $overallTable->format->value,
                rows: array_map(static fn (LeagueRow $row): LeagueRowResponse => self::row($row, $overallTable, $view, $sideNames, $weekPositions, $divisionNames), $overallTable->rows),
            );
        }

        return new LeagueDetailResponse(
            id: $view->leagueId,
            name: $view->name,
            slug: $view->slug,
            category: $view->category->value,
            description: $view->description,
            home: new LeagueHomeResponse($view->home->kind, $view->home->id, $view->home->name, $view->home->slug, $view->home->organizationName),
            rules: new LeagueRulesResponse(
                scoring: self::choice($rules->scoring),
                count: self::choice($rules->count),
                missedWeek: self::choice($rules->missedWeek),
                tieBreaks: array_map(self::choice(...), $rules->tieBreaks),
                sides: self::choice($rules->sides),
                awards: array_map(self::choice(...), $rules->awards),
                penaltySecondsPerPiece: $rules->penaltySecondsPerPiece,
                penaliseFinishedMissing: $rules->penaliseFinishedMissing,
                order: $rules->order->value,
                divisionScoring: self::divisionScoring($rules, $divisionNames),
                overall: $rules->overall->key !== LeagueRules::DEFAULT_OVERALL ? self::choice($rules->overall) : null,
                sideTables: $rules->sideTables !== LeagueSideTables::Together ? $rules->sideTables->value : null,
                everybody: $rules->everybody->key !== LeagueRules::DEFAULT_EVERYBODY ? self::choice($rules->everybody) : null,
                pointsFrom: $rules->pointsFrom !== LeaguePointsFrom::Division ? $rules->pointsFrom->value : null,
            ),
            weeks: array_map(static fn (LeagueViewWeek $week): LeagueWeekResponse => new LeagueWeekResponse(
                position: $week->position,
                label: $week->label,
                startsOn: $week->startsOn?->format('Y-m-d'),
                counts: $week->counts,
            ), $view->weeks),
            tables: array_map(static fn (LeagueTable $table): LeagueTableResponse => new LeagueTableResponse(
                division: $division($table->divisionId),
                provisional: $table->provisional,
                weeksCounted: $table->weeksCounted,
                weeksCounting: $table->weeksCounting,
                format: $table->format->value,
                rows: array_map(static fn (LeagueRow $row): LeagueRowResponse => self::row($row, $table, $view, $sideNames, $weekPositions, $divisionNames), $table->rows),
            ), $view->result->tables),
            sideTables: array_map(static fn (LeagueGroupTable $table): LeagueSideTableResponse => new LeagueSideTableResponse(
                division: $division($table->divisionId),
                k: $table->k,
                format: $table->format->value,
                rows: array_map(static fn (LeagueGroupRow $row): LeagueSideRowResponse => new LeagueSideRowResponse(
                    name: $sideNames[$row->groupId] ?? '',
                    rank: $row->rank,
                    total: $row->total,
                    totalText: LeagueValueText::of($row->total, $table->format),
                    weeks: array_map(
                        static fn (string $weekId, null|int $value): LeagueSideWeekResponse => new LeagueSideWeekResponse($weekPositions[$weekId] ?? 0, $value, LeagueValueText::of($value, $table->format)),
                        array_map(strval(...), array_keys($row->weeks)),
                        array_values($row->weeks),
                    ),
                ), $table->rows),
                topBySide: array_map(
                    static fn (string $sideId, array $entrantIds): LeagueSideTopResponse => new LeagueSideTopResponse($sideNames[$sideId] ?? '', array_map($teamName, $entrantIds)),
                    array_map(strval(...), array_keys($table->topBySide)),
                    array_values($table->topBySide),
                ),
            ), $view->result->groupTables),
            awards: array_map(static fn (LeagueAwardLine $line): LeagueAwardResponse => new LeagueAwardResponse(
                key: $line->key,
                division: $division($line->divisionId),
                format: $line->format->value,
                entries: array_map(
                    static fn (LeagueAwardEntry $entry): LeagueAwardEntryResponse => new LeagueAwardEntryResponse($teamName($entry->entrantId), $entry->value, LeagueValueText::of($entry->value, $line->format)),
                    $line->entries,
                ),
            ), $view->result->awards),
            overall: $overall,
            part: $view->part?->key,
            parts: $view->part !== null ? array_map(static fn (LeaguePart $part): LeaguePartResponse => new LeaguePartResponse($part->key, $part->kind->value, $part->name), $view->parts) : null,
            roundRanking: self::roundRanking($view, $sideNames),
        );
    }

    /**
     * @param array<string, string> $sideNames
     */
    private static function roundRanking(LeagueView $view, array $sideNames): null|LeagueRoundRankingResponse
    {
        $table = $view->result->tables[0] ?? null;

        if ($view->weekRanking === null || $table === null) {
            return null;
        }

        return new LeagueRoundRankingResponse(
            week: $view->weekRanking->position,
            format: $table->format->value,
            rows: array_map(static function (LeagueWeekRankingRow $row) use ($view, $sideNames, $table): LeagueRoundRankingRowResponse {
                $team = $view->teams[$row->entrantId] ?? null;

                return new LeagueRoundRankingRowResponse(
                    rank: $row->rank,
                    name: $team->name ?? '',
                    side: $team?->groupId !== null ? $sideNames[$team->groupId] ?? null : null,
                    seconds: $row->result?->seconds,
                    piecesPlaced: $row->result?->piecesPlaced,
                    didNotStart: $row->result->didNotStart ?? false,
                    value: $row->value,
                    valueText: LeagueValueText::of($row->value, $table->format),
                );
            }, $view->weekRanking->rows),
            rankedByPuzzle: $view->weekRanking->placedByPuzzle,
        );
    }

    /**
     * @param array<string, string> $sideNames
     * @param array<string, int> $weekPositions
     * @param array<string, string> $divisionNames
     */
    private static function row(LeagueRow $row, LeagueTable $table, LeagueView $view, array $sideNames, array $weekPositions, array $divisionNames): LeagueRowResponse
    {
        $team = $view->teams[$row->entrantId] ?? null;
        $cells = [];

        foreach ($row->cells as $weekId => $cell) {
            $cells[] = new LeagueCellResponse(
                week: $weekPositions[(string) $weekId] ?? 0,
                status: $cell->status->value,
                value: $cell->value,
                valueText: LeagueValueText::of($cell->value, $table->format),
                dropped: $cell->dropped,
                playedTwice: $cell->playedTwice,
                withSubstitute: $cell->withSubstitute,
                oneMissing: $cell->oneMissing,
                makeUp: $cell->makeUpForWeekId !== null,
                division: $cell->divisionId !== null && $cell->divisionId !== $table->divisionId ? $divisionNames[$cell->divisionId] ?? null : null,
            );
        }

        return new LeagueRowResponse(
            rank: $row->rank,
            complete: $row->complete,
            name: $team->name ?? '',
            side: $team?->groupId !== null ? $sideNames[$team->groupId] ?? null : null,
            people: array_map(static fn (LeagueViewPerson $person): LeaguePersonResponse => new LeaguePersonResponse(
                name: $person->name,
                country: $person->country,
                playerCode: $person->linkProfile ? $person->playerCode : null,
            ), $team->people ?? []),
            total: $row->total,
            totalText: LeagueValueText::of($row->total, $table->format),
            played: $row->played,
            kept: $row->kept,
            cells: $cells,
        );
    }

    /**
     * Each division's own scoring params, named by the division (null = none set; a division gone is left out).
     *
     * @param array<string, string> $divisionNames
     *
     * @return null|list<LeagueDivisionScoringResponse>
     */
    private static function divisionScoring(LeagueRules $rules, array $divisionNames): null|array
    {
        $list = [];

        foreach ($divisionNames as $divisionId => $name) {
            $params = $rules->divisionScoring[strtolower((string) $divisionId)] ?? null;

            if ($params !== null) {
                $list[] = new LeagueDivisionScoringResponse($name, self::choice(new LeagueRuleChoice($rules->scoring->key, $params))->params);
            }
        }

        return $list !== [] ? $list : null;
    }

    /**
     * The strategy's params with snake_case keys like every other v1 key, always a JSON object (`{}` when it has none).
     */
    private static function choice(LeagueRuleChoice $choice): LeagueRuleChoiceResponse
    {
        $converter = new CamelCaseToSnakeCaseNameConverter();
        $params = [];

        foreach ($choice->params as $name => $value) {
            $params[$converter->normalize((string) $name)] = $value;
        }

        return new LeagueRuleChoiceResponse($choice->key, new \ArrayObject($params));
    }
}
