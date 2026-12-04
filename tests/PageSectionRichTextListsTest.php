<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * An organiser's rich text section (docs/features/competitions-management/public-page.md) keeps its numbered and
 * bulleted lists with their nesting styles (circle / lower-alpha): `.page-section-rich-text` gives `ul` and `ol` their
 * markers and indent explicitly (browser verification of PR #136: the rules of an event lost their numbers while
 * base.html.twig's critical CSS still reset every list - PlainListMarkersTest).
 */
final class PageSectionRichTextListsTest extends TestCase
{
    public function testTheRichTextGivesItsListsTheirMarkersAndIndent(): void
    {
        $styles = (string) file_get_contents(__DIR__ . '/../assets/styles/_page-sections.scss');
        $richText = substr($styles, (int) strpos($styles, '.page-section-rich-text {'));

        self::assertMatchesRegularExpression('/\bul\s*\{\s*list-style:\s*disc;/', $richText);
        self::assertMatchesRegularExpression('/\bol\s*\{\s*list-style:\s*decimal;/', $richText);
        self::assertMatchesRegularExpression('/padding-left:\s*[1-9]/', $richText);
    }
}
