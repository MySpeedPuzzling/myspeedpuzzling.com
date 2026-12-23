<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;

/**
 * `?brand=<manufacturer id>` of the moderation lists (docs/features/puzzle-approvals.md "Filters"). Anything but an id
 * switches the filter off, never an error page.
 */
readonly final class ModerationBrandFilter
{
    public function __construct(
        public null|string $brandId = null,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        return self::fromValue($request->query->getString('brand'));
    }

    public static function fromValue(string $brand): self
    {
        return new self(Uuid::isValid($brand) ? strtolower($brand) : null);
    }

    public function isEmpty(): bool
    {
        return $this->brandId === null;
    }

    /**
     * The query parameters that keep the filter on a link (the tabs, paging).
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        return $this->brandId !== null ? ['brand' => $this->brandId] : [];
    }
}
