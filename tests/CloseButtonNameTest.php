<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * An × has no words, so VoiceOver and TalkBack say only "button" unless it has a name (`forms.close`).
 */
final class CloseButtonNameTest extends TestCase
{
    public function testEveryCloseButtonHasAName(): void
    {
        $nameless = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig') as $file) {
            preg_match_all('/<button\b(?:"[^"]*"|[^">])*>/', $file->getContents(), $buttons);

            foreach ($buttons[0] as $button) {
                if (str_contains($button, 'btn-close') && str_contains($button, 'aria-label=') === false) {
                    $nameless[] = $file->getRelativePathname() . ': ' . $button;
                }
            }
        }

        self::assertSame([], $nameless);
    }
}
