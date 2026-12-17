<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One thing still to do on a wizard's last page, "All set" (templates/event_wizard/done.html.twig): its name, a line about
 * it, and its button. `share` = the button shares `url` instead of opening it.
 */
readonly final class WizardNextThing
{
    /**
     * @param array<string, string> $routeParameters
     */
    public function __construct(
        public string $key,
        public string $icon,
        public string $titleKey,
        public string $helpKey,
        public string $buttonKey,
        public null|string $route = null,
        public array $routeParameters = [],
        public null|string $shareUrl = null,
    ) {
    }

    public static function share(string $url, string $helpKey = 'event_wizard.done.share_help'): self
    {
        return new self('share', 'bi-megaphone', 'event_wizard.done.share', $helpKey, 'event_wizard.done.share_do', shareUrl: $url);
    }

    /**
     * @param array<string, string> $routeParameters
     */
    public static function publish(string $route, array $routeParameters): self
    {
        return new self('publish', 'bi-globe2', 'event_wizard.done.publish', 'event_wizard.done.publish_help', 'event_wizard.review.title', $route, $routeParameters);
    }

    /**
     * Two at most: what is missing first, then the way out to the players ($last - share it, or publish it)
     *
     * @param list<self> $missing
     *
     * @return list<self>
     */
    public static function two(array $missing, null|self $last): array
    {
        return $last === null ? array_slice($missing, 0, 2) : [...array_slice($missing, 0, 1), $last];
    }
}
