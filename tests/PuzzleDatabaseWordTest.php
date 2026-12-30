<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The place where all puzzles are is called "puzzle database" in every language, never "catalogue"
 * (.claude/rules/translations.md). English "catalogue number" is the brand's own number and stays allowed.
 */
final class PuzzleDatabaseWordTest extends TestCase
{
    private const string OLD_WORD = '~k[aá]talog|cat[aá]log(?!(?:ue)? numbers?\b)|カタログ~iu';

    /**
     * Keys that keep the word => why
     */
    private const array KEEPS_IT = [
        'messages.badges.badge.cataloger' => 'the name of a badge people have',
        'messages.puzzle_detail.summary.facts.product_number' => 'Czech for the brand\'s own number',
        'messages.data_deletion.content' => 'a legal text',
        'messages.admin.moderators.intro' => 'a page of the admins',
        'messages.online_rounds.settings.reference.catalogue' => 'online events stay as they are until 28 February 2027 (docs/TODO.md)',
        'messages.online_rounds.settings.reference.flash.removed' => 'the same',
        'emails.moderator_invitation.preheader' => 'moderators, the word of their guide',
        'emails.moderator_invitation.content' => 'the same',
        'emails.moderator_role_granted.preheader' => 'the same',
        'emails.moderator_role_granted.content' => 'the same',
    ];

    public function testThePlaceIsCalledPuzzleDatabase(): void
    {
        $files = glob(dirname(__DIR__) . '/translations/*.yml');
        self::assertIsArray($files);
        self::assertGreaterThan(20, count($files));

        $found = [];
        $kept = [];

        foreach ($files as $file) {
            $messages = Yaml::parseFile($file);
            self::assertIsArray($messages);
            [$domain, $locale] = explode('.', basename($file));

            foreach (self::texts($messages, $domain) as $key => $text) {
                if (preg_match(self::OLD_WORD, $text) !== 1) {
                    continue;
                }

                if (isset(self::KEEPS_IT[$key])) {
                    $kept[$key] = true;
                } else {
                    $found[] = "{$locale} {$key}: {$text}";
                }
            }
        }

        self::assertSame([], $found, 'Say "puzzle database" (the six words: .claude/rules/translations.md)');
        self::assertSame([], array_values(array_diff(array_keys(self::KEEPS_IT), array_keys($kept))), 'These no longer have the word: take them off the list');
    }

    /** The app names its notification channel itself, as the switch on the website */
    public function testAndroidsNotificationChannelHasTheSameName(): void
    {
        foreach (['en' => '', 'cs' => '-cs', 'de' => '-de', 'es' => '-es', 'fr' => '-fr', 'ja' => '-ja'] as $locale => $folder) {
            $messages = Yaml::parseFile(dirname(__DIR__) . "/translations/messages.{$locale}.yml");
            self::assertIsArray($messages);
            $strings = file_get_contents(dirname(__DIR__) . "/android/app/src/main/res/values{$folder}/strings.xml");
            self::assertIsString($strings);

            $name = iterator_to_array(self::texts($messages, 'messages'))['messages.native_app.push.categories.catalogue.label'] ?? '';
            self::assertStringContainsString("<string name=\"push_channel_catalogue\">{$name}</string>", $strings, $locale);
        }
    }

    public function testTheBrandsNumberIsAllowed(): void
    {
        self::assertSame(0, preg_match(self::OLD_WORD, 'The catalogue number or the catalog number on the box'));
        self::assertSame(1, preg_match(self::OLD_WORD, 'Find it in the catalogue'));
        self::assertSame(1, preg_match(self::OLD_WORD, 'Im Puzzle-Katalog'));
    }

    /**
     * @param array<mixed> $texts
     * @return iterable<string, string>
     */
    private static function texts(array $texts, string $path): iterable
    {
        foreach ($texts as $key => $text) {
            if (is_array($text)) {
                yield from self::texts($text, "{$path}.{$key}");
            } elseif (is_string($text)) {
                yield "{$path}.{$key}" => $text;
            }
        }
    }
}
