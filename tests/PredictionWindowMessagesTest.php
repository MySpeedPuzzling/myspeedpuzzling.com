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
        'puzzle_intelligence.prediction.window.likely' => ['%range%'],
        'insights.estimate.most_likely' => [],
        'insights.estimate.own_best.here' => [],
        'insights.estimate.basis_short.picture' => [],
        'insights.estimate.basis_short.first_solves' => ['%count%'],
        'insights.estimate.basis_short.measured' => ['%count%'],
        'insights.estimate.basis_short.your_solves' => ['%count%'],
        'insights.line_up.most_likely_two' => [],
        'insights.line_up.most_likely_team' => [],
        'insights.line_up.rough_label' => [],
        'insights.line_up.rough_two' => [],
        'insights.line_up.rough_team' => [],
        // The bar (templates/insights/estimate/_range_bar.html.twig)
        'recap_prediction.bar.prediction' => [],
        'recap_prediction.bar.your_time' => [],
        'recap_prediction.group.your_time' => [],
        'recap_prediction.bar.time' => [],
        'recap_prediction.bar.under' => ['%time%'],
        'recap_prediction.bar.up_to' => ['%time%'],
        // The recap's prediction card (templates/added_time_recap/_prediction_card.html.twig); its drawn texts: RecapTextsTest
        'recap_prediction.eyebrow.plain' => [],
        'recap_prediction.detail.prediction' => ['%range%'],
        'recap_prediction.detail.prediction_within' => ['%limit%', '%range%'],
        'recap_prediction.detail.time' => ['%time%'],
        'recap_prediction.detail.back_then' => ['%range%'],
        'recap_prediction.group.detail.time' => ['%time%'],
        'recap_prediction.bar_label' => ['%range%', '%time%'],
        'recap_prediction.zone.wow' => [],
        'recap_prediction.zone.great' => [],
        'recap_prediction.other.headline' => ['%time%'],
        'recap_prediction.good_news.personal_best' => ['%time%'],
        'recap_prediction.good_news.previous_best' => ['%time%'],
        'recap_prediction.good_news.faster_than_last' => ['%margin%'],
        'recap_prediction.good_news.faster_than_last_unboxed' => ['%margin%'],
        'recap_prediction.good_news.faster_than_last_and_first' => ['%first%', '%margin%'],
        'recap_prediction.good_news.faster_than_last_unboxed_and_first' => ['%first%', '%margin%'],
        'recap_prediction.good_news.faster_than_first' => ['%margin%'],
        'recap_prediction.good_news.best_at_size' => ['%pieces%'],
        'recap_prediction.good_news.faster_than_usual' => ['%pieces%', '%time%'],
        'recap_prediction.good_news.getting_faster' => ['%pieces%', '%time%'],
        'recap_prediction.good_news.faster_than_most' => [],
        'recap_prediction.good_news.among_first' => [],
        'recap_prediction.good_news.milestone' => ['%count%'],
        'recap_prediction.good_news.harder' => ['%percent%', '%pieces%'],
        'recap_prediction.good_news.this_month' => ['%count%'],
        'recap_prediction.good_news.one_more' => [],
        'recap_prediction.good_news.together' => ['%count%'],
        'recap_prediction.break.months' => ['%count%'],
        'recap_prediction.break.years' => ['%count%'],
        'recap_prediction.away.months' => ['%count%'],
        'recap_prediction.away.years' => ['%count%'],
        'recap_prediction.basis.personal' => ['%count%'],
        'recap_prediction.basis.solves' => ['%count%', '%pieces%'],
        'recap_prediction.basis.solves_other_sizes' => ['%count%'],
        'recap_prediction.basis.shrunk' => [],
        'recap_prediction.basis.shrunk_other_sizes' => [],
        'recap_prediction.basis.image' => [],
        'recap_prediction.basis.image_other_sizes' => [],
        'recap_prediction.basis.general' => [],
        'recap_prediction.basis_short.personal' => ['%count%'],
        'recap_prediction.basis_short.solves' => ['%count%'],
        'recap_prediction.basis_short.shrunk' => [],
        'recap_prediction.basis_short.image' => [],
        'recap_prediction.basis_short.general' => [],
        'recap_prediction.group.basis_short.together' => ['%count%'],
        'recap_prediction.group.basis_short.members' => [],
        'recap_prediction.group.basis_short.own_time' => [],
        'recap_prediction.next_try.bar_high' => [],
        'recap_prediction.why' => [],
        'recap_prediction.hide' => [],
        'recap_prediction.why_title' => [],
        'recap_prediction.bar_help' => [],
        'recap_prediction.tuned' => [],
        'recap_prediction.methodology' => [],
        'recap_prediction.next_try.label' => [],
        'recap_prediction.fact.first_time' => [],
        'recap_prediction.fact.first_time_on' => ['%date%'],
        'recap_prediction.fact.last_time' => [],
        'recap_prediction.fact.last_time_on' => ['%date%'],
        'recap_prediction.fact.expected_gain' => [],
        'recap_prediction.fact.expected_gain_value' => ['%percent%'],
        'recap_prediction.fact.difficulty' => ['%pieces%'],
        'recap_prediction.fact.harder_value' => ['%percent%'],
        'recap_prediction.fact.easier_value' => ['%percent%'],
        'recap_prediction.fact.average_value' => [],
        'recap_prediction.fact.from_players' => ['%count%'],
        'recap_prediction.fact.from_few' => [],
        'recap_prediction.fact.from_picture' => [],
        'recap_prediction.fact.pace_range' => [],
        'recap_prediction.fact.whole_range' => [],
        'recap_prediction.group.rough_why.puzzle' => [],
        'recap_prediction.group.rough_why.together' => [],
        'recap_prediction.group.rough_why.other' => [],
        'insights.line_up.rough_why.puzzle' => [],
        'insights.line_up.rough_why.together' => [],
        'insights.line_up.rough_why.other' => [],
        'recap_prediction.group.rough_guest.one' => ['%name%'],
        'recap_prediction.group.rough_guest.many' => ['%count%'],
        'recap_prediction.group.rough_guest_other.one' => ['%name%'],
        'recap_prediction.group.rough_guest_other.many' => ['%count%'],
        'recap_prediction.group.basis.together' => ['%count%'],
        'recap_prediction.group.basis.members' => [],
        'recap_prediction.group.basis.own_time' => [],
        'recap_prediction.group.next_try.label' => [],
        'recap_prediction.group.next_try.rough' => [],
    ];

    /** "Wow" is the German word too */
    private const array SAME_WORD = ['recap_prediction.zone.wow'];

    private const array LOCALES = ['cs', 'de', 'en', 'es', 'fr', 'ja'];

    public function testEveryLanguageDefinesEveryWindowText(): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        $english = $translator->getCatalogue('en');

        foreach (self::LOCALES as $locale) {
            self::assertFileExists(sprintf('%s/../translations/messages.%s.yml', __DIR__, $locale));
            $catalogue = $translator->getCatalogue($locale);

            foreach (self::KEYS as $key => $placeholders) {
                self::assertTrue($catalogue->defines($key, 'messages'), sprintf('%s: %s', $locale, $key));
                $message = $catalogue->get($key, 'messages');

                foreach ($placeholders as $placeholder) {
                    self::assertStringContainsString($placeholder, $message, sprintf('%s: %s', $locale, $key));
                }

                if ($locale !== 'en' && !in_array($key, self::SAME_WORD, true)) {
                    self::assertNotSame($english->get($key, 'messages'), $message, sprintf('%s: %s is not translated', $locale, $key));
                }
            }
        }
    }
}
