<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Twig\BrowserTranslationTwigExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "1 piece placed", "5 pieces placed": a script that puts one number into a text picks its form like PHP does - the
 * message comes through browser_translation(), assets/translation_choice.js chooses. The real methods of the scripts
 * (tests/counted-texts-harness.mjs) say every text with 1, 2 and 5 in every language, as the translator says it.
 */
final class CountedTextsScriptTest extends KernelTestCase
{
    /** Key => the other parameters of the sentence as the harness has them; N is the number itself, LIST that many names */
    private const array TEXTS = [
        'multiscan.toast.rechecked' => [],
        'multiscan.toast.restored' => [],
        'seating.labels.preview' => ['%sample%' => 'LIST'],
        'seating.labels.too_few_toast' => [],
        'event_wizard.extras.table_names_preview' => ['%category%' => 'Solo', '%first%' => 'A1', '%last%' => 'AN'],
        'results_desk.advance.plan.target' => ['%round%' => 'Final', '%before%' => '8', '%after%' => 'N'],
        'competition_toolkit.desk_puzzles.preview_pieces' => ['%placed%' => 'N'],
        'competition_toolkit.round_format.missing.total' => [],
        'participants_sheet_people.counter_round' => ['%round%' => 'Final', '%taken%' => 'N'],
        'participants_sheet_people.counter_round_paid' => [],
        'participants_sheet_people.make_team_size_pair' => ['%expected%' => '4'],
        'participants_sheet_people.make_team_size_team' => ['%expected%' => '4'],
        'participants_sheet_round.result_preview_unfinished' => ['%placed%' => 'N'],
    ];

    public function testTheScriptsSayEveryNumberLikeTheTranslator(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $browser = new BrowserTranslationTwigExtension($translator);
        $cases = [];
        $expected = [];

        foreach (['cs', 'de', 'en', 'es', 'fr', 'ja'] as $locale) {
            $texts = [];

            foreach (array_keys(self::TEXTS) as $key) {
                $texts[$key] = $browser->browserTranslation($key, locale: $locale);
            }

            foreach ([1, 2, 5] as $count) {
                $cases[] = ['texts' => $texts, 'count' => $count];
                $sentences = [];

                foreach (self::TEXTS as $key => $parameters) {
                    $list = implode(', ', array_map(static fn (int $number): string => 'A' . $number, range(1, $count)));
                    $values = str_replace(['LIST', 'N'], [$list, (string) $count], $parameters);
                    $sentences[$key] = $translator->trans($key, ['%count%' => $count] + $values, locale: $locale);
                }

                $expected[] = $sentences;
            }
        }

        self::assertSame($expected, $this->said($cases));
    }

    /**
     * The words themselves, in English. The control room counts people, so it has one form for every number.
     */
    public function testOnePieceAndOnePuzzlerWhoReported(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $say = static fn (string $key, int $count): string => $translator->trans($key, ['%count%' => $count, '%placed%' => (string) $count], locale: 'en');

        self::assertSame("Didn't finish: 1 piece placed in total", $say('competition_toolkit.desk_puzzles.preview_pieces', 1));
        self::assertSame("Didn't finish: 21 pieces placed in total", $say('competition_toolkit.desk_puzzles.preview_pieces', 21));
        self::assertSame('Placed 1 piece in all', $say('competition_toolkit.round_format.missing.total', 1));
        self::assertSame('1 reported their pieces', $say('online_rounds.control.counts.reported', 1));
        self::assertSame('5 reported their pieces', $say('online_rounds.control.counts.reported', 5));
    }

    /**
     * @param list<array{texts: array<string, array{message: string, locale: string}>, count: int}> $cases
     */
    private function said(array $cases): mixed
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/counted-texts-harness.mjs']);
        $process->setInput(json_encode($cases, JSON_THROW_ON_ERROR));
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
