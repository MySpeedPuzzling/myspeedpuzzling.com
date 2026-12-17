<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use SpeedPuzzling\Web\Value\EventCollectionViewers;

/**
 * An event's collection with what it needs to decide about one viewer (docs/features/collections/event-collections.md) -
 * one statement. Asked through EventCollectionAccess, which says who may see what; the viewer is the id given, never the
 * session, so a handler asks the same question as a page.
 */
readonly final class GetEventCollection
{
    /** The viewer may edit the event or series: CompetitionEditVoter's rule, in the same statement */
    private const string IS_MANAGED = "(CASE WHEN ec.series_id IS NOT NULL THEN 'series' ELSE 'competition' END, COALESCE(ec.series_id, ec.competition_id)::text) IN (SELECT managed.kind, managed.id FROM managed)";

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Whether `byId()` of the event (alias `c`) or series page has one to ask about - rides on the page's own statement, so
     * an event without a collection costs nothing more
     */
    public static function sqlExistsForEvent(string $competition): string
    {
        return "EXISTS (SELECT 1 FROM event_collection ec WHERE ec.enabled AND (ec.competition_id = {$competition}.id OR ec.series_id = {$competition}.series_id))";
    }

    public static function sqlExistsForSeries(string $series): string
    {
        return "EXISTS (SELECT 1 FROM event_collection ec WHERE ec.enabled AND ec.series_id = {$series}.id)";
    }

    public function byId(string $collectionId, null|string $viewerId): null|EventCollectionView
    {
        if (Uuid::isValid($collectionId) === false) {
            return null;
        }

        return $this->fetch('ec.id = :id', ['id' => $collectionId], 'ec.id', $viewerId)[0] ?? null;
    }

    /**
     * The one shown on an event's page: its own, else its series' - only one that is turned on
     */
    public function shownOnEvent(string $competitionId, null|string $viewerId): null|EventCollectionView
    {
        if (Uuid::isValid($competitionId) === false) {
            return null;
        }

        return $this->fetch(
            'ec.enabled AND (ec.competition_id = :id OR ec.series_id = (SELECT shown_event.series_id FROM competition shown_event WHERE shown_event.id = :id))',
            ['id' => $competitionId],
            'ec.competition_id NULLS LAST',
            $viewerId,
        )[0] ?? null;
    }

    public function shownOnSeries(string $seriesId, null|string $viewerId): null|EventCollectionView
    {
        if (Uuid::isValid($seriesId) === false) {
            return null;
        }

        return $this->fetch('ec.enabled AND ec.series_id = :id', ['id' => $seriesId], 'ec.id', $viewerId)[0] ?? null;
    }

    /**
     * Its own collection as its team sets it up, also one that is turned off - never a series' for its date
     */
    public function ofHome(EventCollectionHome $home, string $viewerId): null|EventCollectionView
    {
        return $home->seriesId !== null
            ? $this->fetch('ec.series_id = :id', ['id' => $home->seriesId], 'ec.id', $viewerId)[0] ?? null
            : $this->fetch('ec.competition_id = :id', ['id' => $home->competitionId], 'ec.id', $viewerId)[0] ?? null;
    }

    /**
     * The collections the player has something to do with - going, chosen, an organiser, or with a puzzle of theirs
     * already there - for "Add to event…". One open to everybody signed in is not offered to somebody who never was near
     * it (`$alsoId`: the one they came from). Whether they may add is EventCollectionView::canAdd().
     *
     * @return list<EventCollectionView>
     */
    public function around(string $playerId, null|string $alsoId = null): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $viewer = EventCollectionSql::viewer($playerId);
        $going = CompetitionParticipantGoing::sql('around_participant');

        // From the player to the collections, each way by its own index - never a question per collection there is
        return $this->fetch(
            <<<SQL
ec.enabled AND ec.id IN (
    SELECT around_also.id FROM event_collection around_also WHERE around_also.id = :alsoId
    UNION
    SELECT around_managed.id FROM event_collection around_managed
    WHERE around_managed.competition_id IN (SELECT managed.id::uuid FROM managed WHERE managed.kind = 'competition')
    UNION
    SELECT around_managed.id FROM event_collection around_managed
    WHERE around_managed.series_id IN (SELECT managed.id::uuid FROM managed WHERE managed.kind = 'series')
    UNION
    SELECT around_person.collection_id FROM event_collection_person around_person WHERE around_person.player_id = {$viewer}
    UNION
    SELECT around_entry.collection_id FROM event_collection_entry around_entry WHERE around_entry.player_id = {$viewer}
    UNION
    SELECT around_going.id
    FROM competition_participant around_participant
    JOIN event_collection around_going ON around_going.competition_id = around_participant.competition_id
    WHERE around_participant.player_id = {$viewer}
        AND {$going}
    UNION
    SELECT around_going.id
    FROM competition_participant around_participant
    JOIN competition around_event ON around_event.id = around_participant.competition_id
    JOIN event_collection around_going ON around_going.series_id = around_event.series_id
    WHERE around_participant.player_id = {$viewer}
        AND {$going}
)
SQL,
            [
                'alsoId' => $alsoId !== null && Uuid::isValid($alsoId) ? $alsoId : null,
            ],
            'c.date_from NULLS LAST, COALESCE(c.name, cs.name), ec.id',
            $playerId,
        );
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<EventCollectionView>
     */
    private function fetch(string $where, array $parameters, string $orderBy, null|string $viewerId): array
    {
        if ($viewerId !== null && Uuid::isValid($viewerId) === false) {
            $viewerId = null;
        }

        $viewer = EventCollectionSql::viewer($viewerId);
        $eventVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $seriesVisible = IsSeriesPubliclyVisible::SQL_CONDITION;
        $isOver = EventCollectionSql::isOver('ec');
        // A guest is nobody: not going, not chosen - their statement does not even ask
        $viewerColumns = 'false AS is_going, false AS has_left, false AS is_chosen, false AS is_admin, false AS is_listed, false AS is_managed';
        $managed = '';

        if ($viewerId !== null) {
            $isGoing = EventCollectionSql::isGoing('ec', $viewer);
            $hasLeft = EventCollectionSql::hasLeft('ec', $viewer);
            $isListed = EventCollectionSql::isListedAsGoing('ec', $viewer);
            $isManaged = self::IS_MANAGED;
            $managed = 'WITH managed AS (' . GetCompetitionPermissions::SQL . ')';
            $parameters['playerId'] = $viewerId;
            $viewerColumns = <<<SQL
{$isGoing} AS is_going,
    {$isManaged} AS is_managed,
    {$hasLeft} AS has_left,
    {$isListed} AS is_listed,
    EXISTS (SELECT 1 FROM event_collection_person chosen WHERE chosen.collection_id = ec.id AND chosen.player_id = {$viewer}) AS is_chosen,
    COALESCE((SELECT viewer.is_admin FROM player viewer WHERE viewer.id = {$viewer}), false) AS is_admin
SQL;
        }

        // `cs` is the event's series, or the series whose collection it is - both visibility rules read that alias
        $query = <<<SQL
{$managed}
SELECT
    ec.id AS collection_id,
    ec.competition_id,
    ec.series_id,
    ec.enabled,
    ec.who_can_add,
    ec.who_can_see,
    c.name AS event_name,
    c.slug AS event_slug,
    cs.name AS series_name,
    cs.slug AS series_slug,
    COALESCE(c.is_online, cs.is_online) AS is_online,
    COALESCE(CASE WHEN ec.series_id IS NOT NULL THEN {$seriesVisible} ELSE {$eventVisible} END, false) AS is_publicly_visible,
    {$isOver} AS is_over,
    {$viewerColumns}
FROM event_collection ec
LEFT JOIN competition c ON c.id = ec.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(ec.series_id, c.series_id)
WHERE {$where}
ORDER BY {$orderBy}
SQL;

        $rows = $this->database->executeQuery($query, [
            ...$parameters,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        return array_map(static function (array $row) use ($viewerId): EventCollectionView {
            /**
             * @var array{
             *     collection_id: string,
             *     competition_id: null|string,
             *     series_id: null|string,
             *     enabled: bool,
             *     who_can_add: string,
             *     who_can_see: string,
             *     event_name: null|string,
             *     event_slug: null|string,
             *     series_name: null|string,
             *     series_slug: null|string,
             *     is_online: bool,
             *     is_publicly_visible: bool,
             *     is_over: bool,
             *     is_going: bool,
             *     has_left: bool,
             *     is_chosen: bool,
             *     is_admin: bool,
             *     is_listed: bool,
             *     is_managed: bool,
             * } $row
             */

            return new EventCollectionView(
                collectionId: $row['collection_id'],
                competitionId: $row['competition_id'],
                seriesId: $row['series_id'],
                home: $row['series_id'] !== null
                    ? new CompetitionReference(name: (string) $row['series_name'], slug: $row['series_slug'], isSeries: true)
                    : new CompetitionReference(
                        name: (string) $row['event_name'],
                        slug: $row['event_slug'],
                        seriesName: $row['series_name'],
                        seriesSlug: $row['series_slug'],
                    ),
                isOnline: $row['is_online'],
                enabled: $row['enabled'],
                whoCanAdd: EventCollectionAdders::from($row['who_can_add']),
                whoCanSee: EventCollectionViewers::from($row['who_can_see']),
                isPubliclyVisible: $row['is_publicly_visible'],
                isOver: $row['is_over'],
                viewerId: $viewerId,
                isOrganiser: $row['is_admin'] || $row['is_managed'],
                isGoing: $row['is_going'],
                isChosen: $row['is_chosen'],
                hasLeft: $row['has_left'],
                isListed: $row['is_listed'],
            );
        }, $rows);
    }
}
