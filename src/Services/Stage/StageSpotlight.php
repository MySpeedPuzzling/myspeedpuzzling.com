<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineStage;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\StageSource;
use SpeedPuzzling\Web\Value\StageSourceKind;

/**
 * The stage's spotlight - the people asked to the stage (venue-parts.md §3 "People on the stage") - as the guests'
 * writes change it (AskToStage, AnswerStageInvite, EndStageGuest), **only under the event's StageLock** (they all take
 * it): the day's stage found or made like SetOnlineStage does, `participant` references only (rule 1 of "Keep the door
 * open"), every change a new number of the stage.
 */
final readonly class StageSpotlight
{
    public function __construct(
        private OnlineStageRepository $onlineStageRepository,
        private CompetitionRepository $competitionRepository,
        private StageGuests $stageGuests,
        private ClockInterface $clock,
    ) {
    }

    public function stageOf(LoungeDay $day): OnlineStage
    {
        $stage = $this->onlineStageRepository->ofDay($day->competitionId, StageDays::dateOf($day));

        if ($stage === null) {
            $stage = new OnlineStage(Uuid::uuid7(), $this->competitionRepository->get($day->competitionId), StageDays::dateOf($day), null, $this->clock->now());
            $this->onlineStageRepository->save($stage);
        }

        return $stage;
    }

    /**
     * The participants in the spotlight who stand on the stage now (StageGuests) - who does not any more is taken off it
     * here, so a guest who left by any way (solving again, muted, gone, taken out) never holds a place
     *
     * @return list<string> participant ids
     */
    public function tidy(LoungeDay $day, OnlineStage $stage, null|Player $by): array
    {
        $inSpotlight = self::participantsOf($stage->spotlight());
        $shown = $this->stageGuests->shownAmong($day, $inSpotlight);

        if (count($shown) !== count($inSpotlight)) {
            $stage->putInSpotlight(array_values(array_filter(
                $stage->spotlight(),
                static fn (StageSource $source): bool => $source->kind !== StageSourceKind::Participant || in_array($source->id, $shown, true),
            )));
            $stage->changed($by, $this->clock->now());
        }

        return $shown;
    }

    public function add(OnlineStage $stage, string $participantId, null|Player $by): void
    {
        $guest = StageSource::participant($participantId);

        foreach ($stage->spotlight() as $source) {
            if ($source->equals($guest)) {
                return;
            }
        }

        $stage->putInSpotlight([...$stage->spotlight(), $guest]);
        $stage->changed($by, $this->clock->now());
    }

    public function remove(OnlineStage $stage, string $participantId, null|Player $by): void
    {
        $guest = StageSource::participant($participantId);
        $kept = array_values(array_filter($stage->spotlight(), static fn (StageSource $source): bool => !$source->equals($guest)));

        if (count($kept) !== count($stage->spotlight())) {
            $stage->putInSpotlight($kept);
            $stage->changed($by, $this->clock->now());
        }
    }

    /**
     * @param list<StageSource> $sources
     * @return list<string>
     */
    public static function participantsOf(array $sources): array
    {
        return array_values(array_map(
            static fn (StageSource $source): string => $source->id,
            array_filter($sources, static fn (StageSource $source): bool => $source->kind === StageSourceKind::Participant),
        ));
    }
}
