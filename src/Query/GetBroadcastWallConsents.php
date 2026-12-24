<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Whose puzzle camera the Broadcast's program page may show in a round (docs/features/online-competitions/venue-parts.md
 * §3 "As built: B", design stage-and-broadcast.md §4.2) - one statement per round, never one per person. A participant
 * of the round counts when, in that round:
 * - their phone recorded `consent.given` with the broadcast line on the consent card (`{"broadcast": true}` in its data),
 *   received **and** stamped on the phone's synced clock after the Broadcast was turned on - events queue offline and a
 *   phone's clock drifts, so both moments must be later;
 * - they have not withdrawn their media consent (CompetitionParticipant::hasWithdrawnOnlineMediaConsent());
 * - no ban of the event keeps them or their player out now (a ban is also the lounge's "take out", LoungeAccess::isTakenOut()).
 *
 * Phones without the broadcast line send `{}`: nobody counts - the wall stays empty until the consent line is out.
 */
readonly final class GetBroadcastWallConsents
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, true> participant id (lower case) => may be shown
     */
    public function ofRound(string $roundId, DateTimeImmutable $broadcastEnabledAt, DateTimeImmutable $now): array
    {
        $sinceMs = RoundClock::milliseconds($broadcastEnabledAt);

        $ids = $this->database->fetchFirstColumn(<<<'SQL'
            SELECT DISTINCT LOWER(cpr.participant_id::text)
            FROM online_entry_event event
            INNER JOIN online_entry entry ON entry.id = event.online_entry_id
            INNER JOIN competition_participant_round cpr ON cpr.id = entry.entry_id
            INNER JOIN competition_participant participant ON participant.id = cpr.participant_id
            WHERE cpr.round_id = :roundId
              AND event.type = :consent
              AND event.received_at_ms > :sinceMs
              AND event.client_ms > :sinceMs
              AND event.payload ->> 'broadcast' = 'true'
              AND participant.online_media_consent_withdrawn_at IS NULL
              AND NOT EXISTS (
                  SELECT 1 FROM live_video_ban ban
                  WHERE ban.competition_id = participant.competition_id
                    AND (ban.until IS NULL OR ban.until > :now)
                    AND (ban.participant_id = participant.id OR (participant.player_id IS NOT NULL AND ban.player_id = participant.player_id))
              )
            SQL, [
            'roundId' => strtolower($roundId),
            'consent' => OnlineEventType::ConsentGiven->value,
            'sinceMs' => $sinceMs,
            'now' => $now,
        ], [
            'now' => Types::DATETIME_IMMUTABLE,
        ]);

        $mayBeShown = [];

        foreach ($ids as $id) {
            if (is_string($id)) {
                $mayBeShown[$id] = true;
            }
        }

        return $mayBeShown;
    }
}
