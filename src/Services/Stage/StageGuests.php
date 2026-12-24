<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\LiveVideoVoice;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * Who of the people asked to the stage stands on it now (docs/features/online-competitions/venue-parts.md §3 "As built:
 * A - Stage") - **one rule, asked where the stage is read (OnlineStageView) and where it is written (AskToStage,
 * AnswerStageInvite, StageSpotlight::tidy(), ChangeOnlineLounge)**: a guest stands while the voice their "Join" opened
 * counts (LiveVideoVoices::open() + LoungeAccess::countingAmong() - the hall's "may be heard" fact), within **the
 * stage's window** of the day: from its first start (LoungeDay::$opensAt) until its end (LoungeDay::closesAt()). Nothing
 * is written by any of these rules:
 *
 * - **nobody still solving** - a guest who begins a round is off the stage at once ("Start in 10 s" too, the voice's
 *   window), and **never back by itself** after their Done: a voice opened before a round of theirs no longer counts;
 * - taken out or banned (their voices are deleted), muted by a host, a page gone for 62 s (LiveVideoVoices::GONE_AFTER_MS);
 * - **not the lounge's switches** (2026-12-24, the Stage is its own room): "Close the lounge" and "Mute everyone" keep a
 *   standing guest's voice (ChangeOnlineLoungeHandler), and a closed lounge is not read here - a guest stands without any
 *   host, until the day ends.
 *
 * Nobody stays on it as a stale entry: the writes take who is not shown any more off the spotlight
 * (StageSpotlight::tidy()).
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

        if ($wanted === [] || self::isWithinWindow($day, $this->clock->now()) === false) {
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

    /**
     * The stage's window for guests: from the day's first start until its end - whatever a host did to the lounge (its
     * close, its reopen only moves the end: LoungeDay::closesAt())
     */
    public static function isWithinWindow(LoungeDay $day, \DateTimeImmutable $now): bool
    {
        return $now >= $day->opensAt && $now < $day->closesAt();
    }
}
