<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\UnofficialResults\HostUnofficialResult;
use SpeedPuzzling\Web\Results\UnofficialResults\PublicUnofficialResult;
use SpeedPuzzling\Web\Results\UnofficialResults\SentUnofficialResult;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultRules;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\UnofficialResultSenderKey;
use SpeedPuzzling\Web\Value\UnofficialResultSource;
use SpeedPuzzling\Web\Value\UnofficialResultStatus;
use SpeedPuzzling\Web\Value\UnofficialResultWindow;

/**
 * The unofficial results of a round (docs/features/online-competitions/venue-parts.md §5), apart from the official ones -
 * never ranked with them, never counted in them:
 * - publicOfRound(): the accepted ones for the round's results page, fastest first (pieces placed after the times,
 *   most first), no place. The player of a row hidden from the viewer (HiddenPlayers) drops the row; a private one the
 *   viewer may not see is masked (PrivateProfileAccess): no link, no id, nothing of the profile - a host's row keeps the
 *   organiser's name like the official results (OfficialEntrantsView) unless the organisers hid it (hidden-names.md), a row the player sent drops the name it was sent
 *   under (their profile's). The page asks
 *   only when the round's official results are published and any accepted row exists (GetEditionRounds'
 *   `has_unofficial_results`) - an untouched round runs no statement more.
 * - forHosts(): every row for the results desk, behind COMPETITION_EDIT (the organiser's view: nobody hidden, nothing
 *   masked - they run the event).
 * - ofSender(): the sender's own ones on the venue's page - their account's, or their browser's secret's.
 * - expiredIds() / keptToTrimIds(): the rows past their retention, for PruneUnofficialResults.
 */
readonly final class GetUnofficialRoundResults
{
    // venue-parts.md §5 "Retention" (Jan, 2026-12-18 / 2026-12-20): 90 days after the window closed the rows never
    // accepted go with their photos; an accepted row stays like an official result and loses its photo, note and
    // browser key
    public const int RETENTION_DAYS = 90;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return list<PublicUnofficialResult>
     */
    public function publicOfRound(string $roundId, null|string $viewerPlayerId): array
    {
        $hidden = $this->hiddenPlayers->sqlExclude('urr.player_id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');
        $accepted = UnofficialResultStatus::Accepted->value;
        $sent = UnofficialResultSource::Sent->value;
        $proven = ParticipantLinkProven::sql('cp');
        $viewer = $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null;
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('cp');

        /** @var list<array{id: string, names: string, name_hidden: bool, seconds: null|int, pieces_placed: null|int, missing_pieces: null|int, player_id: null|string, player_name: null|string, player_code: null|string, player_country: null|string, is_private: null|bool, source: string, opens_player_card: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT urr.id, urr.source, urr.names, urr.seconds, urr.pieces_placed, urr.missing_pieces,
    urr.player_id, p.name AS player_name, p.code AS player_code, p.country AS player_country,
    {$isPrivate} AS is_private,
    COALESCE({$nameHidden}, false) AS name_hidden,
    -- Sent signed in = the sender's own account; a host's row has the account its participant was linked to
    (urr.source = '{$sent}' OR COALESCE(cp.player_id = urr.player_id AND {$proven}, false)) AS opens_player_card
FROM round_unofficial_result urr
LEFT JOIN player p ON p.id = urr.player_id
LEFT JOIN competition_participant cp ON cp.id = urr.participant_id
WHERE urr.round_id = :roundId
    AND urr.status = '{$accepted}'
    {$hidden}
ORDER BY urr.seconds IS NULL, urr.seconds, urr.pieces_placed DESC NULLS LAST, urr.created_at, urr.id
SQL,
            ['roundId' => strtolower($roundId)],
        );

        return array_map(static function (array $row) use ($viewer): PublicUnofficialResult {
            $playerId = $row['player_id'] !== null ? strtolower($row['player_id']) : null;
            $isViewers = $playerId !== null && $playerId === $viewer;
            $masked = $row['name_hidden'] || ($playerId !== null && $row['is_private'] === true && $isViewers === false);
            $names = self::names($row['names']);

            return new PublicUnofficialResult(
                id: $row['id'],
                // A masked row the player sent carries not even the name they sent under (only the partners typed with it)
                names: $masked && ($row['name_hidden'] || $row['source'] !== UnofficialResultSource::Host->value) ? ['', ...array_slice($names, 1)] : $names,
                seconds: $row['seconds'],
                piecesPlaced: $row['pieces_placed'],
                missingPieces: $row['missing_pieces'],
                playerId: $masked ? null : $playerId,
                playerName: $masked ? null : $row['player_name'],
                playerCode: $masked ? null : $row['player_code'],
                playerCountry: $masked ? null : $row['player_country'],
                masked: $masked,
                isViewers: $isViewers,
                opensPlayerCard: $playerId !== null && $masked === false && $row['opens_player_card'],
            );
        }, $rows);
    }

    /**
     * @param callable(string): ?string $photoUrl the presigned link of a stored photo
     * @return list<HostUnofficialResult>
     */
    public function forHosts(string $roundId, callable $photoUrl): array
    {
        /** @var list<array{id: string, names: string, seconds: null|int, pieces_placed: null|int, missing_pieces: null|int, note: null|string, photo_path: null|string, source: string, status: string, on_the_list: bool, account_name: null|string, account_code: null|string, updated_at: string, decided_by_name: null|string, decided_by_code: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT urr.id, urr.names, urr.seconds, urr.pieces_placed, urr.missing_pieces, urr.note, urr.photo_path, urr.source,
    urr.status, urr.on_the_list, urr.updated_at,
    p.name AS account_name, p.code AS account_code,
    d.name AS decided_by_name, d.code AS decided_by_code
FROM round_unofficial_result urr
LEFT JOIN player p ON p.id = urr.player_id
LEFT JOIN player d ON d.id = urr.decided_by_id
WHERE urr.round_id = :roundId
ORDER BY CASE urr.status WHEN 'waiting' THEN 0 WHEN 'accepted' THEN 1 ELSE 2 END,
    urr.seconds IS NULL, urr.seconds, urr.pieces_placed DESC NULLS LAST, urr.created_at, urr.id
SQL,
            ['roundId' => strtolower($roundId)],
        );

        return array_map(static fn (array $row): HostUnofficialResult => new HostUnofficialResult(
            id: $row['id'],
            names: self::names($row['names']),
            seconds: $row['seconds'],
            piecesPlaced: $row['pieces_placed'],
            missingPieces: $row['missing_pieces'],
            note: $row['note'],
            photoUrl: $row['photo_path'] !== null ? $photoUrl($row['photo_path']) : null,
            source: UnofficialResultSource::from($row['source']),
            status: UnofficialResultStatus::from($row['status']),
            onTheList: $row['on_the_list'],
            accountName: $row['account_code'] !== null ? PlayerDisplayName::of($row['account_name'], $row['account_code']) : null,
            updatedAt: new DateTimeImmutable($row['updated_at']),
            decidedByName: $row['decided_by_code'] !== null ? PlayerDisplayName::of($row['decided_by_name'], $row['decided_by_code']) : null,
        ), $rows);
    }

    /**
     * The round's days for sending in and its clock, for the desk's line about the window - null when the round has no
     * online timing (unofficial results are an online round's)
     *
     * @return null|array{days: int, closes_at: null|DateTimeImmutable, names_allowed: int, timezone: string, timezone_assumed: bool}
     */
    public function windowOfRound(string $roundId, DateTimeImmutable $now): null|array
    {
        /** @var false|array{unofficial_days: int, extra_minutes: null|int, stopwatch_status: null|string, stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, minutes_limit: null|int, category: string, team_size: null|int, timezone: null|string, country: null|string, series_country: null|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT o.unofficial_days, o.extra_minutes, cr.stopwatch_status, cr.stopwatch_started_at, cr.stopwatch_stopped_at, cr.minutes_limit, cr.category, cr.team_size,
    cr.timezone, c.location_country_code AS country, cs.location_country_code AS series_country
FROM online_round o
INNER JOIN competition_round cr ON cr.id = o.round_id
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE o.round_id = :roundId
SQL,
            ['roundId' => strtolower($roundId)],
        );

        if ($row === false) {
            return null;
        }

        return [
            'days' => $row['unofficial_days'],
            'closes_at' => UnofficialResultWindow::fromColumns(
                $row['stopwatch_status'],
                $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null,
                $row['stopwatch_stopped_at'] !== null ? new DateTimeImmutable($row['stopwatch_stopped_at']) : null,
                $row['minutes_limit'] ?? 0,
                $row['unofficial_days'],
                $now,
                $row['extra_minutes'],
            ),
            'names_allowed' => UnofficialResultRules::namesAllowed(RoundCategory::from($row['category']), $row['team_size']),
            // The round's own zone, as the send-your-time page says the deadline (GetUnofficialResultRounds)
            'timezone' => RoundTimezone::resolve($row['timezone'], $row['country'], $row['series_country']),
            'timezone_assumed' => RoundTimezone::isAssumed($row['timezone'], $row['country'], $row['series_country']),
        ];
    }

    /**
     * The round's entrants without any result - who a host may add an unofficial result for "from the list"
     *
     * @return array<string, string> participant id => name, by name
     */
    public function participantsWithoutResult(string $roundId): array
    {
        /** @var list<array{id: string, name: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT DISTINCT cp.id, cp.name
FROM competition_participant_round cpr
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
LEFT JOIN competition_team ct ON ct.id = cpr.team_id
WHERE cpr.round_id = :roundId
    AND cp.deleted_at IS NULL
    AND cpr.result_seconds IS NULL AND cpr.result_pieces_placed IS NULL
    AND ct.result_seconds IS NULL AND ct.result_pieces_placed IS NULL
    AND NOT EXISTS (SELECT 1 FROM round_unofficial_result urr WHERE urr.round_id = cpr.round_id AND urr.participant_id = cp.id)
ORDER BY cp.name, cp.id
SQL,
            ['roundId' => strtolower($roundId)],
        );

        $participants = [];

        foreach ($rows as $row) {
            $participants[$row['id']] = $row['name'];
        }

        return $participants;
    }

    /**
     * The sender's own ones among these rounds (their account's, or their browser's secret's), newest first
     *
     * @param list<string> $openRoundIds the rounds whose window is open now - only these can still be changed
     * @return list<SentUnofficialResult>
     */
    public function ofSender(string $organizationId, null|string $playerId, null|string $senderKey, array $openRoundIds): array
    {
        if ($playerId === null && $senderKey === null) {
            return [];
        }

        $sent = UnofficialResultSource::Sent->value;
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;

        /** @var list<array{id: string, round_id: string, round_name: string, competition_name: string, names: string, seconds: null|int, pieces_placed: null|int, note: null|string, has_photo: bool, status: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT urr.id, urr.round_id, cr.name AS round_name, c.name AS competition_name, urr.names, urr.seconds,
    urr.pieces_placed, urr.note, urr.photo_path IS NOT NULL AS has_photo, urr.status
FROM round_unofficial_result urr
INNER JOIN competition_round cr ON cr.id = urr.round_id
INNER JOIN competition c ON c.id = urr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE urr.source = '{$sent}'
    AND (urr.player_id = :playerId OR (urr.sender_key_hash = :keyHash AND (urr.player_id IS NULL OR urr.player_id = :playerId)))
    AND (c.organization_id = :organizationId OR cs.organization_id = :organizationId)
    AND {$visible}
ORDER BY urr.created_at DESC, urr.id
LIMIT 20
SQL,
            [
                'playerId' => $playerId !== null ? strtolower($playerId) : null,
                'keyHash' => $senderKey !== null ? UnofficialResultSenderKey::hash($senderKey) : null,
                'organizationId' => strtolower($organizationId),
            ],
        );

        $open = array_flip(array_map(strtolower(...), $openRoundIds));

        return array_map(static fn (array $row): SentUnofficialResult => new SentUnofficialResult(
            id: $row['id'],
            roundId: $row['round_id'],
            roundName: $row['round_name'],
            competitionName: $row['competition_name'],
            names: self::names($row['names']),
            seconds: $row['seconds'],
            piecesPlaced: $row['pieces_placed'],
            note: $row['note'],
            hasPhoto: $row['has_photo'],
            status: UnofficialResultStatus::from($row['status']),
            windowOpen: isset($open[strtolower($row['round_id'])]),
        ), $rows);
    }

    /**
     * The rows whose retention is over (venue-parts.md §5 "Retention"): those never accepted (waiting, refused),
     * RETENTION_DAYS after the round's window closed (UnofficialResultWindow::closingMoment() - the round's end plus its
     * days; 0 days = the end). A round without an end (never run, or Reset) closes no window - its rows go RETENTION_DAYS
     * after their last change. An accepted row stays as long as the round's official results (Jan, 2026-12-20) - only
     * what the public never sees goes from it at the same moment (keptToTrimIds()).
     *
     * @return list<string>
     */
    public function expiredIds(DateTimeImmutable $now): array
    {
        $accepted = UnofficialResultStatus::Accepted->value;

        return $this->pastRetention($now, "urr.status <> '{$accepted}'");
    }

    /**
     * The accepted rows past RETENTION_DAYS that still hold something the public results never show - the note, the photo,
     * the hash of the sending browser's key (RoundUnofficialResult::keepOnlyWhatIsPublic())
     *
     * @return list<string>
     */
    public function keptToTrimIds(DateTimeImmutable $now): array
    {
        $accepted = UnofficialResultStatus::Accepted->value;

        return $this->pastRetention(
            $now,
            "urr.status = '{$accepted}' AND (urr.note IS NOT NULL OR urr.photo_path IS NOT NULL OR urr.sender_key_hash IS NOT NULL)",
        );
    }

    /**
     * @return list<string>
     */
    private function pastRetention(DateTimeImmutable $now, string $condition): array
    {
        $retention = self::RETENTION_DAYS;

        /** @var list<array{id: string, updated_at: string, minutes_limit: null|int, stopwatch_status: null|string, stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, unofficial_days: null|int, extra_minutes: null|int}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT urr.id, urr.updated_at, cr.minutes_limit, cr.stopwatch_status, cr.stopwatch_started_at, cr.stopwatch_stopped_at,
    o.unofficial_days, o.extra_minutes
FROM round_unofficial_result urr
INNER JOIN competition_round cr ON cr.id = urr.round_id
LEFT JOIN online_round o ON o.round_id = cr.id
WHERE {$condition}
ORDER BY urr.id
SQL,
        );

        $expired = [];

        foreach ($rows as $row) {
            $closedAt = UnofficialResultWindow::closingMoment(
                $row['stopwatch_status'],
                $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null,
                $row['stopwatch_stopped_at'] !== null ? new DateTimeImmutable($row['stopwatch_stopped_at']) : null,
                $row['minutes_limit'] ?? 0,
                $row['unofficial_days'] ?? 0,
                $now,
                $row['extra_minutes'],
            ) ?? new DateTimeImmutable($row['updated_at']);

            if ($now >= $closedAt->modify("+{$retention} days")) {
                $expired[] = $row['id'];
            }
        }

        return $expired;
    }

    /**
     * @return list<string>
     */
    private static function names(string $json): array
    {
        $names = json_decode($json, true);

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }
}
