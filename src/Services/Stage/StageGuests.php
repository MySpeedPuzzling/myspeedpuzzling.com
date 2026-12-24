<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StudioInviteStatus;

/**
 * Who of the people asked to the stage stands on it now (docs/features/online-competitions/venue-parts.md §3 "As built:
 * A - Stage") - **one rule, asked where the stage is read (OnlineStageView) and where it is written (AskToStage,
 * AnswerStageInvite, StageSpotlight::tidy(), ChangeOnlineLounge)**: a guest stands while **their joined invitation** to the
 * stage of the day holds (StudioInvite joined - not thanked, withdrawn or left), within **the stage's window** of the day:
 * from its first start (LoungeDay::$opensAt) until its end (LoungeDay::closesAt()). **Never by a live voice** (2026-12-24):
 * their own microphone off keeps them on the stage, muted (mutedAmong()), the camera on. Nothing is written by any of
 * these rules:
 *
 * - **nobody still solving** - a guest who begins a round is off the stage at once ("Start in 10 s" too), and **never
 *   back by itself** after their Done: a Join before a round of theirs no longer counts (LoungeAccess::takenBeforeTheirRound());
 * - a page gone for 62 s (LiveVideoVoices::pagesAreGone(), since the Join);
 * - a host's Mute, a take-out and a ban end the invitation (StopLiveVideoVoiceHandler, TakePersonOutOfVenueHandler,
 *   BanFromLiveVideoHandler - StageGuestStops);
 * - **not the lounge's switches** (the Stage is its own room): "Close the lounge" and "Mute everyone" keep a standing
 *   guest's voice (ChangeOnlineLoungeHandler), and a closed lounge is not read here - a guest stands without any host,
 *   until the day ends.
 *
 * Nobody stays on it as a stale entry: the writes take who is not shown any more off the spotlight
 * (StageSpotlight::tidy()).
 */
final readonly class StageGuests
{
    // "At most 4 people beside the hosts" (§3)
    public const int MAX = 4;

    public function __construct(
        private StudioInviteRepository $studioInviteRepository,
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
        $now = $this->clock->now();

        if ($wanted === [] || self::isWithinWindow($day, $now) === false) {
            return [];
        }

        // participant id => the moment of their Join
        $joined = [];

        foreach ($this->studioInviteRepository->openOnStage($day->roundIds()) as $invite) {
            $participantId = strtolower($invite->participant->id->toString());

            if ($invite->answeredAt !== null && $invite->statusAt($now) === StudioInviteStatus::Joined && in_array($participantId, $wanted, true)) {
                $joined[$participantId] = $invite->answeredAt;
            }
        }

        if ($joined === []) {
            return [];
        }

        $solving = $this->loungeAccess->stillSolvingAmong($day, array_keys($joined));
        $holders = [];

        foreach ($joined as $participantId => $since) {
            $holders[$participantId] = ['participant' => $participantId, 'since' => $since];
        }

        $before = $this->loungeAccess->takenBeforeTheirRound($day, $holders);
        $gone = $this->liveVideoVoices->pagesAreGone(array_map(
            static fn (array $holder): array => ['competition' => $day->competitionId, 'participant' => $holder['participant'], 'device' => null, 'since' => $holder['since']],
            $holders,
        ), RoundClock::milliseconds($now));

        return array_values(array_filter(
            $wanted,
            static fn (string $id): bool => isset($joined[$id]) && !isset($solving[$id]) && !isset($before[$id]) && ($gone[$id] ?? false) === false,
        ));
    }

    /**
     * Who of the guests standing turned their own microphone off (the lounge's Microphone - StopSpeaking): on the stage
     * without an open voice. Nobody hears them, the pages say "Muted"; their Microphone opens it again (AskToSpeak lets a
     * guest standing on the stage speak at once)
     *
     * @param list<string> $standing participant ids (shownAmong())
     * @return list<string> lower case
     */
    public function mutedAmong(LoungeDay $day, array $standing): array
    {
        if ($standing === []) {
            return [];
        }

        $heard = [];

        foreach ($this->liveVideoVoices->open($day->scope) as $voice) {
            if ($voice->participant !== null) {
                $heard[strtolower($voice->participant->id->toString())] = true;
            }
        }

        return array_values(array_filter(
            array_map(strtolower(...), $standing),
            static fn (string $id): bool => !isset($heard[$id]),
        ));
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
