<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionStandingNotFound;
use SpeedPuzzling\Web\Results\CompetitionStandingOverview;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\StandingDropTiming;
use SpeedPuzzling\Web\Value\StandingMissing;
use SpeedPuzzling\Web\Value\StandingMode;
use SpeedPuzzling\Web\Value\StandingOrder;
use SpeedPuzzling\Web\Value\StandingRules;

/**
 * The standings of an event (competition toolkit A6) for the organiser's pages - drafts and publishing are the
 * caller's business (every reader here is behind COMPETITION_TOOLKIT_MANAGE or COMPETITION_RESULTS_ENTRY).
 */
readonly final class GetCompetitionStandings
{
    private const string SELECT = <<<SQL
SELECT id, competition_id, name, slug, category, mode, round_ids, unfinished_penalty_seconds_per_piece, order_rule, missing_rule, penalise_finished_missing, position, published_at, numbered_across_stages, count_best, drop_timing,
    %division% AS division
FROM competition_standing
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The standing's division (real events L2a) as one JSON column - `{id, name, shortName}` or NULL - of the statement that
     * reads the standing: no statement more for any standing.
     */
    public static function divisionSql(string $standingAlias): string
    {
        return "(SELECT json_build_object('id', d.id, 'name', d.name, 'shortName', d.short_name) FROM competition_division d WHERE d.id = {$standingAlias}.division_id)";
    }

    private static function select(): string
    {
        return str_replace('%division%', self::divisionSql('competition_standing'), self::SELECT);
    }

    /**
     * @return list<CompetitionStandingOverview> by position, then creation
     */
    public function ofCompetition(string $competitionId): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        $rows = $this->database->fetchAllAssociative(
            self::select() . "\nWHERE competition_id = :competitionId\nORDER BY position, created_at, id",
            ['competitionId' => $competitionId],
        );

        return array_map(self::hydrate(...), $rows);
    }

    /**
     * @throws CompetitionStandingNotFound
     */
    public function byId(string $standingId): CompetitionStandingOverview
    {
        if (!Uuid::isValid($standingId)) {
            throw new CompetitionStandingNotFound();
        }

        $row = $this->database->fetchAssociative(self::select() . "\nWHERE id = :id", ['id' => $standingId]);

        if ($row === false) {
            throw new CompetitionStandingNotFound();
        }

        return self::hydrate($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function hydrate(array $row): CompetitionStandingOverview
    {
        /** @var array{id: string, competition_id: string, name: string, slug: string, category: string, mode: string, round_ids: string, unfinished_penalty_seconds_per_piece: int, order_rule: string, missing_rule: string, penalise_finished_missing: bool, position: int, published_at: null|string, numbered_across_stages?: bool, count_best?: null|int, drop_timing?: string, division?: null|string} $row */
        $roundIds = json_decode($row['round_ids'], true, flags: JSON_THROW_ON_ERROR);

        return new CompetitionStandingOverview(
            id: $row['id'],
            competitionId: $row['competition_id'],
            name: $row['name'],
            slug: $row['slug'],
            category: RoundCategory::from($row['category']),
            mode: StandingMode::from($row['mode']),
            roundIds: is_array($roundIds) ? array_values(array_map(static fn (mixed $id): string => strtolower(is_string($id) ? $id : ''), $roundIds)) : [],
            rules: new StandingRules(
                $row['unfinished_penalty_seconds_per_piece'],
                StandingOrder::from($row['order_rule']),
                StandingMissing::from($row['missing_rule']),
                $row['penalise_finished_missing'],
                $row['count_best'] ?? null,
                StandingDropTiming::tryFrom($row['drop_timing'] ?? '') ?? StandingDropTiming::AtEnd,
            ),
            position: $row['position'],
            publishedAt: $row['published_at'] !== null ? new DateTimeImmutable($row['published_at']) : null,
            numberedAcrossStages: (bool) ($row['numbered_across_stages'] ?? false),
            division: RoundDivision::listFromJson(isset($row['division']) ? '[' . $row['division'] . ']' : null)[0] ?? null,
        );
    }
}
