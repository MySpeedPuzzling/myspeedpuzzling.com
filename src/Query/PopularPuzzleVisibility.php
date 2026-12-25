<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PopularEvent;
use SpeedPuzzling\Web\Results\PuzzleTag;
use SpeedPuzzling\Web\Value\PopularEventKind;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * The hard rule of the popular view (docs/features/puzzle-overview/popular-puzzles.md "Secret puzzles"): a puzzle is
 * never shown by it - list, chip, strip, events strip, load more, any JSON - while
 *
 * - it is not approved, or
 * - `hide_until` or `hide_image_until` is ahead (unreleased / embargoed, secret competition puzzles, Ravensburger Puzzle
 *   Month placeholders - SecretPuzzleHides keeps both columns for the rounds hiding a puzzle everywhere), or
 * - any competition round row of it is still hidden, its name or its picture (RoundPuzzleReveal::sqlImageHidden(),
 *   which holds sqlHidden()): a round's own secret leaves the columns alone, and an unboxed round keeps its pictures
 *   until its results are first published - naming such a puzzle next to its event would reveal the round.
 *
 * Not "picture hidden": the whole puzzle is left out. Enforced twice - in every statement computing the view
 * (sqlVisible()) and on every server render over the cached ids (visiblePuzzleIds()), so a puzzle made secret after the
 * cache was built is gone from the next render. Event and series names likewise: only through the public visibility
 * rules, re-checked on every render (visibleEvents()) - and the cached tags a row names by the rule they were loaded by.
 * The puzzle database's starting view (All time and its "Show more" included) follows the same rule (SearchPuzzle
 * `startingView`).
 */
readonly final class PopularPuzzleVisibility
{
    private const string TAG_KEY_PREFIX = 'tag:';

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public static function tagKey(string $tagId): string
    {
        return self::TAG_KEY_PREFIX . strtolower($tagId);
    }

    /**
     * Cached tags (puzzle id => its tags) as they may be named now: a tag missing from $visibleKeys (visibleEvents())
     * is left out, a puzzle left without tags drops out
     *
     * @param array<string, array<PuzzleTag>> $tags
     * @param array<string, true> $visibleKeys
     * @return array<string, array<PuzzleTag>>
     */
    public static function namedTags(array $tags, array $visibleKeys): array
    {
        $named = [];

        foreach ($tags as $puzzleId => $puzzleTags) {
            $shown = array_values(array_filter($puzzleTags, static fn (PuzzleTag $tag): bool => isset($visibleKeys[self::tagKey($tag->tagId)])));

            if ($shown !== []) {
                $named[$puzzleId] = $shown;
            }
        }

        return $named;
    }

    /**
     * @param array<string, array<PuzzleTag>> $tags
     * @return list<string>
     */
    public static function tagIdsOf(array $tags): array
    {
        $ids = [];

        foreach ($tags as $puzzleTags) {
            foreach ($puzzleTags as $tag) {
                $ids[$tag->tagId] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * The rule as a WHERE fragment for the puzzle row `$puzzleAlias`; `$nowParameter` must be bound to the app clock's
     * now (Y-m-d H:i:s). Wrapped in parentheses, safe next to OR and behind NOT; its inner aliases derive from
     * $puzzleAlias, so two puzzles of one statement each get their own.
     */
    public static function sqlVisible(string $puzzleAlias, string $nowParameter = ':now'): string
    {
        $roundPuzzle = "{$puzzleAlias}_vis_crp";
        $round = "{$puzzleAlias}_vis_cr";
        $roundHidden = RoundPuzzleReveal::sqlImageHidden($roundPuzzle, $round, $nowParameter);

        return "({$puzzleAlias}.approved = true"
            . " AND ({$puzzleAlias}.hide_until IS NULL OR {$puzzleAlias}.hide_until <= {$nowParameter}::timestamp)"
            . " AND ({$puzzleAlias}.hide_image_until IS NULL OR {$puzzleAlias}.hide_image_until <= {$nowParameter}::timestamp)"
            . " AND NOT EXISTS (SELECT 1 FROM competition_round_puzzle {$roundPuzzle}"
            . " INNER JOIN competition_round {$round} ON {$round}.id = {$roundPuzzle}.round_id"
            . " WHERE {$roundPuzzle}.puzzle_id = {$puzzleAlias}.id AND {$roundHidden}))";
    }

    /**
     * The read-time guard over cached puzzle ids: those the view may show now, as a set. One statement over the primary
     * key; none for no ids.
     *
     * @param array<string> $puzzleIds
     * @return array<string, true>
     */
    public function visiblePuzzleIds(array $puzzleIds): array
    {
        $puzzleIds = array_values(array_unique(array_map(strtolower(...), array_filter($puzzleIds, Uuid::isValid(...)))));

        if ($puzzleIds === []) {
            return [];
        }

        $visible = self::sqlVisible('p');

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            "SELECT p.id FROM puzzle p WHERE p.id IN (:puzzleIds) AND {$visible}",
            [
                'puzzleIds' => $puzzleIds,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
            ['puzzleIds' => ArrayParameterType::STRING],
        );

        return array_fill_keys($ids, true);
    }

    /**
     * The read-time guard over cached events and tags: the keys (PopularEvent::key(), self::tagKey()) of those that may
     * be named now - IsCompetitionPubliclyVisible for an event, IsSeriesPubliclyVisible for a series, and for a row's
     * "Used at N competitions" tags the rule they were loaded by (GetTags::sqlMayBeNamed(): a tag of an event
     * that is not public names it; a puzzle an event still keeps secret is not in the view at all, sqlVisible()). One
     * statement; none for no events and no tags.
     *
     * @param array<PopularEvent> $events
     * @param array<string> $tagIds
     * @return array<string, true>
     */
    public function visibleEvents(array $events, array $tagIds = []): array
    {
        $tagIds = array_values(array_unique(array_map(strtolower(...), array_filter($tagIds, Uuid::isValid(...)))));

        $competitionIds = [];
        $seriesIds = [];

        foreach ($events as $event) {
            if (Uuid::isValid($event->id) === false) {
                continue;
            }

            if ($event->kind === PopularEventKind::Series) {
                $seriesIds[] = strtolower($event->id);
            } else {
                $competitionIds[] = strtolower($event->id);
            }
        }

        if ($competitionIds === [] && $seriesIds === [] && $tagIds === []) {
            return [];
        }

        $competitionVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $seriesVisible = IsSeriesPubliclyVisible::SQL_CONDITION;
        $competition = PopularEventKind::Competition->value;
        $series = PopularEventKind::Series->value;
        $tagShown = GetTags::sqlMayBeNamed('tag');
        $tagPrefix = self::TAG_KEY_PREFIX;

        // An empty list binds as IN (NULL) - matches nothing
        /** @var list<string> $keys */
        $keys = $this->database->fetchFirstColumn(
            <<<SQL
SELECT '{$competition}:' || c.id
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id IN (:competitionIds) AND {$competitionVisible}
UNION ALL
SELECT '{$series}:' || cs.id
FROM competition_series cs
WHERE cs.id IN (:seriesIds) AND {$seriesVisible}
UNION ALL
SELECT '{$tagPrefix}' || tag.id
FROM tag
WHERE tag.id IN (:tagIds) AND {$tagShown}
SQL,
            [
                'competitionIds' => array_values(array_unique($competitionIds)),
                'seriesIds' => array_values(array_unique($seriesIds)),
                'tagIds' => $tagIds,
            ],
            [
                'competitionIds' => ArrayParameterType::STRING,
                'seriesIds' => ArrayParameterType::STRING,
                'tagIds' => ArrayParameterType::STRING,
            ],
        );

        return array_fill_keys($keys, true);
    }
}
