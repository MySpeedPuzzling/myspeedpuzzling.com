<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * A puzzle a competition keeps secret does not exist for anybody but its organisers - its pages (detail, suggest a
 * change, report a duplicate, QR codes, marketplace, ...) answer 404 and nothing can be done with it (a time, a
 * collection, a listing, a loan, an EAN, a stopwatch, a duplicate report) - also by someone who has its id. Its
 * organisers (admins, whoever added it, maintainers of a competition with the puzzle in a round) still see it and
 * prepare the event with it - a stopwatch on it too: a running stopwatch is the organiser's own, no stored record
 * anybody else sees, and its time is saved only after the reveal. Until the reveal nobody - organisers included -
 * records anything personal on it (assertWritableBy()): a time, a collection or wishlist item, a listing, a loan.
 *
 * "Kept secret by a competition" = PuzzleSecrecy (a competition's puzzle, hidden) - by default only while the puzzle
 * itself is hidden (hide_until); the strict checks (codes, EANs, rounds) also while only its picture is. An approved
 * placeholder hidden by hand (Ravensburger Puzzle Month - its box link must work) is not.
 */
readonly final class SecretPuzzleAccess
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * @param bool $alsoWhileImageHidden pages that show or prefill the puzzle's codes (a change proposal) - with "hide
     *                                   image only" the codes give the box away
     *
     * @throws PuzzleNotFound
     */
    public function assertVisible(string $puzzleId, bool $alsoWhileImageHidden = false): void
    {
        if ($this->isHiddenFromViewer($puzzleId, $alsoWhileImageHidden)) {
            throw new PuzzleNotFound();
        }
    }

    /**
     * For handlers - the player the message acts for, whoever sent it (web form, API, multiscan).
     *
     * @throws PuzzleNotFound
     */
    public function assertUsableBy(string $puzzleId, null|string $playerId, bool $alsoWhileImageHidden = false): void
    {
        if ($this->isHiddenFromPlayer($puzzleId, $playerId, $alsoWhileImageHidden)) {
            throw new PuzzleNotFound();
        }
    }

    /**
     * The same for a loaded puzzle - no query at all while the puzzle is not hidden (every time, collection, listing
     * of a public puzzle).
     *
     * @throws PuzzleNotFound
     */
    public function assertPuzzleUsableBy(Puzzle $puzzle, null|string $playerId, bool $alsoWhileImageHidden = false): void
    {
        $now = $this->clock->now();

        if (($alsoWhileImageHidden ? $puzzle->isImageHiddenAt($now) : $puzzle->isHiddenAt($now)) === false) {
            return;
        }

        $this->assertUsableBy($puzzle->id->toString(), $playerId, $alsoWhileImageHidden);
    }

    /**
     * Personal records - a time (also relax / tracking, a saved stopwatch, the API), a collection, the wishlist, a
     * sell/swap listing, lending or borrowing: refused for everybody until the reveal. Somebody the puzzle is hidden
     * from does not learn it exists (PuzzleNotFound); its organisers are told when it opens (PuzzleNotRevealedYet).
     *
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function assertWritableBy(string $puzzleId, null|string $playerId): void
    {
        $row = $this->secretRow($puzzleId, false);

        if ($row === null) {
            return;
        }

        if ($this->isHiddenFor($row, $playerId)) {
            throw new PuzzleNotFound();
        }

        throw self::refusal($puzzleId, $row);
    }

    /**
     * When a puzzle a competition keeps secret opens for personal records - null when nothing keeps it. Says nothing
     * about who may see it (isHiddenFromViewer()); for pages that already show the puzzle and want to say when.
     */
    public function pendingReveal(string $puzzleId): null|PuzzleNotRevealedYet
    {
        $row = $this->secretRow($puzzleId, false);

        return $row === null ? null : self::refusal($puzzleId, $row);
    }

    /**
     * pendingReveal() for a list (puzzles selected on a list page) - one statement: the ids a competition still keeps
     * secret, keyed by the (lower-case) id.
     *
     * @param array<string> $puzzleIds
     * @return array<string, true>
     */
    public function pendingRevealAmong(array $puzzleIds): array
    {
        return array_fill_keys(array_keys($this->secretRows($puzzleIds, false)), true);
    }

    /**
     * assertWritableBy() for all puzzles of one save - one statement; the first one refused, in their order, is the answer.
     *
     * @param array<string> $puzzleIds
     *
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function assertAllWritableBy(array $puzzleIds, null|string $playerId): void
    {
        $secret = $this->secretRows($puzzleIds, false);

        foreach ($puzzleIds as $puzzleId) {
            if (isset($secret[strtolower($puzzleId)])) {
                $this->assertWritableBy($puzzleId, $playerId);
            }
        }
    }

    /**
     * The same for a loaded puzzle - no query at all while the puzzle is not hidden.
     *
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function assertPuzzleWritableBy(Puzzle $puzzle, null|string $playerId): void
    {
        if ($puzzle->isHiddenAt($this->clock->now()) === false) {
            return;
        }

        $this->assertWritableBy($puzzle->id->toString(), $playerId);
    }

    /**
     * For a web page: the signed-in viewer.
     *
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function assertWritableByViewer(string $puzzleId): void
    {
        $this->assertWritableBy($puzzleId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
    }

    public function isHiddenFromViewer(string $puzzleId, bool $alsoWhileImageHidden = false): bool
    {
        return $this->isHiddenFromPlayer(
            $puzzleId,
            $this->retrieveLoggedUserProfile->getProfile()?->playerId,
            $alsoWhileImageHidden,
        );
    }

    /**
     * isHiddenFromViewer() for a list (a stopwatch list) - one statement, more only for the secret ones found.
     *
     * @param array<string> $puzzleIds
     * @return array<string, true> the hidden ones, keyed by the (lower-case) id
     */
    public function hiddenFromViewerAmong(array $puzzleIds): array
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $hidden = [];

        foreach ($this->secretRows($puzzleIds, false) as $puzzleId => $row) {
            if ($this->isHiddenFor($row, $playerId)) {
                $hidden[$puzzleId] = true;
            }
        }

        return $hidden;
    }

    /**
     * isHiddenFromPlayer() for a list - one statement, more only for the secret ones found.
     *
     * @param array<string> $puzzleIds
     * @return array<string, true> the hidden ones, keyed by the (lower-case) id
     */
    public function hiddenFromPlayerAmong(array $puzzleIds, null|string $playerId, bool $alsoWhileImageHidden = false): array
    {
        $hidden = [];

        foreach ($this->secretRows($puzzleIds, $alsoWhileImageHidden) as $puzzleId => $row) {
            if ($this->isHiddenFor($row, $playerId)) {
                $hidden[$puzzleId] = true;
            }
        }

        return $hidden;
    }

    /**
     * For a list the player sees as their own (the "Hidden for now" block, docs/features/hidden-results.md §8) - one
     * statement, more only for the secret ones found:
     * - `hidden`: the puzzles kept secret from the player, strictly (also while only the picture is) - named for
     *   nobody it is hidden from;
     * - `pendingReveals`: of the others, those whose reveal still blocks personal records (pendingReveal(): the name is
     *   hidden - "image only" takes times normally), with its moment - never for one hidden from the player.
     * Both keyed by the (lower-case) id.
     *
     * @param array<string> $puzzleIds
     * @return array{hidden: array<string, true>, pendingReveals: array<string, PuzzleNotRevealedYet>}
     */
    public function secretStateAmongFor(array $puzzleIds, null|string $playerId): array
    {
        $hidden = [];
        $pendingReveals = [];
        $now = $this->clock->now();

        foreach ($this->secretRows($puzzleIds, true) as $puzzleId => $row) {
            if ($this->isHiddenFor($row, $playerId)) {
                $hidden[$puzzleId] = true;

                continue;
            }

            // What secretRows(…, false) - and so pendingReveal() / assertWritableBy() - keep: the name still hidden
            if ($row['hide_until'] !== null && new DateTimeImmutable($row['hide_until']) > $now) {
                $pendingReveals[$puzzleId] = self::refusal($puzzleId, $row);
            }
        }

        return ['hidden' => $hidden, 'pendingReveals' => $pendingReveals];
    }

    public function isHiddenFromPlayer(string $puzzleId, null|string $playerId, bool $alsoWhileImageHidden = false): bool
    {
        $row = $this->secretRow($puzzleId, $alsoWhileImageHidden);

        return $row !== null && $this->isHiddenFor($row, $playerId);
    }

    /**
     * The puzzle when a competition keeps it secret now - with who may see it and the round its reveal waits for.
     *
     * @return null|array{
     *     id: string,
     *     added_by: null|string,
     *     competition_ids: null|string,
     *     hide_until: null|string,
     *     round_timezone: null|string,
     *     competition_country: null|string,
     *     series_country: null|string,
     * }
     */
    private function secretRow(string $puzzleId, bool $alsoWhileImageHidden): null|array
    {
        return $this->secretRows([$puzzleId], $alsoWhileImageHidden)[strtolower($puzzleId)] ?? null;
    }

    /**
     * secretRow() for several puzzles in one statement - keyed by the (lower-case) puzzle id, the others left out.
     *
     * @param array<string> $puzzleIds
     * @return array<string, array{
     *     id: string,
     *     added_by: null|string,
     *     competition_ids: null|string,
     *     hide_until: null|string,
     *     round_timezone: null|string,
     *     competition_country: null|string,
     *     series_country: null|string,
     * }>
     */
    private function secretRows(array $puzzleIds, bool $alsoWhileImageHidden): array
    {
        $puzzleIds = array_values(array_unique(array_map(strtolower(...), array_filter($puzzleIds, Uuid::isValid(...)))));

        if ($puzzleIds === []) {
            return [];
        }

        $secret = PuzzleSecrecy::sqlSecret('p');
        $nameHidden = $alsoWhileImageHidden ? 'true' : '(p.hide_until IS NOT NULL AND p.hide_until > :now::timestamp)';
        $revealAt = RoundPuzzleReveal::sqlRevealAt('crp', 'cr');

        /**
         * @var list<array{
         *     id: string,
         *     added_by: null|string,
         *     competition_ids: null|string,
         *     hide_until: null|string,
         *     round_timezone: null|string,
         *     competition_country: null|string,
         *     series_country: null|string,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    p.id::text AS id,
    p.added_by_user_id::text AS added_by,
    p.hide_until,
    (
        SELECT string_agg(DISTINCT cr.competition_id::text, ',')
        FROM competition_round_puzzle crp
        INNER JOIN competition_round cr ON cr.id = crp.round_id
        WHERE crp.puzzle_id = p.id
    ) AS competition_ids,
    reveal_round.timezone AS round_timezone,
    reveal_round.competition_country,
    reveal_round.series_country
FROM puzzle p
LEFT JOIN LATERAL (
    -- The round whose reveal the name waits for: the latest of those hiding it entirely on the whole site (hide_until
    -- is theirs - an "image only" round may reveal later, but not the name)
    SELECT cr.timezone, c.location_country_code AS competition_country, cs.location_country_code AS series_country
    FROM competition_round_puzzle crp
    INNER JOIN competition_round cr ON cr.id = crp.round_id
    INNER JOIN competition c ON c.id = cr.competition_id
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    WHERE crp.puzzle_id = p.id AND crp.hide_until_round_starts AND crp.hides_everywhere
        AND COALESCE(crp.hide_mode, 'entirely') = 'entirely'
    ORDER BY {$revealAt} DESC NULLS FIRST
    LIMIT 1
) reveal_round ON true
WHERE p.id = ANY(CAST(:puzzleIds AS uuid[]))
    AND {$secret}
    AND {$nameHidden}
SQL,
            [
                'puzzleIds' => AmongUuidsFunction::listOf($puzzleIds),
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        );

        $byId = [];

        foreach ($rows as $row) {
            $byId[$row['id']] = $row;
        }

        return $byId;
    }

    /**
     * @param array{hide_until: null|string, round_timezone: null|string, competition_country: null|string, series_country: null|string, ...} $row
     */
    private static function refusal(string $puzzleId, array $row): PuzzleNotRevealedYet
    {
        $revealsAt = $row['hide_until'] !== null ? new DateTimeImmutable($row['hide_until']) : null;

        return new PuzzleNotRevealedYet(
            puzzleId: $puzzleId,
            // A manual reveal not made yet is stored as the far future (CompetitionRoundPuzzle::HIDDEN_UNTIL_REVEALED)
            revealsAt: $revealsAt !== null && $revealsAt < new DateTimeImmutable(CompetitionRoundPuzzle::HIDDEN_UNTIL_REVEALED) ? $revealsAt : null,
            timezone: RoundTimezone::resolve($row['round_timezone'], $row['competition_country'], $row['series_country']),
            timezoneAssumed: RoundTimezone::isAssumed($row['round_timezone'], $row['competition_country'], $row['series_country']),
        );
    }

    /**
     * @param array{added_by: null|string, competition_ids: null|string, ...} $row
     */
    private function isHiddenFor(array $row, null|string $playerId): bool
    {
        if ($playerId === null || Uuid::isValid($playerId) === false) {
            return true;
        }

        // Admins, and whoever added it (a puzzle removed from its round has no competition left to ask)
        if ($row['added_by'] === $playerId || $this->isAdmin($playerId)) {
            return false;
        }

        $permissions = $this->getCompetitionPermissions->forPlayer($playerId);

        foreach (array_filter(explode(',', $row['competition_ids'] ?? '')) as $competitionId) {
            if ($permissions->canEditCompetition($competitionId)) {
                return false;
            }
        }

        return true;
    }

    private function isAdmin(string $playerId): bool
    {
        return $this->database->fetchOne(
            'SELECT 1 FROM player WHERE id = :playerId AND is_admin = true',
            ['playerId' => $playerId],
        ) !== false;
    }
}
