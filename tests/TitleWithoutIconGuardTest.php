<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * No icon beside a title, of a page, a window or a part of one (docs/design-system/decisions/controls-and-forms.md).
 */
final class TitleWithoutIconGuardTest extends TestCase
{
    private const string MARCH = 'an online event and the page behind its QR code stay as they are until after 28 February 2027';
    private const array ON_PURPOSE = [
        'compete/_screen_second.html.twig' => self::MARCH,
        'compete/_screens_other.html.twig' => self::MARCH,
        'compete/_screens_round.html.twig' => self::MARCH,
        'compete/advance.html.twig' => self::MARCH,
        'compete/not_found.html.twig' => self::MARCH,
        'competitor_page/page.html.twig' => self::MARCH,
        'online_rounds/control_video.html.twig' => self::MARCH,
        'filters/_part.html.twig' => 'the icon is the filter\'s, the same as on its pill',
        'onboarding/getting_started.html.twig' => 'stands where the other steps have their number',
    ];

    public function testNoIconStandsBeforeATitle(): void
    {
        $found = [];
        $templates = dirname(__DIR__) . '/templates';

        foreach (Finder::create()->files()->in($templates)->name('*.twig')->exclude(['admin', 'emails']) as $file) {
            $markup = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());

            if (preg_match('/<(h[1-6])\b[^>]*>\s*(?:\{%[^%]*%\}\s*)*(?:<span[^>]*>\s*)?(?:<i |\{\{-?\s*own_icon)/', $markup) === 1) {
                $found[] = $file->getRelativePathname();
            }
        }

        sort($found);
        $expected = array_keys(self::ON_PURPOSE);
        sort($expected);

        self::assertSame($expected, $found, 'A title says it in words. An icon that is no decoration comes into the list, with its reason.');
    }
}
