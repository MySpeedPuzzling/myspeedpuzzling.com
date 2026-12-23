<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * Where a moderator came from to a review (`?return=`, posted along by its forms): the list with its filters and page,
 * so a decision lands back on it. Only a same-site address counts (ReturnUrl), else the review falls back to the bare list.
 */
readonly final class ModerationReturn
{
    private function __construct(
        public null|string $url,
        private null|string $title,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        $url = ReturnUrl::tryFrom($request->query->getString('return')) ?? ReturnUrl::tryFrom($request->request->getString('return'));
        $title = $request->query->getString('return_title') ?: $request->request->getString('return_title');

        return new self(
            url: $url?->path,
            title: $url !== null && $title !== '' ? $title : null,
        );
    }

    /**
     * Keeps the way back on a link or redirect to the review itself (a refused decision).
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        return array_filter([
            'return' => $this->url,
            'return_title' => $this->title,
        ], static fn (null|string $value): bool => $value !== null);
    }
}
