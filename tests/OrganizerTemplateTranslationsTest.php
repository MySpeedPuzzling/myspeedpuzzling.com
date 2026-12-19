<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * A text that is missing stands on the page as its raw key ("organizer.remove" on a button). Every key written whole in
 * the organiser and league manage templates, and in the two "Who can see" sharing pages (collection, gallery), exists;
 * one joined from parts is not seen here.
 */
final class OrganizerTemplateTranslationsTest extends TestCase
{
    private const array TEMPLATES = ['organizer', 'league_manage', 'league_roster', 'collection_sharing', 'gallery_sharing'];

    public function testEveryKeyWrittenInTheTemplatesHasAText(): void
    {
        $root = dirname(__DIR__);
        $messages = Yaml::parseFile($root . '/translations/messages.en.yml');
        self::assertIsArray($messages);
        $sections = implode('|', array_map(static fn (int|string $section): string => preg_quote((string) $section, '/'), array_keys($messages)));
        $checked = 0;
        $missing = [];

        foreach (new Finder()->files()->name('*.twig')->in(array_map(static fn (string $folder): string => $root . '/templates/' . $folder, self::TEMPLATES)) as $template) {
            // A key followed by "~" is only the beginning of one
            preg_match_all('/[\'"]((?:' . $sections . ')(?:\.\w+)+)[\'"](?!\s*~)/', $template->getContents(), $found);

            foreach (array_unique($found[1]) as $key) {
                if (str_ends_with($key, '.twig')) {
                    continue;
                }

                $checked++;
                $text = $messages;

                foreach (explode('.', $key) as $part) {
                    $text = is_array($text) ? $text[$part] ?? null : null;
                }

                if (!is_string($text)) {
                    $missing[] = $template->getRelativePathname() . ': ' . $key;
                }
            }
        }

        self::assertGreaterThan(200, $checked);
        self::assertSame([], $missing);
    }
}
