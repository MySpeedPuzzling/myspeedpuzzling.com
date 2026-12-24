<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Value\BroadcastLinkToken;
use SpeedPuzzling\Web\Value\BroadcastProgram;

/**
 * Who may open the program page (`/program/{token}`, venue-parts.md §3 "As built: B"): the link's token in the path is
 * the access right - no session, no user. Null - the page and its JSON answer 404, the same for every case so nothing
 * tells them apart: a token of the wrong shape (no lookup), no event with this link's hash, "Broadcast" off (turning it
 * off forgets the link), a draft event (nothing of a draft leaves its hosts' pages), an event without an online round.
 * The day: `?day=` when it is one of the event's, else the first that is not over yet (StageDays::pick())
 */
final readonly class ProgramAccess
{
    public function __construct(
        private OnlineStageSettingsRepository $settingsRepository,
        private StageDays $stageDays,
    ) {
    }

    public function open(string $token, null|string $scope): null|BroadcastProgram
    {
        $hash = BroadcastLinkToken::hashOfRequested($token);

        if ($hash === null) {
            return null;
        }

        $settings = $this->settingsRepository->ofProgramTokenHash($hash);

        if ($settings === null || $settings->broadcastEnabled === false || $settings->broadcastEnabledAt === null || $settings->competition->isHiddenAsDraft()) {
            return null;
        }

        $day = $this->stageDays->pick($settings->competition->id->toString(), $scope === '' ? null : $scope);

        return $day === null ? null : new BroadcastProgram($settings->competition, $day, $hash, $settings->broadcastEnabledAt);
    }
}
