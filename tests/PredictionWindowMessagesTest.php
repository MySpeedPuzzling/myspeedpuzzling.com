<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The prediction window texts (docs/features/insights/README.md §3 "Prediction windows") exist in every language of
 * translations/ on their own (no English fallback), keep their placeholder and are translated.
 */
final class PredictionWindowMessagesTest extends KernelTestCase
{
    private const array KEYS = [
        'puzzle_intelligence.prediction.window.likely' => '%range%',
        'puzzle_intelligence.prediction.window.likely_half' => '%range%',
        // The recap's prediction card (templates/added_time_recap/_prediction_card.html.twig)
        'recap_prediction.headline.inside' => null,
        'recap_prediction.headline.ahead' => '%margin%',
        'recap_prediction.headline.past' => null,
        'recap_prediction.headline.past_far' => null,
        'recap_prediction.headline.back_then' => null,
        'recap_prediction.detail.inside' => '%range%',
        'recap_prediction.detail.ahead' => '%range%',
        'recap_prediction.detail.ahead_first_try' => null,
        'recap_prediction.detail.past' => '%end%',
        'recap_prediction.detail.back_then' => '%time%',
        'recap_prediction.bar_label' => '%range%',
        'recap_prediction.basis.personal' => '%count%',
        'recap_prediction.basis.solves' => '%count%',
        'recap_prediction.basis.solves_other_sizes' => '%count%',
        'recap_prediction.basis.shrunk' => null,
        'recap_prediction.basis.shrunk_other_sizes' => null,
        'recap_prediction.basis.image' => null,
        'recap_prediction.basis.image_other_sizes' => null,
        'recap_prediction.basis.general' => null,
        'recap_prediction.basis.tuned' => null,
        'recap_prediction.next_try.label' => null,
        'recap_prediction.next_try.likely' => '%range%',
        'recap_prediction.fact.first_time_on' => '%date%',
        'recap_prediction.fact.last_time_on' => '%date%',
        'recap_prediction.fact.harder' => '%pieces%',
        'recap_prediction.fact.easier' => '%pieces%',
        'recap_prediction.fact.from_players' => '%count%',
        'recap_prediction.fact.half_and_80' => null,
    ];

    private const array LOCALES = ['cs', 'de', 'en', 'es', 'fr', 'ja'];

    public function testEveryLanguageDefinesEveryWindowText(): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        $english = $translator->getCatalogue('en');

        foreach (self::LOCALES as $locale) {
            self::assertFileExists(sprintf('%s/../translations/messages.%s.yml', __DIR__, $locale));
            $catalogue = $translator->getCatalogue($locale);

            foreach (self::KEYS as $key => $placeholder) {
                self::assertTrue($catalogue->defines($key, 'messages'), sprintf('%s: %s', $locale, $key));
                $message = $catalogue->get($key, 'messages');

                if ($placeholder !== null) {
                    self::assertStringContainsString($placeholder, $message, sprintf('%s: %s', $locale, $key));
                }

                if ($locale !== 'en') {
                    self::assertNotSame($english->get($key, 'messages'), $message, sprintf('%s: %s is not translated', $locale, $key));
                }
            }
        }
    }
}
