<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\LegalTextParts;
use Symfony\Component\Yaml\Yaml;

final class LegalTextPartsTest extends TestCase
{
    public function testAPassageIsKeptOnlyWhileItsNameIsOn(): void
    {
        $text = "Photos[[cloudflare_storage]] and more[[timelapse]], vidéos 動画\nand clips[[/timelapse]] at Cloudflare[[/cloudflare_storage]].[[timelapse]] Yes.[[/timelapse]]";

        self::assertSame('Photos.', LegalTextParts::keep($text, []));
        self::assertSame('Photos and more at Cloudflare.', LegalTextParts::keep($text, [LegalTextParts::CLOUDFLARE_STORAGE]));
        self::assertSame('Photos. Yes.', LegalTextParts::keep($text, [LegalTextParts::TIMELAPSE]));
        self::assertSame("Photos and more, vidéos 動画\nand clips at Cloudflare. Yes.", LegalTextParts::keep($text, LegalTextParts::NAMES));
    }

    /**
     * The same passages hang on the same switch in every language, every marker is closed, and nothing of a time-lapse,
     * of solving in advance or of the Cloudflare bucket is said where they are off (venue.md §7). Tables in the lounge
     * are not built.
     */
    #[DataProvider('locales')]
    public function testTheLegalTextsSayOnlyWhatIsOn(string $locale, string $switchedOff, string $tables): void
    {
        $english = self::texts('en');

        foreach (self::texts($locale) as $key => $text) {
            self::assertSame(self::markers($english[$key]), self::markers($text), "{$locale} {$key}: the same passages as in English");

            $none = LegalTextParts::keep($text, []);
            $all = LegalTextParts::keep($text, LegalTextParts::NAMES);

            self::assertStringNotContainsString('[[', $none . $all, "{$locale} {$key}");
            self::assertDoesNotMatchRegularExpression($switchedOff, $none, "{$locale} {$key}");
            self::assertMatchesRegularExpression($switchedOff, $all, "{$locale} {$key}");
            self::assertDoesNotMatchRegularExpression($tables, $all, "{$locale} {$key}");

            // An own bucket elsewhere than at R2's EU endpoint: the time-lapse is said, the storage is not
            $timelapseOnly = LegalTextParts::keep($text, [LegalTextParts::TIMELAPSE]);
            self::assertStringNotContainsString('[[', $timelapseOnly, "{$locale} {$key}");
            self::assertStringNotContainsString('Cloudflare R2', $timelapseOnly, "{$locale} {$key}");
            self::assertMatchesRegularExpression($switchedOff, $timelapseOnly, "{$locale} {$key}");

            // The bucket is there first, the time-lapse comes later: the storage is named, the time-lapse is not
            $storageOnly = LegalTextParts::keep($text, [LegalTextParts::CLOUDFLARE_STORAGE]);
            self::assertStringNotContainsString('[[', $storageOnly, "{$locale} {$key}");
            self::assertDoesNotMatchRegularExpression($switchedOff, str_replace('Cloudflare R2', '', $storageOnly), "{$locale} {$key}");
            self::assertSame($key === 'privacy_policy.content_v2', str_contains($storageOnly, 'Cloudflare R2'), "{$locale} {$key}");
            self::assertStringNotContainsString('LiveKit', $all, "{$locale} {$key}");

            // The cookies of small choices, in every language
            self::assertSame($key === 'privacy_policy.content_v2' ? 1 : 0, substr_count($none, '<code>msp_share_format</code>'), "{$locale} {$key}");
            self::assertSame($key === 'privacy_policy.content_v2' ? 1 : 0, substr_count($none, '<code>msp_compare_aside</code>'), "{$locale} {$key}");
            self::assertSame($key === 'privacy_policy.content_v2' ? 1 : 0, substr_count($none, '<code>msp_kept_…</code>'), "{$locale} {$key}");

            // The cookie of the dark look: named once, only when everybody can choose
            self::assertStringNotContainsString('msp_look', $none, "{$locale} {$key}");
            self::assertSame($key === 'privacy_policy.content_v2' ? 1 : 0, substr_count(LegalTextParts::keep($text, [LegalTextParts::DARK_LOOK]), 'msp_look'), "{$locale} {$key}");
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function locales(): iterable
    {
        yield 'en' => ['en', '~time-?lapse|in advance|solv(?:e|ed|ing) offline|Cloudflare R2~iu', '~at a table|its tables~iu'];
        yield 'cs' => ['cs', '~časosběr|skládání předem|skládání offline|složili offline|Cloudflare R2~iu', '~ke stolu|u stolu|jeho stolů~iu'];
        yield 'de' => ['de', '~Zeitraffer|im Voraus|offline|Cloudflare R2~iu', '~an einen Tisch|am Tisch|ihrer Tische~iu'];
        yield 'es' => ['es', '~time-?lapse|por adelantado|offline|Cloudflare R2~iu', '~a una mesa|la mesa|sus mesas~iu'];
        yield 'fr' => ['fr', "~time-?lapse|fait à l'avance|hors ligne|Cloudflare R2~iu", '~à une table|la table|ses tables~iu'];
        yield 'ja' => ['ja', '~タイムラプス|事前の完成|事前に完成|オフライン|Cloudflare R2~u', '~テーブルに着く|そのテーブル~u'];
    }

    /**
     * @return array<string, string>
     */
    private static function texts(string $locale): array
    {
        $messages = Yaml::parseFile(dirname(__DIR__, 2) . "/translations/messages.{$locale}.yml");
        self::assertIsArray($messages);
        $texts = [];

        foreach (['privacy_policy' => 'content_v2', 'data_deletion' => 'content'] as $section => $key) {
            self::assertIsArray($messages[$section]);
            self::assertIsString($messages[$section][$key]);
            $texts["{$section}.{$key}"] = $messages[$section][$key];
        }

        return $texts;
    }

    /**
     * @return array<string, int>
     */
    private static function markers(string $text): array
    {
        preg_match_all('~\[\[/?[a-z_]+\]\]~', $text, $found);
        $counts = array_count_values($found[0]);
        ksort($counts);

        foreach (array_keys($counts) as $marker) {
            self::assertContains(trim($marker, '[]/'), LegalTextParts::NAMES);
        }

        return $counts;
    }
}
