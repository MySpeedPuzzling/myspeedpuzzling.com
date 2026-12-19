<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\OnlineSlide;
use SpeedPuzzling\Web\Message\ArrangeOnlineSlides;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The deck in the host's order (venue-parts.md §3): the listed ids first, in their order, then every slide not listed
 * in its old order. Ids of another event are ignored. Never touches "Not before the start" (HoldOnlineSlide): an order
 * sent from a view a few seconds old must not un-hold a slide another host has just held (review of #1069).
 */
#[AsMessageHandler]
readonly final class ArrangeOnlineSlidesHandler
{
    public function __construct(
        private OnlineSlideRepository $onlineSlideRepository,
    ) {
    }

    public function __invoke(ArrangeOnlineSlides $message): void
    {
        $deck = $this->onlineSlideRepository->ofCompetition($message->competitionId);
        $order = array_flip(array_map(strtolower(...), $message->order));

        $sorted = $deck;
        usort($sorted, static function (OnlineSlide $a, OnlineSlide $b) use ($order): int {
            $at = $order[strtolower($a->id->toString())] ?? PHP_INT_MAX;
            $bt = $order[strtolower($b->id->toString())] ?? PHP_INT_MAX;

            return [$at, $a->position] <=> [$bt, $b->position];
        });

        foreach ($sorted as $position => $slide) {
            // Never notBeforeStart: that is HoldOnlineSlide's alone
            $slide->position = $position;
        }
    }
}
