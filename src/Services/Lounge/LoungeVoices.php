<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Entity\LiveVideoVoice;

/**
 * The rule of the lounge's microphones (docs/features/online-competitions/venue.md §1, venue-parts.md §4 "Who may be
 * heard"): people open their microphone freely while fewer than MAX_OPEN are open and the hosts do not want hands
 * ("Hands only"); else their hand is raised and they are in line. Hosts are not counted. The first in line is never let
 * in by itself: a host lets them speak, or they ask again once a place is free. A page gone for
 * LiveVideoVoices::GONE_AFTER_MS frees its place, and so does a round of theirs that starts (it counts no longer, also after
 * their Done: LoungeAccess::countingAmong()).
 * Written by AskToSpeakHandler / StopSpeakingHandler and the hosts' messages, all under LoungeLock.
 */
final readonly class LoungeVoices
{
    public const int MAX_OPEN = 12;

    /**
     * @param list<LiveVideoVoice> $voices
     * @return list<string> whose they are (lowercase ids) - a voice of nobody known is left out
     */
    public static function participantsOf(array $voices): array
    {
        $ids = [];

        foreach ($voices as $voice) {
            if ($voice->participant !== null) {
                $ids[] = strtolower($voice->participant->id->toString());
            }
        }

        return $ids;
    }
}
