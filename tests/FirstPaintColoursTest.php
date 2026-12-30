<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The colours base.html.twig paints before the site's sheet has arrived exist twice: there for the light look, in
 * _dark_look.html.twig for the dark one. One left out would blink light on a dark page.
 */
final class FirstPaintColoursTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../templates/';

    /** Rule and property => why both looks have the same colour */
    private const array THE_SAME_IN_BOTH = [
        '.placeholder background-color' => 'the colour of its words',
        '.custom-table-wrapper box-shadow' => 'a black shadow',
        '.shadow-sm box-shadow' => 'a black shadow',
        '.navbar-tool-label background-color' => 'the red of a count, with white words',
        '.navbar-tool-label color' => 'white words on the red',
        '.bg-primary color' => 'white words in both',
    ];

    public function testEveryColourTurnsOrIsMeantToStay(): void
    {
        preg_match('~<style>(@font-face.*?)</style>~s', (string) file_get_contents(self::TEMPLATES . 'base.html.twig'), $light);
        preg_match('~<style media="\{\{ media }}">(.*?)</style>~s', (string) file_get_contents(self::TEMPLATES . '_dark_look.html.twig'), $dark);

        $light = $this->colours($light[1] ?? '');
        // Purple or coral, by the sheet the page links: the first is enough to see that the line is there
        $dark = $this->colours((string) preg_replace("~\{\{ coral \? '(#[0-9a-f]{6})' : '#[0-9a-f]{6}' }}~", '$1', $dark[1] ?? ''));

        self::assertGreaterThan(15, count($light));
        self::assertSame(array_values(array_diff($light, array_keys(self::THE_SAME_IN_BOTH))), $dark, 'the same rules in the same order');
        self::assertSame([], array_diff(array_keys(self::THE_SAME_IN_BOTH), $light), 'listed, but not painted any more');
    }

    /**
     * @return list<string> "rule property"
     */
    private function colours(string $css): array
    {
        $found = [];
        preg_match_all('~([^{}]+)\{([^{}]*)}~', $css, $rules, PREG_SET_ORDER);

        foreach ($rules as [, $rule, $lines]) {
            foreach (explode(';', $lines) as $line) {
                if (preg_match('~^([a-z-]+):(?!.*url\().*(?:#[0-9a-f]{3,8}\b|rgba?\(|currentcolor)~i', $line, $property) === 1) {
                    $found[] = trim($rule) . ' ' . $property[1];
                }
            }
        }

        return $found;
    }
}
