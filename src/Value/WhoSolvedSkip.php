<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a result ticked for "Who solved these?" stays as it is (docs/features/my-data.md "Many at once: who solved
 * them") - each can still be changed on its own, where the edit form can ask or explain.
 */
enum WhoSolvedSkip: string
{
    // From an event: solo / pair / team decides its round and its place there
    case Event = 'event';

    // Another player is on it: their results change too, so they are told about each
    case SharedWithPlayer = 'shared';

    // Did not finish within the time limit - its own edit
    case Unfinished = 'unfinished';

    // It is marked as a first try and the new pair/team has another one of that puzzle
    case FirstTry = 'first_try';

    // The edit form would ask first: the same time saved already, or a time far off
    case NeedsALook = 'needs_a_look';
}
