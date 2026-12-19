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
 * already is not added again (a repeated send). Over the limit nothing is added (StageRefusal::TooManySlides) and the
 * caller deletes the stored files.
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
     * @throws OnlineStageRefused
     */
    public function __invoke(RecordOnlineSlides $message): void
    {
        $deck = $this->onlineSlideRepository->ofCompetition($message->competitionId);
        $known = array_map(static fn (OnlineSlide $slide): string => strtolower($slide->id->toString()), $deck);
        $new = array_values(array_filter(
            $message->slides,
            static fn (array $slide): bool => Uuid::isValid($slide['id']) && !in_array(strtolower($slide['id']), $known, true),
        ));

        if (count($deck) + count($new) > self::MAX_SLIDES) {
            throw new OnlineStageRefused(StageRefusal::TooManySlides);
        }

        $competition = $this->competitionRepository->get($message->competitionId);
        $player = $this->playerRepository->get($message->playerId);
        $position = $deck === [] ? 0 : max(array_map(static fn (OnlineSlide $slide): int => $slide->position, $deck)) + 1;
        $now = $this->clock->now();

        foreach ($new as $slide) {
            $this->onlineSlideRepository->save(new OnlineSlide(
                Uuid::fromString($slide['id']),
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
    }
}
