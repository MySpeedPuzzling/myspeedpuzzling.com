<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\LiveEventShortcut;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use SpeedPuzzling\Web\Services\ZonedDateTimeFormatter;
use SpeedPuzzling\Web\Value\LiveEventWhen;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `live_event_shortcuts(playerId, route, routeParameters)` - the signed-in player's events of today for the "Your event is
 * live" pill (LiveEventShortcuts, docs/features/live-event-shortcut.md), without the event whose page this is.
 * base.html.twig is its only caller, and only for a signed-in player.
 *
 * `live_event_many_when(shortcuts)` - what the pill of several events says about time (LiveEventWhen::ofMany()).
 *
 * `live_event_starts_at(shortcut, start, viewerZone)` - "starts at 18:30" in the zone of the round that starts then,
 * "starts at 18:30 (Czechia Time)" when the viewer's saved zone shows another time; '' without a start.
 * `live_event_starts(shortcut)` - both texts for each window's start, for the browser to pick by the device's zone:
 * list of [start, zone, plain, zoned]. One time format: the browser never formats a time itself.
 */
final class LiveEventShortcutTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private LiveEventShortcuts $liveEventShortcuts,
        readonly private ClockInterface $clock,
        readonly private TranslatorInterface $translator,
        readonly private ZonedDateTimeFormatter $zonedDateTimeFormatter,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('live_event_shortcuts', $this->liveEventShortcuts->forPlayer(...)),
            new TwigFunction('live_event_many_when', $this->manyWhen(...)),
            new TwigFunction('live_event_starts_at', $this->startsAt(...)),
            new TwigFunction('live_event_starts', $this->starts(...)),
        ];
    }

    /**
     * @param list<LiveEventShortcut> $shortcuts
     */
    public function manyWhen(array $shortcuts): LiveEventWhen
    {
        return LiveEventWhen::ofMany(
            array_map(static fn (LiveEventShortcut $shortcut): LiveEventWhen => $shortcut->when, $shortcuts),
            $this->clock->now()->getTimestamp(),
        );
    }

    public function startsAt(LiveEventShortcut $shortcut, null|int $start, null|string $viewerZone = null): string
    {
        if ($start === null) {
            return '';
        }

        $zone = $shortcut->zoneOf($start);
        $named = $viewerZone !== null && $viewerZone !== '' && self::time($start, $viewerZone) !== self::time($start, $zone);

        return $named ? $this->zoned($start, $zone) : $this->plain($start, $zone);
    }

    /**
     * @return list<array{0: int, 1: string, 2: string, 3: string}>
     */
    public function starts(LiveEventShortcut $shortcut): array
    {
        $starts = [];

        foreach ($shortcut->windows as [$start]) {
            $zone = $shortcut->zoneOf($start);
            $starts[] = [$start, $zone, $this->plain($start, $zone), $this->zoned($start, $zone)];
        }

        return $starts;
    }

    private function plain(int $start, string $zone): string
    {
        return $this->translator->trans('live_event_pill.starts_at', ['%time%' => self::time($start, $zone)]);
    }

    private function zoned(int $start, string $zone): string
    {
        return $this->translator->trans('live_event_pill.starts_at', [
            '%time%' => self::time($start, $zone) . ' (' . $this->zonedDateTimeFormatter->timezoneName($zone) . ')',
        ]);
    }

    private static function time(int $start, string $zone): string
    {
        try {
            return new DateTimeImmutable('@' . $start)->setTimezone(new DateTimeZone($zone))->format('H:i');
        } catch (Throwable) {
            // A saved zone PHP does not know: the round's own time, unnamed
            return new DateTimeImmutable('@' . $start)->format('H:i');
        }
    }
}
