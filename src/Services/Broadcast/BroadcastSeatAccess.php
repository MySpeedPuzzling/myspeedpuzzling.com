<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use SpeedPuzzling\Web\Entity\OnlineBroadcastSeat;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Results\BroadcastSeatContext;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Value\BroadcastLinkToken;
use SpeedPuzzling\Web\Value\BroadcastProgram;

/**
 * Who may open a commentator seat (venue-parts.md §3 "As built: B" B3) - two doors, one answer:
 * - **by link** (`/broadcast-seat/{token}`): the token in the path is the right, as for the program page - null for a
 *   token of the wrong shape, no seat with its hash, a removed seat, "Broadcast" off, a draft event (nothing of a draft
 *   leaves its hosts' pages), a day the event no longer has;
 * - **a host's own seat** (`…/broadcast/seat`, signed in): the caller checked the host's rights
 *   (OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE) on this very request - null for no seat of theirs on that day (`?day=` or
 *   StageDays::pick()), "Broadcast" off. A draft's hosts may rehearse.
 * Null = 404 everywhere, the same for every case.
 */
final readonly class BroadcastSeatAccess
{
    public function __construct(
        private OnlineBroadcastSeatRepository $seatRepository,
        private OnlineStageSettingsRepository $settingsRepository,
        private StageDays $stageDays,
    ) {
    }

    public function byToken(string $token): null|BroadcastSeatContext
    {
        $hash = BroadcastLinkToken::hashOfRequested($token);
        $seat = $hash === null ? null : $this->seatRepository->ofTokenHash($hash);

        if ($seat === null || $seat->competition->isHiddenAsDraft()) {
            return null;
        }

        return $this->open($seat, $hash);
    }

    public function ofHost(string $competitionId, string $playerId, null|string $scope): null|BroadcastSeatContext
    {
        $day = $this->stageDays->pick($competitionId, $scope === '' ? null : $scope);

        if ($day === null) {
            return null;
        }

        foreach ($this->seatRepository->activeOfDay($competitionId, StageDays::dateOf($day)) as $seat) {
            if ($seat->host !== null && strtolower($seat->host->id->toString()) === strtolower($playerId)) {
                return $this->open($seat, '');
            }
        }

        return null;
    }

    private function open(OnlineBroadcastSeat $seat, string $tokenHash): null|BroadcastSeatContext
    {
        $competitionId = $seat->competition->id->toString();
        $settings = $this->settingsRepository->ofCompetition($competitionId);

        if ($settings === null || $settings->broadcastEnabled === false || $settings->broadcastEnabledAt === null) {
            return null;
        }

        foreach ($this->stageDays->allOf($competitionId) as $day) {
            if (StageDays::dateOf($day)->format('Y-m-d') === $seat->day->format('Y-m-d')) {
                return new BroadcastSeatContext($seat, new BroadcastProgram($seat->competition, $day, $tokenHash, $settings->broadcastEnabledAt));
            }
        }

        return null;
    }
}
