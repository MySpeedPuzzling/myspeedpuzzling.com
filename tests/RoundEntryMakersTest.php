<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Where people choose their rounds, whoever makes an entry in a round says so (RoundRegistrations::entriesMade()): the
 * person's wait for the round is over, they are going, what they paid and the division they asked for come along
 * (docs/features/competitions-management/registration.md "Per round").
 */
final class RoundEntryMakersTest extends TestCase
{
    public function testEveryMakerOfAnEntryEndsTheWaitForTheRound(): void
    {
        $makers = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../src')->name('*.php')->notName('RoundRegistrations.php') as $file) {
            $code = $file->getContents();
            $made = preg_match_all('/new CompetitionParticipantRound\(|->handOverTo\((?!\$newHolder)/', $code);

            if ($made > 0) {
                $makers[$file->getFilename()] = [$made, preg_match_all('/->entries(?:Made|Changed)\(/', $code)];
            }
        }

        self::assertNotEmpty($makers);

        foreach ($makers as $file => [$made, $told]) {
            // The import makes all of its entries in one loop and tells them at once
            self::assertGreaterThanOrEqual($made, $told, $file . ' makes an entry in a round without RoundRegistrations::entriesMade()');
        }
    }
}
