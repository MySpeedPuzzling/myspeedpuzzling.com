<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventPhotos;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\CompetitionEvent;

/**
 * Whether an event or edition page shows its "Photos" card (docs/features/galleries.md §6.3,
 * templates/event_parts/_photos_card.html.twig): while event photos are on, to whoever may see the Photos page (a
 * publicly visible event, or its team), when the page has something to show (CompetitionEvent::$hasPhotos) - and, with
 * an invitation instead, from the event's first day until 30 days after its last one. An old event without photos shows
 * no card. No statement: hasPhotos rides on the event's own (GetCompetitionEvents::byId(withPhotos: true)).
 */
readonly final class EventPhotosEntry
{
    public const int DAYS_AFTER = 30;

    public function __construct(
        private EventPhotosFeature $eventPhotosFeature,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->eventPhotosFeature->isEnabled();
    }

    /**
     * `uploads`: the invitation asks for the visitor's own photos - Community uploads are on and the event is publicly
     * visible (the only events that take them, E3)
     *
     * @return null|array{url: string, has_photos: bool, uploads: bool} null = no card
     */
    public function forEventPage(CompetitionEvent $event, bool $mayOpen, bool $isPubliclyVisible, string $photosUrl, DateTimeImmutable $now): null|array
    {
        if ($this->eventPhotosFeature->isEnabled() === false || $mayOpen === false) {
            return null;
        }

        $uploads = $isPubliclyVisible && $this->eventPhotosFeature->areCommunityUploadsEnabled();

        if ($event->hasPhotos) {
            return ['url' => $photosUrl, 'has_photos' => true, 'uploads' => $uploads];
        }

        return self::inWindow($event, $now) ? ['url' => $photosUrl, 'has_photos' => false, 'uploads' => $uploads] : null;
    }

    /**
     * From the event's first day until DAYS_AFTER days after its last one (an undated event: never)
     */
    public static function inWindow(CompetitionEvent $event, DateTimeImmutable $now): bool
    {
        if ($event->dateFrom === null) {
            return false;
        }

        $lastDay = $event->dateTo ?? $event->dateFrom;

        return $now >= $event->dateFrom->setTime(0, 0)
            && $now <= $lastDay->setTime(23, 59, 59)->modify('+' . self::DAYS_AFTER . ' days');
    }
}
