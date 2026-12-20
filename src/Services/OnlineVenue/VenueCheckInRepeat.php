<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * The same check-in form sent twice - a double tap, a slow connection, Back and "Check in" again (docs/features/
 * online-competitions/venue.md §3): the first request lets the guest in and uses the name up, so the second one would wait
 * for a host and take the browser there. Both carry the form's secret (`wait_token` of the record, OnlineToken: 128 random
 * bits, only in the page it was made for - never in a URL or a log), so the second gets the outcome of the first: the
 * personal link, or the same waiting request.
 *
 * Only the very same check-in, and only for FRESH_MINUTES: the same venue, event, person (the typed name as it was
 * stored, or the signed-in player), "instead of" and partners. A check-in taken back, declined or withdrawn since is none, nor is
 * one whose personal link was replaced or whose participant got linked to an account.
 * The caller has checked the passcode.
 */
readonly final class VenueCheckInRepeat
{
    public const int FRESH_MINUTES = 5;
    // The form's hidden field with its secret, made when the page is rendered
    public const string FORM_FIELD = 'form_key';

    public function __construct(
        private OnlineCheckInRequestRepository $requestRepository,
        private CompetitionParticipantRepository $participantRepository,
    ) {
    }

    /**
     * @param string $typedName a guest's name - nothing for a signed-in player
     * @param list<VenueTeam> $teams the partners of the pair and team rounds, as typed
     */
    public function outcomeOf(
        string $formSecret,
        string $venueId,
        string $competitionId,
        null|string $playerId,
        string $typedName,
        string $insteadOfName,
        DateTimeImmutable $now,
        array $teams = [],
    ): null|VenueCheckInOutcome {
        $record = $this->requestRepository->findByWaitToken($formSecret);

        if ($record === null) {
            return null;
        }

        // Asked before the event's lock and under it: a host may have answered in between
        $this->requestRepository->refresh($record);

        if (
            $record->venue->id->toString() !== strtolower($venueId)
            || $record->competition->id->toString() !== strtolower($competitionId)
            || $record->createdAt < $now->modify('-' . self::FRESH_MINUTES . ' minutes')
            || $record->player?->id->toString() !== ($playerId !== null ? strtolower($playerId) : null)
            || ($playerId === null && $record->typedName !== self::normalized($typedName))
            || ($record->insteadOfName ?? '') !== self::normalized($insteadOfName)
            || VenueTeamNames::areSame($record->teams(), $teams) === false
        ) {
            return null;
        }

        // Waiting, or answered with a yes meanwhile: the browser holds the same secret and follows the answer
        if ($record->isPending() || $record->status === VenueCheckInStatus::Accepted) {
            return new VenueCheckInOutcome($record->id->toString(), waitToken: $record->waitToken);
        }

        return $record->status === VenueCheckInStatus::Admitted ? $this->admitted($record) : null;
    }

    private function admitted(OnlineCheckInRequest $record): null|VenueCheckInOutcome
    {
        $participant = $record->participant;

        if ($participant === null) {
            return null;
        }

        // As it is now: a host or the person themselves may have changed it since
        $this->participantRepository->refresh($participant);

        if (
            $participant->isGoing() === false
            || $participant->checkedInAt === null
            || $participant->onlineToken === null
            // A "New link" since: that one is not what the check-in handed over
            || ($participant->onlineTokenCreatedAt !== null && $record->decidedAt !== null && $participant->onlineTokenCreatedAt > $record->decidedAt)
            || ($record->player === null ? $participant->player !== null : $participant->isConnectedTo($record->player) === false)
        ) {
            return null;
        }

        return new VenueCheckInOutcome(
            checkInId: $record->id->toString(),
            participantId: $participant->id->toString(),
            onlineToken: $participant->onlineToken,
            guestRow: $participant->player === null,
        );
    }

    /**
     * A typed name as a check-in stores it - control characters (a null byte no database takes) count as spaces
     */
    public static function normalized(null|string $name): string
    {
        return trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $name ?? ''));
    }
}
