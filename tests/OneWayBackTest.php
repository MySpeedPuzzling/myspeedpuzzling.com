<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * One way back on a page: beside a trail the round arrow in front of it (_page_crumbs.html.twig, _breadcrumb.html.twig
 * `way_back: true`), "Back to ..." in words only where there is no trail. A page with both would lead to the same place
 * twice, one line under the other.
 */
final class OneWayBackTest extends TestCase
{
    /** Template => why both are there. One less: delete the line */
    private const array BOTH = [
        'online_moderation/page.html.twig' => 'docs/TODO.md "Online venue", not before March 2027',
        'online_venue/attendance.html.twig' => 'docs/TODO.md "Online venue", not before March 2027',
        'online_venue/event_door.html.twig' => 'docs/TODO.md "Online venue", not before March 2027',
        'online_venue/settings.html.twig' => 'docs/TODO.md "Online venue", not before March 2027',
        'puzzle_detail.html.twig' => 'Back in words on a phone, where the trail is not shown; the round arrow from 576 px up',
    ];

    public function testNoPageSaysBackInWordsBesideATrail(): void
    {
        $both = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../templates')->name('*.html.twig')->notPath('admin')->notName(['_back_button.html.twig', '_return_back_button.html.twig', '_page_crumbs.html.twig']) as $file) {
            $source = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());

            if (preg_match('/_(?:return_)?back_button\.html\.twig/', $source) === 1 && preg_match('/aria-label="breadcrumb"|_breadcrumb\.html\.twig|event_parts\/_crumbs\.html\.twig|_page_crumbs\.html\.twig/', $source) === 1) {
                $both[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }

        self::assertSame([], array_values(array_diff($both, array_keys(self::BOTH))), 'Leave out "Back to ..." and give the trail the round arrow.');
    }
}
