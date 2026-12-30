<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * In the apps a plain link to a place on the same page (`href="#…"`) is a visit: the page loads again and what was typed is
 * gone (docs/features/mobile-apps/native-chrome.md "Links to a place on the same page"). So such a link has an action of its
 * own - `jump-link#jump`, in a refused form `jump-link#field` - or says with is_web() what the apps do.
 */
final class SamePageLinksInTheAppsTest extends TestCase
{
    private const string ONLY_READ = 'nothing is typed on this page: in the apps it only loads again (docs/TODO.md "Links to a place on the same page")';

    private const string MODERATORS = 'a list of the moderators: its forms are one number or one choice and a button (docs/TODO.md)';

    /** Template => why its links may stay plain */
    private const array PLAIN = [
        'admin/duplicate_results.html.twig' => self::MODERATORS,
        'admin/suspicious_times/_puzzle_card.html.twig' => self::MODERATORS,
        'artist/directory.html.twig' => self::ONLY_READ,
        'base.html.twig' => '"Skip to content" is seen only with a keyboard',
        'event_parts/_detail_side.html.twig' => self::ONLY_READ,
        'event_parts/_facts_strip_event.html.twig' => self::ONLY_READ,
        'event_parts/_going_action.html.twig' => self::ONLY_READ,
        'home_feed/feed.html.twig' => 'on the website only, by {% if web %} around it',
        'moderators/guide.html.twig' => 'what holds the links has the action, on the website only',
        'online_rounds/control.html.twig' => self::ONLINE,
        'online_rounds/control_video.html.twig' => self::ONLINE,
        'online_stage/page.html.twig' => self::ONLINE,
        'online_venue/_attendance_list.html.twig' => self::ONLINE,
        'organizer_guide.html.twig' => self::ONLY_READ,
        'player_statistics/_member_sections.html.twig' => self::ONLY_READ,
        'puzzle/brands_directory.html.twig' => self::ONLY_READ,
    ];

    private const string ONLINE = 'an organiser\'s page of an online event (docs/TODO.md "Links to a place on the same page")';

    public function testALinkToAPlaceOnTheSamePageDoesNotLoadItAgainInTheApps(): void
    {
        $plain = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../templates')->name('*.twig') as $file) {
            // The words of a comment are no link. A "}}" or "%}" inside the tag may hold a ">"
            $content = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());
            preg_match_all('/<a\s(?:\{\{.*?\}\}|\{%.*?%\}|[^>])*>/s', $content, $links);

            foreach ($links[0] as $link) {
                if (preg_match('/\shref="#[^"]/', $link) === 1 && preg_match('/data-action=|is_web\(\)/', $link) !== 1) {
                    $plain[$file->getRelativePathname()] = true;
                }
            }
        }

        ksort($plain);

        self::assertSame(
            array_keys(self::PLAIN),
            array_keys($plain),
            'Give the link data-turbo="false" data-controller="jump-link" data-action="jump-link#jump". A template in the list whose links are gone or have it leaves the list',
        );
    }
}
