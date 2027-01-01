<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The three roles of the online venue's live video (docs/features/online-competitions/venue.md §2.2) - RealtimeKit
 * presets of these names, made by `myspeedpuzzling:live-video:roles` from LiveVideoRoles. No role ever changes while
 * somebody is connected: what a page loads and plays decides, our server says what that is.
 * - `puzzler`: every participant's device - camera and microphone allowed, no screen;
 * - `host`: moderators and hosts - camera, microphone and screen;
 * - `viewer`: watching only, hidden from everybody (the public watch page, the program page, and a participant of a round
 *   whose cameras stay with the photos - OnlineRound::puzzlersOnlyListen()).
 */
enum LiveVideoRole: string
{
    case Puzzler = 'puzzler';
    case Host = 'host';
    case Viewer = 'viewer';
}
