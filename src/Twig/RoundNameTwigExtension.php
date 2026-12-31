<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\EventChangeWords;
use SpeedPuzzling\Web\Services\EventReminderWords;
use SpeedPuzzling\Web\Services\RoundNames;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `round_name(round.name, round.generatedName)`: a round's name on players' pages - in the reader's language when we made
 * it ourselves, else as typed (RoundNames). `event_reminder_words(notification)`: a reminder's line (EventReminderWords);
 * `event_change_words(notification)`: what changed at the reader's event (EventChangeWords)
 */
final class RoundNameTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RoundNames $roundNames,
        readonly private EventReminderWords $eventReminderWords,
        readonly private EventChangeWords $eventChangeWords,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('round_name', $this->roundNames->shown(...)),
            new TwigFunction('event_reminder_words', $this->eventReminderWords->of(...)),
            new TwigFunction('event_change_words', $this->eventChangeWords->of(...)),
        ];
    }
}
