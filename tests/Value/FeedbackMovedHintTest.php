<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\FeedbackMovedHint;

final class FeedbackMovedHintTest extends TestCase
{
    public function testTheHintIsShownUntilItsDateAndNeverAfter(): void
    {
        $until = new DateTimeImmutable(FeedbackMovedHint::UNTIL);

        self::assertTrue(FeedbackMovedHint::isShownAt($until->modify('-1 second')));
        self::assertFalse(FeedbackMovedHint::isShownAt($until));
        self::assertFalse(FeedbackMovedHint::isShownAt($until->modify('+1 day')));
    }
}
