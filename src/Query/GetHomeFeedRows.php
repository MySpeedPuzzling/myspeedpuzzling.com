<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCandidate;
use SpeedPuzzling\Web\Results\HomeFeed\FeedMember;
use SpeedPuzzling\Web\Results\HomeFeed\FeedRow;
use SpeedPuzzling\Web\Results\OfferedBox;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedGuestCache;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedFinishesFrom;
use SpeedPuzzling\Web\Value\FeedPieceBucket;
use SpeedPuzzling\Web\Value\FeedQuery;
use SpeedPuzzling\Web\Value\FeedWeight;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use SpeedPuzzling\Web\Value\WishedPuzzle;

/**
 * Home's feed rows (docs/features/home-feed/phase-2-feed.md "Read model"): one keyset statement over `feed_event`,
 * joined by key to the result, puzzle, actor, listing and round, with every read-side rule applied here - the log stores
 * no privacy:
 * - blocked players: HiddenPlayers on the actor, the pair/team and a listing's seller;
 * - private players: PrivateProfileAccess::sqlIsPublic() on the actor (the viewer's own rows always), members of a
 *   pair/team masked (no id leaves this class for them), photos only through ResultPhotosVisibility;
 * - times that need verification: `suspicious = false` read now, so a time marked later disappears at once;
 * - tracker-less results never have a row; drafts and unapproved events through IsCompetitionPubliclyVisible; secret
 *   puzzles through PuzzleSecrecy, their pictures hidden while `hide_image_until`;
 * - listings: the marketplace's own rule (published, not reserved, not own, seller not blocked) plus the feed's two
 *   exclusions (sellers private to the viewer, marketplace-banned sellers - D-listing);
 * - "Hide %name% from my feed": every row the muted player takes part in.
 * Custom field values are never selected.
 */
readonly final class GetHomeFeedRows
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private ResultPhotosVisibility $resultPhotosVisibility,
        private HomeFeedGuestCache $guestCache,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
        private GetOfferedBoxes $getOfferedBoxes,
    ) {
    }

    /**
     * Newest first
     *
     * @return list<FeedRow>
     */
    public function page(FeedQuery $query): array
    {
        return $this->pageRead($query)['rows'];
    }

    /**
     * Newest first, with the read mark: a uuid7 made just before the statement ran (kept with a guest's cached rows) -
     * every row written after it is newer than this reading ("↑ N new", FeedQuery::$writtenAfterId)
     *
     * @param bool $shareable a guest's read may come from the 30-second everyone layer (never for a range the planner
     *                         chose - HomeFeedReader reads a planned page's rows live)
     * @return array{rows: list<FeedRow>, readMark: string}
     */
    public function pageRead(FeedQuery $query, bool $shareable = true): array
    {
        [$where, $parameters] = $this->conditions($query);
        $columns = $this->columns($query);

        $sql = <<<SQL
SELECT {$columns}
FROM feed_event fe
LEFT JOIN player actor ON actor.id = fe.actor_id
LEFT JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id
LEFT JOIN sell_swap_list_item ssli ON ssli.id = fe.listing_id
LEFT JOIN competition_round cr ON cr.id = fe.competition_round_id
LEFT JOIN puzzle p ON p.id = COALESCE(pst.puzzle_id, ssli.puzzle_id)
LEFT JOIN competition c ON c.id = fe.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)
WHERE {$where}
ORDER BY fe.occurred_at DESC, fe.id DESC
LIMIT :limit
SQL;

        $parameters['limit'] = $query->limit;

        $viewerId = self::uuidOrNull($query->viewerId);
        // The everyone layer: a guest with the default settings reads what every guest reads (30 s)
        $cacheable = $shareable && $viewerId === null && $query->preferences->isDefault();
        // `now` and `notBefore` move with the clock - the cache's 30-second window stands for them (the cursor and
        // the statement fix everything else)
        $read = $this->guestCache->read(
            $cacheable,
            $sql,
            array_diff_key($parameters, ['now' => true, 'notBefore' => true]),
            fn (): array => [
                'readMark' => Uuid::uuid7()->toString(),
                'rows' => $this->database->executeQuery($sql, $parameters)->fetchAllAssociative(),
            ],
        );

        $boxes = $this->getOfferedBoxes->ofOffers(array_filter(
            array_column(array_filter($read['rows'], static fn (array $row): bool => $row['box_name'] !== null), 'listing_id'),
            is_string(...),
        ));

        return [
            'rows' => array_map(fn (array $row): FeedRow => $this->hydrate($row, $viewerId, $boxes), $read['rows']),
            'readMark' => $read['readMark'],
        ];
    }

    /**
     * The All chip's window for the planner (docs/features/home-feed/ranking.md): every row the reading may show, with
     * the same conditions as pageRead() (privacy, settings, chip) but only the narrow columns that decide whether and
     * where a row gets a card - no names, avatars, photos or members. Newest first. The read mark is `$query->upToId`
     * (made by the caller just before), or for a guest's first page the one the 30-second everyone layer was read with.
     *
     * @param bool $firstPage only a guest's first page may share the everyone layer: next pages plan exactly the rows of
     *                        their own page mark
     * @return array{rows: list<FeedCandidate>, readMark: string}
     */
    public function candidates(FeedQuery $query, bool $firstPage): array
    {
        [$where, $parameters] = $this->conditions($query);
        $viewerId = self::uuidOrNull($query->viewerId);
        $photoShown = $this->photoShownSql($viewerId);
        $photosOn = $query->preferences->isOn(FeedCardKind::Photos) ? 'true' : 'false';

        $sql = <<<SQL
SELECT
    fe.id,
    fe.kind,
    fe.occurred_at,
    fe.weight,
    fe.facts,
    fe.actor_id,
    fe.participant_ids,
    fe.actor_country,
    fe.pieces_count,
    {$this->privateProfileAccess->sqlIsPrivate('actor')} AS actor_private,
    p.id AS puzzle_id,
    pst.seconds_to_solve,
    CASE WHEN pst.team IS NOT NULL THEN GREATEST(COALESCE(pst.puzzlers_count, 1), 1) ELSE 1 END AS people,
    ({$photosOn} AND pst.id IS NOT NULL AND pst.finished_puzzle_photo IS NOT NULL AND {$photoShown}) AS has_photo,
    pst.competition_id IS NOT NULL AS at_event
FROM feed_event fe
LEFT JOIN player actor ON actor.id = fe.actor_id
LEFT JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id
LEFT JOIN sell_swap_list_item ssli ON ssli.id = fe.listing_id
LEFT JOIN competition_round cr ON cr.id = fe.competition_round_id
LEFT JOIN puzzle p ON p.id = COALESCE(pst.puzzle_id, ssli.puzzle_id)
LEFT JOIN competition c ON c.id = fe.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)
WHERE {$where}
ORDER BY fe.occurred_at DESC, fe.id DESC
LIMIT :limit
SQL;

        $parameters['limit'] = $query->limit;
        $readMark = $query->upToId ?? Uuid::uuid7()->toString();
        $cacheable = $firstPage && $viewerId === null && $query->preferences->isDefault();
        // A guest's first page reads what every guest read in the last 30 s - with the mark it was read with
        $read = $this->guestCache->read(
            $cacheable,
            $sql,
            array_diff_key($parameters, ['now' => true, 'notBefore' => true, 'upToId' => true]),
            fn (): array => [
                'readMark' => $readMark,
                'rows' => $this->database->executeQuery($sql, $parameters)->fetchAllAssociative(),
            ],
        );

        $utc = new DateTimeZone('UTC');
        $rows = [];

        foreach ($read['rows'] as $row) {
            /** @var array{id: string, kind: string, occurred_at: string, weight: int|string, facts: string, actor_id: null|string, participant_ids: string, actor_country: null|string, pieces_count: null|int|string, actor_private: null|bool, puzzle_id: null|string, seconds_to_solve: null|int|string, people: int|string, has_photo: null|bool, at_event: bool} $row */
            /** @var array<mixed> $facts */
            $facts = Json::decode($row['facts'], forceArrays: true);
            /** @var list<string> $participants */
            $participants = Json::decode($row['participant_ids'], forceArrays: true);

            $rows[] = new FeedCandidate(
                id: $row['id'],
                kind: FeedEventKind::from($row['kind']),
                occurredAt: new DateTimeImmutable($row['occurred_at'], $utc),
                weight: (int) $row['weight'],
                facts: FeedFacts::fromArray($facts),
                actorId: $row['actor_id'] !== null ? strtolower($row['actor_id']) : null,
                // A private viewer's own rows are theirs: never masked for them
                actorMasked: $row['actor_private'] === true && $row['actor_id'] !== $viewerId,
                participantIds: array_map('strtolower', $participants),
                actorCountry: $row['actor_country'] !== null ? strtolower($row['actor_country']) : null,
                piecesCount: $row['pieces_count'] !== null ? (int) $row['pieces_count'] : null,
                puzzleId: $row['puzzle_id'],
                seconds: $row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null,
                people: (int) $row['people'],
                hasPhoto: $row['has_photo'] === true,
                atEvent: $row['at_event'],
            );
        }

        return ['rows' => $rows, 'readMark' => $read['readMark']];
    }

    /**
     * How many rows written after `$query->writtenAfterId` the same reading would bring - the "↑ N new" pill, counted up to
     * `$query->limit` (the pill says "99+" above). Live, never cached: GetHomeFeedRows::page() with the same query brings
     * exactly these rows.
     */
    public function countNewer(FeedQuery $query): int
    {
        [$where, $parameters] = $this->conditions($query);

        $sql = <<<SQL
SELECT COUNT(*) FROM (
SELECT 1
FROM feed_event fe
LEFT JOIN player actor ON actor.id = fe.actor_id
LEFT JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id
LEFT JOIN sell_swap_list_item ssli ON ssli.id = fe.listing_id
LEFT JOIN competition_round cr ON cr.id = fe.competition_round_id
LEFT JOIN puzzle p ON p.id = COALESCE(pst.puzzle_id, ssli.puzzle_id)
LEFT JOIN competition c ON c.id = fe.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)
WHERE {$where}
LIMIT :limit
) newer
SQL;

        $parameters['limit'] = $query->limit;

        /** @var int|string $count */
        $count = $this->database->executeQuery($sql, $parameters)->fetchOne();

        return (int) $count;
    }

    /**
     * "Since you were here" (D20, signed in, All chip, first page): what came after the viewer's seen mark - finishes of
     * people they follow, those of them that are personal bests, and listings of puzzles on their wishlist. One
     * statement; the viewer's own rows never count.
     *
     * @param FeedQuery $following the Following chip's query with `after` = the seen mark
     * @param FeedQuery $market the Market chip's query with the same `after`
     * @return array{followed: int, personal_bests: int, wishlist: int}
     */
    public function sinceSummary(FeedQuery $following, FeedQuery $market): array
    {
        [$followedWhere, $parameters] = $this->conditions($following);
        [$marketWhere, $marketParameters] = $this->conditions($market);
        $own = $following->viewerId !== null && Uuid::isValid($following->viewerId)
            ? 'fe.actor_id <> CAST(:viewerId AS UUID)'
            : 'true';
        $onWishlist = WishedPuzzle::inOffer('CAST(:viewerId AS UUID)', 'ssli.id', $this->secretPuzzlesOnLists->sqlFoundBy('offered'));
        // Cut the scan before the joins: only listings and rows of followed people can count (GIN on participant_ids,
        // the (kind, occurred_at) index) - not every row since the mark through every join and subquery
        $candidates = "(fe.kind = 'listing' OR " . self::participantsOverlap(self::uuids($following->followedIds)) . ')';

        $sql = <<<SQL
SELECT
    COUNT(*) FILTER (WHERE {$followedWhere} AND {$own}) AS followed,
    COUNT(*) FILTER (WHERE {$followedWhere} AND {$own} AND fe.facts ->> 'pb_previous' IS NOT NULL) AS personal_bests,
    COUNT(*) FILTER (WHERE {$marketWhere} AND {$onWishlist}) AS wishlist
FROM feed_event fe
LEFT JOIN player actor ON actor.id = fe.actor_id
LEFT JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id
LEFT JOIN sell_swap_list_item ssli ON ssli.id = fe.listing_id
LEFT JOIN competition_round cr ON cr.id = fe.competition_round_id
LEFT JOIN puzzle p ON p.id = COALESCE(pst.puzzle_id, ssli.puzzle_id)
LEFT JOIN competition c ON c.id = fe.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)
WHERE fe.occurred_at > CAST(:afterAt AS TIMESTAMP) AND fe.occurred_at <= :now
    AND {$candidates}
SQL;

        /** @var array{followed: int|string, personal_bests: int|string, wishlist: int|string} $row */
        $row = $this->database->executeQuery($sql, [...$marketParameters, ...$parameters])->fetchAssociative();

        return [
            'followed' => (int) $row['followed'],
            'personal_bests' => (int) $row['personal_bests'],
            'wishlist' => (int) $row['wishlist'],
        ];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function conditions(FeedQuery $query): array
    {
        $viewerId = self::uuidOrNull($query->viewerId);
        $preferences = $query->preferences;
        $parameters = [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'notBefore' => $query->notBefore->format('Y-m-d H:i:s'),
            'viewerId' => $viewerId,
        ];

        $where = ['fe.occurred_at >= :notBefore', 'fe.occurred_at <= :now'];

        if ($query->before !== null) {
            $where[] = '(fe.occurred_at, fe.id) < (CAST(:beforeAt AS TIMESTAMP), CAST(:beforeId AS UUID))';
            $parameters['beforeAt'] = $query->before->sqlTimestamp();
            $parameters['beforeId'] = $query->before->id;
        }

        if ($query->after !== null) {
            $where[] = '(fe.occurred_at, fe.id) > (CAST(:afterAt AS TIMESTAMP), CAST(:afterId AS UUID))';
            $parameters['afterAt'] = $query->after->sqlTimestamp();
            $parameters['afterId'] = $query->after->id;
        }

        // The viewer's own rows: tracked by them or with them in the pair/team (a private tracker stays masked)
        if ($query->writtenAfterId !== null && Uuid::isValid($query->writtenAfterId)) {
            $where[] = 'fe.id > CAST(:writtenAfterId AS UUID)';
            $parameters['writtenAfterId'] = strtolower($query->writtenAfterId);
        }

        if ($query->upToId !== null && Uuid::isValid($query->upToId)) {
            $where[] = 'fe.id <= CAST(:upToId AS UUID)';
            $parameters['upToId'] = strtolower($query->upToId);
        }

        // A group card's rows (hub_feed_group): validated uuids as one array parameter - the statement text stays the same
        if ($query->ids !== []) {
            $where[] = 'fe.id = ANY(CAST(:ids AS UUID[]))';
            $parameters['ids'] = '{' . implode(',', self::uuids($query->ids)) . '}';
        }

        $own = $viewerId !== null ? self::participantsOverlap([$viewerId]) : 'false';
        $followed = self::participantsOverlap(self::uuids($query->followedIds));
        // A puzzle hidden by hand (approved, in no round) is no competition's secret, but its name waits for its date too
        $notSecret = '(' . PuzzleSecrecy::sqlNotSecret('p') . ' AND (p.hide_until IS NULL OR p.hide_until <= :now::timestamp))';
        $competitionVisible = 'fe.competition_id IS NOT NULL AND ' . IsCompetitionPubliclyVisible::SQL_CONDITION;
        $photoShown = $this->photoShownSql($viewerId);

        // A finish: not needing verification, still finished and no relay leg (an edit may have made it one since it
        // was written), puzzle not secret, its tracker public for the viewer (or the viewer), nobody blocked in it
        $finishVisible = "fe.kind = 'finish' AND pst.suspicious = false AND pst.player_id IS NOT NULL"
            . " AND pst.pieces_placed IS NULL AND pst.relay_result_id IS NULL AND {$notSecret}"
            . " AND ({$this->privateProfileAccess->sqlIsPublic('actor')} OR {$own})"
            . $this->hiddenPlayers->sqlExclude('pst.player_id')
            . $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        // A listing: the marketplace's rule + the feed's exclusions (D-listing)
        $listingVisible = "fe.kind = 'listing' AND ssli.published_on_marketplace = true AND ssli.reserved = false AND {$notSecret}"
            . ($viewerId !== null ? ' AND ssli.player_id <> CAST(:viewerId AS UUID)' : '')
            . " AND {$this->privateProfileAccess->sqlIsPublic('actor')} AND actor.marketplace_banned = false"
            . $this->secretPuzzlesOnLists->sqlOfferForAnybody('ssli')
            . $this->hiddenPlayers->sqlExclude('ssli.player_id');

        $roundVisible = "fe.kind = 'round_results' AND cr.results_published_at IS NOT NULL AND {$competitionVisible}";

        $onWishlist = $viewerId !== null
            ? WishedPuzzle::inOffer('CAST(:viewerId AS UUID)', 'ssli.id', $this->secretPuzzlesOnLists->sqlFoundBy('offered'))
            : 'false';

        $pieces = 'true';

        if ($preferences->pieceBuckets !== null) {
            $pieces = '(' . implode(' OR ', array_map(
                static fn (FeedPieceBucket $bucket): string => $bucket->sqlCondition('fe.pieces_count'),
                $preferences->pieceBuckets,
            )) . ')';
        }

        // The Records chip: a puzzle record, a personal best on the piece count, a top 3 of 10+ - "beat own time" on one
        // puzzle alone is no record (it stays a fact on the card in All)
        $recordFact = "(fe.facts ->> 'puzzle_record' IS NOT NULL OR fe.facts ->> 'pb_previous' IS NOT NULL"
            . " OR (CAST(fe.facts ->> 'rank' AS INT) <= 3 AND CAST(fe.facts ->> 'of' AS INT) >= " . FeedWeight::MIN_SOLVERS_TOP3 . '))';

        $kindOf = match ($query->chip) {
            FeedChip::All => $this->allChip($query, $own, $followed, $pieces, $onWishlist, $finishVisible, $listingVisible, $roundVisible),
            FeedChip::Following => "({$finishVisible} AND {$followed} AND {$pieces})",
            FeedChip::Photos => "({$finishVisible} AND pst.finished_puzzle_photo IS NOT NULL AND {$photoShown})",
            FeedChip::Records => "(({$finishVisible} AND {$recordFact}) OR ({$roundVisible}))",
            FeedChip::Market => "({$listingVisible})",
            FeedChip::Events => "(({$finishVisible} AND {$competitionVisible}) OR ({$roundVisible}))",
        };

        $where[] = $kindOf;

        $hidden = self::uuids($preferences->hiddenPlayerIds);

        if ($hidden !== []) {
            $where[] = 'NOT ' . self::participantsOverlap($hidden);
        }

        return [implode("\n    AND ", $where), $parameters];
    }

    private function allChip(FeedQuery $query, string $own, string $followed, string $pieces, string $onWishlist, string $finishVisible, string $listingVisible, string $roundVisible): string
    {
        $preferences = $query->preferences;

        $from = match ($preferences->finishesFrom) {
            FeedFinishesFrom::Everyone => 'true',
            FeedFinishesFrom::MyCountry => $query->viewerCountry !== null
                ? 'fe.actor_country = ' . $this->database->quote(strtolower($query->viewerCountry))
                : 'true',
            FeedFinishesFrom::Following => 'false',
        };

        // Rare moments obey only their kind switch, never "Finishes from" - the best of everyone reaches everybody
        $rare = [];

        if ($preferences->isOn(FeedCardKind::Records)) {
            $rare[] = "fe.facts ->> 'puzzle_record' IS NOT NULL";
        }

        if ($preferences->isOn(FeedCardKind::Milestones)) {
            $rare[] = "fe.facts ->> 'nth_result' IS NOT NULL OR fe.facts ->> 'pieces_milestone' IS NOT NULL OR fe.facts ->> 'first_of_pieces' IS NOT NULL";
        }

        $rareSql = $rare === [] ? 'false' : '(fe.weight >= ' . FeedWeight::RARE . ' AND (' . implode(' OR ', $rare) . '))';

        $parts = ["({$finishVisible} AND (({$from} AND {$pieces}) OR {$own} OR {$followed} OR {$rareSql}))"];

        // Listings in All: only the viewer's wishlist matches (guests: none)
        if ($query->viewerId !== null && $preferences->isOn(FeedCardKind::Wishlist)) {
            $parts[] = "({$listingVisible} AND {$onWishlist})";
        }

        if ($preferences->isOn(FeedCardKind::Events)) {
            $parts[] = "({$roundVisible})";
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    private function columns(FeedQuery $query): string
    {
        $viewerId = self::uuidOrNull($query->viewerId);
        $photoShown = $this->photoShownSql($viewerId);
        $onWishlist = $viewerId !== null
            ? WishedPuzzle::inOffer('CAST(:viewerId AS UUID)', 'ssli.id', $this->secretPuzzlesOnLists->sqlFoundBy('offered'))
            : 'false';
        $memberPrivate = $this->privateProfileAccess->sqlIsPrivate('member');
        $competitionVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        // A series pick without an edition (the result's series alone): the series public
        $seriesPickVisible = 'pst.competition_series_id IS NOT NULL AND cs.approved_at IS NOT NULL AND cs.rejected_at IS NULL AND cs.is_draft = false';
        // "Finish photos" off: no big photos, a photo finish counts as plain (the Photos chip still asks for them)
        $photosOn = $query->chip === FeedChip::Photos || $query->preferences->isOn(FeedCardKind::Photos) ? 'true' : 'false';

        return <<<SQL
fe.id,
    fe.kind,
    fe.occurred_at,
    fe.weight,
    fe.facts,
    fe.actor_id,
    fe.participant_ids,
    fe.pieces_count,
    actor.name AS actor_name,
    actor.code AS actor_code,
    actor.avatar AS actor_avatar,
    actor.country AS actor_country,
    {$this->privateProfileAccess->sqlIsPrivate('actor')} AS actor_private,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS puzzle_image_ratio,
    (SELECT m.name FROM manufacturer m WHERE m.id = p.manufacturer_id) AS brand_name,
    pst.id AS time_id,
    pst.seconds_to_solve,
    pst.puzzling_type,
    pst.comment,
    pst.finished_at,
    CASE WHEN pst.team IS NOT NULL THEN (
        SELECT JSON_AGG(JSON_BUILD_OBJECT(
            'player_id', member.id,
            'name', COALESCE(member.name, slot.puzzler ->> 'player_name'),
            'code', member.code,
            'avatar', member.avatar,
            'country', member.country,
            'private', COALESCE({$memberPrivate}, false)
        ) ORDER BY slot.ordinality)
        FROM json_array_elements(pst.team -> 'puzzlers') WITH ORDINALITY AS slot(puzzler, ordinality)
        LEFT JOIN player member ON member.id = CAST(NULLIF(slot.puzzler ->> 'player_id', '') AS UUID)
        WHERE slot.puzzler ->> 'anonymous_slot' IS NULL
    ) END AS members,
    CASE WHEN {$photosOn} AND pst.id IS NOT NULL AND pst.finished_puzzle_photo IS NOT NULL AND {$photoShown} THEN (
        SELECT JSON_AGG(photo.path ORDER BY photo.position) FROM (
            SELECT rp.path, rp.position FROM result_photo rp WHERE rp.puzzle_solving_time_id = pst.id
            UNION ALL
            SELECT pst.finished_puzzle_photo, -1 WHERE NOT EXISTS (SELECT 1 FROM result_photo rp2 WHERE rp2.puzzle_solving_time_id = pst.id)
        ) photo
    ) END AS photos,
    CASE WHEN fe.competition_id IS NOT NULL AND {$competitionVisible} THEN COALESCE(c.shortcut, c.name) END AS competition_name,
    CASE WHEN fe.competition_id IS NOT NULL AND {$competitionVisible} THEN c.slug END AS competition_slug,
    CASE
        WHEN fe.competition_id IS NOT NULL AND {$competitionVisible} THEN cs.slug
        WHEN fe.competition_id IS NULL AND {$seriesPickVisible} THEN cs.slug
    END AS series_slug,
    CASE WHEN fe.competition_id IS NULL AND {$seriesPickVisible} THEN COALESCE(cs.shortcut, cs.name) END AS series_name,
    ssli.id AS listing_id,
    ssli.box_name,
    ssli.listing_type,
    ssli.price,
    ssli.condition,
    actor.sell_swap_list_settings,
    {$onWishlist} AS on_wishlist,
    cr.name AS round_name,
    cr.generated_name AS round_generated_name,
    cr.slug AS round_slug
SQL;
    }

    private function photoShownSql(null|string $viewerId): string
    {
        $shown = $this->resultPhotosVisibility->sqlShownToOthers('pst', 'p');

        return $viewerId !== null
            ? '(' . ResultPhotosVisibility::sqlEditableBy('pst', "'{$viewerId}'") . " OR {$shown})"
            : $shown;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, OfferedBox> $boxes
     */
    private function hydrate(array $row, null|string $viewerId, array $boxes): FeedRow
    {
        /** @var array{id: string, kind: string, occurred_at: string, weight: int|string, facts: string, actor_id: null|string, participant_ids: string, pieces_count: null|int|string, actor_name: null|string, actor_code: null|string, actor_avatar: null|string, actor_country: null|string, actor_private: null|bool, puzzle_id: null|string, puzzle_name: null|string, puzzle_image: null|string, puzzle_image_ratio: null|string|float, brand_name: null|string, time_id: null|string, seconds_to_solve: null|int|string, puzzling_type: null|string, comment: null|string, finished_at: null|string, members: null|string, photos: null|string, competition_name: null|string, competition_slug: null|string, series_slug: null|string, series_name: null|string, listing_id: null|string, box_name: null|string, listing_type: null|string, price: null|float|string, condition: null|string, sell_swap_list_settings: null|string, on_wishlist: bool, round_name: null|string, round_generated_name: null|string, round_slug: null|string} $row */
        $utc = new DateTimeZone('UTC');

        /** @var array<mixed> $facts */
        $facts = Json::decode($row['facts'], forceArrays: true);
        /** @var list<string> $participants */
        $participants = Json::decode($row['participant_ids'], forceArrays: true);

        $actor = null;

        if ($row['actor_id'] !== null) {
            // A private viewer's own rows are theirs: never masked for them
            $actor = $row['actor_private'] === true && $row['actor_id'] !== $viewerId
                ? FeedMember::masked()
                : new FeedMember($row['actor_id'], $row['actor_name'], $row['actor_code'], $row['actor_avatar'], $row['actor_country'], false);
        }

        $members = [];

        if ($row['members'] !== null) {
            /** @var list<array{player_id: null|string, name: null|string, code: null|string, avatar: null|string, country: null|string, private: bool}> $slots */
            $slots = Json::decode($row['members'], forceArrays: true);

            if ($actor !== null) {
                $members[] = $actor;
            }

            foreach ($slots as $slot) {
                if ($slot['player_id'] !== null && $slot['player_id'] === $row['actor_id']) {
                    continue;
                }

                $members[] = $slot['private'] && $slot['player_id'] !== $viewerId
                    ? FeedMember::masked()
                    : new FeedMember($slot['player_id'], $slot['name'], $slot['code'], $slot['avatar'], $slot['country'], false);
            }
        }

        $currency = null;

        if ($row['sell_swap_list_settings'] !== null && $row['listing_id'] !== null) {
            /** @var array{currency?: null|string, custom_currency?: null|string} $settings */
            $settings = Json::decode($row['sell_swap_list_settings'], forceArrays: true);
            $currency = ($settings['currency'] ?? null) === 'custom' ? ($settings['custom_currency'] ?? null) : ($settings['currency'] ?? null);
        }

        /** @var list<mixed> $decodedPhotos */
        $decodedPhotos = $row['photos'] !== null ? Json::decode($row['photos'], forceArrays: true) : [];
        $photos = array_values(array_filter($decodedPhotos, 'is_string'));

        // An offer of a whole box: nothing of its first puzzle, which can be one that is kept secret
        $box = $boxes[$row['listing_id'] ?? ''] ?? null;

        return new FeedRow(
            id: $row['id'],
            kind: FeedEventKind::from($row['kind']),
            occurredAt: new DateTimeImmutable($row['occurred_at'], $utc),
            weight: (int) $row['weight'],
            facts: FeedFacts::fromArray($facts),
            actorId: $actor?->playerId,
            actor: $actor,
            participantIds: array_map('strtolower', $participants),
            piecesCount: $box === null && $row['pieces_count'] !== null ? (int) $row['pieces_count'] : null,
            puzzleId: $box === null ? $row['puzzle_id'] : null,
            puzzleName: $box->name ?? $row['puzzle_name'],
            puzzleImage: $box === null ? $row['puzzle_image'] : $box->picture(),
            puzzleImageRatio: $box === null && $row['puzzle_image_ratio'] !== null ? (string) $row['puzzle_image_ratio'] : null,
            brandName: $box === null ? $row['brand_name'] : null,
            timeId: $row['time_id'],
            seconds: $row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null,
            puzzlingType: $row['puzzling_type'],
            comment: $row['comment'],
            finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at'], $utc) : null,
            members: $members,
            photos: array_slice($photos, 0, 5),
            competitionName: $row['competition_name'],
            competitionSlug: $row['competition_slug'],
            listingId: $row['listing_id'],
            listingType: $row['listing_type'],
            price: $row['price'] !== null ? (float) $row['price'] : null,
            currency: $currency,
            condition: $row['condition'],
            onWishlist: $row['on_wishlist'],
            roundName: $row['round_name'],
            roundGeneratedName: GeneratedRoundName::fromJson($row['round_generated_name']),
            roundSlug: $row['round_slug'],
            seriesSlug: $row['series_slug'],
            seriesName: $row['series_name'],
            box: $box,
        );
    }

    /**
     * Boolean SQL: the row's people include one of `$ids` - one containment test per id, each answered by the GIN index
     * `custom_feed_event_participants` (a BitmapOr). The ids are validated uuids, inlined.
     *
     * @param list<string> $ids
     */
    private static function participantsOverlap(array $ids): string
    {
        if ($ids === []) {
            return 'false';
        }

        return '(' . implode(' OR ', array_map(
            static fn (string $id): string => "fe.participant_ids @> '[\"{$id}\"]'::jsonb",
            $ids,
        )) . ')';
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private static function uuids(array $ids): array
    {
        return array_values(array_unique(array_map('strtolower', array_filter($ids, static fn (string $id): bool => Uuid::isValid($id)))));
    }

    private static function uuidOrNull(null|string $id): null|string
    {
        return $id !== null && Uuid::isValid($id) ? strtolower($id) : null;
    }
}
