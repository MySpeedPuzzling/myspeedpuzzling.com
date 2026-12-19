<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineSlide;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\RecordOnlineSlides;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\StageRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The rows of new slides at the end of the event's deck (venue-parts.md §3: up to MAX_SLIDES) - a slide id that is there
 * already (a repeated send) or twice in the message is not added again. An id of another event's slide refuses the
 * whole message (StageRefusal::SlideNotAdded) - never a primary key clash. Over the limit nothing is added
 * (StageRefusal::TooManySlides). Returns the files of the rows it added: the caller deletes every other file it stored.
 */
#[AsMessageHandler]
readonly final class RecordOnlineSlidesHandler
{
    public const int MAX_SLIDES = 60;

    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private OnlineSlideRepository $onlineSlideRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string> the stored paths of the slides added
     *
     * @throws OnlineStageRefused
     */
    public function __invoke(RecordOnlineSlides $message): array
    {
        $deck = $this->onlineSlideRepository->ofCompetition($message->competitionId);
        $known = array_map(static fn (OnlineSlide $slide): string => strtolower($slide->id->toString()), $deck);
        $new = [];

        foreach ($message->slides as $slide) {
            $id = strtolower($slide['id']);

            if (Uuid::isValid($id) === false || in_array($id, $known, true) || isset($new[$id])) {
                continue;
            }

            if ($this->onlineSlideRepository->byId($id) !== null) {
                throw new OnlineStageRefused(StageRefusal::SlideNotAdded);
            }

            $new[$id] = $slide;
        }

        if (count($deck) + count($new) > self::MAX_SLIDES) {
            throw new OnlineStageRefused(StageRefusal::TooManySlides);
        }

        $competition = $this->competitionRepository->get($message->competitionId);
        $player = $this->playerRepository->get($message->playerId);
        $position = $deck === [] ? 0 : max(array_map(static fn (OnlineSlide $slide): int => $slide->position, $deck)) + 1;
        $now = $this->clock->now();

        foreach ($new as $id => $slide) {
            $this->onlineSlideRepository->save(new OnlineSlide(
                Uuid::fromString($id),
                $competition,
                $position++,
                $slide['path'],
                $slide['bytes'],
                $slide['width'],
                $slide['height'],
                $now,
                $player,
            ));
        }

        return array_values(array_map(static fn (array $slide): string => $slide['path'], $new));
    }
}
