<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The fields of a league in the internal API (docs/features/internal-api.md "Leagues").
 */
final class LeagueApiFields
{
    public const array CREATE = ['name', 'category', 'seriesId', 'organizationId', 'slug', 'description', 'rules'];

    public const array UPDATE = ['name', 'category', 'slug', 'description', 'rules'];

    public static function category(InternalApiInput $input, bool $required = false): null|RoundCategory
    {
        $value = $input->string('category', required: $required);

        if ($value === null) {
            return null;
        }

        $category = RoundCategory::tryFrom($value);

        if ($category === null) {
            $input->addError('category', 'must be one of: ' . implode(', ', array_map(static fn (RoundCategory $case): string => $case->value, RoundCategory::cases())) . '.');
        }

        return $category;
    }
}
