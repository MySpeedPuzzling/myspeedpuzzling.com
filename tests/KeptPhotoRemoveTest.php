<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * "Remove" of a kept photo stands inside the drop area, under the invisible file field that covers all of it. Without
 * its own place above the field a tap on it opens the file picker instead (seen when its class changed).
 */
final class KeptPhotoRemoveTest extends TestCase
{
    public function testRemoveLiesAboveTheFileField(): void
    {
        $root = dirname(__DIR__);
        $styles = (string) file_get_contents($root . '/assets/styles/components/_forms.scss');
        $template = (string) file_get_contents($root . '/templates/photo_stash/_kept_photo_input.html.twig');

        self::assertMatchesRegularExpression('/<button [^>]*class="link-button [^>]*data-action="kept-photo#remove"/', $template);

        $area = substr($styles, (int) strpos($styles, ".file-drop-area {\n"));
        self::assertSame(1, preg_match('/\n  \.file-drop-input \{[^}]*z-index: (\d+);/', $area, $field));
        self::assertSame(1, preg_match('/\n  \.btn,\n  \.link-button \{[^}]*position: relative;[^}]*z-index: (\d+);/', $area, $buttons));
        self::assertGreaterThan((int) $field[1], (int) $buttons[1]);
    }
}
