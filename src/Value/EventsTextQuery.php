<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The events page's text rule (docs/features/events-page/README.md "Search"), in PHP: every typed word must be in the
 * folded text (SearchText::fold()), and `wjpc` / `ejpc` also find their full names. The browser half is
 * createQueryMatcher() in assets/events_index.js; EventsSearchTwigExtension (the page loaded with `?q=`) and the site
 * search's organizers and events (SiteSearch) use this one.
 */
readonly final class EventsTextQuery
{
    /**
     * Typed abbreviations that also find their full name (already folded) - assets/events_index.js ALIASES
     */
    public const array ALIASES = [
        'wjpc' => 'world jigsaw puzzle championship',
        'ejpc' => 'european jigsaw puzzle championship',
    ];

    /**
     * @param list<string> $tokens folded words, none empty
     */
    private function __construct(
        public array $tokens,
    ) {
    }

    public static function fromUserInput(string $query): self
    {
        return new self(array_values(array_filter(
            explode(' ', SearchText::fold($query)),
            static fn (string $token): bool => $token !== '',
        )));
    }

    public function isEmpty(): bool
    {
        return $this->tokens === [];
    }

    /**
     * Whether every typed word is in the folded text - nothing typed matches everything
     */
    public function matches(string $foldedText): bool
    {
        foreach ($this->tokens as $token) {
            $alias = self::ALIASES[$token] ?? null;

            if (!str_contains($foldedText, $token) && ($alias === null || !str_contains($foldedText, $alias))) {
                return false;
            }
        }

        return true;
    }
}
