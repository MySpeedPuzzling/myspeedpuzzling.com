<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\PHPStan;

use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * PHPStan over the fixture. Not named *Test on purpose: SystemClockRuleTest runs it in a process of its own (why: there),
 * so the suite must not collect it.
 *
 * @extends RuleTestCase<SystemClockRule>
 */
final class SystemClockRuleAnalysis extends RuleTestCase
{
    private const string FIXTURE = __DIR__ . '/Fixture/SystemClockReads.php';

    protected function getRule(): Rule
    {
        return new SystemClockRule(self::getContainer()->getByType(ReflectionProvider::class));
    }

    public function testReportsEveryReadOfTheSystemClockAndNothingElse(): void
    {
        $expected = [];

        foreach (file(self::FIXTURE) ?: [] as $index => $line) {
            if (preg_match('~// reported: (.+)$~', rtrim($line), $match) === 1) {
                $expected[] = [sprintf(SystemClockRule::MESSAGE, $match[1]), $index + 1];
            }
        }

        self::assertCount(45, $expected, 'The fixture lost its "// reported:" markers.');

        $this->analyse([self::FIXTURE], $expected);
    }
}
