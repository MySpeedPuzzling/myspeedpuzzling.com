<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineSlide;
use SpeedPuzzling\Web\Entity\OnlineStage;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\SetOnlineStage;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\StageAct;
use SpeedPuzzling\Web\Value\StageActPolicy;
use SpeedPuzzling\Web\Value\StageRefusal;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's click on the stage (docs/features/online-competitions/venue-parts.md §3), under the event's StageLock:
 * - the day's stage is made on the first click (no unique index for a NULL label - found or made under the lock);
 * - a click made on another number than the stage's is refused (StageRefusal::Outdated) - no two scenes fighting;
 * - a slide marked "Not before the start" refuses to go on air before the day's first online round started
 *   (StageRefusal::NotBeforeStart, StageDays::dayStarted());
 * - another host's screen is replaced only when asked (`replace`) - one screen at a time;
 * - the act must be one the stage's kind takes (StageActPolicy: the Stage (A) chooses no scene and has no Go live, shares
 *   only with the event's switch; the Broadcast (B) only while it is on) - asked before the day's row is made;
 * - Slide off ends the presentation (the deck keeps its place); a seat on / off air is the Broadcast's, for a seat of
 *   the day that is not removed.
 * Every change is a new number.
 */
#[AsMessageHandler]
readonly final class SetOnlineStageHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private OnlineStageRepository $onlineStageRepository,
        private OnlineSlideRepository $onlineSlideRepository,
        private StageDays $stageDays,
        private ClockInterface $clock,
        private OnlineStageSettingsRepository $settingsRepository,
        private OnlineBroadcastSeatRepository $seatRepository,
    ) {
    }

    /**
     * @throws OnlineStageRefused
     */
    public function __invoke(SetOnlineStage $message): void
    {
        $day = $this->stageDays->ofScope($message->competitionId, $message->scope)
            ?? throw new OnlineStageRefused(StageRefusal::UnknownDay);
        $refusal = StageActPolicy::refusalFor($message->kind, $message->act, $this->settingsRepository->switchesOf($message->competitionId));

        if ($refusal !== null) {
            throw new OnlineStageRefused($refusal);
        }

        $now = $this->clock->now();
        $stage = $this->onlineStageRepository->ofDay($message->competitionId, StageDays::dateOf($day), kind: $message->kind);

        if ($stage === null) {
            $stage = new OnlineStage(Uuid::uuid7(), $this->competitionRepository->get($message->competitionId), StageDays::dateOf($day), null, $now, $message->kind);
            $this->onlineStageRepository->save($stage);
        }

        if ($stage->version !== $message->version) {
            throw new OnlineStageRefused(StageRefusal::Outdated);
        }

        $me = StageSource::host($message->playerId);

        switch ($message->act) {
            case StageAct::Scene:
                $scene = $message->scene ??
                throw new OnlineStageRefused(StageRefusal::Outdated);

            if ($scene === StageScene::Presentation && $stage->slide === null) {
                $stage->slide = $this->firstAllowed($message->competitionId, $day);
            }

                $stage->scene = $scene;
                break;

            case StageAct::GoLive:
                $stage->live = true;
                break;

            case StageAct::OffAir:
                $stage->live = false;
                break;

            case StageAct::Join:
                $stage->putOnAir([$me, ...$stage->onAir()]);
                break;

            case StageAct::Leave:
                $stage->putOnAir(array_values(array_filter($stage->onAir(), static fn (StageSource $source): bool => !$source->equals($me))));
                break;

            case StageAct::Slide:
                $slide = $this->onlineSlideRepository->ofCompetitionById($message->competitionId, (string) $message->slideId)
                    ??
                throw new OnlineStageRefused(StageRefusal::UnknownSlide);
                $this->putSlide($stage, $slide, $day);
                break;

            case StageAct::Next:
            case StageAct::Back:
                $this->putSlide($stage, $this->neighbour($message->competitionId, $stage->slide, $message->act === StageAct::Next), $day);
                break;

            case StageAct::Share:
                $screen = $stage->screen();

                if ($screen !== null && !$screen->equals($me) && $message->replace === false) {
                    throw new OnlineStageRefused(StageRefusal::ScreenTaken);
                }

                $stage->shareScreen($me);
                $stage->scene = StageScene::Presentation;
                break;

            case StageAct::StopShare:
                $stage->shareScreen(null);
                break;

            case StageAct::SlideOff:
                // The call (A) or the Host scene (B) again; the slide stays the deck's place for Next
                $stage->scene = StageScene::Host;
                break;

            case StageAct::SeatOn:
            case StageAct::SeatOff:
                $seat = $this->seatRepository->activeOfCompetition($message->competitionId, (string) $message->seatId);

                if ($seat === null || $seat->day->format('Y-m-d') !== StageDays::dateOf($day)->format('Y-m-d')) {
                    throw new OnlineStageRefused(StageRefusal::NotForThisStage);
                }

                $source = StageSource::seat($seat->id->toString());
                $others = array_values(array_filter($stage->onAir(), static fn (StageSource $one): bool => !$one->equals($source)));
                $stage->putOnAir($message->act === StageAct::SeatOn ? [...$others, $source] : $others);
                break;
        }

        $stage->changed($this->playerRepository->get($message->playerId), $now);
    }

    private function putSlide(OnlineStage $stage, OnlineSlide $slide, LoungeDay $day): void
    {
        if ($slide->notBeforeStart && $this->stageDays->dayStarted($day) === false) {
            throw new OnlineStageRefused(StageRefusal::NotBeforeStart);
        }

        $stage->slide = $slide;
        $stage->scene = StageScene::Presentation;
    }

    /**
     * The slide after (or before) the one on air - the first of the deck when none is; at either end it stays
     */
    private function neighbour(string $competitionId, null|OnlineSlide $current, bool $next): OnlineSlide
    {
        $deck = $this->onlineSlideRepository->ofCompetition($competitionId);

        if ($deck === []) {
            throw new OnlineStageRefused(StageRefusal::NoSlides);
        }

        $at = null;

        foreach ($deck as $index => $slide) {
            if ($current !== null && $slide->id->equals($current->id)) {
                $at = $index;
            }
        }

        if ($at === null) {
            return $deck[0];
        }

        return $deck[max(0, min(count($deck) - 1, $at + ($next ? 1 : -1)))];
    }

    /**
     * Presentation without a slide chosen: the first one that may go on air now
     */
    private function firstAllowed(string $competitionId, LoungeDay $day): null|OnlineSlide
    {
        $started = $this->stageDays->dayStarted($day);

        foreach ($this->onlineSlideRepository->ofCompetition($competitionId) as $slide) {
            if ($started || $slide->notBeforeStart === false) {
                return $slide;
            }
        }

        return null;
    }
}
