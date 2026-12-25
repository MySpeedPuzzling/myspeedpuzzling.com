<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Validator;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * "Enter a number from 1 to 100 000": the limits of every range are written like every other number of the site - by the
 * validator the container really uses for Symfony's `Range`.
 */
final class PlainNumberRangeValidatorTest extends KernelTestCase
{
    public function testTheLimitsAreWrittenLikeEveryNumberOfTheSite(): void
    {
        // As a page in English has it (Request::setLocale())
        $before = \Locale::getDefault();
        \Locale::setDefault('en');

        try {
            $range = new Range(notInRangeMessage: '{{ min }} - {{ max }}', min: 1, max: 100000);
            $violations = self::getContainer()->get(ValidatorInterface::class)->validate(100001, $range);
        } finally {
            \Locale::setDefault($before);
        }

        self::assertCount(1, $violations);
        self::assertSame("1 - 100\u{00A0}000", (string) $violations->get(0)->getMessage());
    }
}
