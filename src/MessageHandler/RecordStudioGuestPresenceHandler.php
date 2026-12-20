<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RecordStudioGuestPresence;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The participant's invitation on air in the round (`joined`) gets `onAirFrom` when they join the studio - the first time
 * only. Without such an invitation nothing changes: a guest the host thanked already, an unknown round or participant.
 *
 * Returns whether the participant has an invitation on air (`joined`) - without one the key is not handed out
 * (ApiVideoTokenController: a studio key alone never puts anybody on air).
 */
#[AsMessageHandler]
readonly final class RecordStudioGuestPresenceHandler
{
    public function __construct(
        private StudioInviteRepository $studioInviteRepository,
    ) {
    }

    public function __invoke(RecordStudioGuestPresence $message): bool
    {
        $invite = $this->studioInviteRepository->joinedOfForUpdate($message->roundId, $message->participantId);

        if ($invite === null) {
            return false;
        }

        $invite->cameOnAir($message->at);

        return true;
    }
}
