<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\UnofficialResults;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\RoundUnofficialResult;
use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use SpeedPuzzling\Web\Value\UnofficialResultStatus;

/**
 * The rules every writer of an unofficial result keeps (docs/features/online-competitions/venue-parts.md §5 "Rules"),
 * the handlers' only copy:
 * - names: trimmed, at least one, a solo round one, a pair two at most, a team its expected size at most (8 without one);
 * - a result: a time (1 s … under a day) or the pieces placed (1 … the round's pieces less one), never both, never none;
 * - **one per person and round**: no name of it may be a name of another row of the round that was not refused
 *   (ParticipantNameKey, first and last name swapped too - VenueNameMatcher::keysOf()) - a refused row never blocks the
 *   real person;
 * - **nobody who took part**: a participant of the event whose name is exactly one of the names, or the signed-in
 *   sender's own entry, with an official result (time or pieces) or a Done / time-up pieces on their phone in the round
 *   cannot send one. "Did not start" is exactly who may.
 */
readonly final class UnofficialResultRules
{
    private const int TEAM_NAMES_WITHOUT_SIZE = RoundUnofficialResult::MAX_NAMES;

    public function __construct(
        private Connection $database,
        private VenueNameMatcher $venueNameMatcher,
    ) {
    }

    /**
     * @param list<string> $raw
     * @return list<string>
     * @throws UnofficialResultRefused
     */
    public static function names(array $raw, CompetitionRound $round): array
    {
        $names = [];

        foreach ($raw as $name) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $name));

            if ($name !== '') {
                $names[] = mb_substr($name, 0, RoundUnofficialResult::MAX_NAME_LENGTH);
            }
        }

        if ($names === []) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::NameMissing);
        }

        $most = self::namesAllowed($round->category, $round->teamSize);

        if (count($names) > $most) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::TooManyNames);
        }

        return $names;
    }

    /**
     * How many names a row of the round holds: a solo round one, a pair two, a team its expected size (8 at most and
     * without one)
     */
    public static function namesAllowed(RoundCategory $category, null|int $teamSize): int
    {
        return match ($category) {
            RoundCategory::Solo => 1,
            RoundCategory::Duo => 2,
            RoundCategory::Team => max(1, min(RoundUnofficialResult::MAX_NAMES, $teamSize ?? self::TEAM_NAMES_WITHOUT_SIZE)),
        };
    }

    /**
     * @throws UnofficialResultRefused
     */
    public static function checkResult(null|int $seconds, null|int $piecesPlaced, CompetitionRound $round): void
    {
        if (($seconds === null) === ($piecesPlaced === null)) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::ResultMissing);
        }

        if ($seconds !== null && ($seconds < 1 || $seconds > RoundUnofficialResult::MAX_SECONDS)) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::ResultInvalid);
        }

        if ($piecesPlaced !== null) {
            $pieces = self::piecesOf($round);

            if ($piecesPlaced < 1 || ($pieces !== null && $piecesPlaced >= $pieces)) {
                throw new UnofficialResultRefused(UnofficialResultRefusal::ResultInvalid);
            }
        }
    }

    /**
     * The round's pieces - all its puzzles together; null without a puzzle or with one whose piece count is not known
     * (0 pieces)
     */
    public static function piecesOf(CompetitionRound $round): null|int
    {
        $pieces = 0;

        foreach ($round->roundPuzzles as $roundPuzzle) {
            if ($roundPuzzle->puzzle->piecesCount < 1) {
                return null;
            }

            $pieces += $roundPuzzle->puzzle->piecesCount;
        }

        return $pieces > 0 ? $pieces : null;
    }

    /**
     * The participants of the event whose name is exactly this one (also swapped)
     *
     * @return list<string> their ids
     */
    public function exactParticipants(string $competitionId, string $name): array
    {
        return array_map(
            static fn ($candidate): string => strtolower($candidate->participantId),
            $this->venueNameMatcher->match($competitionId, $name)->exact,
        );
    }

    /**
     * The event's participants (not removed) linked to the player's account
     *
     * @return list<string> their ids
     */
    public function participantsOfPlayer(string $competitionId, string $playerId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT id FROM competition_participant WHERE competition_id = :competitionId AND player_id = :playerId AND deleted_at IS NULL ORDER BY id',
            ['competitionId' => strtolower($competitionId), 'playerId' => strtolower($playerId)],
        );

        return array_map(strtolower(...), $ids);
    }

    /**
     * Whether any of these names belongs to another row of the round already - a refused row holds no name
     *
     * @param list<string> $names
     * @param list<RoundUnofficialResult> $others the round's other rows
     */
    public static function nameIsTaken(array $names, array $others): bool
    {
        $keys = [];

        foreach ($names as $name) {
            foreach (VenueNameMatcher::keysOf($name) as $key) {
                $keys[$key] = true;
            }
        }

        foreach ($others as $other) {
            if ($other->status === UnofficialResultStatus::Refused) {
                continue;
            }

            foreach ($other->names as $name) {
                $key = VenueNameMatcher::keysOf($name)[0] ?? null;

                if ($key !== null && isset($keys[$key])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The event's participants a row of these names stands for: the signed-in sender's own rows, the row a host picked,
     * and every participant whose name is exactly one of the names
     *
     * @param list<string> $names
     * @return list<string> their ids
     */
    public function participantsOfNames(string $competitionId, array $names, null|string $playerId = null, null|string $participantId = null): array
    {
        $listed = $playerId !== null ? $this->participantsOfPlayer($competitionId, $playerId) : [];

        if ($participantId !== null) {
            $listed[] = strtolower($participantId);
        }

        foreach ($names as $name) {
            $listed = [...$listed, ...$this->exactParticipants($competitionId, $name)];
        }

        return array_values(array_unique($listed));
    }

    /**
     * Whether any of these participants took part in the round: an official result, or a Done / time-up pieces of their
     * entry (a pair's or team's entry is its captain's - any row of the team counts)
     *
     * @param list<string> $participantIds
     */
    public function anyTookPart(string $roundId, array $participantIds): bool
    {
        if ($participantIds === []) {
            return false;
        }

        $finishes = [OnlineEventType::FinishButton->value, OnlineEventType::TimeUpPieces->value];

        return (bool) $this->database->fetchOne(
            <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM competition_participant_round cpr
    LEFT JOIN competition_team ct ON ct.id = cpr.team_id
    WHERE cpr.round_id = :roundId
        AND cpr.participant_id IN (:participantIds)
        AND (
            cpr.result_seconds IS NOT NULL OR cpr.result_pieces_placed IS NOT NULL
            OR ct.result_seconds IS NOT NULL OR ct.result_pieces_placed IS NOT NULL
            OR EXISTS (
                SELECT 1
                FROM competition_participant_round entry
                INNER JOIN online_entry oe ON oe.entry_id = entry.id
                INNER JOIN online_entry_event oee ON oee.online_entry_id = oe.id
                WHERE (entry.id = cpr.id OR (cpr.team_id IS NOT NULL AND entry.team_id = cpr.team_id))
                    AND oee.type IN (:finishes)
            )
        )
)
SQL,
            ['roundId' => strtolower($roundId), 'participantIds' => array_map(strtolower(...), $participantIds), 'finishes' => $finishes],
            ['participantIds' => ArrayParameterType::STRING, 'finishes' => ArrayParameterType::STRING],
        );
    }
}
