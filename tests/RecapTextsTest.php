<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapTextPicker;
use SpeedPuzzling\Web\Value\OwnBestOutlook;
use SpeedPuzzling\Web\Value\RecapTextSet;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The texts the recap's prediction card draws from (docs/features/insights/prediction-feel.md "The texts"): as many in
 * every language as RecapTextSet counts, short, about the prediction or the puzzle - never about a slow player - and
 * never odds.
 */
final class RecapTextsTest extends TestCase
{
    private const array LOCALES = ['cs', 'de', 'en', 'es', 'fr', 'ja'];
    private const int LONGEST_MESSAGE = 45;

    /** "ball" / "koule" alone means nothing (Jan 2026-12-14) */
    private const array CRYSTAL_BALL = [
        'en' => ['/\bball\b/iu', '/crystal ball/iu'],
        'cs' => ['/\bkoul\w*/iu', '/věšteck\w+ koul\w*/iu'],
        'de' => ['/\w*kugel\b/iu', '/kristallkugel/iu'],
        'es' => ['/\bbola\b/iu', '/bola de cristal/iu'],
        'fr' => ['/\bboule\b/iu', '/boule de cristal/iu'],
        'ja' => ['/玉/u', '/水晶玉/u'],
    ];

    public function testEveryLanguageHasEveryTextOfEverySet(): void
    {
        $expected = [...RecapTextPicker::teamMessages(true)];

        foreach (RecapTextSet::cases() as $set) {
            foreach (['headline', 'headline_you', 'message', 'message_you'] as $kind) {
                $expected = [...$expected, ...RecapTextPicker::keys($set, $kind)];
            }

            self::assertGreaterThan(0, $set->counts()['headline'] + $set->counts()['headline_you']);
            self::assertGreaterThan(0, $set->counts()['message'] + $set->counts()['message_you']);
        }

        sort($expected);

        foreach (self::LOCALES as $locale) {
            $keys = array_keys(self::texts($locale)['recap_prediction.say']);
            sort($keys);
            self::assertSame($expected, $keys, $locale);
        }
    }

    public function testTheMessagesAreShortAndKind(): void
    {
        foreach (self::LOCALES as $locale) {
            [$ball, $crystalBall] = self::CRYSTAL_BALL[$locale];
            $ballsOfSet = [];

            foreach (self::texts($locale)['recap_prediction.say'] as $key => $text) {
                self::assertNotSame('', trim($text), "{$locale}: {$key}");
                self::assertSame(preg_match_all($ball, $text), preg_match_all($crystalBall, $text), "{$locale}: {$key}: always the whole \"crystal ball\": {$text}");

                if (str_contains($key, '.message')) {
                    self::assertLessThanOrEqual(self::LONGEST_MESSAGE, mb_strlen($text), "{$locale}: {$key}: {$text}");

                    if (preg_match($crystalBall, $text) === 1) {
                        $set = explode('.', $key)[2];
                        $ballsOfSet[$set] = ($ballsOfSet[$set] ?? 0) + 1;
                    }
                }
            }

            foreach ($ballsOfSet as $set => $count) {
                self::assertLessThanOrEqual(2, $count, "{$locale}: {$set}: more than two crystal balls get old");
            }
        }
    }

    /**
     * The sentences next to the player's own best time on the puzzle page (OwnBestOutlook) - the same rules
     */
    public function testTheOwnBestTextsAreCompleteShortAndKind(): void
    {
        $expected = ['insights.estimate.own_best.best', 'insights.estimate.own_best.here'];

        foreach (OwnBestOutlook::cases() as $outlook) {
            foreach (range(1, OwnBestOutlook::TEXTS) as $number) {
                $expected[] = $outlook->translationKey($number);
            }
        }

        foreach (self::LOCALES as $locale) {
            [$ball, $crystalBall] = self::CRYSTAL_BALL[$locale];
            $texts = array_filter(self::texts($locale)['insights.estimate'], static fn (string $key): bool => str_starts_with($key, 'insights.estimate.own_best.'), ARRAY_FILTER_USE_KEY);
            self::assertEqualsCanonicalizing($expected, array_keys($texts), $locale);

            foreach ($texts as $key => $text) {
                self::assertSame(preg_match_all($ball, $text), preg_match_all($crystalBall, $text), "{$locale}: {$key}: {$text}");
                self::assertLessThanOrEqual(self::LONGEST_MESSAGE, mb_strlen($text), "{$locale}: {$key}: {$text}");
            }
        }
    }

    public function testNoOddsAndNoFailureWordingOnTheCards(): void
    {
        foreach (self::LOCALES as $locale) {
            $texts = self::texts($locale);

            foreach ([...$texts['recap_prediction'], ...$texts['insights.estimate']] as $key => $text) {
                // "Half of the pieces wore camouflage" is a joke, not odds
                $half = str_contains($key, '.say.') ? '' : '|half of|polovina|die Hälfte|la mitad|la moitié|半分';
                self::assertDoesNotMatchRegularExpression('/\b\d+ (in|z|von|de cada|sur) \d+\b|50 ?%|80 ?%' . $half . '/iu', $text, "{$locale}: {$key}: odds belong to the methodology page only");
            }
        }

        foreach (self::texts('en')['recap_prediction'] as $key => $text) {
            // The crystal ball may miss something, never the player
            $text = str_replace('crystal ball missed', '', $text);
            self::assertDoesNotMatchRegularExpression('/\b(miss(ed)?(?! you\b)|behind|fail(ed)?|too slow|slower than|worse|window|band)\b/i', $text, $key);
        }
    }

    /**
     * We know the time, never the reason: a longer one can come from a long break since the last solve, a child at the
     * table or a tricky picture. "Up to 55 min on a slower day" told a player it was them (feedback 2026-12-14).
     */
    public function testALongerTimeIsNeverASlowDay(): void
    {
        $patterns = [
            'en' => '/\b(slow\w*|(great|good|bad|off) day)\b/iu',
            'cs' => '/pomal|\bden\b|\bdne\b/iu',
            'de' => '/langsam|ruhiger|\bTag\b/iu',
            'es' => '/\blent[oa]|tranquil|\bdía\b/iu',
            'fr' => '/\blent|tranquil|\bjour\b/iu',
            'ja' => '/ゆっくり|遅い|不調|調子の悪い|の日/u',
        ];

        foreach (self::LOCALES as $locale) {
            $texts = self::texts($locale);

            $checked = [
                ...$texts['recap_prediction'],
                ...$texts['insights.estimate'],
                ...$texts['insights.line_up'],
                ...$texts['puzzle_intelligence.prediction'],
                // The two texts next to them that said it too; the rest of their pages compares with the median solver
                'mark_unboxed' => $texts['insights.nudges']['insights.nudges.mark_unboxed.text'],
                'prediction_zones' => $texts['puzzle_intelligence.methodology']['puzzle_intelligence.methodology.prediction_zones'],
            ];

            foreach ($checked as $key => $text) {
                // A joke about a superfast solve: "the puzzle wants a slow-motion replay"
                if (str_starts_with($key, 'recap_prediction.say.wow.')) {
                    continue;
                }

                self::assertDoesNotMatchRegularExpression($patterns[$locale], $text, "{$locale}: {$key}");
            }
        }
    }

    /**
     * Czech says "ty" and French "tu" to one player (Jan 2026-12-14); only texts for a pair or a team are plural
     */
    public function testCzechAndFrenchAreInformalWithOnePlayer(): void
    {
        foreach (['cs' => '/\b(vás|vám|vámi|váš|vaše|vaší|vašeho|vašich|vaši)\b/iu', 'fr' => '/\b(vous|votre|vos)\b/iu'] as $locale => $formal) {
            $texts = self::texts($locale);

            foreach ([...$texts['recap_prediction'], ...$texts['insights.estimate'], ...$texts['added_time_recap'], ...$texts['puzzle_intelligence.prediction']] as $key => $text) {
                if (preg_match('/recap_prediction\.(group|say\.(team|rough_guess))\b/', $key) === 1) {
                    continue;
                }

                self::assertDoesNotMatchRegularExpression($formal, $text, "{$locale}: {$key}");
            }
        }
    }

    /**
     * @return array<string, array<string, string>> by section, the keys in full
     */
    private static function texts(string $locale): array
    {
        $messages = Yaml::parseFile(sprintf('%s/../translations/messages.%s.yml', __DIR__, $locale));
        self::assertIsArray($messages);
        $flat = self::flatten($messages);
        $sections = [];

        foreach (['recap_prediction.say', 'recap_prediction', 'insights.estimate', 'insights.line_up', 'insights.nudges', 'added_time_recap', 'puzzle_intelligence.prediction', 'puzzle_intelligence.methodology'] as $section) {
            $sections[$section] = array_filter($flat, static fn (string $key): bool => str_starts_with($key, $section . '.'), ARRAY_FILTER_USE_KEY);
            self::assertNotSame([], $sections[$section], $section);
        }

        return $sections;
    }

    /**
     * @param array<mixed> $messages
     *
     * @return array<string, string>
     */
    private static function flatten(array $messages, string $prefix = ''): array
    {
        $flat = [];

        foreach ($messages as $key => $message) {
            if (is_array($message)) {
                $flat = [...$flat, ...self::flatten($message, $prefix . $key . '.')];
            } elseif (is_string($message)) {
                $flat[$prefix . $key] = $message;
            }
        }

        return $flat;
    }
}
