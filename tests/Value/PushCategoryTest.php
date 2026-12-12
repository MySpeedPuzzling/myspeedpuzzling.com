<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;

/**
 * The `questions` push category of puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"): the three
 * Q&A types belong to it, it is on by default (asks are capped at 2 a week), a tap opens it in Home (D-push-tab: the bell
 * and the question card live there, never on Puzzles' deep stack), and the push page lists it only while puzzle Q&A is
 * visible.
 */
final class PushCategoryTest extends TestCase
{
    public function testTheQaTypesAreQuestionsOnByDefaultAndOpenInHome(): void
    {
        foreach ([NotificationType::PuzzleQuestionAsked, NotificationType::PuzzleQuestionAnswered, NotificationType::PuzzleAnswerHelpful] as $type) {
            self::assertSame(PushCategory::Questions, PushCategory::ofNotificationType($type), $type->value);
        }

        self::assertSame('questions', PushCategory::Questions->value, 'the shells know the name');
        self::assertTrue(PushCategory::Questions->enabledByDefault());
        self::assertSame('home', PushCategory::Questions->tab());
        // The feed's other social categories open in Home too
        foreach ([PushCategory::Reactions, PushCategory::Faster, PushCategory::Comments] as $category) {
            self::assertSame('home', $category->tab(), $category->value);
        }
    }

    public function testQuestionsIsListedOnlyWhilePuzzleQaIsVisible(): void
    {
        self::assertFalse(PushCategory::Questions->shownFor(true, true, false));
        self::assertFalse(PushCategory::Questions->shownFor(true, true));
        self::assertTrue(PushCategory::Questions->shownFor(false, false, true), 'independent of hiding applause or comments');
    }
}
