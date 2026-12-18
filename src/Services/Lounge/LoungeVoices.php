<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

/**
 * The rule of the lounge's microphones (docs/features/online-competitions/venue.md §1, venue-parts.md §4 "Who may be
 * heard"): people open their microphone freely while fewer than MAX_OPEN are open and the hosts do not want hands
 * ("Hands only"); else their hand is raised and they are in line. Hosts are not counted. The first in line is never let
 * in by itself: a host lets them speak, or they ask again once a place is free. A page gone for
 * LiveVideoVoices::GONE_AFTER_MS frees its place. Written by AskToSpeakHandler / StopSpeakingHandler and the hosts'
 * messages, all under LoungeLock.
 */
final readonly class LoungeVoices
{
    public const int MAX_OPEN = 12;
}
