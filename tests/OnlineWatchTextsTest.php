<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

/**
 * The texts of the watch page's JavaScript (templates/online_rounds/watch_texts.html.twig, assets/controllers/
 * online_watch_controller.js): a key the page asks for but the partial misses would show nothing where a sentence
 * belongs. The keys built from a value - the curtain's (assets/online/watch_view.js curtainFor(), its every answer
 * pinned by tests/online-watch-harness.mjs) and the clock's (clockLine()) - are listed here, so a new one fails until
 * it has its text.
 */
final class OnlineWatchTextsTest extends KernelTestCase
{
    private const array CURTAINS = ['connecting', 'reconnecting', 'not_live', 'quiet', 'off_air', 'full', 'unavailable', 'gone', 'lost'];
    private const array CLOCK_STATES = ['waiting', 'starts_in', 'running', 'ended'];

    public function testEveryTextTheWatchPageAsksForIsThere(): void
    {
        $texts = $this->render();
        $source = (string) file_get_contents(__DIR__ . '/../assets/controllers/online_watch_controller.js');
        preg_match_all('/this\.texts\.([a-z_]+)/', $source, $literal);
        $used = $literal[1];

        foreach (self::CURTAINS as $curtain) {
            $used[] = $curtain;
            $used[] = $curtain . '_text';
        }

        foreach (self::CLOCK_STATES as $state) {
            $used[] = 'clock_' . $state;
        }

        $missing = array_values(array_diff(array_unique($used), array_keys($texts)));

        self::assertSame([], $missing, 'texts the watch page uses but watch_texts.html.twig does not have');
        self::assertGreaterThan(20, count(array_unique($used)));

        foreach ($texts as $key => $text) {
            if ($key === 'watching') {
                self::assertIsArray($text);
                self::assertSame('en', $text['locale'] ?? null);
                self::assertIsString($text['message'] ?? null);
                self::assertStringContainsString('|', $text['message']);

                continue;
            }

            self::assertIsString($text, $key);
            self::assertStringNotContainsString('online_rounds.', $text, $key . ' - an untranslated key');

            // Only the connecting curtain has no second line
            if ($key !== 'connecting_text') {
                self::assertNotSame('', trim($text), $key);
            }
        }

        self::assertSame('Trying again in %seconds% s', $texts['retry_in']);
        self::assertSame('%time% left', $texts['clock_left']);
    }

    /**
     * The puzzle card's words (assets/online/round_puzzle.js puzzleCardLines(): `puzzle_secret`, `puzzle_pieces` and
     * `puzzle_{reveal|picture}_{go|at|later}`, built from the card) - the compete page's own keys, in every locale,
     * with the placeholders the card fills
     */
    public function testThePuzzleCardHasItsWordsInEveryLocale(): void
    {
        $keys = ['puzzle_secret', 'puzzle_pieces', 'puzzle_time_in_zone', 'puzzle_time_in_zone_next_day', 'puzzle_time_in_zone_previous_day'];

        foreach (['reveal', 'picture'] as $held) {
            foreach (['go', 'at', 'later'] as $when) {
                $keys[] = "puzzle_{$held}_{$when}";
            }
        }

        $source = (string) file_get_contents(__DIR__ . '/../assets/online/round_puzzle.js');
        self::assertStringContainsString("t('puzzle_secret')", $source, 'No canary: the card asks for other keys now.');
        self::assertStringContainsString('${prefix}_go', $source);
        $secrets = [];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $texts = $this->render($locale);

            $words = [];

            foreach ($keys as $key) {
                $text = $texts[$key] ?? null;
                self::assertIsString($text, "{$locale}: {$key}");
                self::assertNotSame('', trim($text), "{$locale}: {$key}");
                self::assertStringNotContainsString('compete.', $text, "{$locale}: {$key} - an untranslated key");
                $words[$key] = $text;
            }

            self::assertStringContainsString('%time%', $words['puzzle_reveal_at'] ?? '', $locale);
            self::assertStringContainsString('%time%', $words['puzzle_picture_at'] ?? '', $locale);
            self::assertStringContainsString('%count%', $words['puzzle_pieces'] ?? '', $locale);
            foreach (['puzzle_time_in_zone', 'puzzle_time_in_zone_next_day', 'puzzle_time_in_zone_previous_day'] as $key) {
                $inZone = $words[$key] ?? '';
                self::assertStringContainsString('%time%', $inZone, "{$locale}: {$key}");
                self::assertStringContainsString('%zone%', $inZone, "{$locale}: {$key}");
            }

            self::assertCount(3, array_unique([$words['puzzle_time_in_zone'] ?? '', $words['puzzle_time_in_zone_next_day'] ?? '', $words['puzzle_time_in_zone_previous_day'] ?? '']), "{$locale}: the next and the previous day are said");
            $secrets[$locale] = $words['puzzle_secret'] ?? '';

            // The hosts' pages (online_rounds/_puzzle_texts.html.twig): exactly the same words
            $hosts = $this->render($locale, 'online_rounds/_puzzle_texts.html.twig');
            self::assertEqualsCanonicalizing($keys, array_keys($hosts), $locale);
            self::assertEquals($words, array_intersect_key($hosts, $words), $locale);
        }

        self::assertCount(6, array_unique($secrets), 'every locale its own words - or the render never switched the locale');
    }

    /**
     * @return array<string, mixed>
     */
    private function render(string $locale = 'en', string $template = 'online_rounds/watch_texts.html.twig'): array
    {
        $container = self::bootKernel()->getContainer();
        $request = Request::create('/' . $locale . '/online-rounds/x/watch');
        $request->setLocale($locale);
        $container->get('request_stack')->push($request);
        $container->get('router')->getContext()->setParameter('_locale', $locale);
        $container->get('translator')->setLocale($locale);

        $texts = json_decode(self::getContainer()->get(Environment::class)->render($template), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);

        /** @var array<string, mixed> $texts */
        return $texts;
    }
}
