<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormType;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\FormType\CountryChoices;

final class CountryChoicesTest extends TestCase
{
    /**
     * The country pickers find a country by its English name and by its code, each a field of its own: with the code
     * behind the name in one field Tom Select's scoring lists other countries before the one whose code was typed
     */
    public function testAPickerSearchesTheEnglishNameAndTheCode(): void
    {
        $attributes = CountryChoices::choiceAttr('ca');

        foreach (['alias' => 'Canada', 'code' => 'ca'] as $field => $value) {
            self::assertContains($field, CountryChoices::TOM_SELECT_OPTIONS['searchField']);
            self::assertSame($value, $attributes['data-' . $field]);
        }
    }
}
