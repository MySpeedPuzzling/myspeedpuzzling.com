<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Validator;

use SpeedPuzzling\Web\Value\PlainNumber;
use Symfony\Component\Validator\Constraints\RangeValidator;

/**
 * Every "Enter a number from … to …": the limits are written like every number of the site ("100 000", PlainNumber). It
 * stands in for Symfony's own validator of `Range` (config/services.php), so a form needs nothing for it.
 */
final class PlainNumberRangeValidator extends RangeValidator
{
    protected function formatValue(mixed $value, int $format = 0): string
    {
        return is_int($value) ? PlainNumber::format($value) : parent::formatValue($value, $format);
    }
}
