<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\LiveVideoVoice;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * Who of the people asked to the stage stands on it now (docs/features/online-competitions/venue-parts.md §3 "People on
 * the stage", "As built: E2") - **one rule, asked where the stage is read (OnlineStageView) and where it is written
 * (AskToStage, AnswerStageInvite)**: a guest is on the stage while the voice their "Join" opened counts in the lounge
 * (LiveVideoVoices::open() + LoungeAccess::countingAmong()), and the lounge is open. So the lounge's own rules decide for
 * the stage too, with nothing written by any of them:
 *
 * - **nobody still solving** - a guest who begins a round is off the stage at once ("Start in 10 s" too, the voice's
 *   window), and **never back by itself** after their Done: a voice opened before a round of theirs no longer counts;
 * - taken out or banned (their voices are deleted), muted by a host, a page gone for 62 s (LiveVideoVoices::GONE_AFTER_MS);
 * - a closed lounge: their camera and microphone go out only while the lounge's panel runs on their page.
 *
 * Nobody stays on it as a stale entry: the writes take who is not shown any more off the spotlight
 * (StageGuestsSpotlight::tidy()).
 */
final readonly class StageGuests
{
    // "At most 4 people beside the hosts" (§3)
    public const int MAX = 4;

    public function __construct(
        private LiveVideoVoices $liveVideoVoices,
        private LoungeAccess $loungeAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $participantIds
     * @return list<string> those of them on the stage now, in the order given (lower case)
     */
    public function shownAmong(LoungeDay $day, array $participantIds): array
    {
        $wanted = array_values(array_unique(array_map(strtolower(...), $participantIds)));

        if ($wanted === [] || $day->isOpenAt($this->clock->now()) === false) {
            return [];
        }

        $theirs = array_values(array_filter(
            $this->liveVideoVoices->open($day->scope),
            static fn (LiveVideoVoice $voice): bool => $voice->participant !== null && in_array(strtolower($voice->participant->id->toString()), $wanted, true),
        ));

        $counting = [];

        foreach ($this->loungeAccess->countingAmong($day, $theirs) as $voice) {
            if ($voice->participant !== null) {
                $counting[strtolower($voice->participant->id->toString())] = true;
            }
        }

        return array_values(array_filter($wanted, static fn (string $id): bool => isset($counting[$id])));
    }
}
