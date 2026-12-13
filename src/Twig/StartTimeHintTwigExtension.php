<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\StartTimeHint\StartTimeZoneLabel;
use SpeedPuzzling\Web\Value\NightStartTime;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The hint under every field where an organiser types a round's start (templates/competition/_start_time_hint.html.twig,
 * assets/controllers/start_time_hint_controller.js):
 * `start_time_zone_label(zone, assumed = false)` - "Eastern Time (Toronto)" (StartTimeZoneLabel);
 * `night_start_time(value)` - the typed start when it is between 0:00 and 6:59, else null (NightStartTime);
 * `start_time_hint_locale()` - the locale the browser names a zone chosen on the page in (the events pages' en-GB).
 */
final class StartTimeHintTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private StartTimeZoneLabel $startTimeZoneLabel,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('start_time_zone_label', $this->startTimeZoneLabel->of(...)),
            new TwigFunction('night_start_time', NightStartTime::of(...)),
            new TwigFunction('start_time_hint_locale', fn (): string => str_replace('_', '-', EventsPageDates::dateLocale($this->translator->getLocale()))),
        ];
    }
}
