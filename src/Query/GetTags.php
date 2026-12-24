<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Results\PuzzleTag;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

readonly final class GetTags
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * With the publicly visible competition each tag belongs to, so the puzzle page knows which tags its "Used at" lines
     * answer for (GetPuzzleSummary) and prints the others by name. A tag of several competitions links the latest one; a
     * competition wins over a series holding the same tag. A tag of an event that is not public, or that still keeps this
     * puzzle secret, is left out (sqlMayBeNamedOnPuzzle()).
     *
     * @throws PuzzleNotFound
     * @return array<PuzzleTag>
     */
    public function forPuzzle(string $puzzleId): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        $visibleCompetition = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $visibleSeries = IsSeriesPubliclyVisible::SQL_CONDITION;
        $mayBeNamed = self::sqlMayBeNamedOnPuzzle('tag', 'tag_puzzle.puzzle_id');

        $query = <<<SQL
SELECT
  tag.id AS tag_id,
  tag.name,
  linked.name AS competition_name,
  linked.slug AS competition_slug,
  linked.series_name AS competition_series_name,
  linked.series_slug AS competition_series_slug,
  linked.is_series AS competition_is_series
FROM tag_puzzle
INNER JOIN tag ON tag.id = tag_puzzle.tag_id
LEFT JOIN LATERAL (
    SELECT candidate.name, candidate.slug, candidate.series_name, candidate.series_slug, candidate.is_series
    FROM (
        SELECT c.name, c.slug, cs.name AS series_name, cs.slug AS series_slug, false AS is_series, c.date_from
        FROM competition c
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE c.tag_id = tag.id
            AND {$visibleCompetition}
        UNION ALL
        SELECT cs.name, cs.slug, NULL, NULL, true, NULL
        FROM competition_series cs
        WHERE cs.tag_id = tag.id
            AND {$visibleSeries}
    ) candidate
    ORDER BY candidate.is_series, candidate.date_from DESC NULLS LAST, candidate.name
    LIMIT 1
) linked ON true
WHERE tag_puzzle.puzzle_id = :puzzleId
    AND {$mayBeNamed}
ORDER BY tag.name
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): PuzzleTag {
            /**
             * @var array{
             *     tag_id: string,
             *     name: string,
             *     competition_name: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_slug: null|string,
             *     competition_is_series: null|bool,
             * } $row
             */

            return PuzzleTag::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * Every tag but those of events that are not public (sqlMayBeNamed())
     *
     * @return array<PuzzleTag>
     */
    public function all(): array
    {
        $mayBeNamed = self::sqlMayBeNamed('tag');

        $query = <<<SQL
SELECT tag.id AS tag_id, tag.name
FROM tag
WHERE {$mayBeNamed}
ORDER BY tag.name
SQL;

        $data = $this->database
            ->executeQuery($query)
            ->fetchAllAssociative();

        return array_map(static function (array $row): PuzzleTag {
            /**
             * @var array{
             *     tag_id: string,
             *     name: string,
             * } $row
             */

            return PuzzleTag::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * The tags of each puzzle - but those of events that are not public or still keep it secret (sqlMayBeNamedOnPuzzle())
     *
     * @param null|list<string> $onlyPuzzleIds
     *
     * @return array<string, array<PuzzleTag>>
     */
    public function allGroupedPerPuzzle(null|array $onlyPuzzleIds = null): array
    {
        $whereClause = 'WHERE ' . self::sqlMayBeNamedOnPuzzle('tag', 'tag_puzzle.puzzle_id');
        $params = ['now' => $this->clock->now()->format('Y-m-d H:i:s')];
        $types = [];

        if ($onlyPuzzleIds !== null) {
            $whereClause .= ' AND tag_puzzle.puzzle_id IN (:puzzleIds)';
            $params['puzzleIds'] = $onlyPuzzleIds;
            $types['puzzleIds'] = ArrayParameterType::STRING;
        }

        $query = <<<SQL
SELECT
  tag.id AS tag_id,
  tag.name,
  puzzle_id
FROM tag
LEFT JOIN tag_puzzle ON tag.id = tag_puzzle.tag_id
{$whereClause}
ORDER BY tag.name
SQL;

        $data = [];
        $results = $this->database
            ->executeQuery($query, $params, $types)
            ->fetchAllAssociative();

        foreach ($results as $row) {
            /**
             * @var array{
             *     puzzle_id: null|string,
             *     tag_id: string,
             *     name: string,
             * } $row
             */

            if ($row['puzzle_id'] === null) {
                continue;
            }

            $data[$row['puzzle_id']][] = PuzzleTag::fromDatabaseRow($row);
        }

        return $data;
    }

    /**
     * May the tag be named at all? A competition's tag is named after it (SetCompetitionPuzzles), so a tag whose events
     * and series are all not public - a draft, waiting for approval, rejected - would tell the name of an event nobody
     * may see yet: it is left out everywhere, for everybody, until one of them is public. A tag with no event behind it
     * stays. Alias of the tag row: $tag. Also the popular view's read-time guard over cached tags
     * (PopularPuzzleVisibility::visibleEvents()).
     */
    public static function sqlMayBeNamed(string $tag): string
    {
        $visibleCompetition = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $visibleSeries = IsSeriesPubliclyVisible::SQL_CONDITION;

        return <<<SQL
(
    (
        NOT EXISTS (SELECT 1 FROM competition tag_c WHERE tag_c.tag_id = {$tag}.id)
        AND NOT EXISTS (SELECT 1 FROM competition_series tag_cs WHERE tag_cs.tag_id = {$tag}.id)
    )
    OR EXISTS (
        SELECT 1
        FROM competition c
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE c.tag_id = {$tag}.id AND {$visibleCompetition}
    )
    OR EXISTS (SELECT 1 FROM competition_series cs WHERE cs.tag_id = {$tag}.id AND {$visibleSeries})
)
SQL;
    }

    /**
     * May the tag be named on this puzzle now? sqlMayBeNamed(), and no round of an event with the tag (or of an edition
     * of a series with it) still keeps the puzzle secret - entirely or only its picture (RoundPuzzleReveal): "Used at",
     * a list row and the Competition filter would otherwise tell which event the puzzle waits for. $puzzleId is the
     * puzzle's id as SQL; :now must be bound to the app clock's now (Y-m-d H:i:s).
     */
    public static function sqlMayBeNamedOnPuzzle(string $tag, string $puzzleId): string
    {
        return '(' . self::sqlMayBeNamed($tag) . ' AND NOT ' . self::sqlKeepsPuzzleSecret("{$tag}.id", $puzzleId) . ')';
    }

    /**
     * The secret half of sqlMayBeNamedOnPuzzle() alone: true while a round behind the tag keeps the puzzle secret
     */
    public static function sqlKeepsPuzzleSecret(string $tagId, string $puzzleId): string
    {
        $secret = RoundPuzzleReveal::sqlHidden('tag_crp', 'tag_cr');

        return <<<SQL
EXISTS (
    SELECT 1
    FROM competition_round_puzzle tag_crp
    INNER JOIN competition_round tag_cr ON tag_cr.id = tag_crp.round_id
    INNER JOIN competition tag_event ON tag_event.id = tag_cr.competition_id
    LEFT JOIN competition_series tag_series ON tag_series.id = tag_event.series_id
    WHERE tag_crp.puzzle_id = {$puzzleId}
        AND (tag_event.tag_id = {$tagId} OR tag_series.tag_id = {$tagId})
        AND {$secret}
)
SQL;
    }
}
