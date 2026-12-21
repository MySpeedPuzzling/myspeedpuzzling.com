<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The scenes of the stage (docs/features/online-competitions/venue-parts.md §3 "Scenes") - every page lays a scene out
 * itself (assets/online/stage_layout.js). Built first: Host, Presentation, Results and "We'll be right back"; then Live
 * (2026-12-21); the 16-camera puzzle wall chosen by hand, side by side and the winner come last (docs/TODO.md).
 */
enum StageScene: string
{
    // The host's camera, with the people on the stage beside it
    case Host = 'host';
    // The slide or the shared screen big, the host small
    case Presentation = 'presentation';
    // The live results, drawn by the page from `board`
    case Results = 'results';
    // "We'll be right back" with the event's logo - also where the stage falls when no host with a camera is there
    case Break = 'break';
    // Like a video call while the round runs: the hosts' cameras, the puzzle cameras of people still solving (the lounge's
    // Puzzle wall rule, per viewer - ApiStageController) and the live results. Never for somebody solving (StageAccess)
    case Live = 'live';
}
