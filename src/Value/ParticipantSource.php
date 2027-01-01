<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum ParticipantSource: string
{
    case SelfJoined = 'self_joined';
    case Imported = 'imported';
    case Manual = 'manual';
    // The person joined an online round through the event's join link (docs/features/online-competitions/join-link.md)
    case JoinLink = 'join_link';
    // Written down by the one who registered the whole pair or team (docs/features/competitions-management/registration.md)
    case TeamRegistration = 'team_registration';
}
