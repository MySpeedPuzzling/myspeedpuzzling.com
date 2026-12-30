<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;

/**
 * The place on a page a form's redirect leads to (`/en/my-profile#hidden-results`), kept in the session for the request
 * that follows that redirect (AnchorAfterFormSubscriber).
 */
final readonly class PageAnchor
{
    private const string KEPT_FOR = '+1 minute';

    private function __construct(
        public string $path,
        public string $anchor,
        public DateTimeImmutable $until,
    ) {
    }

    /**
     * @param null|string $before the anchor of the redirect before this one: as in a browser it lives on until another is named
     */
    public static function ofRedirect(Request $request, string $location, null|string $before, DateTimeImmutable $now): null|self
    {
        $address = parse_url($location);

        if ($address === false || ($address['host'] ?? $request->getHost()) !== $request->getHost()) {
            return null;
        }

        $anchor = rawurldecode($address['fragment'] ?? '');
        $anchor = $anchor === '' ? $before : $anchor;

        return $anchor === null ? null : new self(rawurldecode($address['path'] ?? '/'), $anchor, $now->modify(self::KEPT_FOR));
    }

    public function isFor(Request $request, DateTimeImmutable $now): bool
    {
        return $now < $this->until && rawurldecode($request->getBaseUrl() . $request->getPathInfo()) === $this->path;
    }
}
