<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\GuestClaimNotFound;
use SpeedPuzzling\Web\Results\GuestClaimCandidate;
use SpeedPuzzling\Web\Results\GuestClaimPreview;
use SpeedPuzzling\Web\Results\GuestLinkDouble;
use SpeedPuzzling\Web\Results\PendingGuestClaim;
use SpeedPuzzling\Web\Results\PuzzlingTeamTime;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\GuestNameFit;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * "Find results with you" (docs/features/pairs-and-teams/guest-claims.md): guests in other people's pairs and teams
 * whose name fits the player.
 *
 * **Whose results are looked at** - never everybody: the people the player puzzled with as registered players, their
 * favourites, and one person the player picked by name or code. A blocked or private person (both ways of a block) is
 * not there at all, so "nothing found" says nothing about them.
 *
 * Results waiting for verification (suspicious) are listed like any other: saying yes makes them the player's own,
 * and their own results show them. A result without a tracker (an imported event result) counts only through a member
 * who confirms.
 */
readonly final class GetGuestClaims
{
    /** A solve both saved: the same puzzle on the same day, at most this many seconds apart (two clocks) */
    public const int SAME_SOLVE_MAX_GAP_SECONDS = 10;
    private const int MAX_CANDIDATES = 30;
    private const int MAX_RESULTS = 100;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * The names the player goes by: the profile's, the ones they are linked under at events, and what they typed.
     *
     * @param list<string> $typed
     */
    public function namesOf(string $playerId, array $typed = []): GuestNameFit
    {
        /** @var list<null|string> $names */
        $names = $this->database->fetchFirstColumn(
            <<<SQL
SELECT name FROM (
    SELECT player.name, 0 AS position FROM player WHERE player.id = :playerId
    UNION ALL
    SELECT DISTINCT participant.name, 1 AS position
    FROM competition_participant participant
    WHERE participant.player_id = :playerId AND participant.deleted_at IS NULL
) names
ORDER BY position
LIMIT 6
SQL,
            ['playerId' => $playerId],
        );

        return GuestNameFit::of([...$typed, ...$names]);
    }

    /**
     * @return list<GuestClaimCandidate>
     */
    public function candidatesFor(string $playerId, GuestNameFit $names, null|string $pickedPartnerId = null): array
    {
        if ($names->isEmpty()) {
            return [];
        }

        $picked = $pickedPartnerId !== null && Uuid::isValid($pickedPartnerId)
            ? 'UNION SELECT CAST(:pickedId AS UUID)'
            : '';
        $fits = GuestNameFit::sqlFits('guest.member_key');
        $partnerVisible = $this->partnerVisible('partner');
        $sameSolve = $this->sameSolveExists('own', 'time', ':playerId');

        /**
         * @var list<array{partner_id: string, partner_name: null|string, partner_code: string, partner_avatar: null|string, partner_country: null|string, guest_key: string, guest_name: string, results_count: int, first_solved_at: string, last_solved_at: string, saved_too_count: int, pending: bool}> $rows
         */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH partners AS (
    SELECT DISTINCT other.player_id AS id
    FROM puzzling_team_member me
    INNER JOIN puzzling_team_member other ON other.team_id = me.team_id AND other.player_id IS NOT NULL AND other.player_id <> me.player_id
    WHERE me.player_id = :playerId
    UNION
    SELECT CAST(favorite.id AS UUID)
    FROM player, json_array_elements_text(player.favorite_players::json) AS favorite(id)
    WHERE player.id = :playerId AND favorite.id ~ '^[0-9a-fA-F-]{36}$'
    UNION
    -- Whoever saved a pair/team result with a guest that is a solve the player saved too (same puzzle, day, ±10 s) -
    -- the partner who only ever saved the player as a guest is in neither list above
    SELECT DISTINCT time.player_id
    FROM puzzle_solving_time own
    INNER JOIN puzzle_solving_time time ON time.puzzle_id = own.puzzle_id AND time.player_id IS NOT NULL AND time.puzzling_team_id IS NOT NULL
    WHERE own.player_id = :playerId AND time.player_id <> :playerId
        AND {$this->sameSolveCondition('own', 'time')}
        AND EXISTS (SELECT 1 FROM puzzling_team_member guest WHERE guest.team_id = time.puzzling_team_id AND guest.player_id IS NULL)
    {$picked}
)
SELECT
    partner.id AS partner_id,
    partner.name AS partner_name,
    partner.code AS partner_code,
    partner.avatar AS partner_avatar,
    partner.country AS partner_country,
    guest.member_key AS guest_key,
    MIN(guest.guest_name) AS guest_name,
    COUNT(DISTINCT time.id) AS results_count,
    MIN(COALESCE(time.finished_at, time.tracked_at)) AS first_solved_at,
    MAX(COALESCE(time.finished_at, time.tracked_at)) AS last_solved_at,
    COUNT(DISTINCT time.id) FILTER (WHERE {$sameSolve}) AS saved_too_count,
    EXISTS (
        SELECT 1 FROM guest_link_request pending
        WHERE pending.requester_id = partner.id AND pending.target_id = :playerId AND pending.guest_key = guest.member_key AND pending.resolved_at IS NULL
    ) AS pending
FROM partners
INNER JOIN player partner ON partner.id = partners.id AND partner.id <> :playerId
INNER JOIN puzzling_team_member partner_member ON partner_member.player_id = partner.id
INNER JOIN puzzling_team_member guest ON guest.team_id = partner_member.team_id AND guest.player_id IS NULL
INNER JOIN puzzle_solving_time time ON time.puzzling_team_id = guest.team_id
INNER JOIN puzzle ON puzzle.id = time.puzzle_id
WHERE {$fits}
    -- Not the player's results yet: a result waiting for verification is shown to them only once it is
    AND time.suspicious = false
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= CAST(:now AS TIMESTAMP))
    AND NOT EXISTS (SELECT 1 FROM puzzling_team_member already WHERE already.team_id = guest.team_id AND already.player_id = :playerId)
    -- "No" was said to exactly this: never offered again
    AND NOT EXISTS (
        SELECT 1 FROM guest_link_request declined
        WHERE declined.requester_id = partner.id AND declined.target_id = :playerId AND declined.guest_key = guest.member_key AND declined.accepted = false AND declined.asked_by = 'guest'
    )
    {$partnerVisible}
    {$this->hiddenPlayers->sqlExcludeTeam('time.team')}
GROUP BY partner.id, partner.name, partner.code, partner.avatar, partner.country, guest.member_key
ORDER BY saved_too_count DESC, results_count DESC, guest.member_key
LIMIT :limit
SQL,
            [
                'playerId' => $playerId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'limit' => self::MAX_CANDIDATES,
                ...$names->parameters(),
                ...($picked !== '' ? ['pickedId' => $pickedPartnerId] : []),
            ],
        );

        return array_map(static fn (array $row): GuestClaimCandidate => new GuestClaimCandidate(
            partnerId: $row['partner_id'],
            partnerLabel: PlayerDisplayName::of($row['partner_name'], $row['partner_code']),
            partnerAvatar: $row['partner_avatar'],
            partnerCountry: $row['partner_country'],
            guestKey: $row['guest_key'],
            guestName: $row['guest_name'],
            resultsCount: (int) $row['results_count'],
            firstSolvedAt: new DateTimeImmutable($row['first_solved_at']),
            lastSolvedAt: new DateTimeImmutable($row['last_solved_at']),
            savedTooCount: (int) $row['saved_too_count'],
            pending: (bool) $row['pending'],
        ), $rows);
    }

    /**
     * How many guests fit - for the shortcuts that lead to the page (Pairs & teams, Review your results).
     */
    public function countFor(string $playerId): int
    {
        return count(array_filter(
            $this->candidatesFor($playerId, $this->namesOf($playerId)),
            static fn (GuestClaimCandidate $candidate): bool => $candidate->pending === false,
        ));
    }

    /**
     * What asking about one guest of one person would change: the results it is about and the solves both saved.
     *
     * @throws GuestClaimNotFound
     */
    public function preview(string $playerId, string $partnerId, string $guestKey): GuestClaimPreview
    {
        if (Uuid::isValid($partnerId) === false || str_starts_with($guestKey, 'g:') === false || strtolower($partnerId) === strtolower($playerId)) {
            throw new GuestClaimNotFound();
        }

        $partnerVisible = $this->partnerVisible('partner');

        /** @var array{name: null|string, code: string, guest_name: null|string, pending: bool}|false $partner */
        $partner = $this->database->fetchAssociative(
            <<<SQL
SELECT
    partner.name,
    partner.code,
    (
        SELECT guest.guest_name
        FROM puzzling_team_member guest
        INNER JOIN puzzling_team_member member ON member.team_id = guest.team_id AND member.player_id = partner.id
        WHERE guest.member_key = :guestKey AND guest.player_id IS NULL
        LIMIT 1
    ) AS guest_name,
    EXISTS (
        SELECT 1 FROM guest_link_request pending
        WHERE pending.requester_id = partner.id AND pending.target_id = :playerId AND pending.guest_key = :guestKey AND pending.resolved_at IS NULL
    ) AS pending
FROM player partner
WHERE partner.id = :partnerId
    {$partnerVisible}
SQL,
            ['partnerId' => $partnerId, 'playerId' => $playerId, 'guestKey' => $guestKey],
        );

        if ($partner === false || $partner['guest_name'] === null) {
            throw new GuestClaimNotFound();
        }

        return new GuestClaimPreview(
            partnerId: strtolower($partnerId),
            partnerLabel: PlayerDisplayName::of($partner['name'], $partner['code']),
            guestKey: $guestKey,
            guestName: $partner['guest_name'],
            results: $this->resultsWithGuest($partnerId, $guestKey, withUnverified: false),
            doubles: $this->doubles($partnerId, $guestKey, $playerId),
            pending: (bool) $partner['pending'],
        );
    }

    /**
     * The results of the member's pairs/teams with the guest - exactly what saying yes changes (guestToPlayer()).
     *
     * @return list<PuzzlingTeamTime>
     */
    public function resultsWithGuest(string $memberPlayerId, string $guestKey, bool $withUnverified): array
    {
        // Results waiting for verification are the member's to see; the player sees them once they are theirs
        $unverified = $withUnverified ? '' : 'AND time.suspicious = false';

        /**
         * @var list<array{
         *     time_id: string, seconds_to_solve: null|int, solved_at: string, finished_at_precision: null|string, first_attempt: bool, unboxed: bool, suspicious: bool,
         *     pieces_placed: null|int, time_limit_seconds: null|int, finished_later_seconds: null|int,
         *     puzzle_id: string, puzzle_name: string, pieces_count: int, puzzle_image: null|string, manufacturer_name: string,
         *     relay_total_seconds: null|int, relay_puzzle_count: int,
         * }> $times
         */
        $times = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    time.id AS time_id,
    time.seconds_to_solve,
    COALESCE(time.finished_at, time.tracked_at) AS solved_at,
    time.finished_at_precision,
    time.first_attempt,
    time.unboxed,
    time.suspicious,
    time.pieces_placed,
    time.time_limit_seconds,
    time.finished_later_seconds,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.pieces_count,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > CAST(:now AS TIMESTAMP) THEN NULL ELSE puzzle.image END AS puzzle_image,
    manufacturer.name AS manufacturer_name,
    -- A relay result has no time of its own: the team's total and how many puzzles (GetPuzzlingTeamDetail::times())
    relay_result.seconds AS relay_total_seconds,
    CASE WHEN time.relay_result_id IS NOT NULL THEN (SELECT COUNT(*) FROM puzzle_solving_time leg WHERE leg.relay_result_id = time.relay_result_id) ELSE 0 END AS relay_puzzle_count
FROM puzzling_team_member guest
INNER JOIN puzzling_team_member member ON member.team_id = guest.team_id AND member.player_id = :memberId
INNER JOIN puzzle_solving_time time ON time.puzzling_team_id = guest.team_id
INNER JOIN puzzle ON puzzle.id = time.puzzle_id
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
LEFT JOIN relay_result ON relay_result.id = time.relay_result_id
WHERE guest.member_key = :guestKey AND guest.player_id IS NULL
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= CAST(:now AS TIMESTAMP))
    {$unverified}
    {$this->hiddenPlayers->sqlExcludeTeam('time.team')}
-- A solve date is a day: results of one day go by the moment they were logged
ORDER BY CAST(COALESCE(time.finished_at, time.tracked_at) AS DATE) DESC, time.tracked_at DESC, time.id DESC
LIMIT :limit
SQL,
            [
                'memberId' => $memberPlayerId,
                'guestKey' => $guestKey,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'limit' => self::MAX_RESULTS,
            ],
        );

        return array_map(static fn (array $time): PuzzlingTeamTime => new PuzzlingTeamTime(
            timeId: $time['time_id'],
            puzzleId: $time['puzzle_id'],
            puzzleName: $time['puzzle_name'],
            manufacturerName: $time['manufacturer_name'],
            piecesCount: $time['pieces_count'],
            puzzleImage: $time['puzzle_image'],
            time: $time['seconds_to_solve'],
            solvedAt: new DateTimeImmutable($time['solved_at']),
            firstAttempt: $time['first_attempt'],
            unboxed: $time['unboxed'],
            suspicious: $time['suspicious'],
            datePrecision: DatePrecision::ofStored($time['finished_at_precision']),
            piecesPlaced: $time['pieces_placed'],
            finishedLaterSeconds: $time['finished_later_seconds'],
            relayTotalSeconds: $time['relay_total_seconds'],
            relayPuzzleCount: $time['relay_puzzle_count'],
            timeLimitSeconds: $time['time_limit_seconds'],
        ), $times);
    }

    /**
     * Solves the member saved with the guest that the player saved too, as their own result: the same puzzle on the
     * same day, at most SAME_SOLVE_MAX_GAP_SECONDS apart. Each own copy once, against the closest of the member's.
     * Read before the guest becomes the player (AnswerGuestLinkHandler) - afterwards the two are in one history.
     *
     * @return list<GuestLinkDouble>
     */
    public function doubles(string $memberPlayerId, string $guestKey, string $playerId, null|DateTimeImmutable $savedBy = null): array
    {
        $sameSolve = $this->sameSolveExists('own', 'kept', 'own.player_id');
        // Asked weeks ago: only the copies that were there to see when the player asked
        $savedByCondition = $savedBy === null ? '' : 'AND own.tracked_at <= CAST(:savedBy AS TIMESTAMP)';

        /**
         * @var list<array{own_id: string, kept_id: string, puzzle_id: string, puzzle_name: string, own_seconds: null|int, kept_seconds: null|int, solved_at: string, removable: bool}> $rows
         */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT DISTINCT ON (own.id)
    own.id AS own_id,
    kept.id AS kept_id,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    own.seconds_to_solve AS own_seconds,
    kept.seconds_to_solve AS kept_seconds,
    COALESCE(kept.finished_at, kept.tracked_at) AS solved_at,
    (
        COALESCE(TRIM(own.comment), '') = ''
        AND own.finished_puzzle_photo IS NULL
        AND NOT EXISTS (SELECT 1 FROM result_photo photo WHERE photo.puzzle_solving_time_id = own.id)
        -- An event's result is the event's (a series pick too), and another registered person's result is theirs too
        AND own.competition_id IS NULL
        AND own.competition_round_id IS NULL
        AND own.competition_series_id IS NULL
        -- What others wrote or applauded goes with the copy - such a copy is the player's to decide about
        AND NOT EXISTS (SELECT 1 FROM result_comment comment WHERE comment.solving_time_id = own.id)
        AND NOT EXISTS (SELECT 1 FROM result_reaction reaction WHERE reaction.solving_time_id = own.id)
        -- A first try or an unboxed solve the kept result does not say would be lost
        AND (own.first_attempt = false OR kept.first_attempt = true)
        AND (own.unboxed = false OR kept.unboxed = true)
        AND (own.puzzling_team_id IS NULL OR NOT EXISTS (
            SELECT 1 FROM puzzling_team_member other
            WHERE other.team_id = own.puzzling_team_id AND other.player_id IS NOT NULL AND other.player_id <> own.player_id
        ))
    ) AS removable
FROM puzzling_team_member guest
INNER JOIN puzzling_team_member member ON member.team_id = guest.team_id AND member.player_id = :memberId
INNER JOIN puzzle_solving_time kept ON kept.puzzling_team_id = guest.team_id
INNER JOIN puzzle_solving_time own ON own.puzzle_id = kept.puzzle_id AND own.player_id = :playerId AND own.id <> kept.id
INNER JOIN puzzle ON puzzle.id = kept.puzzle_id
WHERE guest.member_key = :guestKey AND guest.player_id IS NULL
    AND {$sameSolve}
    AND (own.puzzling_team_id IS NULL OR own.puzzling_team_id <> kept.puzzling_team_id)
    {$savedByCondition}
ORDER BY own.id, ABS(own.seconds_to_solve - kept.seconds_to_solve), kept.id
SQL,
            [
                'memberId' => $memberPlayerId,
                'guestKey' => $guestKey,
                'playerId' => $playerId,
                ...($savedBy === null ? [] : ['savedBy' => $savedBy->format('Y-m-d H:i:s')]),
            ],
        );

        return array_map(static fn (array $row): GuestLinkDouble => new GuestLinkDouble(
            ownTimeId: $row['own_id'],
            keptTimeId: $row['kept_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            ownSeconds: $row['own_seconds'],
            keptSeconds: $row['kept_seconds'],
            solvedAt: new DateTimeImmutable($row['solved_at']),
            removable: $row['removable'],
        ), $rows);
    }

    /**
     * The claims the player sent that still wait for the other person.
     *
     * @return list<PendingGuestClaim>
     */
    public function pendingOf(string $playerId): array
    {
        /** @var list<array{id: string, partner_id: string, partner_name: null|string, partner_code: string, guest_name: string, requested_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT request.id, partner.id AS partner_id, partner.name AS partner_name, partner.code AS partner_code, request.guest_name, request.requested_at
FROM guest_link_request request
INNER JOIN player partner ON partner.id = request.requester_id
WHERE request.target_id = :playerId AND request.asked_by = 'guest' AND request.resolved_at IS NULL
    {$this->partnerVisible('partner')}
ORDER BY request.requested_at DESC
SQL,
            ['playerId' => $playerId],
        );

        return array_map(static fn (array $row): PendingGuestClaim => new PendingGuestClaim(
            requestId: $row['id'],
            partnerId: $row['partner_id'],
            // They were picked by the player, who saw them - named like on the list they were picked from
            partnerLabel: PlayerDisplayName::of($row['partner_name'], $row['partner_code']),
            guestName: $row['guest_name'],
            requestedAt: new DateTimeImmutable($row['requested_at']),
        ), $rows);
    }

    /**
     * The person whose results are shown: visible to the viewer (not blocked either way, not private to them).
     */
    private function partnerVisible(string $alias): string
    {
        return $this->hiddenPlayers->sqlExclude("{$alias}.id") . " AND {$this->privateProfileAccess->sqlIsPublic($alias)}";
    }

    /**
     * The same solve saved by two people: same puzzle, same day, both timed, at most SAME_SOLVE_MAX_GAP_SECONDS apart.
     * `$own` = the player's result (an alias, or EXISTS over the player's results when `$ownerExpression` is given).
     */
    private function sameSolveExists(string $own, string $other, string $ownerExpression): string
    {
        $condition = $this->sameSolveCondition($own, $other);

        if ($ownerExpression === "{$own}.player_id") {
            return $condition;
        }

        return "EXISTS (SELECT 1 FROM puzzle_solving_time {$own} WHERE {$own}.player_id = {$ownerExpression} AND {$own}.id <> {$other}.id AND {$condition})";
    }

    private function sameSolveCondition(string $own, string $other): string
    {
        $gap = self::SAME_SOLVE_MAX_GAP_SECONDS;

        return "{$own}.puzzle_id = {$other}.puzzle_id"
            . " AND CAST(COALESCE({$own}.finished_at, {$own}.tracked_at) AS DATE) = CAST(COALESCE({$other}.finished_at, {$other}.tracked_at) AS DATE)"
            . " AND {$own}.seconds_to_solve IS NOT NULL AND {$other}.seconds_to_solve IS NOT NULL"
            . " AND ABS({$own}.seconds_to_solve - {$other}.seconds_to_solve) <= {$gap}";
    }
}
