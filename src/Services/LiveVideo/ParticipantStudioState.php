<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StudioInviteStatus;

/**
 * The `studio` of a participant's state (`GET /api/compete/{token}/state`, contract phase-1b.md §4): their latest
 * invitation to the studio of the round their page is about - `{inviteId, status}`, the expiry checked as of now
 * (StudioInvite::statusAt()) - or null: no round, the round's live video is off, never invited there. One statement,
 * and none at all while the round's video is off. A guest who was gone for too long (StudioGuestPresence) reads `ended`
 * with `connectionLostAtMs` (only then there) - also before anybody wrote it, like an expiry: reading writes nothing.
 */
final readonly class ParticipantStudioState
{
    public function __construct(
        private StudioInviteRepository $studioInviteRepository,
        private StudioGuestPresence $studioGuestPresence,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return null|array{inviteId: string, status: string, connectionLostAtMs?: int}
     */
    public function forParticipant(OnlineAccessContext $context): null|array
    {
        if ($context->round === null || $context->onlineRound?->videoEnabled !== true) {
            return null;
        }

        $invite = $this->studioInviteRepository->latestOf($context->round->id->toString(), $context->participant->id->toString());

        if ($invite === null) {
            return null;
        }

        $lostAtMs = $invite->connectionLostAt === null
            ? $this->studioGuestPresence->lostAtMs($invite)
            : RoundClock::milliseconds($invite->connectionLostAt);

        if ($lostAtMs !== null) {
            return ['inviteId' => $invite->id->toString(), 'status' => StudioInviteStatus::Ended->value, 'connectionLostAtMs' => $lostAtMs];
        }

        return [
            'inviteId' => $invite->id->toString(),
            'status' => $invite->statusAt($this->clock->now())->value,
        ];
    }
}
