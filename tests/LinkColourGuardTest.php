<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * DESIGN.md "The Link Rule": one colour for every link, a line under the ones in running text, names dark and without one.
 */
final class LinkColourGuardTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../';

    public function testTheFirstPaintHasTheSameLinkColourAsTheStyles(): void
    {
        $variables = $this->read('assets/styles/_variables.scss');

        self::assertMatchesRegularExpression('~^\$link-color:\s+\$primary-ink !default;~m', $variables);
        self::assertSame(1, preg_match('~^\$primary-ink:\s+(#[0-9a-f]{6})~m', $variables, $ink));
        self::assertStringContainsString('a{color:' . $ink[1] . ';text-decoration:none}', $this->read('templates/base.html.twig'));
    }

    /** The class gives a link the light coral, too pale for words (2.9:1 on white) */
    public function testNoLinkIsColouredWithTheLightCoral(): void
    {
        $found = [];

        foreach (Finder::create()->files()->in(self::ROOT . 'templates')->name('*.twig')->notPath('~emails?/~') as $file) {
            if (preg_match('~<a\s(?:\{\{.*?\}\}|"(?:\{\{.*?\}\}|[^"])*"|[^>"])*class="[^"]*\btext-primary\b~', $file->getContents(), $link) === 1) {
                $found[] = $file->getRelativePathname() . ': ' . $link[0];
            }
        }

        self::assertSame([], $found, 'A link has its colour by itself, a name of a person or a puzzle gets the class "name-link"');
    }

    /** Until the events of February 2027 are over (docs/TODO.md) */
    public function testTheOnlineEventsPagesKeepTheirLinks(): void
    {
        self::assertSame(1, preg_match("~links_as_before = .+ matches '(/[^']+/)'~", $this->read('templates/base.html.twig'), $rule));

        foreach (['online_stage', 'online_control_room', 'online_join_page', 'compete_page', 'competition_display_control', 'round_stopwatch', 'competition_join_invite', 'series_online_timing'] as $route) {
            self::assertMatchesRegularExpression($rule[1], $route);
        }

        foreach (['event_detail', 'competition_name_tags', 'manage_competition', 'puzzle_detail', 'admin_puzzle_approvals'] as $route) {
            self::assertDoesNotMatchRegularExpression($rule[1], $route);
        }

        // Pages with a <body> of their own
        foreach (['live_results/_layout.html.twig', 'online_broadcast_seat/page.html.twig'] as $layout) {
            self::assertMatchesRegularExpression('~<body class="[^"]*\blinks-as-before\b~', $this->read('templates/' . $layout));
        }
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT . $path);
    }
}
