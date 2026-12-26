<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RoundNamesTest extends KernelTestCase
{
    public function testANameWeMadeIsReadInEveryLanguageWhateverLanguageItWasWrittenIn(): void
    {
        $names = self::names();
        $marks = [
            GeneratedRoundName::category(RoundCategory::Solo),
            GeneratedRoundName::category(RoundCategory::Duo, 2),
            GeneratedRoundName::category(RoundCategory::Team, 11),
            GeneratedRoundName::challenges(RoundCategory::Duo, [5]),
            GeneratedRoundName::challenges(RoundCategory::Team, [1, 2]),
            GeneratedRoundName::stage(0, 2),
            GeneratedRoundName::stage(1),
            GeneratedRoundName::stage(2, 1),
        ];

        foreach ($marks as $mark) {
            self::assertNotNull($mark);

            foreach (EventWizardDefaults::LOCALES as $written) {
                foreach (EventWizardDefaults::LOCALES as $reader) {
                    self::assertSame($names->text($mark, $reader), $names->shown($names->text($mark, $written), $mark, $reader));
                }
            }
        }

        self::assertSame('Dvojice 2', $names->shown('Pairs 2', GeneratedRoundName::category(RoundCategory::Duo, 2), 'cs'));
        self::assertSame('Skupina B', $names->shown('Gruppe B', GeneratedRoundName::stage(0, 2), 'cs'));
    }

    public function testATypedNameStaysAsItWasTyped(): void
    {
        $names = self::names();

        // No mark: also a word that is one of ours
        self::assertSame('Pairs', $names->shown('Pairs', null, 'cs'));
        // The mark left behind by a writer that renamed the round without knowing it
        self::assertSame('Pairs in the hall', $names->shown('Pairs in the hall', GeneratedRoundName::category(RoundCategory::Duo), 'cs'));
        self::assertSame('Pairs 3', $names->shown('Pairs 3', GeneratedRoundName::category(RoundCategory::Duo, 2), 'cs'));
    }

    #[DataProvider('provideUnreadable')]
    public function testAMarkThisCodeDoesNotKnowIsNoMark(null|string $json): void
    {
        self::assertNull(GeneratedRoundName::fromJson($json));
    }

    /**
     * @return iterable<string, array{null|string}>
     */
    public static function provideUnreadable(): iterable
    {
        yield 'none' => [null];
        yield 'a kind of newer code' => ['{"kind": "heat", "category": "solo", "numbers": [1]}'];
        yield 'a category it lacks' => ['{"kind": "category", "category": null, "numbers": []}'];
        yield 'a category nobody knows' => ['{"kind": "category", "category": "trio", "numbers": []}'];
        yield 'challenges without numbers' => ['{"kind": "challenges", "category": "duo", "numbers": []}'];
        yield 'no object' => ['"category"'];
        yield 'no JSON' => ['{'];
    }

    public function testAMarkIsReadBackAsItWasStored(): void
    {
        $mark = GeneratedRoundName::challenges(RoundCategory::Duo, [3, 4]);

        self::assertEquals($mark, GeneratedRoundName::fromStored($mark->toStored()));
    }

    private static function names(): RoundNames
    {
        self::bootKernel();

        return self::getContainer()->get(RoundNames::class);
    }
}
